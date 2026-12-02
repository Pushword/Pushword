<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Pushword\Admin\Service\TranslationReview;
use Pushword\Core\Entity\Page;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class TranslationReviewController extends AbstractController
{
    public function __construct(private readonly TranslationReview $reviews)
    {
    }

    #[AdminRoute(path: '/translation-review', name: 'translation_review', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $options = $this->reviews->options();
        $sourceKey = $request->query->getString('source', array_key_first($options) ?? '');
        $requestedTargets = $request->query->all('targets');
        $targets = array_filter($options, static fn (string $key): bool => \in_array($key, $requestedTargets, true), \ARRAY_FILTER_USE_KEY);
        unset($targets[$sourceKey]);

        $search = trim($request->query->getString('q'));
        $page = max(1, min(intdiv(\PHP_INT_MAX, TranslationReview::PAGE_SIZE), $request->query->getInt('page', 1)));
        $result = ! isset($options[$sourceKey]) || [] === $targets
            ? ['rows' => [], 'hasNext' => false]
            : $this->reviews->list($options[$sourceKey], $targets, $search, ($page - 1) * TranslationReview::PAGE_SIZE);

        return $this->render('@pwAdmin/page/translation_review.html.twig', [
            'options' => $options,
            'sourceKey' => $sourceKey,
            'targets' => $targets,
            'rows' => $result['rows'],
            'hasNext' => $result['hasNext'],
            'page' => $page,
            'filters' => ['source' => $sourceKey, 'targets' => array_keys($targets), 'q' => $search],
        ]);
    }

    #[AdminRoute(
        path: '/translation-review/{sourceId}/{translationId}',
        name: 'translation_review_mark',
        options: ['methods' => ['POST'], 'requirements' => ['sourceId' => '\d+', 'translationId' => '\d+']],
    )]
    public function mark(
        Request $request,
        #[MapEntity(id: 'sourceId')]
        Page $source,
        #[MapEntity(id: 'translationId')]
        Page $translation,
    ): RedirectResponse {
        if (! $this->isCsrfTokenValid('translation-review-'.$source->id.'-'.$translation->id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (! $source->translations->contains($translation) || $source->hasRedirection() || $translation->hasRedirection()) {
            throw $this->createNotFoundException();
        }

        $fingerprint = $request->request->getString('fingerprint');
        if (TranslationReview::fingerprint($source) === $fingerprint) {
            try {
                $this->reviews->markReviewed($source, $translation, $fingerprint);
                $this->addFlash('success', 'adminTranslationReviewMarked');
            } catch (UniqueConstraintViolationException) {
                // A concurrent first review won the insert. Reload its result.
                $this->addFlash('warning', 'adminTranslationReviewRefresh');
            }
        } else {
            $this->addFlash('warning', 'adminTranslationReviewRefresh');
        }

        return $this->redirectToRoute('admin_translation_review', $request->query->all(), Response::HTTP_SEE_OTHER);
    }
}
