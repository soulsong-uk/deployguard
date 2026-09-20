<?php
/**
 * Looks up many plugins on WordPress.org's plugin_information API at once.
 *
 * plugins_api() is one blocking HTTP request per call, and a site with a few
 * dozen plugins made them one after another — ~1s each on a NAS, so 47
 * plugins ran past a 60s web-server gateway limit before the scan/init
 * request could even answer. This sends them in parallel batches
 * (WpOrg\Requests' request_multiple(), which uses curl_multi when curl is
 * available and quietly degrades to one-at-a-time otherwise) using the exact
 * same endpoint, query shape, timeout and CA bundle plugins_api() itself uses.
 * The response body is decoded the same way, so PluginVersionResolver gets
 * the same stdClass either way.
 *
 * Results are cached per (slug, installed version, mode) for a while, so a
 * repeat scan/build (and the scan-then-build flow) skips the network. A
 * definitive answer (found / not on WordPress.org) is cached; a transport
 * failure never is, so a network blip can't pin a wrong "not on the repo"
 * answer for hours.
 *
 * @package DeployGuard
 */

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

final class PluginRepoLookup
{
    private const ENDPOINT       = 'https://api.wordpress.org/plugins/info/1.2/';
    private const BATCH_SIZE     = 10;
    private const TIMEOUT        = 15;
    private const CACHE_TTL      = 12 * HOUR_IN_SECONDS;
    private const CACHE_PREFIX   = 'deployguard_repo_';

    /**
     * @param array<string,string> $installed_versions slug => installed version.
     * @return array<string,array{on_repo:bool,download_url:?string,version:?string}>
     *         Only slugs with a definitive answer are present; a slug whose
     *         lookup failed at the transport level is treated like plugins_api()'s
     *         WP_Error today (on_repo false, no download_url) so callers keep
     *         those plugins as real files.
     */
    public static function resolveAll(array $installed_versions, string $version_mode): array
    {
        $results = [];
        $todo    = [];

        foreach ($installed_versions as $slug => $installed) {
            $cached = get_transient(self::cacheKey($slug, (string) $installed, $version_mode));
            if (is_array($cached) && array_key_exists('on_repo', $cached)) {
                $results[$slug] = $cached;
            } else {
                $todo[] = $slug;
            }
        }

        foreach (array_chunk($todo, self::BATCH_SIZE) as $batch) {
            foreach (self::fetchBatch($batch) as $slug => $fetched) {
                $installed = (string) $installed_versions[$slug];
                if ($fetched['status'] === 'error') {
                    $results[$slug] = ['on_repo' => false, 'download_url' => null, 'version' => null];
                    continue; // never cached
                }
                $resolved = $fetched['status'] === 'not_found'
                    ? ['on_repo' => false, 'download_url' => null, 'version' => null]
                    : PluginVersionResolver::resolveDownloadUrl($fetched['info'], $installed, $version_mode);
                set_transient(self::cacheKey($slug, $installed, $version_mode), $resolved, self::CACHE_TTL);
                $results[$slug] = $resolved;
            }
        }

        return $results;
    }

    private static function cacheKey(string $slug, string $installed, string $version_mode): string
    {
        return self::CACHE_PREFIX . md5($slug . '|' . $installed . '|' . $version_mode);
    }

    /**
     * @param string[] $slugs
     * @return array<string,array{status:string,info:?object}> status: ok|not_found|error
     */
    private static function fetchBatch(array $slugs): array
    {
        $out = [];

        // Requests library missing (WP < 6.2 — not supported, but never fatal):
        // fall back to the ordinary one-at-a-time API.
        if (!class_exists('\WpOrg\Requests\Requests')) {
            if (!function_exists('plugins_api')) {
                require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
            }
            foreach ($slugs as $slug) {
                $info = plugins_api('plugin_information', ['slug' => $slug, 'fields' => PluginVersionResolver::trimmedFields()]);
                $out[$slug] = is_wp_error($info)
                    ? ['status' => 'error', 'info' => null]
                    : ['status' => 'ok', 'info' => $info];
            }
            return $out;
        }

        global $wp_version;
        $requests = [];
        foreach ($slugs as $slug) {
            $requests[$slug] = [
                'url'  => add_query_arg([
                    'action'  => 'plugin_information',
                    'request' => ['slug' => $slug, 'fields' => PluginVersionResolver::trimmedFields()],
                ], self::ENDPOINT),
                'type' => 'GET',
            ];
        }

        $options = [
            'timeout'   => self::TIMEOUT,
            'useragent' => 'WordPress/' . $wp_version . '; ' . home_url('/'),
            'verify'    => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
        ];

        try {
            $responses = \WpOrg\Requests\Requests::request_multiple($requests, $options);
        } catch (\Throwable $e) {
            foreach ($slugs as $slug) {
                $out[$slug] = ['status' => 'error', 'info' => null];
            }
            return $out;
        }

        foreach ($slugs as $slug) {
            $response = $responses[$slug] ?? null;
            if (!is_object($response) || !isset($response->status_code)) {
                $out[$slug] = ['status' => 'error', 'info' => null]; // a Requests exception
                continue;
            }
            $info = json_decode((string) $response->body);
            if ($response->status_code === 404 || (is_object($info) && isset($info->error))) {
                $out[$slug] = ['status' => 'not_found', 'info' => null];
            } elseif ($response->status_code === 200 && is_object($info)) {
                $out[$slug] = ['status' => 'ok', 'info' => $info];
            } else {
                $out[$slug] = ['status' => 'error', 'info' => null];
            }
        }
        return $out;
    }
}
