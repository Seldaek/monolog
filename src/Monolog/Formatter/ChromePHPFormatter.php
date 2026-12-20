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

/**
 * Formats a log message according to the ChromePHP array format
 *
 * @author Christophe Coevoet <stof@notk.org>
 */
class ChromePHPFormatter implements FormatterInterface
{
    private ?NormalizerFormatter $normalizer = null;

    /**
     * Translates Monolog log levels to Wildfire levels.
     *
     * @return 'log'|'info'|'warn'|'error'
     */
    private function toWildfireLevel(Level $level): string
    {
        return match ($level) {
            Level::Debug     => 'log',
            Level::Info      => 'info',
            Level::Notice    => 'info',
            Level::Warning   => 'warn',
            Level::Error     => 'error',
            Level::Critical  => 'error',
            Level::Alert     => 'error',
            Level::Emergency => 'error',
        };
    }

    /**
     * @inheritDoc
     */
    public function format(LogRecord $record)
    {
        // Retrieve the line and file if set and remove them from the formatted extra
        $extra = $record->extra;
        $backtrace = 'unknown';
        if (isset($extra['file'], $extra['line'])) {
            $backtrace = $extra['file'].' : '.$extra['line'];
            unset($extra['file'], $extra['line']);
        }

        // the handler json_encodes the result, which turns exceptions and other objects without public properties into {}
        // traces are left out as the handler gives up on a request once its headers pass 3 KB
        $this->normalizer ??= (new NormalizerFormatter())->setMaxTraceLength(0);

        $message = ['message' => $record->message];
        if (\count($record->context) > 0) {
            $message['context'] = $this->normalizer->normalizeValue($record->context);
        }
        if (\count($extra) > 0) {
            $message['extra'] = $this->normalizer->normalizeValue($extra);
        }
        if (\count($message) === 1) {
            $message = reset($message);
        }

        return [
            $record->channel,
            $message,
            $backtrace,
            $this->toWildfireLevel($record->level),
        ];
    }

    /**
     * @inheritDoc
     */
    public function formatBatch(array $records)
    {
        $formatted = [];

        foreach ($records as $record) {
            $formatted[] = $this->format($record);
        }

        return $formatted;
    }
}
