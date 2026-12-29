<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use InvalidArgumentException;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Newsletter\Block\BlockMarkup;
use Pushword\Newsletter\Controller\CriteriaController;
use Pushword\Newsletter\Criteria\RuleReader;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationRevision;
use Pushword\Newsletter\Repository\AutomationRevisionRepository;
use Pushword\Newsletter\Service\EmailMarkdownRenderer;
use Pushword\Newsletter\Service\EmailTemplateRegistry;
use Pushword\Newsletter\Trigger\TriggerSourceLabel;
use Pushword\Version\Compare\HtmlDiff;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_EDITOR')]
final class AutomationHistoryController extends AbstractController
{
    public function __construct(
        private readonly AutomationRevisionRepository $revisions,
        private readonly EntityManagerInterface $manager,
        private readonly RuleReader $rules,
        private readonly EmailMarkdownRenderer $markdown,
        private readonly EmailTemplateRegistry $templates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[AdminRoute(path: '/newsletter/automation/{id}/history', name: 'newsletter_automation_history', options: ['methods' => ['GET']])]
    public function history(Automation $automation, Request $request, EditorialTimezone $timezone): Response
    {
        $versions = $this->revisions->datesFor($automation);
        $version = $request->query->has('version') ? $request->query->getInt('version') : array_key_first($versions);
        $selected = null === $version ? null : $this->revision($automation, $version);
        $compared = '' === $request->query->getString('compare') ? null : $this->revision($automation, $request->query->getInt('compare'));
        $current = $this->revisions->snapshot($automation);

        return $this->render('@PushwordNewsletter/admin/automation_history.html.twig', [
            'newsletterSection' => 'automation',
            'automation' => $automation,
            'versions' => $versions,
            'restorations' => $this->revisions->restorationsFor($automation),
            'selected' => $selected,
            'compared' => $compared,
            'timezone' => $timezone->timezone->getName(),
            'differences' => $selected instanceof AutomationRevision ? $this->differences($selected, $compared ?? $current) : [],
            'restorable' => $selected instanceof AutomationRevision && ! $selected->matches($current),
        ], new Response(headers: ['Cache-Control' => 'no-store']));
    }

    #[AdminRoute(path: '/newsletter/automation/{id}/history/{version}/restore', name: 'newsletter_automation_restore', options: ['methods' => ['POST']])]
    public function restore(Automation $automation, int $version, Request $request, ValidatorInterface $validator): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('automation_restore_'.$automation->id.'_'.$version, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $selected = $this->revision($automation, $version);
        if ($automation->version !== $request->request->getInt('revision')) {
            return $this->failed($selected, 'newsletter.automation.history.conflict');
        }

        if ($selected->matches($this->revisions->snapshot($automation))) {
            return $this->failed($selected, 'newsletter.automation.history.identical');
        }

        $replaced = $automation->version;
        $selected->restore($this->audience($selected));
        if (\count($validator->validate($automation)) > 0) {
            return $this->failed($selected, 'newsletter.automation.history.invalid');
        }

        try {
            $this->manager->flush();
        } catch (OptimisticLockException) {
            return $this->failed($selected, 'newsletter.automation.history.conflict');
        }

        $this->addFlash('success', $this->renderView('@PushwordNewsletter/admin/automation_restored.html.twig', [
            'automation' => $automation,
            'replaced' => $replaced,
        ]));

        return $this->redirectToRoute('admin_newsletter_automation_edit', ['entityId' => $automation->id], Response::HTTP_SEE_OTHER);
    }

    private function failed(AutomationRevision $revision, string $message): RedirectResponse
    {
        $this->addFlash('warning', $message);

        return $this->redirectToRoute('admin_newsletter_automation_history', ['id' => $revision->automation->id, 'version' => $revision->version], Response::HTTP_SEE_OTHER);
    }

    private function revision(Automation $automation, int $version): AutomationRevision
    {
        return $this->revisions->findFor($automation, $version) ?? throw $this->createNotFoundException();
    }

    private function audience(AutomationRevision $revision): ?Audience
    {
        $id = $revision->settings['audience'];

        return null === $id ? null : $this->manager->find(Audience::class, $id);
    }

    /** @return list<array{label: string, step: ?int, left: mixed, right: mixed, diff: ?HtmlDiff}> */
    private function differences(AutomationRevision $left, AutomationRevision $right): array
    {
        $changes = [];
        foreach ($left->settings as $key => $value) {
            if ($value !== $right->settings[$key]) {
                $changes[] = [
                    'label' => 'newsletter.automation.field.'.$key,
                    'step' => null,
                    'left' => $this->setting($left, $key),
                    'right' => $this->setting($right, $key),
                    'diff' => null,
                ];
            }
        }

        $host = $right->automation->audience->mainHost ?? '';
        foreach (array_keys($left->steps + $right->steps) as $index) {
            foreach (['position' => 'position', 'delayMinutes' => 'wait', 'subject' => 'subject', 'emailLayout' => 'design', 'bodyMarkdown' => 'body'] as $key => $label) {
                $before = $this->stepValue($left, $index, $key);
                $after = $this->stepValue($right, $index, $key);
                if ($before !== $after) {
                    $changes[] = [
                        'label' => 'newsletter.step.field.'.$label,
                        'step' => $index + 1,
                        'left' => $before,
                        'right' => $after,
                        'diff' => 'body' === $label ? $this->compareEmails((string) $before, (string) $after, $host) : null,
                    ];
                }
            }
        }

        return $changes;
    }

    /** Null when the version has no such email. */
    private function stepValue(AutomationRevision $revision, int $index, string $key): int|string|null
    {
        $step = $revision->steps[$index] ?? null;
        if (null === $step || 'emailLayout' !== $key) {
            return $step[$key] ?? null;
        }

        $layout = $step['emailLayout'] ?? null;
        if (null === $layout) {
            return $this->translator->trans('newsletter.campaign.design.inherit');
        }

        try {
            return $this->translator->trans($this->templates->label($layout));
        } catch (InvalidArgumentException) {
            // A preset the site has since removed is only known by its name.
            return $layout;
        }
    }

    /** A setting as the form tells it. */
    private function setting(AutomationRevision $revision, string $key): mixed
    {
        $settings = $revision->settings;

        return match ($key) {
            'audience' => $this->audience($revision)?->name,
            'activeFrom' => new DateTimeImmutable($settings['activeFrom']),
            'hosts' => implode(', ', $settings['hosts']),
            'source' => new TriggerSourceLabel($settings['source'])->trans($this->translator),
            'triggerWhen' => $this->rules->read(CriteriaController::SIDE_TRIGGER, $settings['triggerWhen'], $settings['source']) ?? $settings['triggerWhen'],
            'recipientWhen', 'stopWhen' => $this->rules->read(CriteriaController::SIDE_CONTACT, $settings[$key]) ?? $settings[$key],
            default => $settings[$key] ?? null,
        };
    }

    /**
     * What a reader of the email would see change, when pushword/version is there
     * to tell it.
     *
     * @return HtmlDiff|null null when only the source can
     */
    private function compareEmails(string $before, string $after, string $host): ?HtmlDiff
    {
        if (! class_exists(HtmlDiff::class)) {
            return null;
        }

        try {
            $diff = new HtmlDiff(
                $this->markdown->transform(BlockMarkup::expand($before), $host),
                $this->markdown->transform(BlockMarkup::expand($after), $host),
            );
        } catch (InvalidArgumentException) {
            return null;
        }

        return $diff->changed || [] !== $diff->links || [] !== $diff->captions ? $diff : null;
    }
}
