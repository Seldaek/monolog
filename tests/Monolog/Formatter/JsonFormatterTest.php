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

use Exception;
use Monolog\Level;
use Monolog\LogRecord;
use JsonSerializable;
use Monolog\Test\MonologTestCase;
use Monolog\Utils;
use PHPUnit\Framework\Attributes\DataProvider;

class JsonFormatterTest extends MonologTestCase
{
    /**
     * @covers Monolog\Formatter\JsonFormatter::__construct
     * @covers Monolog\Formatter\JsonFormatter::getBatchMode
     * @covers Monolog\Formatter\JsonFormatter::isAppendingNewlines
     */
    public function testConstruct()
    {
        $formatter = new JsonFormatter();
        $this->assertEquals(JsonFormatter::BATCH_MODE_JSON, $formatter->getBatchMode());
        $this->assertEquals(true, $formatter->isAppendingNewlines());
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES, false);
        $this->assertEquals(JsonFormatter::BATCH_MODE_NEWLINES, $formatter->getBatchMode());
        $this->assertEquals(false, $formatter->isAppendingNewlines());
    }

    /**
     * @covers Monolog\Formatter\JsonFormatter::format
     */
    public function testFormat()
    {
        $formatter = new JsonFormatter();
        $record = $this->getRecord();
        $this->assertEquals(json_encode($record->toArray(), JSON_FORCE_OBJECT)."\n", $formatter->format($record));

        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);
        $record = $this->getRecord();
        $this->assertEquals('{"message":"test","context":{},"level":300,"level_name":"WARNING","channel":"test","datetime":"'.$record->datetime->format('Y-m-d\TH:i:s.uP').'","extra":{}}', $formatter->format($record));
    }

    public function testFormatUsesRfc5424LevelWhenOptedIn()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);
        $formatter->useRfc5424Level();
        $record = $this->getRecord(Level::Warning);

        $decoded = json_decode($formatter->format($record), true);
        $this->assertSame(4, $decoded['level']);
        $this->assertSame('WARNING', $decoded['level_name']);

        $batch = json_decode($formatter->formatBatch([
            $this->getRecord(Level::Debug),
            $this->getRecord(Level::Emergency),
        ]), true);
        $this->assertSame(7, $batch[0]['level']);
        $this->assertSame(0, $batch[1]['level']);

        $formatter->useRfc5424Level(false);
        $decoded = json_decode($formatter->format($record), true);
        $this->assertSame(300, $decoded['level']);
    }

    /**
     * @covers Monolog\Formatter\JsonFormatter::format
     */
    public function testFormatWithPrettyPrint()
    {
        $formatter = new JsonFormatter();
        $formatter->setJsonPrettyPrint(true);
        $record = $this->getRecord();
        $this->assertEquals(json_encode($record->toArray(), JSON_PRETTY_PRINT | JSON_FORCE_OBJECT)."\n", $formatter->format($record));

        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);
        $formatter->setJsonPrettyPrint(true);
        $record = $this->getRecord();
        $this->assertEquals(
            '{
    "message": "test",
    "context": {},
    "level": 300,
    "level_name": "WARNING",
    "channel": "test",
    "datetime": "'.$record->datetime->format('Y-m-d\TH:i:s.uP').'",
    "extra": {}
}',
            $formatter->format($record)
        );

        $formatter->setJsonPrettyPrint(false);
        $record = $this->getRecord();
        $this->assertEquals('{"message":"test","context":{},"level":300,"level_name":"WARNING","channel":"test","datetime":"'.$record->datetime->format('Y-m-d\TH:i:s.uP').'","extra":{}}', $formatter->format($record));
    }

    /**
     * @covers Monolog\Formatter\JsonFormatter::formatBatch
     * @covers Monolog\Formatter\JsonFormatter::formatBatchJson
     */
    public function testFormatBatch()
    {
        $formatter = new JsonFormatter();
        $records = [
            $this->getRecord(Level::Warning),
            $this->getRecord(Level::Debug),
        ];
        $expected = array_map(fn (LogRecord $record) => json_encode($record->toArray(), JSON_FORCE_OBJECT), $records);
        $this->assertEquals('['.implode(',', $expected).']', $formatter->formatBatch($records));
    }

    /**
     * @covers Monolog\Formatter\JsonFormatter::formatBatch
     * @covers Monolog\Formatter\JsonFormatter::formatBatchNewlines
     */
    public function testFormatBatchNewlines()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES);
        $records = [
            $this->getRecord(Level::Warning),
            $this->getRecord(Level::Debug),
        ];
        $expected = array_map(fn (LogRecord $record) => json_encode($record->toArray(), JSON_FORCE_OBJECT), $records);
        $this->assertEquals(implode("\n", $expected), $formatter->formatBatch($records));
    }

    /**
     * @covers Monolog\Formatter\JsonFormatter::formatBatchNewlines
     */
    public function testFormatBatchNewlinesRestoresNewlineWhenFormattingFails()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES);
        $failing = new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('Serialization failed');
            }
        };

        try {
            $formatter->formatBatch([$this->getRecord(Level::Warning), $this->getRecord(Level::Warning, 'test', ['foo' => $failing])]);
            $this->fail('The batch should not have been formatted');
        } catch (\RuntimeException $e) {
            $this->assertSame('Serialization failed', $e->getMessage());
        }

        $this->assertStringEndsWith("\n", $formatter->format($this->getRecord()));
    }

    public function testDefFormatWithException()
    {
        $formatter = new JsonFormatter();
        $exception = new \RuntimeException('Foo');
        $formattedException = $this->formatException($exception);

        $message = $this->formatRecordWithExceptionInContext($formatter, $exception);

        $this->assertContextContainsFormattedException($formattedException, $message);
    }

    public function testBasePathWithException(): void
    {
        $formatter = new JsonFormatter();
        $formatter->setBasePath(\dirname(\dirname(\dirname(__DIR__))));
        $exception = new \RuntimeException('Foo');

        $message = $this->formatRecordWithExceptionInContext($formatter, $exception);

        $parsed = json_decode($message, true);
        self::assertSame('tests/Monolog/Formatter/JsonFormatterTest.php:' . (__LINE__ - 5), $parsed['context']['exception']['file']);
    }

    public function testDefFormatWithPreviousException()
    {
        $formatter = new JsonFormatter();
        $exception = new \RuntimeException('Foo', 0, new \LogicException('Wut?'));
        $formattedPrevException = $this->formatException($exception->getPrevious());
        $formattedException = $this->formatException($exception, $formattedPrevException);

        $message = $this->formatRecordWithExceptionInContext($formatter, $exception);

        $this->assertContextContainsFormattedException($formattedException, $message);
    }

    public function testDefFormatWithThrowable()
    {
        $formatter = new JsonFormatter();
        $throwable = new \Error('Foo');
        $formattedThrowable = $this->formatException($throwable);

        $message = $this->formatRecordWithExceptionInContext($formatter, $throwable);

        $this->assertContextContainsFormattedException($formattedThrowable, $message);
    }

    public function testMaxNormalizeDepth()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true);
        $formatter->setMaxNormalizeDepth(1);
        $throwable = new \Error('Foo');

        $message = $this->formatRecordWithExceptionInContext($formatter, $throwable);

        $this->assertContextContainsFormattedException('"Over 1 levels deep, aborting normalization"', $message);
    }

    /**
     * Scalars and null are leaves: they are returned verbatim even when they
     * sit deeper than maxNormalizeDepth, while nested arrays/objects at the
     * same depth still hit the depth guard.
     */
    public function testScalarsAndNullBypassMaxNormalizeDepth()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);
        $formatter->setMaxNormalizeDepth(1);

        // context is normalized at depth 1, its children at depth 2 (> max).
        $formatted = $formatter->format($this->getRecord(context: [
            'scalar' => 'value',
            'int' => 42,
            'null' => null,
            'nested' => ['too' => 'deep'],
        ]));

        $decoded = json_decode($formatted, true);
        $this->assertSame('value', $decoded['context']['scalar']);
        $this->assertSame(42, $decoded['context']['int']);
        $this->assertNull($decoded['context']['null']);
        $this->assertSame(
            'Over 1 levels deep, aborting normalization',
            $decoded['context']['nested']
        );
    }

    public function testNonFiniteFloatsAreNotEncodedAsZero()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);

        $formatted = $formatter->format($this->getRecord(context: [
            'inf' => INF,
            '-inf' => -INF,
            'nan' => NAN,
            'nested' => ['inf' => INF],
            'float' => 1.5,
        ]));

        $decoded = json_decode($formatted, true);
        $this->assertSame('INF', $decoded['context']['inf']);
        $this->assertSame('-INF', $decoded['context']['-inf']);
        $this->assertSame('NaN', $decoded['context']['nan']);
        $this->assertSame('INF', $decoded['context']['nested']['inf']);
        $this->assertSame(1.5, $decoded['context']['float']);
    }

    public function testNonFiniteFloatsInObjectsAreNotEncodedAsZero()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);

        $object = new \stdClass;
        $object->nan = NAN;
        $object->list = [INF, -INF, 1.5];
        $object->child = new \stdClass;
        $object->child->inf = INF;
        $object->date = new \DateTime('2000-01-01', new \DateTimeZone('UTC'));
        $object->empty = new \stdClass;

        $serializable = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['nan' => NAN, 'inf' => INF];
            }
        };

        $formatted = $formatter->format($this->getRecord(context: ['object' => $object, 'serializable' => $serializable]));

        $this->assertStringContainsString(
            '"context":{"object":{"nan":"NaN","list":["INF","-INF",1.5],"child":{"inf":"INF"},'
            .'"date":{"date":"2000-01-01 00:00:00.000000","timezone_type":3,"timezone":"UTC"},"empty":{}},'
            .'"serializable":{"nan":"NaN","inf":"INF"}}',
            $formatted
        );
    }

    public function testNonFiniteFloatsInArrayObjectsAndDates()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);

        $date = new class('2000-01-01', new \DateTimeZone('UTC')) extends \DateTime {
            public float $nan = NAN;
        };
        $timezone = new class('UTC') extends \DateTimeZone {
            public float $nan = NAN;
        };

        $formatted = $formatter->format($this->getRecord(context: [
            'object' => new \ArrayObject(['nan' => NAN]),
            'iterator' => new \ArrayIterator(['inf' => INF]),
            'nested' => new \ArrayObject(['date' => $date]),
            'timezone' => $timezone,
        ]));

        $context = json_decode($formatted, true)['context'];
        $this->assertSame(['nan' => 'NaN'], $context['object']);
        $this->assertSame(['inf' => 'INF'], $context['iterator']);
        $this->assertSame('NaN', $context['nested']['date']['nan']);
        $this->assertSame('2000-01-01 00:00:00.000000', $context['nested']['date']['date']);
        $this->assertSame(['nan' => 'NaN', 'timezone_type' => 3, 'timezone' => 'UTC'], $context['timezone']);
    }

    public function testNonFiniteFloatsInRecursiveObjects()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);

        $object = new \stdClass;
        $object->nan = NAN;
        $object->self = $object;

        $formatted = $formatter->format($this->getRecord(context: ['object' => $object]));

        $this->assertStringContainsString('"context":{"object":{"nan":"NaN","self":null}}', $formatted);
    }

    #[DataProvider('cyclicObjectsProvider')]
    public function testCyclicObjectsAreEncodedAsByJsonEncode(\Closure $build)
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);
        $flags = Utils::DEFAULT_JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR;

        $formatted = $formatter->format($this->getRecord(context: ['v' => $build(1.5)]));
        $this->assertStringContainsString('"context":{"v":'.@json_encode($build(1.5), $flags).'}', $formatted);

        $formatted = $formatter->format($this->getRecord(context: ['v' => $build(NAN)]));
        $this->assertStringContainsString('"context":{"v":'.@json_encode($build('NaN'), $flags).'}', $formatted);
    }

    public static function cyclicObjectsProvider(): array
    {
        $tree = static function (mixed $leaf, int $levels = 6, ?\stdClass $parent = null) use (&$tree): \stdClass {
            $node = new \stdClass;
            $node->parent = $parent;
            $node->children = [];
            for ($i = 0; $levels > 1 && $i < 3; $i++) {
                $node->children[] = $tree($leaf, $levels - 1, $node);
            }
            if ($levels === 1) {
                $node->value = $leaf;
            }

            return $node;
        };

        $list = static function (mixed $last): \stdClass {
            $head = $node = new \stdClass;
            for ($i = 0; $i < 15; $i++) {
                $node->next = new \stdClass;
                $node->next->prev = $node;
                $node = $node->next;
            }
            $node->value = $last;

            return $head;
        };

        return [
            'tree with parent links' => [$tree],
            'doubly linked list' => [$list],
        ];
    }

    public function testArraysReferencingThemselvesInObjects()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);

        $array = [];
        for ($i = 0; $i < 12; $i++) {
            $array[] = &$array;
        }
        $object = new \stdClass;
        $object->self = $object;
        $object->array = &$array;

        $formatted = $formatter->format($this->getRecord(context: ['v' => $object]));
        $this->assertStringContainsString('"context":{"v":'.@json_encode($object, Utils::DEFAULT_JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR).'}', $formatted);

        $object->nan = NAN;
        $formatted = $formatter->format($this->getRecord(context: ['v' => $object]));
        $this->assertStringContainsString('"nan":"NaN"}', $formatted);
        $this->assertLessThan(5000, \strlen($formatted));
    }

    public function testMaxNormalizeItemCountWith0ItemsMax()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true);
        $formatter->setMaxNormalizeDepth(9);
        $formatter->setMaxNormalizeItemCount(0);
        $throwable = new \Error('Foo');

        $message = $this->formatRecordWithExceptionInContext($formatter, $throwable);

        $this->assertEquals(
            '{"...":"Over 0 items (7 total), aborting normalization"}'."\n",
            $message
        );
    }

    public function testMaxNormalizeItemCountWith2ItemsMax()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true);
        $formatter->setMaxNormalizeDepth(9);
        $formatter->setMaxNormalizeItemCount(2);
        $throwable = new \Error('Foo');

        $message = $this->formatRecordWithExceptionInContext($formatter, $throwable);

        $this->assertEquals(
            '{"message":"foobar","context":{"exception":{"class":"Error","message":"Foo","code":0,"file":"'.__FILE__.':'.(__LINE__ - 5).'"}},"...":"Over 2 items (7 total), aborting normalization"}'."\n",
            $message
        );
    }

    public function testDefFormatWithResource()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, false);
        $record = $this->getRecord(
            context: ['field_resource' => opendir(__DIR__)],
        );
        $this->assertEquals('{"message":"test","context":{"field_resource":"[resource(stream)]"},"level":300,"level_name":"WARNING","channel":"test","datetime":"'.$record->datetime->format('Y-m-d\TH:i:s.uP').'","extra":{}}', $formatter->format($record));
    }

    /**
     * @internal param string $exception
     */
    private function assertContextContainsFormattedException(string $expected, string $actual)
    {
        $this->assertEquals(
            '{"message":"foobar","context":{"exception":'.$expected.'},"level":500,"level_name":"CRITICAL","channel":"core","datetime":"2022-02-22T00:00:00+00:00","extra":{}}'."\n",
            $actual
        );
    }

    private function formatRecordWithExceptionInContext(JsonFormatter $formatter, \Throwable $exception): string
    {
        $message = $formatter->format($this->getRecord(
            Level::Critical,
            'foobar',
            channel: 'core',
            context: ['exception' => $exception],
            datetime: new \DateTimeImmutable('2022-02-22 00:00:00'),
        ));

        return $message;
    }

    /**
     * @param \Exception|\Throwable $exception
     */
    private function formatExceptionFilePathWithLine($exception): string
    {
        $options = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $path = substr(json_encode($exception->getFile(), $options), 1, -1);

        return $path . ':' . $exception->getLine();
    }

    /**
     * @param \Exception|\Throwable $exception
     */
    private function formatException($exception, ?string $previous = null): string
    {
        $formattedException =
            '{"class":"' . \get_class($exception) .
            '","message":"' . $exception->getMessage() .
            '","code":' . $exception->getCode() .
            ',"file":"' . $this->formatExceptionFilePathWithLine($exception) .
            ($previous ? '","previous":' . $previous : '"') .
            '}';

        return $formattedException;
    }

    public function testNormalizeHandleLargeArraysWithExactly1000Items()
    {
        $formatter = new NormalizerFormatter();
        $largeArray = range(1, 1000);

        $res = $formatter->format($this->getRecord(
            Level::Critical,
            'bar',
            channel: 'test',
            context: [$largeArray],
        ));

        $this->assertCount(1000, $res['context'][0]);
        $this->assertArrayNotHasKey('...', $res['context'][0]);
    }

    public function testNormalizeHandleLargeArrays()
    {
        $formatter = new NormalizerFormatter();
        $largeArray = range(1, 2000);

        $res = $formatter->format($this->getRecord(
            Level::Critical,
            'bar',
            channel: 'test',
            context: [$largeArray],
        ));

        $this->assertCount(1001, $res['context'][0]);
        $this->assertEquals('Over 1000 items (2000 total), aborting normalization', $res['context'][0]['...']);
    }

    public function testCanNormalizeIncompleteObject(): void
    {
        $serialized = "O:17:\"Monolog\TestClass\":1:{s:23:\"\x00Monolog\TestClass\x00name\";s:4:\"test\";}";
        $object = unserialize($serialized);

        $formatter = new JsonFormatter();
        $record = $this->getRecord(context: ['object' => $object], datetime: new \DateTimeImmutable('2022-02-22 00:00:00'));
        $result = $formatter->format($record);

        self::assertSame('{"message":"test","context":{"object":{"__PHP_Incomplete_Class_Name":"Monolog\\\\TestClass"}},"level":300,"level_name":"WARNING","channel":"test","datetime":"2022-02-22T00:00:00+00:00","extra":{}}'."\n", $result);
    }

    public function testNormalizingIncompleteObjectTriggersNoDeprecation(): void
    {
        $object = unserialize('O:17:"Monolog\\TestClass":0:{}');

        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            (new JsonFormatter())->format($this->getRecord(context: ['object' => $object]));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $errors);
    }

    public function testEmptyContextAndExtraFieldsCanBeIgnored()
    {
        $formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true, true);

        $record = $formatter->format($this->getRecord(
            Level::Debug,
            'Testing',
            channel: 'test',
            datetime: new \DateTimeImmutable('2022-02-22 00:00:00'),
        ));

        $this->assertSame(
            '{"message":"Testing","level":100,"level_name":"DEBUG","channel":"test","datetime":"2022-02-22T00:00:00+00:00"}'."\n",
            $record
        );
    }

    public function testFormatObjects()
    {
        $formatter = new JsonFormatter();

        $record = $formatter->format($this->getRecord(
            Level::Debug,
            'Testing',
            channel: 'test',
            datetime: new \DateTimeImmutable('2022-02-22 00:00:00'),
            context: [
                'public' => new TestJsonNormPublic,
                'private' => new TestJsonNormPrivate,
                'withToStringAndJson' => new TestJsonNormWithToStringAndJson,
                'withToString' => new TestJsonNormWithToString,
            ],
        ));

        $this->assertSame(
            '{"message":"Testing","context":{"public":{"foo":"fooValue"},"private":{},"withToStringAndJson":["json serialized"],"withToString":"stringified"},"level":100,"level_name":"DEBUG","channel":"test","datetime":"2022-02-22T00:00:00+00:00","extra":{}}'."\n",
            $record
        );
    }

    public function testFormatEnumsWithoutBackingValue()
    {
        $formatter = new JsonFormatter();

        $record = $formatter->format($this->getRecord(
            Level::Debug,
            'Testing',
            channel: 'test',
            datetime: new \DateTimeImmutable('2022-02-22 00:00:00'),
            context: ['unit' => TestJsonUnitEnum::Foo, 'backed' => TestJsonBackedEnum::Bar],
        ));

        $this->assertSame(
            '{"message":"Testing","context":{"unit":"Foo","backed":"bar"},"level":100,"level_name":"DEBUG","channel":"test","datetime":"2022-02-22T00:00:00+00:00","extra":{}}'."\n",
            $record
        );
    }

    public function testNormalizeHandleExceptionInToString(): void
    {
        $formatter = new JsonFormatter();

        $res = $formatter->format($this->getRecord(
            Level::Critical,
            'bar',
            datetime: new \DateTimeImmutable('2025-05-19 00:00:00'),
            channel: 'test',
            context: ['object' => new TestJsonNormWithFailingToString],
        ));

        $this->assertSame(
            '{"message":"bar","context":{"object":"Monolog\\\\Formatter\\\\TestJsonNormWithFailingToString"},"level":500,"level_name":"CRITICAL","channel":"test","datetime":"2025-05-19T00:00:00+00:00","extra":{}}'."\n",
            $res,
        );
    }
}

class TestJsonNormPublic
{
    public $foo = 'fooValue';
}

class TestJsonNormPrivate
{
    private $foo = 'fooValue';
}

class TestJsonNormWithToStringAndJson implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return ['json serialized'];
    }

    public function __toString()
    {
        return 'SHOULD NOT SHOW UP';
    }
}

class TestJsonNormWithToString
{
    public function __toString()
    {
        return 'stringified';
    }
}

class TestJsonNormWithFailingToString
{
    public function __toString()
    {
        throw new Exception('Whatever');
    }
}

enum TestJsonUnitEnum
{
    case Foo;
}

enum TestJsonBackedEnum: string
{
    case Bar = 'bar';
}
