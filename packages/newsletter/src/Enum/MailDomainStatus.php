<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Enum;

enum MailDomainStatus: string
{
    case Nonexistent = 'nonexistent';
    case NoRoute = 'noRoute';
    case Routable = 'routable';
    case Uncertain = 'uncertain';
}
