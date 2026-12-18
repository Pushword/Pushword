<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class ListPinTest extends AbstractAdminTestClass
{
    public function testPinsRankBeforePaginationAndYieldToAnExplicitSort(): void
    {
        $client = $this->loginUser();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            $pages = [];
            for ($i = 1; $i <= 11; ++$i) {
                $page = new Page();
                $page->h1 = 'Pinning example '.$i;
                $page->slug = 'pinning-example-'.$i;
                $page->host = 'localhost.dev';
                $page->updatedAt = new DateTime('2026-01-01');
                $em->persist($page);
                $pages[] = $page;
            }

            $em->flush();
            $ids = array_reverse(array_map(static fn (Page $page): string => (string) $page->id, $pages));
            $rows = static fn (Crawler $crawler): array => $crawler->filter('tbody tr[data-id]')->extract(['data-id']);
            $filters = ['host' => ['comparison' => '=', 'value' => 'localhost.dev']];
            $url = '/admin/page?'.http_build_query(['query' => 'Pinning', 'pageSize' => 10, 'filters' => $filters]);
            $crawler = $client->request(Request::METHOD_GET, $url.'&page=2');
            self::assertSame([$ids[10]], $rows($crawler));
            $client->submit($crawler->selectButton('Pin to top #'.$ids[10])->form());
            self::assertResponseStatusCodeSame(Response::HTTP_SEE_OTHER);

            $crawler = $client->followRedirect();
            self::assertSame('Pinning', $client->getRequest()->query->get('query'));
            self::assertSame($filters, $client->getRequest()->query->all('filters'));
            self::assertFalse($client->getRequest()->query->has('page'));
            self::assertSame([$ids[10], ...\array_slice($ids, 0, 9)], $rows($crawler));

            $client->request(Request::METHOD_GET, '/admin/page', [
                'view' => 'calendar', 'calendarFeed' => 1, 'start' => '2026-01-01T00:00:00+00:00', 'end' => '2026-02-01T00:00:00+00:00',
            ]);
            self::assertResponseIsSuccessful();

            $sorted = $client->request(Request::METHOD_GET, $url.'&sort[updatedAt]=DESC');
            self::assertSame(\array_slice($ids, 0, 10), $rows($sorted));
            $crawler = $client->click($sorted->selectLink('Pinned first')->link());
            self::assertSame($ids[10], $rows($crawler)[0]);
            $client->submit($crawler->selectButton('Pin to top #'.$ids[5])->form());
            $crawler = $client->followRedirect();
            self::assertSame([$ids[5], $ids[10]], \array_slice($rows($crawler), 0, 2));
            $client->submit($crawler->selectButton('Unpin #'.$ids[5])->form());
            $crawler = $client->followRedirect();
            $client->submit($crawler->selectButton('Unpin #'.$ids[10])->form());
            self::assertSame(\array_slice($ids, 0, 10), $rows($client->followRedirect()));

            $sorted = $client->request(Request::METHOD_GET, $url.'&sort[updatedAt]=DESC&page=2');
            $client->submit($sorted->selectButton('Pin to top #'.$ids[10])->form());
            $sorted = $client->followRedirect();
            self::assertSame(2, $client->getRequest()->query->getInt('page'));
            self::assertSame([$ids[10]], $rows($sorted));
            self::assertCount(1, $sorted->selectButton('Unpin #'.$ids[10]));
        } finally {
            $em->rollback();
        }
    }

    public function testPickerSelectionStaysVisibleWithAFullPageOfPins(): void
    {
        $client = $this->loginUser();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();

        try {
            $user = $em->getRepository(User::class)->findOneBy(['email' => 'admin@example.tld']);
            self::assertNotNull($user);
            $media = [];
            for ($i = 0; $i <= 20; ++$i) {
                $file = 'picker-pin-'.$i.'.txt';
                $item = new Media()->setFileName($file)->setMimeType('text/plain')->setHash(sha1($file, true));
                $em->persist($item);
                $media[] = $item;
            }

            $em->flush();
            $selected = array_pop($media);
            self::assertNotNull($selected);
            foreach ($media as $item) {
                self::assertNotNull($item->id);
                $user->setListPin('admin_media_index', $item->id, true);
            }

            $em->flush();
            $url = '/admin/media?view=mosaic&pwMediaPicker=1';
            $card = '.media-mosaic__card[data-id="'.$selected->id.'"]';
            $picker = $client->request(Request::METHOD_GET, $url);
            self::assertCount(20, $picker->filter('.media-mosaic__card'));
            self::assertCount(0, $picker->filter($card));

            $picker = $client->request(Request::METHOD_GET, $url.'&pwMediaPickerSelect='.$selected->id);
            self::assertCount(1, $picker->filter($card));
        } finally {
            $em->rollback();
        }
    }

    public function testPinRequiresAPostAndATokenForThatListAndItem(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, '/admin/page');
        $form = $crawler->filter('button[name="pinned"]')->first()->form();
        $client->request(Request::METHOD_GET, $form->getUri());
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);
        $client->request(Request::METHOD_POST, str_replace('admin_page_index', 'admin_media_index', $form->getUri()), $form->getValues());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $other = $crawler->filter('button[name="pinned"]')->eq(1)->form();
        $client->request(Request::METHOD_POST, $other->getUri(), $form->getValues());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $client->submit($form, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
