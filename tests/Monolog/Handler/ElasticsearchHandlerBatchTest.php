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

use Elastic\Elasticsearch\Client as Client8;
use Elasticsearch\Client;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Covers handleBatch() with a stub, so unlike ElasticsearchHandlerTest it does not need a server
 */
#[CoversClass(ElasticsearchHandler::class)]
class ElasticsearchHandlerBatchTest extends \Monolog\Test\MonologTestCase
{
    private function createHandler(Level $level): ElasticsearchHandler
    {
        $class = class_exists(Client8::class) ? Client8::class : Client::class;
        if (!class_exists($class)) {
            $this->markTestSkipped('elasticsearch/elasticsearch not installed');
        }

        $client = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new class($client, ['index' => 'my_index', 'type' => 'doc_type'], $level) extends ElasticsearchHandler {
            /** @var array<int, array<int, array<string, mixed>>> */
            public array $sent = [];

            protected function bulkSend(array $records): void
            {
                $this->sent[] = $records;
            }
        };
    }

    public function testHandleBatchAppliesLevelAndProcessors()
    {
        $handler = $this->createHandler(Level::Error);
        $handler->pushProcessor(function (LogRecord $record) {
            $record->extra['processed'] = true;

            return $record;
        });

        $handler->handleBatch([$this->getRecord(Level::Debug, 'debug'), $this->getRecord(Level::Error, 'error')]);

        $this->assertCount(1, $handler->sent);
        $this->assertCount(1, $handler->sent[0]);
        $this->assertSame('error', $handler->sent[0][0]['message']);
        $this->assertSame(['processed' => true], $handler->sent[0][0]['extra']);
    }

    public function testHandleBatchSendsNothingWhenNoRecordIsHandled()
    {
        $handler = $this->createHandler(Level::Error);

        $handler->handleBatch([$this->getRecord(Level::Debug)]);

        $this->assertSame([], $handler->sent);
    }
}
