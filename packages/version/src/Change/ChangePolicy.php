<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Entity\Review;
use Pushword\Conversation\Entity\TranslationUsage;
use Pushword\Core\Entity\LiveEditingState;
use Pushword\Core\Entity\LoginToken;
use Pushword\Core\Entity\MediaUsage;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Flat\Entity\AdminNotification;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationDelivery;
use Pushword\Newsletter\Entity\AutomationRevision;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\ClickEvent;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Entity\ContactEvent;
use Pushword\Newsletter\Entity\DeliveryEvent;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Entity\Enrollment;
use Pushword\Newsletter\Entity\SmsQuotaLock;
use Pushword\Newsletter\Entity\SmsSend;
use Pushword\Newsletter\Entity\TriggerLog;
use Pushword\Quiz\Entity\QuizResult;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Entity\SocialPostRevision;
use Pushword\Snippet\Entity\Snippet;
use Pushword\Version\Entity\ChangeLog;
use Pushword\Version\Entity\PageReview;
use Pushword\Version\Entity\VersionLog;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

#[AsAlias(ChangePolicyInterface::class)]
final class ChangePolicy implements ChangePolicyInterface
{
    /** Machine-written rows, and entities that already archive their own content. */
    private const array DEFAULTS = [
        Page::class => ChangeTracking::Deletions,
        Snippet::class => ChangeTracking::Deletions,
        Automation::class => ChangeTracking::Names,
        AutomationStep::class => ChangeTracking::Names,
        SocialPost::class => ChangeTracking::Names,
        Contact::class => ChangeTracking::Private,
        Message::class => ChangeTracking::Private,
        Review::class => ChangeTracking::Full,
        AdminNotification::class => ChangeTracking::Off,
        AutomationDelivery::class => ChangeTracking::Off,
        AutomationRevision::class => ChangeTracking::Off,
        CampaignRecipient::class => ChangeTracking::Off,
        ChangeLog::class => ChangeTracking::Off,
        ClickEvent::class => ChangeTracking::Off,
        ContactEvent::class => ChangeTracking::Off,
        DeliveryEvent::class => ChangeTracking::Off,
        DeliveryMessage::class => ChangeTracking::Off,
        Enrollment::class => ChangeTracking::Off,
        LiveEditingState::class => ChangeTracking::Off,
        LoginToken::class => ChangeTracking::Off,
        MediaUsage::class => ChangeTracking::Off,
        PageReview::class => ChangeTracking::Off,
        QuizResult::class => ChangeTracking::Off,
        SmsQuotaLock::class => ChangeTracking::Off,
        SmsSend::class => ChangeTracking::Off,
        SocialPostRevision::class => ChangeTracking::Off,
        TranslationUsage::class => ChangeTracking::Off,
        TriggerLog::class => ChangeTracking::Off,
        VersionLog::class => ChangeTracking::Off,
    ];

    /** @var array<class-string, ChangeTracking> */
    private array $resolved = [];

    /** @param array<string, string> $tracking class name => ChangeTracking value */
    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly RoleHierarchyInterface $roles,
        #[Autowire(param: 'pw.pushword_version.tracking')]
        private readonly array $tracking,
    ) {
    }

    public function actor(Request $request): ?ChangeActor
    {
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        if (! $user instanceof User || ! \in_array('ROLE_EDITOR', $this->roles->getReachableRoleNames($token->getRoleNames()), true)) {
            return null;
        }

        $credentials = ApiTokenCredentials::fromRequest($request);
        $label = $credentials?->actorLabel() ?? $user->getUserIdentifier();
        if ($token instanceof SwitchUserToken) {
            $label .= ' (via '.$token->getOriginalToken()->getUserIdentifier().')';
        }

        return new ChangeActor($label, $credentials?->token?->id);
    }

    public function tracking(object $entity): ChangeTracking
    {
        return $this->resolved[$entity::class] ??= $this->resolve($entity::class);
    }

    /** The closest configured ancestor wins, so a subclass can be tracked differently. */
    private function resolve(string $class): ChangeTracking
    {
        for ($current = $class; false !== $current; $current = get_parent_class($current)) {
            if (isset($this->tracking[$current])) {
                return ChangeTracking::from($this->tracking[$current]);
            }

            if (isset(self::DEFAULTS[$current])) {
                return self::DEFAULTS[$current];
            }
        }

        return ChangeTracking::Full;
    }
}
