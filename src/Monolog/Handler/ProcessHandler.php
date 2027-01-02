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
use Monolog\LogRecord;

/**
 * Stores to STDIN of any process, specified by a command.
 *
 * Usage example:
 * <pre>
 * $log = new Logger('myLogger');
 * $log->pushHandler(new ProcessHandler('/usr/bin/php /var/www/monolog/someScript.php'));
 * </pre>
 *
 * @author Kolja Zuelsdorf <koljaz@web.de>
 */
class ProcessHandler extends AbstractProcessingHandler
{
    /**
     * Holds the process to receive data on its STDIN.
     *
     * @var resource|bool|null
     */
    private $process;

    private string $command;

    private ?string $cwd;

    /**
     * @var resource[]
     */
    private array $pipes = [];

    private float $timeout;

    /**
     * STDERR output read while writing, not reported yet
     */
    private string $pendingErrors = '';

    /**
     * @var array<int, list<string>>
     */
    protected const DESCRIPTOR_SPEC = [
        0 => ['pipe', 'r'],  // STDIN is a pipe that the child will read from
        1 => ['pipe', 'w'],  // STDOUT is a pipe that the child will write to
        2 => ['pipe', 'w'],  // STDERR is a pipe to catch the any errors
    ];

    /**
     * @param  string                    $command Command for the process to start. Absolute paths are recommended,
     *                                            especially if you do not use the $cwd parameter.
     * @param  string|null               $cwd     "Current working directory" (CWD) for the process to be executed in.
     * @param  float                     $timeout The maximum timeout (in seconds) for the stream_select() function, also when writing a record.
     * @throws \InvalidArgumentException
     */
    public function __construct(string $command, int|string|Level $level = Level::Debug, bool $bubble = true, ?string $cwd = null, float $timeout = 1.0)
    {
        if ($command === '') {
            throw new \InvalidArgumentException('The command argument must be a non-empty string.');
        }
        if ($cwd === '') {
            throw new \InvalidArgumentException('The optional CWD argument must be a non-empty string or null.');
        }

        parent::__construct($level, $bubble);

        $this->command = $command;
        $this->cwd = $cwd;
        $this->timeout = $timeout;
    }

    /**
     * Writes the record down to the log of the implementing handler
     *
     * @throws \UnexpectedValueException
     */
    protected function write(LogRecord $record): void
    {
        $this->ensureProcessIsStarted();

        $this->writeProcessInput($record->formatted);

        $errors = $this->readProcessErrors();
        if ($errors !== '') {
            throw new \UnexpectedValueException(sprintf('Errors while writing to process: %s', $errors));
        }
    }

    /**
     * Makes sure that the process is actually started, and if not, starts it,
     * assigns the stream pipes, and handles startup errors, if any.
     */
    private function ensureProcessIsStarted(): void
    {
        if (\is_resource($this->process) === false) {
            $this->startProcess();

            $this->handleStartupErrors();
        }
    }

    /**
     * Starts the actual process and sets all streams to non-blocking.
     */
    private function startProcess(): void
    {
        $this->process = proc_open($this->command, static::DESCRIPTOR_SPEC, $this->pipes, $this->cwd);

        foreach ($this->pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
    }

    /**
     * Selects the STDERR stream, handles upcoming startup errors, and throws an exception, if any.
     *
     * @throws \UnexpectedValueException
     */
    private function handleStartupErrors(): void
    {
        $selected = $this->selectErrorStream();
        if (false === $selected) {
            throw new \UnexpectedValueException('Something went wrong while selecting a stream.');
        }

        $errors = $this->readProcessErrors();

        if (\is_resource($this->process) === false || $errors !== '') {
            throw new \UnexpectedValueException(
                sprintf('The process "%s" could not be opened: ' . $errors, $this->command)
            );
        }
    }

    /**
     * Selects the STDERR stream.
     *
     * @return int|bool
     */
    protected function selectErrorStream()
    {
        $empty = [];
        $errorPipes = [$this->pipes[2]];

        $seconds = (int) $this->timeout;
        return stream_select($errorPipes, $empty, $empty, $seconds, (int) (($this->timeout - $seconds) * 1000000));
    }

    /**
     * Reads the errors of the process, if there are any.
     *
     * @codeCoverageIgnore
     * @return string Empty string if there are no errors.
     */
    protected function readProcessErrors(): string
    {
        $errors = $this->pendingErrors . stream_get_contents($this->pipes[2]);
        $this->pendingErrors = '';

        return $errors;
    }

    /**
     * Writes to the input stream of the opened process.
     *
     * @throws \UnexpectedValueException if the process stops accepting input for longer than the timeout
     */
    protected function writeProcessInput(string $string): void
    {
        $length = \strlen($string);
        $written = 0;
        $lastProgress = microtime(true);
        $seconds = (int) $this->timeout;
        $microseconds = (int) (($this->timeout - $seconds) * 1000000);

        while ($written < $length) {
            $read = array_filter([$this->pipes[1], $this->pipes[2]], static fn ($pipe) => !feof($pipe));
            $write = [$this->pipes[0]];
            $except = [];
            if (false === @stream_select($read, $write, $except, $seconds, $microseconds)) {
                // a signal interrupts stream_select(), try again until the timeout is reached
                if (microtime(true) - $lastProgress < $this->timeout) {
                    continue;
                }
                throw new \UnexpectedValueException('Something went wrong while selecting a stream.');
            }

            // the process stops reading its STDIN once its output pipes are full
            $this->drainOutput();

            $result = \count($write) > 0 ? fwrite($this->pipes[0], substr($string, $written)) : 0;
            if (false === $result) {
                break;
            }

            if ($result > 0) {
                $written += $result;
                $lastProgress = microtime(true);
            } elseif (microtime(true) - $lastProgress >= $this->timeout) {
                throw new \UnexpectedValueException(\sprintf('Timed out writing to process "%s", wrote %d of %d bytes', $this->command, $written, $length));
            }
        }
    }

    /**
     * Discards what the process wrote to STDOUT and keeps what it wrote to STDERR
     */
    private function drainOutput(): void
    {
        // a bounded read, so that a process writing endlessly cannot keep us here
        fread($this->pipes[1], 65536);
        $this->pendingErrors .= stream_get_contents($this->pipes[2]);
    }

    /**
     * @inheritDoc
     */
    public function close(): void
    {
        if (\is_resource($this->process)) {
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->process);
            $this->process = null;
            $this->pendingErrors = '';
        }
    }
}
