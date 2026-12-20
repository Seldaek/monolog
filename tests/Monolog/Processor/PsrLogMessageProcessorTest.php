<?php declare(strict_types=1);

/*
 * This file is part of the Monolog package.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Monolog\Processor;

use Monolog\JsonSerializableDateTimeImmutable;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;

class PsrLogMessageProcessorTest extends \Monolog\Test\MonologTestCase
{
    #[DataProvider('getPairs')]
    public function testReplacement($val, $expected)
    {
        $proc = new PsrLogMessageProcessor;

        $message = $proc($this->getRecord(message: '{foo}', context: ['foo' => $val]));
        $this->assertEquals($expected, $message['message']);
        $this->assertSame(['foo' => $val], $message['context']);
    }

    public function testReplacesNonFiniteFloatsLikeTheFormatters()
    {
        $proc = new PsrLogMessageProcessor;

        $message = $proc($this->getRecord(message: '{nan} {inf} {neg}', context: ['nan' => NAN, 'inf' => INF, 'neg' => -INF]));
        $this->assertSame('NaN INF -INF', $message['message']);
    }

    public function testReplacementWithContextRemoval()
    {
        $proc = new PsrLogMessageProcessor($dateFormat = null, $removeUsedContextFields = true);

        $message = $proc($this->getRecord(message: '{foo}', context: ['foo' => 'bar', 'lorem' => 'ipsum']));
        $this->assertSame('bar', $message['message']);
        $this->assertSame(['lorem' => 'ipsum'], $message['context']);
    }

    public function testCustomDateFormat()
    {
        $format = "Y-m-d";
        $date = new \DateTime();

        $proc = new PsrLogMessageProcessor($format);

        $message = $proc($this->getRecord(message: '{foo}', context: ['foo' => $date]));
        $this->assertEquals($date->format($format), $message['message']);
        $this->assertSame(['foo' => $date], $message['context']);
    }

    #[DataProvider('provideDatesWithToString')]
    public function testCustomDateFormatAppliesToDatesWithToString(\DateTimeInterface $date)
    {
        $format = "Y-m-d";

        $proc = new PsrLogMessageProcessor($format);

        $message = $proc($this->getRecord(message: '{foo}', context: ['foo' => $date]));
        $this->assertSame($date->format($format), $message['message']);
    }

    #[DataProvider('provideDatesWithToString')]
    public function testDatesWithToStringUseItWithoutCustomDateFormat(\DateTimeInterface&\Stringable $date)
    {
        $proc = new PsrLogMessageProcessor();

        $message = $proc($this->getRecord(message: '{foo}', context: ['foo' => $date]));
        $this->assertSame((string) $date, $message['message']);
    }

    public static function provideDatesWithToString(): array
    {
        return [
            'monolog' => [new JsonSerializableDateTimeImmutable(false)],
            // stands for third-party dates like Carbon, whose own string form must be kept
            'third-party' => [new StringableDate('2026-11-11 10:32:50')],
        ];
    }

    public static function getPairs()
    {
        $date = new \DateTime();

        return [
            ['foo',    'foo'],
            ['3',      '3'],
            [3,        '3'],
            [null,     ''],
            [true,     '1'],
            [false,    ''],
            [$date, $date->format(PsrLogMessageProcessor::SIMPLE_DATE)],
            [new \stdClass, '[object stdClass]'],
            [[], 'array[]'],
            [[], 'array[]'],
            [[1, 2, 3], 'array[1,2,3]'],
            [['foo' => 'bar'], 'array{"foo":"bar"}'],
            [stream_context_create(), '[resource]'],
            [Level::Info, Level::Info->value],
        ];
    }
}

class StringableDate extends \DateTimeImmutable
{
    public function __toString(): string
    {
        return 'custom '.$this->format('d/m/Y H:i');
    }
}
