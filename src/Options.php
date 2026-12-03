<?php

namespace Magpie\WordPress;

/**
 * Where the plugin's configuration comes from. A constant in wp-config.php (or an environment variable of the same
 * name) wins over the value saved on the settings page, so a host or deploy can pin it.
 */
final class Options
{
    public const OPTION = 'magpie_settings';

    public const LEVELS = ['fatal', 'warnings', 'all'];

    /** Setting key => the constant that overrides it. */
    public const CONSTANTS = [
        'dsn' => 'MAGPIE_DSN',
        'capture_level' => 'MAGPIE_CAPTURE_LEVEL',
        'send_default_pii' => 'MAGPIE_SEND_DEFAULT_PII',
        'heartbeat' => 'MAGPIE_HEARTBEAT',
    ];

    /** @return array{dsn: string, capture_level: string, send_default_pii: bool, heartbeat: bool} */
    public static function defaults(): array
    {
        return ['dsn' => '', 'capture_level' => 'warnings', 'send_default_pii' => false, 'heartbeat' => false];
    }

    /**
     * What the settings page saved, with defaults filled in.
     *
     * @return array{dsn: string, capture_level: string, send_default_pii: bool, heartbeat: bool}
     */
    public static function saved(): array
    {
        $saved = function_exists('get_option') ? get_option(self::OPTION, []) : [];

        return self::clean(is_array($saved) ? $saved : []);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{dsn: string, capture_level: string, send_default_pii: bool, heartbeat: bool}
     */
    public static function clean(array $raw): array
    {
        $level = (string) ($raw['capture_level'] ?? 'warnings');

        return [
            'dsn' => trim((string) ($raw['dsn'] ?? '')),
            'capture_level' => in_array($level, self::LEVELS, true) ? $level : 'warnings',
            'send_default_pii' => self::bool($raw['send_default_pii'] ?? false),
            'heartbeat' => self::bool($raw['heartbeat'] ?? false),
        ];
    }

    /** Whether a setting is pinned by a constant or environment variable, so the settings page cannot change it. */
    public static function pinned(string $key): bool
    {
        return isset(self::CONSTANTS[$key]) && self::external(self::CONSTANTS[$key]) !== null;
    }

    /**
     * The settings in effect: saved values with constants applied.
     *
     * @return array{dsn: string, capture_level: string, send_default_pii: bool, heartbeat: bool}
     */
    public static function settings(): array
    {
        $settings = self::saved();

        foreach (self::CONSTANTS as $key => $constant) {
            if (($value = self::external($constant)) !== null) {
                $settings[$key] = $value;
            }
        }

        return self::clean($settings);
    }

    /**
     * Everything the client needs. `magpie_options` filters the result.
     *
     * @return array<string, mixed>
     */
    public static function resolve(): array
    {
        $settings = self::settings();
        $disabled = self::external('MAGPIE_DISABLED_ENVIRONMENTS');

        $options = $settings + [
            'environment' => (string) (self::external('MAGPIE_ENVIRONMENT') ?? (function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production')),
            // Environments that send nothing, so a laptop's errors never reach Magpie.
            'disabled_environments' => array_values(array_filter(array_map('trim', explode(',', (string) ($disabled ?? 'local'))))),
            'release' => self::external('MAGPIE_RELEASE') ?? self::detectRelease(),
            'server_name' => gethostname() ?: null,
            'sample_rate' => (float) (self::external('MAGPIE_SAMPLE_RATE') ?? 1.0),
            'timeout' => (float) (self::external('MAGPIE_TIMEOUT') ?? 3.0),
            // Source lines captured around each frame. 0 sends no source code.
            'context_lines' => 5,
            'max_frames' => 100,
            'max_breadcrumbs' => 100,
            'max_string_length' => 8192,
            // Paths counted as the site's own code in stack traces: everything in wp-content, but not this plugin.
            'in_app_include' => defined('WP_CONTENT_DIR') ? [WP_CONTENT_DIR] : [],
            'in_app_exclude' => [dirname(__DIR__)],
            'ignore_exceptions' => [],
            'sdk_version' => defined('MAGPIE_WP_VERSION') ? MAGPIE_WP_VERSION : 'dev',
        ];

        if (function_exists('apply_filters')) {
            $options = (array) apply_filters('magpie_options', $options);
        }

        return $options;
    }

    /**
     * A constant's value, or the environment variable of the same name. Null when neither is set.
     *
     * @return mixed
     */
    private static function external(string $name)
    {
        if (defined($name)) {
            return constant($name);
        }

        $env = getenv($name);

        return $env === false || $env === '' ? null : $env;
    }

    /** @param  mixed  $value */
    private static function bool($value): bool
    {
        return is_string($value) ? in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true) : (bool) $value;
    }

    /** The git commit of the site's checkout, when the site is deployed from git. */
    private static function detectRelease(): ?string
    {
        $candidates = [];

        if (defined('ABSPATH')) {
            $candidates[] = rtrim(ABSPATH, '/\\');
            // Bedrock-style layouts keep WordPress in a subfolder of the repository.
            $candidates[] = dirname(rtrim(ABSPATH, '/\\'));
        }
        if (defined('WP_CONTENT_DIR')) {
            $candidates[] = WP_CONTENT_DIR;
        }

        foreach (array_unique($candidates) as $dir) {
            if (($sha = Release::detect($dir)) !== null) {
                return $sha;
            }
        }

        return null;
    }
}
