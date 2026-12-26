<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Version\Entity\PageReview;
use Pushword\Version\Versionner;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[Group('integration')]
final class PageReviewControllerTest extends AbstractAdminTestClass
{
    public function testAnUnpublishedPageCanBeReviewedWithoutAReferenceVersion(): void
    {
        $client = $this->loginUser();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $reviewer = $this->createReviewer($em);
        $tokenStorage = self::getContainer()->get('security.token_storage');
        $requesterToken = $tokenStorage->getToken();
        $tokenStorage->setToken(null);

        $page = new Page(false);
        $page->host = 'localhost.dev';
        $page->slug = 'first-review-'.bin2hex(random_bytes(5));
        $page->h1 = 'Unpublished article';
        $page->mainContent = 'Early draft.';

        $em->persist($page);
        $em->flush();

        $page->setHoldPublication(true);
        $page->mainContent = "Draft for review.\n\nIts second paragraph.";

        $em->flush();
        $tokenStorage->setToken($requesterToken);

        $id = $page->id;
        $reviewerId = $reviewer->id;
        self::assertNotNull($id);
        self::assertNotNull($reviewerId);

        try {
            $requestUrl = '/admin/version/page-reviews/'.$id;
            $view = $client->request(Request::METHOD_GET, $requestUrl);
            $author = self::getContainer()->get('doctrine.orm.default_entity_manager')
                ->getRepository(EntityClassRegistry::getUserClass())->findOneBy(['email' => 'admin@example.tld']);
            self::assertInstanceOf(User::class, $author);
            self::assertSelectorNotExists('#page-reviewer option[value="'.$author->id.'"]');
            $values = $view->filter('form[method="post"]')->form()->getPhpValues();
            $client->request(Request::METHOD_POST, $requestUrl, ['reviewer' => (string) $author->id] + $values);
            self::assertResponseStatusCodeSame(403);

            $view = $client->request(Request::METHOD_GET, $requestUrl);
            $client->submit($view->filter('form[method="post"]')->form(['reviewer' => (string) $reviewerId]));
            self::assertResponseRedirects();
            $client->followRedirect();
            self::assertSelectorTextContains('#review-reference-label', 'No reference revision');
            self::assertSelectorNotExists('#review-reference-editor');
            self::assertSelectorTextSame('#review-submitted-editor', 'Unknown author');
            self::assertSelectorTextSame('#version-summary', 'First version, nothing to compare it with');
            self::assertSelectorTextContains('.version-whole', 'Draft for review.');
            self::assertSelectorNotExists('.version-fold');
            self::assertSelectorTextContains('#version-field-h1', 'Unpublished article');
            self::assertSelectorTextSame('#review-original', '');
            self::assertSelectorTextContains('#review-submitted', 'Draft for review.');
            self::assertSelectorTextSame('#review-field-h1 dt', 'Submitted revision');
            self::assertSelectorTextSame('#review-field-h1 dd', 'Unpublished article');
        } finally {
            $this->removeReviewFixtures($id, $reviewerId);
        }
    }

    public function testTheAssigneeReviewsTheSubmittedRevisionEvenAfterThePageChanges(): void
    {
        $client = $this->loginUser();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $userClass = EntityClassRegistry::getUserClass();
        $reviewer = $this->createReviewer($em);
        $editor = $this->createReviewer($em);

        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'review-'.bin2hex(random_bytes(5));
        $page->h1 = 'Review this page';
        $page->mainContent = 'The published version.';

        $em->persist($page);
        $em->flush();

        $id = $page->id;
        $reviewerId = $reviewer->id;
        $editorId = $editor->id;
        self::assertNotNull($id);
        self::assertNotNull($reviewerId);
        self::assertNotNull($editorId);

        try {
            $page->setHoldPublication(true);
            $page->mainContent = 'The submitted version.';
            $page->title = 'Title for review';
            $tokenStorage = self::getContainer()->get('security.token_storage');
            $requesterToken = $tokenStorage->getToken();
            $tokenStorage->setToken(new UsernamePasswordToken($editor, 'main', $editor->getRoles()));
            $em->flush();
            $tokenStorage->setToken($requesterToken);

            $edit = $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_edit', ['id' => $id]));
            $requestLink = $edit->filter('a[href*="/version/page-reviews/"]')->link();
            $view = $client->click($requestLink);
            self::assertResponseIsSuccessful();
            $form = $view->filter('form[method="post"]')->form(['reviewer' => (string) $reviewerId]);
            $client->submit($form, ['revision' => 'stale']);
            self::assertResponseRedirects($requestLink->getUri());
            $view = $client->followRedirect();
            $form = $view->filter('form[method="post"]')->form(['reviewer' => (string) $reviewerId]);
            $client->submit($form);
            self::assertResponseRedirects();
            $reviewUrl = (string) $client->getResponse()->headers->get('Location');
            self::assertStringContainsString('/version/page-review/', $reviewUrl);

            $client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('#review-reference-editor', 'By admin@example.tld');
            self::assertSelectorTextSame('#review-submitted-editor', 'By '.$editor->email);
            self::assertSelectorTextContains('#main', 'Requested by admin@example.tld');
            self::assertSelectorTextContains('#main', 'Assigned to '.$reviewer->email);
            self::assertSelectorTextContains('#version-field-title ins', 'Title for review');
            self::assertSelectorTextContains('[id^="version-block-"] del', 'published');
            self::assertSelectorTextContains('[id^="version-block-"] ins', 'submitted');
            self::assertSelectorNotExists('[data-version-restore], [data-version-restore-field]');
            self::assertSelectorTextContains('#review-original', 'The published version.');
            self::assertSelectorTextContains('#review-submitted', 'The submitted version.');
            self::assertSelectorTextSame('#review-field-title dt', 'Last recorded live revision');
            self::assertSelectorTextSame('#review-field-title dd', 'Empty');
            self::assertSelectorTextSame('#review-field-title div:last-child dt', 'Submitted revision');
            self::assertSelectorTextSame('#review-field-title div:last-child dd', 'Title for review');
            self::assertSelectorNotExists('button[name="decision"]');
            $client->submit($form);
            self::assertResponseRedirects($reviewUrl);

            $client->request(Request::METHOD_GET, $reviewUrl);

            $client->request(Request::METHOD_POST, $reviewUrl, [
                '_token' => $this->csrfToken($client, 'page-review-response-'.basename($reviewUrl)),
                'decision' => 'reviewed',
            ]);
            self::assertResponseStatusCodeSame(403);

            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $saved = $em->find(Page::class, $id);
            $assignee = $em->find($userClass, $reviewerId);
            self::assertInstanceOf(Page::class, $saved);
            self::assertInstanceOf(User::class, $assignee);
            $saved->mainContent = 'A later edit.';
            $em->flush();
            self::getContainer()->get(Versionner::class)->reset('page', $id);

            $client->loginUser($assignee);
            $client->request(Request::METHOD_GET, $reviewUrl);
            self::assertSelectorTextContains('#main', 'Earlier revision');
            self::assertSelectorTextContains('#review-submitted', 'The submitted version.');
            self::assertSelectorTextSame('#review-reference-editor', 'By admin@example.tld');
            self::assertSelectorTextSame('#review-submitted-editor', 'By '.$editor->email);
            $client->request(Request::METHOD_POST, $reviewUrl, [
                '_token' => $this->csrfToken($client, 'page-review-response-'.basename($reviewUrl)),
                'decision' => 'publish',
            ]);
            self::assertResponseStatusCodeSame(400);

            $review = $client->request(Request::METHOD_GET, $reviewUrl);
            $client->submit($review->selectButton('Request changes')->form(['note' => '  Check the date.  ']));
            self::assertResponseRedirects($reviewUrl);
            $client->followRedirect();
            self::assertSelectorTextContains('#main', 'Changes requested');
            self::assertSelectorTextContains('#main', 'Check the date.');

            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $saved = $em->find(Page::class, $id);
            self::assertInstanceOf(Page::class, $saved);
            self::assertSame('A later edit.', $saved->mainContent);
            self::assertTrue($saved->isHoldPublication());
            $requests = $em->getRepository(PageReview::class)->findBy(['page' => $saved]);
            self::assertCount(1, $requests);
            self::assertSame('Check the date.', $requests[0]->response);
        } finally {
            $this->removeReviewFixtures($id, $reviewerId, $editorId);
        }
    }

    private function createReviewer(EntityManagerInterface $em): User
    {
        $userClass = EntityClassRegistry::getUserClass();
        $reviewer = new $userClass();
        $reviewer->email = 'reviewer-'.bin2hex(random_bytes(5)).'@example.tld';
        $reviewer->setRoles(['ROLE_EDITOR']);

        $em->persist($reviewer);

        return $reviewer;
    }

    private function removeReviewFixtures(int $pageId, int ...$userIds): void
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = $em->find(Page::class, $pageId);
        if ($page instanceof Page) {
            $em->remove($page);
        }
        foreach ($userIds as $userId) {
            $user = $em->find(EntityClassRegistry::getUserClass(), $userId);
            if ($user instanceof User) {
                $em->remove($user);
            }
        }
        $em->flush();
    }
}
