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

/**
 * @covers Monolog\Handler\SamplingHandler::handle
 */
class SamplingHandlerTest extends \Monolog\Test\MonologTestCase
{
    /**
     * @covers Monolog\Handler\SamplingHandler::close
     */
    public function testCloseClosesTheNestedHandler()
    {
        $test = new TestHandler();
        $handler = new SamplingHandler(new BufferHandler($test), 1);
        $handler->handle($this->getRecord(Level::Info));
        $this->assertFalse($test->hasInfoRecords());

        $handler->close();

        $this->assertTrue($test->hasInfoRecords());
    }

    /**
     * @covers Monolog\Handler\SamplingHandler::close
     */
    public function testCloseDoesNotCreateTheNestedHandlerFromAFactory()
    {
        $created = 0;
        $handler = new SamplingHandler(function () use (&$created) {
            $created++;

            return new TestHandler();
        }, 1);

        $handler->close();

        $this->assertSame(0, $created);
    }

    public function testHandle()
    {
        $testHandler = new TestHandler();
        $handler = new SamplingHandler($testHandler, 2);
        for ($i = 0; $i < 10000; $i++) {
            $handler->handle($this->getRecord());
        }
        $count = \count($testHandler->getRecords());
        // $count should be half of 10k, so between 4k and 6k
        $this->assertLessThan(6000, $count);
        $this->assertGreaterThan(4000, $count);
    }
}
