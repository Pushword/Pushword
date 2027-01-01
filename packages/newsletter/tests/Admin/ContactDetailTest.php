<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Contact;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class ContactDetailTest extends AbstractAdminTestClass
{
    public function testTitleShowsTheNameAsText(): void
    {
        $client = $this->loginUser();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $audience = new Audience();
        $audience->slug = 'contact-detail';
        $audience->name = 'Contact detail';
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'newsletter@localhost.dev';

        $em->persist($audience);

        $cases = [
            ['Anne & <b>Paul</b>', 'markup@example.tld', 'Anne & <b>Paul</b> <markup@example.tld>'],
            ["Zoé d'Été", 'accent@example.tld', "Zoé d'Été <accent@example.tld>"],
            ['', 'unnamed@example.tld', 'unnamed@example.tld'],
        ];
        $contacts = [];
        foreach ($cases as [$name, $email, $title]) {
            $contact = new Contact($audience, $email);
            $contact->name = $name;
            $em->persist($contact);
            $contacts[$title] = $contact;
        }

        $em->flush();

        foreach ($contacts as $title => $contact) {
            $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id);

            self::assertResponseIsSuccessful();
            self::assertSame($title, $crawler->filter('h1.title')->text());
            self::assertCount(0, $crawler->filter('h1.title b'));
            self::assertSame($title, $crawler->filter('head > title')->text());
        }
    }
}
