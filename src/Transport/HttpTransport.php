<?php

namespace Magpie\WordPress\Transport;

use Magpie\WordPress\Dsn;
use Magpie\WordPress\Payload;
use Throwable;

/**
 * Delivers payloads with the WordPress HTTP API, so the site's proxy and certificate settings apply.
 */
final class HttpTransport implements Transport
{
    /** Bodies above this size are gzip-compressed. */
    private const COMPRESS_FROM = 4096;

    private const PATHS = ['platform' => 'platform', 'check_in' => 'check-ins'];

    /** @var Dsn */
    private $dsn;

    /** @var float */
    private $timeout;

    /** @var string|null */
    private $lastError;

    public function __construct(Dsn $dsn, float $timeout = 3.0)
    {
        $this->dsn = $dsn;
        $this->timeout = $timeout;
    }

    /** Whether a URL is this transport's own ingest, so the SDK never records its own requests. */
    public function owns(string $url): bool
    {
        return strncmp($url, $this->dsn->endpoint(''), strlen($this->dsn->endpoint(''))) === 0;
    }

    public function send(array $payload): bool
    {
        $this->lastError = null;

        try {
            $type = (string) ($payload['type'] ?? 'event');
            $path = self::PATHS[$type] ?? 'events';

            if ($type === 'check_in') {
                unset($payload['type']);
            }

            $body = Payload::encode($payload);

            if ($body === null) {
                $this->lastError = 'The payload is larger than '.Payload::MAX_BYTES.' bytes.';

                return false;
            }

            $headers = [
                'Content-Type' => 'application/json',
                'X-Magpie-Auth' => 'Magpie magpie_version=1, magpie_key='.$this->dsn->publicKey.', magpie_client=magpie-wordpress/'.MAGPIE_WP_VERSION,
            ];

            if (strlen($body) >= self::COMPRESS_FROM && function_exists('gzencode') && ($compressed = gzencode($body)) !== false) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }

            $response = wp_remote_post($this->dsn->endpoint($path), [
                'timeout' => $this->timeout,
                'redirection' => 0,
                'blocking' => true,
                'headers' => $headers,
                'body' => $body,
                'user-agent' => 'magpie-wordpress/'.MAGPIE_WP_VERSION,
            ]);

            if (is_wp_error($response)) {
                $this->lastError = $response->get_error_message();

                return false;
            }

            $status = (int) wp_remote_retrieve_response_code($response);

            if ($status >= 200 && $status < 300) {
                return true;
            }

            $reason = json_decode((string) wp_remote_retrieve_body($response), true);
            $this->lastError = "Magpie responded with HTTP {$status}".(is_array($reason) && isset($reason['error']) && is_string($reason['error']) ? ': '.$reason['error'] : '.');

            return false;
        } catch (Throwable $e) {
            // Monitoring must never break the site.
            $this->lastError = $e->getMessage();

            return false;
        }
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
