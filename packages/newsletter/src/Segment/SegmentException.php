<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Segment;

use InvalidArgumentException;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An unusable segment definition: unknown field, unknown operator, bad duration.
 *
 * The message is English, for the API, the commands and the logs. The admin shows
 * {@see trans()}: the same error, in the words of the condition builder.
 */
class SegmentException extends InvalidArgumentException implements TranslatableInterface
{
    private ?string $error = null;

    /** @var array<string, string|TranslatableInterface> */
    private array $details = [];

    /**
     * @param string                                      $error   a key of `newsletter.criteria.error`
     * @param array<string, string|TranslatableInterface> $details the parameters of that text
     */
    public static function because(string $error, array $details, string $message): self
    {
        $exception = new self($message);
        $exception->error = $error;
        $exception->details = $details;

        return $exception;
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->translationId(), $this->details, 'messages', $locale);
    }

    public function addViolation(ExecutionContextInterface $context, string $path): void
    {
        $context->buildViolation($this->translationId(), $this->details)
            ->setTranslationDomain('messages')
            ->atPath($path)
            ->addViolation();
    }

    private function translationId(): string
    {
        return null === $this->error ? $this->getMessage() : 'newsletter.criteria.error.'.$this->error;
    }
}
