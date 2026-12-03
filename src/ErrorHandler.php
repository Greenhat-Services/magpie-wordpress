<?php

namespace Magpie\WordPress;

use ErrorException;
use Throwable;

/**
 * Catches what PHP reports outside of try/catch: uncaught exceptions, fatal errors, and warnings and notices
 * up to the configured level. Whatever handled these before (WordPress's "critical error" page, another plugin's
 * handler, the PHP log) still runs afterwards.
 */
final class ErrorHandler
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;

    /** Repeats of one error line are sent once per request, and no more than this many distinct lines. */
    private const MAX_ERRORS_PER_REQUEST = 10;

    private const NAMES = [
        E_ERROR => 'Fatal error', E_PARSE => 'Parse error', E_CORE_ERROR => 'Core error', E_COMPILE_ERROR => 'Compile error',
        E_WARNING => 'Warning', E_CORE_WARNING => 'Core warning', E_COMPILE_WARNING => 'Compile warning', E_USER_WARNING => 'User warning',
        E_USER_ERROR => 'User error', E_RECOVERABLE_ERROR => 'Recoverable error',
        E_NOTICE => 'Notice', E_USER_NOTICE => 'User notice', E_DEPRECATED => 'Deprecated', E_USER_DEPRECATED => 'User deprecated',
        2048 => 'Strict standards',
    ];

    /** @var Client */
    private $client;

    /** @var int The E_* levels reported as events, besides fatals. */
    private $mask;

    /** @var callable|null */
    private $previousErrorHandler;

    /** @var callable|null */
    private $previousExceptionHandler;

    /** @var array<string, true> */
    private $seen = [];

    /** @var bool */
    private $fatalReported = false;

    /** @var bool */
    private $handling = false;

    /** @var string|null Freed at shutdown so an out-of-memory error can still be reported. */
    private $reserved;

    /** @var callable|null */
    private $onShutdown;

    private function __construct(Client $client, int $mask)
    {
        $this->client = $client;
        $this->mask = $mask;
    }

    /** The E_* mask for a capture level: `fatal`, `warnings` or `all`. */
    public static function maskFor(string $level): int
    {
        switch ($level) {
            case 'fatal':
                return 0;
            case 'all':
                return E_ALL;
            default:
                return E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR;
        }
    }

    /** @param  callable|null  $onShutdown  Runs after every other shutdown function, to deliver what was captured. */
    public static function register(Client $client, int $mask, ?callable $onShutdown = null): self
    {
        $handler = new self($client, $mask);
        $handler->onShutdown = $onShutdown;
        $handler->reserved = str_repeat('x', 32768);

        $handler->previousErrorHandler = set_error_handler([$handler, 'handleError']);
        $handler->previousExceptionHandler = set_exception_handler([$handler, 'handleException']);
        register_shutdown_function([$handler, 'handleShutdown']);

        return $handler;
    }

    /**
     * @param  int  $severity
     * @param  string  $message
     * @param  string  $file
     * @param  int  $line
     * @return bool
     */
    public function handleError($severity, $message, $file = '', $line = 0)
    {
        // error_reporting() is lowered while an @-suppressed expression runs.
        if (($severity & $this->mask) && (error_reporting() & $severity) && ! $this->handling) {
            $this->handling = true;

            try {
                $key = $severity.'|'.$file.'|'.$line;

                if (! isset($this->seen[$key]) && count($this->seen) < self::MAX_ERRORS_PER_REQUEST) {
                    $this->seen[$key] = true;
                    $error = new ErrorException((string) $message, 0, (int) $severity, (string) $file, (int) $line);

                    // The trace starts with this handler, then trigger_error() itself when the error was raised by hand.
                    $raiser = $error->getTrace()[1] ?? [];
                    $skip = ! isset($raiser['class']) && in_array($raiser['function'] ?? '', ['trigger_error', 'user_error'], true) ? 2 : 1;

                    $this->client->captureError($error, self::NAMES[$severity] ?? 'Error', self::levelFor((int) $severity), true, $skip);
                }
            } catch (Throwable $e) {
                // Monitoring must never break the site.
            }

            $this->handling = false;
        }

        if ($this->previousErrorHandler !== null) {
            return (bool) call_user_func_array($this->previousErrorHandler, func_get_args());
        }

        // False hands the error on to PHP, so it is still logged and displayed as configured.
        return false;
    }

    /** @param  Throwable  $exception */
    public function handleException($exception): void
    {
        try {
            $this->client->captureException($exception, ['handled' => false, 'level' => 'fatal', 'mechanism' => 'uncaught']);
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }

        // PHP turns the rethrown exception into the fatal error it would have been. It was reported above.
        $this->fatalReported = true;

        if ($this->previousExceptionHandler !== null) {
            call_user_func($this->previousExceptionHandler, $exception);

            return;
        }

        restore_exception_handler();

        throw $exception;
    }

    public function handleShutdown(): void
    {
        $this->reserved = null;

        try {
            $error = error_get_last();

            if (is_array($error) && ($error['type'] & self::FATAL) && ! $this->fatalReported) {
                $this->fatalReported = true;
                $this->raiseMemoryLimit((string) $error['message']);

                $this->client->captureError(
                    new ErrorException(self::firstLine((string) $error['message']), 0, (int) $error['type'], (string) $error['file'], (int) $error['line']),
                    self::NAMES[$error['type']] ?? 'Fatal error',
                    'fatal',
                    false,
                    // The ErrorException is built here, so its whole trace is this handler, not the failing code.
                    PHP_INT_MAX
                );
            }
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }

        // A shutdown function registered during shutdown runs after all the others, so their errors are delivered too.
        if ($this->onShutdown !== null) {
            register_shutdown_function($this->onShutdown);
        }
    }

    private static function levelFor(int $severity): string
    {
        if ($severity & (E_USER_ERROR | E_RECOVERABLE_ERROR)) {
            return 'error';
        }

        if ($severity & (E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING)) {
            return 'warning';
        }

        return 'info';
    }

    /** An uncaught exception's fatal message carries its whole stack trace as text. Only the first line is the message. */
    private static function firstLine(string $message): string
    {
        $line = strtok($message, "\n");

        return $line === false ? $message : rtrim($line);
    }

    /** After running out of memory there is none left to build the event with. */
    private function raiseMemoryLimit(string $message): void
    {
        if (preg_match('/^Allowed memory size of (\d+) bytes exhausted/', $message, $m)) {
            @ini_set('memory_limit', (string) ((int) $m[1] + 8 * 1024 * 1024));
        }
    }
}
