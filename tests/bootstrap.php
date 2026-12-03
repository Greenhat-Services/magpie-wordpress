<?php

// The suite runs without WordPress: the few WordPress functions the plugin calls are stubbed in stubs.php.

// Outside this repository: the plugin never blames a frame inside its own folder.
define('ABSPATH', '/srv/site/');
define('WP_CONTENT_DIR', ABSPATH.'wp-content');
define('WP_PLUGIN_DIR', WP_CONTENT_DIR.'/plugins');
define('WPMU_PLUGIN_DIR', WP_CONTENT_DIR.'/mu-plugins');
define('MAGPIE_WP_VERSION', 'test');
define('MAGPIE_WP_FILE', dirname(__DIR__).'/magpie.php');

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/stubs.php';
