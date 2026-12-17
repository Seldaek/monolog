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

use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(LogglyHandler::class)]
class LogglyHandlerTest extends \Monolog\Test\MonologTestCase
{
    public function setUp(): void
    {
        if (!\extension_loaded('curl')) {
            $this->markTestSkipped('The curl extension is needed to use the LogglyHandler');
        }
    }

    private function createHandler(Level $level): LogglyHandler
    {
        return new class('token', $level) extends LogglyHandler {
            /** @var array<int, array{string, string}> */
            public array $sent = [];

            protected function send(string $data, string $endpoint): void
            {
                $this->sent[] = [$data, $endpoint];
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
        $this->assertSame('bulk', $handler->sent[0][1]);
        $lines = explode("\n", trim($handler->sent[0][0]));
        $this->assertCount(1, $lines);
        $data = json_decode($lines[0], true);
        $this->assertSame('error', $data['message']);
        $this->assertSame(['processed' => true], $data['extra']);
    }

    public function testHandleBatchSendsNothingWhenNoRecordIsHandled()
    {
        $handler = $this->createHandler(Level::Error);

        $handler->handleBatch([$this->getRecord(Level::Debug)]);

        $this->assertSame([], $handler->sent);
    }
}
