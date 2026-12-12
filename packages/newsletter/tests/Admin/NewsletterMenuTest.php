<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Repository\UserRepository;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class NewsletterMenuTest extends AbstractNewsletterTestCase
{
    public function testTheSidebarLinksToCampaigns(): void
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign');

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('aside')->selectLink('Campaigns');
        self::assertCount(1, $link);
        self::assertSame('/admin/newsletter/campaign', parse_url($link->link()->getUri(), \PHP_URL_PATH));
    }
}
