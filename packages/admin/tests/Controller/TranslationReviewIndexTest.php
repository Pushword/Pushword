<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class TranslationReviewIndexTest extends AbstractAdminTestClass
{
    public function testFiltersAndPaginatesSourcePages(): void
    {
        $client = $this->loginUser();
        $client->request(Request::METHOD_GET, '/admin/translation-review');
        self::assertSelectorTextContains('body', 'Choose the target sites and languages');
        self::assertSelectorNotExists('a[rel="next"]');
        self::assertSelectorExists('select[name="source"] option[selected][value="localhost.dev|en"]');

        $client->request(Request::METHOD_GET, '/admin/translation-review?source=unknown&targets%5B%5D=localhost.dev%7Cfr');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'No source pages match.');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        for ($i = 1; $i < 51; ++$i) {
            $em->persist($this->source('translation-review-index-'.$i, 'pushword.piedweb.com', 'en'));
        }

        $last = $this->source('translation-review-index-51', 'pushword.piedweb.com', 'en');
        $redirectTarget = $this->source('translation-review-index-redirect-target', 'localhost.dev', 'fr');
        $redirectTarget->mainContent = 'Location: /';

        $last->addTranslation($redirectTarget);
        $em->persist($last);
        $em->persist($redirectTarget);

        $redirect = $this->source('translation-review-index-redirect', 'pushword.piedweb.com', 'en');
        $redirect->mainContent = 'Location: /';

        $em->persist($redirect);
        $em->persist($this->source('translation-review-index-off-host', 'localhost.dev', 'en'));
        $em->persist($this->source('translation-review-index-other-locale', 'pushword.piedweb.com', 'fr'));
        $em->flush();

        $redirectReview = '/admin/translation-review/'.$last->id.'/'.$redirectTarget->id;
        $redirectTokenId = 'translation-review-'.$last->id.'-'.$redirectTarget->id;

        $em->createQuery('UPDATE '.Page::class." p SET p.locale = '' WHERE p.slug = :slug")
            ->setParameter('slug', 'translation-review-index-51')
            ->execute();

        $uri = '/admin/translation-review?'.http_build_query([
            'source' => 'pushword.piedweb.com|en',
            'targets' => ['localhost.dev|fr', 'pushword.piedweb.com|en', 'unknown.test|it'],
            'q' => '  SECTION  ',
        ]);
        $crawler = $client->request(Request::METHOD_GET, $uri.'&page=0');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('table thead th'));
        self::assertCount(50, $crawler->filter('table tbody tr'));
        self::assertSelectorTextContains('table tbody tr:first-child', '/translation-review-index-51');
        self::assertSelectorTextContains('table tbody tr:first-child td', 'Missing');
        self::assertSelectorNotExists('a[rel="prev"]');
        $crawler = $client->click($crawler->filter('a[rel="next"][href$="page=2#translation-review-results"]')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('table tbody tr'));
        self::assertSelectorTextContains('table tbody tr', '/translation-review-index-1');
        self::assertSelectorExists('a[rel="prev"]');
        self::assertSelectorNotExists('a[rel="next"]');

        $client->request(Request::METHOD_GET, $redirectReview);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $client->request(Request::METHOD_POST, $redirectReview, [
            '_token' => $this->csrfToken($client, $redirectTokenId),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->request(Request::METHOD_GET, $uri.'&page=3');
        self::assertSelectorTextContains('body', 'No source pages match.');
        self::assertSelectorNotExists('table.datagrid');
        self::assertSelectorNotExists('a[rel="next"]');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $last = $em->getRepository(Page::class)->findOneBy(['slug' => 'translation-review-index-51']);
        self::assertNotNull($last);
        $em->remove($last);
        $em->flush();

        $crawler = $client->request(Request::METHOD_GET, $uri);
        self::assertCount(50, $crawler->filter('table tbody tr'));
        self::assertSelectorNotExists('a[rel="next"]');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->createQuery('DELETE FROM '.Page::class.' p WHERE p.slug LIKE :prefix')
            ->setParameter('prefix', 'translation-review-index-%')
            ->execute();
    }

    private function source(string $slug, string $host, string $locale): Page
    {
        $page = new Page();
        $page->slug = $slug;
        $page->host = $host;
        $page->locale = $locale;
        $page->h1 = 'New section introduction';
        $page->mainContent = 'Original text';
        $page->createdAt = new DateTime('-1 day');
        $page->updatedAt = new DateTime('-1 day');
        $page->publishedAt = null;

        return $page;
    }
}
