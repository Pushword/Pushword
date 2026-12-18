<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Pushword\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class ListPinController extends AbstractController
{
    #[Route('/admin/list-pin/{list}/{id}', name: 'pushword_admin_list_pin', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function __invoke(string $list, int $id, Request $request, #[CurrentUser] User $user, EntityManagerInterface $entityManager): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('list_pin_'.$list.'_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $pinned = $request->request->getBoolean('pinned');
        $user->setListPin($list, $id, $pinned);
        $entityManager->flush();

        $query = $request->query->all();
        if ($pinned && [] === $request->query->all('sort')) {
            unset($query['page']);
        }

        return $this->redirectToRoute($list, $query, Response::HTTP_SEE_OTHER);
    }
}
