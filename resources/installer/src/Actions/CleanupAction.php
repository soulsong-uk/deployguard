<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Filesystem;
use DeployGuard\Installer\Maintenance;
use DeployGuard\Installer\State;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * WP_Filesystem/wp_delete_file() require WordPress to already be loaded,
 * which this code can't assume (Full Backup may run before any WordPress
 * exists on disk at all). Raw unlink()/rmdir() against the destination
 * filesystem — including self-deleting dg-installer/ itself — is the only
 * option. error_log() calls here are genuine cleanup-failure logging (a file/
 * dir the installer couldn't remove after a restore) — worth surviving
 * regardless of WP_DEBUG, though moot in practice: WordPress isn't loaded
 * yet in every case this file can run, so WP_DEBUG may not even be defined.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.DevelopmentFunctions.error_log_error_log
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
        // - the self-extracting loader (generated on the fly by
        //   ExportAjax::buildInstallerLoaderSource(), not a shipped file)
        //   that the user uploaded as a SIBLING of this folder. With the
        //   package deleted it has nothing left to extract, but there's no
        //   reason to leave a zip-extraction utility on a live site.
        register_shutdown_function(static function () {
            Filesystem::rrmdir(DEPLOYGUARD_INSTALLER_SELF_DIR);
            if (is_dir(DEPLOYGUARD_INSTALLER_SELF_DIR)) {
                error_log('[DeployGuard Installer] ' . DEPLOYGUARD_INSTALLER_SELF_DIR . ' still exists after cleanup — some files inside it (permissions?) could not be removed.');
            }
            // The loader that extracted this folder is named
            // <package>-dg-installer-<token>.php, and this folder is
            // dg-installer-<token> with the same token (ExportAjax::
            // download_installer()), so the token finds exactly this
            // restore's loader and no other.
            $token = substr(basename(DEPLOYGUARD_INSTALLER_SELF_DIR), strlen('dg-installer-'));
            if ($token !== '' && preg_match('/^[A-Za-z0-9]{16,}$/', $token)) {
                foreach (glob(DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . '*dg-installer-' . $token . '.php') ?: [] as $loader) {
                    if (!@unlink($loader)) {
                        error_log('[DeployGuard Installer] Failed to delete ' . $loader . ' during cleanup.');
                    }
                }
            }
        });

        return ['redirect' => rtrim($dest_url, '/') . '/wp-admin/'];
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
