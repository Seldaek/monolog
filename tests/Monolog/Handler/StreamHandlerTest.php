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
use PHPUnit\Framework\Attributes\DataProvider;

class StreamHandlerTest extends \Monolog\Test\MonologTestCase
{
    public function tearDown(): void
    {
        parent::tearDown();

        @unlink(__DIR__.'/test.log');
    }

    /**
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testFailedDirCreationAfterInodeChangeResetsRetry()
    {
        $parent = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monolog_inode_mkdir_' . getmypid();
        $dir = $parent . DIRECTORY_SEPARATOR . 'logs';
        $file = $dir . DIRECTORY_SEPARATOR . 'test.log';
        mkdir($dir, 0777, true);

        try {
            $handler = new StreamHandler($file);
            $handler->handle($this->getRecord());

            // remove the log directory and make it impossible to recreate
            unlink($file);
            rmdir($dir);
            chmod($parent, 0555);
            if (is_writable($parent)) {
                $this->markTestSkipped('Cannot make the parent directory read-only');
            }

            try {
                $handler->handle($this->getRecord());
                $this->fail('Expected the failed directory creation to throw');
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('could not be created', $e->getMessage());
            }
            $this->assertFalse((new \ReflectionProperty(StreamHandler::class, 'retrying'))->getValue($handler));
        } finally {
            @chmod($parent, 0777);
            @unlink($file);
            @rmdir($dir);
            @rmdir($parent);
        }
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWrite()
    {
        $handle = fopen('php://memory', 'a+');
        $handler = new StreamHandler($handle);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord(Level::Warning, 'test'));
        $handler->handle($this->getRecord(Level::Warning, 'test2'));
        $handler->handle($this->getRecord(Level::Warning, 'test3'));
        fseek($handle, 0);
        $this->assertEquals('testtest2test3', fread($handle, 100));
    }

    /**
     * @covers Monolog\Handler\StreamHandler::close
     */
    public function testCloseKeepsExternalHandlersOpen()
    {
        $handle = fopen('php://memory', 'a+');
        $handler = new StreamHandler($handle);
        $this->assertTrue(\is_resource($handle));
        $handler->close();
        $this->assertTrue(\is_resource($handle));
    }

    /**
     * @covers Monolog\Handler\StreamHandler::close
     */
    public function testClose()
    {
        $handler = new StreamHandler('php://memory');
        $handler->handle($this->getRecord(Level::Warning, 'test'));
        $stream = $handler->getStream();

        $this->assertTrue(\is_resource($stream));
        $handler->close();
        $this->assertFalse(\is_resource($stream));
    }

    /**
     * @covers Monolog\Handler\StreamHandler::close
     * @covers Monolog\Handler\Handler::__serialize
     */
    public function testSerialization()
    {
        $handler = new StreamHandler('php://memory');
        $handler->handle($this->getRecord(Level::Warning, 'testfoo'));
        $stream = $handler->getStream();

        $this->assertTrue(\is_resource($stream));
        fseek($stream, 0);
        $this->assertStringContainsString('testfoo', stream_get_contents($stream));
        $serialized = serialize($handler);
        $this->assertFalse(\is_resource($stream));

        $handler = unserialize($serialized);
        $handler->handle($this->getRecord(Level::Warning, 'testbar'));
        $stream = $handler->getStream();

        $this->assertTrue(\is_resource($stream));
        fseek($stream, 0);
        $contents = stream_get_contents($stream);
        $this->assertStringNotContainsString('testfoo', $contents);
        $this->assertStringContainsString('testbar', $contents);
    }

    /**
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteCreatesTheStreamResource()
    {
        $handler = new StreamHandler('php://memory');
        $handler->handle($this->getRecord());
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteLocking()
    {
        $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monolog_locked_log';
        $handler = new StreamHandler($temp, Level::Debug, true, null, true);
        $handler->handle($this->getRecord());
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteMissingResource()
    {
        $this->expectException(\LogicException::class);

        $handler = new StreamHandler(null);
        $handler->handle($this->getRecord());
    }

    public static function invalidArgumentProvider()
    {
        return [
            [1],
            [[]],
            [['bogus://url']],
        ];
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     */
    #[DataProvider('invalidArgumentProvider')]
    public function testWriteInvalidArgument($invalidArgument)
    {
        $this->expectException(\InvalidArgumentException::class);

        $handler = new StreamHandler($invalidArgument);
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteInvalidResource()
    {
        $this->expectException(\UnexpectedValueException::class);
        $php7xMessage = <<<STRING
The stream or file "bogus://url" could not be opened in append mode: failed to open stream: No such file or directory
The exception occurred while attempting to log: test
Context: {"foo":"bar"}
Extra: [1,2,3]
STRING;

        $php8xMessage = <<<STRING
The stream or file "bogus://url" could not be opened in append mode: Failed to open stream: No such file or directory
The exception occurred while attempting to log: test
Context: {"foo":"bar"}
Extra: [1,2,3]
STRING;

        $phpVersionString = phpversion();
        $phpVersionComponents = explode('.', $phpVersionString);
        $majorVersion = (int) $phpVersionComponents[0];

        $this->expectExceptionMessage(($majorVersion >= 8) ? $php8xMessage : $php7xMessage);

        $handler = new StreamHandler('bogus://url');
        $record = $this->getRecord(
            context: ['foo' => 'bar'],
            extra: [1, 2, 3],
        );
        $handler->handle($record);
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteNonExistingResource()
    {
        $this->expectException(\UnexpectedValueException::class);

        $handler = new StreamHandler('ftp://foo/bar/baz/'.rand(0, 10000));
        $handler->handle($this->getRecord());
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteNonExistingPath()
    {
        $handler = new StreamHandler(sys_get_temp_dir().'/bar/'.rand(0, 10000).DIRECTORY_SEPARATOR.rand(0, 10000));
        $handler->handle($this->getRecord());
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteNonExistingFileResource()
    {
        $handler = new StreamHandler('file://'.sys_get_temp_dir().'/bar/'.rand(0, 10000).DIRECTORY_SEPARATOR.rand(0, 10000));
        $handler->handle($this->getRecord());
    }

    /**
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteErrorDuringWriteRetriesWithClose()
    {
        $handler = $this->getMockBuilder(StreamHandler::class)
            ->onlyMethods(['streamWrite'])
            ->setConstructorArgs(['file://'.sys_get_temp_dir().'/bar/'.rand(0, 10000).DIRECTORY_SEPARATOR.rand(0, 10000)])
            ->getMock();

        $refs = [];
        $handler->expects($this->exactly(2))
            ->method('streamWrite')
            ->willReturnCallback(function ($stream) use (&$refs) {
                $refs[] = $stream;
                if (\count($refs) === 2) {
                    self::assertNotSame($stream, $refs[0]);
                }
                if (\count($refs) === 1) {
                    trigger_error('fwrite(): Write of 378 bytes failed with errno=32 Broken pipe', E_USER_ERROR);
                }
            });

        $handler->handle($this->getRecord());
        if (method_exists($this, 'assertIsClosedResource')) {
            self::assertIsClosedResource($refs[0]);
            self::assertIsResource($refs[1]);
        }
    }

    /**
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testWriteErrorDuringWriteRetriesButThrowsIfStillFails()
    {
        $handler = $this->getMockBuilder(StreamHandler::class)
            ->onlyMethods(['streamWrite'])
            ->setConstructorArgs(['file://'.sys_get_temp_dir().'/bar/'.rand(0, 10000).DIRECTORY_SEPARATOR.rand(0, 10000)])
            ->getMock();

        $refs = [];
        $handler->expects($this->exactly(2))
            ->method('streamWrite')
            ->willReturnCallback(function ($stream) use (&$refs) {
                $refs[] = $stream;
                if (\count($refs) === 2) {
                    self::assertNotSame($stream, $refs[0]);
                }
                trigger_error('fwrite(): Write of 378 bytes failed with errno=32 Broken pipe', E_USER_ERROR);
            });

        self::expectException(\UnexpectedValueException::class);
        self::expectExceptionMessage('Writing to the log file failed: Write of 378 bytes failed with errno=32 Broken pipe
The exception occurred while attempting to log: test');
        $handler->handle($this->getRecord());
    }

    /**
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testFailedWriteReleasesLockAndResetsRetry()
    {
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monolog_failed_write_lock_' . getmypid();
        file_put_contents($file, "existing\n");

        try {
            // a read-only handle makes every fwrite() fail
            $handler = new class ($file, Level::Debug, true, null, true, 'r') extends StreamHandler {
                public int $writes = 0;

                protected function streamWrite($stream, \Monolog\LogRecord $record): void
                {
                    $this->writes++;
                    parent::streamWrite($stream, $record);
                }
            };
            try {
                $handler->handle($this->getRecord());
                $this->fail('Expected the failed write to throw');
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('Writing to the log file failed', $e->getMessage());
            }
            // the first attempt and one retry on a reopened stream
            $this->assertSame(2, $handler->writes);

            // the exception must not leave the file locked for other writers
            $other = fopen($file, 'r');
            $this->assertTrue(flock($other, LOCK_EX | LOCK_NB), 'The log file is still locked after the write failed');
            flock($other, LOCK_UN);
            fclose($other);

            // the next failure must get its own reopen-and-retry attempt
            try {
                $handler->handle($this->getRecord());
                $this->fail('Expected the failed write to throw');
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('Writing to the log file failed', $e->getMessage());
            }
            $this->assertSame(4, $handler->writes);
            $this->assertFalse((new \ReflectionProperty(StreamHandler::class, 'retrying'))->getValue($handler));
        } finally {
            @unlink($file);
        }
    }

    /**
     * @covers Monolog\Handler\StreamHandler::write
     */
    public function testFailedReopenAfterInodeChangeResetsRetry()
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monolog_inode_reopen_' . getmypid();
        $file = $dir . DIRECTORY_SEPARATOR . 'test.log';
        mkdir($dir);

        try {
            $handler = new StreamHandler($file);
            $handler->handle($this->getRecord());

            // replace the log file by a directory so that the reopen fails
            unlink($file);
            mkdir($file);

            try {
                $handler->handle($this->getRecord());
                $this->fail('Expected the failed reopen to throw');
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('could not be opened', $e->getMessage());
            }
            $this->assertFalse((new \ReflectionProperty(StreamHandler::class, 'retrying'))->getValue($handler));
        } finally {
            @rmdir($file);
            @unlink($file);
            @rmdir($dir);
        }
    }

    /**
     * @covers Monolog\Handler\StreamHandler::__construct
     * @covers Monolog\Handler\StreamHandler::write
     */
    #[DataProvider('provideNonExistingAndNotCreatablePath')]
    public function testWriteNonExistingAndNotCreatablePath($nonExistingAndNotCreatablePath)
    {
        if (\defined('PHP_WINDOWS_VERSION_BUILD')) {
            $this->markTestSkipped('Permissions checks can not run on windows');
        }

        $handler = null;

        try {
            $handler = new StreamHandler($nonExistingAndNotCreatablePath);
        } catch (\Exception $fail) {
            $this->fail(
                'A non-existing and not creatable path should throw an Exception earliest on first write.
                 Not during instantiation.'
            );
        }

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('There is no existing directory at');

        $handler->handle($this->getRecord());
    }

    public static function provideNonExistingAndNotCreatablePath()
    {
        return [
            '/foo/bar/…' => [
                '/foo/bar/'.rand(0, 10000).DIRECTORY_SEPARATOR.rand(0, 10000),
            ],
            'file:///foo/bar/…' => [
                'file:///foo/bar/'.rand(0, 10000).DIRECTORY_SEPARATOR.rand(0, 10000),
            ],
        ];
    }

    public static function provideMemoryValues()
    {
        return [
            ['1M', (int) (1024*1024/10)],
            ['10M', (int) (1024*1024)],
            ['1024M', (int) (1024*1024*1024/10)],
            ['1G', (int) (1024*1024*1024/10)],
            ['2000M', (int) (2000*1024*1024/10)],
            ['2050M', (int) (2050*1024*1024/10)],
            ['2048M', (int) (2048*1024*1024/10)],
            ['3G', (int) (3*1024*1024*1024/10)],
            ['2560M', (int) (2560*1024*1024/10)],
        ];
    }

    #[DataProvider('provideMemoryValues')]
    public function testPreventOOMError($phpMemory, $expectedChunkSize): void
    {
        $previousValue = @ini_set('memory_limit', $phpMemory);

        if ($previousValue === false) {
            $this->markTestSkipped('We could not set a memory limit that would trigger the error.');
        }

        try {
            $stream = tmpfile();

            if ($stream === false) {
                $this->markTestSkipped('We could not create a temp file to be use as a stream.');
            }

            $handler = new StreamHandler($stream);
            stream_get_contents($stream, 1024);

            $this->assertEquals($expectedChunkSize, $handler->getStreamChunkSize());
        } finally {
            ini_set('memory_limit', $previousValue);
        }
    }

    public function testSimpleOOMPrevention(): void
    {
        $previousValue = ini_set('memory_limit', '2048M');

        if ($previousValue === false) {
            $this->markTestSkipped('We could not set a memory limit that would trigger the error.');
        }

        try {
            $stream = tmpfile();
            new StreamHandler($stream);
            stream_get_contents($stream);
            $this->assertTrue(true);
        } finally {
            ini_set('memory_limit', $previousValue);
        }
    }

    public function testReopensFileIfInodeChanges()
    {
        $filename = __DIR__ . '/test.log';
        $handler = new StreamHandler($filename);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord(Level::Warning, 'test1'));
        @unlink($filename);
        $handler->handle($this->getRecord(Level::Warning, 'test2'));
        $data = @file_get_contents($filename);
        $this->assertEquals('test2', $data);
    }

    public function testNonBlockingStreamDoesNotTruncateWrites(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Requires the pcntl extension and stream_socket_pair()');
        }

        $sockets = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            $this->markTestSkipped('Could not create a socket pair');
        }
        [$writeEnd, $readEnd] = $sockets;
        // a non-blocking stream is where fwrite() performs partial writes, the bug this guards against, see https://github.com/Seldaek/monolog/issues/2011
        stream_set_blocking($writeEnd, false);

        // larger than the OS socket buffer so a single fwrite() cannot write it all at once
        $message = str_repeat('1234567890', 100000);

        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('Could not fork a child process');
        }

        if ($pid === 0) {
            // child: drain the read end completely, then exit 0 only if the full message arrived intact
            fclose($writeEnd);
            $received = '';
            while (!feof($readEnd)) {
                $chunk = fread($readEnd, 8192);
                if ($chunk === false) {
                    break;
                }
                $received .= $chunk;
            }
            exit($received === $message ? 0 : 1);
        }

        // parent: write the whole message through the handler over the non-blocking stream
        fclose($readEnd);
        $handler = new StreamHandler($writeEnd);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord(Level::Info, $message));
        fclose($writeEnd); // signal EOF so the child's drain loop terminates

        pcntl_waitpid($pid, $status);

        $this->assertTrue(pcntl_wifexited($status), 'Child reader process did not exit cleanly');
        $this->assertSame(0, pcntl_wexitstatus($status), 'The non-blocking stream truncated the written record');
    }
}
