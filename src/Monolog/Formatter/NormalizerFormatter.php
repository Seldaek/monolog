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

use Monolog\JsonSerializableDateTimeImmutable;
use Monolog\Utils;
use Throwable;
use Monolog\LogRecord;

/**
 * Normalizes incoming records to remove objects/resources so it's easier to dump to various targets
 *
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class NormalizerFormatter implements FormatterInterface
{
    public const SIMPLE_DATE = "Y-m-d\TH:i:sP";

    protected string $dateFormat;
    protected int $maxNormalizeDepth = 9;
    protected int $maxNormalizeItemCount = 1000;
    protected ?int $maxTraceLength = null;

    private int $jsonEncodeOptions = Utils::DEFAULT_JSON_FLAGS;

    protected string $basePath = '';

    protected bool $useRfc5424Level = false;

    /**
     * @param string|null $dateFormat The format of the timestamp: one supported by DateTime::format
     */
    public function __construct(?string $dateFormat = null)
    {
        $this->dateFormat = null === $dateFormat ? static::SIMPLE_DATE : $dateFormat;
    }

    /**
     * @inheritDoc
     */
    public function format(LogRecord $record)
    {
        return $this->normalizeRecord($record);
    }

    /**
     * Normalize an arbitrary value to a scalar|array|null
     *
     * @return null|scalar|array<mixed[]|scalar|null>
     */
    public function normalizeValue(mixed $data): mixed
    {
        return $this->normalize($data);
    }

    /**
     * @inheritDoc
     */
    public function formatBatch(array $records)
    {
        foreach ($records as $key => $record) {
            $records[$key] = $this->format($record);
        }

        return $records;
    }

    public function getDateFormat(): string
    {
        return $this->dateFormat;
    }

    /**
     * @return $this
     */
    public function setDateFormat(string $dateFormat): self
    {
        $this->dateFormat = $dateFormat;

        return $this;
    }

    /**
     * The maximum number of normalization levels to go through
     */
    public function getMaxNormalizeDepth(): int
    {
        return $this->maxNormalizeDepth;
    }

    /**
     * @return $this
     */
    public function setMaxNormalizeDepth(int $maxNormalizeDepth): self
    {
        $this->maxNormalizeDepth = $maxNormalizeDepth;

        return $this;
    }

    /**
     * The maximum number of items to normalize per level
     */
    public function getMaxNormalizeItemCount(): int
    {
        return $this->maxNormalizeItemCount;
    }

    /**
     * @return $this
     */
    public function setMaxNormalizeItemCount(int $maxNormalizeItemCount): self
    {
        $this->maxNormalizeItemCount = $maxNormalizeItemCount;

        return $this;
    }

    /**
     * The maximum number of stack trace frames to include
     */
    public function getMaxTraceLength(): ?int
    {
        return $this->maxTraceLength;
    }

    /**
     * @return $this
     */
    public function setMaxTraceLength(?int $maxTraceLength): self
    {
        $this->maxTraceLength = $maxTraceLength;

        return $this;
    }

    /**
     * Enables `json_encode` pretty print.
     *
     * @return $this
     */
    public function setJsonPrettyPrint(bool $enable): self
    {
        if ($enable) {
            $this->jsonEncodeOptions |= JSON_PRETTY_PRINT;
        } else {
            $this->jsonEncodeOptions &= ~JSON_PRETTY_PRINT;
        }

        return $this;
    }

    /**
     * Write the RFC 5424 severity (0-7) in the record's `level` field
     * instead of the internal Monolog value (100-600).
     *
     * Off by default. Internal Level values and handler filtering are unchanged.
     * Subclasses that do not output the `level` field (e.g. HtmlFormatter) ignore it.
     * SyslogFormatter and GelfMessageFormatter already emit RFC 5424 severities.
     *
     * @return $this
     */
    public function useRfc5424Level(bool $use = true): self
    {
        $this->useRfc5424Level = $use;

        return $this;
    }

    /**
     * Setting a base path will hide the base path from exception and stack trace file names to shorten them
     * @return $this
     */
    public function setBasePath(string $path = ''): self
    {
        if ($path !== '') {
            $path = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }

        $this->basePath = $path;

        return $this;
    }

    /**
     * Provided as extension point
     *
     * Because normalize is called with sub-values of context data etc, normalizeRecord can be
     * extended when data needs to be appended on the record array but not to other normalized data.
     *
     * @return array<mixed[]|scalar|null>
     */
    protected function normalizeRecord(LogRecord $record): array
    {
        /** @var array<mixed[]|scalar|null> $normalized */
        $normalized = $this->normalize($record->toArray());

        if ($this->useRfc5424Level) {
            $normalized['level'] = $record->level->toRFC5424Level();
        }

        return $normalized;
    }

    /**
     * @return null|scalar|array<mixed[]|scalar|null>
     */
    protected function normalize(mixed $data, int $depth = 0): mixed
    {
        if (null === $data || \is_scalar($data)) {
            if (\is_float($data)) {
                if (is_infinite($data)) {
                    return ($data > 0 ? '' : '-') . 'INF';
                }
                if (is_nan($data)) {
                    return 'NaN';
                }
            }

            return $data;
        }

        if ($depth > $this->maxNormalizeDepth) {
            return 'Over ' . $this->maxNormalizeDepth . ' levels deep, aborting normalization';
        }

        if (\is_array($data)) {
            $normalized = [];

            $count = 1;
            foreach ($data as $key => $value) {
                if ($count++ > $this->maxNormalizeItemCount) {
                    $normalized['...'] = 'Over ' . $this->maxNormalizeItemCount . ' items ('.\count($data).' total), aborting normalization';
                    break;
                }

                $normalized[$key] = $this->normalize($value, $depth + 1);
            }

            return $normalized;
        }

        if ($data instanceof \DateTimeInterface) {
            return $this->formatDate($data);
        }

        if (\is_object($data)) {
            if ($data instanceof Throwable) {
                return $this->normalizeException($data, $depth);
            }

            if ($data instanceof \JsonSerializable) {
                /** @var null|scalar|array<mixed[]|scalar|null> $value */
                $value = $data->jsonSerialize();
            } elseif ($data instanceof \UnitEnum && !$data instanceof \BackedEnum) {
                // json_encode() fails on enums without a backing value, use the case name like PsrLogMessageProcessor
                $value = $data->name;
            } elseif (\get_class($data) === '__PHP_Incomplete_Class') {
                $value = (string) get_object_vars($data)['__PHP_Incomplete_Class_Name'];
            } elseif (method_exists($data, '__toString')) {
                try {
                    /** @var string $value */
                    $value = $data->__toString();
                } catch (\Throwable) {
                    // if the toString method is failing, use the default behavior
                    /** @var null|scalar|array<mixed[]|scalar|null> $value */
                    $value = json_decode($this->toJson($data, true), true);
                }
            } else {
                // the rest is normalized by json encoding and decoding it
                /** @var null|scalar|array<mixed[]|scalar|null> $value */
                $value = json_decode($this->toJson($data, true), true);
            }

            return [Utils::getClass($data) => $value];
        }

        if (\is_resource($data)) {
            return sprintf('[resource(%s)]', get_resource_type($data));
        }

        return '[unknown('.\gettype($data).')]';
    }

    /**
     * @return array<array-key, string|int|array<string|int|array<string>>>
     */
    protected function normalizeException(Throwable $e, int $depth = 0)
    {
        if ($depth > $this->maxNormalizeDepth) {
            return ['Over ' . $this->maxNormalizeDepth . ' levels deep, aborting normalization'];
        }

        if ($e instanceof \JsonSerializable) {
            return (array) $e->jsonSerialize();
        }

        $file = $e->getFile();
        if ($this->basePath !== '') {
            $file = preg_replace('{^'.preg_quote($this->basePath).'}', '', $file);
        }

        $data = [
            'class' => Utils::getClass($e),
            'message' => $e->getMessage(),
            'code' => (int) $e->getCode(),
            'file' => $file.':'.$e->getLine(),
        ];

        if ($e instanceof \SoapFault) {
            if (isset($e->faultcode)) {
                $data['faultcode'] = $e->faultcode;
            }

            if (isset($e->faultactor)) {
                $data['faultactor'] = $e->faultactor;
            }

            if (isset($e->detail)) {
                if (\is_string($e->detail)) {
                    $data['detail'] = $e->detail;
                } elseif (\is_object($e->detail) || \is_array($e->detail)) {
                    $data['detail'] = $this->toJson($e->detail, true);
                }
            }
        }

        $trace = array_slice($e->getTrace(), 0, $this->maxTraceLength);
        foreach ($trace as $frame) {
            if (isset($frame['file'])) {
                $file = $frame['file'];
                if ($this->basePath !== '') {
                    $file = preg_replace('{^'.preg_quote($this->basePath).'}', '', $file) ?? $file;
                }
                $data['trace'][] = $file.':'.($frame['line'] ?? 0);
            } else {
                // Frames called by the engine itself have no file/line: shutdown functions,
                // callbacks run by internal functions, destructors. Skipping them made traces
                // look shorter than they were, and entirely empty for fatal errors caught in a
                // shutdown function, so they are reported by name instead.
                $call = $frame['function'];
                // since PHP 8.4 a closure is named after its declaring scope, which already
                // includes the class, so prefixing it again would just repeat it
                if (isset($frame['class']) && !str_starts_with($call, '{closure:')) {
                    // before 8.4 the name is <namespace>\{closure}, and the class has the namespace
                    $call = str_ends_with($call, '\{closure}') ? '{closure}' : $call;
                    $call = Utils::getClassName($frame['class']).($frame['type'] ?? '::').$call;
                }
                // anonymous classes carry their declaration site after a NUL byte, which truncates
                // syslog lines and is not valid JSON; PHP 8.4 embeds it in closure names too
                $call = preg_replace('{@anonymous\x00.*?\$[0-9a-f]++(?=::|$)}s', '@anonymous', $call) ?? $call;
                if ($this->basePath !== '') {
                    // closure names embed the file they were declared in since PHP 8.4, so the
                    // pattern cannot be anchored; limit it or a recurring base path is stripped twice
                    $call = preg_replace('{'.preg_quote($this->basePath).'}', '', $call, 1) ?? $call;
                }
                $data['trace'][] = 'internal['.$call.']:0';
            }
        }

        if (($previous = $e->getPrevious()) instanceof \Throwable) {
            $data['previous'] = $this->normalizeException($previous, $depth + 1);
        }

        return $data;
    }

    /**
     * Return the JSON representation of a value
     *
     * @param  mixed             $data
     * @throws \RuntimeException if encoding fails and errors are not ignored
     * @return string            if encoding fails and ignoreErrors is true 'null' is returned
     */
    protected function toJson($data, bool $ignoreErrors = false): string
    {
        $json = Utils::jsonEncode($data, $this->jsonEncodeOptions, $ignoreErrors);

        // normalize() does not reach the insides of objects, where json_encode() writes INF and NAN as 0.
        // Any error is checked, as a later one such as recursion replaces JSON_ERROR_INF_OR_NAN
        if (json_last_error() !== JSON_ERROR_NONE && $this->containsNonFiniteFloat($data)) {
            $json = Utils::jsonEncode($this->replaceNonFiniteFloats($data), $this->jsonEncodeOptions, $ignoreErrors);
        }

        return $json;
    }

    /**
     * Looks for INF and NAN in arrays and objects, visiting each object and referenced array only once
     */
    private function containsNonFiniteFloat(mixed $data): bool
    {
        // a stack instead of recursion, so that long chains of objects do not take much memory
        $pending = [$data];
        $visited = [];

        while ($pending !== []) {
            $data = array_pop($pending);

            if (\is_float($data) && !is_finite($data)) {
                return true;
            }

            if (\is_object($data)) {
                if (isset($visited[spl_object_id($data)])) {
                    continue;
                }
                $visited[spl_object_id($data)] = $data; // held so that the id is not reused

                if ($data instanceof \JsonSerializable && ($serialized = $data->jsonSerialize()) !== $data) {
                    $pending[] = $serialized;
                    continue;
                }

                $data = $this->getEncodedProperties($data);
            }

            if (!\is_array($data)) {
                continue;
            }

            foreach ($data as $key => $value) {
                if (\is_array($value) && null !== ($reference = \ReflectionReference::fromArrayElement($data, $key))) {
                    if (isset($visited[$reference->getId()])) {
                        continue;
                    }
                    $visited[$reference->getId()] = $reference;
                }

                $pending[] = $value;
            }
        }

        return false;
    }

    /**
     * Replaces INF and NAN in arrays and objects, and recursion with null as json_encode() does
     *
     * @param array<int|string, true> $parents objects and referenced arrays containing $data
     */
    private function replaceNonFiniteFloats(mixed $data, array &$parents = []): mixed
    {
        if (\is_float($data)) {
            return is_finite($data) ? $data : $this->normalize($data);
        }

        if (\is_array($data)) {
            $normalized = [];
            foreach ($data as $key => $value) {
                $id = \is_array($value) ? \ReflectionReference::fromArrayElement($data, $key)?->getId() : null;
                if (null === $id) {
                    $normalized[$key] = $this->replaceNonFiniteFloats($value, $parents);
                } elseif (isset($parents[$id])) {
                    $normalized[$key] = null;
                } else {
                    $parents[$id] = true;
                    $normalized[$key] = $this->replaceNonFiniteFloats($value, $parents);
                    unset($parents[$id]);
                }
            }

            return $normalized;
        }

        if (!\is_object($data)) {
            return $data;
        }

        $id = spl_object_id($data);
        if (isset($parents[$id])) {
            return null;
        }
        $parents[$id] = true;

        if ($data instanceof \JsonSerializable && ($serialized = $data->jsonSerialize()) !== $data) {
            $result = $this->replaceNonFiniteFloats($serialized, $parents);
        } else {
            $values = $this->getEncodedProperties($data);
            $normalized = $this->replaceNonFiniteFloats($values, $parents);
            // only rebuild objects which changed, json_encode() has its own handling for some, such as enums
            $result = $normalized === $values ? $data : (object) $normalized;
        }

        unset($parents[$id]);

        return $result;
    }

    /**
     * @return array<mixed>
     */
    private function getEncodedProperties(object $data): array
    {
        // json_encode() reads these like an array cast, get_object_vars() misses their contents
        if ($data instanceof \ArrayObject || $data instanceof \ArrayIterator || $data instanceof \DateTimeInterface || $data instanceof \DateTimeZone) {
            return (array) $data;
        }

        return get_object_vars($data);
    }

    protected function formatDate(\DateTimeInterface $date): string
    {
        // in case the date format isn't custom then we defer to the custom JsonSerializableDateTimeImmutable
        // formatting logic, which will pick the right format based on whether useMicroseconds is on
        if ($this->dateFormat === self::SIMPLE_DATE && $date instanceof JsonSerializableDateTimeImmutable) {
            return (string) $date;
        }

        return $date->format($this->dateFormat);
    }

    /**
     * @return $this
     */
    public function addJsonEncodeOption(int $option): self
    {
        $this->jsonEncodeOptions |= $option;

        return $this;
    }

    /**
     * @return $this
     */
    public function removeJsonEncodeOption(int $option): self
    {
        $this->jsonEncodeOptions &= ~$option;

        return $this;
    }
}
