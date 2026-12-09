<?php

namespace Magpie\WordPress;

use InvalidArgumentException;
use Magpie\WordPress\Admin\SettingsPage;
use Magpie\WordPress\Transport\HttpTransport;
use Magpie\WordPress\Transport\Transport;
use RuntimeException;
use Throwable;

/**
 * Wires the client into WordPress.
 */
final class Plugin
{
    /** @var Client|null */
    private static $client;

    /** @var Integrations|null */
    private static $integrations;

    /** @var string|null Why nothing is being sent, for the settings page and `wp magpie status`. */
    private static $disabledReason;

    public static function boot(): void
    {
        if (self::$client !== null) {
            return;
        }

        $options = Options::resolve();
        $transport = self::transport($options);

        $options['before_send'] = static function (array $event, array $hint) {
            // Return null (or anything that is not an array) from the filter to drop the event.
            return apply_filters('magpie_before_send', $event, $hint);
        };

        $pii = (bool) $options['send_default_pii'];
        self::$client = $client = new Client($options, $transport, static function (?Throwable $cause) use ($pii) {
            return Context::resolve($pii, $cause);
        });

        if ($client->enabled()) {
            self::$integrations = new Integrations($client);
            self::$integrations->register();
            ErrorHandler::register($client, ErrorHandler::maskFor((string) $options['capture_level']), [self::class, 'finish']);
        }

        (new Heartbeat($client))->register();
        (new Updater)->register();

        if (is_admin()) {
            (new SettingsPage)->register();
        }

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            \WP_CLI::add_command('magpie', Cli::class);
        }

        register_deactivation_hook(MAGPIE_WP_FILE, [Heartbeat::class, 'unschedule']);
    }

    public static function client(): Client
    {
        if (self::$client === null) {
            self::boot();
        }

        return self::$client;
    }

    public static function disabledReason(): ?string
    {
        return self::$disabledReason;
    }

    /** Runs after every other shutdown function: collects what is left and delivers it. */
    public static function finish(): void
    {
        $client = self::$client;

        if ($client === null || ! $client->enabled()) {
            return;
        }

        try {
            if (self::$integrations !== null) {
                self::$integrations->databaseErrors();
            }

            // The visitor has their page before Magpie is contacted, where the server allows it.
            if ($client->pending() > 0) {
                self::releaseVisitor();
            }

            $client->flush();

            if (did_action('init') && ($transport = $client->transport()) !== null) {
                Platform::report($transport, (string) $client->option('environment'));
            }
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }
    }

    /**
     * Ends the response, so the visitor stops waiting while the PHP worker carries on.
     * PHP-FPM has fastcgi_finish_request(); LiteSpeed (LSAPI) has litespeed_finish_request(). Under Apache's mod_php
     * and php-cgi there is neither, and the visitor waits for the sends.
     *
     * @param  list<string>  $finishers  Tried in order; only replaced in tests.
     * @return string|null The function that ended the response.
     */
    public static function releaseVisitor(array $finishers = ['fastcgi_finish_request', 'litespeed_finish_request']): ?string
    {
        foreach ($finishers as $finish) {
            if (function_exists($finish)) {
                $finish();

                return $finish;
            }
        }

        return null;
    }

    /**
     * Sends a test event now and says whether Magpie accepted it.
     *
     * @return array{ok: bool, message: string}
     */
    public static function sendTest(): array
    {
        $client = self::client();
        $transport = $client->transport();

        if ($transport === null) {
            return ['ok' => false, 'message' => (string) (self::$disabledReason ?? 'Magpie is not configured.')];
        }

        // Asked for by an admin: try Magpie now, even while sending is paused after a failure.
        if ($transport instanceof HttpTransport) {
            $transport->resume();
        }

        // Anything captured earlier in this request is delivered first, so the result below is the test event's.
        $client->flush();

        $id = $client->captureException(new RuntimeException('This is a test exception from the Magpie WordPress plugin.'), ['mechanism' => 'test']);

        if ($id === null) {
            return ['ok' => false, 'message' => 'The test event was dropped before sending (by the sample rate or a magpie_before_send filter).'];
        }

        if ($client->flush()) {
            return ['ok' => true, 'message' => 'Test event '.substr($id, 0, 8).' was accepted by Magpie.'];
        }

        return ['ok' => false, 'message' => 'Magpie did not accept the test event. '.($transport->lastError() ?? '')];
    }

    /** @param  array<string, mixed>  $options */
    private static function transport(array $options): ?Transport
    {
        if (isset($options['transport']) && $options['transport'] instanceof Transport) {
            return $options['transport'];
        }

        if ((string) $options['dsn'] === '') {
            self::$disabledReason = 'No DSN has been saved.';

            return null;
        }

        if (in_array($options['environment'], (array) $options['disabled_environments'], true)) {
            self::$disabledReason = sprintf('Nothing is sent from the "%s" environment. Define MAGPIE_DISABLED_ENVIRONMENTS as an empty string in wp-config.php to send from it.', $options['environment']);

            return null;
        }

        try {
            return new HttpTransport(Dsn::parse((string) $options['dsn']), (float) $options['timeout']);
        } catch (InvalidArgumentException $e) {
            self::$disabledReason = $e->getMessage();

            return null;
        }
    }
}
