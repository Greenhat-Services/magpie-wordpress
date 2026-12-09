<?php

namespace Magpie\WordPress\Admin;

use InvalidArgumentException;
use Magpie\WordPress\Dsn;
use Magpie\WordPress\Options;
use Magpie\WordPress\Plugin;
use Magpie\WordPress\Transport\HttpTransport;

/**
 * Settings > Magpie: the DSN, what to capture, and a button that sends a test event.
 */
final class SettingsPage
{
    private const SLUG = 'magpie';

    private const TEST_ACTION = 'magpie_send_test';

    private const NOTICE = 'magpie_test_notice';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'settings']);
        add_action('admin_post_'.self::TEST_ACTION, [$this, 'sendTest']);
        add_filter('plugin_action_links_'.plugin_basename(MAGPIE_WP_FILE), [$this, 'actionLinks']);
    }

    public function menu(): void
    {
        add_options_page('Magpie', 'Magpie', 'manage_options', self::SLUG, [$this, 'render']);
    }

    /**
     * @param  array<int|string, string>  $links
     * @return array<int|string, string>
     */
    public function actionLinks($links)
    {
        array_unshift($links, '<a href="'.esc_url(admin_url('options-general.php?page='.self::SLUG)).'">'.esc_html__('Settings', 'magpie').'</a>');

        return $links;
    }

    public function settings(): void
    {
        register_setting(self::SLUG, Options::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize'],
            'default' => Options::defaults(),
        ]);
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>
     */
    public function sanitize($input)
    {
        $saved = Options::saved();
        $input = is_array($input) ? wp_unslash($input) : [];

        // A disabled field is not submitted, so a setting pinned by a constant keeps its saved value.
        $clean = Options::clean([
            'dsn' => Options::pinned('dsn') ? $saved['dsn'] : sanitize_text_field((string) ($input['dsn'] ?? '')),
            'capture_level' => Options::pinned('capture_level') ? $saved['capture_level'] : sanitize_key((string) ($input['capture_level'] ?? '')),
            'send_default_pii' => Options::pinned('send_default_pii') ? $saved['send_default_pii'] : ! empty($input['send_default_pii']),
            'heartbeat' => Options::pinned('heartbeat') ? $saved['heartbeat'] : ! empty($input['heartbeat']),
        ]);

        if ($clean['dsn'] !== '' && ! Options::pinned('dsn')) {
            try {
                Dsn::parse($clean['dsn']);
            } catch (InvalidArgumentException $e) {
                add_settings_error(Options::OPTION, 'magpie_dsn', $e->getMessage());
                $clean['dsn'] = $saved['dsn'];
            }
        }

        return $clean;
    }

    public function sendTest(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'magpie'), 403);
        }

        check_admin_referer(self::TEST_ACTION);

        set_transient(self::NOTICE.'_'.get_current_user_id(), Plugin::sendTest(), 60);

        wp_safe_redirect(admin_url('options-general.php?page='.self::SLUG));
        exit;
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $settings = Options::settings();
        $client = Plugin::client();
        $name = Options::OPTION;

        $notice = get_transient(self::NOTICE.'_'.get_current_user_id());
        if (is_array($notice)) {
            delete_transient(self::NOTICE.'_'.get_current_user_id());
        }

        $levels = [
            'fatal' => __('Fatal errors and uncaught exceptions only', 'magpie'),
            'warnings' => __('Fatal errors, uncaught exceptions and warnings', 'magpie'),
            'all' => __('Everything, including notices and deprecations', 'magpie'),
        ];
        ?>
        <div class="wrap">
            <h1>Magpie</h1>

            <?php if (is_array($notice)) { ?>
                <div class="notice notice-<?php echo $notice['ok'] ? 'success' : 'error'; ?>"><p><?php echo esc_html((string) $notice['message']); ?></p></div>
            <?php } ?>

            <?php if ($client->enabled()) { ?>
                <div class="notice notice-success inline"><p>
                    <?php
                    /* translators: %s: environment name */
                    echo esc_html(sprintf(__('Magpie is reporting errors from the "%s" environment.', 'magpie'), (string) $client->option('environment')));
                    if ($client->option('release')) {
                        echo ' '.esc_html(sprintf(__('Release: %s.', 'magpie'), substr((string) $client->option('release'), 0, 12)));
                    }
                    ?>
                </p></div>
                <?php if (($pause = HttpTransport::pause()) !== null) { ?>
                    <div class="notice notice-warning inline"><p>
                        <?php
                        /* translators: 1: minutes left, 2: the error */
                        echo esc_html(sprintf(__('Sending is paused for %1$d more minute(s), so visitors do not wait for a Magpie that cannot be reached. Send a test event to try again now. Last error: %2$s', 'magpie'), (int) ceil(($pause['until'] - time()) / 60), $pause['reason']));
                        ?>
                    </p></div>
                <?php } ?>
            <?php } else { ?>
                <div class="notice notice-warning inline"><p>
                    <?php echo esc_html($settings['dsn'] === ''
                        ? __('Magpie is not reporting errors yet. Paste the DSN below and click Save Changes.', 'magpie')
                        : __('Magpie is not reporting errors.', 'magpie').' '.(string) Plugin::disabledReason()); ?>
                </p></div>
            <?php } ?>

            <form method="post" action="options.php">
                <?php settings_fields(self::SLUG); ?>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="magpie-dsn">DSN</label></th>
                        <td>
                            <input type="text" id="magpie-dsn" class="regular-text code" name="<?php echo esc_attr($name); ?>[dsn]"
                                value="<?php echo esc_attr($settings['dsn']); ?>" placeholder="https://key@ingest.example.com/1"
                                autocomplete="off" spellcheck="false" <?php disabled(Options::pinned('dsn')); ?>>
                            <p class="description">
                                <?php echo Options::pinned('dsn')
                                    ? esc_html__('Set by MAGPIE_DSN in wp-config.php or the environment.', 'magpie')
                                    : esc_html__('From App settings > DSN keys in Magpie. Leave empty to turn reporting off.', 'magpie'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="magpie-level"><?php esc_html_e('Capture', 'magpie'); ?></label></th>
                        <td>
                            <select id="magpie-level" name="<?php echo esc_attr($name); ?>[capture_level]" <?php disabled(Options::pinned('capture_level')); ?>>
                                <?php foreach ($levels as $value => $label) { ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['capture_level'], $value); ?>><?php echo esc_html($label); ?></option>
                                <?php } ?>
                            </select>
                            <p class="description"><?php esc_html_e('Failed emails and database errors are always reported. A repeated warning is sent once per page load.', 'magpie'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Personal data', 'magpie'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr($name); ?>[send_default_pii]" value="1" <?php checked($settings['send_default_pii']); ?> <?php disabled(Options::pinned('send_default_pii')); ?>>
                                <?php esc_html_e('Send the signed-in user (ID, username, email) and the visitor\'s IP address with each error', 'magpie'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('Cookies, passwords, nonces and request bodies are never sent.', 'magpie'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('WP-Cron heartbeat', 'magpie'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr($name); ?>[heartbeat]" value="1" <?php checked($settings['heartbeat']); ?> <?php disabled(Options::pinned('heartbeat')); ?>>
                                <?php esc_html_e('Check in with Magpie every hour, so Magpie can alert when scheduled tasks stop running', 'magpie'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('Best on sites where a server cron job triggers WP-Cron. On a quiet site without one, WP-Cron only runs when someone visits, which can look like a missed run.', 'magpie'); ?></p>
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Test the connection', 'magpie'); ?></h2>
            <p><?php esc_html_e('Sends a test exception to Magpie using the saved settings. It should appear as a new issue within a few seconds.', 'magpie'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::TEST_ACTION); ?>">
                <?php wp_nonce_field(self::TEST_ACTION); ?>
                <?php submit_button(__('Send test event', 'magpie'), 'secondary', 'submit', false, $client->enabled() ? [] : ['disabled' => 'disabled']); ?>
                <?php if (! $client->enabled()) { ?>
                    <span class="description" style="margin-left: 8px;"><?php echo esc_html($settings['dsn'] === ''
                        ? __('Save a DSN first. The test uses the saved settings, not what is typed above.', 'magpie')
                        : __('Unavailable while Magpie is not reporting errors.', 'magpie')); ?></span>
                <?php } ?>
            </form>
        </div>
        <?php
    }
}
