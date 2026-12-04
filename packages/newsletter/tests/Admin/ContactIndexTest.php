<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Contact;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class ContactIndexTest extends AbstractAdminTestClass
{
    public function testTagLinksAndFiltersMatchCompleteTags(): void
    {
        $client = $this->loginUser();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $audience = new Audience();
        $audience->slug = 'tag-filter';
        $audience->name = 'Tag filter';
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'newsletter@localhost.dev';

        $em->persist($audience);

        $tag = 'été_%/"0"';
        foreach ([
            'match' => ['0', 'VIP', $tag],
            'near' => ['VIP-pro', 'vip', 'été_ab/"0"'],
            'empty' => [],
        ] as $name => $tags) {
            $contact = new Contact($audience, $name.'@example.tld');
            $contact->setTags($tags);
            $em->persist($contact);
        }

        $secondMatch = new Contact($audience, 'pending@example.tld');
        $secondMatch->setTags([$tag])->optIn(true);
        $em->persist($secondMatch);
        $em->flush();

        $url = '/admin/newsletter/contact';
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#modal-filters #modal-apply-button'));

        $filters = [
            'audience' => ['comparison' => '=', 'value' => $audience->id],
            'status' => ['comparison' => '=', 'value' => 'prospect'],
        ];
        $crawler = $client->request(Request::METHOD_GET, $url, ['filters' => $filters]);
        self::assertResponseIsSuccessful();
        self::assertSame(['empty@example.tld', 'near@example.tld', 'match@example.tld'], $this->identities($crawler));
        self::assertCount(1, $crawler->selectLink($tag));

        $crawler = $client->click($crawler->selectLink($tag)->link());
        self::assertResponseIsSuccessful();
        self::assertSame(['match@example.tld'], $this->identities($crawler));
        $removeTag = $crawler->filter('a[aria-label^="Remove tag filter"]');
        self::assertSame($tag, $removeTag->text());
        $crawler = $client->click($removeTag->link());
        self::assertResponseIsSuccessful();
        self::assertSame(['empty@example.tld', 'near@example.tld', 'match@example.tld'], $this->identities($crawler));

        foreach ([
            'VIP' => ['match@example.tld'],
            '0' => ['match@example.tld'],
            'missing' => [],
            '' => ['pending@example.tld', 'empty@example.tld', 'near@example.tld', 'match@example.tld'],
        ] as $value => $expected) {
            $crawler = $client->request(Request::METHOD_GET, $url, ['filters' => ['audience' => $filters['audience'], 'tags' => (string) $value]]);
            self::assertResponseIsSuccessful();
            self::assertSame($expected, $this->identities($crawler));
        }

        $crawler = $client->request(Request::METHOD_GET, $url.'/render-filters', ['filters' => ['tags' => $tag]]);
        self::assertResponseIsSuccessful();
        $input = $crawler->filter('input[name="filters[tags]"]');
        self::assertSame($tag, $input->attr('value'));
        self::assertNull($input->attr('required'));
        self::assertSame('Tags', $crawler->filter('a[id="'.$input->attr('aria-labelledby').'"]')->text());
    }

    /** @return list<string> */
    private function identities(Crawler $crawler): array
    {
        return $crawler->filter('.pw-newsletter-contact-identity')->each(static fn (Crawler $link): string => $link->text());
    }
}
