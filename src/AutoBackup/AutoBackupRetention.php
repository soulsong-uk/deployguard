<?php

namespace DeployGuard\AutoBackup;

defined('ABSPATH') || exit;

use DeployGuard\Filesystem\Fs;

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
        $settings = (array) get_option('deployguard_auto_backup', []);
        $days     = (int) ($settings['retention_days'] ?? 0);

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

            $key = ($meta['mode'] ?? '') . '|' . implode(',', $meta['subjects'] ?? []);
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

                if (Fs::delete($file)) {
                    Fs::delete($file . '.meta');
                }
            }
        }
    }
}
