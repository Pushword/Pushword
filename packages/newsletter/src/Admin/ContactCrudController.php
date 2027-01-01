<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TelephoneField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Override;
use Pushword\Newsletter\Admin\Filter\ContactTagFilter;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Enum\ContactStatus;
use Pushword\Newsletter\Repository\AudienceRepository;
use Pushword\Newsletter\Repository\ClickEventRepository;
use Pushword\Newsletter\Repository\ContactEventRepository;
use Pushword\Newsletter\Repository\ContactRepository;
use Pushword\Newsletter\Service\ContactManager;
use Pushword\Newsletter\Service\ContactMerger;
use Pushword\Newsletter\Service\MergeException;
use Pushword\Newsletter\Service\PhoneTakenException;
use Pushword\Newsletter\Sms\SmsSettings;
use Symfony\Component\Form\Event\PreSubmitEvent;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * @extends AbstractCrudController<Contact>
 */
#[AdminRoute(path: '/newsletter/contact', name: 'newsletter_contact')]
class ContactCrudController extends AbstractCrudController
{
    private const string OPT_IN_CSRF_ID = 'newsletter_contact_opt_in';

    private const string MERGE_CSRF_ID = 'newsletter_contact_merge';

    public function __construct(
        private readonly ContactManager $contactManager,
        private readonly ContactMerger $contactMerger,
        private readonly ContactRepository $contactRepository,
        private readonly AudienceRepository $audienceRepository,
        private readonly ClickEventRepository $clickEventRepository,
        private readonly ContactEventRepository $contactEventRepository,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly EntityManagerInterface $entityManager,
        private readonly SmsSettings $smsSettings,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Clearing the click-tracking consent is a withdrawal, and a withdrawal
     * takes the collected clicks with it — the rows were only kept under it.
     *
     * @param Contact $entityInstance
     */
    #[Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $stored = $entityManager->getUnitOfWork()->getOriginalEntityData($entityInstance);
        $originalConsent = $stored['smsConsentAt'] ?? null;
        $consentUnchanged = $originalConsent instanceof DateTimeImmutable
            ? $originalConsent->getTimestamp() === $entityInstance->smsConsentAt?->getTimestamp()
            : null === $entityInstance->smsConsentAt;
        if (($stored['phone'] ?? null) !== $entityInstance->phone && $consentUnchanged) {
            $entityInstance->smsConsentAt = null;
        }

        if (null === $entityInstance->clickTrackingConsentAt && null !== ($stored['clickTrackingConsentAt'] ?? null)) {
            $this->clickEventRepository->purgeFor($entityInstance);
        }

        parent::updateEntity($entityManager, $entityInstance);
    }

    public static function getEntityFqcn(): string
    {
        return Contact::class;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        $crud->setFormOptions(['attr' => ['class' => 'pw-compact-form']]);
        $crud->getAsDto()->getEditFormOptions()->set('attr.data-pw-ctrl-s-native', '.action-saveAndContinue');

        return $crud
            ->overrideTemplate('layout', '@PushwordNewsletter/admin/layout.html.twig')
            ->overrideTemplate('crud/index', '@PushwordNewsletter/admin/index.html.twig')
            ->setEntityLabelInSingular('newsletter.contact.label.singular')
            ->setEntityLabelInPlural('newsletter.contact.label.plural')
            // EasyAdmin prints page titles as HTML, and a visitor chose this name.
            ->setPageTitle(Crud::PAGE_DETAIL, static fn (Contact $contact): string => htmlspecialchars((string) $contact))
            ->overrideTemplate('label/null', '@PushwordNewsletter/admin/empty_value.html.twig')
            ->setDefaultSort(['id' => 'DESC'])
            ->addFormTheme('@pwAdmin/form/admin_form_theme.html.twig')
            ->setSearchFields(['email', 'phone', 'name', 'tags'])
            ->overrideTemplates([
                'crud/edit' => '@PushwordNewsletter/admin/contact_edit.html.twig',
                'crud/detail' => '@PushwordNewsletter/admin/contact_detail.html.twig',
            ]);
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ContactTagFilter::new())
            ->add('audience')
            ->add('status')
            ->add('locale')
            ->add('createdAt');
    }

    /**
     * A contact is never written by hand: `new` would produce a row with no
     * recorded opt-in, which is a row that cannot be defended. Every action here
     * goes through {@see ContactManager} instead, so the consent ledger, the
     * campaign counters and the running automations stay in agreement.
     */
    #[Override]
    public function configureActions(Actions $actions): Actions
    {
        $optIn = Action::new('optIn', 'newsletter.contact.action.optIn', 'fa fa-user-plus')
            ->linkToCrudAction('optIn')
            ->createAsGlobalAction()
            ->setCssClass('btn btn-primary');

        // The audience select on the form *moves* a subscription; adding one is
        // a second row, which is what this opens — with the address prefilled.
        $optInAnother = Action::new('optInAnother', 'newsletter.contact.action.optInAnother', 'fa fa-user-plus')
            ->linkToUrl(fn (Contact $contact): string => $this->optInUrl($contact->email ?? '', $contact->phone ?? ''))
            ->setCssClass('btn btn-outline-primary');

        $confirm = Action::new('confirm', 'newsletter.contact.action.confirm', 'fa fa-check')
            ->linkToCrudAction('confirm')
            ->setTemplatePath('@pwAdmin/crud/action_post.html.twig')
            ->displayIf(static fn (Contact $contact): bool => $contact->isPending())
            ->setCssClass('btn btn-outline-success');

        $unsubscribe = Action::new('unsubscribe', 'newsletter.contact.action.unsubscribe', 'fa fa-user-slash')
            ->linkToCrudAction('unsubscribe')
            ->setTemplatePath('@pwAdmin/crud/action_post.html.twig')
            ->displayIf(static fn (Contact $contact): bool => ! $contact->unsubscribedAt instanceof DateTimeImmutable && ! $contact->bouncedAt instanceof DateTimeImmutable)
            ->setCssClass('btn btn-outline-warning');

        $resubscribe = Action::new('resubscribe', 'newsletter.contact.action.resubscribe', 'fa fa-rotate-left')
            ->linkToCrudAction('resubscribe')
            ->setTemplatePath('@pwAdmin/crud/action_post.html.twig')
            ->displayIf(static fn (Contact $contact): bool => $contact->unsubscribedAt instanceof DateTimeImmutable && ! $contact->bouncedAt instanceof DateTimeImmutable)
            ->setCssClass('btn btn-outline-success');

        $actions = $actions
            ->disable(Action::NEW)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $optIn);

        foreach ([Crud::PAGE_DETAIL, Crud::PAGE_EDIT] as $page) {
            $actions = $actions
                ->add($page, $optInAnother)
                ->add($page, $confirm)
                ->add($page, $unsubscribe)
                ->add($page, $resubscribe);
        }

        return $actions;
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addColumn(Crud::PAGE_DETAIL === $pageName ? 'col-12 col-lg-6 mainFields' : 'col-12 col-lg-7 mainFields');
        yield FormField::addFieldset('newsletter.contact.fieldset.identity');
        yield Field::new('id', 'newsletter.contact.label.singular')->onlyOnIndex()
            ->setSortable(false)
            ->setTemplatePath('@PushwordNewsletter/admin/contact_identity.html.twig');
        yield EmailField::new('email', 'newsletter.contact.field.email')->setRequired(false)->hideOnIndex();
        yield TelephoneField::new('phone', 'newsletter.contact.field.phone')
            ->hideOnIndex()
            ->setRequired(false)
            ->setHelp('newsletter.contact.field.phone.help')
            ->setFormTypeOption('context_help', 'newsletterHelpPhone');
        yield TextField::new('name', 'newsletter.contact.field.name')->hideOnIndex();
        yield ChoiceField::new('status', 'newsletter.contact.field.status')
            ->setChoices([
                'newsletter.contact.status.prospect' => ContactStatus::Prospect,
                'newsletter.contact.status.pending' => ContactStatus::Pending,
                'newsletter.contact.status.subscribed' => ContactStatus::Subscribed,
                'newsletter.contact.status.unsubscribed' => ContactStatus::Unsubscribed,
                'newsletter.contact.status.bounced' => ContactStatus::Bounced,
            ])
            ->renderAsBadges([
                ContactStatus::Prospect->value => 'secondary',
                ContactStatus::Pending->value => 'warning',
                ContactStatus::Subscribed->value => 'success',
                ContactStatus::Unsubscribed->value => 'secondary',
                ContactStatus::Bounced->value => 'danger',
            ])
            ->hideOnForm();
        if (Crud::PAGE_EDIT === $pageName) {
            yield ChoiceField::new('tags', 'newsletter.contact.field.tags')
                ->allowMultipleChoices()
                ->setRequired(false)
                ->setHelp('newsletter.contact.field.tags.help')
                ->setColumns('col-12')
                ->setChoices($this->contactRepository->getAllTags())
                ->setFormTypeOption('choice_label', static fn (string $tag): string => $tag)
                ->setFormTypeOption('choice_translation_domain', false)
                ->setFormTypeOption('getter', static fn (Contact $contact): array => $contact->getTagList())
                ->setFormTypeOption('setter', static function (Contact $contact, array $tags): void {
                    $contact->setTags(array_filter($tags, is_string(...)));
                })
                ->setFormTypeOption('attr.data-ea-autocomplete-allow-item-create', 'true');
        } else {
            yield TextField::new('tags', 'newsletter.contact.field.tags')->onlyOnDetail();
        }
        yield TextareaField::new('unmanagedPropertiesAsYaml', 'newsletter.contact.field.customProperties')
            ->hideOnIndex()
            ->setHelp('newsletter.contact.field.customProperties.help')
            ->setFormTypeOption('context_help', 'adminHelpYaml');

        yield FormField::addColumn(Crud::PAGE_DETAIL === $pageName ? 'col-12 col-lg-6 columnFields' : 'col-12 col-lg-5 columnFields');
        yield FormField::addFieldset('newsletter.contact.fieldset.consent');
        yield AssociationField::new('audience', 'newsletter.contact.field.audience')
            ->setHelp('newsletter.contact.field.audience.help')
            ->setFormTypeOption('context_help', 'newsletterHelpMoveSubscription');
        yield TextField::new('locale', 'newsletter.contact.field.locale')->hideOnIndex();
        yield TextField::new('source', 'newsletter.contact.field.source')->hideOnIndex()->setDisabled();
        yield TextField::new('optinHost', 'newsletter.contact.field.optinHost')->hideOnIndex()->setDisabled();
        yield TextField::new('optinIp', 'newsletter.contact.field.optinIp')->onlyOnDetail();
        yield DateTimeField::new('clickTrackingConsentAt', 'newsletter.contact.field.clickTrackingConsentAt')
            ->hideOnIndex()
            ->setRequired(false)
            ->setHelp('newsletter.contact.field.clickTrackingConsentAt.help')
            ->setFormTypeOption('context_help', 'newsletterHelpConsent');
        yield DateTimeField::new('createdAt', 'newsletter.contact.field.registeredAt')->hideOnForm();
        yield DateTimeField::new('confirmedAt', 'newsletter.contact.field.confirmedAt')->onlyOnDetail();
        yield DateTimeField::new('unsubscribedAt', 'newsletter.contact.field.unsubscribedAt')->onlyOnDetail();
        yield DateTimeField::new('bouncedAt', 'newsletter.contact.field.bouncedAt')->onlyOnDetail();

        if ($this->smsSettings->isConfigured()) {
            yield FormField::addFieldset('newsletter.sms.preferences')->hideOnIndex();
            yield BooleanField::new('isMobile', 'newsletter.sms.mobile')->hideOnIndex()->renderAsSwitch(false);
            yield DateTimeField::new('smsConsentAt', 'newsletter.sms.consentAt')->hideOnIndex()->setRequired(false)
                ->setHelp('newsletter.sms.consentHelp');
            yield BooleanField::new('smsDoNotContact', 'newsletter.sms.doNotContact')->hideOnIndex()->renderAsSwitch(false);
        }
    }

    /** @return FormBuilderInterface<mixed> */
    #[Override]
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (PreSubmitEvent $event): void {
            $data = $event->getData();
            if (! \is_array($data) || ! \is_array($data['tags'] ?? null)) {
                return;
            }

            // The autocomplete can create tags, so accept its new choices on submit.
            $form = $event->getForm();
            /** @var array{choices: string[]} $options */
            $options = $form->get('tags')->getConfig()->getOptions();
            $options['choices'] = array_unique([...$options['choices'], ...array_filter($data['tags'], is_string(...))]);
            $form->add('tags', ChoiceType::class, $options);
        });

        return $builder;
    }

    /**
     * Every list this address is on, so the edit page shows the person and not
     * only one of their subscriptions — and the consent ledger of the one being
     * read, which is the screen an opt-in is defended from.
     */
    #[Override]
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $contact = $this->getContext()?->getEntity()->getInstance();

        if ($contact instanceof Contact) {
            $responseParameters->set('subscriptions', $this->subscriptionsOf($contact));
            $responseParameters->set('mergeCandidate', $this->mergeCandidate($contact));
            $responseParameters->set('consentEvents', $this->contactEventRepository->findFor($contact));
        }

        return $responseParameters;
    }

    /**
     * What to offer when a save was refused because another row already holds
     * the address or the number that was typed.
     *
     * Only a refused save gets here, which is why it looks at the submitted
     * request: on a page merely being read, the contact's identifiers are its
     * own and there is nobody else to find.
     *
     * The refused form has already written what was typed onto the contact, and
     * a merge runs on what the database holds — so the offer is decided on that.
     * Somebody typing an address another row holds is offering to join a row
     * that has none; asked with the typed address in place, the answer would be
     * "two addresses, two people". The typed values go back before the form is
     * rendered, so the screen still shows them.
     *
     * @return array{url: string, with: int, csrfId: string, kept: string, dropped: string}|null
     */
    private function mergeCandidate(Contact $contact): ?array
    {
        $request = $this->getContext()?->getRequest();

        if (! $request instanceof Request || ! $request->isMethod(Request::METHOD_POST)) {
            return null;
        }

        $holder = $this->holderOf($contact);

        if (! $holder instanceof Contact) {
            return null;
        }

        $typedEmail = $contact->email;
        $typedPhone = $contact->phone;
        $stored = $this->entityManager->getUnitOfWork()->getOriginalEntityData($contact);
        $contact->email = \is_string($stored['email'] ?? null) ? $stored['email'] : null;
        $contact->phone = \is_string($stored['phone'] ?? null) ? $stored['phone'] : null;

        try {
            $keeper = $this->contactMerger->keeper($contact, $holder);

            if (! $keeper instanceof Contact) {
                return null;
            }

            return [
                'url' => $this->mergeUrl($contact),
                'with' => $holder->id ?? 0,
                'csrfId' => self::MERGE_CSRF_ID,
                'kept' => $keeper->identifier(),
                'dropped' => ($keeper === $contact ? $holder : $contact)->identifier(),
            ];
        } finally {
            $contact->email = $typedEmail;
            $contact->phone = $typedPhone;
        }
    }

    /** The other row of this list holding what was just typed, if there is one. */
    private function holderOf(Contact $contact): ?Contact
    {
        $byEmail = null !== $contact->email
            ? $this->contactRepository->findOneByEmail($contact->audience, $contact->email)
            : null;

        if ($byEmail instanceof Contact && $byEmail !== $contact) {
            return $byEmail;
        }

        $byPhone = null !== $contact->phone
            ? $this->contactRepository->findOneByPhone($contact->audience, $contact->phone)
            : null;

        return $byPhone instanceof Contact && $byPhone !== $contact ? $byPhone : null;
    }

    /**
     * Open a subscription by hand — someone who consented elsewhere (a form on
     * paper, a reply to a mail) or an address already on one list to be added to
     * another. It is the same code path as the public form, so the audience's
     * double opt-in rule still decides whether a confirmation mail goes out.
     */
    #[AdminRoute(path: '/opt-in', name: 'opt_in', options: ['methods' => ['GET', 'POST']])]
    public function optIn(Request $request): Response
    {
        $audiences = $this->audienceRepository->findAllOrdered();

        if ([] === $audiences) {
            $this->addFlash('warning', 'newsletter.contact.flash.noAudience');

            return new RedirectResponse($this->indexUrl());
        }

        if ($request->isMethod(Request::METHOD_POST)) {
            return $this->doOptIn($request);
        }

        return $this->render('@PushwordNewsletter/admin/contact_opt_in.html.twig', [
            'audiences' => $audiences,
            'email' => $request->query->getString('email'),
            'phone' => $request->query->getString('phone'),
            'back_url' => $this->indexUrl(),
            'csrf_id' => self::OPT_IN_CSRF_ID,
        ]);
    }

    /** Turn a pending opt-in into a subscription without waiting for the click — the consent was given elsewhere. */
    #[AdminRoute(path: '/{entityId}/confirm', name: 'confirm', options: ['methods' => ['POST']])]
    public function confirm(Request $request): RedirectResponse
    {
        $contact = $this->contact();

        if ($contact instanceof Contact) {
            $this->assertActionToken($request, 'confirm', (int) $contact->id);
            $this->contactManager->confirm($contact, source: $this->adminSource());
            $this->addFlash('success', 'newsletter.contact.flash.confirmed');
        }

        return new RedirectResponse($this->editUrl($contact));
    }

    /**
     * Join the row being edited with the one holding the identifier that was
     * refused. One click, from the offer the refused save renders.
     *
     * Which of the two survives is not this screen's to choose — the address
     * decides, so the redirect goes wherever {@see ContactMerger} left the
     * person, which for a number gaining an address is the other row.
     */
    #[AdminRoute(path: '/{entityId}/merge', name: 'merge', options: ['methods' => ['POST']])]
    public function merge(Request $request): RedirectResponse
    {
        $contact = $this->contact();

        if (! $contact instanceof Contact) {
            return new RedirectResponse($this->indexUrl());
        }

        if (! $this->isCsrfTokenValid(self::MERGE_CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'newsletter.contact.flash.invalidToken');

            return new RedirectResponse($this->editUrl($contact));
        }

        $other = $this->contactRepository->find($request->request->getInt('with'));

        if (! $other instanceof Contact) {
            $this->addFlash('danger', 'newsletter.contact.flash.notFound');

            return new RedirectResponse($this->editUrl($contact));
        }

        try {
            $kept = $this->contactMerger->merge($contact, $other);
        } catch (MergeException $mergeException) {
            $this->addFlash('danger', $mergeException->trans($this->translator));

            return new RedirectResponse($this->editUrl($contact));
        }

        $this->addFlash('success', 'newsletter.contact.flash.merged');

        return new RedirectResponse($this->editUrl($kept));
    }

    #[AdminRoute(path: '/{entityId}/unsubscribe', name: 'unsubscribe', options: ['methods' => ['POST']])]
    public function unsubscribe(Request $request): RedirectResponse
    {
        $contact = $this->contact();

        if ($contact instanceof Contact) {
            $this->assertActionToken($request, 'unsubscribe', (int) $contact->id);
            $this->contactManager->unsubscribe($contact, $this->adminSource());
            $this->addFlash('success', 'newsletter.contact.flash.unsubscribed');
        }

        return new RedirectResponse($this->editUrl($contact));
    }

    #[AdminRoute(path: '/{entityId}/resubscribe', name: 'resubscribe', options: ['methods' => ['POST']])]
    public function resubscribe(Request $request): RedirectResponse
    {
        $contact = $this->contact();

        if ($contact instanceof Contact) {
            $this->assertActionToken($request, 'resubscribe', (int) $contact->id);
            $this->contactManager->resubscribe($contact, $this->adminSource());
            $this->addFlash('success', 'newsletter.contact.flash.resubscribed');
        }

        return new RedirectResponse($this->editUrl($contact));
    }

    private function assertActionToken(Request $request, string $action, int $id): void
    {
        if (! $this->isCsrfTokenValid('admin_action_'.$action.'_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function doOptIn(Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid(self::OPT_IN_CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'newsletter.contact.flash.invalidToken');

            return new RedirectResponse($this->indexUrl());
        }

        $audience = $this->audienceRepository->find($request->request->getInt('audience'));
        $email = trim($request->request->getString('email'));
        $phone = trim($request->request->getString('phone'));

        // A number alone is enough: the person consented over the phone, and
        // there is nothing to confirm by mail. An address that was typed and is
        // not one is a typo either way, and never a phone-only opt-in.
        $hasEmail = '' !== $email && false !== filter_var($email, \FILTER_VALIDATE_EMAIL);
        $hasPhone = null !== Contact::normalizePhone($phone);

        $usable = $audience instanceof Audience
            && ($hasEmail || $hasPhone)
            && ('' === $email || $hasEmail);

        if (! $usable) {
            $this->addFlash('danger', 'newsletter.contact.flash.invalidOptIn');

            return new RedirectResponse($this->optInUrl($email, $phone));
        }

        $source = $this->adminSource();

        try {
            $contact = $this->contactManager->subscribe(
                $audience,
                $hasEmail ? $email : null,
                name: $request->request->getString('name'),
                source: $source,
                // Consent given elsewhere skips the confirmation mail; anything
                // else leaves the audience's own rule to decide.
                requireDoubleOptIn: $request->request->getBoolean('alreadyConsented') ? false : null,
                phone: $hasPhone ? $phone : null,
            );
        } catch (PhoneTakenException) {
            $this->addFlash('danger', 'newsletter.contact.field.phone.taken');

            return new RedirectResponse($this->optInUrl($email, $phone));
        } catch (Throwable $throwable) {
            // A confirmation mail the transport refuses is the usual one, and it
            // leaves nothing behind: ContactManager sends before it flushes.
            $this->addFlash('danger', $this->translator->trans('newsletter.contact.flash.optInFailed', [
                '%error%' => htmlspecialchars($throwable->getMessage()),
            ]));

            return new RedirectResponse($this->optInUrl($email, $phone));
        }

        $this->addFlash('success', $contact->isPending()
            ? 'newsletter.contact.flash.confirmationSent'
            : 'newsletter.contact.flash.subscribed');

        return new RedirectResponse($this->editUrl($contact));
    }

    /**
     * @return list<array{contact: Contact, url: string, current: bool}>
     */
    private function subscriptionsOf(Contact $contact): array
    {
        return array_map(fn (Contact $subscription): array => [
            'contact' => $subscription,
            'url' => $this->editUrl($subscription),
            'current' => $subscription->id === $contact->id,
        ], $this->contactRepository->findAllByEmail($contact->email));
    }

    /**
     * Who acted, as the consent ledger records it: "admin" alone says a human
     * did it, not which one — and it is the evidence a hand-made opt-in owes.
     *
     * It is all these paths ever record. An editor's own host and IP are theirs,
     * and writing them where the contact's belong would produce, for anyone
     * reading the ledger later, a consent given from an office chair.
     */
    private function adminSource(): string
    {
        return mb_substr('admin:'.($this->getUser()?->getUserIdentifier() ?? ''), 0, 120);
    }

    private function contact(): ?Contact
    {
        $contact = $this->getContext()?->getEntity()->getInstance();

        if (! $contact instanceof Contact) {
            $this->addFlash('danger', 'newsletter.contact.flash.notFound');

            return null;
        }

        return $contact;
    }

    private function indexUrl(): string
    {
        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->unset('email')
            ->unset('phone')
            ->generateUrl();
    }

    private function optInUrl(string $email, string $phone = ''): string
    {
        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction('optIn')
            ->unset(EA::ENTITY_ID)
            ->set('email', $email)
            ->set('phone', $phone)
            ->generateUrl();
    }

    private function mergeUrl(Contact $contact): string
    {
        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction('merge')
            ->setEntityId($contact->id)
            ->unset('email')
            ->unset('phone')
            ->generateUrl();
    }

    private function editUrl(?Contact $contact): string
    {
        if (! $contact instanceof Contact) {
            return $this->indexUrl();
        }

        return $this->adminUrlGenerator
            ->setController(self::class)
            ->setAction(Action::EDIT)
            ->setEntityId($contact->id)
            ->unset('email')
            ->unset('phone')
            ->generateUrl();
    }
}
