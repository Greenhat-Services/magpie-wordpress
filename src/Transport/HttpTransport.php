<?php

namespace Magpie\WordPress\Transport;

use Magpie\WordPress\Dsn;
use Magpie\WordPress\Payload;
use Throwable;

/**
 * Delivers payloads with the WordPress HTTP API, so the site's proxy and certificate settings apply.
 *
 * Sends block, and on most hosts the visitor waits for them. So when Magpie cannot be reached (a timeout, no
 * connection, HTTP 429 or 5xx), sending pauses for every request on the site, rather than each page view waiting
 * out the timeout again.
 */
final class HttpTransport implements Transport
{
    /** Bodies above this size are gzip-compressed. */
    private const COMPRESS_FROM = 4096;

    private const PATHS = ['platform' => 'platform', 'check_in' => 'check-ins'];

    /** Where the pause is kept: ['until' => timestamp, 'reason' => string]. */
    public const PAUSE_OPTION = 'magpie_paused';

    /** How long sending pauses when Magpie cannot be reached and gives no Retry-After. */
    public const PAUSE_SECONDS = 300;

    /** The longest pause a Retry-After header can ask for. */
    private const MAX_PAUSE_SECONDS = 3600;

    /** @var Dsn */
    private $dsn;

    /** @var float */
    private $timeout;

    /** @var string|null */
    private $lastError;

    /** @var string|null Why this request stopped sending, even if the pause could not be saved. */
    private $pausedBecause;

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

    /**
     * The pause in force, if any.
     *
     * @return array{until: int, reason: string}|null
     */
    public static function pause(): ?array
    {
        $pause = function_exists('get_option') ? get_option(self::PAUSE_OPTION) : false;

        return is_array($pause) && (int) ($pause['until'] ?? 0) > time()
            ? ['until' => (int) $pause['until'], 'reason' => (string) ($pause['reason'] ?? '')]
            : null;
    }

    /** Lifts the pause, so the next send tries Magpie again. The settings page's test button does this. */
    public function resume(): void
    {
        $this->pausedBecause = null;

        if (get_option(self::PAUSE_OPTION) !== false) {
            delete_option(self::PAUSE_OPTION);
        }
    }

    public function send(array $payload): bool
    {
        $this->lastError = null;

        if ($this->pausedBecause === null && ($pause = self::pause()) !== null) {
            $this->pausedBecause = $pause['reason'];
        }

        if ($this->pausedBecause !== null) {
            $this->lastError = 'Sending is paused because Magpie could not be reached: '.$this->pausedBecause;

            return false;
        }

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
                // A timeout or no connection: the next send would most likely wait just as long.
                $this->lastError = $response->get_error_message();
                $this->pauseFor(self::PAUSE_SECONDS);

                return false;
            }

            $status = (int) wp_remote_retrieve_response_code($response);

            if ($status >= 200 && $status < 300) {
                if (get_option(self::PAUSE_OPTION) !== false) {
                    delete_option(self::PAUSE_OPTION);
                }

                return true;
            }

            $reason = json_decode((string) wp_remote_retrieve_body($response), true);
            $this->lastError = "Magpie responded with HTTP {$status}".(is_array($reason) && isset($reason['error']) && is_string($reason['error']) ? ': '.$reason['error'] : '.');

            // Overloaded or down. Other refusals (a bad key, a payload too large) only concern this payload.
            if ($status === 429 || $status >= 500) {
                $retryAfter = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
                $this->pauseFor(ctype_digit($retryAfter) && (int) $retryAfter > 0 ? min((int) $retryAfter, self::MAX_PAUSE_SECONDS) : self::PAUSE_SECONDS);
            }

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

    /** Stops sending from this request at once, and from every request on the site for $seconds. */
    private function pauseFor(int $seconds): void
    {
        $this->pausedBecause = (string) $this->lastError;

        try {
            update_option(self::PAUSE_OPTION, ['until' => time() + $seconds, 'reason' => $this->pausedBecause], true);
        } catch (Throwable $e) {
            // This request still stops sending.
        }
    }
}
