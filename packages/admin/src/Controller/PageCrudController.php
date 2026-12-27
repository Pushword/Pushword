<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\ActionCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\EntityCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\TextAlign;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\CrudDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterCrudActionEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeCrudActionEvent;
use EasyCorp\Bundle\EasyAdminBundle\Exception\ForbiddenActionException;
use EasyCorp\Bundle\EasyAdminBundle\Factory\ActionFactory;
use EasyCorp\Bundle\EasyAdminBundle\Factory\FilterFactory;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Security\Permission;
use Exception;
use LogicException;
use Override;
use Pushword\Admin\Crud\PageCrudExtensionInterface;
use Pushword\Admin\Filter\PageHoldFilter;
use Pushword\Admin\Filter\PageSearchFilter;
use Pushword\Admin\Service\PageCalendar;
use Pushword\Admin\Service\PageViewUrlGenerator;
use Pushword\Core\Collaboration\DraftExchange;
use Pushword\Core\Controller\PageController;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\EditorNotice\TwigErrorMarker;
use Pushword\Core\Service\VariantManager;
use Pushword\Core\Utils\FlashBag;
use Pushword\Core\Utils\TwigErrorExtractor;
use Pushword\StaticGenerator\PushwordStaticGeneratorBundle;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/** @extends AbstractAdminCrudController<Page> */
class PageCrudController extends AbstractAdminCrudController
{
    protected const string FORM_FIELD_KEY = 'admin_page_form_fields';

    protected const bool CALENDAR_AVAILABLE = true;

    private const string REVISION_FIELD = '_pwRevision';

    private const string REVISION_HEADER = 'X-Pushword-Page-Revision';

    /**
     * @param iterable<PageCrudExtensionInterface> $extensions
     */
    public function __construct(
        private readonly PageViewUrlGenerator $pageViewUrlGenerator,
        private readonly PageController $pageController,
        private readonly PageRepository $pageRepo,
        private readonly TwigErrorExtractor $errorExtractor,
        #[AutowireIterator('pushword.admin.page_crud_extension')]
        private readonly iterable $extensions = [],
    ) {
    }

    #[Override]
    public static function getSubscribedServices(): array
    {
        return parent::getSubscribedServices() + [
            PageCalendar::class => PageCalendar::class,
            DraftExchange::class => DraftExchange::class,
        ];
    }

    public static function getEntityFqcn(): string
    {
        return Page::class;
    }

    #[Override]
    public function index(AdminContext $context): KeyValueStore|Response
    {
        $request = $context->getRequest();
        if (! static::CALENDAR_AVAILABLE || 'calendar' !== $request->query->getString('view')) {
            return parent::index($context);
        }

        $dispatcher = $this->container->get('event_dispatcher');
        $before = new BeforeCrudActionEvent($context);
        $dispatcher->dispatch($before);
        if ($before->isPropagationStopped()) {
            return $before->getResponse();
        }

        $entity = $context->getEntity();
        if (! $this->isGranted(Permission::EA_EXECUTE_ACTION, ['action' => Action::INDEX, 'entity' => null, 'entityFqcn' => $entity->getFqcn()])) {
            throw new ForbiddenActionException($context);
        }

        $crud = $context->getCrud();
        assert($crud instanceof CrudDto);
        $fields = new FieldCollection($this->configureFields(Crud::PAGE_INDEX));
        $filters = $this->container->get(FilterFactory::class)->create($crud->getFiltersConfig(), $fields, $entity);

        if ($request->query->getBoolean('calendarFeed')) {
            $search = $context->getSearch();
            assert($search instanceof SearchDto);
            $query = $this->createIndexQueryBuilder($search, $entity, $fields, $filters);
            $editUrl = $this->getAdminUrlGenerator()->unsetAll()->setController(static::class)->setAction(Action::EDIT);

            return $this->container->get(PageCalendar::class)->events(
                $request,
                $query,
                $entity,
                static fn (int $id): string => (clone $editUrl)->setEntityId($id)->generateUrl(),
            );
        }

        // The calendar needs EasyAdmin's filters and global actions, but no list rows or paginator.
        $response = $this->configureResponseParameters(KeyValueStore::new([
            'pageName' => Crud::PAGE_INDEX,
            'templateName' => 'crud/index',
            'calendarView' => true,
            'entities' => new EntityCollection(),
            'global_actions' => $this->container->get(ActionFactory::class)->processGlobalActions($crud->getActionsConfig())->getGlobalActions(),
            'batch_actions' => new ActionCollection(),
            'filters' => $filters,
        ]));
        $after = new AfterCrudActionEvent($context, $response);
        $dispatcher->dispatch($after);

        return $after->isPropagationStopped() ? $after->getResponse() : $response;
    }

    #[Override]
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $responseParameters = parent::configureResponseParameters($responseParameters);
        $responseParameters->set('calendarAvailable', static::CALENDAR_AVAILABLE);

        return $responseParameters;
    }

    /** @return FormBuilderInterface<Page> */
    #[Override]
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $page = $entityDto->getInstance();
        if (! $page instanceof Page) {
            return $builder;
        }

        $version = (string) $page->writeVersion;
        $builder->add(self::REVISION_FIELD, HiddenType::class, [
            'mapped' => false,
            'data' => $version,
            'attr' => ['data-pw-page-revision' => '', 'data-pw-server-revision' => $version],
        ]);
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($version): void {
            $form = $event->getForm();
            if ($version !== $form->get(self::REVISION_FIELD)->getData()) {
                $form->addError(new FormError($this->translator->trans('adminPageRevisionConflict')));
            }
        });

        return $builder;
    }

    #[Override]
    public function edit(AdminContext $context): KeyValueStore|Response
    {
        $request = $context->getRequest();
        $isShortcut = $request->isMethod('POST') && $request->headers->has('HX-Request');

        try {
            $response = parent::edit($context);
        } catch (OptimisticLockException) {
            if ($isShortcut) {
                return new Response(status: Response::HTTP_CONFLICT);
            }

            $this->addFlash('warning', $this->translator->trans('adminPageRevisionConflict'));

            return new RedirectResponse($request->getRequestUri(), Response::HTTP_SEE_OTHER);
        }

        if (! $isShortcut) {
            return $response;
        }

        $savedRevision = $response instanceof Response ? $response->headers->get(self::REVISION_HEADER) : null;
        if (null !== $savedRevision) {
            return new Response(status: Response::HTTP_NO_CONTENT, headers: [self::REVISION_HEADER => $savedRevision]);
        }

        $form = $response instanceof KeyValueStore ? $response->get('edit_form') : null;
        if ($form instanceof FormInterface) {
            $revision = $form->get(self::REVISION_FIELD);
            $current = $revision->getConfig()->getOption('data');

            return new Response(status: $revision->getData() === $current ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_CONFLICT);
        }

        return $response;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setDefaultSort(['updatedAt' => 'DESC', 'id' => 'DESC'])
            ->setPaginatorPageSize($this->getRequestedPageSize())
            ->addFormTheme('@pwAdmin/form/admin_form_theme.html.twig')
            ->addFormTheme('@PushwordAdminBlockEditor/editorjs_widget.html.twig')
            ->overrideTemplates([
                'crud/index' => '@pwAdmin/page/index.html.twig',
                'crud/edit' => '@pwAdmin/page/edit.html.twig',
            ]);
    }

    #[Override]
    public function configureActions(Actions $actions): Actions
    {
        $actions->update(Crud::PAGE_EDIT, Action::SAVE_AND_RETURN, static fn (Action $action): Action => $action->setLabel('adminPageSave'));

        $viewAction = Action::new('viewPage', 'adminPageViewLabel', 'fa fa-eye')
            ->linkToUrl($this->getPageUrl(...))
            ->setHtmlAttributes(['target' => '_blank', 'rel' => 'noopener']);

        $actions->add(Crud::PAGE_INDEX, $viewAction);

        $cloneAction = Action::new('clonePage', 'adminPageCloneLabel', 'fa fa-copy')
            ->linkToCrudAction('clonePage')
            ->setTemplatePath('@pwAdmin/crud/action_post.html.twig')
            ->renderAsForm();

        $actions->add(Crud::PAGE_INDEX, $cloneAction);

        $promoteVariantAction = Action::new('promoteVariant', 'adminPagePromoteVariantLabel', 'fa fa-arrow-up')
            ->linkToCrudAction('promoteVariant')
            ->setTemplatePath('@pwAdmin/crud/action_post.html.twig')
            ->renderAsForm()
            ->displayIf(static fn (Page $page): bool => $page->isVariant());

        $actions->add(Crud::PAGE_INDEX, $promoteVariantAction);
        $actions->add(Crud::PAGE_EDIT, $promoteVariantAction);

        foreach ($this->extensions as $extension) {
            $extension->configureActions($actions);
        }

        return $actions;
    }

    /** @param AdminContext<Page> $context */
    #[AdminRoute('/clone/{entityId}', name: 'clone_page', options: ['methods' => ['POST']])]
    public function clonePage(AdminContext $context, Request $request): Response
    {
        $page = $context->getEntity()->getInstance();
        assert($page instanceof Page);

        if (! $this->isCsrfTokenValid('admin_action_clonePage_'.$page->id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $clone = clone $page;
        $clone->slug = $page->slug.'-copy';
        $clone->publishedAt = null;

        $this->getEntityManager()->persist($clone);
        $this->getEntityManager()->flush();

        FlashBag::get($this->getRequest())?->add('success', $this->getTranslator()->trans('adminPageCloneSuccess'));

        $editUrl = $this->getAdminUrlGenerator()
            ->setController(static::class)
            ->setAction(Action::EDIT)
            ->setEntityId($clone->id)
            ->generateUrl();

        return $this->redirect($editUrl);
    }

    /** @param AdminContext<Page> $context */
    #[AdminRoute('/promote-variant/{entityId}', name: 'promote_variant', options: ['methods' => ['POST']])]
    public function promoteVariant(AdminContext $context, Request $request): Response
    {
        $page = $context->getEntity()->getInstance();
        assert($page instanceof Page);

        if (! $this->isCsrfTokenValid('admin_action_promoteVariant_'.$page->id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($page->isVariant()) {
            new VariantManager($this->getEntityManager())->promote($page);
            $this->getEntityManager()->flush();

            FlashBag::get($this->getRequest())?->add('success', $this->getTranslator()->trans('adminPagePromoteVariantSuccess'));
        }

        $editUrl = $this->getAdminUrlGenerator()
            ->setController(static::class)
            ->setAction(Action::EDIT)
            ->setEntityId($page->id)
            ->generateUrl();

        return $this->redirect($editUrl);
    }

    private function getAdminUrlGenerator(): AdminUrlGenerator
    {
        if (! isset($this->container)) {
            throw new LogicException('Container not available to generate admin URLs.');
        }

        /** @var AdminUrlGenerator $adminUrlGenerator */
        $adminUrlGenerator = $this->container->get(AdminUrlGenerator::class);

        return clone $adminUrlGenerator;
    }

    #[Override]
    public function createIndexQueryBuilder(
        SearchDto $searchDto,
        EntityDto $entityDto,
        FieldCollection $fields,
        FilterCollection $filters,
    ): QueryBuilder {
        $autocompleteContext = $searchDto->getRequest()->query->all(AssociationField::PARAM_AUTOCOMPLETE_CONTEXT);
        $isParentPageSearch = 'parentPage' === ($autocompleteContext['propertyName'] ?? null);

        if ($isParentPageSearch) {
            $query = trim($searchDto->getQuery());
            foreach ($this->apps->getHosts() as $host) {
                foreach ([$host.'/', 'https://'.$host.'/', 'http://'.$host.'/'] as $prefix) {
                    if (str_starts_with($query, $prefix)) {
                        $query = substr($query, \strlen($prefix));

                        break 2;
                    }
                }
            }

            $searchDto = new SearchDto(
                $searchDto->getRequest(),
                ['slug', 'h1'],
                trim($query, '/'),
                [],
                [],
                $searchDto->getAppliedFilters(),
                $searchDto->getSearchMode(),
            );
        }

        $queryBuilder = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);

        if ($isParentPageSearch) {
            if ('' !== $searchDto->getQuery()) {
                $queryBuilder
                    ->addSelect('CASE WHEN LOWER(entity.slug) = :parentPageQuery THEN 0 WHEN LOCATE(:parentPageQuery, LOWER(entity.slug)) = 1 THEN 1 ELSE 2 END AS HIDDEN parentPageRelevance')
                    ->setParameter('parentPageQuery', mb_strtolower($searchDto->getQuery()))
                    ->orderBy('parentPageRelevance', 'ASC');
            }

            $queryBuilder->addOrderBy('entity.slug', 'ASC')->addOrderBy('entity.id', 'ASC');
        }

        if ($this->hideRedirectionsFromIndex()) {
            $alias = $queryBuilder->getRootAliases()[0] ?? 'entity';

            $queryBuilder
                ->andWhere(sprintf('%s.mainContent NOT LIKE :redirectionPrefix', $alias))
                ->setParameter('redirectionPrefix', 'Location:%');
        }

        $queryBuilder->andWhere('entity.slug != :cheatsheetSlug')->setParameter('cheatsheetSlug', PageCheatSheetCrudController::CHEATSHEET_SLUG);

        return $queryBuilder;
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        if ($this->hasMultipleHosts()) {
            $filters->add(
                ChoiceFilter::new('host', 'adminPageHostLabel')
                    ->setChoices($this->getHostChoices())
                    ->setFormTypeOption('value_type_options.choice_translation_domain', false),
            );
        }

        $filters
            ->add(PageSearchFilter::new(['h1', 'title', 'slug'], 'adminPageH1Label'))
            ->add(TextFilter::new('tags', 'adminPageTagsSearchLabel'))
            ->add(TextFilter::new('slug', 'adminPageSlugLabel'))
            ->add(TextFilter::new('mainContent', 'adminPageMainContentLabel'));

        if (static::CALENDAR_AVAILABLE) {
            $filters->add(NullFilter::new('publishedAt', 'adminPagePublishedAtLabel')
                ->setChoiceLabels(t('adminCalendarUndated', domain: 'calendar'), 'adminPageCalendarDated'));
        }

        $localeChoices = $this->getLocaleChoices();
        if ([] !== $localeChoices) {
            $filters->add(
                ChoiceFilter::new('locale', 'adminPageLocaleLabel')
                    ->setChoices($localeChoices),
            );
        } else {
            $filters->add(TextFilter::new('locale', 'adminPageLocaleLabel'));
        }

        $filters
            ->add(TextFilter::new('name', 'adminPageNameLabel'))
            ->add(EntityFilter::new('parentPage', 'adminPageParentPageLabel'))
            ->add(
                ChoiceFilter::new('metaRobots', 'adminPageMetaRobotsLabel')
                    ->setChoices($this->getMetaRobotsChoices())
                    ->setFormTypeOption('value_type_options.choice_translation_domain', 'messages'),
            );

        if ($this->holdIsAvailable()) {
            $filters->add(PageHoldFilter::new('holdPublicationAt', 'adminPageHoldFilterLabel'));
        }

        foreach ($this->extensions as $extension) {
            $extension->configureFilters($filters);
        }

        $filters->add(TextFilter::new('customProperties', 'adminPageCustomPropertiesLabel'));

        return $filters;
    }

    #[Override]
    public function createEntity(string $entityFqcn): Page
    {
        $page = new Page();
        $this->setSubject($page);
        $this->initializeNewPage($page);

        return $page;
    }

    /**
     * @return iterable<FieldInterface|string>
     */
    #[Override]
    public function configureFields(string $pageName): iterable
    {
        if (Crud::PAGE_INDEX === $pageName) {
            yield from $this->getIndexFields();
        } else {
            yield from $this->getFormFieldsDefinition();
        }

        foreach ($this->extensions as $extension) {
            yield from $extension->configureFields($pageName);
        }
    }

    /**
     * @param Page $entityInstance
     */
    #[Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->setSubject($entityInstance);
        $this->syncAppContext($entityInstance);

        parent::persistEntity($entityManager, $entityInstance);

        $this->refreshPreview($entityInstance);
    }

    /**
     * @param Page $entityInstance
     */
    #[Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->setSubject($entityInstance);
        $this->syncAppContext($entityInstance);
        $this->keepEditMessageWhenItIsTheOnlyChange($entityManager, $entityInstance);

        $cursor = $this->getRequest()?->request->getString('_pwDraft') ?? '';
        $this->container->get(DraftExchange::class)->savePage(
            $entityInstance,
            $cursor,
            function () use ($entityManager, $entityInstance): void {
                parent::updateEntity($entityManager, $entityInstance);
            },
        );

        $this->refreshPreview($entityInstance);
    }

    /**
     * The edit-message box always renders empty ({@see \Pushword\Admin\FormField\PageEditMessageField}), so saving a
     * page without touching it submits '' over the message the previous edit left. When the
     * save carries a real edit that is right — the message described the state before it.
     * On its own it is a write nobody asked for: an UPDATE, a bumped `updatedAt`, and a
     * version whose whole content is the message going away. Restore it in that case.
     */
    private function keepEditMessageWhenItIsTheOnlyChange(EntityManagerInterface $entityManager, Page $page): void
    {
        if ('' !== $page->editMessage) {
            return;
        }

        $original = $entityManager->getUnitOfWork()->getOriginalEntityData($page);
        $previous = $original['editMessage'] ?? null;

        if (! \is_string($previous) || '' === $previous) {
            return;
        }

        $classMetadata = $entityManager->getClassMetadata(Page::class);

        foreach ($original as $field => $originalValue) {
            if ('editMessage' === $field) {
                continue;
            }

            // Original data also holds raw join columns (`main_image_id`) next to the
            // association they mirror, and collections Doctrine tracks on their own.
            if (! $classMetadata->hasField($field) && ! $classMetadata->isSingleValuedAssociation($field)) {
                continue;
            }

            if ($this->differsFromOriginal($classMetadata->getFieldValue($page, $field), $originalValue)) {
                return;
            }
        }

        $page->editMessage = $previous;
    }

    /**
     * Conservative on purpose: anything this cannot compare counts as a change, leaving
     * the save to behave as it always did.
     */
    private function differsFromOriginal(mixed $current, mixed $original): bool
    {
        if ($current instanceof DateTimeInterface && $original instanceof DateTimeInterface) {
            return $current->getTimestamp() !== $original->getTimestamp();
        }

        return $current !== $original;
    }

    private function getAction(): string
    {
        $currentRequest = $this->getRequest();
        $ea = $currentRequest?->request->all('ea') ?? [];

        $newForm = $ea['newForm'] ?? null;
        $editForm = $ea['editForm'] ?? null;

        $newFormAction = \is_array($newForm) ? ($newForm['btn'] ?? null) : null;
        $editFormAction = \is_array($editForm) ? ($editForm['btn'] ?? null) : null;
        $action = $newFormAction ?? $editFormAction ?? null;

        return \is_string($action) ? $action : '';
    }

    #[Override]
    protected function getRedirectResponseAfterSave(
        AdminContext $context,
        string $action
    ): RedirectResponse {
        $action = $this->getAction(); // fix because $action always return 'edit'
        $page = $context->getEntity()->getInstance();

        $target = Action::SAVE_AND_RETURN === $action ? $this->redirectToPage($context) : null;
        $response = $target ?? parent::getRedirectResponseAfterSave($context, $action);
        if ($page instanceof Page && $context->getRequest()->headers->has('HX-Request')) {
            $response->headers->set(self::REVISION_HEADER, (string) $page->writeVersion);
        }

        return $response;
    }

    public function getPageUrl(Page $page): string
    {
        return $this->pageViewUrlGenerator->generate($page);
    }

    private function redirectToPage(AdminContext $context): ?RedirectResponse // @phpstan-ignore missingType.generics
    {
        $page = $context->getEntity()->getInstance();
        if (! $page instanceof Page) {
            return null;
        }

        return new RedirectResponse($this->getPageUrl($page));
    }

    #[Override]
    public function detail(AdminContext $context): Response
    {
        return $this->redirectToPage($context) ?? throw new Exception('Page not found');
    }

    private function initializeNewPage(Page $page): void
    {
        if ('' === $page->locale) {
            $page->locale = $this->apps->get()->locale;
        }

        if ('' === $page->host) {
            $page->host = $this->apps->get()->getMainHost();
        }
    }

    private function refreshPreview(Page $page): void
    {
        $page->updatedAt = new DateTime();

        $flashBag = FlashBag::get($this->getRequest());

        if (! $flashBag instanceof FlashBagInterface) {
            return;
        }

        try {
            $response = $this->pageController->showPage($page);

            if (Response::HTTP_OK !== $response->getStatusCode()) {
                $flashBag->add('warning', $this->getTranslator()->trans('adminPageErrorGenerationFailed'));

                return;
            }

            $this->warnAboutDegradedContent($flashBag, (string) $response->getContent());
        } catch (RuntimeError|SyntaxError $runtimeError) {
            $flashBag->add(
                'warning',
                $this->getTranslator()->trans('adminPageErrorGenerationFailedWithDetails', [
                    '%error%' => $runtimeError->getRawMessage(),
                    '%excerpt%' => htmlentities($this->errorExtractor->getErrorExcerpt($runtimeError)),
                ]),
            );
        }
    }

    /**
     * A Twig error in editor content no longer 500s — it degrades to an invisible
     * marker ({@see TwigErrorMarker}) so `showPage()` returns 200. Surface it as an
     * edit-time flash so saving still tells the editor what silently broke,
     * mirroring the front-end badge (EditorNoticeListener) and the page scanner.
     * Broken images already have their own persistent banner (`pw_broken_images`).
     */
    private function warnAboutDegradedContent(FlashBagInterface $flashBag, string $html): void
    {
        if (! str_contains($html, 'pushword:twig-error')) {
            return;
        }

        $translator = $this->getTranslator();
        $label = $translator->trans('editorNoticeTwigError');
        $items = array_map(
            static fn (string $message): string => $label.' <code>'.htmlspecialchars($message).'</code>',
            TwigErrorMarker::extractMessages($html),
        );

        if ([] === $items) {
            return;
        }

        $flashBag->add('warning', $translator->trans('adminPageContentDegraded', [
            '%errors%' => implode('<br>', $items),
        ]));
    }

    /**
     * Whether a page can be "held": meaningful whenever the static-generator
     * bundle is installed, since both the full static export (`pw:static`) and
     * `cache: static` mode keep the previously generated file while a hold is set.
     */
    private function holdIsAvailable(): bool
    {
        return class_exists(PushwordStaticGeneratorBundle::class);
    }

    /**
     * @return iterable<FieldInterface|string>
     */
    private function getIndexFields(): iterable
    {
        yield DateTimeField::new('publishedAt', 'adminPagePublishedAtLabel')
            ->setSortable(true)
            ->setTemplatePath('@pwAdmin/components/published_toggle.html.twig');

        yield TextField::new('h1', 'adminPageH1Label')
            ->setTemplatePath('@pwAdmin/page/pageListTitleField.html.twig')
            ->setSortable(false);

        if ($this->holdIsAvailable()) {
            yield DateTimeField::new('holdPublicationAt', 'adminPageHoldLabel')
                ->setSortable(true)
                ->setTextAlign(TextAlign::CENTER)
                ->setTemplatePath('@pwAdmin/components/hold_toggle.html.twig');
        }

        yield $this->weightField();

        yield DateTimeField::new('updatedAt', 'adminPageUpdatedAtLabel')
            ->setSortable(true)
            ->setFormat('short');
    }

    /**
     * @return iterable<FieldInterface|string>
     */
    protected function getFormFieldsDefinition(): iterable
    {
        $instance = $this->getContext()?->getEntity()?->getInstance();
        $page = $instance instanceof Page ? $instance
            : $this->pageRepo->create($this->apps->getMainHost());
        $this->setSubject($page);

        $formFieldKey = static::FORM_FIELD_KEY;
        $fields = array_replace(
            [[], [], []],
            $this->adminFormFieldManager->getFormFields($this, $formFieldKey),
        );
        [$mainFields, $sidebarBlocks, $extraBlocks] = $fields;

        yield FormField::addColumn('col-12 col-xl-9 mainFields');
        yield FormField::addFieldset();
        yield from $this->adminFormFieldManager->getEasyAdminFields($mainFields, $this);

        if ([] !== $sidebarBlocks) {
            yield FormField::addColumn('col-12 col-xl-3 columnFields');
            foreach ($sidebarBlocks as $groupName => $block) {
                if (\is_string($groupName)) {
                    yield $this->buildSettingsFieldset($groupName, $block);
                }

                $blockFields = $this->normalizeBlock($block);
                yield from $this->adminFormFieldManager->getEasyAdminFields($blockFields, $this);
            }
        }

        if ([] !== $extraBlocks) {
            yield FormField::addColumn('col-12 extraFields');
            yield FormField::addFieldset('adminPageExtraLabel');
            foreach ($extraBlocks as $block) {
                $blockFields = $this->normalizeBlock($block);
                yield from $this->adminFormFieldManager->getEasyAdminFields($blockFields, $this);
            }
        }
    }

    #[Override]
    protected function getEntityTypeIdentifier(): string
    {
        return 'page';
    }

    /**
     * @return array<string, string>
     */
    private function getLocaleChoices(): array
    {
        $choices = [];
        foreach ($this->apps->getAll() as $app) {
            foreach ($app->getLocales() as $locale) {
                $choices[$locale] = $locale;
            }
        }

        ksort($choices);

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function getMetaRobotsChoices(): array
    {
        return [
            'adminPageMetaRobotsChoiceNoIndex' => 'noindex',
        ];
    }

    protected function hideRedirectionsFromIndex(): bool
    {
        return true;
    }

    #[Route(path: '/admin/page/{id}/toggle-published', name: 'pushword_page_toggle_publish', methods: ['POST'])]
    public function togglePublished(Request $request, Page $page): Response
    {
        $token = (string) $request->request->get('_token');

        if (! $this->isCsrfTokenValid($this->getPublishedToggleTokenId($page), $token)) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $shouldPublish = $this->normalizePublishedState((string) $request->request->get('published'));

        $page->publishedAt = $shouldPublish ? new DateTime() : null;

        $this->getEntityManager()->flush();

        return new Response($this->adminFormFieldManager->twig->render('@pwAdmin/components/published_toggle.html.twig', [
            'entity' => ['instance' => $page],
            'value' => $page->publishedAt,
            'field' => null,
        ]));
    }

    #[Route(path: '/admin/page/{id}/toggle-hold', name: 'pushword_page_toggle_hold', methods: ['POST'])]
    public function toggleHold(Request $request, Page $page): Response
    {
        $token = (string) $request->request->get('_token');

        if (! $this->isCsrfTokenValid($this->getHoldToggleTokenId($page), $token)) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $page->setHoldPublication('1' === (string) $request->request->get('hold'));

        $this->getEntityManager()->flush();

        return new Response($this->adminFormFieldManager->twig->render('@pwAdmin/components/hold_toggle.html.twig', [
            'entity' => ['instance' => $page],
        ]));
    }

    private function getHoldToggleTokenId(Page $page): string
    {
        return sprintf('page_toggle_hold_%d', $page->id ?? 0);
    }

    #[Route(path: '/admin/page/{id}/inline-update', name: 'pushword_page_inline_update', methods: ['POST'])]
    public function inlineUpdate(Request $request, Page $page): Response
    {
        $token = (string) $request->request->get('_token');

        if (! $this->isCsrfTokenValid($this->getInlineTokenId($page), $token)) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $field = trim((string) $request->request->get('field', ''));
        $value = (string) $request->request->get('value', '');

        if ('' === $field || ! $this->applyInlineUpdate($page, $field, $value)) {
            return new Response('Field not editable.', Response::HTTP_BAD_REQUEST);
        }

        $this->getEntityManager()->flush();

        $template = 'weight' === $field
            ? '@pwAdmin/components/weight_inline_field.html.twig'
            : '@pwAdmin/page/pageListTitleField.html.twig';

        return new Response($this->adminFormFieldManager->twig->render($template, [
            'entity' => ['instance' => $page],
            'value' => 'weight' === $field ? $page->weight : null,
            'field' => 'weight' === $field ? $this->weightField()->getAsDto() : null,
        ]));
    }

    private function weightField(): IntegerField
    {
        return IntegerField::new('weight', 'adminPageWeightLabel')
            ->setSortable(true)
            ->setHelp('adminPageWeightHelp')
            ->setTemplatePath('@pwAdmin/components/weight_inline_field.html.twig');
    }

    private function applyInlineUpdate(Page $page, string $field, string $value): bool
    {
        return match ($field) {
            'tags' => $this->updateTags($page, $value),
            'weight' => $page->setWeight($value),
            default => false,
        };
    }

    private function updateTags(Page $page, string $value): bool
    {
        $page->setTags($value);

        return true;
    }
}
