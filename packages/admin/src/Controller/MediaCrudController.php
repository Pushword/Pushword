<?php

declare(strict_types=1);

namespace Pushword\Admin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\ActionGroup;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Override;
use Pushword\Admin\Filter\MediaDimensionIntFilter;
use Pushword\Admin\Filter\MediaPageTagFilter;
use Pushword\Admin\Filter\MediaSearchFilter;
use Pushword\Admin\Filter\MediaTagFilter;
use Pushword\Admin\Filter\MediaUsageFilter;
use Pushword\Core\Entity\Media;
use Pushword\Core\Event\MediaPreRemoveEvent;
use Pushword\Core\Image\ImageRotator;
use Pushword\Core\Image\License\MediaLicense;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\MediaUsageRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Utils\FlashBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\Translation\t;

/** @extends AbstractAdminCrudController<Media> */
class MediaCrudController extends AbstractAdminCrudController
{
    private const string VIEW_TABLE = 'table';

    private const string VIEW_MOSAIC = 'mosaic';

    private const string VIEW_SESSION_KEY = 'pw_media_view';

    private const string REUSED_MEDIA_REQUEST_KEY = '_pw_reused_media';

    public function __construct(
        private readonly MediaRepository $mediaRepo,
        private readonly MediaUsageRepository $mediaUsageRepo,
        private readonly PageRepository $pageRepository,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly ImageRotator $imageRotator,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Media::class;
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        if (Crud::PAGE_INDEX === $pageName) {
            yield from $this->getIndexFields();

            return;
        }

        $instance = $this->getContext()?->getEntity()?->getInstance();
        $this->setSubject($instance instanceof Media ? $instance : new Media());

        $fields = array_replace(
            [[], [], []],
            $this->adminFormFieldManager->getFormFields($this, 'admin_media_form_fields'),
        );
        [$mediaFields, $paramBlocks, $previewBlocks] = $fields;

        yield FormField::addColumn('col-12 col-lg-7 mainFields');
        yield FormField::addFieldset();
        yield from $this->adminFormFieldManager->getEasyAdminFields($mediaFields, $this);

        if ([] !== $paramBlocks) {
            yield FormField::addColumn('col-12 col-lg-5 columnFields');
            yield FormField::addFieldset();
            foreach ($paramBlocks as $groupName => $block) {
                if (\is_string($groupName)) {
                    yield $this->buildSettingsFieldset($groupName, $block);
                }

                $classes = $this->normalizeBlock($block);
                yield from $this->adminFormFieldManager->getEasyAdminFields($classes, $this);
            }
        }

        if ([] !== $previewBlocks) {
            yield FormField::addColumn('col-12 extraFields');
            yield FormField::addFieldset('adminMediaPreviewLabel');
            foreach ($previewBlocks as $block) {
                $classes = $this->normalizeBlock($block);
                yield from $this->adminFormFieldManager->getEasyAdminFields($classes, $this);
            }
        }
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('adminLabelMedia')
            ->setEntityLabelInPlural('adminLabelMedias')
            ->setSearchFields(['alt', 'fileName', 'altSearch', 'tags'])
            ->setDefaultSort(['updatedAt' => 'DESC'])
            ->setFormOptions(['attr' => ['class' => 'pw-compact-form']])
            // Renders a named sidebar block as a collapsible accordion; without it the
            // fieldset header shows and its body stays display:none forever.
            ->addFormTheme('@pwAdmin/form/admin_form_theme.html.twig')
            ->overrideTemplates([
                'crud/index' => '@pwAdmin/media/index.html.twig',
                'crud/edit' => '@pwAdmin/media/edit.html.twig',
            ])
            ->showEntityActionsInlined();
    }

    #[Override]
    public function configureActions(Actions $actions): Actions
    {
        $deleteLabel = t('action.delete', domain: 'EasyAdminBundle');
        $delete = Action::new(Action::DELETE, $deleteLabel, 'internal:delete')
            ->linkToCrudAction(Action::DELETE)
            ->asDangerAction()
            ->askConfirmation(buttonLabel: $deleteLabel);

        return $actions->add(Crud::PAGE_EDIT, ActionGroup::new('mediaActions', t('action.entity_actions', domain: 'EasyAdminBundle'))
            ->addAction($delete));
    }

    /** @param AdminContext<Media> $context */
    #[AdminRoute('/rotate-left/{entityId}', name: 'rotate_left', options: ['methods' => ['POST']])]
    public function rotateLeft(AdminContext $context, Request $request): Response
    {
        return $this->rotate($context, $request, 270, 'rotateLeft');
    }

    /** @param AdminContext<Media> $context */
    #[AdminRoute('/rotate-right/{entityId}', name: 'rotate_right', options: ['methods' => ['POST']])]
    public function rotateRight(AdminContext $context, Request $request): Response
    {
        return $this->rotate($context, $request, 90, 'rotateRight');
    }

    /** @param AdminContext<Media> $context */
    private function rotate(AdminContext $context, Request $request, int $degrees, string $action): Response
    {
        $media = $context->getEntity()->getInstance();
        assert($media instanceof Media);

        if (! $this->isCsrfTokenValid('admin_action_'.$action.'_'.$media->id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($media->isImage()) {
            $this->imageRotator->rotate($media, $degrees);
            $this->getEntityManager()->flush();

            FlashBag::get($this->getRequest())?->add('success', $this->getTranslator()->trans('adminMediaRotateSuccess'));
        }

        return $this->redirect($this->editUrl($media));
    }

    private function editUrl(Media $media): string
    {
        $editUrl = clone $this->adminUrlGenerator;

        return $editUrl->setController(self::class)->setAction(Action::EDIT)->setEntityId($media->id)->generateUrl();
    }

    #[Override]
    public function createIndexQueryBuilder(
        SearchDto $searchDto,
        EntityDto $entityDto,
        FieldCollection $fields,
        FilterCollection $filters,
    ): QueryBuilder {
        $queryBuilder = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);

        $alias = $queryBuilder->getRootAliases()[0] ?? 'entity';
        $queryBuilder
            ->andWhere(sprintf('%s.hiddenFromAdmin = :notHidden', $alias))
            ->setParameter('notHidden', false);

        return $queryBuilder;
    }

    #[Override]
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $responseParameters = parent::configureResponseParameters($responseParameters);
        $context = $this->getContext();

        if (! $context instanceof AdminContext) {
            return $responseParameters;
        }

        if (Crud::PAGE_INDEX === $context->getCrud()?->getCurrentPage()) {
            $mediaView = $this->resolveMediaView($context->getRequest());
            $responseParameters->set('mediaView', $mediaView);

            // Only the table layout has inline tag inputs to suggest into. The
            // mosaic is the default, so computing the list unconditionally meant
            // scanning every media on the request that had no use for it.
            if (self::VIEW_TABLE === $mediaView) {
                $responseParameters->set('all_tags', $this->mediaRepo->getAllTags());
            }

            return $responseParameters;
        }

        if (Crud::PAGE_EDIT !== $context->getCrud()?->getCurrentPage()) {
            return $responseParameters;
        }

        $entity = $context->getEntity()->getInstance();
        if (! $entity instanceof Media) {
            return $responseParameters;
        }

        if ('' === $entity->getFileName()) {
            return $responseParameters;
        }

        $responseParameters->set('media_preview_html', $this->renderMediaPreview($entity));

        $relatedPages = $this->pageRepository->getPagesUsingMedia($entity);
        if ([] !== $relatedPages) {
            $responseParameters->set(
                'media_related_pages_html',
                $this->renderView('@pwAdmin/media/media_show.relatedPages.html.twig', [
                    'related_pages' => $relatedPages,
                    'usage_sources' => $this->mediaUsageRepo->findSourcesByPageForMedia((int) $entity->id),
                    'page_tags' => $entity->pageTags,
                ]),
            );
        }

        return $responseParameters;
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        $filters->add(BooleanFilter::new('hiddenFromAdmin', 'adminMediaHiddenFromAdminLabel'));
        $filters->add(MediaSearchFilter::new($this->mediaRepo, 'adminMediaAltLabel'));

        $needsMimeChoices = $this->needsFilterChoices('mimeType') || $this->needsFilterChoices('ratioLabel');
        $available = $needsMimeChoices ? $this->getAvailableMimeTypes() : ['mimeType' => [], 'ratioLabel' => [], 'dimensions' => []];
        $mimeChoices = $this->formatChoiceList($available['mimeType']);
        if ([] !== $mimeChoices) {
            $filters->add(
                ChoiceFilter::new('mimeType', 'adminMediaFiletypeLabel')
                    ->setChoices($mimeChoices)
                    ->canSelectMultiple(),
            );
        }

        $ratioChoices = $this->formatChoiceList($available['ratioLabel']);
        if ([] !== $ratioChoices) {
            $filters->add(
                ChoiceFilter::new('ratioLabel', 'adminPaginationRatioLabelLabel')
                    ->setChoices($ratioChoices)
                    ->canSelectMultiple(),
            );
        }

        $filters->add(MediaDimensionIntFilter::new('adminMediaDimensionsIntFilterLabel'));

        // A real column, so a plain ChoiceFilter — the point of denormalizing it out
        // of the JSON customProperties. Answers "what is still unlicensed" and "did
        // the backfill do what I think".
        $filters->add(
            ChoiceFilter::new('licenseState', 'adminMediaLicenseStateLabel')
                ->setChoices([
                    'adminMediaLicenseStateNone' => MediaLicense::STATE_NONE,
                    'adminMediaLicenseStateSeeded' => MediaLicense::STATE_SEEDED,
                    'adminMediaLicenseStateOverridden' => MediaLicense::STATE_OVERRIDDEN,
                    'adminMediaLicenseStateThirdParty' => MediaLicense::STATE_THIRD_PARTY,
                ])
                ->canSelectMultiple(),
        );

        if ($this->needsFilterChoices('tags') && [] !== $this->mediaRepo->getMediaTags()) {
            $filters->add(
                MediaTagFilter::new($this->mediaRepo, 'adminMediaTagsLabel'),
            );
        }

        // Its own filter, not extra choices in the one above: a tag somebody put on
        // the media and a tag the pages using it happen to carry answer different
        // questions, and merging them would make neither answerable.
        if ($this->needsFilterChoices('pageTags') && [] !== $this->mediaRepo->getMediaPageTags()) {
            $filters->add(
                MediaPageTagFilter::new($this->mediaRepo, 'adminMediaPageTagsLabel'),
            );
        }

        $filters->add(MediaUsageFilter::new($this->mediaRepo, 'adminMediaUsageLabel'));

        return $filters;
    }

    private function needsFilterChoices(string $property): bool
    {
        $request = $this->getRequest();
        if (! $request instanceof Request) {
            return true;
        }

        $controller = $request->attributes->get(EA::CRUD_CONTROLLER_FQCN, $request->query->get(EA::CRUD_CONTROLLER_FQCN));
        $action = $request->attributes->get(EA::CRUD_ACTION, $request->query->get(EA::CRUD_ACTION));

        // The index fetches the filter form separately. Association links also
        // configure this CRUD while another controller's form is rendering.
        return \is_string($controller) && is_a($controller, self::class, true)
            && ('renderFilters' === $action || \array_key_exists($property, $request->query->all(EA::FILTERS)));
    }

    /**
     * @return array{mimeType: string[], ratioLabel: string[], dimensions: string[]}
     */
    public function getAvailableMimeTypes(): array
    {
        return $this->mediaRepo->getMimeTypesAndRatio();
    }

    private function renderMediaPreview(Media $media): string
    {
        if (! $media->isImage()) {
            return $this->renderView('@pwAdmin/media/media_show.preview.html.twig', [
                'media' => $media,
            ]);
        }

        $hash = $media->getHash();
        if (\is_resource($hash)) {
            $hash = stream_get_contents($hash, offset: 0);
        }

        return $this->renderView('@pwAdmin/media/media_show.preview_image.html.twig', [
            'media' => $media,
            'preview_version' => \is_string($hash) ? bin2hex($hash) : '',
            'rotate_left_url' => $this->rotateUrl($media, 'rotateLeft'),
            'rotate_right_url' => $this->rotateUrl($media, 'rotateRight'),
        ]);
    }

    private function rotateUrl(Media $media, string $action): string
    {
        $url = clone $this->adminUrlGenerator;

        return $url->setController(self::class)->setAction($action)->setEntityId($media->id)->generateUrl();
    }

    /**
     * @return iterable<FieldInterface|string>
     */
    private function getIndexFields(): iterable
    {
        yield TextField::new('alt', 'adminMediaAltLabel')
            ->setSortable(true);
        yield TextField::new('mimeType', 'adminMediaFiletypeLabel')
            ->setSortable(true);
        yield TextField::new('licenseState', 'adminMediaLicenseStateLabel')
            ->setSortable(true);
        yield DateTimeField::new('updatedAt', 'adminPageUpdatedAtLabel')
            ->setSortable(true);
    }

    /**
     * @param string[] $values
     *
     * @return array<string, string>
     */
    private function formatChoiceList(array $values): array
    {
        if ([] === $values) {
            return [];
        }

        $values = array_values(array_unique($values));

        /** @var array<string, string> $choices */
        $choices = array_combine($values, $values);

        return $choices;
    }

    /**
     * Which layout the media list renders in. Mosaic is the default — media is what you
     * scan, not what you read — and an explicit choice sticks for the rest of the session,
     * so walking away from the list and back does not silently reset it.
     *
     * The picker embeds this list and always asks for mosaic, so it must not overwrite
     * the preference the editor set for themselves.
     */
    private function resolveMediaView(?Request $request): string
    {
        if (! $request instanceof Request || ! $request->hasSession()) {
            return self::VIEW_MOSAIC;
        }

        $session = $request->getSession();
        $requested = $request->query->get('view');

        if (null === $requested || '' === $requested) {
            return $this->normalizeMediaView($session->get(self::VIEW_SESSION_KEY));
        }

        $view = $this->normalizeMediaView($requested);

        if (! $request->query->getBoolean('pwMediaPicker')) {
            $session->set(self::VIEW_SESSION_KEY, $view);
        }

        return $view;
    }

    /** There are two layouts; anything else — a stale session value, a hand-typed URL — is mosaic. */
    private function normalizeMediaView(mixed $value): string
    {
        return self::VIEW_TABLE === $value ? self::VIEW_TABLE : self::VIEW_MOSAIC;
    }

    /**
     * Delete and batch delete both come through here: a media an app refuses to lose
     * is kept and said so, and the rest of the batch still goes.
     */
    #[Override]
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $event = $this->container->get('event_dispatcher')
            ->dispatch(new MediaPreRemoveEvent($entityInstance), MediaPreRemoveEvent::NAME);
        if ($event->isRefused()) {
            // Flashes are rendered raw, and a reason comes from whatever listener wrote it.
            FlashBag::get($this->getRequest())?->add('danger', $this->getTranslator()->trans('adminMediaRemovalRefused', [
                '%fileName%' => htmlspecialchars($entityInstance->getFileName()),
                '%reasons%' => htmlspecialchars(implode(' ', $event->getReasons())),
            ]));

            return;
        }

        parent::deleteEntity($entityManager, $entityInstance);
    }

    /**
     * An upload whose bytes the library already holds is not stored twice, as the block
     * editor and the API already refused: the existing media is kept and opened instead.
     */
    #[Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $duplicate = null === $entityInstance->getMediaFile() ? null : $this->mediaRepo->findDuplicate($entityInstance);
        if (! $duplicate instanceof Media) {
            parent::persistEntity($entityManager, $entityInstance);

            return;
        }

        $this->getRequest()?->attributes->set(self::REUSED_MEDIA_REQUEST_KEY, $duplicate);
        // Flashes are rendered raw, and an alt is whatever an editor typed.
        FlashBag::get($this->getRequest())?->add('warning', $this->getTranslator()->trans('adminMediaReusedDuplicate', [
            '%name%' => htmlspecialchars($duplicate->getAlt()),
        ]));
    }

    #[Override]
    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        $request = $context->getRequest();
        $isPickerContext = $request->query->getBoolean('pwMediaPicker');
        $reusedMedia = $request->attributes->get(self::REUSED_MEDIA_REQUEST_KEY);
        $entity = $reusedMedia instanceof Media ? $reusedMedia : $context->getEntity()->getInstance();

        if ($reusedMedia instanceof Media && ! $isPickerContext) {
            return $this->redirect($this->editUrl($reusedMedia));
        }

        if (! $isPickerContext || ! $entity instanceof Media || Action::NEW !== $action) {
            return parent::getRedirectResponseAfterSave($context, $action);
        }

        $adminUrlGenerator = clone $this->adminUrlGenerator;
        $adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->set('view', 'mosaic')
            ->set('pwMediaPicker', '1')
            ->set('pwMediaPickerSelect', (string) $entity->id);

        $fieldId = $request->query->get('pwMediaPickerFieldId');
        if (\is_string($fieldId) && '' !== $fieldId) {
            $adminUrlGenerator->set('pwMediaPickerFieldId', $fieldId);
        }

        $filters = $request->query->all('filters');
        if ([] !== $filters) {
            $adminUrlGenerator->set('filters', $filters);
        }

        return new RedirectResponse($adminUrlGenerator->generateUrl());
    }
}
