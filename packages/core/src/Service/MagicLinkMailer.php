<?php

declare(strict_types=1);

namespace Pushword\Core\Service;

use Doctrine\ORM\EntityManagerInterface;
use Pushword\Core\Entity\LoginToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\LoginTokenRepository;
use Pushword\Core\Service\Email\NotificationEmailSender;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MagicLinkMailer
{
    public function __construct(
        private NotificationEmailSender $emailSender,
        private EntityManagerInterface $em,
        private LoginTokenRepository $tokenRepo,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private SiteRegistry $apps,
    ) {
    }

    public function sendPasswordResetLink(User $user): void
    {
        $this->tokenRepo->invalidateUserTokens($user, LoginToken::TYPE_PASSWORD_RESET);

        $plainToken = bin2hex(random_bytes(32));

        $token = new LoginToken($user, LoginToken::TYPE_PASSWORD_RESET);
        $token->setToken($plainToken);

        $this->em->persist($token);
        $this->em->flush();

        $urlToken = base64_encode($user->id.':'.$plainToken);

        $resetUrl = $this->generateLiveUrl(
            'pushword_login_set_password',
            ['token' => $urlToken],
        );

        $appName = $this->apps->get()->getStr('name') ?: $this->apps->get()->getMainHost();

        $envelope = $this->emailSender->resolveEnvelope(
            toConfigKey: [$user->email],
        );

        $locale = $this->localeOf($user);
        $this->emailSender->sendTemplated(
            $envelope,
            $this->translator->trans('forgotPasswordEmailSubject', ['%appName%' => $appName], locale: $locale),
            '@Pushword/user/email/password_reset.html.twig',
            [
                'user' => $user,
                'resetUrl' => $resetUrl,
                'appName' => $appName,
                'locale' => $locale,
                'expiresInMinutes' => LoginToken::TTL_SECONDS / 60,
            ],
        );
    }

    public function sendMagicLink(User $user): void
    {
        $this->tokenRepo->invalidateUserTokens($user, LoginToken::TYPE_LOGIN);
        $this->tokenRepo->invalidateUserTokens($user, LoginToken::TYPE_SET_PASSWORD);

        $loginPlainToken = bin2hex(random_bytes(32));
        $setPasswordPlainToken = bin2hex(random_bytes(32));

        $loginToken = new LoginToken($user, LoginToken::TYPE_LOGIN);
        $loginToken->setToken($loginPlainToken);

        $this->em->persist($loginToken);

        $setPasswordToken = new LoginToken($user, LoginToken::TYPE_SET_PASSWORD);
        $setPasswordToken->setToken($setPasswordPlainToken);

        $this->em->persist($setPasswordToken);

        $this->em->flush();

        $loginUrlToken = base64_encode($user->id.':'.$loginPlainToken);
        $setPasswordUrlToken = base64_encode($user->id.':'.$setPasswordPlainToken);

        $loginUrl = $this->generateLiveUrl(
            'pushword_login_magic',
            ['token' => $loginUrlToken],
        );

        $setPasswordUrl = $this->generateLiveUrl(
            'pushword_login_set_password',
            ['token' => $setPasswordUrlToken],
        );

        $appName = $this->apps->get()->getStr('name') ?: $this->apps->get()->getMainHost();

        $envelope = $this->emailSender->resolveEnvelope(
            toConfigKey: [$user->email],
        );

        $locale = $this->localeOf($user);
        $this->emailSender->sendTemplated(
            $envelope,
            $this->translator->trans('magicLinkEmailSubject', ['%appName%' => $appName], locale: $locale),
            '@Pushword/user/email/magic_link.html.twig',
            [
                'user' => $user,
                'loginUrl' => $loginUrl,
                'setPasswordUrl' => $setPasswordUrl,
                'appName' => $appName,
                'locale' => $locale,
                'expiresInMinutes' => LoginToken::TTL_SECONDS / 60,
            ],
        );
    }

    public function sendLoginCode(LoginToken $token): bool
    {
        $code = sprintf('%08d', random_int(0, 99_999_999));
        $codeHash = password_hash($code, \PASSWORD_DEFAULT);
        if (! $this->tokenRepo->issueLoginCode($token, $codeHash)) {
            return false;
        }

        $appName = $this->apps->get()->getStr('name') ?: $this->apps->get()->getMainHost();
        $locale = $this->localeOf($token->user);
        $sent = $this->emailSender->sendTemplated(
            $this->emailSender->resolveEnvelope(toConfigKey: [$token->user->email]),
            $this->translator->trans('magicLinkCodeEmailSubject', ['%appName%' => $appName], locale: $locale),
            '@Pushword/user/email/login_code.html.twig',
            ['code' => $code, 'appName' => $appName, 'locale' => $locale, 'expiresInMinutes' => LoginToken::CODE_TTL_SECONDS / 60],
        );
        if (! $sent) {
            $this->tokenRepo->discardLoginCode($token, $codeHash);
        }

        return $sent;
    }

    /** The language chosen on the account, or the one of the site when none was. */
    private function localeOf(User $user): string
    {
        return '' !== $user->locale ? $user->locale : $this->translator->getLocale();
    }

    /** @param array<string, string> $parameters */
    private function generateLiveUrl(string $route, array $parameters): string
    {
        $path = $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);

        return rtrim($this->apps->get()->getStr('base_live_url'), '/').$path;
    }
}
