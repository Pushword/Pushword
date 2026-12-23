<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Event;

use Pushword\Core\Entity\Page;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched in the render kernel once a page's own HTML is rendered (neither its pagers
 * nor its feed). What the page computed is still in memory there, its filtered body for
 * one, until the next render resets the services.
 *
 * @api
 */
final class StaticPageRenderedEvent extends Event
{
    /**
     * @param string $renderEpoch the epoch the page is stamped with, sampled before the
     *                            build rendered anything
     */
    public function __construct(
        public readonly Page $page,
        public readonly string $renderEpoch,
    ) {
    }
}
