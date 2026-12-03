<?php

namespace Magpie\WordPress;

use Throwable;

/**
 * Offers new versions from the plugin's GitHub releases on the normal WordPress updates screen.
 *
 * The plugin file's `Update URI` header points at GitHub, so WordPress asks this class instead of WordPress.org
 * (and never mistakes another plugin called "magpie" for this one). Each release carries a `magpie.zip` built by
 * the release workflow; that zip is the package WordPress installs.
 */
final class Updater
{
    public const REPO = 'Greenhat-Services/magpie-wordpress';

    public const ASSET = 'magpie.zip';

    public const CACHE = 'magpie_update_release';

    private const CACHE_FOR = 21600;

    /** A failed lookup is remembered for a while too, so GitHub is not asked again on every page. */
    private const RETRY_AFTER = 3600;

    public function register(): void
    {
        add_filter('update_plugins_github.com', [$this, 'check'], 10, 3);
        add_filter('plugins_api', [$this, 'details'], 10, 3);
        add_filter('upgrader_source_selection', [$this, 'keepFolderName'], 10, 4);
    }

    /**
     * @param  mixed  $update
     * @param  array<string, mixed>  $pluginData
     * @param  string  $pluginFile
     * @return mixed
     */
    public function check($update, $pluginData = [], $pluginFile = '')
    {
        if ($pluginFile !== self::basename()) {
            return $update;
        }

        $release = $this->latest();

        if ($release === null) {
            return $update;
        }

        // WordPress compares `version` with the installed one and only offers what is newer.
        return [
            'slug' => self::slug(),
            'version' => $release['version'],
            'url' => $release['url'],
            'package' => $release['package'],
        ];
    }

    /**
     * The "View details" window on the Plugins and Updates screens.
     *
     * @param  mixed  $result
     * @param  string  $action
     * @param  object  $args
     * @return mixed
     */
    public function details($result, $action = '', $args = null)
    {
        if ($action !== 'plugin_information' || ! is_object($args) || ($args->slug ?? '') !== self::slug()) {
            return $result;
        }

        $release = $this->latest();

        if ($release === null) {
            return $result;
        }

        return (object) [
            'name' => 'Magpie',
            'slug' => self::slug(),
            'version' => $release['version'],
            'author' => 'Greenhat',
            'homepage' => 'https://github.com/'.self::REPO,
            'requires' => '5.8',
            'requires_php' => '7.4',
            'last_updated' => $release['published'],
            'download_link' => $release['package'],
            'sections' => ['changelog' => wpautop(esc_html($release['notes'] !== '' ? $release['notes'] : 'See the changelog on GitHub.'))],
        ];
    }

    /**
     * The zip unpacks to "magpie/". When the plugin lives in a folder with another name, the unpacked folder is
     * renamed to match, so WordPress replaces the plugin in place instead of installing a second copy.
     *
     * @param  mixed  $source
     * @param  mixed  $remoteSource
     * @param  mixed  $upgrader
     * @param  array<string, mixed>  $extra
     * @return mixed
     */
    public function keepFolderName($source, $remoteSource = '', $upgrader = null, $extra = [])
    {
        global $wp_filesystem;

        if (! is_string($source) || ! is_string($remoteSource) || ! is_array($extra) || ($extra['plugin'] ?? '') !== self::basename()) {
            return $source;
        }

        $wanted = rtrim($remoteSource, '/\\').'/'.self::slug().'/';

        if (rtrim($source, '/\\') === rtrim($wanted, '/') || ! is_object($wp_filesystem)) {
            return $source;
        }

        return $wp_filesystem->move($source, $wanted, true) ? $wanted : $source;
    }

    /**
     * The newest published release that has the plugin zip attached. Null when there is none or GitHub cannot be reached.
     *
     * @return array{version: string, url: string, package: string, notes: string, published: string}|null
     */
    public function latest(): ?array
    {
        $cached = get_site_transient(self::CACHE);

        if (is_array($cached)) {
            return isset($cached['version']) ? $cached : null;
        }

        $release = $this->fetch();
        set_site_transient(self::CACHE, $release ?? ['none' => true], $release === null ? self::RETRY_AFTER : self::CACHE_FOR);

        return $release;
    }

    /** @return array{version: string, url: string, package: string, notes: string, published: string}|null */
    private function fetch(): ?array
    {
        try {
            $response = wp_remote_get('https://api.github.com/repos/'.self::REPO.'/releases/latest', [
                'timeout' => 5,
                'headers' => ['Accept' => 'application/vnd.github+json'],
                'user-agent' => 'magpie-wordpress/'.MAGPIE_WP_VERSION,
            ]);

            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                return null;
            }

            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            $version = is_array($data) ? ltrim((string) ($data['tag_name'] ?? ''), 'vV') : '';

            if (! preg_match('/^\d+\.\d+(\.\d+)?([.-][0-9A-Za-z.-]+)?$/', $version)) {
                return null;
            }

            foreach ((array) ($data['assets'] ?? []) as $asset) {
                $package = is_array($asset) ? (string) ($asset['browser_download_url'] ?? '') : '';

                // Only a zip served from this repository's own releases is ever installed.
                if (($asset['name'] ?? '') === self::ASSET && strpos($package, 'https://github.com/'.self::REPO.'/releases/download/') === 0) {
                    return [
                        'version' => $version,
                        'url' => 'https://github.com/'.self::REPO.'/releases/tag/'.rawurlencode((string) $data['tag_name']),
                        'package' => $package,
                        'notes' => trim((string) ($data['body'] ?? '')),
                        'published' => (string) ($data['published_at'] ?? ''),
                    ];
                }
            }
        } catch (Throwable $e) {
            // Checking for updates must never break the site.
        }

        return null;
    }

    private static function basename(): string
    {
        return plugin_basename(MAGPIE_WP_FILE);
    }

    /** The plugin's folder name, which is how WordPress identifies it. */
    private static function slug(): string
    {
        $folder = dirname(self::basename());

        return $folder === '.' ? 'magpie' : $folder;
    }
}
