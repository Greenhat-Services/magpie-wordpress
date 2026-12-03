<?php

namespace Magpie\WordPress;

/**
 * Removes credentials and personal details from what is sent: headers, query strings, URLs and messages.
 */
final class Scrubber
{
    /** Headers whose values are replaced with [Filtered] on every event. */
    private const SENSITIVE_HEADERS = [
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie',
        'php-auth-user', 'php-auth-pw', 'php-auth-digest',
        'x-xsrf-token', 'x-csrf-token', 'x-wp-nonce', 'x-api-key', 'x-auth-token', 'x-access-token', 'x-refresh-token',
    ];

    /** Header names matching this are filtered as well, so custom auth headers are covered. */
    private const SENSITIVE_HEADER_PATTERN = '/(auth|token|secret|session|nonce|api[_-]?key|signature|credential|password)/i';

    /** Headers that identify the client; only sent with send_default_pii. */
    private const IP_HEADERS = [
        'x-forwarded-for', 'x-real-ip', 'forwarded', 'forwarded-for', 'x-forwarded',
        'cf-connecting-ip', 'true-client-ip', 'x-client-ip', 'x-cluster-client-ip', 'fastly-client-ip',
    ];

    /** Query keys whose values are replaced with [Filtered]. */
    private const SENSITIVE_PARAMS = '/(pass(word|wd)?|pwd|secret|token|nonce|api[_-]?key|credential|session|csrf|xsrf|otp|cvv|ssn|signature|private[_-]?key)|^(auth|authorization|sig|pin|code|key|card(_?number)?|credit_?card|cc)$/i';

    /** Path segments after one of these words are single-use secrets (reset links, invitations, signed URLs). */
    private const SECRET_SEGMENT_PREFIX = '/^(token|reset|verify|confirm|invite|invitation|activate|password|signed|unsubscribe|magic|login|auth)s?$/i';

    /**
     * Request headers as Magpie stores them, from $_SERVER.
     *
     * @param  array<string, mixed>  $server
     * @return array<string, string>
     */
    public static function headers(array $server, bool $pii): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (! is_string($key) || ! is_scalar($value)) {
                continue;
            }

            if (strncmp($key, 'HTTP_', 5) === 0) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = strtolower(str_replace('_', '-', $key));
            } else {
                continue;
            }

            if (in_array($name, self::SENSITIVE_HEADERS, true) || preg_match(self::SENSITIVE_HEADER_PATTERN, $name)) {
                $headers[$name] = '[Filtered]';
            } elseif ($pii || ! in_array($name, self::IP_HEADERS, true)) {
                $headers[$name] = (string) $value;
            }
        }

        if (isset($headers['referer']) && $headers['referer'] !== '[Filtered]') {
            $headers['referer'] = self::url($headers['referer']);
        }

        return $headers;
    }

    /**
     * Replace the values of sensitive keys (passwords, tokens, nonces, card numbers) at any depth.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function params(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::params($value);
            } elseif (is_string($key) && preg_match(self::SENSITIVE_PARAMS, $key)) {
                $data[$key] = '[Filtered]';
            }
        }

        return $data;
    }

    public static function queryString(string $query): string
    {
        if ($query === '') {
            return '';
        }

        parse_str($query, $params);

        return http_build_query(self::params($params));
    }

    /** Remove credentials and sensitive query parameters from a URL. */
    public static function url(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return $url;
        }

        $rebuilt = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $rebuilt .= isset($parts['user']) ? '[Filtered]@' : '';
        $rebuilt .= $parts['host'] ?? '';
        $rebuilt .= isset($parts['port']) ? ':'.$parts['port'] : '';
        $rebuilt .= isset($parts['path']) ? self::path($parts['path']) : '';

        if (isset($parts['query'])) {
            $rebuilt .= '?'.self::queryString($parts['query']);
        }

        return $rebuilt.(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    /** Replace path segments that look like secrets: long opaque strings, or whatever follows `reset`, `token`, `invite` and similar. */
    public static function path(string $path): string
    {
        $segments = explode('/', $path);

        foreach ($segments as $i => $segment) {
            $afterSecretWord = $i > 0 && preg_match(self::SECRET_SEGMENT_PREFIX, $segments[$i - 1]) && ! ctype_digit($segment) && ! preg_match(self::SECRET_SEGMENT_PREFIX, $segment);

            if ($segment !== '' && ($afterSecretWord || (preg_match('/^[A-Za-z0-9_-]{24,}$/', $segment) && preg_match('/\d/', $segment)))) {
                $segments[$i] = '[Filtered]';
            }
        }

        return implode('/', $segments);
    }

    /**
     * URLs quoted in free text (HTTP errors, log lines). Webhook URLs carry the secret in the path,
     * so everything after the host is replaced; any other URL goes through url().
     */
    public static function urlsInText(string $text): string
    {
        $text = (string) preg_replace(
            '~(https?://(?:hooks\.slack\.com|(?:[a-z0-9-]+\.)?discord(?:app)?\.com/api(?:/v\d+)?/webhooks|[a-z0-9.-]+\.webhook\.office\.com|hooks\.zapier\.com))/[^\s"\'<>`]+~i',
            '$1/[Filtered]',
            $text
        );

        return (string) preg_replace_callback(
            '~https?://[^\s"\'<>`]*[^\s"\'<>`.,;:)\]]~i',
            static function (array $m) {
                return self::url($m[0]);
            },
            $text
        );
    }

    /** Exception and error messages: URLs are scrubbed, and database errors lose the values they quote. */
    public static function message(string $message): string
    {
        $message = self::urlsInText($message);
        $message = (string) preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '[Filtered]' for key", $message);

        return (string) preg_replace("/Incorrect (\w+) value: '.*?' for/s", "Incorrect $1 value: '[Filtered]' for", $message);
    }

    public static function emails(string $text): string
    {
        return (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[Filtered]', $text);
    }

    /** A query with its values removed, so the shape is kept and the data is not: `WHERE id = ? AND email = ?`. */
    public static function sql(string $sql): string
    {
        $sql = (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', $sql);
        $sql = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '?', $sql);
        $sql = (string) preg_replace('/\b\d+(\.\d+)?\b/', '?', $sql);

        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
