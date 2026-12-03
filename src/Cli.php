<?php

namespace Magpie\WordPress;

use WP_CLI;

/**
 * Check the Magpie connection from the command line.
 */
final class Cli
{
    /**
     * Sends a test exception to Magpie and reports whether it was accepted.
     *
     * ## EXAMPLES
     *
     *     wp magpie test
     *
     * @param  list<string>  $args
     */
    public function test($args = []): void
    {
        $result = Plugin::sendTest();

        if ($result['ok']) {
            WP_CLI::success($result['message']);

            return;
        }

        WP_CLI::error($result['message']);
    }

    /**
     * Shows whether Magpie is reporting, and with which settings.
     *
     * ## EXAMPLES
     *
     *     wp magpie status
     *
     * @param  list<string>  $args
     */
    public function status($args = []): void
    {
        $client = Plugin::client();

        WP_CLI::line('Reporting:     '.($client->enabled() ? 'yes' : 'no - '.Plugin::disabledReason()));
        WP_CLI::line('Environment:   '.$client->option('environment'));
        WP_CLI::line('Release:       '.($client->option('release') ?: 'none'));
        WP_CLI::line('Capture:       '.$client->option('capture_level'));
        WP_CLI::line('Personal data: '.($client->option('send_default_pii') ? 'sent' : 'not sent'));
        WP_CLI::line('Heartbeat:     '.($client->option('heartbeat') ? 'on' : 'off'));
    }
}
