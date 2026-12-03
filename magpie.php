<?php
/**
 * Plugin Name:       Magpie
 * Description:       Error tracking for WordPress, reporting to Magpie.
 * Version:           0.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Greenhat
 * License:           MIT
 * Update URI:        https://github.com/Greenhat-Services/magpie-wordpress
 * Text Domain:       magpie
 */

if (! defined('ABSPATH')) {
    exit;
}

// Loaded twice when a must-use loader requires this file and the plugin is also active.
if (defined('MAGPIE_WP_VERSION')) {
    return;
}

define('MAGPIE_WP_VERSION', '0.1.0');
define('MAGPIE_WP_FILE', __FILE__);

spl_autoload_register(static function ($class) {
    $prefix = 'Magpie\\WordPress\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

    if (is_file($file)) {
        require $file;
    }
});

if (! function_exists('magpie')) {
    /**
     * The Magpie client: magpie()->captureException($e), magpie()->captureMessage('...'), magpie()->configureScope(...).
     * Safe to call when Magpie is not configured; nothing is sent.
     */
    function magpie(): Magpie\WordPress\Client
    {
        return Magpie\WordPress\Plugin::client();
    }
}

// Booted while the plugin file loads, so errors in plugins loaded after this one are caught too.
Magpie\WordPress\Plugin::boot();
