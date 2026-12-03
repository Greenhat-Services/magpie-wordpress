<?php

namespace Magpie\WordPress;

/**
 * Data attached to every event captured while the scope is active.
 */
final class Scope
{
    /** @var array<string, string> */
    private $tags = [];

    /** @var array<string, mixed> */
    private $extra = [];

    /** @var array<string, array<string, mixed>> */
    private $contexts = [];

    /** @var array<string, mixed>|null */
    private $user;

    /** @var string|null */
    private $level;

    /** @var string|null */
    private $transaction;

    /** @var list<array<string, mixed>> */
    private $breadcrumbs = [];

    /** @param  string|int|float|bool  $value */
    public function setTag(string $key, $value): self
    {
        $this->tags[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

        return $this;
    }

    /** @param  array<string, string|int|float|bool>  $tags */
    public function setTags(array $tags): self
    {
        foreach ($tags as $key => $value) {
            $this->setTag($key, $value);
        }

        return $this;
    }

    /** @param  mixed  $value */
    public function setExtra(string $key, $value): self
    {
        $this->extra[$key] = $value;

        return $this;
    }

    /** @param  array<string, mixed>  $context */
    public function setContext(string $name, array $context): self
    {
        $this->contexts[$name] = $context;

        return $this;
    }

    /** @param  array<string, mixed>|null  $user  id, email, username, ip_address and any custom keys */
    public function setUser(?array $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function setLevel(?string $level): self
    {
        $this->level = $level;

        return $this;
    }

    public function setTransaction(?string $name): self
    {
        $this->transaction = $name;

        return $this;
    }

    /** @param  array<string, mixed>  $breadcrumb  message, category, level, type, data */
    public function addBreadcrumb(array $breadcrumb, int $max = 100): self
    {
        $this->breadcrumbs[] = $breadcrumb + ['timestamp' => microtime(true), 'level' => 'info', 'type' => 'default'];

        if (count($this->breadcrumbs) > $max) {
            $this->breadcrumbs = array_slice($this->breadcrumbs, -max(0, $max));
        }

        return $this;
    }

    public function clearBreadcrumbs(): self
    {
        $this->breadcrumbs = [];

        return $this;
    }

    public function clear(): self
    {
        $this->tags = $this->extra = $this->contexts = $this->breadcrumbs = [];
        $this->user = $this->level = $this->transaction = null;

        return $this;
    }

    /**
     * Merge this scope into an event. Values already on the event win.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function applyTo(array $event): array
    {
        $event['tags'] = ($event['tags'] ?? []) + $this->tags;
        $event['extra'] = ($event['extra'] ?? []) + $this->extra;
        $event['contexts'] = ($event['contexts'] ?? []) + $this->contexts;
        $event['breadcrumbs'] = $this->breadcrumbs;

        if ($this->user !== null) {
            $event['user'] = $this->user + ($event['user'] ?? []);
        }
        if ($this->level !== null) {
            $event['level'] = $this->level;
        }
        if ($this->transaction !== null && ! isset($event['transaction'])) {
            $event['transaction'] = $this->transaction;
        }

        return array_filter($event, static function ($v) {
            return $v !== [] && $v !== null;
        });
    }
}
