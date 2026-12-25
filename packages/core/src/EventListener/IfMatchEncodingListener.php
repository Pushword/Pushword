<?php

declare(strict_types=1);

namespace Pushword\Core\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Restores the revision a client read from the `ETag` of a compressed response.
 *
 * Caddy's `encode` turns `abc` into `abc-br"` and `"abc"` into `"abc-br"`. It
 * undoes that on `If-None-Match` but not on `If-Match`, so a write sending the
 * ETag back would be refused as a concurrent edit.
 */
#[AsEventListener(event: KernelEvents::REQUEST)]
final readonly class IfMatchEncodingListener
{
    public function __invoke(RequestEvent $event): void
    {
        $headers = $event->getRequest()->headers;
        $revision = $headers->get('If-Match');
        if (null === $revision) {
            return;
        }

        $headers->set('If-Match', preg_replace('/^("?)(.+)-(?:br|gzip|zstd)"$/', '$1$2$1', $revision));
    }
}
