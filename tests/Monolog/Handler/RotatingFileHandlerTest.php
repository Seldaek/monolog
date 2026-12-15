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

use InvalidArgumentException;
use Monolog\Handler\Fixtures\StreamWrapperPassthrough;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @covers Monolog\Handler\RotatingFileHandler
 */
class RotatingFileHandlerTest extends \Monolog\Test\MonologTestCase
{
    private array|null $lastError = null;

    public function setUp(): void
    {
        $dir = __DIR__.'/Fixtures';
        chmod($dir, 0777);
        if (!is_writable($dir)) {
            $this->markTestSkipped($dir.' must be writable to test the RotatingFileHandler.');
        }
        $this->lastError = null;
        set_error_handler(function ($code, $message) {
            $this->lastError = [
                'code' => $code,
                'message' => $message,
            ];

            return true;
        });
    }

    public function tearDown(): void
    {
        parent::tearDown();

        foreach (glob(__DIR__.'/Fixtures/*.rot') as $file) {
            unlink($file);
        }

        if ('testRotationWithFolderByDate' === $this->name()) {
            foreach (glob(__DIR__.'/Fixtures/[0-9]*') as $folder) {
                $this->rrmdir($folder);
            }
        }

        restore_error_handler();

        unset($this->lastError);
    }

    private function rrmdir($directory)
    {
        if (! is_dir($directory)) {
            throw new InvalidArgumentException("$directory must be a directory");
        }

        if (substr($directory, \strlen($directory) - 1, 1) !== '/') {
            $directory .= '/';
        }

        foreach (glob($directory . '*', GLOB_MARK) as $path) {
            if (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                unlink($path);
            }
        }

        return rmdir($directory);
    }

    private function assertErrorWasTriggered($code, $message)
    {
        if (empty($this->lastError)) {
            $this->fail(
                \sprintf(
                    'Failed asserting that error with code `%d` and message `%s` was triggered',
                    $code,
                    $message
                )
            );
        }
        $this->assertEquals($code, $this->lastError['code'], \sprintf('Expected an error with code %d to be triggered, got `%s` instead', $code, $this->lastError['code']));
        $this->assertEquals($message, $this->lastError['message'], \sprintf('Expected an error with message `%d` to be triggered, got `%s` instead', $message, $this->lastError['message']));
    }

    #[DataProvider('initialRotationTimezoneProvider')]
    public function testInitialRotationUsesTimezone(string $timezoneName, string $dateFormat, string $boundary): void
    {
        $timezone = new \DateTimeZone($timezoneName);
        $expectedRotation = (new \DateTimeImmutable($boundary, $timezone))->setTime(0, 0, 0);
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', dateFormat: $dateFormat, timezone: $timezone);
        $property = new \ReflectionProperty(RotatingFileHandler::class, 'nextRotation');
        $nextRotation = $property->getValue($handler);

        $this->assertSame($timezoneName, $nextRotation->getTimezone()->getName());
        $this->assertEquals($expectedRotation, $nextRotation);
        $this->assertSame(
            __DIR__.'/Fixtures/foo-'.(new \DateTimeImmutable('now', $timezone))->format($dateFormat).'.rot',
            $handler->getUrl()
        );
    }

    public static function initialRotationTimezoneProvider(): array
    {
        return [
            ['Pacific/Auckland', RotatingFileHandler::FILE_PER_DAY, 'tomorrow'],
            ['America/Los_Angeles', RotatingFileHandler::FILE_PER_DAY, 'tomorrow'],
            ['Pacific/Auckland', RotatingFileHandler::FILE_PER_MONTH, 'first day of next month'],
            ['America/Los_Angeles', RotatingFileHandler::FILE_PER_MONTH, 'first day of next month'],
            ['Pacific/Auckland', RotatingFileHandler::FILE_PER_YEAR, 'first day of January next year'],
            ['America/Los_Angeles', RotatingFileHandler::FILE_PER_YEAR, 'first day of January next year'],
            ['Pacific/Auckland', 'Ym', 'first day of next month'],
            ['America/Los_Angeles', 'y', 'first day of January next year'],
        ];
    }

    public function testHourlyRotationIsDueAtTheNextHour(): void
    {
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', dateFormat: RotatingFileHandler::FILE_PER_HOUR);
        $property = new \ReflectionProperty(RotatingFileHandler::class, 'nextRotation');

        $this->assertEquals(new \DateTimeImmutable(date('Y-m-d H:00:00', time() + 3600)), $property->getValue($handler));
    }

    #[DataProvider('otherHourlyDateFormatProvider')]
    public function testOtherHourlyFormatsRotateAtTheNextHour(string $dateFormat): void
    {
        // from 23:00 on the next hour is midnight, which the daily rotation gets right by chance
        $timezone = new \DateTimeZone(gmdate('G') === '23' ? '+01:00' : 'UTC');
        $before = new \DateTimeImmutable('now', $timezone);
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', dateFormat: $dateFormat, timezone: $timezone);
        $after = new \DateTimeImmutable('now', $timezone);

        $this->assertNextRotationIsTheNextHour($handler, $before, $after);
    }

    public function testChangingToAnHourlyFormatRotatesAtTheNextHour(): void
    {
        // from 23:00 on the next hour is midnight, which the daily rotation gets right by chance
        $timezone = new \DateTimeZone(gmdate('G') === '23' ? '+01:00' : 'UTC');
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', timezone: $timezone);

        $before = new \DateTimeImmutable('now', $timezone);
        $handler->setFilenameFormat('{filename}-{date}', RotatingFileHandler::FILE_PER_HOUR);
        $after = new \DateTimeImmutable('now', $timezone);

        $this->assertNextRotationIsTheNextHour($handler, $before, $after);
    }

    public function testHourlyFormatsWithOtherSeparatorsAllowedBySubclassesRotateAtTheNextHour(): void
    {
        $timezone = new \DateTimeZone(gmdate('G') === '23' ? '+01:00' : 'UTC');
        $before = new \DateTimeImmutable('now', $timezone);
        $handler = new class(__DIR__.'/Fixtures/foo.rot', dateFormat: 'Y-m-d H', timezone: $timezone) extends RotatingFileHandler {
            protected function setDateFormat(string $dateFormat): void
            {
                $this->dateFormat = $dateFormat;
            }
        };
        $after = new \DateTimeImmutable('now', $timezone);

        $this->assertNextRotationIsTheNextHour($handler, $before, $after);
    }

    /**
     * The hour can turn while the handler is set up, so the next hour of either side is accepted
     */
    private function assertNextRotationIsTheNextHour(RotatingFileHandler $handler, \DateTimeImmutable $before, \DateTimeImmutable $after): void
    {
        $nextRotation = (new \ReflectionProperty(RotatingFileHandler::class, 'nextRotation'))->getValue($handler);
        $nextHour = static fn (\DateTimeImmutable $now) => $now->setTime((int) $now->format('G') + 1, 0, 0);

        $this->assertContainsEquals($nextRotation, [$nextHour($before), $nextHour($after)]);
    }

    public static function otherHourlyDateFormatProvider(): array
    {
        return [
            ['YmdH'],
            ['Y-m-dH'],
            ['Y/m/dH'],
            ['y-m-d-H'],
        ];
    }

    public function testRotationCreatesNewFile()
    {
        touch(__DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 86400).'.rot');

        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot');
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord());

        $log = __DIR__.'/Fixtures/foo-'.date('Y-m-d').'.rot';
        $this->assertTrue(file_exists($log));
        $this->assertEquals('test', file_get_contents($log));
    }

    public function testRotationCountsTheNewFileTowardsMaxFiles(): void
    {
        touch($old = __DIR__.'/Fixtures/foo-2000-01-01.rot');
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 1);
        $handler->setFormatter($this->getIdentityFormatter());
        (new \ReflectionProperty(RotatingFileHandler::class, 'url'))->setValue($handler, $old);
        $handler->handle($this->getRecord(message: 'before'));

        (new \ReflectionProperty(RotatingFileHandler::class, 'nextRotation'))->setValue($handler, new \DateTimeImmutable('yesterday'));
        $handler->handle($this->getRecord(message: 'after'));

        $this->assertSame('after', file_get_contents($handler->getUrl()));
        $this->assertFileDoesNotExist($old);
    }

    #[DataProvider('rotationTests')]
    public function testRotation($createFile, $dateFormat, $timeCallback)
    {
        touch($old1 = __DIR__.'/Fixtures/foo-'.date($dateFormat, $timeCallback(-1)).'.rot');
        touch($old2 = __DIR__.'/Fixtures/foo-'.date($dateFormat, $timeCallback(-2)).'.rot');
        touch($old3 = __DIR__.'/Fixtures/foo-'.date($dateFormat, $timeCallback(-3)).'.rot');
        touch($old4 = __DIR__.'/Fixtures/foo-'.date($dateFormat, $timeCallback(-4)).'.rot');

        $log = __DIR__.'/Fixtures/foo-'.date($dateFormat).'.rot';

        if ($createFile) {
            touch($log);
        }

        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->setFilenameFormat('{filename}-{date}', $dateFormat);
        $handler->handle($this->getRecord());

        $handler->close();

        $this->assertTrue(file_exists($log));
        $this->assertTrue(file_exists($old1));
        $this->assertEquals($createFile, file_exists($old2));
        $this->assertEquals($createFile, file_exists($old3));
        $this->assertEquals($createFile, file_exists($old4));
        $this->assertEquals('test', file_get_contents($log));
    }

    public static function rotationTests()
    {
        $now = time();
        $hourCallback = function ($ago) use ($now) {
            return $now + 3600 * $ago;
        };
        $dayCallback = function ($ago) use ($now) {
            return $now + 86400 * $ago;
        };
        $monthCallback = function ($ago) {
            return gmmktime(0, 0, 0, (int) (date('n') + $ago), 1, (int) date('Y'));
        };
        $yearCallback = function ($ago) {
            return gmmktime(0, 0, 0, 1, 1, (int) (date('Y') + $ago));
        };

        return [
            'Rotation is triggered when the file of the current hour is not present'
                => [true, RotatingFileHandler::FILE_PER_HOUR, $hourCallback],
            'Rotation is not triggered when the file of the current hour is already present'
                => [false, RotatingFileHandler::FILE_PER_HOUR, $hourCallback],

            'Rotation is triggered when the file of the current day is not present'
                => [true, RotatingFileHandler::FILE_PER_DAY, $dayCallback],
            'Rotation is not triggered when the file of the current day is already present'
                => [false, RotatingFileHandler::FILE_PER_DAY, $dayCallback],

            'Rotation is triggered when the file of the current month is not present'
                => [true, RotatingFileHandler::FILE_PER_MONTH, $monthCallback],
            'Rotation is not triggered when the file of the current month is already present'
                => [false, RotatingFileHandler::FILE_PER_MONTH, $monthCallback],

            'Rotation is triggered when the file of the current year is not present'
                => [true, RotatingFileHandler::FILE_PER_YEAR, $yearCallback],
            'Rotation is not triggered when the file of the current year is already present'
                => [false, RotatingFileHandler::FILE_PER_YEAR, $yearCallback],
        ];
    }

    private function createDeep($file)
    {
        mkdir(\dirname($file), 0777, true);
        touch($file);

        return $file;
    }

    #[DataProvider('rotationWithFolderByDateTests')]
    public function testRotationWithFolderByDate($createFile, $dateFormat, $timeCallback)
    {
        $old1 = $this->createDeep(__DIR__.'/Fixtures/'.date($dateFormat, $timeCallback(-1)).'/foo.rot');
        $old2 = $this->createDeep(__DIR__.'/Fixtures/'.date($dateFormat, $timeCallback(-2)).'/foo.rot');
        $old3 = $this->createDeep(__DIR__.'/Fixtures/'.date($dateFormat, $timeCallback(-3)).'/foo.rot');
        $old4 = $this->createDeep(__DIR__.'/Fixtures/'.date($dateFormat, $timeCallback(-4)).'/foo.rot');

        $log = __DIR__.'/Fixtures/'.date($dateFormat).'/foo.rot';

        if ($createFile) {
            $this->createDeep($log);
        }

        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->setFilenameFormat('{date}/{filename}', $dateFormat);
        $handler->handle($this->getRecord());

        $handler->close();

        $this->assertTrue(file_exists($log));
        $this->assertTrue(file_exists($old1));
        $this->assertEquals($createFile, file_exists($old2));
        $this->assertEquals($createFile, file_exists($old3));
        $this->assertEquals($createFile, file_exists($old4));
        $this->assertEquals('test', file_get_contents($log));
    }

    public static function rotationWithFolderByDateTests()
    {
        $now = time();
        $hourCallback = function ($ago) use ($now) {
            return $now + 3600 * $ago;
        };
        $dayCallback = function ($ago) use ($now) {
            return $now + 86400 * $ago;
        };
        $monthCallback = function ($ago) {
            return gmmktime(0, 0, 0, (int) (date('n') + $ago), 1, (int) date('Y'));
        };
        $yearCallback = function ($ago) {
            return gmmktime(0, 0, 0, 1, 1, (int) (date('Y') + $ago));
        };

        return [
            'Rotation is triggered when the file of the current hour is not present'
                => [true, 'Y/m/d/H', $hourCallback],
            'Rotation is not triggered when the file of the current hour is already present'
                => [false, 'Y/m/d/H', $hourCallback],

            'Rotation is triggered when the file of the current day is not present'
                => [true, 'Y/m/d', $dayCallback],
            'Rotation is not triggered when the file of the current day is already present'
                => [false, 'Y/m/d', $dayCallback],

            'Rotation is triggered when the file of the current month is not present'
                => [true, 'Y/m', $monthCallback],
            'Rotation is not triggered when the file of the current month is already present'
                => [false, 'Y/m', $monthCallback],

            'Rotation is triggered when the file of the current year is not present'
                => [true, 'Y', $yearCallback],
            'Rotation is not triggered when the file of the current year is already present'
                => [false, 'Y', $yearCallback],
        ];
    }

    #[DataProvider('dateFormatProvider')]
    public function testAllowOnlyFixedDefinedDateFormats($dateFormat, $valid)
    {
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('~^Invalid date format~');
        }
        $handler->setFilenameFormat('{filename}-{date}', $dateFormat);
        $this->assertTrue(true);
    }

    public static function dateFormatProvider()
    {
        return [
            [RotatingFileHandler::FILE_PER_HOUR, true],
            [RotatingFileHandler::FILE_PER_DAY, true],
            [RotatingFileHandler::FILE_PER_MONTH, true],
            [RotatingFileHandler::FILE_PER_YEAR, true],
            ['Y/m/d', true],
            ['Y.m.d', true],
            ['Y_m_d', true],
            ['Ymd', true],
            ['Ym/d', true],
            ['Y/m', true],
            ['Ym', true],
            ['Y.m', true],
            ['Y_m', true],
            ['Y/md', true],
            ['', false],
            ['m-d-Y', false],
            ['Y-m-d-H-i', false],
            ['Y-m-d-h-i', false],
            ['Y-', false],
            ['Y-m-', false],
            ['Y--', false],
            ['m-d', false],
            ['Y-d', false],
        ];
    }

    #[DataProvider('filenameFormatProvider')]
    public function testDisallowFilenameFormatsWithoutDate($filenameFormat, $valid)
    {
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('~^Invalid filename format~');
        }

        $handler->setFilenameFormat($filenameFormat, RotatingFileHandler::FILE_PER_DAY);
    }

    public static function filenameFormatProvider()
    {
        return [
            ['{filename}', false],
            ['{filename}-{date}', true],
            ['{date}', true],
            ['foobar-{date}', true],
            ['foo-{date}-bar', true],
            ['{date}-foobar', true],
            ['{date}/{filename}', true],
            ['foobar', false],
        ];
    }

    #[DataProvider('rotationWhenSimilarFilesExistTests')]
    public function testRotationWhenSimilarFileNamesExist($dateFormat)
    {
        touch($old1 = __DIR__.'/Fixtures/foo-foo-'.date($dateFormat).'.rot');
        touch($old2 = __DIR__.'/Fixtures/foo-bar-'.date($dateFormat).'.rot');

        $log = __DIR__.'/Fixtures/foo-'.date($dateFormat).'.rot';

        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->setFilenameFormat('{filename}-{date}', $dateFormat);
        $handler->handle($this->getRecord());
        $handler->close();

        $this->assertTrue(file_exists($log));
    }

    public static function rotationWhenSimilarFilesExistTests()
    {
        return [
            'Rotation is triggered when the file of the current day is not present but similar exists'
                => [RotatingFileHandler::FILE_PER_DAY],

            'Rotation is triggered when the file of the current month is not present but similar exists'
                => [RotatingFileHandler::FILE_PER_MONTH],

            'Rotation is triggered when the file of the current year is not present but similar exists'
                => [RotatingFileHandler::FILE_PER_YEAR],
        ];
    }

    /**
     * @see https://github.com/Seldaek/monolog/issues/1784
     */
    /**
     * @see https://github.com/Seldaek/monolog/issues/1784
     */
    public function testWritesThroughAStreamWrapperWithoutASubdirectory()
    {
        $root = __DIR__.'/Fixtures/stream-wrapper-write';
        $this->assertTrue(mkdir($root, 0777, true), 'failed creating the stream wrapper root');

        StreamWrapperPassthrough::register($root);

        try {
            // maxFiles 0 skips the cleanup entirely, so this only covers the URL
            // getTimedFilename() builds: pathinfo() reduces "monolog-test://foo.rot"
            // to a bare "monolog-test:" dirname, and "monolog-test:/foo-....rot" is
            // not routed to the wrapper at all
            $handler = new RotatingFileHandler('monolog-test://foo.rot');
            $handler->setFormatter($this->getIdentityFormatter());
            $handler->handle($this->getRecord());
            $handler->close();

            $log = $root.'/foo-'.date('Y-m-d').'.rot';
            $this->assertTrue(file_exists($log), 'the log should have been written through the wrapper');
            $this->assertEquals('test', file_get_contents($log));
        } finally {
            StreamWrapperPassthrough::unregister();
            $this->rrmdir($root);
        }
    }

    public function testRotationPrunesOldFilesThroughStreamWrapper()
    {
        $root = __DIR__.'/Fixtures/stream-wrapper-root';
        $this->assertTrue(mkdir($root, 0777, true), 'failed creating the stream wrapper root');

        StreamWrapperPassthrough::register($root);

        try {
            $dateFormat = RotatingFileHandler::FILE_PER_DAY;
            $now = time();

            touch($old1 = $root.'/foo-'.date($dateFormat, $now - 86400).'.rot');
            touch($old2 = $root.'/foo-'.date($dateFormat, $now - 2 * 86400).'.rot');
            touch($old3 = $root.'/foo-'.date($dateFormat, $now - 3 * 86400).'.rot');

            $log = $root.'/foo-'.date($dateFormat).'.rot';

            $handler = new RotatingFileHandler('monolog-test://foo.rot', 2);
            $handler->setFormatter($this->getIdentityFormatter());
            $handler->handle($this->getRecord());
            $handler->close();

            // glob() cannot see files through the custom wrapper at all (this is
            // the bug from #1784); asserting on the real filesystem paths proves
            // whether RotatingFileHandler actually found and pruned the files.
            $this->assertTrue(file_exists($log), 'current log file should exist');
            $this->assertTrue(file_exists($old1), 'most recent rotated file should be kept');
            $this->assertFalse(file_exists($old2), 'older rotated file should have been pruned');
            $this->assertFalse(file_exists($old3), 'oldest rotated file should have been pruned');
        } finally {
            StreamWrapperPassthrough::unregister();
            $this->rrmdir($root);
        }
    }

    public function testRotationIgnoresUnreadableDirectories()
    {
        $unreadable = __DIR__.'/Fixtures/unreadable';
        mkdir($unreadable, 0777, true);
        touch($unreadable.'/keep.txt');
        chmod($unreadable, 0000);

        if (false !== @scandir($unreadable)) {
            chmod($unreadable, 0777);
            $this->rrmdir($unreadable);
            $this->markTestSkipped('Directory permissions are not enforced for this user.');
        }

        try {
            touch($old1 = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 86400).'.rot');
            touch($old2 = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 2 * 86400).'.rot');
            touch($old3 = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 3 * 86400).'.rot');

            $log = __DIR__.'/Fixtures/foo-'.date('Y-m-d').'.rot';

            $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
            $handler->setFormatter($this->getIdentityFormatter());
            $handler->handle($this->getRecord());
            $handler->close();

            // the unreadable sibling directory must not abort the cleanup, let alone
            // bubble an exception out of the write
            $this->assertTrue(file_exists($log));
            $this->assertTrue(file_exists($old1));
            $this->assertFalse(file_exists($old2));
            $this->assertFalse(file_exists($old3));
        } finally {
            chmod($unreadable, 0777);
            $this->rrmdir($unreadable);
        }
    }

    public function testRotationOfFilenameContainingABackslash()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('A backslash is a directory separator on Windows.');
        }

        touch($old1 = __DIR__.'/Fixtures/foo\\bar-'.date('Y-m-d', time() - 86400).'.rot');
        touch($old2 = __DIR__.'/Fixtures/foo\\bar-'.date('Y-m-d', time() - 2 * 86400).'.rot');
        touch($old3 = __DIR__.'/Fixtures/foo\\bar-'.date('Y-m-d', time() - 3 * 86400).'.rot');

        $log = __DIR__.'/Fixtures/foo\\bar-'.date('Y-m-d').'.rot';

        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo\\bar.rot', 2);
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord());
        $handler->close();

        $this->assertTrue(file_exists($log));
        $this->assertTrue(file_exists($old1));
        $this->assertFalse(file_exists($old2));
        $this->assertFalse(file_exists($old3));
    }

    public function testCleanupHonoursAGetGlobPatternOverride()
    {
        touch($archive1 = __DIR__.'/Fixtures/archive-'.date('Y-m-d', time() - 86400).'.rot');
        touch($archive2 = __DIR__.'/Fixtures/archive-'.date('Y-m-d', time() - 2 * 86400).'.rot');
        touch($archive3 = __DIR__.'/Fixtures/archive-'.date('Y-m-d', time() - 3 * 86400).'.rot');
        touch($unrelated = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 4 * 86400).'.rot');

        $handler = new class (__DIR__.'/Fixtures/foo.rot', 2) extends RotatingFileHandler {
            protected function getGlobPattern(): string
            {
                return \dirname($this->filename).'/archive-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].rot';
            }
        };
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord());
        $handler->close();

        $this->assertTrue(file_exists($archive1), 'the two newest matches of the overridden pattern are kept');
        $this->assertTrue(file_exists($archive2), 'the two newest matches of the overridden pattern are kept');
        $this->assertFalse(file_exists($archive3), 'the oldest match of the overridden pattern is pruned');
        $this->assertTrue(file_exists($unrelated), 'files the overridden pattern does not match are left alone');
    }

    public function testCleanupIgnoresMatchingNamesInSubdirectories()
    {
        $nestedDir = __DIR__.'/Fixtures/nested';
        mkdir($nestedDir, 0777, true);

        try {
            touch($nested = $nestedDir.'/foo-'.date('Y-m-d', time() - 86400).'.rot');
            touch($old1 = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 86400).'.rot');
            touch($old2 = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 2 * 86400).'.rot');
            touch($old3 = __DIR__.'/Fixtures/foo-'.date('Y-m-d', time() - 3 * 86400).'.rot');

            $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot', 2);
            $handler->setFormatter($this->getIdentityFormatter());
            $handler->handle($this->getRecord());
            $handler->close();

            $this->assertTrue(file_exists($nested), 'a flat pattern must not reach into subdirectories');
            $this->assertTrue(file_exists($old1));
            $this->assertFalse(file_exists($old2));
            $this->assertFalse(file_exists($old3));
        } finally {
            $this->rrmdir($nestedDir);
        }
    }

    #[DataProvider('pathsContainingGlobCharacters')]
    public function testRotationOfPathContainingGlobCharacters(string $filename, string $filenameFormat, string $rotatedFile, string $unrelatedFile)
    {
        $dir = __DIR__.'/Fixtures/glob-characters';
        mkdir($dir.'/logs[1]', 0777, true);
        mkdir($dir.'/logs1');

        try {
            touch($old1 = $dir.'/'.sprintf($rotatedFile, date('Y-m-d', time() - 86400)));
            touch($old2 = $dir.'/'.sprintf($rotatedFile, date('Y-m-d', time() - 2 * 86400)));
            touch($old3 = $dir.'/'.sprintf($rotatedFile, date('Y-m-d', time() - 3 * 86400)));
            touch($unrelated1 = $dir.'/'.sprintf($unrelatedFile, date('Y-m-d', time() - 4 * 86400)));
            touch($unrelated2 = $dir.'/'.sprintf($unrelatedFile, date('Y-m-d', time() - 5 * 86400)));

            $handler = new RotatingFileHandler($dir.'/'.$filename, 2, filenameFormat: $filenameFormat);
            $handler->setFormatter($this->getIdentityFormatter());
            $handler->handle($this->getRecord());
            $handler->close();

            $this->assertTrue(file_exists($dir.'/'.sprintf($rotatedFile, date('Y-m-d'))));
            $this->assertTrue(file_exists($old1));
            $this->assertFalse(file_exists($old2));
            $this->assertFalse(file_exists($old3));
            $this->assertTrue(file_exists($unrelated1), 'a bracket in the path must not match the bare character');
            $this->assertTrue(file_exists($unrelated2), 'a bracket in the path must not match the bare character');
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $path => $file) {
                $file->isDir() ? rmdir($path) : unlink($path);
            }
            rmdir($dir);
        }
    }

    public static function pathsContainingGlobCharacters()
    {
        return [
            'directory' => ['logs[1]/foo.rot', '{filename}-{date}', 'logs[1]/foo-%s.rot', 'logs1/foo-%s.rot'],
            'filename' => ['foo[1].rot', '{filename}-{date}', 'foo[1]-%s.rot', 'foo1-%s.rot'],
            'extension' => ['foo.r[1]', '{filename}-{date}', 'foo-%s.r[1]', 'foo-%s.r1'],
            'filename format' => ['foo.rot', '[1]{filename}-{date}', '[1]foo-%s.rot', '1foo-%s.rot'],
        ];
    }

    public function testReuseCurrentFile()
    {
        $log = __DIR__.'/Fixtures/foo-'.date('Y-m-d').'.rot';
        file_put_contents($log, "foo");
        $handler = new RotatingFileHandler(__DIR__.'/Fixtures/foo.rot');
        $handler->setFormatter($this->getIdentityFormatter());
        $handler->handle($this->getRecord());
        $this->assertEquals('footest', file_get_contents($log));
    }
}
