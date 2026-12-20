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

/**
 * @covers Monolog\Handler\SamplingHandler::handle
 */
class SamplingHandlerTest extends \Monolog\Test\MonologTestCase
{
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

    /**
     * @covers Monolog\Handler\SamplingHandler::reset
     */
    public function testResetResetsTheNestedHandler()
    {
        $test = new TestHandler();
        $handler = new SamplingHandler($test, 1);

        $handler->handle($this->getRecord());
        $this->assertCount(1, $test->getRecords());

        $handler->reset();

        $this->assertSame([], $test->getRecords());
    }

    /**
     * @covers Monolog\Handler\SamplingHandler::reset
     */
    public function testResetResetsProcessors()
    {
        $processor = new class implements \Monolog\ResettableInterface {
            public int $resets = 0;

            public function __invoke(\Monolog\LogRecord $record): \Monolog\LogRecord
            {
                return $record;
            }

            public function reset(): void
            {
                $this->resets++;
            }
        };
        $handler = new SamplingHandler(new TestHandler(), 1);
        $handler->pushProcessor($processor);

        $handler->reset();

        $this->assertSame(1, $processor->resets);
    }

    /**
     * @covers Monolog\Handler\SamplingHandler::reset
     */
    public function testResetDoesNotCreateTheNestedHandlerFromAFactory()
    {
        $created = 0;
        $handler = new SamplingHandler(function () use (&$created) {
            $created++;

            return new TestHandler();
        }, 1);

        $handler->reset();

        $this->assertSame(0, $created);
    }
}
