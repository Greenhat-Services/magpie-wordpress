<?php

namespace Magpie\WordPress\Transport;

interface Transport
{
    /**
     * Deliver one payload. Must never throw.
     *
     * @param  array<string, mixed>  $payload  `type` picks the endpoint: event (default), platform or check_in.
     * @return bool True when Magpie accepted it.
     */
    public function send(array $payload): bool;

    /** Why the last send() failed, or null when it succeeded. */
    public function lastError(): ?string;
}
