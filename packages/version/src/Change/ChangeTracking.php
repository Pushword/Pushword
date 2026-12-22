<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

/** How much of an entity's changes the journal keeps. */
enum ChangeTracking: string
{
    /** Values before and after each update, whole row on deletion. */
    case Full = 'full';

    /** Names of the changed fields, whole row on deletion: the entity already archives its own content. */
    case Names = 'names';

    /** Whole row on deletion only: creations and updates are already journaled elsewhere. */
    case Deletions = 'deletions';

    /** Who acted and which fields changed, never a value or a label: the row holds personal data. */
    case Private = 'private';

    case Off = 'off';
}
