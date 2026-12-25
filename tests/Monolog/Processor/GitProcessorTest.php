<?php declare(strict_types=1);

/*
 * This file is part of the Monolog package.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Monolog\Processor;

use Monolog\Level;

class GitProcessorTest extends \Monolog\Test\MonologTestCase
{
    /**
     * @covers Monolog\Processor\GitProcessor::__invoke
     */
    public function testProcessor()
    {
        $processor = new GitProcessor();
        $record = $processor($this->getRecord());

        $this->assertArrayHasKey('git', $record->extra);
        $this->assertTrue(!\is_array($record->extra['git']['branch']));
    }

    /**
     * @covers Monolog\Processor\GitProcessor::__invoke
     */
    public function testProcessorWithLevel()
    {
        $processor = new GitProcessor(Level::Error);
        $record = $processor($this->getRecord());

        $this->assertArrayNotHasKey('git', $record->extra);
    }

    /**
     * @covers Monolog\Processor\GitProcessor::__invoke
     */
    public function testProcessorWithSha256Repository()
    {
        $oldCwd = getcwd();
        $testDir = sys_get_temp_dir().'/monolog-processor-git-sha256-test-'.uniqid();
        mkdir($testDir);
        chdir($testDir);
        $cache = new \ReflectionProperty(GitProcessor::class, 'cache');
        $cache->setValue(null, null);

        try {
            exec('git init --quiet --object-format=sha256 --initial-branch=main 2>&1', $output, $result);
            if ($result !== 0) {
                $this->markTestSkipped('git does not support SHA-256 repositories');
            }
            exec('git -c user.name=foo -c user.email=foo@example.com -c commit.gpgsign=false commit --quiet --allow-empty -m "initial commit" 2>&1', $output, $result);
            $this->assertSame(0, $result, implode("\n", $output));
            $commit = trim((string) shell_exec('git rev-parse HEAD'));
            $this->assertSame(64, \strlen($commit));

            $processor = new GitProcessor();
            $record = $processor($this->getRecord());

            $this->assertSame(['branch' => 'main', 'commit' => $commit], $record->extra['git']);
        } finally {
            $cache->setValue(null, null);
            chdir($oldCwd);
            $this->removeDirectory($testDir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }
}
