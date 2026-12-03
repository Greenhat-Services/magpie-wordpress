<?php

namespace Magpie\WordPress;

use ErrorException;
use Magpie\WordPress\Transport\Transport;
use SplObjectStorage;
use Throwable;

/**
 * The SDK client: builds events, applies the scope and options, and hands them to the transport.
 * Events are buffered and delivered by flush(), which runs when the request ends.
 */
class Client
{
    public const LEVELS = ['debug', 'info', 'warning', 'error', 'fatal'];

    /** Events one request may queue. A page that warns in a loop must not send hundreds of events. */
    private const MAX_BUFFERED = 30;

    /** @var array<string, mixed> */
    private $options;

    /** @var Transport|null */
    private $transport;

    /** @var callable|null */
    private $contextResolver;

    /** @var Scope */
    private $scope;

    /** @var list<Scope> */
    private $scopeStack = [];

    /** @var list<array<string, mixed>> */
    private $buffer = [];

    /** @var SplObjectStorage<Throwable, string> */
    private $reported;

    /**
     * @param  array<string, mixed>  $options  See Options::resolve().
     * @param  Transport|null  $transport  Null disables the client: nothing is captured or sent.
     * @param  callable(?Throwable): array<string, mixed>|null  $contextResolver  Returns request, user, tags and contexts to merge into each event.
     */
    public function __construct(array $options, ?Transport $transport, ?callable $contextResolver = null)
    {
        $this->options = $options;
        $this->transport = $transport;
        $this->contextResolver = $contextResolver;
        $this->scope = new Scope;
        $this->reported = new SplObjectStorage;
    }

    public function enabled(): bool
    {
        return $this->transport !== null;
    }

    /**
     * @param  mixed  $default
     * @return mixed
     */
    public function option(string $key, $default = null)
    {
        return $this->options[$key] ?? $default;
    }

    public function transport(): ?Transport
    {
        return $this->transport;
    }

    public function scope(): Scope
    {
        return $this->scope;
    }

    /** @param  callable(Scope): mixed  $callback */
    public function configureScope(callable $callback): void
    {
        $callback($this->scope);
    }

    /**
     * Run the callback with a temporary copy of the scope, discarded afterwards.
     *
     * @param  callable(Scope): mixed  $callback
     * @return mixed
     */
    public function withScope(callable $callback)
    {
        $this->scopeStack[] = $this->scope;
        $this->scope = clone $this->scope;

        try {
            return $callback($this->scope);
        } finally {
            $this->scope = array_pop($this->scopeStack);
        }
    }

    /** @param  array<string, mixed>  $breadcrumb  message, category, level, type, data */
    public function addBreadcrumb(array $breadcrumb): void
    {
        if ($this->enabled()) {
            $this->scope->addBreadcrumb($breadcrumb, (int) $this->option('max_breadcrumbs', 100));
        }
    }

    /**
     * @param  array<string, mixed>  $hint  Set `handled` to false for an uncaught exception, `mechanism` to name the source.
     * @return string|null The event id, or null when the event was dropped.
     */
    public function captureException(Throwable $exception, array $hint = []): ?string
    {
        if (! $this->enabled() || $this->isIgnored($exception) || $this->reported->contains($exception) || ! $this->sampled()) {
            return null;
        }

        $event = [
            'exception' => ['values' => $this->exceptionValues($exception, $hint)],
            'level' => $hint['level'] ?? 'error',
        ];

        $id = $this->queue($event, $hint + ['exception' => $exception], $exception);

        if ($id !== null) {
            $this->reported->attach($exception, $id);
        }

        return $id;
    }

    /**
     * A PHP error (warning, notice, fatal) that is not an exception.
     *
     * @param  int  $skip  Innermost trace entries of $error to leave out: the error handler's own call.
     */
    public function captureError(ErrorException $error, string $type, string $level, bool $handled = true, int $skip = 0): ?string
    {
        if (! $this->enabled() || ! $this->sampled()) {
            return null;
        }

        $message = Scrubber::message($error->getMessage());

        $event = [
            'exception' => ['values' => [[
                'type' => $type,
                'value' => $message,
                'mechanism' => ['type' => 'php_error', 'handled' => $handled],
                'stacktrace' => ['frames' => $this->stacktrace()->frames($error, $skip)],
            ]]],
            'level' => $level,
            // The same kind of error from two places in one function is two problems, so the message is part of the grouping.
            'fingerprint' => [$type, Stacktrace::normalise($error->getFile()), (string) preg_replace('/\d+/', '#', $message)],
        ];

        return $this->queue($event, ['exception' => $error], $error);
    }

    /** @param  array<string, mixed>  $event  Extra event fields, such as `extra`, `tags` or `fingerprint`. */
    public function captureMessage(string $message, string $level = 'info', array $event = []): ?string
    {
        if (! $this->enabled() || ! $this->sampled()) {
            return null;
        }

        $message = Scrubber::urlsInText($message);

        return $this->queue(['message' => $message, 'level' => $level] + $event, ['message' => $message], null);
    }

    /**
     * Deliver everything buffered so far.
     *
     * @return bool True when every payload was accepted.
     */
    public function flush(): bool
    {
        $buffer = $this->buffer;
        $this->buffer = [];
        $delivered = true;

        foreach ($buffer as $payload) {
            if ($this->transport === null || ! $this->transport->send($payload)) {
                $delivered = false;
            }
        }

        return $delivered;
    }

    /** How many events are waiting for flush(). */
    public function pending(): int
    {
        return count($this->buffer);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $hint
     */
    private function queue(array $event, array $hint, ?Throwable $cause): ?string
    {
        if (count($this->buffer) >= self::MAX_BUFFERED) {
            return null;
        }

        $id = bin2hex(random_bytes(16));
        $base = $this->base($id);
        $context = $this->resolveContext($cause);

        $event['contexts'] = ($event['contexts'] ?? []) + ($context['contexts'] ?? []) + $base['contexts'];
        $event['tags'] = ($event['tags'] ?? []) + ($context['tags'] ?? []);
        unset($context['contexts'], $context['tags'], $base['contexts']);

        $payload = $this->scope->applyTo($event + $context + $base);

        if (is_callable($before = $this->option('before_send'))) {
            $payload = $before($payload, $hint);

            if (! is_array($payload)) {
                return null;
            }
        }

        $this->buffer[] = Payload::limit($payload, (int) $this->option('max_string_length', 8192));

        return $id;
    }

    /** @return array<string, mixed> */
    private function base(string $id): array
    {
        return array_filter([
            'event_id' => $id,
            'timestamp' => microtime(true),
            'platform' => 'php',
            'environment' => $this->option('environment'),
            'release' => $this->option('release'),
            'server_name' => $this->option('server_name'),
            'sdk' => ['name' => 'magpie.php.wordpress', 'version' => (string) $this->option('sdk_version', 'dev')],
            'contexts' => [
                'runtime' => ['name' => 'php', 'version' => PHP_VERSION],
                'os' => ['name' => PHP_OS_FAMILY],
            ],
        ], static function ($v) {
            return $v !== null && $v !== '';
        });
    }

    /** @return array<string, mixed> */
    private function resolveContext(?Throwable $cause): array
    {
        if ($this->contextResolver === null) {
            return [];
        }

        try {
            return (array) ($this->contextResolver)($cause);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Oldest cause first, so the last entry is the exception that was thrown.
     *
     * @param  array<string, mixed>  $hint
     * @return list<array<string, mixed>>
     */
    private function exceptionValues(Throwable $exception, array $hint): array
    {
        $stacktrace = $this->stacktrace();
        $values = [];

        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $values[] = [
                'type' => get_class($e),
                'value' => Scrubber::message($e->getMessage()),
                'mechanism' => ['type' => $hint['mechanism'] ?? 'generic', 'handled' => $hint['handled'] ?? true],
                'stacktrace' => ['frames' => $stacktrace->frames($e)],
            ];
        }

        return array_reverse($values);
    }

    private function stacktrace(): Stacktrace
    {
        return new Stacktrace(
            (array) $this->option('in_app_include', []),
            (array) $this->option('in_app_exclude', []),
            (int) $this->option('context_lines', 5),
            (int) $this->option('max_frames', 100)
        );
    }

    private function isIgnored(Throwable $exception): bool
    {
        foreach ((array) $this->option('ignore_exceptions', []) as $class) {
            if ($exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function sampled(): bool
    {
        $rate = (float) $this->option('sample_rate', 1.0);

        return $rate >= 1 || ($rate > 0 && mt_rand() / mt_getrandmax() <= $rate);
    }
}
