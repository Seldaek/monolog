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

class FluentdFormatterTest extends MonologTestCase
{
    /**
     * @covers Monolog\Formatter\FluentdFormatter::__construct
     * @covers Monolog\Formatter\FluentdFormatter::isUsingLevelsInTag
     */
    public function testConstruct()
    {
        $formatter = new FluentdFormatter();
        $this->assertEquals(false, $formatter->isUsingLevelsInTag());
        $formatter = new FluentdFormatter(false);
        $this->assertEquals(false, $formatter->isUsingLevelsInTag());
        $formatter = new FluentdFormatter(true);
        $this->assertEquals(true, $formatter->isUsingLevelsInTag());
    }

    /**
     * @covers Monolog\Formatter\FluentdFormatter::format
     */
    public function testFormat()
    {
        $record = $this->getRecord(Level::Warning, datetime: new \DateTimeImmutable("@0"));

        $formatter = new FluentdFormatter();
        $this->assertEquals(
            '["test",0,{"message":"test","context":[],"extra":[],"level":300,"level_name":"WARNING"}]',
            $formatter->format($record)
        );
    }

    public function testFormatUsesRfc5424LevelWhenOptedIn()
    {
        $record = $this->getRecord(Level::Warning, datetime: new \DateTimeImmutable("@0"));

        $formatter = new FluentdFormatter();
        $formatter->useRfc5424Level();
        $this->assertEquals(
            '["test",0,{"message":"test","context":[],"extra":[],"level":4,"level_name":"WARNING"}]',
            $formatter->format($record)
        );
    }

    /**
     * @covers Monolog\Formatter\FluentdFormatter::format
     */
    public function testFormatWithTag()
    {
        $record = $this->getRecord(Level::Error, datetime: new \DateTimeImmutable("@0"));

        $formatter = new FluentdFormatter(true);
        $this->assertEquals(
            '["test.error",0,{"message":"test","context":[],"extra":[]}]',
            $formatter->format($record)
        );
    }

    public function testFormatKeepsExceptionDetailsInContextAndExtra()
    {
        $record = $this->getRecord(
            Level::Error,
            context: ['exception' => new \RuntimeException('bad thing', 7)],
            extra: ['e' => new \LogicException('x')],
            datetime: new \DateTimeImmutable("@0")
        );

        $formatter = new FluentdFormatter();
        $decoded = json_decode($formatter->format($record), true);

        $this->assertSame('RuntimeException', $decoded[2]['context']['exception']['class']);
        $this->assertSame('bad thing', $decoded[2]['context']['exception']['message']);
        $this->assertSame(7, $decoded[2]['context']['exception']['code']);
        $this->assertSame('LogicException', $decoded[2]['extra']['e']['class']);
    }
}
