<?php

namespace Magpie\WordPress;

use Magpie\WordPress\Transport\HttpTransport;
use Throwable;

/**
 * Hooks into WordPress for what PHP's error handlers cannot see: outgoing HTTP calls (as breadcrumbs),
 * failed emails and database errors (as events).
 */
final class Integrations
{
    /** Database errors reported from one request. */
    private const MAX_DB_ERRORS = 5;

    /** @var Client */
    private $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    public function register(): void
    {
        add_action('http_api_debug', [$this, 'httpCall'], 10, 5);
        add_action('wp_mail_failed', [$this, 'mailFailed']);
        add_filter('wp_redirect', [$this, 'redirect'], 9999, 2);
    }

    /**
     * @param  mixed  $response
     * @param  string  $context
     * @param  string  $class
     * @param  array<string, mixed>  $args
     * @param  string  $url
     */
    public function httpCall($response, $context = '', $class = '', $args = [], $url = ''): void
    {
        try {
            $transport = $this->client->transport();

            if (! is_string($url) || ($transport instanceof HttpTransport && $transport->owns($url))) {
                return;
            }

            $failed = function_exists('is_wp_error') && is_wp_error($response);
            $status = $failed ? null : (int) wp_remote_retrieve_response_code($response);

            $this->client->addBreadcrumb([
                'category' => 'http',
                'type' => 'http',
                'level' => $failed || $status >= 500 ? 'error' : ($status >= 400 ? 'warning' : 'info'),
                'message' => strtoupper((string) ($args['method'] ?? 'GET')).' '.Scrubber::url($url),
                'data' => array_filter(['status' => $status, 'error' => $failed ? Scrubber::urlsInText((string) $response->get_error_message()) : null]),
            ]);
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }
    }

    /** @param  \WP_Error  $error */
    public function mailFailed($error): void
    {
        try {
            $message = is_object($error) && method_exists($error, 'get_error_message') ? (string) $error->get_error_message() : 'unknown error';

            if (! $this->client->option('send_default_pii')) {
                $message = Scrubber::emails($message);
            }

            $this->client->captureMessage('wp_mail failed: '.$message, 'error', ['tags' => ['mechanism' => 'wp_mail']]);
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }
    }

    /**
     * @param  string  $location
     * @param  int  $status
     * @return string
     */
    public function redirect($location, $status = 302)
    {
        try {
            if (is_string($location) && $location !== '') {
                $this->client->addBreadcrumb(['category' => 'navigation', 'message' => 'Redirect '.(int) $status.' to '.Scrubber::url($location)]);
            }
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }

        return $location;
    }

    /**
     * WordPress writes failed queries to the PHP log and carries on, so nothing is thrown. It also keeps them in
     * $EZSQL_ERROR, which is read when the request ends. The query is sent with its values removed.
     */
    public function databaseErrors(): void
    {
        global $EZSQL_ERROR;

        if (empty($EZSQL_ERROR) || ! is_array($EZSQL_ERROR)) {
            return;
        }

        $seen = [];

        foreach ($EZSQL_ERROR as $entry) {
            $error = is_array($entry) ? Scrubber::message((string) ($entry['error_str'] ?? '')) : '';

            if ($error === '' || isset($seen[$error]) || count($seen) >= self::MAX_DB_ERRORS) {
                continue;
            }

            $seen[$error] = true;
            $query = Scrubber::sql((string) ($entry['query'] ?? ''));

            $this->client->captureMessage('WordPress database error: '.$error, 'error', [
                'tags' => ['mechanism' => 'wpdb'],
                'extra' => ['query' => Payload::truncate($query, 2000)],
                'fingerprint' => ['wpdb', (string) preg_replace('/\d+/', '#', $error), substr($query, 0, 200)],
            ]);
        }
    }
}
