<?php

namespace Magpie\WordPress\Tests;

use Magpie\WordPress\Updater;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class UpdaterTest extends TestCase
{
    /** The tests run from a checkout, so the plugin's folder is whatever the repository folder is called. */
    private const FILE = 'magpie-wordpress/magpie.php';

    protected function setUp(): void
    {
        $GLOBALS['magpie_test']['transients'] = [];
        $GLOBALS['magpie_test']['http'] = [];
        unset($GLOBALS['wp_filesystem']);
        $this->github(['tag_name' => 'v0.2.0']);
    }

    /** @param  array<string, mixed>  $release */
    private function github(array $release, int $status = 200): void
    {
        $release += [
            'body' => "- Fixes <b>things</b>",
            'published_at' => '2026-12-03T00:00:00Z',
            'assets' => [
                ['name' => 'source.tar.gz', 'browser_download_url' => 'https://github.com/Greenhat-Services/magpie-wordpress/releases/download/v0.2.0/source.tar.gz'],
                ['name' => 'magpie.zip', 'browser_download_url' => 'https://github.com/Greenhat-Services/magpie-wordpress/releases/download/v0.2.0/magpie.zip'],
            ],
        ];

        $GLOBALS['magpie_test']['http_response'] = ['response' => ['code' => $status], 'body' => json_encode($release)];
    }

    public function test_the_latest_release_is_offered_with_its_zip(): void
    {
        $update = (new Updater)->check(false, [], self::FILE);

        $this->assertSame([
            'slug' => 'magpie-wordpress',
            'version' => '0.2.0',
            'url' => 'https://github.com/Greenhat-Services/magpie-wordpress/releases/tag/v0.2.0',
            'package' => 'https://github.com/Greenhat-Services/magpie-wordpress/releases/download/v0.2.0/magpie.zip',
        ], $update);
        $this->assertSame('https://api.github.com/repos/Greenhat-Services/magpie-wordpress/releases/latest', $GLOBALS['magpie_test']['http'][0]['url']);
    }

    public function test_other_plugins_hosted_on_github_are_left_alone(): void
    {
        $this->assertFalse((new Updater)->check(false, [], 'another/another.php'));
        $this->assertSame([], $GLOBALS['magpie_test']['http']);
    }

    public function test_github_is_asked_once_and_the_answer_is_remembered(): void
    {
        $updater = new Updater;
        $updater->check(false, [], self::FILE);
        $updater->check(false, [], self::FILE);
        $updater->latest();

        $this->assertCount(1, $GLOBALS['magpie_test']['http']);
    }

    public function test_a_failed_lookup_offers_nothing_and_is_remembered_too(): void
    {
        $GLOBALS['magpie_test']['http_response'] = new WP_Error('http_request_failed', 'timed out');
        $updater = new Updater;

        $this->assertFalse($updater->check(false, [], self::FILE));
        $this->assertFalse($updater->check(false, [], self::FILE));
        $this->assertCount(1, $GLOBALS['magpie_test']['http']);

        $GLOBALS['magpie_test']['transients'] = [];
        $this->github(['tag_name' => 'v0.2.0'], 403);
        $this->assertNull($updater->latest());
    }

    public function test_a_release_without_the_plugin_zip_is_not_offered(): void
    {
        $this->github(['tag_name' => 'v0.2.0', 'assets' => []]);

        $this->assertNull((new Updater)->latest());
    }

    public function test_a_zip_from_anywhere_else_is_never_installed(): void
    {
        $this->github(['tag_name' => 'v0.2.0', 'assets' => [['name' => 'magpie.zip', 'browser_download_url' => 'https://evil.example.com/magpie.zip']]]);

        $this->assertNull((new Updater)->latest());
    }

    public function test_a_tag_that_is_not_a_version_is_ignored(): void
    {
        $this->github(['tag_name' => 'nightly']);

        $this->assertNull((new Updater)->latest());
    }

    public function test_the_details_window_shows_the_release_notes_escaped(): void
    {
        $updater = new Updater;

        $this->assertFalse($updater->details(false, 'plugin_information', (object) ['slug' => 'woocommerce']));
        $this->assertFalse($updater->details(false, 'query_plugins', (object) ['slug' => 'magpie-wordpress']));

        $details = $updater->details(false, 'plugin_information', (object) ['slug' => 'magpie-wordpress']);

        $this->assertSame('0.2.0', $details->version);
        $this->assertSame('https://github.com/Greenhat-Services/magpie-wordpress/releases/download/v0.2.0/magpie.zip', $details->download_link);
        $this->assertSame('<p>- Fixes &lt;b&gt;things&lt;/b&gt;</p>', $details->sections['changelog']);
    }

    public function test_the_unpacked_folder_is_renamed_to_the_installed_one(): void
    {
        $GLOBALS['wp_filesystem'] = new class
        {
            /** @var list<array{string, string}> */
            public $moves = [];

            public function move($from, $to, $overwrite = false)
            {
                $this->moves[] = [$from, $to];

                return true;
            }
        };

        $updater = new Updater;

        $this->assertSame('/tmp/up/magpie-wordpress/', $updater->keepFolderName('/tmp/up/magpie/', '/tmp/up', null, ['plugin' => self::FILE]));
        $this->assertSame([['/tmp/up/magpie/', '/tmp/up/magpie-wordpress/']], $GLOBALS['wp_filesystem']->moves);

        $this->assertSame('/tmp/up/magpie-wordpress/', $updater->keepFolderName('/tmp/up/magpie-wordpress/', '/tmp/up', null, ['plugin' => self::FILE]));
        $this->assertSame('/tmp/up/other/', $updater->keepFolderName('/tmp/up/other/', '/tmp/up', null, ['plugin' => 'other/other.php']));
        $this->assertCount(1, $GLOBALS['wp_filesystem']->moves);
    }
}
