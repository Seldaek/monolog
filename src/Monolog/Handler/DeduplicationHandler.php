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
use Monolog\Logger;
use Psr\Log\LogLevel;
use Monolog\LogRecord;

/**
 * Simple handler wrapper that deduplicates log records across multiple requests
 *
 * It also includes the BufferHandler functionality and will buffer
 * all messages until the end of the request or flush() is called.
 *
 * This works by storing all log records' messages above $deduplicationLevel
 * to the file specified by $deduplicationStore. When further logs come in at the end of the
 * request (or when flush() is called), all those above $deduplicationLevel are checked
 * against the existing stored logs. If they match and the timestamps in the stored log is
 * not older than $time seconds, the new log record is discarded. If no log record is new, the
 * whole data set is discarded.
 *
 * This is mainly useful in combination with Mail handlers or things like Slack or HipChat handlers
 * that send messages to people, to avoid spamming with the same message over and over in case of
 * a major component failure like a database server being down which makes all requests fail in the
 * same way.
 *
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class DeduplicationHandler extends BufferHandler
{
    protected string $deduplicationStore;

    protected Level $deduplicationLevel;

    protected int $time;
    protected bool $gc = false;
    private bool $usesDefaultStore;
    /** @var array<int, \WeakReference<DeduplicationHandler>> */
    private static array $claimedDefaultStores = [];


    /**
     * @param HandlerInterface             $handler            Handler.
     * @param string|null                  $deduplicationStore The file/path where the deduplication log should be kept, defaults to a file in the system temp dir.
     *                                                         On shared hosts, use a path in a directory only the application user can write to
     * @param int|string|Level|LogLevel::* $deduplicationLevel The minimum logging level for log records to be looked at for deduplication purposes
     * @param int                          $time               The period (in seconds) during which duplicate entries should be suppressed after a given log is sent through
     * @param bool                         $bubble             Whether the messages that are handled can bubble up the stack or not
     *
     * @phpstan-param value-of<Level::VALUES>|value-of<Level::NAMES>|Level|LogLevel::* $deduplicationLevel
     */
    public function __construct(HandlerInterface $handler, ?string $deduplicationStore = null, int|string|Level $deduplicationLevel = Level::Error, int $time = 60, bool $bubble = true)
    {
        parent::__construct($handler, 0, Level::Debug, $bubble, false);

        $this->usesDefaultStore = $deduplicationStore === null;
        if ($deduplicationStore === null) {
            // the uid keeps users sharing a host (and vendor path) from sharing a store, and
            // the slot keeps handlers living in the same process (e.g. one for mail and one
            // for chat) from suppressing each other's records through a shared store. The
            // first handler keeps the plain name, so a single handler deduplicates across
            // requests exactly as before, and a slot is reused once its handler is gone.
            $slot = 1;
            while (isset(self::$claimedDefaultStores[$slot]) && self::$claimedDefaultStores[$slot]->get() !== null) {
                $slot++;
            }
            self::$claimedDefaultStores[$slot] = \WeakReference::create($this);
            $uid = \function_exists('posix_geteuid') ? posix_geteuid() : (int) getmyuid();
            $deduplicationStore = sys_get_temp_dir() . '/monolog-dedup-' . hash('xxh3', __FILE__) . ($slot > 1 ? '-' . $slot : '') . '-' . $uid . '.log';
        }
        $this->deduplicationStore = $deduplicationStore;
        $this->deduplicationLevel = Logger::toMonologLevel($deduplicationLevel);
        $this->time = $time;
    }

    public function flush(): void
    {
        if ($this->bufferSize === 0) {
            return;
        }

        // skipping deduplication beats trusting a shared temp file another user may have planted
        if ($this->usesDefaultStore && !$this->isSafeDefaultStore($this->deduplicationStore)) {
            $this->handler->handleBatch($this->buffer);
            $this->clear();

            return;
        }

        $store = null;

        if (file_exists($this->deduplicationStore)) {
            $store = file($this->deduplicationStore, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        }

        $passthru = null;

        foreach ($this->buffer as $record) {
            if ($record->level->value >= $this->deduplicationLevel->value) {
                $passthru = $passthru === true || !\is_array($store) || !$this->isDuplicate($store, $record);
                if ($passthru) {
                    $line = $this->buildDeduplicationStoreEntry($record);
                    file_put_contents($this->deduplicationStore, $line . "\n", FILE_APPEND | LOCK_EX);
                    if (!\is_array($store)) {
                        $store = [];
                    }
                    $store[] = $line;
                }
            }
        }

        // default of null is valid as well as if no record matches duplicationLevel we just pass through
        if ($passthru === true || $passthru === null) {
            $this->handler->handleBatch($this->buffer);
        }

        $this->clear();

        if ($this->gc) {
            $this->collectLogs();
        }
    }

    /**
     * If there is a store entry older than e.g. a day, this method should set `$this->gc` to `true` to trigger garbage collection.
     * @param string[] $store The deduplication store
     */
    protected function isDuplicate(array $store, LogRecord $record): bool
    {
        $timestampValidity = $record->datetime->getTimestamp() - $this->time;
        // the handler never writes entries this far ahead, so such entries were planted and would suppress forever
        $maxTimestamp = max(time(), $record->datetime->getTimestamp()) + $this->time;
        $expectedMessage = preg_replace('{[\r\n].*}', '', $record->message);
        $yesterday = time() - 86400;

        for ($i = \count($store) - 1; $i >= 0; $i--) {
            $parts = explode(':', $store[$i], 3);

            if (\count($parts) < 3) {
                // Skip invalid/incomplete lines (e.g. partially written due to concurrent access)
                continue;
            }

            [$timestamp, $level, $message] = $parts;

            if ($level === $record->level->getName() && $message === $expectedMessage && $timestamp > $timestampValidity && $timestamp <= $maxTimestamp) {
                return true;
            }

            if ($timestamp < $yesterday) {
                $this->gc = true;
            }
        }

        return false;
    }

    /**
     * @return string The given record serialized as a single line of text
     */
    protected function buildDeduplicationStoreEntry(LogRecord $record): string
    {
        return $record->datetime->getTimestamp() . ':' . $record->level->getName() . ':' . preg_replace('{[\r\n].*}', '', $record->message);
    }

    private function isSafeDefaultStore(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }

        return !\function_exists('posix_geteuid') || !file_exists($path) || fileowner($path) === posix_geteuid();
    }

    private function collectLogs(): void
    {
        if (!file_exists($this->deduplicationStore)) {
            return;
        }

        $handle = fopen($this->deduplicationStore, 'rw+');

        if (false === $handle) {
            throw new \RuntimeException('Failed to open file for reading and writing: ' . $this->deduplicationStore);
        }

        if (false === flock($handle, LOCK_EX)) {
            fclose($handle);
            return;
        }
        $validLogs = [];

        $timestampValidity = time() - $this->time;
        $maxTimestamp = time() + $this->time;

        while (!feof($handle)) {
            $log = fgets($handle);
            if (\is_string($log) && '' !== $log && substr($log, 0, 10) >= $timestampValidity && substr($log, 0, 10) <= $maxTimestamp) {
                $validLogs[] = $log;
            }
        }

        ftruncate($handle, 0);
        rewind($handle);
        foreach ($validLogs as $log) {
            fwrite($handle, $log);
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        $this->gc = false;
    }
}
