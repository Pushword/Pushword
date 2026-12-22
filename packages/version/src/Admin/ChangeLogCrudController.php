<?php

declare(strict_types=1);

namespace Pushword\Version\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Override;
use Pushword\Version\Change\ChangeRestorer;
use Pushword\Version\Entity\ChangeLog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Accounts, tokens and bank details pass through this journal, and restoring a row can
 * give back a role: super admins only.
 *
 * @extends AbstractCrudController<ChangeLog>
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class ChangeLogCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ChangeRestorer $restorer,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ChangeLog::class;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('versionChangeLog')
            ->setEntityLabelInPlural('versionChangeLog')
            ->setPageTitle(Crud::PAGE_INDEX, 'versionChangeLog')
            ->setPageTitle(Crud::PAGE_DETAIL, 'versionChangeLog')
            ->setDefaultSort(['id' => 'DESC'])
            ->setSearchFields(['label', 'subjectId', 'actor'])
            ->setPaginatorPageSize(50);
    }

    #[Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add('type')->add('subjectId')->add('action')->add('actor')->add('route')->add('createdAt');
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        yield DateTimeField::new('createdAt', 'versionDate');
        yield TextField::new('type', 'versionLogType')
            ->formatValue(static fn (string $value, ChangeLog $log): string => $log->shortType());
        yield TextField::new('subjectId', 'ID');
        yield TextField::new('label', 'versionLogEntity');
        yield TextField::new('action', 'versionAction')
            ->formatValue(fn (string $value): string => $this->translator->trans('versionLogAction'.ucfirst($value)));
        yield TextField::new('actor', 'versionEditor');
        yield TextField::new('route', 'versionChangeRoute')->onlyOnDetail();
        $log = $this->getContext()?->getEntity()->getInstance();
        if (Crud::PAGE_DETAIL === $pageName && $log instanceof ChangeLog) {
            yield Field::new('changes', 'versionReviewChanges')
                ->setTemplatePath('@PushwordVersion/field/changes.html.twig')
                ->setCustomOption('restorable', $this->restorer->canRestore($log));
        }
    }

    /** Exact values, which the HTML of the detail page does not preserve. */
    #[AdminRoute(path: '/{id}/data', name: 'data', options: ['methods' => ['GET'], 'requirements' => ['id' => '\d+']])]
    public function data(ChangeLog $log): JsonResponse
    {
        return new JsonResponse([
            'id' => $log->id,
            'type' => $log->type,
            'subjectId' => $log->subjectId,
            'action' => $log->action,
            'label' => $log->label,
            'actor' => $log->actor,
            'createdAt' => $log->createdAt->format(\DATE_ATOM),
            'restorable' => $this->restorer->canRestore($log),
            'csrf' => $this->container->get('security.csrf.token_manager')->getToken($this->restoreTokenId($log))->getValue(),
            'changes' => (object) array_map(static fn (array $pair): array => ['before' => $pair[0], 'after' => $pair[1]], $log->changes()),
        ]);
    }

    #[AdminRoute(path: '/{id}/restore', name: 'restore', options: ['methods' => ['POST'], 'requirements' => ['id' => '\d+']])]
    public function restore(ChangeLog $log, Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid($this->restoreTokenId($log), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $restored = $this->restorer->restore($log);
        $this->addFlash($restored ? 'success' : 'warning', $this->translator->trans($restored ? 'versionChangeRestored' : 'versionChangeConflict'));

        return $this->redirectToRoute('admin_change_log_index', status: Response::HTTP_SEE_OTHER);
    }

    /** Also built by field/changes.html.twig. */
    private function restoreTokenId(ChangeLog $log): string
    {
        return 'change-restore-'.$log->id;
    }
}
