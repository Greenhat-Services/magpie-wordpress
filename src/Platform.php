<?php

namespace Magpie\WordPress;

use Magpie\WordPress\Transport\Transport;
use Throwable;

/**
 * Tells Magpie what the site runs on: PHP, WordPress, the database server and a few well-known plugin versions.
 * Names and versions only, never configuration values.
 *
 * A snapshot is sent when it changes and at most once a day otherwise. An autoloaded option remembers what was
 * sent, so checking it costs no database query.
 */
final class Platform
{
    public const OPTION = 'magpie_platform';

    private const RESEND_AFTER = 86400;

    private const RETRY_AFTER = 900;

    /** Constant holding a well-known plugin's version => the name Magpie shows. */
    private const PLUGINS = [
        'WC_VERSION' => 'woocommerce',
        'ACF_VERSION' => 'acf',
        'ELEMENTOR_VERSION' => 'elementor',
        'WPSEO_VERSION' => 'yoast-seo',
        'JETPACK__VERSION' => 'jetpack',
        'WPCF7_VERSION' => 'contact-form-7',
        'ICL_SITEPRESS_VERSION' => 'wpml',
    ];

    /** @return array{components: array<string, string>, drivers: array<string, string>} */
    public static function snapshot(): array
    {
        global $wpdb, $wp_object_cache;

        $components = ['php' => PHP_VERSION, 'wordpress' => (string) get_bloginfo('version'), 'os' => PHP_OS_FAMILY, 'sapi' => PHP_SAPI];
        $drivers = [];

        foreach (self::PLUGINS as $constant => $name) {
            if (defined($constant) && is_string(constant($constant)) && constant($constant) !== '') {
                $components[$name] = constant($constant);
            }
        }

        if (class_exists('GFForms', false) && isset(\GFForms::$version) && is_string(\GFForms::$version)) {
            $components['gravityforms'] = \GFForms::$version;
        }

        if (is_object($wpdb) && method_exists($wpdb, 'db_server_info')) {
            $info = (string) $wpdb->db_server_info();
            $engine = stripos($info, 'mariadb') !== false ? 'mariadb' : (stripos($info, 'sqlite') !== false || defined('SQLITE_DB_DROPIN_VERSION') ? 'sqlite' : 'mysql');
            $drivers['database'] = $engine;

            // MariaDB may report "5.5.5-10.11.6-MariaDB": the real version is the number before the name.
            if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $info, $m) || preg_match('/(\d+\.\d+\.\d+)/', $info, $m)) {
                $components[$engine] = $m[1];
            }
        }

        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            $class = is_object($wp_object_cache) ? strtolower(get_class($wp_object_cache)) : '';
            $drivers['cache'] = strpos($class, 'redis') !== false || class_exists('Redis', false) && defined('WP_REDIS_VERSION')
                ? 'redis'
                : (strpos($class, 'memcache') !== false ? 'memcached' : 'external');
        }

        return ['components' => $components, 'drivers' => $drivers];
    }

    /** Sends the snapshot when it is new or a day old. Never throws. */
    public static function report(Transport $transport, string $environment): void
    {
        try {
            $snapshot = self::snapshot();
            $hash = md5($environment."\0".json_encode($snapshot));
            $last = get_option(self::OPTION);

            if (is_array($last) && ($last['hash'] ?? '') === $hash && (int) ($last['until'] ?? 0) > time()) {
                return;
            }

            // Remembered before sending, so a slow Magpie is not asked again by every request in the meantime.
            update_option(self::OPTION, ['hash' => $hash, 'until' => time() + self::RESEND_AFTER], true);

            $sent = $transport->send([
                'type' => 'platform',
                'environment' => $environment,
                'timestamp' => microtime(true),
                'sdk' => ['name' => 'magpie.php.wordpress', 'version' => MAGPIE_WP_VERSION],
            ] + $snapshot);

            if (! $sent) {
                // Try again in a while rather than on the next request.
                update_option(self::OPTION, ['hash' => $hash, 'until' => time() + self::RETRY_AFTER], true);
            }
        } catch (Throwable $e) {
            // Reporting the platform must never break the site.
        }
    }
}
