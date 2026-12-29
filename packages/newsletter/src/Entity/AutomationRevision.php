<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pushword\Core\Entity\SharedTrait\IdTrait;
use Pushword\Newsletter\Doctrine\AutomationRevisionJsonType;
use Pushword\Newsletter\Repository\AutomationRevisionRepository;
use Pushword\Newsletter\Segment\SegmentCriteria;

/**
 * @phpstan-type Settings array{audience: ?int, name: string, enabled: bool, transactional: bool, omitPostalAddress: bool, source: string, triggerWhen: array<mixed>, hosts: string[], recipientWhen: array<mixed>, stopWhen: array<mixed>, activeFrom: string}
 * @phpstan-type Step array{id: int, utmId: ?string, position: int, delayMinutes: int, subject: string, bodyMarkdown: string, emailLayout?: ?string}
 */
#[ORM\Entity(repositoryClass: AutomationRevisionRepository::class)]
#[ORM\Table(name: 'newsletter_automation_revision')]
#[ORM\Index(columns: ['automation_id', 'version'])]
#[ORM\Index(columns: ['automation_id', 'saved_at', 'version'])]
class AutomationRevision
{
    use IdTrait;

    /**
     * @param Settings   $settings
     * @param list<Step> $steps
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Automation::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public private(set) Automation $automation,
        #[ORM\Column(type: Types::INTEGER)]
        public private(set) int $version,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        public private(set) DateTimeImmutable $savedAt,
        #[ORM\Column(type: AutomationRevisionJsonType::NAME)]
        public private(set) array $settings,
        #[ORM\Column(type: AutomationRevisionJsonType::NAME)]
        public private(set) array $steps,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        public private(set) ?int $restoredFrom = null,
    ) {
    }

    /** Whether the automation is back to this version, or never left it. */
    public function matches(self $current): bool
    {
        return array_all($current->settings, fn (mixed $value, string $key): bool => $value === $this->settings[$key])
            && $this->matchesSteps();
    }

    public function matchesSteps(): bool
    {
        $steps = $this->automation->getOrderedSteps();
        if (\count($steps) !== \count($this->steps)) {
            return false;
        }

        foreach ($this->steps as $index => $saved) {
            $step = $steps[$index];
            if ($step->position !== $saved['position']
                || $step->delayMinutes !== $saved['delayMinutes']
                || $step->subject !== $saved['subject']
                || $step->bodyMarkdown !== $saved['bodyMarkdown']
                || $step->emailLayout !== ($saved['emailLayout'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public function restore(?Audience $audience): void
    {
        $automation = $this->automation;
        $automation->restoredFrom = $this->version;
        $automation->audience = $audience;
        $automation->name = $this->settings['name'];
        $automation->enabled = $this->settings['enabled'];
        $automation->transactional = $this->settings['transactional'];
        $automation->omitPostalAddress = $this->settings['omitPostalAddress'];
        $automation->source = $this->settings['source'];
        $automation->hosts = $this->settings['hosts'];
        $automation->activeFrom = new DateTimeImmutable($this->settings['activeFrom']);
        // Revalidate historical rules with the site's current trigger source.
        $automation->setTriggerWhenAsJson(SegmentCriteria::toJson($this->settings['triggerWhen']));
        $automation->setRecipientWhenAsJson(SegmentCriteria::toJson($this->settings['recipientWhen']));
        $automation->setStopWhenAsJson(SegmentCriteria::toJson($this->settings['stopWhen']));

        if ($this->matchesSteps()) {
            return;
        }

        foreach ($automation->steps->toArray() as $step) {
            $automation->removeStep($step);
        }

        foreach ($this->steps as $saved) {
            $automation->addStep(AutomationStep::fromRevision($saved));
        }
    }
}
