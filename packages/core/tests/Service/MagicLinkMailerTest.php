<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\LoginToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\LoginTokenRepository;
use Pushword\Core\Service\Email\NotificationEmailSender;
use Pushword\Core\Service\MagicLinkMailer;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

#[Group('integration')]
final class MagicLinkMailerTest extends KernelTestCase
{
    public function testAccountButtonsRemainReadableWithoutBackgrounds(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $context = [
            'user' => ['username' => 'Reader'],
            'appName' => 'Example',
            'expiresInMinutes' => 60,
            'loginUrl' => 'https://example.test/login',
            'setPasswordUrl' => 'https://example.test/set',
            'resetUrl' => 'https://example.test/reset',
            'locale' => 'en',
        ];

        $expectedLinks = [
            'magic_link' => [
                ['url' => $context['loginUrl'], 'background' => '#eff6ff'],
                ['url' => $context['setPasswordUrl'], 'background' => '#ecfdf5'],
            ],
            'password_reset' => [
                ['url' => $context['resetUrl'], 'background' => '#eff6ff'],
            ],
        ];

        foreach ($expectedLinks as $template => $expected) {
            $links = new Crawler($twig->render('@Pushword/user/email/'.$template.'.html.twig', $context))->filter('a');
            self::assertCount(\count($expected), $links);
            $links->each(static function (Crawler $link, int $index) use ($expected): void {
                $style = $link->attr('style');
                self::assertIsString($style);
                self::assertSame($expected[$index]['url'], $link->attr('href'));
                self::assertStringContainsString('; color: #1f2937;', $style);
                self::assertStringContainsString('border: 2px solid', $style);
                self::assertStringContainsString('background-color: '.$expected[$index]['background'].';', $style);
            });
        }
    }

    public function testFailedCodeDeliveryCanBeRetriedImmediately(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = 'failed-code-'.bin2hex(random_bytes(8)).'@example.tld';

        $token = new LoginToken($user)->setToken(bin2hex(random_bytes(32)));
        $em->persist($user);
        $em->persist($token);
        $em->flush();

        $transport = new class implements MailerInterface {
            public int $attempts = 0;

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                ++$this->attempts;

                throw new TransportException('Delivery refused');
            }
        };
        $apps = self::getContainer()->get(SiteRegistry::class);
        $mailer = new MagicLinkMailer(
            new NotificationEmailSender($transport, $apps, self::getContainer()->get(Environment::class), null),
            $em,
            self::getContainer()->get(LoginTokenRepository::class),
            self::getContainer()->get('router'),
            self::getContainer()->get(TranslatorInterface::class),
            $apps,
        );

        try {
            self::assertFalse($mailer->sendLoginCode($token));
            self::assertNull($token->loginCodeHash);
            self::assertNull($token->loginCodeExpiresAt);
            self::assertFalse($mailer->sendLoginCode($token));
            self::assertSame(2, $transport->attempts);
        } finally {
            $em->remove($user);
            $em->flush();
        }
    }

    /**
     * Whoever is signed out has no request in their language: the account holds it.
     *
     * @param non-empty-string $reset
     * @param non-empty-string $login
     */
    #[TestWith(['fr', 'fr', 'Réinitialiser votre mot de passe pour', 'Votre lien de connexion pour'])]
    #[TestWith(['', 'en', 'Reset your password for', 'Your login link for'])]
    public function testTheLinksAreSentInTheLanguageOfTheAccount(string $locale, string $lang, string $reset, string $login): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = 'account-language-'.bin2hex(random_bytes(6)).'@example.tld';
        $user->locale = $locale;

        $em->persist($user);
        $em->flush();

        $mailer = self::getContainer()->get(MagicLinkMailer::class);

        try {
            $mailer->sendPasswordResetLink($user);
            $mailer->sendMagicLink($user);
            $messages = self::getMailerMessages();
            foreach ([$reset, $login] as $index => $subject) {
                $message = $messages[$index] ?? null;
                self::assertInstanceOf(TemplatedEmail::class, $message);
                self::assertStringStartsWith($subject, (string) $message->getSubject());
                self::assertStringContainsString('<html lang="'.$lang.'">', (string) $message->getHtmlBody());
            }
        } finally {
            $em->remove($user);
            $em->flush();
        }
    }

    public function testLinksUseConfiguredLiveOriginInsteadOfTheRequestHost(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = 'host-safe-link-'.uniqid().'@example.tld';

        $entityManager->persist($user);
        $entityManager->flush();

        $transport = new class implements TransportInterface {
            /** @var list<RawMessage> */
            public array $messages = [];

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->messages[] = $message;

                return null;
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        };

        $apps = self::getContainer()->get(SiteRegistry::class);
        $router = self::getContainer()->get('router');
        $router->getContext()->setHost('attacker.example');
        $emailSender = new NotificationEmailSender(
            new Mailer($transport),
            $apps,
            self::getContainer()->get(Environment::class),
            null,
        );
        $mailer = new MagicLinkMailer(
            $emailSender,
            $entityManager,
            self::getContainer()->get(LoginTokenRepository::class),
            $router,
            self::getContainer()->get(TranslatorInterface::class),
            $apps,
        );

        try {
            $mailer->sendMagicLink($user);
            self::assertCount(1, $transport->messages);
            $message = $transport->messages[0];
            self::assertInstanceOf(TemplatedEmail::class, $message);
            $context = $message->getContext();

            foreach (['loginUrl', 'setPasswordUrl'] as $key) {
                self::assertIsString($context[$key]);
                self::assertStringStartsWith('https://localhost.dev/login/', $context[$key]);
                self::assertStringNotContainsString('attacker.example', $context[$key]);
            }
        } finally {
            $entityManager->remove($user);
            $entityManager->flush();
        }
    }
}
