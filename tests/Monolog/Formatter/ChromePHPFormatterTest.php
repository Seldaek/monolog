<?php declare(strict_types=1);

/*
 * This file is part of the Monolog package.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Monolog\Formatter;

use Monolog\Level;
use Monolog\Test\MonologTestCase;

class ChromePHPFormatterTest extends MonologTestCase
{
    /**
     * @covers Monolog\Formatter\ChromePHPFormatter::format
     */
    public function testDefaultFormat()
    {
        $formatter = new ChromePHPFormatter();
        $record = $this->getRecord(
            Level::Error,
            'log',
            channel: 'meh',
            context: ['from' => 'logger'],
            datetime: new \DateTimeImmutable("@0"),
            extra: ['ip' => '127.0.0.1'],
        );

        $message = $formatter->format($record);

        $this->assertEquals(
            [
                'meh',
                [
                    'message' => 'log',
                    'context' => ['from' => 'logger'],
                    'extra' => ['ip' => '127.0.0.1'],
                ],
                'unknown',
                'error',
            ],
            $message
        );
    }

    /**
     * @covers Monolog\Formatter\ChromePHPFormatter::format
     */
    public function testFormatWithFileAndLine()
    {
        $formatter = new ChromePHPFormatter();
        $record = $this->getRecord(
            Level::Critical,
            'log',
            channel: 'meh',
            context: ['from' => 'logger'],
            datetime: new \DateTimeImmutable("@0"),
            extra: ['ip' => '127.0.0.1', 'file' => 'test', 'line' => 14],
        );

        $originalExtra = $record->extra;
        $message = $formatter->format($record);

        $this->assertSame($originalExtra, $record->extra);
        $this->assertEquals(
            [
                'meh',
                [
                    'message' => 'log',
                    'context' => ['from' => 'logger'],
                    'extra' => ['ip' => '127.0.0.1'],
                ],
                'test : 14',
                'error',
            ],
            $message
        );
    }

    /**
     * @covers Monolog\Formatter\ChromePHPFormatter::format
     */
    public function testFormatWithoutContext()
    {
        $formatter = new ChromePHPFormatter();
        $record = $this->getRecord(
            Level::Debug,
            'log',
            channel: 'meh',
            datetime: new \DateTimeImmutable("@0"),
        );

        $message = $formatter->format($record);

        $this->assertEquals(
            [
                'meh',
                'log',
                'unknown',
                'log',
            ],
            $message
        );
    }

    /**
     * @covers Monolog\Formatter\ChromePHPFormatter::formatBatch
     */
    public function testBatchFormatThrowException()
    {
        $formatter = new ChromePHPFormatter();
        $records = [
            $this->getRecord(
                Level::Info,
                'log',
                channel: 'meh',
                datetime: new \DateTimeImmutable("@0"),
            ),
            $this->getRecord(
                Level::Warning,
                'log2',
                channel: 'foo',
                datetime: new \DateTimeImmutable("@0"),
            ),
        ];

        $this->assertEquals(
            [
                [
                    'meh',
                    'log',
                    'unknown',
                    'info',
                ],
                [
                    'foo',
                    'log2',
                    'unknown',
                    'warn',
                ],
            ],
            $formatter->formatBatch($records)
        );
    }

    public function testFormatKeepsExceptionDetailsInContextAndExtra()
    {
        $formatter = new ChromePHPFormatter();
        $record = $this->getRecord(
            Level::Error,
            'log',
            channel: 'meh',
            context: ['exception' => new \RuntimeException('bad thing', 7), 'at' => new \DateTimeImmutable('2020-01-01 00:00:00 UTC')],
            datetime: new \DateTimeImmutable("@0"),
            extra: ['e' => new \LogicException('extra')],
        );

        $message = $formatter->format($record);

        $this->assertStringNotContainsString('{}', json_encode($message, JSON_THROW_ON_ERROR));
        $this->assertSame('RuntimeException', $message[1]['context']['exception']['class']);
        $this->assertSame('bad thing', $message[1]['context']['exception']['message']);
        $this->assertSame(7, $message[1]['context']['exception']['code']);
        $this->assertSame('2020-01-01T00:00:00+00:00', $message[1]['context']['at']);
        $this->assertSame('LogicException', $message[1]['extra']['e']['class']);
        $this->assertArrayNotHasKey('trace', $message[1]['context']['exception']);
    }

    public function testFormatNormalizesPlainObjectsInContext()
    {
        $formatter = new ChromePHPFormatter();
        $object = new \stdClass();
        $object->a = 1;
        $record = $this->getRecord(Level::Error, 'log', channel: 'meh', context: ['o' => $object], datetime: new \DateTimeImmutable("@0"));

        $message = $formatter->format($record);

        $this->assertSame(['stdClass' => ['a' => 1]], $message[1]['context']['o']);
    }
}
