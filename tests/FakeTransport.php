<?php

namespace Magpie\WordPress\Tests;

use Magpie\WordPress\Transport\Transport;

final class FakeTransport implements Transport
{
    /** @var list<array<string, mixed>> */
    public $sent = [];

    /** @var bool */
    public $accept = true;

    public function send(array $payload): bool
    {
        $this->sent[] = $payload;

        return $this->accept;
    }

    public function lastError(): ?string
    {
        return $this->accept ? null : 'refused';
    }
}
