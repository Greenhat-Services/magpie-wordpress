# Changelog

## Unreleased

- **Visitors no longer wait for a Magpie that cannot be reached.** After a send times out, cannot connect, or gets HTTP 429 or 5xx, sending pauses for 5 minutes (or Magpie's `Retry-After`, up to an hour) for every request on the site. Before, each page view with warnings waited out the 3-second timeout once per warning line: 34 seconds for a page with 10. Settings > Magpie shows the pause, and Send test event tries again at once.
- **On LiteSpeed (LSAPI), the visitor gets the page before events are sent,** through `litespeed_finish_request()`, as PHP-FPM already did through `fastcgi_finish_request()`.

## 0.1.1

- The settings page says to save the DSN first, instead of showing "No DSN is set" above a filled-in field, and explains why the test button is unavailable.

## 0.1.0

- First version. Reports uncaught exceptions, fatal errors, warnings, failed emails and database errors to Magpie, tagged with the plugin or theme at fault.
- Breadcrumbs for outgoing HTTP calls and redirects.
- Platform report (PHP, WordPress, database and well-known plugin versions).
- Optional hourly WP-Cron heartbeat.
- Updates from GitHub releases on the WordPress updates screen.
- Settings page under Settings > Magpie, `wp-config.php` constants, and `wp magpie test` / `wp magpie status`.
