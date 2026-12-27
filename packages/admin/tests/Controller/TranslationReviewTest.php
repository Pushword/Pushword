<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Entity\PageTranslationReview;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class TranslationReviewTest extends AbstractAdminTestClass
{
    public function testListsMissingDraftUnreviewedAndChangedTranslationsAcrossHosts(): void
    {
        $client = $this->loginUser();
        $source = $this->page('translation-review-source', 'localhost.dev', '');
        $draft = $this->page('translation-review-draft', 'localhost.dev', 'fr');
        $published = $this->page('translation-review-published', 'pushword.piedweb.com', 'en');
        $published->publishedAt = new DateTime('-1 day');

        $unrelated = $this->page('translation-review-unrelated', 'admin-block-editor.test', 'en');
        $source->addTranslation($draft)->addTranslation($published);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([$source, $draft, $published, $unrelated] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $sourceId = $source->id;
        $draftId = $draft->id;
        $publishedId = $published->id;
        $unrelatedId = $unrelated->id;
        self::assertNotNull($sourceId);
        self::assertNotNull($draftId);
        self::assertNotNull($publishedId);
        self::assertNotNull($unrelatedId);

        $path = '/admin/translation-review?'.http_build_query([
            'source' => 'localhost.dev|en',
            'targets' => ['localhost.dev|fr', 'pushword.piedweb.com|en', 'admin-block-editor.test|en'],
            'q' => 'Translation-Review-Source',
        ]);
        $crawler = $client->request(Request::METHOD_GET, $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href*="/admin/translation-review"]');
        self::assertCount(1, $crawler->filter('table tbody tr'));
        self::assertCount(4, $crawler->filter('table thead th'));
        self::assertSelectorTextContains('table tbody td:nth-of-type(1)', 'Draft');
        self::assertSelectorTextContains('table tbody td:nth-of-type(2)', 'Review needed');
        self::assertSelectorTextContains('table tbody td:nth-of-type(3)', 'Missing');
        self::assertSelectorNotExists('a[href="/admin/page/'.$unrelatedId.'/edit"]');

        $draftForm = $this->reviewForm($crawler, $sourceId, $draftId);
        $publishedForm = $this->reviewForm($crawler, $sourceId, $publishedId);
        $client->request(Request::METHOD_POST, $publishedForm->getUri(), ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $unrelatedPath = '/admin/translation-review/'.$sourceId.'/'.$unrelatedId;
        $client->request(Request::METHOD_POST, $unrelatedPath, [
            '_token' => $this->csrfToken($client, 'translation-review-'.$sourceId.'-'.$unrelatedId),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->submit($publishedForm);
        self::assertResponseRedirects(expectedCode: Response::HTTP_SEE_OTHER);
        $client->followRedirect();
        self::assertSelectorTextContains('table tbody td:nth-of-type(2)', 'Up to date');
        self::assertSelectorTextContains('.alert-success', 'Translation marked reviewed.');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $savedSource = $em->find(Page::class, $sourceId);
        self::assertNotNull($savedSource);
        $savedSource->weight = 4;
        $em->flush();
        $client->request(Request::METHOD_GET, $path);
        self::assertSelectorTextContains('table tbody td:nth-of-type(2)', 'Up to date');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $savedSource = $em->find(Page::class, $sourceId);
        self::assertNotNull($savedSource);
        $savedSource->mainContent = 'New source content';
        $em->flush();

        $client->submit($draftForm);
        self::assertResponseRedirects(expectedCode: Response::HTTP_SEE_OTHER);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('table tbody td:nth-of-type(1)', 'Review needed');
        self::assertSelectorTextContains('table tbody td:nth-of-type(2)', 'Source changed');
        self::assertAnySelectorTextContains('.alert-warning', 'Check the latest version');
        $client->submit($this->reviewForm($crawler, $sourceId, $publishedId));
        self::assertResponseRedirects(expectedCode: Response::HTTP_SEE_OTHER);
        $client->followRedirect();
        self::assertSelectorTextContains('table tbody td:nth-of-type(2)', 'Up to date');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $scheduled = $em->find(Page::class, $draftId);
        self::assertNotNull($scheduled);
        $scheduled->publishedAt = new DateTime('+1 day');
        $em->flush();
        $client->request(Request::METHOD_GET, $path);
        self::assertSelectorTextContains('table tbody td:nth-of-type(1)', 'Scheduled');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(1, $em->getRepository(PageTranslationReview::class)->count([]));
        foreach ([$sourceId, $draftId, $publishedId, $unrelatedId] as $id) {
            $entity = $em->find(Page::class, $id);
            self::assertNotNull($entity);
            $em->remove($entity);
        }
        $em->flush();
        self::assertSame(0, $em->getRepository(PageTranslationReview::class)->count([]));
    }

    private function reviewForm(Crawler $crawler, int $source, int $translation): Form
    {
        return $crawler->filter(sprintf('form[action^="/admin/translation-review/%d/%d?"]', $source, $translation))->form();
    }

    private function page(string $slug, string $host, string $locale): Page
    {
        $page = new Page();
        $page->slug = $slug;
        $page->h1 = ucfirst($slug);
        $page->host = $host;
        $page->locale = $locale;
        $page->mainContent = 'Original text';
        $page->publishedAt = null;

        return $page;
    }
}
