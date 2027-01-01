<?php

declare(strict_types=1);

namespace Pushword\Core\Service\Markdown\Extension\Parser;

use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use Pushword\Core\Service\Markdown\Extension\Node\PhoneNumber;

use function Safe\preg_match;

/**
 * Parse automatiquement les numéros de téléphone français.
 */
final class PhoneAutolinkParser implements InlineParserInterface
{
    // Regex pour les numéros français : +33, 00 33 ou 0 suivi de 9 chiffres
    private const string PHONE_REGEX = '/^(?:(?:\+|00)33|0)(?:\s|&nbsp;|\xC2\xA0)*[1-9](?:(?:[\s.-]|&nbsp;|\xC2\xA0)*\d{2}){4}/u';

    // A foreign number can end like a French one (+39 0165 84 40 80). It ends with its line: a French one can follow.
    private const string FOREIGN_PHONE_REGEX = '/^(?:\+|00)(?!33)[1-9](?:(?:[\h.-]|&nbsp;)?\d)+/u';

    public function getMatchDefinition(): InlineParserMatch
    {
        // Match soit '+', '0' ou '00' qui peuvent commencer un numéro français
        return InlineParserMatch::oneOf('+', '0');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $previousChar = $cursor->peek(-1);

        // The tail of a longer number is not a phone number
        if (null !== $previousChar && ctype_digit($previousChar)) {
            return false;
        }

        if (1 === preg_match(self::FOREIGN_PHONE_REGEX, $cursor->getRemainder(), $foreign)) {
            /** @var array{string} $foreign */
            $cursor->advanceBy(mb_strlen($foreign[0]));
            $inlineContext->getContainer()->appendChild(new Text(str_replace('&nbsp;', "\u{A0}", $foreign[0])));

            return true;
        }

        // Ne pas parser si on est dans du HTML (après un '>')
        if ('>' === $previousChar) {
            return false;
        }

        // Vérifier qu'on a bien un numéro de téléphone
        if (0 === preg_match(self::PHONE_REGEX, $cursor->getRemainder(), $matches)) {
            return false;
        }

        $phoneNumber = $matches[0]; // @phpstan-ignore-line

        // Vérifier le caractère qui suit
        $nextPos = mb_strlen($phoneNumber);
        $nextChar = $cursor->peek($nextPos);

        // Le numéro doit être suivi d'un espace, ponctuation ou fin de ligne
        if (null !== $nextChar && ! \in_array($nextChar, [' ', "\t", "\n", '.', ',', '!', '?', ')', '>', "\x0b", "\x0c", "\x0d", '<', '/', ';'], true)) {
            return false;
        }

        $cursor->advanceBy($nextPos);

        // Créer un nœud PhoneNumber
        $phoneNode = new PhoneNumber($phoneNumber);
        $inlineContext->getContainer()->appendChild($phoneNode);

        return true;
    }
}
