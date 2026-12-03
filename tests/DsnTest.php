<?php

namespace Magpie\WordPress\Tests;

use InvalidArgumentException;
use Magpie\WordPress\Dsn;
use PHPUnit\Framework\TestCase;

final class DsnTest extends TestCase
{
    public function test_it_builds_the_ingest_endpoints(): void
    {
        $dsn = Dsn::parse('https://abc123@ingest.magpie.example.com/42');

        $this->assertSame('abc123', $dsn->publicKey);
        $this->assertSame('https://ingest.magpie.example.com/api/42/events', $dsn->endpoint());
        $this->assertSame('https://ingest.magpie.example.com/api/42/check-ins', $dsn->endpoint('check-ins'));
    }

    public function test_it_keeps_a_port_and_path_prefix(): void
    {
        $this->assertSame('http://localhost:8000/magpie/api/7/events', Dsn::parse('http://key@localhost:8000/magpie/7')->endpoint());
    }

    public function test_plain_http_is_only_allowed_for_a_local_ingest(): void
    {
        $this->assertSame('http://magpie.test/api/1/events', Dsn::parse('http://key@magpie.test/1')->endpoint());

        $this->expectException(InvalidArgumentException::class);
        Dsn::parse('http://key@ingest.magpie.example.com/1');
    }

    /** @dataProvider invalid */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function test_it_rejects_a_malformed_dsn(string $dsn): void
    {
        $this->expectException(InvalidArgumentException::class);
        Dsn::parse($dsn);
    }

    /** @return array<string, array{string}> */
    public static function invalid(): array
    {
        return [
            'no key' => ['https://ingest.magpie.example.com/1'],
            'no project' => ['https://key@ingest.magpie.example.com'],
            'project is not a number' => ['https://key@ingest.magpie.example.com/abc'],
            'not a url' => ['nonsense'],
            'other scheme' => ['ftp://key@ingest.magpie.example.com/1'],
        ];
    }
}
