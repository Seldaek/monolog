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
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\Test\MonologTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @covers Monolog\Formatter\RedactingFormatter
 */
class RedactingFormatterTest extends MonologTestCase
{
    public function testRedactsSensitiveKeysInContextAndExtra()
    {
        $captured = null;
        $formatter = new RedactingFormatter($this->capturingFormatter($captured));

        $formatter->format($this->getRecord(
            context: ['user' => 'rishi', 'password' => 'super-secret', 'nested' => ['api_key' => 'abc123']],
            extra: ['token' => 't-456', 'irrelevant' => 'keep'],
        ));

        $this->assertSame('rishi', $captured->context['user']);
        $this->assertSame('[REDACTED]', $captured->context['password']);
        $this->assertSame('[REDACTED]', $captured->context['nested']['api_key']);
        $this->assertSame('[REDACTED]', $captured->extra['token']);
        $this->assertSame('keep', $captured->extra['irrelevant']);
    }

    public function testKeyMatchingIsCaseInsensitive()
    {
        $captured = null;
        $formatter = new RedactingFormatter($this->capturingFormatter($captured));

        $formatter->format($this->getRecord(context: ['Password' => 'x', 'AUTHORIZATION' => 'Bearer y']));

        $this->assertSame('[REDACTED]', $captured->context['Password']);
        $this->assertSame('[REDACTED]', $captured->context['AUTHORIZATION']);
    }

    public function testRedactsPatternsInFinalOutput()
    {
        $formatter = new RedactingFormatter(
            new LineFormatter('%message% %context%', 'Y-m-d'),
            sensitiveKeys: [],
            patterns: ['{Bearer\s+[A-Za-z0-9._-]+}'],
        );

        $output = $formatter->format($this->getRecord(
            message: 'Auth header Bearer abc.def-ghi',
            context: ['header' => 'Bearer zzz999'],
        ));

        $this->assertStringContainsString('Auth header [REDACTED]', $output);
        $this->assertStringNotContainsString('Bearer', $output);
    }

    public function testTokenPatternConstantRedactsLongTokens()
    {
        $formatter = new RedactingFormatter(
            new LineFormatter('%message%', 'Y-m-d'),
            sensitiveKeys: [],
            patterns: [RedactingFormatter::TOKEN_PATTERN],
        );

        $output = $formatter->format($this->getRecord(message: 'token is test_0123456789abcdefghijklmnopqrstuvwxyz here'));

        $this->assertStringContainsString('token is [REDACTED] here', $output);
    }

    public function testSweepsSecretsHiddenInsideNormalizedObjects()
    {
        // The secret lives inside an exception that only becomes a string once
        // the wrapped JsonFormatter normalizes the record. Redacting the record
        // alone would miss it; running the patterns over the output catches it.
        $formatter = new RedactingFormatter(
            new JsonFormatter(),
            sensitiveKeys: [],
            patterns: ['{Bearer\s+[A-Za-z0-9._-]+}'],
        );

        $output = $formatter->format($this->getRecord(
            context: ['exception' => new \RuntimeException('failed using Bearer abc.def-ghi')],
        ));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('Bearer abc.def-ghi', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
    }

    public function testSweepsArrayReturningFormatters()
    {
        $formatter = new RedactingFormatter(
            new NormalizerFormatter('Y-m-d'),
            sensitiveKeys: [],
            patterns: ['{Bearer\s+[A-Za-z0-9._-]+}'],
        );

        $output = $formatter->format($this->getRecord(message: 'Bearer abc.def-ghi'));

        $this->assertIsArray($output);
        $this->assertSame('[REDACTED]', $output['message']);
    }

    public function testFormatBatchRedactsEachRecord()
    {
        $formatter = new RedactingFormatter(
            new LineFormatter('%message% %context%', 'Y-m-d'),
            patterns: ['{Bearer\s+[A-Za-z0-9._-]+}'],
        );

        // LineFormatter::formatBatch joins records into a single string
        $output = $formatter->formatBatch([
            $this->getRecord(message: 'one Bearer aaa.bbb-ccc', context: ['password' => 'p1']),
            $this->getRecord(message: 'two', context: ['token' => 't2']),
        ]);

        $this->assertIsString($output);
        $this->assertStringNotContainsString('Bearer', $output);
        $this->assertStringNotContainsString('p1', $output);
        $this->assertStringNotContainsString('t2', $output);
        $this->assertSame(3, substr_count($output, '[REDACTED]')); // password key, token key, and Bearer pattern
    }

    public function testFormatBatchWithArrayReturningFormatter()
    {
        $formatter = new RedactingFormatter(new NormalizerFormatter('Y-m-d'));

        $output = $formatter->formatBatch([
            $this->getRecord(context: ['password' => 'p1']),
            $this->getRecord(context: ['token' => 't2']),
        ]);

        $this->assertIsArray($output);
        $this->assertSame('[REDACTED]', $output[0]['context']['password']);
        $this->assertSame('[REDACTED]', $output[1]['context']['token']);
    }

    public function testThrowsOnInvalidPattern()
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedactingFormatter(new LineFormatter(), patterns: ['{invalid']);
    }

    public function testNoPatternsLeavesOutputUntouched()
    {
        $inner = new LineFormatter('%message%', 'Y-m-d');
        $record = $this->getRecord(message: 'a long token test_0123456789abcdefghijklmnopqrstuvwxyz');

        $formatter = new RedactingFormatter($inner, sensitiveKeys: []);

        $this->assertSame($inner->format($record), $formatter->format($record));
    }

    public function testCustomMask()
    {
        $captured = null;
        $formatter = new RedactingFormatter($this->capturingFormatter($captured), mask: '***');

        $formatter->format($this->getRecord(context: ['password' => 'x']));

        $this->assertSame('***', $captured->context['password']);
    }

    public function testRedactsSensitiveParameterValues()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['user' => new SensitiveParamHolder()]));

        $this->assertStringNotContainsString('s3cret-webhook', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
        // the non-sensitive parameter is left alone
        $this->assertStringContainsString('user-1', $output);
    }

    public function testRedactsSensitiveParameterValuesWithJsonFormatter()
    {
        // JsonFormatter hands objects straight to json_encode, so nothing normalizes them
        $formatter = new RedactingFormatter(new JsonFormatter());

        $output = $formatter->format($this->getRecord(context: ['user' => new SensitiveParamHolder()]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('s3cret-webhook', $output);
        $this->assertStringContainsString('"mySecretUrl":"[REDACTED]"', $output);
    }

    public function testRedactsNonPublicSensitiveParameterLeakedByToString()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['conn' => new SensitiveDsnHolder()]));

        $this->assertStringNotContainsString('hunter2', $output);
        $this->assertStringContainsString('Connection([REDACTED])', $output);
    }

    public function testRedactsNonPromotedSensitiveParameterMatchedByPropertyName()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['sub' => new SensitiveNonPromotedHolder()]));

        $this->assertStringNotContainsString('tok-abcdefghij', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
    }

    public function testRedactsSensitiveParameterOnNestedObjectAndInsideArrays()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['list' => [['nested' => new SensitiveNestingHolder()]]]));

        $this->assertStringNotContainsString('s3cret-webhook', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
    }

    public function testRedactsSecretAlreadyInterpolatedIntoTheMessage()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));
        $processor = new PsrLogMessageProcessor();

        $output = $formatter->format($processor($this->getRecord(
            message: 'calling api with {token}',
            context: ['token' => 'tok-supersecret-value'],
        )));

        $this->assertStringNotContainsString('tok-supersecret-value', $output);
        $this->assertStringContainsString('calling api with [REDACTED]', $output);
    }

    public function testRedactsSecretInterpolatedIntoTheMessageWhenTheWrappedFormatterHtmlEscapesIt()
    {
        // HtmlFormatter htmlspecialchars() its output with ENT_NOQUOTES, so a secret containing
        // & < > no longer matches its raw spelling by the time the output sweep runs.
        $formatter = new RedactingFormatter(new HtmlFormatter('Y-m-d'));
        $processor = new PsrLogMessageProcessor();

        $output = $formatter->format($processor($this->getRecord(
            message: 'calling api with {token}',
            context: ['token' => 'tok-a&b<c"d-supersecret'],
        )));

        $this->assertStringNotContainsString('tok-a&b<c"d-supersecret', $output);
        $this->assertStringNotContainsString('tok-a&amp;b&lt;c"d-supersecret', $output);
        $this->assertStringContainsString('calling api with [REDACTED]', $output);
    }

    public function testRedactsSecretContainingInvalidUtf8WhenTheWrappedFormatterHtmlEscapesIt()
    {
        // HtmlFormatter substitutes invalid UTF-8 with U+FFFD on top of escaping & < >, a spelling
        // neither the raw secret nor its json encoding matches
        $formatter = new RedactingFormatter(new HtmlFormatter('Y-m-d'));
        $processor = new PsrLogMessageProcessor();

        $output = $formatter->format($processor($this->getRecord(
            message: 'calling api with {token}',
            context: ['token' => "tok-caf\xE9&b-supersecret"],
        )));

        $this->assertStringNotContainsString("tok-caf\u{FFFD}&amp;b-supersecret", $output);
        $this->assertStringContainsString('calling api with [REDACTED]', $output);
    }

    public function testRedactsSecretNestedInAnArrayValueAlreadyInterpolatedIntoTheMessage()
    {
        // PsrLogMessageProcessor json-encodes array context into the message, so a
        // secret nested under a sensitive key leaks before this formatter runs.
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));
        $processor = new PsrLogMessageProcessor();

        $output = $formatter->format($processor($this->getRecord(
            message: 'password reset payload: {password}',
            context: ['password' => ['new' => 'tok-supersecret-value']],
        )));

        $this->assertStringNotContainsString('tok-supersecret-value', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
    }

    public function testRedactsSecretEmbeddedInAnExceptionMessage()
    {
        $formatter = new RedactingFormatter(new JsonFormatter());

        $output = $formatter->format($this->getRecord(context: [
            'user' => new SensitiveParamHolder(),
            'exception' => new \RuntimeException('could not reach https://example.org/s3cret-webhook'),
        ]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('s3cret-webhook', $output);
        $this->assertStringContainsString('could not reach [REDACTED]', $output);
    }

    public function testRedactsSecretsNeedingJsonEscaping()
    {
        $formatter = new RedactingFormatter(new JsonFormatter(), sensitiveKeys: ['password']);

        $output = $formatter->format($this->getRecord(
            message: 'login failed for pa"ss\\word-123',
            context: ['password' => 'pa"ss\\word-123'],
        ));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('word-123', $output);
        $this->assertSame(2, substr_count($output, '[REDACTED]')); // masked key + swept message
    }

    public function testRedactsSensitiveParameterValueObjects()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('SensitiveParameterValue requires PHP 8.2');
        }

        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(
            message: 'token was tok-supersecret-value',
            context: ['arg' => new \SensitiveParameterValue('tok-supersecret-value')],
        ));

        $this->assertStringNotContainsString('tok-supersecret-value', $output);
    }

    public function testShortSecretsAreNotSwept()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(
            message: 'user pass logged in',
            context: ['password' => 'pass'],
        ));

        // the key is still masked, but "pass" is too short to be removed from the message
        $this->assertStringContainsString('user pass logged in', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
    }

    public function testMinSecretLengthIsConfigurable()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message%', 'Y-m-d'), minSecretLength: 4);

        $output = $formatter->format($this->getRecord(message: 'user pass logged in', context: ['password' => 'pass']));

        $this->assertStringContainsString('user [REDACTED] logged in', $output);
    }

    public function testSensitiveParameterSupportCanBeDisabled()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'), redactSensitiveParameters: false);

        $output = $formatter->format($this->getRecord(
            message: 'calling https://example.org/s3cret-webhook',
            context: ['user' => new SensitiveParamHolder(), 'token' => 'tok-supersecret-value'],
        ));

        $this->assertStringContainsString('calling https://example.org/s3cret-webhook', $output);
        // sensitive keys are still swept from the output, only the objects are left alone
        $this->assertStringNotContainsString('tok-supersecret-value', $output);
    }

    #[DataProvider('provideEdgeCaseObjects')]
    public function testHandlesObjectsWithoutUsableConstructors(object $object)
    {
        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['edge' => $object]));

        $this->assertIsString($output);
    }

    public static function provideEdgeCaseObjects(): array
    {
        $cyclic = new SensitiveCyclicHolder();
        $cyclic->next = $cyclic;

        return [
            'no constructor' => [new \stdClass()],
            'enum' => [SensitiveTestEnum::One],
            'anonymous class' => [new class ('anon-secret-value') {
                public function __construct(#[\SensitiveParameter] public string $secret)
                {
                }
            }],
            'uninitialized property' => [(new \ReflectionClass(SensitiveNonPromotedHolder::class))->newInstanceWithoutConstructor()],
            'cyclic graph' => [$cyclic],
        ];
    }

    public function testCyclicGraphSecretsAreStillFound()
    {
        $cyclic = new SensitiveCyclicHolder();
        $cyclic->next = $cyclic;

        $formatter = new RedactingFormatter(new LineFormatter('%message%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(message: 'leaked cyclic-secret-value', context: ['obj' => $cyclic]));

        $this->assertStringContainsString('leaked [REDACTED]', $output);
    }

    public function testRedactsSensitiveParameterInheritedFromAParentClass()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['creds' => new ChildCredentials()]));

        $this->assertStringNotContainsString('tok-inherited-secret', $output);
        $this->assertStringContainsString('token=[REDACTED]', $output);
    }

    public function testRedactsStringableSecretsAtSensitiveKeys()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(
            message: 'authenticating with stringable-secret-value',
            context: ['token' => new StringableSecret()],
        ));

        $this->assertStringNotContainsString('stringable-secret-value', $output);
    }

    public function testRedactsStringableSensitiveParameters()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: ['holder' => new StringableSecretHolder()]));

        $this->assertStringNotContainsString('stringable-secret-value', $output);
        $this->assertStringContainsString('auth=[REDACTED]', $output);
    }

    public function testAThrowingToStringDoesNotBreakFormatting()
    {
        $formatter = new RedactingFormatter(new LineFormatter('%message% %context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(
            message: 'still logged',
            context: ['token' => new ThrowingStringable()],
        ));

        $this->assertStringContainsString('still logged', $output);
    }

    public function testARecordIsDroppedRatherThanLeakedWhenAPatternCannotBeApplied()
    {
        // a /u pattern over invalid UTF-8 makes preg_replace() return null
        $formatter = new RedactingFormatter(
            new LineFormatter('%message%', 'Y-m-d'),
            sensitiveKeys: [],
            patterns: ['{tok-[a-z0-9]+}u'],
        );

        $output = $formatter->format($this->getRecord(message: 'secret tok-abc123 in '.\chr(0xFF).' here'));

        $this->assertStringNotContainsString('tok-abc123', $output);
        $this->assertStringContainsString('RedactingFormatter dropped this record', $output);
        // neither the pattern nor the mask is echoed back, both may embed secret material
        $this->assertStringNotContainsString('tok-[a-z0-9]+', $output);
    }

    public function testSelfReferencingContextArraysDoNotRecurseForever()
    {
        $context = ['password' => 'super-secret-value'];
        $context['self'] = &$context;

        $formatter = new RedactingFormatter(new LineFormatter('%context%', 'Y-m-d'));

        $output = $formatter->format($this->getRecord(context: $context));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('super-secret-value', $output);
    }

    public function testSelfReferencingFormatterOutputDoesNotRecurseForever()
    {
        $inner = new class implements FormatterInterface {
            public function format(LogRecord $record)
            {
                $formatted = ['leaked' => 'tok-supersecret-value'];
                $formatted['self'] = &$formatted;

                return $formatted;
            }

            public function formatBatch(array $records)
            {
                return array_map(fn (LogRecord $record) => $this->format($record), $records);
            }
        };

        $output = (new RedactingFormatter($inner))->format($this->getRecord(context: ['token' => 'tok-supersecret-value']));

        $this->assertIsArray($output);
        $this->assertSame('[REDACTED]', $output['leaked']);
    }

    public static function provideDeepSecretFormatters(): array
    {
        return [
            'fluentd, which does not normalize' => [new FluentdFormatter()],
            'json with a raised normalize depth' => [(new JsonFormatter())->setMaxNormalizeDepth(20)],
            'json with a raised normalize depth, wrapped twice' => [new RedactingFormatter((new JsonFormatter())->setMaxNormalizeDepth(20))],
        ];
    }

    #[DataProvider('provideDeepSecretFormatters')]
    public function testRedactsSensitiveKeysNestedDeeperThanTheDefaultDepth(FormatterInterface $inner)
    {
        $formatter = new RedactingFormatter($inner);

        foreach ([9, 10, 11, 15, 25] as $levels) {
            foreach (['context', 'extra'] as $field) {
                $data = ['password' => 'deep-secret-value'];
                for ($i = 0; $i < $levels; $i++) {
                    $data = ['l'.$i => $data];
                }

                $output = $formatter->format($this->getRecord(...[$field => $data]));

                $this->assertIsString($output);
                $this->assertStringNotContainsString('deep-secret-value', $output, $field.' nested '.$levels.' levels deep');
            }
        }
    }

    public function testFollowsTheNormalizeDepthOfTheWrappedFormatter()
    {
        $data = ['password' => 'deep-secret-value', 'name' => 'deep-name'];
        for ($i = 0; $i < 12; $i++) {
            $data = ['l'.$i => $data];
        }

        $inner = new JsonFormatter();
        $formatter = new RedactingFormatter($inner);
        // set after wrapping, which must be picked up too
        $inner->setMaxNormalizeDepth(20);

        $output = $formatter->format($this->getRecord(context: $data));

        $this->assertStringNotContainsString('deep-secret-value', $output);
        $this->assertStringContainsString('deep-name', $output);
    }

    public function testMaxDepthCanBeSetExplicitly()
    {
        $data = ['password' => 'deep-secret-value', 'name' => 'deep-name'];
        for ($i = 0; $i < 12; $i++) {
            $data = ['l'.$i => $data];
        }

        $formatter = new RedactingFormatter(new FluentdFormatter());
        $this->assertSame(9, $formatter->getMaxDepth());

        $formatter->setMaxDepth(20);
        $this->assertSame(20, $formatter->getMaxDepth());
        $output = $formatter->format($this->getRecord(context: $data));
        $this->assertStringNotContainsString('deep-secret-value', $output);
        $this->assertStringContainsString('deep-name', $output);

        $formatter->setMaxDepth(null);
        $output = $formatter->format($this->getRecord(context: $data));
        $this->assertStringNotContainsString('deep-name', $output);
    }

    public function testALoweredDepthStillCollectsSecretsInterpolatedIntoTheMessage()
    {
        $record = $this->getRecord(message: 'got {a}', context: ['a' => ['b' => ['c' => ['d' => ['password' => 'deep-secret-value']]]]]);
        $record = (new PsrLogMessageProcessor())($record);

        $output = (new RedactingFormatter((new JsonFormatter())->setMaxNormalizeDepth(3)))->format($record);

        $this->assertStringNotContainsString('deep-secret-value', $output);
    }

    public static function provideDeepObjectFormatters(): array
    {
        return [
            'json' => [new JsonFormatter()],
            'fluentd' => [new FluentdFormatter()],
        ];
    }

    #[DataProvider('provideDeepObjectFormatters')]
    public function testMasksObjectsNestingSecretsDeeperThanTheMaxDepth(FormatterInterface $inner)
    {
        $data = ['password' => 'deep-secret-value'];
        for ($i = 0; $i < 12; $i++) {
            $data = ['l'.$i => $data];
        }
        $user = new \stdClass();
        $user->data = $data;

        $serializable = new class($data) implements \JsonSerializable {
            public function __construct(private array $data)
            {
            }

            public function jsonSerialize(): array
            {
                return $this->data;
            }
        };

        $shallow = new \stdClass();
        $shallow->name = 'shallow-name';

        $output = (new RedactingFormatter($inner))->format($this->getRecord(context: [
            'user' => $user,
            'nested' => ['wrapper' => $user],
            'serializable' => $serializable,
            'shallow' => $shallow,
        ]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('deep-secret-value', $output);
        $this->assertStringContainsString('shallow-name', $output);
    }

    #[DataProvider('provideDeepObjectFormatters')]
    public function testMasksObjectsLeadingToATruncatedOneThroughACycle(FormatterInterface $inner)
    {
        $data = ['password' => 'deep-secret-value'];
        for ($i = 0; $i < 12; $i++) {
            $data = ['l'.$i => $data];
        }
        $a = new \stdClass();
        $b = new \stdClass();
        $a->b = $b;
        $b->a = $a;
        $b->deep = $data;

        $output = (new RedactingFormatter($inner))->format($this->getRecord(context: ['x' => $b, 'y' => $a]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('deep-secret-value', $output);
    }

    public function testALoweredDepthDoesNotMaskObjectsInArrayOutput()
    {
        $data = ['name' => 'deep-name'];
        for ($i = 0; $i < 6; $i++) {
            $data = ['l'.$i => $data];
        }
        $object = new \stdClass();
        $object->data = $data;

        $formatter = new RedactingFormatter((new NormalizerFormatter())->setMaxNormalizeDepth(3));
        $output = $formatter->format($this->getRecord(context: ['object' => $object, 'token' => 'tok-supersecret-value']));

        $this->assertIsArray($output);
        $this->assertStringContainsString('deep-name', json_encode($output));
    }

    public function testWalksObjectsCreatedByJsonSerializeOnEveryCall()
    {
        $wrapper = static fn (array $data) => new class($data) implements \JsonSerializable {
            public function __construct(private array $data)
            {
            }

            public function jsonSerialize(): array
            {
                $inner = new \stdClass();
                $inner->data = $this->data;

                return ['inner' => $inner];
            }
        };

        $output = (new RedactingFormatter(new FluentdFormatter()))->format($this->getRecord(context: [
            'a' => $wrapper(['x' => 'y']),
            'b' => $wrapper(['password' => 'shallow-secret-value']),
        ]));

        $this->assertStringNotContainsString('shallow-secret-value', $output);
    }

    public function testLoggingFromALoggedObjectDoesNotLoseTheOuterRecordsState()
    {
        $data = ['password' => 'deep-secret-value'];
        for ($i = 0; $i < 12; $i++) {
            $data = ['l'.$i => $data];
        }
        $deep = new \stdClass();
        $deep->data = $data;

        $formatter = new RedactingFormatter(new FluentdFormatter());
        $reentrant = new class($formatter, $this->getRecord()) implements \JsonSerializable {
            public function __construct(private RedactingFormatter $formatter, private LogRecord $record)
            {
            }

            public function jsonSerialize(): array
            {
                $this->formatter->format($this->record);

                return [];
            }
        };

        $output = $formatter->format($this->getRecord(context: ['deep' => $deep, 'reentrant' => $reentrant]));

        $this->assertStringNotContainsString('deep-secret-value', $output);
    }

    public function testMasksWhatIsTooDeepToBeLookedInto()
    {
        $data = ['token' => 'deep-secret-value', 'obj' => new \stdClass()];
        for ($i = 0; $i < 10; $i++) {
            $data = ['l'.$i => $data];
        }

        $captured = null;
        (new RedactingFormatter($this->capturingFormatter($captured)))->format($this->getRecord(context: $data));

        $this->assertNotNull($captured);
        $level = $captured->context;
        for ($i = 9; $i > 0; $i--) {
            $level = $level['l'.$i];
        }
        $this->assertSame(['l0' => '[REDACTED]'], $level);
    }

    public static function provideWrappedFormatters(): array
    {
        return [
            'line' => [new LineFormatter('%message% %context%', 'Y-m-d')],
            'json' => [new JsonFormatter()],
        ];
    }

    #[DataProvider('provideWrappedFormatters')]
    public function testRedactsSensitivePublicPropertiesOfObjects(FormatterInterface $inner)
    {
        $user = new \stdClass();
        $user->name = 'bob';
        $user->password = 'hunter22-secret';

        $output = (new RedactingFormatter($inner))->format($this->getRecord(message: 'login', context: ['user' => $user]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('hunter22-secret', $output);
        $this->assertStringContainsString('bob', $output);
    }

    #[DataProvider('provideWrappedFormatters')]
    public function testRedactsSensitiveKeysReturnedByJsonSerialize(FormatterInterface $inner)
    {
        $client = new class('tok_ABCDEFGH123456') implements \JsonSerializable {
            public function __construct(private string $value)
            {
            }

            public function jsonSerialize(): array
            {
                return ['id' => 42, 'token' => $this->value];
            }
        };

        $output = (new RedactingFormatter($inner))->format($this->getRecord(message: 'call', context: ['client' => $client]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('tok_ABCDEFGH123456', $output);
    }

    public function testRedactsSensitiveKeysInNestedObjectsWithSensitiveParameterSupportDisabled()
    {
        $account = new \stdClass();
        $account->credentials = new \stdClass();
        $account->credentials->api_key = 'key-abcdef-123456';

        $formatter = new RedactingFormatter(new JsonFormatter(), redactSensitiveParameters: false);
        $output = $formatter->format($this->getRecord(context: ['account' => $account]));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('key-abcdef-123456', $output);
    }

    public function testAThrowingJsonSerializeDoesNotBreakCollection()
    {
        $object = new class implements \JsonSerializable {
            public string $token = 'tok-supersecret-value';

            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('nope');
            }
        };

        // an inner formatter which does not normalize the context, so only the collection runs jsonSerialize()
        $inner = new class implements FormatterInterface {
            public function format(LogRecord $record): string
            {
                return $record->message;
            }

            public function formatBatch(array $records): string
            {
                return '';
            }
        };

        $output = (new RedactingFormatter($inner))->format($this->getRecord(message: 'got tok-supersecret-value', context: ['o' => $object]));

        $this->assertSame('got [REDACTED]', $output);
    }

    public function testRedactsSecretsWhenTheWrappedFormatterEscapesUnicodeAndSlashes()
    {
        $json = new JsonFormatter();
        $json->removeJsonEncodeOption(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $output = (new RedactingFormatter($json))->format($this->getRecord(
            message: 'token is sécret/éé-1234',
            context: ['token' => 'sécret/éé-1234'],
        ));

        $this->assertIsString($output);
        $this->assertStringNotContainsString('1234', $output);
        $this->assertSame(2, substr_count($output, '[REDACTED]'));
    }

    public function testRedactsMultilineSecretsWhoseLineBreaksTheLineFormatterReplaced()
    {
        $output = (new RedactingFormatter(new LineFormatter('%message%', 'Y-m-d')))->format($this->getRecord(
            message: "pw: line1\nline2xx",
            context: ['password' => "line1\nline2xx"],
        ));

        $this->assertSame('pw: [REDACTED]', $output);
    }

    public function testDoesNotMaskPlainExceptionWithDeeplyNestedPublicPropertyForNormalizingFormatters()
    {
        $exception = new class('Payment gateway refused the request') extends \RuntimeException {
            /** @var array<mixed> */
            public array $response = [];
        };
        $exception->response = $this->nestArray(['leaf' => 1], 10);

        foreach ([new LineFormatter(), new JsonFormatter(), new NormalizerFormatter()] as $inner) {
            $output = (new RedactingFormatter($inner))->format($this->getRecord(
                message: 'Checkout failed',
                context: ['exception' => $exception],
            ));

            $serialized = \is_string($output) ? $output : json_encode($output, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Payment gateway refused the request', $serialized);
            $this->assertStringNotContainsString('[REDACTED]', $serialized);
        }
    }

    public function testStillMasksExceptionWithDeeplyNestedPublicPropertyForUnsafeAndCustomFormatters()
    {
        $exception = new class('Payment gateway refused the request') extends \RuntimeException {
            /** @var array<mixed> */
            public array $response = [];
        };
        $exception->response = $this->nestArray(['password' => 'deep-exception-secret'], 10);

        $customNormalizer = new class extends NormalizerFormatter {
            protected function normalizeException(\Throwable $e, int $depth = 0): array
            {
                return array_merge(parent::normalizeException($e, $depth), ['props' => get_object_vars($e)]);
            }
        };

        foreach ([new FluentdFormatter(), new WildfireFormatter(), $customNormalizer] as $inner) {
            $output = (new RedactingFormatter($inner))->format($this->getRecord(
                message: 'Checkout failed',
                context: ['exception' => $exception],
            ));

            $serialized = \is_string($output) ? $output : json_encode($output, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('deep-exception-secret', $serialized, $inner::class);
            $this->assertStringContainsString('[REDACTED]', $serialized, $inner::class);
        }
    }

    public function testStillMasksObjectWrappingExceptionWithDeeplyNestedPublicProperty()
    {
        $exception = new class('Wrapped error') extends \RuntimeException {
            /** @var array<mixed> */
            public array $response = [];
        };
        $exception->response = $this->nestArray(['password' => 'wrapped-exception-secret'], 10);

        $wrapper = new \stdClass();
        $wrapper->error = $exception;

        foreach ([new LineFormatter(), new JsonFormatter()] as $inner) {
            $output = (new RedactingFormatter($inner))->format($this->getRecord(
                context: ['exception' => $exception, 'wrapper' => $wrapper],
            ));

            $this->assertIsString($output);
            $this->assertStringContainsString('Wrapped error', $output);
            $this->assertStringNotContainsString('wrapped-exception-secret', $output);
            $this->assertStringContainsString('[REDACTED]', $output);
        }
    }

    public function testStillMasksSoapFaultWithDeeplyNestedDetail()
    {
        if (!class_exists(\SoapFault::class)) {
            $this->markTestSkipped('ext-soap is not installed');
        }

        $nested = (object) ['password' => 'soap-detail-secret'];
        for ($i = 0; $i < 10; $i++) {
            $nested = (object) ['l'.$i => $nested];
        }

        $fault = new \SoapFault('Server', 'SOAP error', null, $nested);

        foreach ([new LineFormatter(), new JsonFormatter()] as $inner) {
            $output = (new RedactingFormatter($inner))->format($this->getRecord(
                context: ['exception' => $fault],
            ));

            $this->assertIsString($output);
            $this->assertStringNotContainsString('soap-detail-secret', $output);
            $this->assertStringContainsString('[REDACTED]', $output);
        }
    }

    public function testHandlesJsonSerializableExceptionAcrossJsonAndLineFormatters()
    {
        $deepPayload = $this->nestArray(['password' => 'json-exception-secret'], 10);
        $deepJsonException = new class('JSON error', $deepPayload) extends \RuntimeException implements \JsonSerializable {
            /** @param array<mixed> $payload */
            public function __construct(string $message, private readonly array $payload)
            {
                parent::__construct($message);
            }

            public function jsonSerialize(): mixed
            {
                return $this->payload;
            }
        };

        $jsonOutput = (new RedactingFormatter(new JsonFormatter()))->format($this->getRecord(
            context: ['exception' => $deepJsonException],
        ));
        $this->assertIsString($jsonOutput);
        $this->assertStringNotContainsString('json-exception-secret', $jsonOutput);
        $this->assertStringContainsString('[REDACTED]', $jsonOutput);

        // LineFormatter does not call jsonSerialize() on Throwables
        $lineOutput = (new RedactingFormatter(new LineFormatter()))->format($this->getRecord(
            context: ['exception' => $deepJsonException],
        ));
        $this->assertIsString($lineOutput);
        $this->assertStringContainsString('JSON error', $lineOutput);
        $this->assertStringNotContainsString('[REDACTED]', $lineOutput);
    }

    public function testStillMasksOuterExceptionWithDeepPropertyWhenPreviousIsSoapFaultWithDetail()
    {
        if (!class_exists(\SoapFault::class)) {
            $this->markTestSkipped('ext-soap is not installed');
        }

        $previous = new \SoapFault('Server', 'SOAP error', null, ['password' => 'soap-quoted-"secret"']);
        $outer = new class('Outer failure', 0, $previous) extends \RuntimeException {
            /** @var array<mixed> */
            public array $response = [];
        };
        $outer->response = $this->nestArray(['leaf' => 1], 10);

        foreach ([new LineFormatter(), new JsonFormatter()] as $inner) {
            $output = (new RedactingFormatter($inner))->format($this->getRecord(
                context: ['exception' => $outer],
            ));

            $this->assertIsString($output);
            $this->assertStringNotContainsString('soap-quoted', $output);
            $this->assertStringContainsString('[REDACTED]', $output);
        }
    }

    public function testStillSweepsShallowSecretFromExceptionMessageWhenAnotherPublicPropertyIsDeep()
    {
        $exception = new class('Failed with token tok-secret-99999') extends \RuntimeException {
            public string $token = 'tok-secret-99999';
            /** @var array<mixed> */
            public array $response = [];
        };
        $exception->response = $this->nestArray(['leaf' => 1], 10);

        $output = (new RedactingFormatter(new LineFormatter()))->format($this->getRecord(
            context: ['exception' => $exception],
        ));

        $this->assertIsString($output);
        $this->assertStringContainsString('Failed with token [REDACTED]', $output);
        $this->assertStringNotContainsString('tok-secret-99999', $output);
    }

    /**
     * @return array<mixed>
     */
    private function nestArray(mixed $leaf, int $levels): array
    {
        $data = ['leaf' => $leaf];
        for ($i = 0; $i < $levels; $i++) {
            $data = ['l'.$i => $data];
        }

        return $data;
    }

    public function testGetWrappedFormatter()
    {
        $inner = new LineFormatter();

        $this->assertSame($inner, (new RedactingFormatter($inner))->getWrappedFormatter());
    }

    /**
     * Returns a formatter that records the (already redacted) LogRecord it receives
     * into $captured, so tests can assert on the structured record passed downstream.
     */
    private function capturingFormatter(?LogRecord &$captured): FormatterInterface
    {
        return new class($captured) implements FormatterInterface {
            public function __construct(private ?LogRecord &$captured)
            {
            }

            public function format(LogRecord $record)
            {
                $this->captured = $record;

                return '';
            }

            public function formatBatch(array $records)
            {
                foreach ($records as $record) {
                    $this->captured = $record;
                }

                return '';
            }
        };
    }
}

class SensitiveParamHolder
{
    public function __construct(
        public string $id = 'user-1',
        #[\SensitiveParameter]
        public string $mySecretUrl = 'https://example.org/s3cret-webhook',
    ) {
    }
}

class SensitiveDsnHolder
{
    public function __construct(
        #[\SensitiveParameter]
        private string $dsn = 'mysql://user:hunter2@localhost/db',
    ) {
    }

    public function __toString(): string
    {
        return 'Connection('.$this->dsn.')';
    }
}

class SensitiveNonPromotedHolder
{
    public string $token;

    public function __construct(#[\SensitiveParameter] string $token = 'tok-abcdefghij')
    {
        $this->token = $token;
    }
}

class SensitiveNestingHolder
{
    public function __construct(public SensitiveParamHolder $inner = new SensitiveParamHolder())
    {
    }
}

class SensitiveCyclicHolder
{
    public ?self $next = null;

    public function __construct(#[\SensitiveParameter] public string $secret = 'cyclic-secret-value')
    {
    }
}

enum SensitiveTestEnum: string
{
    case One = 'one';
}

class ParentCredentials
{
    public function __construct(
        #[\SensitiveParameter]
        private string $token = 'tok-inherited-secret',
    ) {
    }

    public function __toString(): string
    {
        return "token={$this->token}";
    }
}

class ChildCredentials extends ParentCredentials
{
}

class StringableSecret
{
    public function __construct(private string $value = 'stringable-secret-value')
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

class StringableSecretHolder
{
    public function __construct(
        #[\SensitiveParameter]
        private StringableSecret $token = new StringableSecret(),
    ) {
    }

    public function __toString(): string
    {
        return 'auth='.$this->token;
    }
}

class ThrowingStringable
{
    public function __toString(): string
    {
        throw new \RuntimeException('nope');
    }
}
