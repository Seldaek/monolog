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

use Monolog\LogRecord;
use Monolog\Utils;

/**
 * Wraps another formatter to redact sensitive data from log records.
 *
 * It works in three passes so that it can mask secrets wherever they end up:
 *
 *  - Before delegating, it masks the value of any context/extra key whose name
 *    matches one of the configured sensitive keys (case-insensitive, recursive).
 *  - After delegating, it removes those same secret values from the wrapped
 *    formatter's output, which catches the copies masking the record cannot
 *    reach, e.g. a secret interpolated into the message by the
 *    PsrLogMessageProcessor or embedded in an exception message.
 *  - Last, it runs the configured regex patterns over the output, which catches
 *    secrets that only became strings once the inner formatter normalized
 *    objects (e.g. tokens buried in an exception stack trace). If a pattern
 *    cannot be applied, the record is dropped instead of emitted unredacted.
 *
 * Objects in the record cannot be modified either, so sensitive keys found in what
 * formatters normalize them to (public properties, or jsonSerialize()) are only
 * handled by the output pass. That means their values are subject to
 * $minSecretLength and must be strings or Stringable to be removed.
 *
 * On top of the sensitive keys, secrets are also read from the properties of the
 * objects in the record matching a constructor parameter marked
 * #[SensitiveParameter]. Those can only be handled by the output pass, as the
 * objects carrying them cannot be modified. This is the one part that reflects on
 * every logged object, so it can be turned off with $redactSensitiveParameters.
 *
 * Context and extra are walked as deep as setMaxDepth() says, or by default as deep as the
 * wrapped NormalizerFormatter normalizes (9 levels for other formatters), and arrays or
 * objects nested deeper are replaced by the mask as a whole, as the sensitive keys within
 * them cannot be looked for. As formatters render objects in full, an object which itself
 * nests deeper than that (and at least 9 levels) is masked as a whole too, except for plain
 * Throwable instances formatted directly by NormalizerFormatter, LineFormatter, or
 * JsonFormatter, which do not serialize arbitrary public exception properties.
 *
 * Only string and array output can be swept, so wrapping a formatter which returns
 * objects (e.g. the ElasticaFormatter) leaves you with the key masking alone.
 *
 * Because it is a formatter rather than a processor, it is guaranteed to run
 * after every processor (both Logger- and Handler-level), so it always sees the
 * final record with all data at hand.
 *
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
final class RedactingFormatter implements WrappingFormatterInterface
{
    /**
     * Matches long token-like words (30+ alphanumerics, optionally prefixed like api_key_),
     * which are very likely to be secrets/tokens. Provided as an opt-in pattern as it may
     * cause collateral damage on legitimate long strings (hashes, UUIDs, base64, ...).
     */
    public const TOKEN_PATTERN = '{\b(?:[a-z]+_)*[a-zA-Z0-9]{30,}\b}';

    /**
     * How deep to walk the record and the output when the wrapped formatter does not
     * normalize, mirrors NormalizerFormatter's default
     */
    private const DEFAULT_MAX_DEPTH = 9;

    private ?int $maxDepth = null;

    /** The max depth in effect for the record(s) being formatted */
    private int $depthLimit = self::DEFAULT_MAX_DEPTH;

    /** @var array<int, true> Ids of the objects nesting deeper than secrets could be collected from */
    private array $truncatedObjects = [];

    /** @var list<string> Lowercased sensitive keys */
    private array $sensitiveKeys;

    /** @var list<string> */
    private array $patterns;

    /** @var array<class-string, array<string, \ReflectionProperty>> */
    private array $sensitiveProperties = [];

    /**
     * @param FormatterInterface $formatter                 The formatter to wrap and whose output gets redacted
     * @param list<string>       $sensitiveKeys             Exact context/extra keys whose values to mask (case-insensitive)
     * @param list<string>       $patterns                  PCRE patterns to mask in the formatted output (e.g. self::TOKEN_PATTERN)
     * @param string             $mask                      Replacement token
     * @param bool               $redactSensitiveParameters Whether to also read secrets off the properties matching a
     *                                                      #[SensitiveParameter] constructor parameter, which requires
     *                                                      reflecting on every object in the record
     * @param int                $minSecretLength           Minimum length a secret must have to be removed from the
     *                                                      output, to avoid short values like "pass" redacting
     *                                                      unrelated data
     *
     * @throws \InvalidArgumentException If a pattern is not a valid PCRE regex
     */
    public function __construct(
        private readonly FormatterInterface $formatter,
        array $sensitiveKeys = ['password', 'passwd', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'authorization', 'auth', 'cookie'],
        array $patterns = [],
        private readonly string $mask = '[REDACTED]',
        private readonly bool $redactSensitiveParameters = true,
        private readonly int $minSecretLength = 5,
    ) {
        $this->sensitiveKeys = array_values(array_map('strtolower', $sensitiveKeys));

        foreach ($patterns as $pattern) {
            if (@preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException(sprintf('Invalid redaction pattern provided to RedactingFormatter: %s', var_export($pattern, true)));
            }
        }
        $this->patterns = array_values($patterns);
    }

    public function getWrappedFormatter(): FormatterInterface
    {
        return $this->formatter;
    }

    /**
     * How deep to look for sensitive keys in context and extra, anything nested deeper is masked
     *
     * @param ?int $maxDepth null to follow the wrapped NormalizerFormatter's max normalize depth
     */
    public function setMaxDepth(?int $maxDepth): self
    {
        $this->maxDepth = $maxDepth;

        return $this;
    }

    public function getMaxDepth(): int
    {
        if (null !== $this->maxDepth) {
            return $this->maxDepth;
        }

        // resolved on every call, as the depth can be changed after wrapping
        $formatter = Utils::unwrapFormatter($this->formatter);

        return $formatter instanceof NormalizerFormatter ? $formatter->getMaxNormalizeDepth() : self::DEFAULT_MAX_DEPTH;
    }

    public function format(LogRecord $record)
    {
        return $this->withOwnState(function () use ($record): mixed {
            // secrets must be collected before the keys get masked, as masking loses the values
            $secrets = $this->collectSecrets([$record]);

            return $this->sweep($this->formatter->format($this->redactRecord($record)), $secrets);
        });
    }

    public function formatBatch(array $records)
    {
        return $this->withOwnState(function () use ($records): mixed {
            $secrets = $this->collectSecrets($records);

            foreach ($records as $key => $record) {
                $records[$key] = $this->redactRecord($record);
            }

            return $this->sweep($this->formatter->formatBatch($records), $secrets);
        });
    }

    /**
     * @template T
     * @param  \Closure(): T $callback
     * @return T
     */
    private function withOwnState(\Closure $callback): mixed
    {
        // a logged object's jsonSerialize() or __toString() may log through this same formatter
        // while a record is being formatted, which must not clobber that record's state
        $previous = [$this->depthLimit, $this->truncatedObjects];
        $this->depthLimit = $this->getMaxDepth();

        try {
            return $callback();
        } finally {
            [$this->depthLimit, $this->truncatedObjects] = $previous;
        }
    }

    private function collectLimit(): int
    {
        // a lowered depth only limits what the formatter renders, secrets deeper in the record
        // can still reach the output through e.g. a message interpolated by PsrLogMessageProcessor
        return max($this->depthLimit, self::DEFAULT_MAX_DEPTH);
    }

    private function redactRecord(LogRecord $record): LogRecord
    {
        return $record->with(
            context: $this->redactKeys($record->context),
            extra: $this->redactKeys($record->extra),
        );
    }

    /**
     * @param  array<mixed> $data
     * @return array<mixed>
     */
    private function redactKeys(array $data, int $depth = 0): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && \in_array(strtolower($key), $this->sensitiveKeys, true)) {
                $data[$key] = $this->mask;
            } elseif ((\is_array($value) || \is_object($value)) && $depth >= $this->depthLimit) {
                // too deep to look for sensitive keys in (or self-referencing), and a formatter which
                // does not normalize would output it as is, so fail closed
                $data[$key] = $this->mask;
            } elseif (\is_object($value) && isset($this->truncatedObjects[spl_object_id($value)]) && !$this->isPlainFormattedException($value)) {
                // formatters render objects in full, and those cannot be modified, so fail closed
                $data[$key] = $this->mask;
            } elseif (\is_array($value)) {
                $data[$key] = $this->redactKeys($value, $depth + 1);
            }
        }

        return $data;
    }

    /**
     * Stock NormalizerFormatter, LineFormatter, and JsonFormatter only render standard
     * exception metadata (class, message, code, file, line, trace, previous), not arbitrary
     * public properties. SoapFault::$detail and JsonSerializable::jsonSerialize() are still
     * rendered in full, so exceptions (or chains) using them stay fail-closed.
     */
    private function isPlainFormattedException(object $value): bool
    {
        if (!$value instanceof \Throwable) {
            return false;
        }

        $formatter = $this->formatter;
        while ($formatter instanceof self) {
            $formatter = $formatter->formatter;
        }

        if (!\in_array($formatter::class, [NormalizerFormatter::class, LineFormatter::class, JsonFormatter::class], true)) {
            return false;
        }

        $isLine = $formatter instanceof LineFormatter;
        $maxDepth = $formatter->getMaxNormalizeDepth();
        $seen = [];
        $chainDepth = 0;
        $current = $value;
        while ($current instanceof \Throwable) {
            if ($chainDepth > $maxDepth) {
                break;
            }
            $id = spl_object_id($current);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            $chainDepth++;

            if ($current instanceof \SoapFault && isset($current->detail)) {
                return false;
            }
            if (!$isLine && $current instanceof \JsonSerializable) {
                return false;
            }

            $current = $current->getPrevious();
        }

        return true;
    }

    /**
     * Gathers the secret values present in the given records, longest first
     *
     * @param  iterable<LogRecord> $records
     * @return list<string>
     */
    private function collectSecrets(iterable $records): array
    {
        $secrets = [];
        $seen = [];
        $containers = [];
        $this->truncatedObjects = [];
        foreach ($records as $record) {
            $this->collect($record->context, $secrets, $seen, $containers, null, 0);
            $this->collect($record->extra, $secrets, $seen, $containers, null, 0);
        }

        // an object containing a truncated one is rendered with it, so it must be masked too. Done
        // after the walk, as a cycle can lead back to an object before it is found truncated
        $pending = array_keys($this->truncatedObjects);
        while (null !== ($id = array_pop($pending))) {
            foreach ($containers[$id] ?? [] as $container => $_) {
                if (!isset($this->truncatedObjects[$container])) {
                    $this->truncatedObjects[$container] = true;
                    $pending[] = $container;
                }
            }
        }

        if ([] === $secrets) {
            return [];
        }

        // every spelling the wrapped formatter can produce has to be looked for: json-escaped with or
        // without unicode/slash escaping, html-escaped, and with line breaks turned into spaces
        $escapedSecrets = [];
        foreach ($secrets as $secret) {
            $spellings = [
                htmlspecialchars($secret, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                str_replace(["\r\n", "\r", "\n"], ' ', $secret),
            ];
            foreach ([0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES] as $flags) {
                $spellings[] = substr(Utils::jsonEncode($secret, (Utils::DEFAULT_JSON_FLAGS & ~(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) | $flags, true), 1, -1);
            }
            foreach ($spellings as $escaped) {
                if ($escaped !== $secret && $escaped !== '') {
                    $escapedSecrets[] = $escaped;
                }
            }
        }

        $secrets = array_values(array_unique(array_merge($secrets, $escapedSecrets)));
        // longest first, so that overlapping secrets do not leave fragments behind
        usort($secrets, static fn (string $a, string $b) => \strlen($b) <=> \strlen($a));

        return $secrets;
    }

    /**
     * @param list<string>                $secrets
     * @param array<int, object>          $seen       The objects visited so far by id, to survive cyclic graphs
     * @param array<int, array<int, true>> $containers Ids of the objects each object was found in
     * @param ?int                        $container  Id of the object the data was found in
     */
    private function collect(mixed $data, array &$secrets, array &$seen, array &$containers, ?int $container, int $depth): void
    {
        if ($depth > $this->collectLimit()) {
            if (null !== $container && (\is_array($data) || \is_object($data))) {
                $this->truncatedObjects[$container] = true;
            }

            return;
        }

        if (\is_array($data)) {
            foreach ($data as $key => $value) {
                if (\is_string($key) && \in_array(strtolower($key), $this->sensitiveKeys, true)) {
                    // the value is masked in the record, but a nested array's leaves can still
                    // leak elsewhere (e.g. json-encoded by PsrLogMessageProcessor)
                    $this->collectSensitiveValue($value, $secrets, $container, $depth + 1);

                    continue;
                }

                $this->collect($value, $secrets, $seen, $containers, $container, $depth + 1);
            }

            return;
        }

        if (!\is_object($data)) {
            return;
        }

        $id = spl_object_id($data);
        // recorded for objects already seen too, as they may only be found truncated later on
        if (null !== $container) {
            $containers[$id][$container] = true;
        }
        if (isset($seen[$id])) {
            return;
        }
        // kept alive until the walk is done, as a freed object's id gets reused, e.g. by the
        // temporary objects jsonSerialize() returns, which would then be skipped as already seen
        $seen[$id] = $data;

        // the array walks are essentially free, reflecting on objects is not
        if ($this->redactSensitiveParameters) {
            foreach ($this->getSensitiveProperties($data) as $property) {
                if ($property->isInitialized($data)) {
                    $this->addSecret($property->getValue($data), $secrets);
                }
            }
        }

        // formatters normalize an object to its public properties or to jsonSerialize(), so sensitive
        // keys are looked for in both, which also reaches the objects nested inside this one
        $this->collect(get_object_vars($data), $secrets, $seen, $containers, $id, $depth);
        if ($data instanceof \JsonSerializable) {
            try {
                $this->collect($data->jsonSerialize(), $secrets, $seen, $containers, $id, $depth);
            } catch (\Throwable) {
                // the wrapped formatter deals with it failing
            }
        }
    }

    /**
     * Collects every string leaf nested inside a value under a sensitive key.
     *
     * @param list<string> $secrets
     * @param ?int         $container Id of the object the value was found in
     */
    private function collectSensitiveValue(mixed $value, array &$secrets, ?int $container, int $depth): void
    {
        if ($depth > $this->collectLimit()) {
            if (null !== $container) {
                $this->truncatedObjects[$container] = true;
            }

            return;
        }

        if (\is_array($value)) {
            foreach ($value as $item) {
                $this->collectSensitiveValue($item, $secrets, $container, $depth + 1);
            }

            return;
        }

        $this->addSecret($value, $secrets);
    }

    /**
     * Reflects the properties of an object matching a #[SensitiveParameter] constructor parameter
     *
     * Non-public properties are included as they can still leak through __toString(), and the
     * result is cached per class as reflecting on every logged object would be far too costly.
     *
     * @return array<string, \ReflectionProperty>
     */
    private function getSensitiveProperties(object $data): array
    {
        $class = $data::class;
        if (isset($this->sensitiveProperties[$class])) {
            return $this->sensitiveProperties[$class];
        }

        $names = Utils::getSensitiveParameterNames($class);

        // PHP 8.2+ wraps the arguments it hides from stack traces in a SensitiveParameterValue,
        // whose own constructor parameter is not marked. Matched by name and read as a property
        // so that it does not matter whether symfony/polyfill-php82 is installed on PHP 8.1:
        // naming the class makes PHPStan report either the @internal getValue() the polyfill
        // inherits, or a missing class when it is absent.
        if ('SensitiveParameterValue' === $class) {
            $names['value'] = true;
        }

        $properties = [];
        foreach ($names as $name => $_) {
            // walking up is required as a private property of a parent class is not
            // reachable through the child's ReflectionClass
            for ($reflection = new \ReflectionClass($class); false !== $reflection; $reflection = $reflection->getParentClass()) {
                if ($reflection->hasProperty($name)) {
                    $properties[$name] = $reflection->getProperty($name);

                    break;
                }
            }
        }

        return $this->sensitiveProperties[$class] = $properties;
    }

    /**
     * @param list<string> $secrets
     */
    private function addSecret(mixed $value, array &$secrets): void
    {
        // a Stringable secret ends up in the output as its string form, so that is what
        // has to be looked for
        if ($value instanceof \Stringable) {
            try {
                $value = $value->__toString();
            } catch (\Throwable) {
                return;
            }
        }

        // ints/floats are left out on purpose, sweeping a digit run out of the output
        // would silently corrupt unrelated data
        if (\is_string($value) && $value !== '' && \strlen($value) >= $this->minSecretLength) {
            $secrets[] = $value;
        }
    }

    /**
     * Removes the collected secrets and applies the configured patterns to the formatter output,
     * recursing into arrays to support formatters that do not return a string (e.g. MongoDBFormatter).
     *
     * @param list<string> $secrets
     */
    private function sweep(mixed $formatted, array $secrets, int $depth = 0): mixed
    {
        if ([] === $this->patterns && [] === $secrets) {
            return $formatted;
        }

        if (\is_string($formatted)) {
            if ([] !== $secrets) {
                $formatted = str_replace($secrets, $this->mask, $formatted);
            }
            if ([] !== $this->patterns) {
                $replaced = preg_replace($this->patterns, $this->mask, $formatted);
                if (null === $replaced) {
                    // the patterns could not be applied so the output cannot be trusted, drop it
                    // entirely. Neither the patterns (which may embed a secret themselves) nor the
                    // mask are reported, preg_last_error_msg() is one of a fixed set of PCRE strings
                    return '[RedactingFormatter dropped this record, pattern redaction failed with "'.preg_last_error_msg().'"]';
                }
                $formatted = $replaced;
            }

            return $formatted;
        }

        if (\is_array($formatted)) {
            // a custom formatter may hand back a self-referencing array. Objects are output as deep as
            // they were collected, plus the record, batch and class name levels formatters add
            if ($depth > $this->collectLimit() + 3) {
                return $this->mask;
            }

            foreach ($formatted as $key => $value) {
                $formatted[$key] = $this->sweep($value, $secrets, $depth + 1);
            }
        }

        return $formatted;
    }
}
