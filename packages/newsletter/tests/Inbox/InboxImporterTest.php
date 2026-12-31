<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageReader;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Service\MediaUploadValidator;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\InboxMessage;
use Pushword\Newsletter\Inbox\BodyConverter;
use Pushword\Newsletter\Inbox\ImagePublisher;
use Pushword\Newsletter\Inbox\InboxImporter;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Repository\InboxMessageRepository;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Pushword\Newsletter\Tests\Bounce\InMemorySource;

#[Group('integration')]
final class InboxImporterTest extends AbstractNewsletterTestCase
{
    /** @var list<int> */
    private array $mediaIds = [];

    protected function tearDown(): void
    {
        foreach ($this->mediaIds as $id) {
            $media = $this->entityManager->find(Media::class, $id);
            if ($media instanceof Media) {
                $this->entityManager->remove($media);
            }
        }

        $this->entityManager->flush();
        parent::tearDown();
    }

    public function testAMailBecomesADraftAndNothingIsSent(): void
    {
        $audience = $this->createAudience();
        $source = new InMemorySource([7 => MailFixture::mail('<p>Hello <b>you</b></p>', subject: 'News')]);

        self::assertSame(['scanned' => 1, 'drafts' => 1, 'ignored' => 0, 'failed' => 0], $this->import($source, $audience));
        self::assertSame([7], $source->read);

        [$campaign] = $this->campaigns($audience);
        self::assertTrue($campaign->isDraft());
        self::assertSame('News', $campaign->subject);
        self::assertSame('Hello **you**', $campaign->bodyMarkdown);
        self::assertSame([], $campaign->segment, 'the whole audience');

        $message = $this->messageOf($campaign);
        self::assertSame(MailFixture::SENDER, $message->sender);
        self::assertNull($message->previewedAt);
    }

    public function testASenderNobodyDeclaredAndAMachineAreIgnored(): void
    {
        $audience = $this->createAudience();
        $source = new InMemorySource([
            1 => MailFixture::mail('<p>Buy</p>', from: 'stranger@example.tld'),
            2 => MailFixture::mail('<p>I am away</p>', headers: ['Auto-Submitted: auto-replied']),
        ]);

        self::assertSame(['scanned' => 2, 'drafts' => 0, 'ignored' => 2, 'failed' => 0], $this->import($source, $audience));
        self::assertSame([1, 2], $source->read, 'or every pass would read them again');
        self::assertSame([], $this->campaigns($audience));
    }

    public function testASenderIsRecognisedWhateverTheCase(): void
    {
        $audience = $this->createAudience();
        $source = new InMemorySource([MailFixture::mail('<p>Hi</p>', from: 'AUTHOR@example.tld')]);

        self::assertSame(1, $this->importer()->import($source, $audience, [' Author@Example.tld '])['drafts']);
    }

    /** A server that refuses the flag shows the mail as unread again and again. */
    public function testAMailReadAgainDoesNotMakeASecondDraft(): void
    {
        $audience = $this->createAudience();
        $source = new InMemorySource([1 => MailFixture::mail('<p>Hi</p>', id: 'same')], unflaggable: [1]);

        $this->import($source, $audience);
        self::assertSame(['scanned' => 1, 'drafts' => 0, 'ignored' => 1, 'failed' => 0], $this->import($source, $audience));
        self::assertCount(1, $this->campaigns($audience));

        // Deleted by its author, the draft does not come back either.
        $this->messageOf($this->campaigns($audience)[0])->markPreviewed();
        $this->entityManager->flush();
        self::getContainer()->get(CampaignRepository::class)->deleteAtVersion($this->campaigns($audience)[0]);
        $this->entityManager->clear();

        $audience = $this->reload($audience);
        self::assertSame(1, $this->import($source, $audience)['ignored']);
        self::assertSame([], $this->campaigns($audience));
    }

    public function testAMailThatCannotBeReadIsMarkedAndTheNextOneIsDrafted(): void
    {
        $source = new InMemorySource([
            1 => "From: author@example.tld\r\nDate: not a date at all\r\n\r\nHello",
            2 => MailFixture::mail('<p>Hi</p>'),
        ]);

        self::assertSame(['scanned' => 2, 'drafts' => 1, 'ignored' => 0, 'failed' => 1], $this->import($source, $this->createAudience()));
        self::assertSame([1, 2], $source->read);
    }

    public function testAMailAlreadyDraftedDoesNotHideTheNextOne(): void
    {
        $audience = $this->createAudience();
        $known = MailFixture::mail('<p>One</p>');
        $this->import(new InMemorySource([$known]), $audience);

        $source = new InMemorySource([$known, MailFixture::mail('<p>Two</p>')]);

        self::assertSame(['scanned' => 2, 'drafts' => 1, 'ignored' => 1, 'failed' => 0], $this->import($source, $audience));
    }

    public function testALongSubjectIsCutBetweenCharacters(): void
    {
        $audience = $this->createAudience();
        $subject = '=?UTF-8?B?'.base64_encode(str_repeat('é', 300)).'?=';

        $this->import(new InMemorySource([MailFixture::mail('<p>Hi</p>', subject: $subject)]), $audience);

        self::assertSame(str_repeat('é', 255), $this->campaigns($audience)[0]->subject);
    }

    public function testOneMailMayBeWrittenToTwoAudiences(): void
    {
        $raw = MailFixture::mail('<p>Hi</p>', id: 'both');

        self::assertSame(1, $this->import(new InMemorySource([$raw]), $this->createAudience())['drafts']);
        self::assertSame(1, $this->import(new InMemorySource([$raw]), $this->createAudience())['drafts']);
    }

    /** A mail that kills the pass is given up by the next one, and reported. */
    public function testAMailThatInterruptedAPassIsNotTriedForEver(): void
    {
        $audience = $this->createAudience();
        $source = new InMemorySource([3 => MailFixture::mail('<p>Hi</p>', files: [
            'broken.jpg' => ['type' => 'image/jpeg', 'bytes' => substr(MailFixture::photo(), 0, 120)],
        ])]);

        $container = self::getContainer();
        $dying = self::createStub(LoggerInterface::class);
        $dying->method('warning')->willThrowException(new LogicException('killed'));

        try {
            new InboxImporter(
                $container->get(BodyConverter::class),
                new ImagePublisher($container->get(ImageReader::class), $container->get(MediaRepository::class), $container->get(MediaUploadValidator::class), $this->entityManager, $dying),
                $container->get(InboxMessageRepository::class),
                $this->entityManager,
                $dying,
                $container->get('limiter.newsletter_inbox'),
            )->import($source, $audience, [MailFixture::SENDER]);
            self::fail('The pass was not interrupted.');
        } catch (LogicException $logicException) {
            self::assertSame('killed', $logicException->getMessage());
        }

        self::assertSame([], $source->read);
        $this->entityManager->clear();
        $audience = $this->reload($audience);

        self::assertSame(['scanned' => 1, 'drafts' => 0, 'ignored' => 0, 'failed' => 1], $this->import($source, $audience));
        self::assertSame([3], $source->read);
        self::assertSame([], $this->campaigns($audience));
    }

    public function testTooManyMailsWaitUnread(): void
    {
        $audience = $this->createAudience();
        $source = new InMemorySource(array_map(static fn (int $i): string => MailFixture::mail('<p>'.$i.'</p>'), range(0, 11)));

        self::assertSame(['scanned' => 10, 'drafts' => 10, 'ignored' => 0, 'failed' => 0], $this->import($source, $audience));
        self::assertSame(range(0, 9), $source->read);
    }

    public function testPhotosArePublishedWithoutWhatTheySayOfTheirAuthor(): void
    {
        $audience = $this->createAudience();
        $photo = MailFixture::photo(2000, 1000);
        self::assertStringContainsString('GPS 43.2965', $photo);

        $this->import(new InMemorySource([MailFixture::mail(
            '<p>Look</p><img src="cid:me.jpg">',
            subject: 'My shop',
            files: [
                'me.jpg' => ['type' => 'image/jpeg', 'bytes' => $photo, 'inline' => true],
                'prices.pdf' => ['type' => 'application/pdf', 'bytes' => '%PDF-1.4'],
                'broken.jpg' => ['type' => 'image/jpeg', 'bytes' => substr($photo, 0, 120)],
            ],
        )]), $audience);

        [$campaign] = $this->campaigns($audience);
        self::assertSame(1, preg_match('#^Look\n\n!\[\]\(/media/(newsletter-[0-9a-f]{16}\.jpg)\)$#', $campaign->bodyMarkdown, $matches), $campaign->bodyMarkdown);

        $media = $this->media($matches[1]);
        self::assertSame('My shop', $media->getAlt());
        self::assertSame([1600, 800], [$media->getWidth(), $media->getHeight()]);
        self::assertStringNotContainsString('GPS 43.2965', self::getContainer()->get(MediaStorageAdapter::class)->read($matches[1]));

        $message = $this->messageOf($campaign);
        self::assertSame(['broken.jpg'], $message->unreadableImages);
        self::assertSame(['prices.pdf'], $message->leftOutAttachments);
    }

    /** Correcting a newsletter means sending it again, photos included. */
    public function testTheSamePhotoSentAgainIsTheSameMedia(): void
    {
        $audience = $this->createAudience();
        $files = ['a.jpg' => ['type' => 'image/jpeg', 'bytes' => MailFixture::photo(red: 11)]];

        $this->import(new InMemorySource([
            MailFixture::mail('<p>One</p>', files: $files),
            MailFixture::mail('<p>Two</p>', files: $files),
        ]), $audience);

        [$first, $second] = $this->campaigns($audience);
        $image = substr($first->bodyMarkdown, (int) strpos($first->bodyMarkdown, '/media/'), -1);
        self::assertStringContainsString($image, $second->bodyMarkdown);
        $this->media(basename($image));
    }

    /** @return array{scanned: int, drafts: int, ignored: int, failed: int} */
    private function import(InMemorySource $source, Audience $audience): array
    {
        return $this->importer()->import($source, $audience, [MailFixture::SENDER]);
    }

    private function importer(): InboxImporter
    {
        return self::getContainer()->get(InboxImporter::class);
    }

    private function reload(Audience $audience): Audience
    {
        return $this->entityManager->find(Audience::class, $audience->id) ?? self::fail('The audience is gone.');
    }

    /** @return list<Campaign> */
    private function campaigns(Audience $audience): array
    {
        return self::getContainer()->get(CampaignRepository::class)->findBy(['audience' => $audience], ['id' => 'ASC']);
    }

    private function messageOf(Campaign $campaign): InboxMessage
    {
        return self::getContainer()->get(InboxMessageRepository::class)->findOneBy(['campaign' => $campaign]) ?? self::fail('No mail is recorded for this campaign.');
    }

    private function media(string $fileName): Media
    {
        $media = self::getContainer()->get(MediaRepository::class)->findOneBy(['fileName' => $fileName]) ?? self::fail('No media '.$fileName);
        $this->mediaIds[] = (int) $media->id;

        return $media;
    }
}
