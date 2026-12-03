<?php

namespace Magpie\WordPress\Tests;

use Magpie\WordPress\Client;
use Magpie\WordPress\ErrorHandler;
use PHPUnit\Framework\TestCase;

final class ErrorHandlerTest extends TestCase
{
    /** @var FakeTransport */
    private $transport;

    /** @var Client */
    private $client;

    /** @var list<array<int, mixed>> */
    private $passedOn = [];

    protected function setUp(): void
    {
        $this->transport = new FakeTransport;
        $this->client = new Client(['in_app_include' => [dirname(__DIR__)]], $this->transport);
        $this->passedOn = [];
    }

    /** Registers the handler on top of a recording one, runs the callback, and puts PHP's handlers back. */
    private function withHandler(string $level, callable $callback): void
    {
        set_error_handler(function (...$args) {
            $this->passedOn[] = $args;

            return true;
        });

        ErrorHandler::register($this->client, ErrorHandler::maskFor($level));
        // PHPUnit lowers error_reporting while a test runs; a site reports everything.
        $reporting = error_reporting(E_ALL);

        try {
            $callback();
        } finally {
            error_reporting($reporting);
            restore_error_handler();
            restore_error_handler();
            restore_exception_handler();
        }

        $this->client->flush();
    }

    public function test_a_warning_is_captured_with_the_frame_that_raised_it(): void
    {
        $this->withHandler('warnings', function () {
            trigger_error('Stock is negative', E_USER_WARNING);
        });

        $this->assertCount(1, $this->transport->sent);
        $value = $this->transport->sent[0]['exception']['values'][0];
        $top = end($value['stacktrace']['frames']);

        $this->assertSame('User warning', $value['type']);
        $this->assertSame('Stock is negative', $value['value']);
        $this->assertSame('warning', $this->transport->sent[0]['level']);
        $this->assertSame(__FILE__, $top['filename']);
        $this->assertStringContainsString('trigger_error', $top['context_line']);
        $this->assertSame(__CLASS__.'->{closure}', preg_replace('/\{closure.*\}/', '{closure}', $top['function']));
        $this->assertSame([], preg_grep('/handleError|trigger_error/', array_column($value['stacktrace']['frames'], 'function')));
    }

    public function test_the_previous_handler_still_runs(): void
    {
        $this->withHandler('warnings', function () {
            trigger_error('Passed on', E_USER_WARNING);
            trigger_error('Also passed on', E_USER_NOTICE);
        });

        $this->assertSame(['Passed on', 'Also passed on'], array_column($this->passedOn, 1));
    }

    public function test_notices_are_only_captured_at_the_all_level(): void
    {
        $this->withHandler('warnings', function () {
            trigger_error('Just a notice', E_USER_NOTICE);
            trigger_error('Old function', E_USER_DEPRECATED);
        });
        $this->assertCount(0, $this->transport->sent);

        $this->withHandler('all', function () {
            trigger_error('Just a notice', E_USER_NOTICE);
        });
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('info', $this->transport->sent[0]['level']);
    }

    public function test_the_fatal_level_captures_no_warnings(): void
    {
        $this->withHandler('fatal', function () {
            trigger_error('Ignored', E_USER_WARNING);
        });

        $this->assertCount(0, $this->transport->sent);
    }

    public function test_a_warning_repeated_on_one_line_is_sent_once(): void
    {
        $this->withHandler('warnings', function () {
            for ($i = 0; $i < 5; $i++) {
                trigger_error('In a loop', E_USER_WARNING);
            }
        });

        $this->assertCount(1, $this->transport->sent);
    }

    public function test_suppressed_errors_are_not_captured(): void
    {
        $this->withHandler('warnings', function () {
            @trigger_error('Silenced', E_USER_WARNING);
        });

        $this->assertCount(0, $this->transport->sent);
    }
}
