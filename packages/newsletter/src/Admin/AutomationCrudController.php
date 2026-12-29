<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use DateTimeImmutable;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Override;
use Pushword\AdminBlockEditor\Form\EditorjsType;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Controller\CriteriaController;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Segment\SegmentException;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Trigger\TriggerSource;
use Pushword\Newsletter\Trigger\TriggerSourceLabel;
use Pushword\Newsletter\Trigger\TriggerSourceRegistry;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends RevisionedNewsletterCrudController<Automation>
 */
#[AdminRoute(path: '/newsletter/automation', name: 'newsletter_automation')]
class AutomationCrudController extends RevisionedNewsletterCrudController
{
    /** Enough matches to tell a working rule from a runaway one. */
    private const int PREVIEW_LIMIT = 5;

    public function __construct(
        private readonly SegmentResolver $segmentResolver,
        private readonly TriggerSourceRegistry $sources,
        private readonly SiteRegistry $siteRegistry,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly UrlGeneratorInterface $urlGenerator,
        TranslatorInterface $translator,
    ) {
        parent::__construct($translator, 'X-Pushword-Automation-Revision', 'newsletter.automation.history.conflict');
    }

    public static function getEntityFqcn(): string
    {
        return Automation::class;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        $crud->getAsDto()->getNewFormOptions()->set('attr.data-pw-ctrl-s-native', '.action-saveAndReturn');
        $crud->getAsDto()->getEditFormOptions()->set('attr.data-pw-ctrl-s-native', '.action-saveAndContinue');

        $crud = $crud
            ->overrideTemplate('layout', '@PushwordNewsletter/admin/layout.html.twig')
            ->overrideTemplate('crud/index', '@PushwordNewsletter/admin/index.html.twig')
            ->overrideTemplate('crud/edit', '@PushwordNewsletter/admin/edit.html.twig')
            ->addFormTheme('@PushwordNewsletter/admin/form_theme.html.twig')
            ->setEntityLabelInSingular('newsletter.automation.label.singular')
            ->setEntityLabelInPlural('newsletter.automation.label.plural')
            ->setDefaultSort(['id' => 'DESC'])
            ->setSearchFields(['name']);

        if (class_exists(EditorjsType::class)) {
            return $crud->addFormTheme('@PushwordNewsletter/admin/block_editor_theme.html.twig');
        }

        return $crud;
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add('audience')->add('enabled')
            ->add(ChoiceFilter::new('source')->setTranslatableChoices($this->sourceLabels()));
    }

    #[Override]
    public function configureActions(Actions $actions): Actions
    {
        $history = Action::new('history', 'newsletter.automation.history.title', 'fa fa-clock-rotate-left')
            ->linkToRoute('admin_newsletter_automation_history', static fn (Automation $automation): array => ['id' => $automation->id])
            ->setCssClass('btn btn-outline-secondary');
        $preview = Action::new('previewTrigger', 'newsletter.automation.action.preview', 'fa fa-bolt')
            ->linkToCrudAction('previewTrigger')
            ->setCssClass('btn btn-outline-secondary');

        return $actions
            ->disable(Action::SAVE_AND_ADD_ANOTHER)
            ->update(Crud::PAGE_NEW, Action::SAVE_AND_RETURN, static fn (Action $action): Action => $action->setLabel('newsletter.automation.action.create'))
            ->update(Crud::PAGE_INDEX, Action::NEW, static fn (Action $action): Action => $action->setLabel('newsletter.automation.action.create'))
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $preview)
            ->add(Crud::PAGE_DETAIL, $history)
            ->add(Crud::PAGE_EDIT, $history)
            ->add(Crud::PAGE_DETAIL, $preview)
            ->add(Crud::PAGE_EDIT, $preview);
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        $hosts = $this->siteRegistry->getHosts();
        $automation = $this->getContext()?->getEntity()->getInstance();
        $automationId = $automation instanceof Automation ? $automation->id : null;

        yield FormField::addFieldset('newsletter.automation.fieldset.setup')->addCssClass('pw-automation-identity');
        yield TextField::new('name', 'newsletter.automation.field.name')->setColumns('col-12 col-sm-8');
        yield AssociationField::new('audience', 'newsletter.automation.field.audience')->hideOnForm();
        yield ChoiceField::new('enabled', 'newsletter.automation.field.enabled')
            ->onlyOnIndex()
            ->setChoices(['newsletter.automation.status.active' => 1, 'newsletter.automation.status.paused' => 0])
            ->renderAsBadges(['1' => 'success', '0' => 'secondary']);
        yield BooleanField::new('enabled', 'newsletter.automation.field.enabled')
            ->hideOnIndex()
            ->setColumns('col-12 col-sm-4')
            ->setHelp('newsletter.automation.field.enabled.help')
            ->setFormTypeOption('context_help', true);

        yield FormField::addFieldset('newsletter.automation.fieldset.trigger')->setIcon('fa fa-bolt')->addCssClass('pw-automation-trigger');
        yield ChoiceField::new('source', 'newsletter.automation.field.source')
            ->setColumns('col-12 col-sm-6')
            ->setTranslatableChoices($this->sourceLabels())
            ->renderAsNativeWidget()
            ->setHelp('newsletter.automation.field.source.help')
            ->setFormTypeOption('context_help', true);
        yield DateTimeField::new('activeFrom', 'newsletter.automation.field.activeFrom')->hideOnIndex()->setColumns('col-12 col-sm-6');
        yield ChoiceField::new('hosts', 'newsletter.automation.field.hosts')->hideOnIndex()
            ->setColumns('col-12')
            ->setChoices(array_combine($hosts, $hosts))
            ->allowMultipleChoices()
            ->setRequired(false)
            ->setFormTypeOption('attr.placeholder', $this->translator->trans('newsletter.automation.history.everySite'))
            ->setHelp('newsletter.automation.field.hosts.help')
            ->setFormTypeOption('context_help', true);
        yield CriteriaField::new('triggerWhenAsJson', 'newsletter.automation.field.triggerWhen', CriteriaController::SIDE_TRIGGER, $this->urlGenerator, $automationId)
            ->setColumns('col-12')
            ->setNumOfRows(6)
            ->setHelp('newsletter.automation.field.triggerWhen.help')
            ->setFormTypeOption('context_help', true);

        yield FormField::addFieldset('newsletter.automation.fieldset.recipients')->setIcon('fa fa-users')
            ->setFormTypeOption('attr', ['data-pw-automation-recipients' => $this->translator->trans('newsletter.automation.contactRecipients')])
            ->setHelp('newsletter.automation.fieldset.recipientsHelp')
            ->setFormTypeOption('context_help', true);
        yield AssociationField::new('audience', 'newsletter.automation.field.audience')
            ->onlyOnForms()
            ->setColumns('col-12')
            ->setFormTypeOption('label_attr', ['id' => 'newsletter-automation-audience-label'])
            ->setFormTypeOption('attr', ['aria-labelledby' => 'newsletter-automation-audience-label']);
        yield CriteriaField::new('recipientWhenAsJson', 'newsletter.automation.field.recipientWhen', CriteriaController::SIDE_CONTACT, $this->urlGenerator)
            ->setColumns('col-12')
            ->setNumOfRows(4)
            ->setHelp('newsletter.automation.field.recipientWhen.help')
            ->setFormTypeOption('context_help', true);
        yield FormField::addFieldset('newsletter.automation.fieldset.steps')->setIcon('fa fa-envelope');
        yield IntegerField::new('steps', 'newsletter.automation.field.stepCount')
            ->onlyOnIndex()
            ->setSortable(false)
            ->formatValue(static fn (mixed $value, ?Automation $automation): string => (string) ($automation?->countSteps() ?? 0));
        // Symfony only marks a child field as required when its parent is required too.
        yield CollectionField::new('steps', false)
            ->hideOnIndex()
            ->setColumns('col-12')
            ->setRequired(true)
            ->allowAdd()
            ->allowDelete()
            ->setFormTypeOption('constraints', [new Valid()])
            ->useEntryCrudForm(AutomationStepCrudController::class);

        yield FormField::addFieldset('newsletter.automation.fieldset.advanced')->setIcon('fa fa-gear')
            ->collapsible()
            ->renderCollapsed();
        yield CriteriaField::new('stopWhenAsJson', 'newsletter.automation.field.stopWhen', CriteriaController::SIDE_CONTACT, $this->urlGenerator)
            ->setNumOfRows(4)
            ->setHelp('newsletter.automation.field.stopWhen.help')
            ->setFormTypeOption('context_help', true);

        yield BooleanField::new('transactional', 'newsletter.automation.field.transactional')
            ->hideOnIndex()
            ->setHelp('newsletter.automation.field.transactional.help')
            ->setFormTypeOption('context_help', 'newsletterHelpTransactional');

        yield BooleanField::new('omitPostalAddress', 'newsletter.automation.field.omitPostalAddress')->hideOnIndex();
    }

    /** @return array<string, TriggerSourceLabel> */
    private function sourceLabels(): array
    {
        $names = $this->sources->names();

        return array_combine($names, array_map(static fn (string $name): TriggerSourceLabel => new TriggerSourceLabel($name), $names));
    }

    /** What this would catch if a tick ran right now, on both sides of the rule. */
    #[AdminRoute(path: '/{entityId}/preview-trigger', name: 'preview_trigger')]
    public function previewTrigger(): RedirectResponse
    {
        $automation = $this->getContext()?->getEntity()->getInstance();
        $audience = $automation instanceof Automation ? $automation->audience : null;
        $source = $automation instanceof Automation ? $this->sources->for($automation) : null;

        if (! $automation instanceof Automation || ! $audience instanceof Audience) {
            return new RedirectResponse($this->indexUrl());
        }

        if (! $source instanceof TriggerSource) {
            $this->addFlash('danger', $this->translator->trans('newsletter.automation.source.unknown', [
                '%source%' => htmlspecialchars($automation->source),
                '%known%' => implode(', ', $this->sources->names()),
            ], 'validators'));

            return new RedirectResponse($this->indexUrl());
        }

        try {
            $now = new DateTimeImmutable();
            $occurrences = $source->occurrences($automation, $now, self::PREVIEW_LIMIT);
            $total = $source->count($automation, $now);

            // A drip is addressed to whoever triggered it, so counting a segment
            // over the audience would answer a question nobody asked.
            $addressed = [] !== $occurrences && null !== $occurrences[0]->contact
                ? $this->translator->trans('newsletter.automation.flash.eachContact')
                : $this->translator->trans('newsletter.automation.flash.eachMails', [
                    '%count%' => $this->segmentResolver->countMailable($audience, $automation->recipientWhen),
                ]);

            $this->addFlash('info', $this->translator->trans('newsletter.automation.flash.waiting', ['%count%' => $total]).' '.$addressed);
        } catch (SegmentException $segmentException) {
            $this->addFlash('danger', htmlspecialchars($segmentException->trans($this->translator)));
        }

        return new RedirectResponse($this->indexUrl());
    }

    private function indexUrl(): string
    {
        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->generateUrl();
    }
}
