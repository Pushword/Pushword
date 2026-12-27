<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use InvalidArgumentException;

/** Another contact of the audience holds the number: {@see ContactMerger} may join the two. */
final class PhoneTakenException extends InvalidArgumentException
{
}
