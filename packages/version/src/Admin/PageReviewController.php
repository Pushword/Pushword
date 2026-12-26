<?php

declare(strict_types=1);

namespace Pushword\Version\Admin;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Service\Email\NotificationEmailSender;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Version\Compare\RevisionComparator;
use Pushword\Version\Entity\PageReview;
use Pushword\Version\Versionner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_EDITOR')]
final class PageReviewController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Versionner $versionner,
        private readonly RevisionCalculator $revisions,
        private readonly RevisionComparator $comparator,
        private readonly UserRepository $users,
        private readonly RoleHierarchyInterface $roles,
        private readonly AdminContextProviderInterface $context,
        private readonly NotificationEmailSender $notifications,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[AdminRoute('/version/page-reviews/{id}', name: 'page_reviews', options: ['methods' => ['GET', 'POST']])]
    public function pageReviews(Page $page, Request $request, #[CurrentUser] User $user): Response
    {
        if ($page->hasRedirection()) {
            throw $this->createNotFoundException();
        }

        $revision = $this->revisions->compute($page);
        $reviews = $this->entityManager->getRepository(PageReview::class);
        if ($request->isMethod('POST')) {
            if (! $this->isCsrfTokenValid('page-review-'.$page->id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ($revision !== $request->request->getString('revision')) {
                $this->addFlash('warning', $this->translator->trans('versionReviewRevisionChanged'));

                return $this->redirectToRoute('admin_page_reviews', ['id' => $page->id]);
            }

            $reviewer = $this->users->find($request->request->getInt('reviewer'));
            if (! $reviewer instanceof User || ! $this->eligibleReviewer($reviewer, $user)) {
                throw $this->createAccessDeniedException();
            }
            $existing = $reviews->findOneBy(['page' => $page, 'reviewer' => $reviewer, 'revision' => $revision]);
            if ($existing instanceof PageReview) {
                return $this->redirectToRoute('admin_page_review', ['id' => $existing->id]);
            }

            return $this->requestReview($page, $reviewer, $user, $revision);
        }

        return $this->render('@PushwordVersion/review_requests.html.twig', [
            'ea' => $this->context->getContext(),
            'page' => $page,
            'revision' => $revision,
            'reviewers' => array_filter($this->users->findBy([], ['email' => 'ASC']), fn (User $candidate): bool => $this->eligibleReviewer($candidate, $user)),
            'reviews' => $reviews->findBy(['page' => $page], ['id' => 'DESC']),
        ]);
    }

    #[AdminRoute('/version/page-review/{id}', name: 'page_review', options: ['methods' => ['GET', 'POST']])]
    public function review(PageReview $review, Request $request, #[CurrentUser] User $user): Response
    {
        $canRespond = $review->reviewer?->id === $user->id && PageReview::STATUS_PENDING === $review->status;
        if ($request->isMethod('POST')) {
            if (! $canRespond || ! $this->isCsrfTokenValid('page-review-response-'.$review->id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $status = $request->request->getString('decision');
            $note = trim($request->request->getString('note'));
            if (! \in_array($status, [PageReview::STATUS_REVIEWED, PageReview::STATUS_CHANGES], true)) {
                return new Response(status: Response::HTTP_BAD_REQUEST);
            }

            $review->status = $status;
            $review->response = $note;
            $review->answeredAt = new DateTimeImmutable();

            try {
                $this->entityManager->flush();
            } catch (OptimisticLockException $error) {
                throw new ConflictHttpException('This review has already been answered.', $error);
            }

            return $this->redirectToRoute('admin_page_review', ['id' => $review->id]);
        }

        $labels = ['mainContent' => 'versionMainContent', 'h1' => 'H1', 'title' => 'versionTitle', 'slug' => 'Slug', 'properties' => 'versionCustomProperties'];
        // Without a reference the text is read, not compared: only its body stands on both sides.
        $reference = [] === $review->reference ? ['mainContent' => $review->submitted['mainContent'] ?? ''] : $review->reference;

        return $this->render('@PushwordVersion/review.html.twig', [
            'ea' => $this->context->getContext(),
            'review' => $review,
            'changes' => $this->comparator->compare($review->page, $labels, $reference, $review->submitted),
            'canRespond' => $canRespond,
            'current' => $review->revision === $this->revisions->compute($review->page),
        ]);
    }

    private function requestReview(Page $page, User $reviewer, User $requester, string $revision): RedirectResponse
    {
        $previous = $this->versionner->pickComparisonVersion('page', (int) $page->id);
        $reference = null;
        $referenceEditor = null;
        if ($page->isPublished() && null !== $previous && ! str_ends_with($previous, '_'.$revision)) {
            $reference = new Page(false);
            $this->versionner->populate($reference, 'page', (int) $page->id, $previous);
            $referenceEditor = $this->versionner->editorOf('page', (int) $page->id, $previous);
        }

        $referenceIsLive = $page->isHoldPublication() && $reference instanceof Page && $reference->isPublished() && ! $reference->isHoldPublication();
        if ($page->isHoldPublication() && ! $referenceIsLive) {
            $reference = null;
        }

        $review = new PageReview(
            $page,
            $reviewer,
            $requester->email,
            $revision,
            $reference instanceof Page ? PageReview::snapshot($reference, $referenceEditor) : [],
            PageReview::snapshot($page, $page->editedBy?->getUserIdentifier()),
            $referenceIsLive,
        );
        $this->entityManager->persist($review);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $uniqueConstraintViolationException) {
            throw new ConflictHttpException('A request for this revision already exists.', $uniqueConstraintViolationException);
        }

        $url = $this->generateUrl('admin_page_review', ['id' => $review->id], UrlGeneratorInterface::ABSOLUTE_URL);
        $envelope = $this->notifications->resolveEnvelope(toConfigKey: [$reviewer->email], host: $page->host);
        $sent = $this->notifications->sendTemplated(
            $envelope,
            $this->translator->trans('versionReviewEmailSubject', locale: $reviewer->locale),
            '@PushwordVersion/review_email.html.twig',
            ['pageTitle' => strip_tags($page->h1 ?: $page->title), 'url' => $url, 'locale' => $reviewer->locale],
        );
        if (! $sent) {
            $this->addFlash('warning', $this->translator->trans('versionReviewNotificationFailed'));
        }

        return $this->redirectToRoute('admin_page_review', ['id' => $review->id]);
    }

    private function eligibleReviewer(User $candidate, User $requester): bool
    {
        return $candidate->id !== $requester->id
            && \in_array('ROLE_EDITOR', $this->roles->getReachableRoleNames($candidate->getRoles()), true);
    }
}
