<?php

declare(strict_types=1);

namespace Pushword\Admin\EventSubscriber;

use Pushword\Core\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Sets the Symfony locale based on the authenticated user's locale preference.
 *
 * This subscriber only applies to admin routes (/admin/*) to ensure that:
 * - Admin interface uses the user's preferred locale
 * - Public page rendering always uses page.locale (handled by PageController)
 * - No collision between user.locale and page.locale
 */
#[AutoconfigureTag('kernel.event_subscriber')]
final readonly class UserLocaleSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private LocaleSwitcher $localeSwitcher,
    ) {
    }

    /**
     * The user is known once the firewall (8) has run. Symfony has given the
     * request locale to its services by then, hence the switcher.
     *
     * @return array<string, list<array{0: string, 1?: int}|int|string>|string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onKernelRequest', 7]],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        // Only apply to admin routes - public pages use page.locale (see PageController::show())
        // This ensures page.locale always has priority over user.locale for page rendering
        if (
            ! str_starts_with($request->getPathInfo(), '/admin')
            && ! str_starts_with($request->getPathInfo(), '/login')) {
            return;
        }

        $user = $this->security->getUser();

        if (! $user instanceof User) {
            return;
        }

        $locale = $user->locale;

        if ('' === $locale) {
            return;
        }

        $request->setLocale($locale);
        $this->localeSwitcher->setLocale($locale);
    }
}
