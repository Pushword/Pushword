<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Override;
use Pushword\AdminBlockEditor\Form\EditorjsType;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Service\EmailTemplateRegistry;

/**
 * Not reachable on its own: it exists so the automation form can embed steps
 * inline as a collection.
 *
 * @extends AbstractCrudController<AutomationStep>
 */
#[AdminRoute(path: '/newsletter/automation-step', name: 'newsletter_automation_step')]
class AutomationStepCrudController extends AbstractCrudController
{
    public function __construct(private readonly EmailTemplateRegistry $emailTemplates)
    {
    }

    public static function getEntityFqcn(): string
    {
        return AutomationStep::class;
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        // Explicit columns, or EasyAdmin gives every field a row of its own: the two
        // numbers pair up, the mail itself takes the full width.
        yield IntegerField::new('sequenceNumber', 'newsletter.step.field.order')
            ->setColumns('col-4 col-sm-3')
            ->setFormTypeOption('attr', ['min' => 1, 'data-pw-sequence-number' => ''])
            ->setHelp('newsletter.step.field.position.help')
            ->setFormTypeOption('context_help', true);
        yield IntegerField::new('delayMinutes', 'newsletter.step.field.wait')
            ->setColumns('col-8 col-sm-9')
            ->setFormTypeOption('attr', ['data-pw-delay-preview' => ''])
            ->setHelp('newsletter.step.field.delay.help')
            ->setFormTypeOption('context_help', true);
        yield TextField::new('subject', 'newsletter.step.field.subject')->setColumns('col-12');
        // The form theme shows it above the preview it changes, not among these fields.
        yield ChoiceField::new('emailLayout', 'newsletter.step.field.design')
            ->setChoices(['newsletter.step.design.audience' => '', ...$this->emailTemplates->layouts()])
            ->renderAsNativeWidget()
            ->setRequired(false)
            ->setFormTypeOption('placeholder', false);
        if (! class_exists(EditorjsType::class)) {
            yield TextareaField::new('bodyMarkdown', 'newsletter.step.field.body')
                ->setColumns('col-12')
                ->setNumOfRows(10);

            return;
        }

        $step = $this->getContext()?->getEntity()->getInstance();
        $host = $step instanceof AutomationStep ? ($step->automation?->audience->mainHost ?? '') : '';

        yield Field::new('bodyMarkdown', 'newsletter.step.field.body')
            ->setColumns('col-12')
            ->setFormType(EditorjsType::class)
            ->setFormTypeOptions(['required' => false, 'attr' => ['page_host' => $host, 'page_id' => '']]);
    }
}
