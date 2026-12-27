<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use Doctrine\ORM\OptimisticLockException;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use LogicException;
use Override;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\EmailBlock;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @template T of Automation|Campaign|EmailBlock
 *
 * @extends AbstractCrudController<T>
 */
abstract class RevisionedNewsletterCrudController extends AbstractCrudController
{
    private const string REVISION_FIELD = '_pwRevision';

    public function __construct(
        protected readonly TranslatorInterface $translator,
        private readonly string $revisionHeader,
        private readonly string $revisionConflict,
    ) {
    }

    #[Override]
    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        $response = parent::getRedirectResponseAfterSave($context, $action);
        if (Action::EDIT === $action && $context->getRequest()->headers->has('HX-Request')) {
            $response->headers->set($this->revisionHeader, $this->revision($context->getEntity()));
        }

        return $response;
    }

    /** @return FormBuilderInterface<mixed> */
    #[Override]
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $version = $this->revision($entityDto);
        $builder->add(self::REVISION_FIELD, HiddenType::class, [
            'mapped' => false,
            'data' => $version,
            'attr' => ['data-pw-draft-revision' => $this->revisionHeader],
        ]);
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($version): void {
            $form = $event->getForm();
            if ($version !== $form->get(self::REVISION_FIELD)->getData()) {
                $form->addError(new FormError($this->translator->trans($this->revisionConflict)));
            }
        });

        return $builder;
    }

    #[Override]
    public function edit(AdminContext $context): KeyValueStore|Response
    {
        $request = $context->getRequest();
        $shortcut = $request->isMethod(Request::METHOD_POST) && $request->headers->has('HX-Request');

        try {
            $response = parent::edit($context);
        } catch (OptimisticLockException) {
            if ($shortcut) {
                return new Response(status: Response::HTTP_CONFLICT);
            }

            $this->addFlash('warning', $this->revisionConflict);

            return new RedirectResponse($request->getRequestUri(), Response::HTTP_SEE_OTHER);
        }

        if (! $shortcut) {
            return $response;
        }

        $savedRevision = $response instanceof Response ? $response->headers->get($this->revisionHeader) : null;
        if (null !== $savedRevision) {
            return new Response(status: Response::HTTP_NO_CONTENT, headers: [$this->revisionHeader => $savedRevision]);
        }

        $form = $response instanceof KeyValueStore ? $response->get('edit_form') : null;
        if ($form instanceof FormInterface) {
            $revision = $form->get(self::REVISION_FIELD);

            return new Response(status: $revision->getData() === $revision->getConfig()->getOption('data')
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : Response::HTTP_CONFLICT);
        }

        return $response;
    }

    /** @param EntityDto<T> $entity */
    private function revision(EntityDto $entity): string
    {
        $content = $entity->getInstance() ?? throw new LogicException('A saved newsletter record is required.');

        return (string) $content->version;
    }
}
