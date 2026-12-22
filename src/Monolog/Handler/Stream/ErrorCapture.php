<?php declare(strict_types=1);

/*
 * This file is part of the Monolog package.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Monolog\Handler\Stream;

/**
 * Captures warnings from a single stream operation.
 *
 * @internal
 */
final class ErrorCapture
{
    public string|null $message = null;
    /** @var callable|null */
    private $previous;

    /**
     * @template T
     * @param  \Closure(): T $operation
     * @return T
     */
    public function run(\Closure $operation): mixed
    {
        $previous = set_error_handler($this);
        // Avoid walking the same backtrace again for each suspended write.
        $this->previous = $previous instanceof self ? $previous->previous : $previous;

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    public function __invoke(int $code, string $message, string $file, int $line): bool
    {
        // PHP shares the handler stack across fibers. Find the write that warned
        // without following the backtrace into the fiber's caller.
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === \Fiber::class) {
                break;
            }
            if (($frame['object'] ?? null) instanceof self && $frame['function'] === 'run') {
                $frame['object']->message = preg_replace('{^(fopen|mkdir|fwrite)\(.*?\): }', '', $message);

                return true;
            }
        }

        return \is_callable($this->previous) && ($this->previous)($code, $message, $file, $line) !== false;
    }
}
