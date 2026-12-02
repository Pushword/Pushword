<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Pushword\Core\Controller\PageController;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\RequestContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\LocaleSwitcher;

#[IsGranted('ROLE_EDITOR')]
final class PagePreviewController extends AbstractController
{
    #[Route('/admin/page/{id}/preview', name: 'pushword_page_preview', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function preview(
        Page $page,
        Request $request,
        EntityManagerInterface $entityManager,
        PageController $controller,
        RequestContext $context,
        LocaleSwitcher $locales,
    ): JsonResponse {
        if (! $this->isCsrfTokenValid('page-preview-'.$page->id, $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException();
        }

        $data = $request->getPayload();
        // The layout can use the existing page ID and relations, including child
        // pages and translations. Doctrine must never write the preview fields.
        $entityManager->detach($page);
        $page->mainContent = $data->getString('mainContent', $page->mainContent);
        $page->h1 = $data->getString('h1', $page->h1);
        $page->title = $data->getString('title', $page->title);

        $context->switchSite($page);
        $context->setRequestContext($page->host, 'pushword_page', $page->getRealSlug());

        $locale = $context->getLocale();
        $request->setLocale($locale);

        $html = $locales->runWithLocale($locale, static fn (): string|false => $controller->showPage($page)->getContent());
        $response = new JsonResponse(['html' => $html]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
