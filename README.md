# Magpie for WordPress

Error tracking for WordPress sites, reporting to Magpie. Supports WordPress 5.8+ on PHP 7.4+. No Composer packages are needed on the site.

## Install

1. Download `magpie.zip` from the [latest release](https://github.com/Greenhat-Services/magpie-wordpress/releases/latest), upload it under **Plugins > Add New > Upload Plugin** and activate **Magpie**.
2. In Magpie, create an app with the **WordPress** platform and copy its DSN from **App settings > DSN keys**.
3. Paste the DSN under **Settings > Magpie**, or pin it in `wp-config.php`:

```php
define('MAGPIE_DSN', 'https://<key>@ingest.magpie.example.com/<project>');
```

4. Verify the setup with the **Send test event** button on the settings page, or:

```sh
wp magpie test
wp magpie status
```

The test fails with the reason when Magpie rejects the event (unknown key, unreachable host, oversized payload).

Nothing is sent from the `local` environment (`wp_get_environment_type()`), so a laptop's errors never reach Magpie. See `MAGPIE_DISABLED_ENVIRONMENTS` below.

### Updates

New versions appear on the normal WordPress updates screen, and can be auto-updated like any other plugin. The plugin checks this repository's latest GitHub release every few hours and installs the `magpie.zip` attached to it. No token is needed.

Sites managed with Composer can use `composer require greenhat-services/magpie-wordpress` instead.

### Catching errors in other plugins

WordPress loads plugins in alphabetical order of their folder, and Magpie only sees errors raised after it has loaded. To catch errors from every plugin, load it as a must-use plugin by creating `wp-content/mu-plugins/magpie.php`:

```php
<?php
require WP_PLUGIN_DIR.'/magpie/magpie.php';
```

The plugin can stay active under Plugins as well; it only loads once.

## What is captured

- **Uncaught exceptions and fatal errors**, including out-of-memory and parse errors, with stack traces, source context, chained causes and request details. WordPress's own "critical error" page and recovery email still work.
- **Warnings**, and optionally notices and deprecations (the Capture setting). A warning repeated on one line is sent once per page load, and one page load sends at most 10 distinct ones.
- **Failed emails** (`wp_mail_failed`) and **database errors** (`$wpdb` failures, which WordPress otherwise only writes to the PHP log). The query is sent with its values removed.
- **Whose code it was**: every error is tagged `component` with `plugin:<folder>`, `theme:<folder>`, `mu-plugin:<file>` or `core`, taken from the innermost stack frame outside WordPress core. `wp.context` says whether it was a front end, admin, AJAX, REST, cron or WP-CLI request.
- **Breadcrumbs**: outgoing HTTP calls made with the WordPress HTTP API, and redirects, leading up to an error.
- **Platform**: the PHP, WordPress and database versions and a few well-known plugin versions (WooCommerce, ACF, Elementor, Yoast SEO, Jetpack, Contact Form 7, WPML, Gravity Forms), shown on Magpie's Platform page. Sent when it changes and at most once a day.
- **Release**: `MAGPIE_RELEASE`, or the git commit of the checkout when the site is deployed from git.
- **WP-Cron heartbeat** (off by default): an hourly check-in as the `wp-cron` monitor, so Magpie alerts when scheduled tasks stop running. Best on sites where a server cron job triggers WP-Cron; on a quiet site without one, WP-Cron only runs when someone visits.

Events are delivered when the request ends, after the response has been sent to the visitor where the server supports it (`fastcgi_finish_request`), with a 3 second timeout.

### What is never sent

- Request bodies, cookies and session data.
- Credentials in headers: `Authorization`, `Cookie`, `X-WP-Nonce`, and any header whose name contains `auth`, `token`, `secret`, `session`, `nonce`, `api-key`, `signature`, `credential` or `password`.
- Client IP addresses and the signed-in user, unless "Personal data" is switched on.
- Values of query string keys that look like credentials (`password`, `pwd`, `_wpnonce`, `token`, `key`, `api_key`, `secret`, `code` and similar) are replaced with `[Filtered]`, in the request URL, the referer and URLs quoted in error messages.
- Values in SQL queries and email addresses in failed-email messages.

Source lines around each stack frame are sent. Use the `magpie_options` filter to set `context_lines` to `0`, and `magpie_before_send` to scrub anything specific to the site.

## Usage

```php
magpie()->captureException($e);
magpie()->captureMessage('Nightly import is late', 'warning');

magpie()->addBreadcrumb(['category' => 'checkout', 'message' => 'Order created']);

magpie()->configureScope(function (Magpie\WordPress\Scope $scope) {
    $scope->setTag('store', 'au')->setExtra('order', 1234);
});

magpie()->withScope(function (Magpie\WordPress\Scope $scope) {
    $scope->setTag('import', 'products');
    magpie()->captureMessage('Row skipped');   // tag applies here only
});
```

`magpie()` is safe to call when no DSN is set; nothing is sent. Guard calls with `function_exists('magpie')` in code that must work without the plugin.

## Configuration

A constant in `wp-config.php` (or an environment variable of the same name) wins over the settings page, and the field is shown as locked.

| Constant | Settings page | Default | |
|---|---|---|---|
| `MAGPIE_DSN` | DSN | none | Empty or invalid turns reporting off. |
| `MAGPIE_CAPTURE_LEVEL` | Capture | `warnings` | `fatal`, `warnings` or `all`. |
| `MAGPIE_SEND_DEFAULT_PII` | Personal data | `false` | Attach the signed-in user and client IP. |
| `MAGPIE_HEARTBEAT` | WP-Cron heartbeat | `false` | Hourly check-in. |
| `MAGPIE_ENVIRONMENT` | | `wp_get_environment_type()` | |
| `MAGPIE_DISABLED_ENVIRONMENTS` | | `local` | Comma separated environments that send nothing. Define it as `''` to send from `local` too. |
| `MAGPIE_RELEASE` | | git commit | Version string. |
| `MAGPIE_SAMPLE_RATE` | | `1.0` | Fraction of events sent. |
| `MAGPIE_TIMEOUT` | | `3` | Seconds to wait for Magpie. |

### Filters

```php
// Change any option: context_lines, in_app_include, in_app_exclude, ignore_exceptions, max_breadcrumbs ...
add_filter('magpie_options', function (array $options) {
    $options['ignore_exceptions'][] = MyPlugin\NotFound::class;
    $options['in_app_exclude'][] = WP_PLUGIN_DIR.'/some-noisy-plugin';

    return $options;
});

// Change an event before it is sent, or return null to drop it.
add_filter('magpie_before_send', function (array $event, array $hint) {
    return ($event['tags']['component'] ?? '') === 'plugin:some-noisy-plugin' ? null : $event;
}, 10, 2);
```

`magpie_options` runs while the plugin loads, so add it from a must-use plugin or from a plugin that loads before Magpie.

By default every file under `wp-content` counts as the site's own code ("in app") in stack traces, except this plugin.

## Not included yet

- Performance tracing and release health (sessions), which the Laravel SDK has.
- Browser JavaScript errors. Those are covered by `magpie-js`.

## Wire protocol

The same contract as the other Magpie SDKs (see `magpie-laravel`): `POST {scheme}://{host}/api/{project}/events` with the header `X-Magpie-Auth: Magpie magpie_version=1, magpie_key=<key>, magpie_client=magpie-wordpress/<version>`, a JSON body gzip-compressed above 4 KB and kept under 1 MB. The platform goes to `.../platform` and the heartbeat to `.../check-ins`. Events carry `sdk.name: magpie.php.wordpress` and `contexts.wordpress` (`version`, `theme`, `locale`, `multisite`).

Delivery never throws and uses the WordPress HTTP API, so the site's proxy settings apply.

## Releasing

1. Set the new version in `magpie.php` (the `Version` header and `MAGPIE_WP_VERSION`) and add a `## x.y.z` section to `CHANGELOG.md`.
2. Commit, then tag and push: `git tag v0.2.0 && git push origin v0.2.0`.

The Release workflow checks the tag against `magpie.php`, runs the tests, builds `magpie.zip` (without tests and dev files, see `.gitattributes`) and publishes a GitHub release with that section of the changelog as its notes. Sites pick it up within about six hours, or straight away with **Dashboard > Updates > Check again**.

## Testing

```sh
composer install
composer test
```

The suite runs without WordPress; `tests/stubs.php` stands in for the handful of WordPress functions the plugin calls.
