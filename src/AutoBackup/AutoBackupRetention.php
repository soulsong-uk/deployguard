<?php

namespace DeployGuard\AutoBackup;

defined('ABSPATH') || exit;

use DeployGuard\Filesystem\Fs;
use DeployGuard\Licensing\Tier;

/**
 * Deletes old automatic backup packages (created by AutoBackupHooks via
 * ExportManager::createSyncBackup(), tagged `auto: true` in their .meta
 * sidecar) once they exceed the admin-configured retention period. Manual
 * Full/Plugin/Theme backups and regular exports are never touched here,
 * regardless of age — only packages actually flagged auto.
 *
 * Within each plugin/theme/core group, the single most recent auto-backup is
 * always kept even if it's older than the cutoff, so a slug can never end up
 * with zero backups purely from expiry.
 */
class AutoBackupRetention
{
    public static function sweep(): void
    {
        // Independent of the retention_days setting below (orphan cleanup,
        // not age-based expiry) — runs every hourly tick regardless.
        self::sweepOrphanedMeta();

        // Automatic backups are Pro (2026-11-14), and so is deleting them by
        // age: a free/wporg site keeps any automatic backups it made earlier
        // until someone deletes them on the Packages page (user decision).
        if (!Tier::isPro()) {
            return;
        }

        // Defaults to 30 when never saved — must match templates/settings/
        // index.php's own default (and AdminMenu's localized
        // autoBackupRetentionDays) or a fresh install (never visited
        // Settings) would show "30 days" in the UI while this enforcement
        // silently still kept every auto-backup forever.
        $settings = (array) get_option('deployguard_auto_backup', []);
        $days     = isset($settings['retention_days']) ? (int) $settings['retention_days'] : 30;

        if ($days <= 0) {
            return;
        }

        $package_dir = WP_CONTENT_DIR . '/deployguard-packages';
        $cutoff      = time() - ($days * DAY_IN_SECONDS);

        $groups = [];
        // Both extensions - see PackageAjax::list_packages()'s identical merge.
        $files = array_merge(glob($package_dir . '/*.dg.zip') ?: [], glob($package_dir . '/*.deployguard.zip') ?: []);
        foreach ($files as $file) {
            $meta_file = $file . '.meta';
            $meta      = file_exists($meta_file) ? (json_decode(file_get_contents($meta_file), true) ?: []) : [];

            if (empty($meta['auto'])) {
                continue;
            }

            // (array) cast is load-bearing, not defensive fluff — a
            // corrupted .meta with a non-array 'subjects' value would
            // otherwise throw a TypeError straight out of implode() here,
            // fatal-ing this whole hourly sweep for every OTHER package too
            // (this runs inside the shared per-file loop), not just skipping
            // the one bad entry.
            $key = ($meta['mode'] ?? '') . '|' . implode(',', (array) ($meta['subjects'] ?? []));
            $groups[$key][] = $file;
        }

        foreach ($groups as $files) {
            usort($files, static function (string $a, string $b): int {
                return filemtime($b) - filemtime($a);
            });

            // Index 0 is the newest in this group — always kept regardless of age.
            foreach (array_slice($files, 1) as $file) {
                if (filemtime($file) >= $cutoff) {
                    continue;
                }

                // .meta cleanup is unconditional — it should never survive
                // its own zip being gone, whether Fs::delete() just removed
                // it or it fails for any reason (see sweepOrphanedMeta()'s
                // own docblock, and PackageAjax::delete_packages()'s
                // identical fix, for why a gated delete here left real
                // orphaned .meta sidecars behind in practice).
                Fs::delete($file);
                Fs::delete($file . '.meta');
            }
        }
    }

    /**
     * Deletes any .meta sidecar whose corresponding package .zip no longer
     * exists at all — independent of the retention_days setting sweep()
     * otherwise gates on, since this is orphan cleanup, not age-based
     * expiry. A .zip can go missing without its .meta (a delete that
     * removed the zip but failed/was interrupted before removing the
     * sidecar, or any removal outside the plugin's own delete path) —
     * confirmed a real orphaned .meta existed on a live test site before
     * this fix.
     */
    private static function sweepOrphanedMeta(): void
    {
        $package_dir = WP_CONTENT_DIR . '/deployguard-packages';
        $meta_files  = glob($package_dir . '/*.meta') ?: [];

        foreach ($meta_files as $meta_file) {
            $zip_file = substr($meta_file, 0, -strlen('.meta'));
            if (!file_exists($zip_file)) {
                Fs::delete($meta_file);
            }
        }
    }
}
