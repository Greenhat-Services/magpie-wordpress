<?php

namespace Magpie\WordPress\Tests;

use ErrorException;
use LogicException;
use Magpie\WordPress\Client;
use Magpie\WordPress\Payload;
use Magpie\WordPress\Scope;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClientTest extends TestCase
{
    /** @var FakeTransport */
    private $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport;
    }

    /** @param  array<string, mixed>  $options */
    private function client(array $options = [], ?callable $context = null): Client
    {
        return new Client($options + ['environment' => 'production', 'release' => 'abc', 'sdk_version' => '1.2.3', 'in_app_include' => [dirname(__DIR__)]], $this->transport, $context);
    }

    public function test_an_exception_becomes_an_event_with_its_causes_oldest_first(): void
    {
        $client = $this->client();
        $id = $client->captureException(new RuntimeException('Outer', 0, new LogicException('Inner')), ['handled' => false]);

        $this->assertSame(32, strlen((string) $id));
        $this->assertSame([], $this->transport->sent, 'Nothing is sent before flush().');
        $this->assertTrue($client->flush());

        $event = $this->transport->sent[0];
        $values = $event['exception']['values'];

        $this->assertSame($id, $event['event_id']);
        $this->assertSame('php', $event['platform']);
        $this->assertSame('production', $event['environment']);
        $this->assertSame('abc', $event['release']);
        $this->assertSame(['name' => 'magpie.php.wordpress', 'version' => '1.2.3'], $event['sdk']);
        $this->assertSame([LogicException::class, RuntimeException::class], array_column($values, 'type'));
        $this->assertFalse($values[1]['mechanism']['handled']);

        $thrownAt = end($values[1]['stacktrace']['frames']);
        $this->assertSame(__FILE__, $thrownAt['filename']);
        $this->assertTrue($thrownAt['in_app']);
        $this->assertStringContainsString("new RuntimeException('Outer'", $thrownAt['context_line']);
        $this->assertSame(__CLASS__.'->'.__FUNCTION__, $thrownAt['function']);
    }

    public function test_the_same_exception_is_reported_once(): void
    {
        $client = $this->client();
        $e = new RuntimeException('Once');

        $this->assertNotNull($client->captureException($e));
        $this->assertNull($client->captureException($e));
        $this->assertSame(1, $client->pending());
    }

    public function test_a_disabled_client_captures_nothing(): void
    {
        $client = new Client([], null);

        $this->assertFalse($client->enabled());
        $this->assertNull($client->captureException(new RuntimeException('x')));
        $this->assertNull($client->captureMessage('x'));
        $this->assertTrue($client->flush());
    }

    public function test_ignored_exceptions_and_a_zero_sample_rate_drop_events(): void
    {
        $this->assertNull($this->client(['ignore_exceptions' => [LogicException::class]])->captureException(new LogicException('x')));
        $this->assertNull($this->client(['sample_rate' => 0.0])->captureException(new RuntimeException('x')));
    }

    public function test_before_send_can_change_or_drop_an_event(): void
    {
        $client = $this->client(['before_send' => static function (array $event) {
            return isset($event['message']) ? null : ['tags' => ['seen' => 'yes']] + $event;
        }]);

        $this->assertNull($client->captureMessage('dropped'));
        $client->captureException(new RuntimeException('kept'));
        $client->flush();

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('yes', $this->transport->sent[0]['tags']['seen']);
    }

    public function test_scope_and_context_are_merged_into_the_event(): void
    {
        $client = $this->client([], static function () {
            return ['tags' => ['wp.context' => 'front'], 'contexts' => ['wordpress' => ['version' => '6.8']], 'request' => ['url' => 'https://a.test/']];
        });

        $client->configureScope(static function (Scope $scope) {
            $scope->setTag('tenant', 'acme')->setUser(['id' => 5])->setExtra('order', 9);
        });
        $client->addBreadcrumb(['category' => 'http', 'message' => 'GET https://api.test']);

        $client->withScope(static function (Scope $scope) use ($client) {
            $scope->setTag('only', 'here');
            $client->captureMessage('Inside', 'warning');
        });
        $client->captureMessage('Outside');
        $client->flush();

        [$inside, $outside] = $this->transport->sent;

        $this->assertSame('Inside', $inside['message']);
        $this->assertSame('warning', $inside['level']);
        $this->assertSame(['wp.context' => 'front', 'tenant' => 'acme', 'only' => 'here'], $inside['tags']);
        $this->assertSame(['id' => 5], $inside['user']);
        $this->assertSame(['order' => 9], $inside['extra']);
        $this->assertSame('6.8', $inside['contexts']['wordpress']['version']);
        $this->assertSame('php', $inside['contexts']['runtime']['name']);
        $this->assertSame('https://a.test/', $inside['request']['url']);
        $this->assertSame('GET https://api.test', $inside['breadcrumbs'][0]['message']);
        $this->assertArrayNotHasKey('only', $outside['tags']);
    }

    public function test_a_php_error_is_grouped_by_type_file_and_message(): void
    {
        $client = $this->client();
        $client->captureError(new ErrorException('Undefined array key 12', 0, E_WARNING, '/site/wp-content/themes/acme/functions.php', 40), 'Warning', 'warning', true, PHP_INT_MAX);
        $client->flush();

        $event = $this->transport->sent[0];
        $value = $event['exception']['values'][0];

        $this->assertSame('Warning', $value['type']);
        $this->assertSame('php_error', $value['mechanism']['type']);
        $this->assertSame('warning', $event['level']);
        $this->assertSame(['Warning', '/site/wp-content/themes/acme/functions.php', 'Undefined array key #'], $event['fingerprint']);
        $this->assertCount(1, $value['stacktrace']['frames']);
        $this->assertSame(40, $value['stacktrace']['frames'][0]['lineno']);
    }

    public function test_one_request_cannot_queue_an_unbounded_number_of_events(): void
    {
        $client = $this->client();

        for ($i = 0; $i < 50; $i++) {
            $client->captureMessage('Message '.$i);
        }

        $this->assertSame(30, $client->pending());
    }

    public function test_flush_reports_a_rejected_payload(): void
    {
        $this->transport->accept = false;
        $client = $this->client();
        $client->captureMessage('x');

        $this->assertFalse($client->flush());
        $this->assertSame(0, $client->pending());
    }

    public function test_long_strings_are_truncated_on_a_character_boundary(): void
    {
        $this->assertSame("aa\u{2026}", Payload::truncate('aaaaaaaaaa', 5));
        $this->assertSame("\u{00e9}\u{2026}", Payload::truncate(str_repeat("\u{00e9}", 10), 6));
        $this->assertSame('short', Payload::truncate('short', 5));
    }

    public function test_an_oversized_payload_sheds_its_optional_sections(): void
    {
        $body = Payload::encode([
            'message' => 'x',
            'breadcrumbs' => [['message' => str_repeat('a', Payload::MAX_BYTES)]],
            'exception' => ['values' => [['stacktrace' => ['frames' => [['context_line' => 'a', 'pre_context' => ['b'], 'post_context' => ['c']]]]]]],
        ]);

        $this->assertNotNull($body);
        $decoded = json_decode((string) $body, true);
        $this->assertArrayNotHasKey('breadcrumbs', $decoded);
        $this->assertSame(['context_line' => 'a'], $decoded['exception']['values'][0]['stacktrace']['frames'][0]);
        $this->assertNull(Payload::encode(['message' => str_repeat('a', Payload::MAX_BYTES + 1)]));
    }
}
