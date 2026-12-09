<?php

namespace Magpie\WordPress\Tests;

use Magpie\WordPress\Client;
use Magpie\WordPress\Context;
use Magpie\WordPress\Dsn;
use Magpie\WordPress\Heartbeat;
use Magpie\WordPress\Integrations;
use Magpie\WordPress\Options;
use Magpie\WordPress\Platform;
use Magpie\WordPress\Plugin;
use Magpie\WordPress\Release;
use Magpie\WordPress\Transport\HttpTransport;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use WP_Error;

final class WordPressTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['magpie_test']['options'] = [];
        $GLOBALS['magpie_test']['filters'] = [];
        $GLOBALS['magpie_test']['http'] = [];
        $GLOBALS['magpie_test']['http_response'] = ['response' => ['code' => 200], 'body' => '{}'];
        unset($GLOBALS['EZSQL_ERROR']);
    }

    /** An exception that looks as if it was thrown from $file. */
    private function thrownIn(string $file): RuntimeException
    {
        $e = new RuntimeException('x');
        $property = new ReflectionProperty(\Exception::class, 'file');
        $property->setAccessible(true);
        $property->setValue($e, $file);

        return $e;
    }

    public function test_the_plugin_or_theme_at_fault_is_named(): void
    {
        $this->assertSame('plugin:woocommerce', Context::component($this->thrownIn(WP_PLUGIN_DIR.'/woocommerce/includes/class-wc-cart.php')));
        $this->assertSame('theme:storefront', Context::component($this->thrownIn(WP_CONTENT_DIR.'/themes/storefront/functions.php')));
        $this->assertSame('mu-plugin:loader.php', Context::component($this->thrownIn(WPMU_PLUGIN_DIR.'/loader.php')));
        $this->assertSame('plugin:hello.php', Context::component($this->thrownIn(str_replace('/', '\\', WP_PLUGIN_DIR).'\\hello.php')));
    }

    public function test_core_is_only_blamed_when_nothing_else_is_on_the_stack(): void
    {
        // Thrown "in core", but this test file (outside WordPress) is on the stack: not a plugin, so core it is.
        $this->assertSame('core', Context::component($this->thrownIn(ABSPATH.'wp-includes/class-wp-hook.php')));
        $this->assertNull(Context::component($this->thrownIn('/somewhere/else.php')));
    }

    public function test_saved_settings_are_cleaned(): void
    {
        $this->assertSame(
            ['dsn' => 'https://k@h.test/1', 'capture_level' => 'warnings', 'send_default_pii' => true, 'heartbeat' => false],
            Options::clean(['dsn' => '  https://k@h.test/1 ', 'capture_level' => 'nonsense', 'send_default_pii' => '1', 'heartbeat' => 'false'])
        );
    }

    public function test_options_come_from_the_saved_settings_and_can_be_filtered(): void
    {
        update_option(Options::OPTION, ['dsn' => 'https://k@h.test/1', 'capture_level' => 'fatal']);
        add_filter('magpie_options', static function (array $options) {
            return ['context_lines' => 0] + $options;
        });

        $options = Options::resolve();

        $this->assertSame('https://k@h.test/1', $options['dsn']);
        $this->assertSame('fatal', $options['capture_level']);
        $this->assertSame('production', $options['environment']);
        $this->assertSame(['local'], $options['disabled_environments']);
        $this->assertSame(0, $options['context_lines']);
        $this->assertSame([WP_CONTENT_DIR], $options['in_app_include']);
        $this->assertFalse(Options::pinned('dsn'));
    }

    public function test_the_transport_posts_to_the_ingest_with_the_key(): void
    {
        $transport = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'), 2.0);

        $this->assertTrue($transport->send(['message' => 'hello']));
        $this->assertTrue($transport->send(['type' => 'check_in', 'monitor' => 'wp-cron', 'status' => 'ok']));
        $this->assertTrue($transport->send(['type' => 'platform', 'components' => ['php' => '8.3']]));

        [$event, $checkIn, $platform] = $GLOBALS['magpie_test']['http'];

        $this->assertSame('https://ingest.test/api/9/events', $event['url']);
        $this->assertSame('Magpie magpie_version=1, magpie_key=abc, magpie_client=magpie-wordpress/test', $event['args']['headers']['X-Magpie-Auth']);
        $this->assertSame('{"message":"hello"}', $event['args']['body']);
        $this->assertSame(0, $event['args']['redirection']);
        $this->assertSame('https://ingest.test/api/9/check-ins', $checkIn['url']);
        $this->assertSame('{"monitor":"wp-cron","status":"ok"}', $checkIn['args']['body']);
        $this->assertSame('https://ingest.test/api/9/platform', $platform['url']);
    }

    public function test_large_bodies_are_gzipped(): void
    {
        $transport = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));
        $transport->send(['message' => str_repeat('a', 5000)]);

        $sent = $GLOBALS['magpie_test']['http'][0]['args'];

        $this->assertSame('gzip', $sent['headers']['Content-Encoding']);
        $this->assertSame(5000, strlen(json_decode((string) gzdecode($sent['body']), true)['message']));
    }

    public function test_a_rejection_explains_itself(): void
    {
        $transport = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));

        $GLOBALS['magpie_test']['http_response'] = ['response' => ['code' => 401], 'body' => '{"error":"Unknown DSN key."}'];
        $this->assertFalse($transport->send(['message' => 'x']));
        $this->assertSame('Magpie responded with HTTP 401: Unknown DSN key.', $transport->lastError());

        $GLOBALS['magpie_test']['http_response'] = new WP_Error('http_request_failed', 'cURL error 6: Could not resolve host');
        $this->assertFalse($transport->send(['message' => 'x']));
        $this->assertSame('cURL error 6: Could not resolve host', $transport->lastError());
    }

    public function test_an_unreachable_magpie_pauses_sending_for_every_request(): void
    {
        $GLOBALS['magpie_test']['http_response'] = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 3001 milliseconds');
        $transport = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));

        $this->assertFalse($transport->send(['message' => 'first']));
        $this->assertFalse($transport->send(['message' => 'second']));
        $this->assertCount(1, $GLOBALS['magpie_test']['http'], 'the second send must not wait for the timeout again');
        $this->assertSame('Sending is paused because Magpie could not be reached: cURL error 28: Operation timed out after 3001 milliseconds', $transport->lastError());

        $pause = HttpTransport::pause();
        $this->assertNotNull($pause);
        $this->assertEqualsWithDelta(time() + HttpTransport::PAUSE_SECONDS, $pause['until'], 2);

        // The next page view is a new request with a new transport: it does not try either.
        $this->assertFalse((new HttpTransport(Dsn::parse('https://abc@ingest.test/9')))->send(['message' => 'next request']));
        $this->assertCount(1, $GLOBALS['magpie_test']['http']);
    }

    public function test_an_overloaded_magpie_pauses_for_its_retry_after_but_a_bad_key_does_not(): void
    {
        $transport = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));

        $GLOBALS['magpie_test']['http_response'] = ['response' => ['code' => 401], 'body' => '{"error":"Unknown DSN key."}'];
        $this->assertFalse($transport->send(['message' => 'x']));
        $this->assertNull(HttpTransport::pause());

        $GLOBALS['magpie_test']['http_response'] = ['response' => ['code' => 503], 'headers' => ['retry-after' => '120'], 'body' => ''];
        $this->assertFalse($transport->send(['message' => 'x']));
        $this->assertEqualsWithDelta(time() + 120, HttpTransport::pause()['until'], 2);

        $GLOBALS['magpie_test']['options'][HttpTransport::PAUSE_OPTION] = null;
        $later = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));
        $GLOBALS['magpie_test']['http_response'] = ['response' => ['code' => 429], 'headers' => ['retry-after' => '999999'], 'body' => ''];
        $this->assertFalse($later->send(['message' => 'x']));
        $this->assertEqualsWithDelta(time() + 3600, HttpTransport::pause()['until'], 2, 'Retry-After is capped at an hour');
    }

    public function test_sending_resumes_after_the_pause_or_when_asked(): void
    {
        $GLOBALS['magpie_test']['options'][HttpTransport::PAUSE_OPTION] = ['until' => time() - 1, 'reason' => 'old'];
        $transport = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));
        $this->assertTrue($transport->send(['message' => 'x']), 'an expired pause is ignored');
        $this->assertArrayNotHasKey(HttpTransport::PAUSE_OPTION, $GLOBALS['magpie_test']['options'], 'and cleared once Magpie answers');

        $GLOBALS['magpie_test']['options'][HttpTransport::PAUSE_OPTION] = ['until' => time() + 300, 'reason' => 'timed out'];
        $paused = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));
        $this->assertFalse($paused->send(['message' => 'x']));
        $paused->resume();
        $this->assertTrue($paused->send(['message' => 'x']));
        $this->assertNull(HttpTransport::pause());
    }

    public function test_the_visitor_is_released_by_the_first_finish_function_the_server_has(): void
    {
        unset($GLOBALS['magpie_test']['finished']);

        $this->assertSame('magpie_test_finish_request', Plugin::releaseVisitor(['magpie_no_such_function', 'magpie_test_finish_request']));
        $this->assertSame(1, $GLOBALS['magpie_test']['finished']);
        $this->assertNull(Plugin::releaseVisitor(['magpie_no_such_function']));
        $this->assertSame(['fastcgi_finish_request', 'litespeed_finish_request'], (new \ReflectionMethod(Plugin::class, 'releaseVisitor'))->getParameters()[0]->getDefaultValue());
    }

    public function test_outgoing_http_calls_become_breadcrumbs_but_not_the_sdks_own(): void
    {
        $fake = new FakeTransport;
        $client = new Client([], $fake);
        $integrations = new Integrations($client);

        $integrations->httpCall(['response' => ['code' => 502]], 'response', 'Requests', ['method' => 'post'], 'https://api.example.com/pay?token=abc');
        $integrations->httpCall(new WP_Error('x', 'timed out'), 'response', 'Requests', [], 'https://api.example.com/slow');
        $client->captureMessage('x');
        $client->flush();

        $crumbs = $fake->sent[0]['breadcrumbs'];

        $this->assertSame('POST https://api.example.com/pay?token=%5BFiltered%5D', $crumbs[0]['message']);
        $this->assertSame('error', $crumbs[0]['level']);
        $this->assertSame(['status' => 502], $crumbs[0]['data']);
        $this->assertSame(['error' => 'timed out'], $crumbs[1]['data']);

        $http = new HttpTransport(Dsn::parse('https://abc@ingest.test/9'));
        $own = new Client([], $http);
        (new Integrations($own))->httpCall(['response' => ['code' => 200]], 'response', 'Requests', [], 'https://ingest.test/api/9/events');
        $own->captureMessage('x');
        $own->flush();

        $this->assertStringNotContainsString('breadcrumbs', $GLOBALS['magpie_test']['http'][0]['args']['body']);
    }

    public function test_a_failed_email_is_reported_without_the_address(): void
    {
        $fake = new FakeTransport;
        $client = new Client([], $fake);

        (new Integrations($client))->mailFailed(new WP_Error('wp_mail_failed', 'Invalid address: (to): sam@example.com'));
        $client->flush();

        $this->assertSame('wp_mail failed: Invalid address: (to): [Filtered]', $fake->sent[0]['message']);
        $this->assertSame('error', $fake->sent[0]['level']);
    }

    public function test_database_errors_are_reported_once_each_without_values(): void
    {
        $GLOBALS['EZSQL_ERROR'] = [
            ['query' => "SELECT * FROM wp_missing WHERE email = 'sam@example.com'", 'error_str' => "Table 'wp.wp_missing' doesn't exist"],
            ['query' => "SELECT * FROM wp_missing WHERE email = 'kim@example.com'", 'error_str' => "Table 'wp.wp_missing' doesn't exist"],
        ];

        $fake = new FakeTransport;
        $client = new Client([], $fake);
        (new Integrations($client))->databaseErrors();
        $client->flush();

        $this->assertCount(1, $fake->sent);
        $this->assertSame("WordPress database error: Table 'wp.wp_missing' doesn't exist", $fake->sent[0]['message']);
        $this->assertSame('SELECT * FROM wp_missing WHERE email = ?', $fake->sent[0]['extra']['query']);
    }

    public function test_the_platform_is_reported_once_until_it_changes(): void
    {
        $fake = new FakeTransport;

        Platform::report($fake, 'production');
        Platform::report($fake, 'production');
        Platform::report($fake, 'staging');

        $this->assertCount(2, $fake->sent);
        $this->assertSame('platform', $fake->sent[0]['type']);
        $this->assertSame('6.8.1', $fake->sent[0]['components']['wordpress']);
        $this->assertSame(PHP_VERSION, $fake->sent[0]['components']['php']);
        $this->assertSame('staging', $fake->sent[1]['environment']);
    }

    public function test_the_heartbeat_checks_in_only_when_switched_on(): void
    {
        $off = new FakeTransport;
        (new Heartbeat(new Client(['heartbeat' => false], $off)))->checkIn();
        $this->assertSame([], $off->sent);

        $on = new FakeTransport;
        (new Heartbeat(new Client(['heartbeat' => true], $on)))->checkIn();
        $this->assertSame(['type' => 'check_in', 'monitor' => 'wp-cron', 'status' => 'ok', 'interval_minutes' => 120], $on->sent[0]);
    }

    public function test_the_release_is_read_from_a_git_checkout(): void
    {
        $dir = sys_get_temp_dir().'/magpie-wp-'.bin2hex(random_bytes(4));
        mkdir($dir.'/.git/refs/heads', 0777, true);
        $sha = str_repeat('a1', 20);

        file_put_contents($dir.'/.git/HEAD', "ref: refs/heads/main\n");
        $this->assertNull(Release::detect($dir));

        file_put_contents($dir.'/.git/packed-refs', "# pack-refs\n".str_repeat('b2', 20)." refs/heads/other\n{$sha} refs/heads/main\n");
        $this->assertSame($sha, Release::detect($dir));

        file_put_contents($dir.'/.git/refs/heads/main', str_repeat('c3', 20)."\n");
        $this->assertSame(str_repeat('c3', 20), Release::detect($dir));

        file_put_contents($dir.'/.git/HEAD', "ref: refs/../../etc/passwd\n");
        $this->assertNull(Release::detect($dir));

        array_map('unlink', [$dir.'/.git/HEAD', $dir.'/.git/packed-refs', $dir.'/.git/refs/heads/main']);
        rmdir($dir.'/.git/refs/heads');
        rmdir($dir.'/.git/refs');
        rmdir($dir.'/.git');
        rmdir($dir);
    }
}
