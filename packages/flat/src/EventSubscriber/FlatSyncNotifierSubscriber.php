<?php

declare(strict_types=1);

namespace Pushword\Flat\EventSubscriber;

use Pushword\Flat\Admin\FlatSyncNotifier;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\User\UserInterface;

#[AutoconfigureTag('kernel.event_subscriber')]
final readonly class FlatSyncNotifierSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private FlatSyncNotifier $notifier,
        private Security $security,
    ) {
    }

    /**
     * @return array<string, list<array{0: string, 1?: int}|int|string>|string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (8) and the language of the account (7).
            KernelEvents::REQUEST => [['onKernelRequest', 6]],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (! str_starts_with($request->getPathInfo(), '/admin')) {
            return;
        }

        // A script reads no message: it would wait in the session and show up, outdated, on a later page.
        if ('document' !== $request->headers->get('Sec-Fetch-Dest', 'document')) {
            return;
        }

        if (! $this->security->getUser() instanceof UserInterface) {
            return;
        }

        $this->notifier->notifyAll();
    }
}
