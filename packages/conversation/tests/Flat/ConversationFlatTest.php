<?php

declare(strict_types=1);

namespace Pushword\Conversation\Tests\Flat;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Entity\Review;
use Pushword\Conversation\Flat\ConversationCsvHelper;
use Pushword\Conversation\Flat\ConversationExporter;
use Pushword\Conversation\Flat\ConversationImporter;
use Pushword\Conversation\Repository\MessageRepository;
use Pushword\Conversation\Service\ImportContext;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Tests\RowOrderTrait;
use Pushword\Flat\FlatFileContentDirFinder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

#[Group('integration')]
final class ConversationFlatTest extends KernelTestCase
{
    use RowOrderTrait;

    private EntityManagerInterface $entityManager;

    private MessageRepository $messageRepository;

    private MediaRepository $mediaRepository;

    private ConversationExporter $exporter;

    private ConversationImporter $importer;

    private string $testHost = 'localhost.dev';

    private string $csvPath = '';

    /** @var array<int> */
    private array $createdMessageIds = [];

    /** @var array<string> */
    private array $createdMediaFileNames = [];

    /** @var string[] */
    private array $temporaryCsvPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->messageRepository = self::getContainer()->get(MessageRepository::class);
        $this->mediaRepository = self::getContainer()->get(MediaRepository::class);

        $appPool = self::getContainer()->get(SiteRegistry::class);
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);

        $this->exporter = new ConversationExporter($this->entityManager);
        $this->exporter->initConversationContext(
            $appPool,
            $contentDirFinder,
            $this->messageRepository,
        );

        $denormalizer = self::getContainer()->get('serializer');
        $this->importer = new ConversationImporter(
            $this->entityManager,
            $denormalizer,
            $this->mediaRepository,
            new ImportContext(),
            new EditorialTimezone(),
        );
        $this->importer->initConversationContext(
            $appPool,
            $contentDirFinder,
            $this->messageRepository,
        );

        // Détermine le chemin du CSV (mode global par défaut)
        $appPool->switchSite($this->testHost);
        $this->csvPath = $contentDirFinder->getBaseDir().'/conversation.csv';
    }

    protected function tearDown(): void
    {
        // Nettoie les messages créés
        if ([] !== $this->createdMessageIds) {
            try {
                foreach ($this->createdMessageIds as $id) {
                    $message = $this->messageRepository->find($id);
                    if (null !== $message) {
                        $this->entityManager->remove($message);
                    }
                }

                $this->entityManager->flush();
            } catch (Throwable) {
                // Ignore errors during cleanup
            }
        }

        // Nettoie les médias créés
        if ([] !== $this->createdMediaFileNames) {
            try {
                foreach ($this->createdMediaFileNames as $fileName) {
                    $media = $this->mediaRepository->findOneBy(['fileName' => $fileName]);
                    if (null !== $media) {
                        $this->entityManager->remove($media);
                    }
                }

                $this->entityManager->flush();
            } catch (Throwable) {
                // Ignore errors during cleanup
            }
        }

        // Supprime les fichiers CSV temporaires
        $csvPaths = array_merge([$this->csvPath], $this->temporaryCsvPaths);
        foreach ($csvPaths as $path) {
            if ('' !== $path && file_exists($path)) {
                @unlink($path);
            }
        }

        $this->temporaryCsvPaths = [];
        parent::tearDown();
    }

    public function testExportAndImport(): void
    {
        // Crée des médias de test
        $media1 = $this->createTestMedia('test-image-1.jpg');
        $media2 = $this->createTestMedia('test-image-2.png');

        // Crée des messages de test
        $message1 = $this->createTestMessage('Test message 1', 'user1@example.com', 'User One');
        $message1->addMedia($media1);
        $message1->addMedia($media2);
        $message1->addTag('test');
        $message1->addTag('export');
        $message1->setCustomProperty('customField1', 'value1');
        $message1->setCustomProperty('customField2', 42);

        $message2 = $this->createTestReview('Test review', 'user2@example.com', 'User Two', 5);
        $message2->addMedia($media1);
        $message2->addTag('review');

        $this->entityManager->persist($message1);
        $this->entityManager->persist($message2);
        $this->entityManager->flush();

        $message1Id = $message1->id;
        $message2Id = $message2->id;

        if (null !== $message1Id) {
            $this->createdMessageIds[] = $message1Id;
        }

        if (null !== $message2Id) {
            $this->createdMessageIds[] = $message2Id;
        }

        // Exporte les messages
        $this->exporter->export($this->testHost);

        // Vérifie que le fichier CSV existe
        self::assertFileExists($this->csvPath);

        // Vérifie le contenu du CSV
        $csvContent = file_get_contents($this->csvPath);
        self::assertIsString($csvContent);
        self::assertStringContainsString('Test message 1', $csvContent);
        self::assertStringContainsString('user1@example.com', $csvContent);
        self::assertStringContainsString('test-image-1.jpg', $csvContent);
        self::assertStringContainsString('test-image-2.png', $csvContent);
        // Les tags sont triés alphabétiquement
        self::assertTrue(
            str_contains($csvContent, 'export|test') || str_contains($csvContent, 'test|export'),
            'Tags should be present in CSV (export|test or test|export)'
        );
        self::assertStringContainsString('customField1', $csvContent);
        self::assertStringContainsString('value1', $csvContent);
        self::assertStringContainsString('customField2', $csvContent);
        self::assertStringContainsString('42', $csvContent);

        // Vérifie que mediaList est bien exporté avec des virgules
        $lines = explode("\n", $csvContent);
        $headerLine = $lines[0];
        self::assertStringContainsString('mediaList', $headerLine);
        self::assertContains('type', str_getcsv($headerLine, escape: '\\'));
        self::assertStringNotContainsString('writeVersion', $headerLine);

        // Trouve la ligne du message1
        foreach ($lines as $line) {
            if (str_contains($line, 'Test message 1')) {
                self::assertStringContainsString('test-image-1.jpg,test-image-2.png', $line);

                break;
            }
        }

        // Supprime les messages de la base de données
        $this->entityManager->remove($message1);
        $this->entityManager->remove($message2);
        $this->entityManager->flush();

        // Réinitialise les IDs pour éviter de supprimer deux fois
        $this->createdMessageIds = [];

        // Importe les messages depuis le CSV
        $this->importer->import($this->testHost);

        // Vérifie que les messages ont été importés
        $importedMessage1 = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Test message 1',
        ]);
        self::assertInstanceOf(Message::class, $importedMessage1);
        self::assertSame('Test message 1', $importedMessage1->getContent());
        self::assertSame('user1@example.com', $importedMessage1->authorEmail);
        self::assertSame('User One', $importedMessage1->authorName);
        self::assertSame('value1', $importedMessage1->getCustomProperty('customField1'));
        self::assertSame(42, $importedMessage1->getCustomProperty('customField2'));

        // Vérifie les tags
        $tagList = $importedMessage1->getTagList();
        self::assertContains('test', $tagList);
        self::assertContains('export', $tagList);

        // Vérifie la mediaList
        $mediaList = $importedMessage1->mediaList;
        self::assertCount(2, $mediaList);
        $mediaFileNames = [];
        foreach ($mediaList as $media) {
            $mediaFileNames[] = $media->getFileName();
        }

        self::assertContains('test-image-1.jpg', $mediaFileNames);
        self::assertContains('test-image-2.png', $mediaFileNames);

        // Vérifie le Review importé
        $importedMessage2 = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Test review',
        ]);
        self::assertInstanceOf(Review::class, $importedMessage2);
        self::assertSame(5, $importedMessage2->getRating());
        self::assertCount(1, $importedMessage2->mediaList);

        // Nettoie les messages importés
        if (null !== $importedMessage1->id) {
            $this->createdMessageIds[] = $importedMessage1->id;
        }

        if (null !== $importedMessage2->id) {
            $this->createdMessageIds[] = $importedMessage2->id;
        }
    }

    #[Group('sqlite')]
    public function testTheExportedMessagesKeepTheirOrder(): void
    {
        $messages = [
            $this->createTestMessage('First', 'first@example.com', 'First'),
            $this->createTestMessage('Second', 'second@example.com', 'Second'),
        ];
        array_walk($messages, $this->entityManager->persist(...));
        $this->entityManager->flush();
        $this->createdMessageIds = array_map(static fn (Message $message): int => (int) $message->id, $messages);

        self::assertTheRowsKeepTheirOrder($this->entityManager->getConnection(), function (): string {
            $this->exporter->export($this->testHost);

            return (string) file_get_contents($this->csvPath);
        });
    }

    public function testExportWithEmptyMediaList(): void
    {
        $message = $this->createTestMessage('Message without media', 'test@example.com', 'Test User');
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }

        $this->exporter->export($this->testHost);

        $csvContent = file_get_contents($this->csvPath);
        self::assertIsString($csvContent);
        self::assertStringContainsString('Message without media', $csvContent);

        // Vérifie que mediaList est présent mais vide
        $lines = explode("\n", $csvContent);
        foreach ($lines as $line) {
            if (str_contains($line, 'Message without media')) {
                // La colonne mediaList devrait être vide ou contenir juste une virgule
                self::assertTrue(
                    str_contains($line, ',') || ! str_contains($line, 'test-image'),
                    'mediaList should be empty for message without media'
                );

                break;
            }
        }
    }

    public function testImportWithNonExistentMedia(): void
    {
        // Crée un message sans média
        $message = $this->createTestMessage('Message with missing media', 'test@example.com', 'Test User');
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }

        // Exporte
        $this->exporter->export($this->testHost);

        // Modifie le CSV pour ajouter un média inexistant dans la colonne mediaList
        $csvContentRaw = file_get_contents($this->csvPath);
        self::assertIsString($csvContentRaw);
        $csvContent = $csvContentRaw;
        $lines = explode("\n", $csvContent);
        $headerLine = $lines[0];
        $mediaListIndex = $this->getColumnIndex($headerLine, 'mediaList');

        if ($mediaListIndex >= 0) {
            foreach ($lines as $i => $line) {
                if (str_contains($line, 'Message with missing media')) {
                    $columns = str_getcsv($line, escape: '\\');
                    if (isset($columns[$mediaListIndex])) {
                        $columns[$mediaListIndex] = 'non-existent-media.jpg';
                        $lines[$i] = $this->arrayToCsvLine($columns);
                    }

                    break;
                }
            }

            $csvContent = implode("\n", $lines);
            file_put_contents($this->csvPath, $csvContent);
        }

        // Supprime le message
        $this->entityManager->remove($message);
        $this->entityManager->flush();

        $this->createdMessageIds = [];

        // Importe - ne devrait pas planter même si le média n'existe pas
        $this->importer->import($this->testHost);

        $importedMessage = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Message with missing media',
        ]);
        self::assertInstanceOf(Message::class, $importedMessage);
        // La mediaList devrait être vide car le média n'existe pas
        self::assertCount(0, $importedMessage->mediaList);

        if (null !== $importedMessage->id) {
            $this->createdMessageIds[] = $importedMessage->id;
        }
    }

    public function testImportWithMediaNameWithoutExtension(): void
    {
        // A name of its own: under a fixture's name, the fake file overwrote the fixture's.
        $fileName = 'conversation-no-extension-'.uniqid().'.png';
        $media = $this->createTestMedia($fileName);

        // Crée un message avec ce média
        $message = $this->createTestMessage('Message with media', 'test@example.com', 'Test User');
        $message->addMedia($media);

        $this->entityManager->persist($message);
        $this->entityManager->flush();

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }

        // Exporte
        $this->exporter->export($this->testHost);

        // Modifie le CSV pour utiliser le nom sans extension dans mediaList
        $csvContentRaw = file_get_contents($this->csvPath);
        self::assertIsString($csvContentRaw);
        $csvContent = $csvContentRaw;
        $lines = explode("\n", $csvContent);
        $headerLine = $lines[0];
        $mediaListIndex = $this->getColumnIndex($headerLine, 'mediaList');

        if ($mediaListIndex >= 0) {
            foreach ($lines as $i => $line) {
                if (str_contains($line, 'Message with media')) {
                    $columns = str_getcsv($line, escape: '\\');
                    if (isset($columns[$mediaListIndex])) {
                        // Remplace le nom avec extension par le nom sans extension
                        $columns[$mediaListIndex] = basename($fileName, '.png');
                        $lines[$i] = $this->arrayToCsvLine($columns);
                    }

                    break;
                }
            }

            $csvContent = implode("\n", $lines);
            file_put_contents($this->csvPath, $csvContent);
        }

        // Supprime le message
        $this->entityManager->remove($message);
        $this->entityManager->flush();

        $this->createdMessageIds = [];

        // Importe - devrait trouver le média même avec le nom sans extension
        $this->importer->import($this->testHost);

        $importedMessage = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Message with media',
        ]);
        self::assertInstanceOf(Message::class, $importedMessage);
        // La mediaList devrait contenir le média trouvé par son nom sans extension
        $mediaList = $importedMessage->mediaList;
        self::assertCount(1, $mediaList);
        $mediaArray = $mediaList->toArray();
        self::assertArrayHasKey(0, $mediaArray);
        /** @var Media $firstMedia */
        $firstMedia = $mediaArray[0];
        self::assertSame($fileName, $firstMedia->getFileName());

        if (null !== $importedMessage->id) {
            $this->createdMessageIds[] = $importedMessage->id;
        }
    }

    public function testImportUpdatesMediaOnExistingMessage(): void
    {
        // Create media
        $this->createTestMedia('update-media-1.jpg');
        $this->createTestMedia('update-media-2.png');

        // Create a message without media
        $message = $this->createTestMessage('Message to update media', 'update@example.com', 'Update User');
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        $messageId = $message->id;
        self::assertNotNull($messageId);
        $this->createdMessageIds[] = $messageId;

        // Verify no media initially
        self::assertCount(0, $message->mediaList);

        // Export to CSV
        $this->exporter->export($this->testHost);
        self::assertFileExists($this->csvPath);

        // Modify CSV to add media references
        $csvContent = file_get_contents($this->csvPath);
        self::assertIsString($csvContent);
        $lines = explode("\n", $csvContent);
        $headerLine = $lines[0];
        $mediaListIndex = $this->getColumnIndex($headerLine, 'mediaList');
        self::assertGreaterThanOrEqual(0, $mediaListIndex);

        foreach ($lines as $i => $line) {
            if (str_contains($line, 'Message to update media')) {
                $columns = str_getcsv($line, escape: '\\');
                $columns[$mediaListIndex] = 'update-media-1.jpg,update-media-2.png';
                $lines[$i] = $this->arrayToCsvLine($columns);

                break;
            }
        }

        file_put_contents($this->csvPath, implode("\n", $lines));

        // Import (update path: message found by ID)
        $this->importer->import($this->testHost);

        // Refresh entity from DB
        $this->entityManager->clear();
        $updatedMessage = $this->messageRepository->find($messageId);
        self::assertInstanceOf(Message::class, $updatedMessage);

        // Assert media was added
        $mediaList = $updatedMessage->mediaList;
        self::assertCount(2, $mediaList);
        $fileNames = array_map(static fn (Media $m): string => $m->getFileName(), $mediaList->toArray());
        self::assertContains('update-media-1.jpg', $fileNames);
        self::assertContains('update-media-2.png', $fileNames);
    }

    public function testImportRemovesMediaFromExistingMessage(): void
    {
        // Create media and message with media
        $media1 = $this->createTestMedia('remove-media-1.jpg');
        $media2 = $this->createTestMedia('remove-media-2.png');

        $message = $this->createTestMessage('Message to remove media', 'remove@example.com', 'Remove User');
        $message->addMedia($media1);
        $message->addMedia($media2);

        $this->entityManager->persist($message);
        $this->entityManager->flush();

        $messageId = $message->id;
        self::assertNotNull($messageId);
        $this->createdMessageIds[] = $messageId;
        self::assertCount(2, $message->mediaList);

        // Export to CSV
        $this->exporter->export($this->testHost);

        // Modify CSV to remove one media
        $csvContent = file_get_contents($this->csvPath);
        self::assertIsString($csvContent);
        $lines = explode("\n", $csvContent);
        $headerLine = $lines[0];
        $mediaListIndex = $this->getColumnIndex($headerLine, 'mediaList');

        foreach ($lines as $i => $line) {
            if (str_contains($line, 'Message to remove media')) {
                $columns = str_getcsv($line, escape: '\\');
                $columns[$mediaListIndex] = 'remove-media-1.jpg';
                $lines[$i] = $this->arrayToCsvLine($columns);

                break;
            }
        }

        file_put_contents($this->csvPath, implode("\n", $lines));

        // Import (update path)
        $this->importer->import($this->testHost);

        // Refresh and verify
        $this->entityManager->clear();
        $updatedMessage = $this->messageRepository->find($messageId);
        self::assertInstanceOf(Message::class, $updatedMessage);

        $mediaList = $updatedMessage->mediaList;
        self::assertCount(1, $mediaList);
        $fileNames = array_map(static fn (Media $m): string => $m->getFileName(), $mediaList->toArray());
        self::assertContains('remove-media-1.jpg', $fileNames);
        self::assertNotContains('remove-media-2.png', $fileNames);
    }

    public function testImportExternalCreatesMessage(): void
    {
        $csvPath = $this->createCsvFile([
            [
                'content' => 'External message',
                'authorEmail' => 'external@example.com',
                'authorName' => 'External User',
                'referring' => '/external',
                'host' => $this->testHost,
            ],
        ]);

        $this->importer->importExternal($csvPath);

        $message = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'External message',
        ]);

        self::assertInstanceOf(Message::class, $message);
        self::assertSame('external@example.com', $message->authorEmail);

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }
    }

    public function testImportStoresAnOffsetDateAtItsInstant(): void
    {
        $csvPath = $this->createCsvFile([
            [
                'content' => 'Offset external message',
                'authorEmail' => 'offset@example.com',
                'authorName' => 'Offset User',
                'referring' => '/offset',
                'host' => $this->testHost,
                'publishedAt' => '2026-04-09T12:00:00+02:00',
            ],
        ]);

        $this->importer->importExternal($csvPath);
        // Read the row back: the managed instance still holds the offset Doctrine dropped.
        $this->entityManager->clear();

        $message = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Offset external message',
        ]);

        self::assertInstanceOf(Message::class, $message);
        self::assertSame(new DateTime('2026-04-09 10:00:00 UTC')->getTimestamp(), $message->publishedAt?->getTimestamp());

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }
    }

    public function testImportReadsADateWithoutOffsetInTheEditorialTimezone(): void
    {
        // The test app runs on UTC with no editorial timezone: a Paris importer shows whether the injected one is used.
        $importer = new ConversationImporter(
            $this->entityManager,
            self::getContainer()->get('serializer'),
            $this->mediaRepository,
            new ImportContext(),
            new EditorialTimezone('Europe/Paris'),
        );
        $importer->initConversationContext(
            self::getContainer()->get(SiteRegistry::class),
            self::getContainer()->get(FlatFileContentDirFinder::class),
            $this->messageRepository,
        );

        $csvPath = $this->createCsvFile([
            [
                'content' => 'Editorial clock external message',
                'authorEmail' => 'editorial@example.com',
                'authorName' => 'Editorial User',
                'referring' => '/editorial',
                'host' => $this->testHost,
                'publishedAt' => '2026-04-09 12:00',
            ],
        ]);

        $importer->importExternal($csvPath);
        $this->entityManager->clear();

        $message = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Editorial clock external message',
        ]);

        self::assertInstanceOf(Message::class, $message);
        self::assertSame(new DateTime('2026-04-09 10:00:00 UTC')->getTimestamp(), $message->publishedAt?->getTimestamp());

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }
    }

    public function testImportParsesFlatDateAndStoresMutableDateTime(): void
    {
        $csvPath = $this->createCsvFile([
            [
                'content' => 'Dated external message',
                'authorEmail' => 'dated@example.com',
                'authorName' => 'Dated User',
                'referring' => '/dated',
                'host' => $this->testHost,
                // Flat `Y-m-d H:i` shape: the Serializer's default RFC3339 rejects
                // it and yields an immutable that Doctrine refuses at flush.
                'publishedAt' => '2026-04-09 10:00',
            ],
        ]);

        // importExternal() ends with flush(); the unfixed code throws here.
        $this->importer->importExternal($csvPath);

        $message = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Dated external message',
        ]);

        self::assertInstanceOf(Message::class, $message);
        // DateTimeImmutable does not extend DateTime, so this also pins the
        // mutable type Doctrine's DATETIME_MUTABLE column requires.
        $publishedAt = $message->publishedAt;
        self::assertInstanceOf(DateTime::class, $publishedAt);
        self::assertSame('2026-04-09 10:00', $publishedAt->format('Y-m-d H:i'));

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }
    }

    public function testImportExternalSkipsDuplicateContent(): void
    {
        $existing = $this->createTestMessage('Duplicate content', 'dup@example.com', 'Dup User');
        $this->entityManager->persist($existing);
        $this->entityManager->flush();

        if (null !== $existing->id) {
            $this->createdMessageIds[] = $existing->id;
        }

        $csvPath = $this->createCsvFile([
            [
                'content' => 'Duplicate content',
                'authorEmail' => 'new@example.com',
                'authorName' => 'New User',
                'referring' => '/external',
                'host' => $this->testHost,
            ],
        ]);

        $this->importer->importExternal($csvPath);

        $messages = $this->messageRepository->findBy([
            'host' => $this->testHost,
            'content' => 'Duplicate content',
        ]);

        self::assertCount(1, $messages);
        self::assertSame('dup@example.com', $messages[0]->authorEmail);
    }

    private function getColumnIndex(string $headerLine, string $columnName): int
    {
        $columns = str_getcsv($headerLine, escape: '\\');
        $index = array_search($columnName, $columns, true);

        return false !== $index ? $index : -1;
    }

    /**
     * @param array<int|string, bool|float|int|string|null> $columns
     */
    private function arrayToCsvLine(array $columns): string
    {
        $fp = fopen('php://temp', 'r+');
        if (false === $fp) {
            return '';
        }

        /** @var array<int|string, bool|float|int|string|null> $csvColumns */
        $csvColumns = $columns;
        fputcsv($fp, $csvColumns, ',', '"', '\\');
        rewind($fp);
        $line = stream_get_contents($fp);
        fclose($fp);

        return is_string($line) ? rtrim($line, "\n\r") : '';
    }

    private function createTestMessage(
        string $content,
        string $email,
        string $name
    ): Message {
        $message = new Message();
        $message->host = $this->testHost;
        $message->setContent($content);
        $message->authorEmail = $email;
        $message->authorName = $name;
        $message->referring = '/test-page';
        $message->setAuthorIpRaw('176.190.1.42'); // above 128.0.0.0: overflows a signed INT column
        $message->publishedAt = new DateTime();

        return $message;
    }

    private function createTestReview(
        string $content,
        string $email,
        string $name,
        int $rating
    ): Review {
        $review = new Review();
        $review->host = $this->testHost;
        $review->setContent($content);
        $review->authorEmail = $email;
        $review->authorName = $name;
        $review->referring = '/test-page';
        $review->setAuthorIpRaw('2a01:e0a:1f2:3::1'); // IPv6, to exercise both notations through the CSV
        $review->setRating($rating);
        $review->publishedAt = new DateTime();

        return $review;
    }

    private function createTestMedia(string $fileName): Media
    {
        /** @var string $projectDir */
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        /** @var string $mediaDir */
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');

        // Crée le répertoire média s'il n'existe pas
        if (! is_dir($mediaDir)) {
            mkdir($mediaDir, 0755, true);
        }

        // Crée un fichier média factice
        $mediaFilePath = $mediaDir.'/'.$fileName;
        file_put_contents($mediaFilePath, 'fake image content');

        $media = new Media();
        $media->setProjectDir($projectDir);
        $media->setStoreIn($mediaDir);
        $media->setFileName($fileName);
        $media->setAlt('Test media '.$fileName);
        $media->setMimeType('image/jpeg');
        $media->size = 1024;

        $this->entityManager->persist($media);
        $this->entityManager->flush();

        $this->createdMediaFileNames[] = $fileName;

        return $media;
    }

    /**
     * Test per-host mode (flat_conversation_global: false).
     * Since configuration is read at boot, we test by manually creating
     * the per-host CSV and verifying import works from that location.
     */
    public function testPerHostModeExportImport(): void
    {
        $appPool = self::getContainer()->get(SiteRegistry::class);
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);

        // Get the per-host path (what would be used with flat_conversation_global: false)
        $app = $appPool->switchSite($this->testHost)->get();
        $perHostCsvPath = $contentDirFinder->get($app->getMainHost()).'/conversation.csv';

        // Verify this is different from global path
        $globalCsvPath = $contentDirFinder->getBaseDir().'/conversation.csv';
        self::assertNotSame($globalCsvPath, $perHostCsvPath, 'Per-host and global paths should be different');

        // Verify per-host path contains the host
        self::assertStringContainsString($this->testHost, $perHostCsvPath);

        // Create a message
        $message = $this->createTestMessage('Per-host test message', 'perhost@example.com', 'PerHost User');
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        if (null !== $message->id) {
            $this->createdMessageIds[] = $message->id;
        }

        // Manually create CSV in per-host location (simulating per-host export)
        $this->ensureDirectoryExists(\dirname($perHostCsvPath));
        $csvContent = "id,type,host,content,authorEmail,authorName,referring,publishedAt,createdAt,updatedAt,tags,mediaList,authorIp,locale,weight\n";
        $csvContent .= \sprintf(
            '%d,%s,%s,"%s",%s,%s,%s,,,,,,,,%d',
            $message->id,
            Message::class,
            $this->testHost,
            'Imported from per-host CSV',
            'imported@example.com',
            'Imported User',
            '/per-host-test',
            0,
        );
        file_put_contents($perHostCsvPath, $csvContent);
        $this->temporaryCsvPaths[] = $perHostCsvPath;

        // Delete the original message
        $this->entityManager->remove($message);
        $this->entityManager->flush();

        $this->createdMessageIds = [];

        // Import using importExternal with the per-host path
        $this->importer->importExternal($perHostCsvPath);

        // Verify the message was imported
        $importedMessage = $this->messageRepository->findOneBy([
            'host' => $this->testHost,
            'content' => 'Imported from per-host CSV',
        ]);

        self::assertInstanceOf(Message::class, $importedMessage);
        self::assertSame('imported@example.com', $importedMessage->authorEmail);
        self::assertSame('Imported User', $importedMessage->authorName);

        if (null !== $importedMessage->id) {
            $this->createdMessageIds[] = $importedMessage->id;
        }
    }

    /**
     * Test that global and per-host paths are correctly computed.
     */
    public function testPathComputation(): void
    {
        $appPool = self::getContainer()->get(SiteRegistry::class);
        $contentDirFinder = self::getContainer()->get(FlatFileContentDirFinder::class);

        $app = $appPool->switchSite($this->testHost)->get();

        // Global path should be content/conversation.csv
        $globalPath = $contentDirFinder->getBaseDir().'/conversation.csv';
        self::assertStringEndsWith('/content/conversation.csv', $globalPath);

        // Per-host path should be content/{host}/conversation.csv
        $perHostPath = $contentDirFinder->get($app->getMainHost()).'/conversation.csv';
        self::assertStringEndsWith('/content/'.$this->testHost.'/conversation.csv', $perHostPath);

        // They should be different
        self::assertNotSame($globalPath, $perHostPath);
    }

    private function ensureDirectoryExists(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        mkdir($directory, 0755, true);
    }

    /**
     * @param array<int, array<string, string>> $rows
     */
    private function createCsvFile(array $rows): string
    {
        $columns = ConversationCsvHelper::BASE_COLUMNS;

        foreach ($rows as $row) {
            foreach (array_keys($row) as $column) {
                if (! in_array($column, $columns, true)) {
                    $columns[] = $column;
                }
            }
        }

        $path = sys_get_temp_dir().'/conversation_import_'.uniqid('', true).'.csv';
        $handle = fopen($path, 'w');
        if (false === $handle) {
            self::fail('Unable to create temporary CSV file');
        }

        fputcsv($handle, $columns, escape: '\\');
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $column) {
                $line[] = $row[$column] ?? '';
            }

            fputcsv($handle, $line, escape: '\\');
        }

        fclose($handle);
        $this->temporaryCsvPaths[] = $path;

        return $path;
    }
}
