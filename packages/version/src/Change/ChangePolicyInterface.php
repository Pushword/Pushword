<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use Symfony\Component\HttpFoundation\Request;

/** Decorate it when a site authenticates its editors outside the Pushword firewall. */
interface ChangePolicyInterface
{
    /** Null when nobody from the team is acting: the request then writes no journal. */
    public function actor(Request $request): ?ChangeActor;

    public function tracking(object $entity): ChangeTracking;
}
