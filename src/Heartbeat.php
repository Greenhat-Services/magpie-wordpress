<?php

namespace Magpie\WordPress;

use Throwable;

/**
 * An hourly WP-Cron event that checks in with Magpie. When WP-Cron stops running (no visitors and no server cron,
 * a broken loopback, a fatal error in another scheduled task), the check-ins stop and Magpie raises an alert.
 */
final class Heartbeat
{
    public const HOOK = 'magpie_heartbeat';

    public const MONITOR = 'wp-cron';

    /** The event runs hourly. WP-Cron only runs when the site is visited, so one late run is allowed before Magpie alerts. */
    private const INTERVAL_MINUTES = 120;

    /** @var Client */
    private $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    public function register(): void
    {
        add_action('init', [$this, 'schedule']);
        add_action(self::HOOK, [$this, 'checkIn']);
    }

    /** Keeps the schedule in step with the setting. */
    public function schedule(): void
    {
        $wanted = $this->client->enabled() && $this->client->option('heartbeat');
        $scheduled = wp_next_scheduled(self::HOOK);

        if ($wanted && ! $scheduled) {
            wp_schedule_event(time() + 60, 'hourly', self::HOOK);
        } elseif (! $wanted && $scheduled) {
            self::unschedule();
        }
    }

    public function checkIn(): void
    {
        $transport = $this->client->transport();

        if ($transport === null || ! $this->client->option('heartbeat')) {
            return;
        }

        try {
            $transport->send([
                'type' => 'check_in',
                'monitor' => self::MONITOR,
                'status' => 'ok',
                'interval_minutes' => self::INTERVAL_MINUTES,
            ]);
        } catch (Throwable $e) {
            // Monitoring must never break the site.
        }
    }

    public static function unschedule(): void
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }
}
