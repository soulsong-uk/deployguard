<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Maintenance;
use DeployGuard\Installer\State;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * WP_Filesystem/wp_delete_file() require WordPress to already be loaded,
 * which this code can't assume (Full Backup may run before any WordPress
 * exists on disk at all). Raw unlink()/rmdir() against the destination
 * filesystem — including self-deleting dg-installer/ itself — is the only
 * option.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
class CleanupAction
{
    public function run(): array
    {
        $state   = State::read();
        $tmp_dir = $state['tmp_dir'] ?? '';
        $zip     = $state['zip_path'] ?? '';

        if (!empty($state['maintenance_enabled'])) {
            Maintenance::disable();
        }

        if ($tmp_dir && is_dir($tmp_dir)) {
            foreach (glob($tmp_dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) { @unlink($f); }
            @rmdir($tmp_dir);
        }

        if (file_exists(DEPLOYGUARD_STATE_FILE) && !@unlink(DEPLOYGUARD_STATE_FILE)) {
            error_log('[DeployGuard Installer] Failed to delete ' . DEPLOYGUARD_STATE_FILE . ' during cleanup.');
        }

        if ($zip && file_exists($zip) && !@unlink($zip)) {
            error_log('[DeployGuard Installer] Failed to delete package ' . $zip . ' during cleanup.');
        }

        $dest_url = $state['dest_url'] ?? Environment::detectDestUrl();

        // Two things now sit on the destination site outside its normal
        // content, both loose ends to remove after a successful install:
        // - DEPLOYGUARD_INSTALLER_SELF_DIR (dg-installer/) — bootstrap, every
        //   class file, and config.php, which carries the per-package secret
        //   in plaintext.
        // - dg-installer.php, the self-extracting loader (generated on the fly
        //   by ExportAjax::buildInstallerLoaderSource(), not a shipped file)
        //   that the user uploaded as a SIBLING of dg-installer/ — a new
        //   leftover that didn't exist under the old single-file installer
        //   (which just unlinked __FILE__, itself the only thing present).
        //   It's inert once dg-installer/ is gone (it only re-extracts when
        //   dg-installer/bootstrap.php is missing), but there's no reason to
        //   leave a zip-extraction utility sitting on a live production site.
        register_shutdown_function(static function () {
            self::rrmdir(DEPLOYGUARD_INSTALLER_SELF_DIR);
            if (is_dir(DEPLOYGUARD_INSTALLER_SELF_DIR)) {
                error_log('[DeployGuard Installer] ' . DEPLOYGUARD_INSTALLER_SELF_DIR . ' still exists after cleanup — some files inside it (permissions?) could not be removed.');
            }
            $loader = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'dg-installer.php';
            if (file_exists($loader) && !@unlink($loader)) {
                error_log('[DeployGuard Installer] Failed to delete ' . $loader . ' during cleanup.');
            }
        });

        return ['redirect' => rtrim($dest_url, '/') . '/wp-admin/'];
    }

    /**
     * Recursive delete that never follows a symlink into its target — mirrors
     * the fix applied to the main plugin's Fs::delete() after a real incident
     * where a naive recursive delete followed a symlink and destroyed a
     * plugin's real source files. Nothing in dg-installer/ is expected to
     * contain symlinks, but self-deleting code is exactly the place to not
     * assume that.
     */
    private static function rrmdir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir) || is_link($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') { continue; }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
