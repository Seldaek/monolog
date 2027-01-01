<?php declare(strict_types=1);

/*
 * This file is part of the Monolog package.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Monolog\Handler;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\UnexpectedValueException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use Monolog\Formatter\MongoDBFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('mongodb')]
class MongoDBHandlerTest extends \Monolog\Test\MonologTestCase
{
    public function testConstructorShouldThrowExceptionForInvalidMongo()
    {
        $this->expectException(\TypeError::class);

        new MongoDBHandler(new \stdClass, 'db', 'collection');
    }

    public function testHandleWithLibraryClient()
    {
        if (!class_exists(Client::class)) {
            $this->markTestSkipped('mongodb/mongodb not installed');
        }

        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->getMock();

        $collection = $this->getMockBuilder(Collection::class)
            ->disableOriginalConstructor()
            ->getMock();

        $client->expects($this->once())
            ->method('getCollection')
            ->with('db', 'collection')
            ->willReturn($collection);

        $record = $this->getRecord();
        $expected = $record->toArray();
        $expected['datetime'] = new UTCDateTime((int) floor(((float) $record->datetime->format('U.u')) * 1000));

        $collection->expects($this->once())
            ->method('insertOne')
            ->with($expected);

        $handler = new MongoDBHandler($client, 'db', 'collection');
        $handler->handle($record);
    }

    public function testHandleWithDriverManager()
    {
        $manager = new Manager('mongodb://localhost:27017');
        $handler = new MongoDBHandler($manager, 'test', 'monolog');
        $record = $this->getRecord();

        try {
            $handler->handle($record);
        } catch (\RuntimeException $e) {
            $this->markTestSkipped('Could not connect to MongoDB server on mongodb://localhost:27017');
        }
    }

    #[DataProvider('batchClientProvider')]
    public function testHandleBatchSendsOneInsert(bool $useLibrary)
    {
        [$handler, $inserts] = $this->getBatchHandler($useLibrary, Level::Info);
        $handler->pushProcessor(function ($record) {
            $record->extra['processed'] = true;

            return $record;
        });

        $handler->handleBatch([
            $this->getRecord(Level::Info, 'first'),
            $this->getRecord(Level::Debug, 'below the level'),
            $this->getRecord(Level::Error, 'second'),
        ]);

        $this->assertSame([['first', 'second']], $inserts->messages);
        $this->assertSame([true, true], $inserts->processed);

        $handler->handle($this->getRecord(Level::Info, 'single'));
        $this->assertSame([['first', 'second'], ['single']], $inserts->messages);

        $handler->handleBatch([$this->getRecord(Level::Debug, 'below the level')]);
        $this->assertCount(2, $inserts->messages);
    }

    #[DataProvider('batchClientProvider')]
    public function testHandleBatchKeepsRecordsBeforeAnInvalidOne(bool $useLibrary)
    {
        [$handler, $inserts] = $this->getBatchHandler($useLibrary);

        try {
            $handler->handleBatch([
                $this->getRecord(Level::Info, 'first'),
                $this->getRecord(Level::Info, "invalid utf-8 \xff"),
                $this->getRecord(Level::Info, 'third'),
            ]);
            $this->fail('The invalid record should throw');
        } catch (UnexpectedValueException $e) {
        }

        $this->assertSame([['first']], $inserts->messages);

        $handler->handle($this->getRecord(Level::Info, 'single'));
        $this->assertSame([['first'], ['single']], $inserts->messages);
    }

    #[DataProvider('batchClientProvider')]
    public function testHandleBatchKeepsRecordsAfterARejectedOne(bool $useLibrary)
    {
        [$handler, $inserts] = $this->getBatchHandler($useLibrary);
        $handler->setFormatter(new class extends MongoDBFormatter {
            public function format(LogRecord $record): array
            {
                return ['_id' => $record->context['id']] + parent::format($record);
            }
        });
        $id = new ObjectId;

        try {
            $handler->handleBatch([
                $this->getRecord(Level::Info, 'first', ['id' => $id]),
                $this->getRecord(Level::Info, 'same id', ['id' => $id]),
                $this->getRecord(Level::Info, 'third', ['id' => new ObjectId]),
            ]);
            $this->fail('The duplicate id should throw');
        } catch (BulkWriteException $e) {
            $this->assertCount(1, $e->getWriteResult()->getWriteErrors());
        }

        $this->assertSame([['first', 'same id', 'third']], $inserts->messages);
        $this->assertSame([2], $inserts->stored);
    }

    public static function batchClientProvider(): array
    {
        return ['library client' => [true], 'driver manager' => [false]];
    }

    /**
     * @return array{MongoDBHandler, object{messages: list<list<string>>, processed: list<bool>, stored: list<int>}&CommandSubscriber}
     */
    private function getBatchHandler(bool $useLibrary, Level $level = Level::Debug): array
    {
        if ($useLibrary && !class_exists(Client::class)) {
            $this->markTestSkipped('mongodb/mongodb not installed');
        }

        $client = $useLibrary ? new Client('mongodb://localhost:27017') : new Manager('mongodb://localhost:27017');
        $inserts = new class implements CommandSubscriber {
            public array $messages = [];
            public array $processed = [];
            public array $stored = [];

            public function commandStarted(CommandStartedEvent $event): void
            {
                if ($event->getCommandName() === 'insert') {
                    $this->messages[] = array_column($event->getCommand()->documents, 'message');
                    foreach ($event->getCommand()->documents as $document) {
                        $this->processed[] = $document->extra->processed ?? false;
                    }
                }
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
                if ($event->getCommandName() === 'insert') {
                    $this->stored[] = $event->getReply()->n;
                }
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
            }
        };

        $manager = $client instanceof Manager ? $client : $client->getManager();

        try {
            $manager->selectServer();
        } catch (ConnectionException $e) {
            $this->markTestSkipped('Could not connect to MongoDB server on mongodb://localhost:27017');
        }
        $manager->addSubscriber($inserts);

        return [new MongoDBHandler($client, 'test', 'monolog', $level), $inserts];
    }
}
