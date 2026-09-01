<?php

namespace DeployGuard\Export;

use DeployGuard\Filesystem\Fs;
use DeployGuard\State\AbstractJobState;

defined('ABSPATH') || exit;

/**
 * Persists export job state between AJAX ticks.
 * Adapted from WPMDB MigrationState (deliciousbrains/wp-migrate-db).
 *
 * Shared set()/get()/update()/delete()/load()/cleanup() logic lives in
 * AbstractJobState — see its own docblock. This class only adds what's
 * genuinely export-specific: the option/ID prefixes, and
 * cleanupOrphanedFiles() (which checks both export AND import state by ID,
 * so it stays here rather than being duplicated onto ImportState too).
 */
class ExportState extends AbstractJobState
{
    const OPTION_PREFIX = 'deployguard_export_state_';
    const ID_PREFIX     = 'deployguard_exp_';

    /**
     * Delete temp dirs and partial ZIPs left behind by abandoned jobs.
     * A dir is orphaned when neither an export nor import state option exists for its job ID.
     */
    public static function cleanupOrphanedFiles(): void
    {
        $tmp_base = WP_CONTENT_DIR . '/deployguard-tmp';
        $pkg_base = WP_CONTENT_DIR . '/deployguard-packages';

        if (is_dir($tmp_base)) {
            foreach (scandir($tmp_base) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') { continue; }
                $path = $tmp_base . '/' . $entry;
                if (!is_dir($path)) { continue; }
                $has_state = get_option('deployguard_export_state_' . $entry) !== false
                          || get_option('deployguard_import_state_' . $entry) !== false;
                if (!$has_state) {
                    Fs::delete($path, true);
                }
            }
        }

        // Remove partial package ZIPs older than 4 hours
        if (is_dir($pkg_base)) {
            $cutoff = time() - 14400;
            foreach (glob($pkg_base . '/*.tmp.zip') ?: [] as $file) {
                if (@filemtime($file) < $cutoff) {
                    Fs::delete($file);
                }
            }
        }
    }
}
