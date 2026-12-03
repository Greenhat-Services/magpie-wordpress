<?php

namespace Magpie\WordPress;

use Throwable;

/**
 * Request, user and WordPress details merged into every event.
 */
final class Context
{
    /**
     * @param  Throwable|null  $cause  The exception or error behind the event, used to name the plugin or theme at fault.
     * @return array<string, mixed>
     */
    public static function resolve(bool $pii, ?Throwable $cause = null): array
    {
        $kind = self::kind();

        $context = [
            'contexts' => ['wordpress' => self::wordpress()],
            'tags' => ['wp.context' => $kind],
        ];

        if (function_exists('is_multisite') && is_multisite() && function_exists('get_current_blog_id')) {
            $context['tags']['wp.blog_id'] = (string) get_current_blog_id();
        }

        if ($cause !== null && ($component = self::component($cause)) !== null) {
            $context['tags']['component'] = $component;
        }

        if ($kind === 'cli') {
            $context['transaction'] = self::cliCommand();

            return array_filter($context);
        }

        $context['request'] = self::request($_SERVER, $pii);

        if ($kind === 'ajax' && isset($_REQUEST['action']) && is_string($_REQUEST['action'])) {
            $context['transaction'] = 'admin-ajax: '.preg_replace('/[^A-Za-z0-9_.-]/', '', $_REQUEST['action']);
        } elseif ($kind === 'cron') {
            $hook = function_exists('current_action') ? current_action() : '';
            $context['transaction'] = 'wp-cron'.($hook ? ': '.$hook : '');
        }

        if ($pii && ($user = self::user($_SERVER))) {
            $context['user'] = $user;
        }

        return array_filter($context);
    }

    /** What kind of request this is: cli, cron, ajax, rest, admin or front. */
    public static function kind(): string
    {
        if ((defined('WP_CLI') && WP_CLI) || PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return 'cli';
        }
        if (function_exists('wp_doing_cron') ? wp_doing_cron() : defined('DOING_CRON')) {
            return 'cron';
        }
        if (function_exists('wp_doing_ajax') ? wp_doing_ajax() : defined('DOING_AJAX')) {
            return 'ajax';
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return 'rest';
        }
        if (function_exists('is_admin') && is_admin()) {
            return 'admin';
        }

        return 'front';
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>
     */
    public static function request(array $server, bool $pii): array
    {
        $https = ! empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off';
        $host = (string) ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? '');
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = (string) (strtok($uri, '?') ?: '/');
        $query = (string) ($server['QUERY_STRING'] ?? (strpos($uri, '?') !== false ? substr($uri, strpos($uri, '?') + 1) : ''));

        return array_filter([
            'url' => $host === '' ? null : ($https ? 'https' : 'http').'://'.$host.Scrubber::path($path),
            'method' => strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')),
            'query_string' => Scrubber::queryString($query),
            'headers' => Scrubber::headers($server, $pii),
            'env' => $pii && ! empty($server['REMOTE_ADDR']) ? ['REMOTE_ADDR' => (string) $server['REMOTE_ADDR']] : null,
        ], static function ($v) {
            return $v !== null && $v !== [] && $v !== '';
        });
    }

    /**
     * "plugin:woocommerce", "theme:storefront", "mu-plugin:loader.php" or "core": whose code the error came from.
     * The innermost frame outside WordPress core decides, because core is usually only the messenger.
     */
    public static function component(Throwable $cause): ?string
    {
        $files = [$cause->getFile()];

        foreach ($cause->getTrace() as $entry) {
            if (isset($entry['file'])) {
                $files[] = $entry['file'];
            }
        }

        $own = Stacktrace::normalise(dirname(__DIR__));
        $core = null;

        foreach ($files as $file) {
            $path = Stacktrace::normalise((string) $file);

            if (Stacktrace::under($path, $own)) {
                continue;
            }

            $component = self::componentOf($path);

            if ($component === 'core') {
                $core = 'core';
            } elseif ($component !== null) {
                return $component;
            }
        }

        return $core;
    }

    private static function componentOf(string $path): ?string
    {
        $roots = [
            'mu-plugin' => defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : null,
            'plugin' => defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : null,
            'theme' => defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR.'/themes' : null,
        ];

        foreach ($roots as $kind => $root) {
            if ($root === null) {
                continue;
            }

            $root = Stacktrace::normalise((string) $root);

            if (Stacktrace::under($path, $root) && $path !== $root) {
                $slug = (string) strtok(substr($path, strlen($root) + 1), '/');

                return $kind.':'.$slug;
            }
        }

        if (defined('ABSPATH')) {
            $base = Stacktrace::normalise(ABSPATH);

            if (Stacktrace::under($path, $base.'/wp-includes') || Stacktrace::under($path, $base.'/wp-admin')) {
                return 'core';
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function wordpress(): array
    {
        return array_filter([
            'version' => function_exists('get_bloginfo') ? (string) get_bloginfo('version') : ($GLOBALS['wp_version'] ?? null),
            'multisite' => function_exists('is_multisite') && is_multisite() ? true : null,
            'theme' => function_exists('get_option') ? (string) get_option('stylesheet') : null,
            'locale' => function_exists('get_locale') ? (string) get_locale() : null,
        ]);
    }

    private static function cliCommand(): ?string
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return null;
        }

        // Only the command and subcommand: what follows may be names, email addresses or credentials.
        $words = [];
        foreach (array_slice((array) ($_SERVER['argv'] ?? []), 1) as $arg) {
            if (! is_string($arg) || ! preg_match('/^[a-z][a-z0-9_-]*$/i', $arg) || count($words) >= 2) {
                break;
            }
            $words[] = $arg;
        }

        return $words ? 'wp '.implode(' ', $words) : null;
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>|null
     */
    private static function user(array $server): ?array
    {
        // The user functions are pluggable and load after plugins do.
        if (! function_exists('wp_get_current_user') || ! function_exists('did_action') || ! did_action('plugins_loaded')) {
            return null;
        }

        try {
            $user = wp_get_current_user();
        } catch (Throwable $e) {
            return null;
        }

        $ip = ! empty($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : null;

        if (! is_object($user) || empty($user->ID)) {
            return $ip === null ? null : ['ip_address' => $ip];
        }

        return array_filter([
            'id' => (int) $user->ID,
            'email' => $user->user_email ?? null,
            'username' => $user->user_login ?? null,
            'ip_address' => $ip,
        ], static function ($v) {
            return $v !== null && $v !== '';
        });
    }
}
