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
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class ContactEditTest extends AbstractAdminTestClass
{
    public function testContactTagsSuggestExistingValuesAndAcceptNewOnes(): void
    {
        $client = $this->loginUser();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $audience = new Audience();
        $audience->slug = 'tag-edit';
        $audience->name = 'Tag edit';
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'newsletter@localhost.dev';

        $em->persist($audience);

        $contact = new Contact($audience, 'edit@example.tld')->setTags(['Existing tag']);
        $other = new Contact($audience, 'other@example.tld')->setTags(['0', 'Trail, winter', 'newsletter.contact.field.tags']);
        $em->persist($contact);
        $em->persist($other);
        $em->flush();

        $id = $contact->id;
        $url = '/admin/newsletter/contact/'.$id.'/edit';

        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#Contact_tags[multiple][data-ea-widget="ea-autocomplete"][data-ea-autocomplete-allow-item-create="true"]:not([required])');
        self::assertSelectorTextSame('.form-group:has(#Contact_tags) .form-help', 'Search for a tag or type a new one.');
        self::assertSelectorTextSame('#Contact_tags option[value="Trail, winter"]', 'Trail, winter');
        self::assertSelectorTextSame('#Contact_tags option[value="0"]', '0');
        self::assertSelectorExists('#Contact_tags option[value="Existing tag"][selected]');

        $form = $crawler->filter('form[name="Contact"]')->form();
        $form->disableValidation();
        $form['Contact[tags]'] = ['Existing tag', 'Trail, winter', 'New tag'];
        $form['Contact[email]'] = '';
        $crawler = $client->submit($form);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextSame('.global-invalid-feedback[role="alert"]', 'A contact needs an email address or a phone number.');
        self::assertSelectorExists('#Contact_tags option[value="New tag"][selected]');
        self::assertSelectorTextSame('#Contact_tags option[value="newsletter.contact.field.tags"]', 'newsletter.contact.field.tags');

        $form = $crawler->filter('form[name="Contact"]')->form();
        $form['Contact[email]'] = 'edit@example.tld';
        $client->submit($form);
        self::assertResponseRedirects();

        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing(['Existing tag', 'New tag', 'Trail, winter'], $crawler->filter('#Contact_tags option[selected]')->each(static fn (Crawler $option): string => $option->text()));

        $form = $crawler->filter('form[name="Contact"]')->form();
        $client->request(Request::METHOD_POST, $form->getUri(), array_replace_recursive($form->getPhpValues(), [
            'Contact' => ['tags' => [['not a tag value']]],
        ]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="Contact"]')->form();
        $form['Contact[tags]'] = [];
        $client->submit($form);
        self::assertResponseRedirects();

        $savedContact = $client->getContainer()->get(EntityManagerInterface::class)->find(Contact::class, $id);
        self::assertInstanceOf(Contact::class, $savedContact);
        self::assertSame([], $savedContact->getTagList());
    }
}
