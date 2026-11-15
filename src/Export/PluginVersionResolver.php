<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Single source of truth for "given a plugins_api('plugin_information', ...)
 * response, what URL should I download for this plugin" — shared by every
 * caller in this codebase that needs to resolve a WordPress.org plugin
 * download link:
 *  - ReinstallAjax::ajax_reinstall_plugin() (repair-in-place — 'installed' mode)
 *  - ExportManager::resolvePluginRepoAvailability() (Full Backup / Plugin
 *    Backup's own export-time "which plugins can skip real files" check —
 *    both 'installed' and 'latest' modes)
 *
 * 'installed' mode never substitutes a different version than what's
 * actually installed — a repair or a pinned restore must never silently
 * apply an upgrade. 'latest' mode (Plugin Backup's own opt-in switch) does
 * the opposite on purpose: it was explicitly asked for as "always the
 * current version", not a pin.
 *
 * Deliberately NOT shared with the standalone installer's own
 * TickFilesAction::fetchLatestPluginInfo() — that one runs entirely outside
 * WordPress (no plugins_api(), raw HTTP + JSON instead of a stdClass
 * response), a different enough execution context that forcing a shared
 * abstraction would cost more than it'd save for what's already a small
 * amount of logic on that side.
 */
final class PluginVersionResolver
{
    /**
     * Whether $url is a real WordPress.org plugin download
     * (https://downloads.wordpress.org/…). A restore installs whatever URL a
     * package's manifest lists under plugins_from_repo, and the manifest can
     * be edited, so anything else is refused rather than installed as a
     * plugin "from WordPress.org" (audit H1). Mirrored in the standalone
     * installer as Db::isWordPressOrgDownload() — keep both in sync.
     */
    public static function isWordPressOrgDownloadUrl(string $url): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'downloads.wordpress.org'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']);
    }

    /**
     * Trimmed plugins_api() 'fields' argument — every field this resolver
     * actually needs (versions, version, download_link, all present by
     * default) plus the definitely-unneeded ones turned off to keep the API
     * response small.
     */
    public static function trimmedFields(): array
    {
        return [
            'versions'         => true,
            'sections'         => false,
            'reviews'          => false,
            'downloaded'       => false,
            'ratings'          => false,
            'active_installs'  => false,
            'banners'          => false,
            'icons'            => false,
            'compatibility'    => false,
        ];
    }

    /**
     * @param mixed  $plugin_info       Return value of plugins_api() — a stdClass response, or a WP_Error.
     * @param string $installed_version The specific version currently installed.
     * @param string $version_mode      'installed' (default) or 'latest'.
     * @return array{on_repo: bool, download_url: ?string, version: ?string}
     */
    public static function resolveDownloadUrl($plugin_info, string $installed_version, string $version_mode = 'installed'): array
    {
        if (is_wp_error($plugin_info)) {
            return ['on_repo' => false, 'download_url' => null, 'version' => null];
        }

        if ($version_mode === 'latest') {
            $download_url = $plugin_info->download_link ?? null;
            return ['on_repo' => true, 'download_url' => $download_url ?: null, 'version' => $plugin_info->version ?? null];
        }

        $versions     = (array) ($plugin_info->versions ?? []);
        $download_url = $versions[$installed_version] ?? null;

        if (!$download_url && $installed_version === ($plugin_info->version ?? null)) {
            $download_url = $plugin_info->download_link ?? null;
        }

        return ['on_repo' => true, 'download_url' => $download_url ?: null, 'version' => $installed_version];
    }
}
