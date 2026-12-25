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
 * Serializes a log message according to RFC 5424
 *
 * @author Dalibor Karlović <dalibor.karlovic@sigwin.hr>
 * @author Renat Gabdullin <renatobyj@gmail.com>
 */
class SyslogFormatter extends LineFormatter
{
    private const SYSLOG_FACILITY_USER = 1;
    private const FORMAT = "<%priority%>1 %datetime% %hostname% %app-name% %procid% %channel% %structured-data% %level_name%: %message% %context% %extra%\n";
    private const NILVALUE = '-';

    private string $hostname;
    private int $procid;

    public function __construct(private string $applicationName = self::NILVALUE)
    {
        // a raw line break would let a message start what line-based consumers read as a second record
        parent::__construct(self::FORMAT, 'Y-m-d\TH:i:s.uP', false, true);
        $this->hostname = (string) gethostname();
        $this->procid = (int) getmypid();
    }

    /**
     * @inheritDoc
     */
    protected function normalizeRecord(LogRecord $record): array
    {
        $normalized = parent::normalizeRecord($record);
        $normalized['app-name'] = $this->applicationName;
        $normalized['hostname'] = $this->hostname;
        $normalized['procid'] = $this->procid;
        $normalized['priority'] = self::calculatePriority($record->level);
        $normalized['structured-data'] = self::NILVALUE;

        return $normalized;
    }

    private static function calculatePriority(Level $level): int
    {
        return (self::SYSLOG_FACILITY_USER * 8) + $level->toRFC5424Level();
    }
}
