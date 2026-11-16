<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Single source of truth for "plugin directory slug" — the identifier used
 * for per-plugin selection everywhere it matters (Selective Deploy's Plugin
 * Files picker, Plugin Backup's picker, DeployTracker's per-plugin baseline):
 * a plugin file's own directory name, or the file's own basename minus .php
 * for a genuine single-file plugin living directly in wp-content/plugins/
 * (no subfolder). Matches the derivation ExportManager::resolveSelectiveFileDirs()
 * already used inline before this was extracted, so a picker's checked value
 * always maps onto exactly the directory that actually gets zipped.
 *
 * DeployGuard's own plugin is deliberately never included — the same reason
 * AutoUpdateHooks::filterPluginAutoUpdate() postpones DeployGuard's own
 * auto-update while a job runs: a Plugin Files/Plugin
 * Backup restore overwrites plugin files one at a time (FileImporter), not as
 * an atomic directory swap, and the normal use case (dev -> live) already has
 * DeployGuard running on both ends — restoring its own files while its own
 * PHP is mid-AJAX-tick risks a later tick loading a half-written, corrupted
 * copy of itself. This is the single point every consumer of PluginDirs::all()
 * inherits the exclusion from (pickers, Tracking Deploy, Selective Deploy's
 * actual file bundling); Plugin Backup's own file resolution does a separate
 * get_plugins() lookup and needs its own guard — see
 * ExportManager::resolveBackupDirs().
 */
final class PluginDirs
{
    /**
     * DeployGuard's own directory slug (e.g. 'deployguard') — the single
     * source of truth for "is this DeployGuard's own plugin", reused by
     * all()'s self-exclusion below and by anything else (e.g. ImportManager's
     * live in-admin Full Restore) that needs to recognize/skip DeployGuard's
     * own files for the same self-overwrite-while-running reason.
     */
    public static function selfSlug(): string
    {
        $self = plugin_basename(DEPLOYGUARD_PLUGIN_FILE);
        return dirname($self) === '.' ? basename($self, '.php') : dirname($self);
    }

    /**
     * Every folder a copy of DeployGuard can live in: the old name, the
     * current one, and the "-premium" folder Freemius installs Pro into.
     */
    public const COPY_SLUGS = ['deployguard', 'slnwp-deployguard', 'slnwp-deployguard-premium'];

    /** True for this copy's own folder or any other DeployGuard copy's folder. */
    public static function isDeployGuardSlug(string $slug): bool
    {
        $slug = strtolower($slug);
        return $slug === strtolower(self::selfSlug()) || in_array($slug, self::COPY_SLUGS, true);
    }

    /** @return array<string,array{file:string,name:string,version:string}> dir slug => plugin info */
    public static function all(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $self = plugin_basename(DEPLOYGUARD_PLUGIN_FILE);
        $out = [];
        foreach (get_plugins() as $file => $data) {
            if ($file === $self) {
                continue;
            }
            $slug = dirname($file) === '.' ? basename($file, '.php') : dirname($file);
            $out[$slug] = [
                'file'    => $file,
                'name'    => (string) ($data['Name'] ?? $slug),
                'version' => (string) ($data['Version'] ?? ''),
            ];
        }
        return $out;
    }
}
