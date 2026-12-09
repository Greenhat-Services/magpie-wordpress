<?php

// Minimal stand-ins for the WordPress functions the plugin calls. State lives in $GLOBALS['magpie_test'].

$GLOBALS['magpie_test'] = ['options' => [], 'filters' => [], 'http' => [], 'http_response' => ['response' => ['code' => 200], 'body' => '{}']];

function get_option($name, $default = false)
{
    return $GLOBALS['magpie_test']['options'][$name] ?? $default;
}

function update_option($name, $value, $autoload = null)
{
    $GLOBALS['magpie_test']['options'][$name] = $value;

    return true;
}

function delete_option($name)
{
    unset($GLOBALS['magpie_test']['options'][$name]);

    return true;
}

/** Stands in for fastcgi_finish_request() / litespeed_finish_request() in tests. */
function magpie_test_finish_request()
{
    $GLOBALS['magpie_test']['finished'] = ($GLOBALS['magpie_test']['finished'] ?? 0) + 1;

    return true;
}

function add_filter($hook, $callback, $priority = 10, $args = 1)
{
    $GLOBALS['magpie_test']['filters'][$hook][] = $callback;

    return true;
}

function add_action($hook, $callback, $priority = 10, $args = 1)
{
    return add_filter($hook, $callback, $priority, $args);
}

function apply_filters($hook, $value, ...$args)
{
    foreach ($GLOBALS['magpie_test']['filters'][$hook] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }

    return $value;
}

function did_action($hook)
{
    return 1;
}

function wp_get_environment_type()
{
    return 'production';
}

function get_bloginfo($show = '')
{
    return $show === 'version' ? '6.8.1' : '';
}

function get_locale()
{
    return 'en_AU';
}

function is_multisite()
{
    return false;
}

function is_admin()
{
    return false;
}

class WP_Error
{
    private $message;

    public function __construct($code = '', $message = '')
    {
        $this->message = $message;
    }

    public function get_error_message()
    {
        return $this->message;
    }
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function wp_remote_post($url, $args = [])
{
    $GLOBALS['magpie_test']['http'][] = ['url' => $url, 'args' => $args];

    return $GLOBALS['magpie_test']['http_response'];
}

function wp_remote_retrieve_response_code($response)
{
    return is_array($response) ? ($response['response']['code'] ?? '') : '';
}

function wp_remote_retrieve_header($response, $header)
{
    return is_array($response) ? ($response['headers'][strtolower($header)] ?? '') : '';
}

function wp_remote_retrieve_body($response)
{
    return is_array($response) ? ($response['body'] ?? '') : '';
}

function wp_remote_get($url, $args = [])
{
    $GLOBALS['magpie_test']['http'][] = ['url' => $url, 'args' => $args];

    return $GLOBALS['magpie_test']['http_response'];
}

function get_site_transient($name)
{
    return $GLOBALS['magpie_test']['transients'][$name] ?? false;
}

function set_site_transient($name, $value, $ttl = 0)
{
    $GLOBALS['magpie_test']['transients'][$name] = $value;

    return true;
}

function plugin_basename($file)
{
    return basename(dirname($file)).'/'.basename($file);
}

function esc_html($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES);
}

function wpautop($text)
{
    return '<p>'.$text.'</p>';
}
