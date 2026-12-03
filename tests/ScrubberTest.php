<?php

namespace Magpie\WordPress\Tests;

use Magpie\WordPress\Context;
use Magpie\WordPress\Scrubber;
use PHPUnit\Framework\TestCase;

final class ScrubberTest extends TestCase
{
    public function test_credentials_in_headers_are_filtered(): void
    {
        $headers = Scrubber::headers([
            'HTTP_COOKIE' => 'wordpress_logged_in_x=secret',
            'HTTP_AUTHORIZATION' => 'Basic abc',
            'HTTP_X_WP_NONCE' => 'abc123',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_USER_AGENT' => 'Firefox',
            'HTTP_REFERER' => 'https://example.com/wp-login.php?key=abc&login=sam',
            'CONTENT_TYPE' => 'text/html',
            'SERVER_SOFTWARE' => 'nginx',
        ], false);

        $this->assertSame('[Filtered]', $headers['cookie']);
        $this->assertSame('[Filtered]', $headers['authorization']);
        $this->assertSame('[Filtered]', $headers['x-wp-nonce']);
        $this->assertArrayNotHasKey('x-forwarded-for', $headers);
        $this->assertSame('Firefox', $headers['user-agent']);
        $this->assertSame('text/html', $headers['content-type']);
        $this->assertArrayNotHasKey('server-software', $headers);
        $this->assertStringContainsString('key=%5BFiltered%5D', $headers['referer']);
        $this->assertStringContainsString('login=sam', $headers['referer']);
    }

    public function test_client_ip_headers_are_kept_with_pii(): void
    {
        $this->assertSame('203.0.113.9', Scrubber::headers(['HTTP_X_FORWARDED_FOR' => '203.0.113.9'], true)['x-forwarded-for']);
    }

    public function test_nonces_and_passwords_leave_the_query_string(): void
    {
        $this->assertSame('action=save&_wpnonce=%5BFiltered%5D&pwd=%5BFiltered%5D&page=2', Scrubber::queryString('action=save&_wpnonce=abc&pwd=hunter2&page=2'));
    }

    public function test_secret_path_segments_are_filtered(): void
    {
        $this->assertSame('/reset/[Filtered]', Scrubber::path('/reset/abc-def'));
        $this->assertSame('/order/[Filtered]/view', Scrubber::path('/order/wc_order_a8Fj2kLm9QpR4sTu7VwX/view'));
        $this->assertSame('/shop/blue-widget', Scrubber::path('/shop/blue-widget'));
    }

    public function test_webhook_urls_in_messages_are_cut_to_their_host(): void
    {
        $this->assertSame(
            'cURL error 28 for https://hooks.slack.com/[Filtered] and https://api.example.com/v1?token=%5BFiltered%5D',
            Scrubber::message('cURL error 28 for https://hooks.slack.com/services/T0/B0/xyz and https://api.example.com/v1?token=abc')
        );
    }

    public function test_database_messages_lose_the_values_they_quote(): void
    {
        $this->assertSame("Duplicate entry '[Filtered]' for key 'user_email'", Scrubber::message("Duplicate entry 'sam@example.com' for key 'user_email'"));
    }

    public function test_sql_keeps_its_shape_without_its_values(): void
    {
        $this->assertSame(
            'SELECT * FROM wp_users WHERE user_email = ? AND ID > ? LIMIT ?',
            Scrubber::sql("SELECT * FROM wp_users\n  WHERE user_email = 'sam@example.com' AND ID > 15 LIMIT 1")
        );
        $this->assertSame('UPDATE t SET name = ?', Scrubber::sql("UPDATE t SET name = 'O\\'Brien'"));
    }

    public function test_emails_are_removed(): void
    {
        $this->assertSame('Invalid address: (to): [Filtered]', Scrubber::emails('Invalid address: (to): sam@example.com'));
    }

    public function test_the_request_is_built_from_the_server_array(): void
    {
        $request = Context::request([
            'HTTPS' => 'on',
            'HTTP_HOST' => 'shop.example.com',
            'REQUEST_URI' => '/checkout/?key=abc&step=2',
            'QUERY_STRING' => 'key=abc&step=2',
            'REQUEST_METHOD' => 'post',
            'REMOTE_ADDR' => '203.0.113.9',
        ], false);

        $this->assertSame('https://shop.example.com/checkout/', $request['url']);
        $this->assertSame('POST', $request['method']);
        $this->assertSame('key=%5BFiltered%5D&step=2', $request['query_string']);
        $this->assertArrayNotHasKey('env', $request);

        $this->assertSame(['REMOTE_ADDR' => '203.0.113.9'], Context::request(['HTTP_HOST' => 'a.test', 'REMOTE_ADDR' => '203.0.113.9'], true)['env']);
    }
}
