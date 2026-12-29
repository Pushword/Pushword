<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pushword\Core\Entity\SharedTrait\IdInterface;
use Pushword\Core\Entity\SharedTrait\IdTrait;
use Stringable;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One mail in a drip: how long to wait after the previous step, then subject + body.
 *
 * @phpstan-import-type Step from AutomationRevision
 */
#[ORM\Entity]
#[ORM\Table(name: 'newsletter_automation_step')]
class AutomationStep implements IdInterface, Stringable
{
    use IdTrait;
    use StableUtmIdentity;

    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Automation::class, inversedBy: 'steps')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Automation $automation = null;

    /** 0-based order within the automation. */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $position = 0 {
        set(int $value) => max(0, $value);
    }

    /** The editor numbers emails from one; delivery keeps zero-based positions. */
    public int $sequenceNumber {
        get => $this->position + 1;
        set(int $value) {
            $this->position = $value - 1;
        }
    }

    /** Minutes to wait after enrollment (first step) or after the previous step. */
    #[Assert\PositiveOrZero]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $delayMinutes = 0 {
        set(int $value) => max(0, $value);
    }

    #[Assert\NotBlank]
    #[ORM\Column(type: Types::STRING, length: 255)]
    public string $subject = '';

    #[ORM\Column(type: Types::TEXT)]
    public string $bodyMarkdown = '' {
        set(?string $value) => (string) $value;
    }

    /** Null follows the audience design; an override belongs to this email only. */
    #[ORM\Column(type: Types::STRING, length: 105, nullable: true)]
    public ?string $emailLayout = null {
        set(?string $value) => '' === $value ? null : $value;
    }

    /** @param Step $saved */
    public static function fromRevision(array $saved): self
    {
        $step = new self();
        $step->position = $saved['position'];
        $step->delayMinutes = $saved['delayMinutes'];
        $step->subject = $saved['subject'];
        $step->bodyMarkdown = $saved['bodyMarkdown'];
        $step->emailLayout = $saved['emailLayout'] ?? null;
        $step->utmId = $saved['utmId'] ?? self::utmIdFor($saved['id']);

        return $step;
    }

    public function __toString(): string
    {
        return '' !== $this->subject ? $this->subject : 'Email '.$this->sequenceNumber;
    }
}
