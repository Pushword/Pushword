<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use App\Entity\User;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Entity\Review;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Entity\SocialPostRevision;
use Pushword\Version\Change\ChangeJournal;
use Pushword\Version\Change\ChangeRestorer;
use Pushword\Version\Change\EntitySnapshot;
use Pushword\Version\Entity\ChangeLog;
use Pushword\Version\MediaArchive\MediaArchive;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[Group('integration')]
final class ChangeJournalTest extends AbstractAdminTestClass
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->em->getConnection()->executeStatement('DELETE FROM change_log');
    }

    public function testAnUpdateIsJournaledWithItsAuthorAndCanBeReverted(): void
    {
        $user = $this->user('changed@example.test');
        $this->actAs('boss@example.test');

        $user->username = 'After';
        $user->setPassword('new-hash');
        $user->setRoles(['ROLE_EDITOR']);
        $this->em->flush();

        $log = $this->last();
        self::assertSame([User::class, (string) $user->id, ChangeLog::UPDATED, 'boss@example.test'], [$log->type, $log->subjectId, $log->action, $log->actor]);
        self::assertSame(['Before', 'After'], $log->changes()['username']);
        self::assertSame([EntitySnapshot::OMITTED, EntitySnapshot::OMITTED], $log->changes()['password']);
        self::assertFalse($this->restorer()->canRestore($log), 'a secret cannot be put back');

        $user->username = 'Later';
        $this->em->flush();
        $log = $this->last();
        self::assertTrue($this->restorer()->restore($log));
        self::assertSame('After', $user->username);
        self::assertSame(ChangeLog::RESTORED, $this->last()->action);
        self::assertFalse($this->restorer()->restore($log), 'the subject changed since');
    }

    public function testGoingBackToACarouselVersionIsJournaledAsARestoration(): void
    {
        $post = new SocialPost();
        $post->host = 'journal-restore.example';
        $post->spec = ['page' => 'article', 'network' => 'linkedin', 'format' => 'linkedin-4-5', 'slides' => [['title' => 'First']]];

        $this->em->persist($post);
        $this->em->flush();
        $this->actAs('boss@example.test');
        $post->spec = [...$post->spec, 'caption' => 'Second'];
        $this->em->flush();
        self::assertSame(ChangeLog::UPDATED, $this->last()->action);

        $first = $this->em->getRepository(SocialPostRevision::class)->findFor($post, 1);
        self::assertNotNull($first);
        $post->restore($first);
        $this->em->flush();
        self::assertSame(ChangeLog::RESTORED, $this->last()->action);
        self::assertArrayNotHasKey('restoredFrom', $this->last()->changes());

        $post->spec = [...$post->spec, 'caption' => 'Third'];
        $this->em->flush();
        self::assertSame(ChangeLog::UPDATED, $this->last()->action);
        self::assertArrayNotHasKey('restoredFrom', $this->last()->changes());

        $this->em->remove($post);
        $this->em->flush();
    }

    public function testNothingIsWrittenWithoutATeamMember(): void
    {
        $user = $this->user('command@example.test');
        $user->username = 'From a command';
        $this->em->flush();

        self::getContainer()->get(RequestStack::class)->push(Request::create('/'));
        $user->username = 'From a visitor';
        $this->em->flush();
        $this->actAs('customer@example.test', 'ROLE_USER');
        $user->username = 'From a signed-in customer';
        $this->em->flush();
        self::getContainer()->get(ChangeJournal::class)->record('site_file', 1, [], ['a' => 1]);

        self::assertSame(0, $this->entries());
    }

    public function testADeletedPageComesBackUnderItsIdentifier(): void
    {
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'journal-deleted';
        $page->h1 = 'Deleted page';
        $page->mainContent = 'Its content';
        $this->em->persist($page);
        $this->em->flush();

        $id = $page->id;
        $this->actAs('boss@example.test');

        $page->h1 = 'Edited page';
        $this->em->flush();
        self::assertSame(0, $this->entries(), 'page edits already have their own history');

        $this->em->remove($page);
        $this->em->flush();
        $this->em->clear();

        $log = $this->last();
        self::assertSame(ChangeLog::DELETED, $log->action);
        self::assertTrue($this->restorer()->restore($log));
        $restored = $this->em->find(Page::class, $id);
        self::assertNotNull($restored);
        self::assertSame(['Edited page', 'Its content', 'journal-deleted'], [$restored->h1, $restored->mainContent, $restored->slug]);
        self::assertFalse($this->restorer()->restore($log), 'it exists again');

        $this->em->remove($restored);
        $this->em->flush();
    }

    public function testAMediaRecoversItsReplacedAndDeletedBytes(): void
    {
        $storage = self::getContainer()->get(MediaStorageAdapter::class);
        $storage->write('journal.gpx', '<gpx>1</gpx>');
        $media = new Media();
        $media->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'));
        $media->setFileName('journal.gpx')->setAlt('Trace')->setMimeType('application/gpx+xml');
        $media->size = 12;
        $media->setHash(sha1('<gpx>1</gpx>', true));
        $this->em->persist($media);
        $this->em->flush();

        $id = $media->id;
        $this->actAs('boss@example.test');

        $storage->write('journal.gpx', '<gpx>22</gpx>');
        $media->setHash(sha1('<gpx>22</gpx>', true));
        $media->size = 13;
        $this->em->flush();

        $log = $this->last();
        self::assertArrayHasKey(MediaArchive::CHANGE, $log->changes());
        self::assertTrue($this->restorer()->restore($log));
        self::assertSame('<gpx>1</gpx>', $storage->read('journal.gpx'));
        self::assertSame(12, $media->size);

        $this->em->remove($media);
        $this->em->flush();
        self::assertFalse($storage->fileExists('journal.gpx'));
        $this->em->clear();

        self::assertTrue($this->restorer()->restore($this->last()));
        self::assertSame('<gpx>1</gpx>', $storage->read('journal.gpx'));
        $restored = $this->em->find(Media::class, $id);
        self::assertSame('Trace', $restored?->getAlt());

        $this->em->remove($restored);
        $this->em->flush();
    }

    public function testPersonalDataNeverEntersTheJournal(): void
    {
        $message = new Message();
        $message->host = 'localhost.dev';
        $message->setContent('Call me on 0600000000');
        $message->authorEmail = 'visitor@example.test';
        $this->em->persist($message);
        $this->em->flush();

        $this->actAs('boss@example.test');
        $message->setContent('Edited 0600000000');
        $this->em->flush();
        self::assertSame(['content' => [EntitySnapshot::OMITTED, EntitySnapshot::OMITTED]], $this->last()->changes());

        $this->em->remove($message);
        $this->em->flush();
        $log = $this->last();
        self::assertSame([ChangeLog::DELETED, null, []], [$log->action, $log->label, $log->changes()]);
    }

    public function testAListenerFlushingAgainLosesNoEntry(): void
    {
        $user = $this->user('nested@example.test');
        $this->actAs('boss@example.test');
        $listener = new class {
            public ?User $user = null;

            public function postFlush(PostFlushEventArgs $event): void
            {
                $user = $this->user;
                $this->user = null;
                if ($user instanceof User) {
                    $user->locale = 'fr';
                    $event->getObjectManager()->flush();
                }
            }
        };
        $listener->user = $user;
        $this->em->getEventManager()->addEventListener(Events::postFlush, $listener);

        $user->username = 'After';
        $this->em->flush();

        $logs = $this->em->getRepository(ChangeLog::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(['username', 'locale'], array_map(static fn (ChangeLog $log): string => implode(',', array_keys($log->changes())), $logs));
    }

    public function testADirectWriteIsJournaledOnce(): void
    {
        $this->actAs('boss@example.test');
        $journal = self::getContainer()->get(ChangeJournal::class);
        $journal->record('site_settings', 'home', ['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3], 'Home');
        $journal->record('site_settings', 'home', ['a' => 1], ['a' => 1]);

        self::assertSame(1, $this->entries());
        $log = $this->last();
        self::assertSame(['b' => [2, 3]], $log->changes());
        self::assertFalse($this->restorer()->canRestore($log));
    }

    public function testRetentionOnlyRemovesOldEntries(): void
    {
        $this->actAs('boss@example.test');
        $journal = self::getContainer()->get(ChangeJournal::class);
        $journal->record('old', 1, [], ['a' => 1]);
        $this->em->getConnection()->executeStatement('UPDATE change_log SET created_at = ?', [new DateTimeImmutable('-366 days')->format('Y-m-d H:i:s')]);
        $journal->record('recent', 1, [], ['a' => 1]);

        $archive = self::getContainer()->get(MediaArchive::class);
        $old = \dirname($archive->path('20200101/x'));
        @mkdir($old, 0o777, true);

        new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('pw:version:prune'))->execute([]);

        self::assertSame(1, $this->entries());
        self::assertSame('recent', $this->last()->type);
        self::assertDirectoryDoesNotExist($old);
    }

    public function testTheAdminAndItsApiShowTheExactValues(): void
    {
        self::ensureKernelShutdown();
        $client = $this->loginUser();
        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->em->getConnection()->insert('change_log', [
            'type' => 'site_settings', 'subject_id' => 'home', 'action' => 'updated', 'actor' => 'boss@example.test',
            'created_at' => '2026-01-01 00:00:00', 'payload' => ChangeLog::encode(['text' => ["a\n  b", null]]),
        ], ['payload' => ParameterType::LARGE_OBJECT]);
        $id = $this->last()->id;

        $client->request(Request::METHOD_GET, '/admin/change-log');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'boss@example.test');
        $client->request(Request::METHOD_GET, '/admin/change-log/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'text');
        $client->request(Request::METHOD_GET, '/admin/change-log/'.$id.'/data');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertSame(['text' => ['before' => "a\n  b", 'after' => null]], $data['changes']);
        self::assertFalse($data['restorable']);

        $client->request(Request::METHOD_POST, '/admin/change-log/'.$id.'/restore', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testARelationChangeIsRevertedAndADeletedRowGetsItsRelationsBack(): void
    {
        [$first, $second] = $this->em->getRepository(Media::class)->findBy([], ['id' => 'ASC'], 2);
        $review = new Review();
        $review->host = 'localhost.dev';
        $review->setContent('Great');
        $review->addMedia($first);
        $this->em->persist($review);
        $this->em->flush();

        $id = $review->id;
        $this->actAs('boss@example.test');

        $review->addMedia($second);
        $this->em->flush();
        $log = $this->last();
        self::assertSame([[(string) $first->id], [(string) $first->id, (string) $second->id]], $log->changes()['mediaList']);
        self::assertTrue($this->restorer()->restore($log));
        self::assertSame([$first], array_values($review->mediaList->toArray()));

        $this->em->remove($review);
        $this->em->flush();
        $this->em->clear();

        self::assertTrue($this->restorer()->restore($this->last()));
        $restored = $this->em->find(Review::class, $id);
        self::assertNotNull($restored);
        self::assertSame([$first->id], array_map(static fn (Media $media): ?int => $media->id, array_values($restored->mediaList->toArray())));

        $this->em->remove($restored);
        $this->em->flush();
    }

    public function testAnUnrestorableEntryIsRefused(): void
    {
        $log = new ChangeLog();
        $log->type = User::class;
        $log->action = ChangeLog::DELETED;
        $log->payload = ChangeLog::encode(['email' => [EntitySnapshot::OMITTED, null]]);
        self::assertFalse($this->restorer()->canRestore($log), 'a required value was not kept');

        $log->payload = ChangeLog::encode(['password' => [EntitySnapshot::OMITTED, null]]);
        self::assertTrue($this->restorer()->canRestore($log), 'an optional secret can be left empty');

        $log->action = ChangeLog::CREATED;
        $log->payload = ChangeLog::encode(['username' => [null, 'a']]);
        self::assertFalse($this->restorer()->canRestore($log));

        $log->action = ChangeLog::UPDATED;
        $log->type = 'App\\Gone';
        self::assertFalse($this->restorer()->canRestore($log));

        $log->type = Media::class;
        $log->payload = ChangeLog::encode(['hash' => ['a', 'b']]);
        self::assertFalse($this->restorer()->canRestore($log), 'the previous bytes were not kept');

        $log->payload = ChangeLog::encode(['hash' => ['a', 'b'], MediaArchive::CHANGE => ['20200101/gone', null]]);
        self::assertFalse($this->restorer()->canRestore($log), 'the previous bytes were pruned');
    }

    public function testAnUpdateThatNoLongerValidatesIsNotReverted(): void
    {
        $user = $this->user('first@example.test');
        $this->actAs('boss@example.test');
        $user->email = 'second@example.test';
        $this->em->flush();
        $log = $this->last();
        $this->user('first@example.test');

        self::assertFalse($this->restorer()->restore($log));
        $this->em->flush();
        self::assertSame('second@example.test', $this->em->find(User::class, $user->id)?->email);
    }

    public function testARenamedAndReplacedMediaRecoversItsNameAndBytes(): void
    {
        $storage = self::getContainer()->get(MediaStorageAdapter::class);
        $storage->write('journal-before.gpx', '<gpx>1</gpx>');
        $media = new Media();
        $media->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'));
        $media->setFileName('journal-before.gpx')->setAlt('Renamed trace')->setMimeType('application/gpx+xml');
        $media->size = 12;
        $media->setHash(sha1('<gpx>1</gpx>', true));
        $this->em->persist($media);
        $this->em->flush();
        $this->actAs('boss@example.test');

        $storage->write('journal-before.gpx', '<gpx>22</gpx>');
        $media->setHash(sha1('<gpx>22</gpx>', true));
        $media->setFileName('journal-after.gpx');
        $this->em->flush();

        self::assertTrue($this->restorer()->restore($this->last()));
        self::assertSame('journal-before.gpx', $media->getFileName());
        self::assertSame('<gpx>1</gpx>', $storage->read('journal-before.gpx'));
        self::assertFalse($storage->fileExists('journal-after.gpx'));

        $this->em->remove($media);
        $this->em->flush();
    }

    public function testADeletedRowIsNotRestoredOverAUniqueValueTakenSince(): void
    {
        $user = $this->user('taken@example.test');
        $this->actAs('boss@example.test');
        $this->em->remove($user);
        $this->em->flush();
        $log = $this->last();
        $this->user('taken@example.test');

        self::assertFalse($this->restorer()->restore($log));
        self::assertTrue($this->em->isOpen(), 'a refused restoration leaves the entity manager usable');
    }

    public function testASuperAdminRestoresThroughTheAdmin(): void
    {
        self::ensureKernelShutdown();
        $client = $this->loginUser();
        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $user = $this->user('http-restore@example.test');
        $user->username = 'After';
        $this->em->flush();

        $this->em->getConnection()->insert('change_log', [
            'type' => User::class, 'subject_id' => (string) $user->id, 'action' => 'updated', 'actor' => 'boss@example.test',
            'created_at' => '2026-01-01 00:00:00', 'payload' => ChangeLog::encode(['username' => ['Before', 'After']]),
        ], ['payload' => ParameterType::LARGE_OBJECT]);
        $id = $this->last()->id;

        $client->request(Request::METHOD_GET, '/admin/change-log/'.$id.'/data');
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertTrue($data['restorable']);
        $client->request(Request::METHOD_POST, '/admin/change-log/'.$id.'/restore', ['_token' => $data['csrf']]);
        self::assertResponseStatusCodeSame(303);

        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->em->clear();
        self::assertSame('Before', $this->em->find(User::class, $user->id)?->username);
        self::assertSame(ChangeLog::RESTORED, $this->last()->action);
    }

    #[TestWith(['ROLE_ADMIN'])]
    #[TestWith(['ROLE_EDITOR'])]
    public function testTheJournalIsReservedToSuperAdmins(string $role): void
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $user = $this->user(strtolower($role).'@journal.test');
        $user->setRoles([$role]);
        $this->em->flush();
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/admin/change-log');
        self::assertResponseStatusCodeSame(403);
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->email = $email;
        $user->username = 'Before';
        $user->setPassword('old-hash');
        $user->setRoles([]);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function actAs(string $email, string $role = 'ROLE_ADMIN'): void
    {
        $actor = new User();
        $actor->email = $email;
        self::getContainer()->get(RequestStack::class)->push(Request::create('/admin'));
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($actor, 'main', [$role]));
    }

    private function restorer(): ChangeRestorer
    {
        return self::getContainer()->get(ChangeRestorer::class);
    }

    private function entries(): int
    {
        return $this->em->getRepository(ChangeLog::class)->count([]);
    }

    private function last(): ChangeLog
    {
        $log = $this->em->getRepository(ChangeLog::class)->findOneBy([], ['id' => 'DESC']);
        self::assertNotNull($log);

        return $log;
    }
}
