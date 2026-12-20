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

use Monolog\Utils;
use Monolog\LogRecord;

/**
 * Class FluentdFormatter
 *
 * Serializes a log message to Fluentd unix socket protocol
 *
 * Fluentd config:
 *
 * <source>
 *  type unix
 *  path /var/run/td-agent/td-agent.sock
 * </source>
 *
 * Monolog setup:
 *
 * $logger = new Monolog\Logger('fluent.tag');
 * $fluentHandler = new Monolog\Handler\SocketHandler('unix:///var/run/td-agent/td-agent.sock');
 * $fluentHandler->setFormatter(new Monolog\Formatter\FluentdFormatter());
 * $logger->pushHandler($fluentHandler);
 *
 * @author Andrius Putna <fordnox@gmail.com>
 */
class FluentdFormatter implements FormatterInterface
{
    /**
     * @var bool $levelTag should message level be a part of the fluentd tag
     */
    protected bool $levelTag = false;

    protected bool $useRfc5424Level = false;

    private ?NormalizerFormatter $normalizer = null;

    public function __construct(bool $levelTag = false)
    {
        $this->levelTag = $levelTag;
    }

    public function isUsingLevelsInTag(): bool
    {
        return $this->levelTag;
    }

    /**
     * Write the RFC 5424 severity (0-7) in `level` instead of the internal Monolog value.
     *
     * Off by default. Has no effect when the level is encoded in the tag.
     *
     * @return $this
     */
    public function useRfc5424Level(bool $use = true): self
    {
        $this->useRfc5424Level = $use;

        return $this;
    }

    public function format(LogRecord $record): string
    {
        $tag = $record->channel;
        if ($this->levelTag) {
            $tag .= '.' . $record->level->toPsrLogLevel();
        }

        $message = [
            'message' => $record->message,
            'context' => $this->normalizeThrowables($record->context),
            'extra' => $this->normalizeThrowables($record->extra),
        ];

        if (!$this->levelTag) {
            $message['level'] = $this->useRfc5424Level ? $record->level->toRFC5424Level() : $record->level->value;
            $message['level_name'] = $record->level->getName();
        }

        return Utils::jsonEncode([$tag, $record->datetime->getTimestamp(), $message]);
    }

    /**
     * Throwables have no public properties, so json_encode would write them as an empty object.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function normalizeThrowables(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if ($value instanceof \Throwable) {
                $this->normalizer ??= new NormalizerFormatter();
                $value = $this->normalizer->normalizeValue($value);
            }
        });

        return $data;
    }

    public function formatBatch(array $records): string
    {
        $message = '';
        foreach ($records as $record) {
            $message .= $this->format($record);
        }

        return $message;
    }
}
