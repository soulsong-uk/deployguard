<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Db;
use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Manifest;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * checking whether the destination directory is writable has to happen with
 * raw is_writable(), since WP_Filesystem (which offers no equivalent
 * permission-probe anyway) requires WordPress to already be loaded, which
 * this preflight check runs specifically to determine ahead of the restore.
 * WordPress nonces don't exist here either — bootstrap.php's dispatch calls
 * State::verifySecret() (a per-download secret checked with hash_equals())
 * before routing to this class at all, the standalone-installer equivalent
 * of a nonce check. $zip_path/db_host/db_user/db_pass/db_name are (string)-
 * cast $_POST values used only to attempt a real filesystem/DB connection
 * check (never echoed, never built into a raw query) — the same "cast and
 * attempt the connection" pattern WordPress core's own wp-admin/
 * setup-config.php uses for the same purpose.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class PreflightAction
{
    public function run(): array
    {
        $zip_path = (string) ($_POST['zip_path'] ?? '');
        $db_host  = (string) ($_POST['db_host']  ?? '');
        $db_user  = (string) ($_POST['db_user']  ?? '');
        $db_pass  = (string) ($_POST['db_pass']  ?? '');
        $db_name  = (string) ($_POST['db_name']  ?? '');

        $checks = [];

        // PHP version
        $php_ok = version_compare(PHP_VERSION, '7.4', '>=');
        $checks[] = ['name' => 'PHP ' . PHP_VERSION, 'ok' => $php_ok, 'note' => $php_ok ? '' : 'PHP 7.4+ required.'];

        // ZipArchive
        $zip_ok = class_exists('ZipArchive');
        $checks[] = ['name' => 'ZipArchive', 'ok' => $zip_ok, 'note' => $zip_ok ? '' : 'ZipArchive PHP extension required (extension=zip).'];

        // PHP memory_limit — advisory only (never blocks the restore): we can't
        // reliably predict whether a given site actually needs more, and a low
        // limit that works fine for the import itself can still surface later as
        // a wp-admin "memory exhausted" fatal once the real plugin stack loads.
        $mem_limit_raw = (string) ini_get('memory_limit');
        $mem_limit     = Environment::parseMemoryLimit($mem_limit_raw);
        $mem_ok        = $mem_limit === -1 || $mem_limit >= 256 * 1024 * 1024;
        $checks[] = [
            'name' => 'PHP memory_limit',
            'ok'   => true,
            'note' => $mem_ok ? '' : ('Currently ' . $mem_limit_raw . '. Restoring a full site with several active plugins can need 256M+; the site may still work, but wp-admin could hit "memory exhausted" errors afterward. Consider raising memory_limit (.user.ini, php.ini, or your host\'s control panel) if that happens.'),
        ];

        // Write permission
        $wr_ok = is_writable(DEPLOYGUARD_INSTALLER_ROOT);
        $checks[] = ['name' => 'Write permission', 'ok' => $wr_ok, 'note' => $wr_ok ? '' : 'Server directory is not writable.'];

        // ZIP valid
        $manifest = null;
        $real_zip = '';
        try {
            $real_zip = Manifest::validateZipPath($zip_path);
            $manifest = Manifest::readManifest($real_zip);
            $src = $manifest['source']['site_url'] ?? 'unknown';
            $checks[] = ['name' => 'Package valid', 'ok' => true, 'note' => 'Source: ' . $src . ' (' . ($manifest['mode'] ?? 'unknown') . ')'];
        } catch (\Throwable $e) {
            $checks[] = ['name' => 'Package valid', 'ok' => false, 'note' => $e->getMessage()];
        }

        $mode           = $manifest['mode'] ?? '';
        $is_backup_mode = in_array($mode, ['plugin_backup', 'theme_backup', 'core_backup', 'media_backup'], true);

        if ($is_backup_mode) {
            // Files-only package, no database involved — but it can only restore
            // into an EXISTING WordPress install (unlike full_backup, which can
            // bootstrap a fresh site), so that becomes a hard requirement here.
            $core_exists = Environment::wpCoreExists();
            $note = $core_exists
                ? 'Found — files will be restored into this installation.'
                : 'Not found. This package type restores into an existing WordPress install only; upload it alongside a working wp-admin/wp-includes, or use a Full Backup package instead.';

            // Advisory only (never blocks) — a plugin/theme/core backup was made
            // against a specific WordPress version, but restoring it doesn't
            // touch core at all, so a mismatch is a compatibility heads-up, not
            // a hard requirement the way "no WP install found at all" is.
            if ($core_exists) {
                $installed_version = Environment::installedWpVersion();
                $wanted_version    = trim((string) ($manifest['source']['wp_version'] ?? ''));
                if ($installed_version !== '' && $wanted_version !== '' && $installed_version !== $wanted_version) {
                    $note .= " ⚠ This server is running WordPress {$installed_version}, but the backup was made from {$wanted_version} — not tested against this core version.";
                }
            }

            $checks[] = [
                'name' => 'Existing WordPress install',
                'ok'   => $core_exists,
                'note' => $note,
            ];

            // Plugin Backup's own opt-in mirror of full_backup's equivalent
            // check below (see that branch for the full reasoning) — only
            // Plugin Backup mode can carry plugins_from_repo at all.
            $plugins_from_repo = $manifest['plugin_backup']['plugins_from_repo'] ?? [];
            if (!empty($plugins_from_repo)) {
                $count = count($plugins_from_repo);
                if (Environment::canDownload()) {
                    $checks[] = [
                        'name' => 'Plugin files',
                        'ok'   => true,
                        'note' => $count . ' plugin(s) not included in this backup will be downloaded from WordPress.org during install.',
                    ];
                } else {
                    $checks[] = [
                        'name' => 'Plugin files',
                        'ok'   => false,
                        'note' => $count . ' plugin(s) were left out of this backup to be fetched from WordPress.org, but this server cannot download files (enable cURL or allow_url_fopen).',
                    ];
                }
            }
        } else {
            // DB connection
            if ($db_host || $db_user || $db_name) {
                $db_result = Db::testDb($db_host, $db_user, $db_pass, $db_name);
                $checks[] = ['name' => 'Database connection', 'ok' => $db_result['ok'], 'note' => $db_result['error']];
            } else {
                $checks[] = ['name' => 'Database connection', 'ok' => false, 'note' => 'DB credentials not supplied.'];
            }

            // Tables left out of this Full Backup (Settings -> Advanced, or
            // skipped while it ran). Only the package's tables are replaced,
            // so this server keeps its own copies; on an empty server they
            // simply won't exist. A heads-up, never a blocker.
            if ($manifest !== null) {
                $fb_missing = array_values(array_unique(array_merge(
                    array_filter((array) ($manifest['full_backup']['excluded_tables'] ?? []), 'is_string'),
                    array_filter((array) ($manifest['full_backup']['skipped_tables'] ?? []), 'is_string')
                )));
                if (!empty($fb_missing)) {
                    $checks[] = [
                        'name' => 'Tables not in this backup',
                        'ok'   => true,
                        'note' => 'Left out when the backup was made: ' . implode(', ', $fb_missing) . '. Any copies already in this database are kept as they are.',
                    ];
                }
            }

            // WP core
            if ($manifest !== null) {
                $core_exists = Environment::wpCoreExists();
                $core_in_zip = !$core_exists && !empty($manifest['full_backup']['include_core']);
                if ($core_exists) {
                    $installed_version = Environment::installedWpVersion();
                    $wanted_version    = trim((string) ($manifest['source']['wp_version'] ?? ''));
                    $note = 'Existing WP detected — core files will be kept.';
                    if ($installed_version !== '' && $wanted_version !== '' && $installed_version !== $wanted_version) {
                        $note .= " ⚠ This server is running WordPress {$installed_version}, but the backup was made from {$wanted_version} — the database/content being restored was not tested against this core version.";
                    }
                    $checks[] = ['name' => 'WordPress core', 'ok' => true, 'note' => $note];
                } elseif ($core_in_zip) {
                    $checks[] = ['name' => 'WordPress core', 'ok' => true, 'note' => 'Core files included in backup ZIP — will be extracted.'];
                } elseif (Environment::canDownload()) {
                    $wanted_version = trim((string) ($manifest['source']['wp_version'] ?? ''));
                    $note = $wanted_version !== ''
                        ? "Not found; will attempt to download WordPress {$wanted_version} (the version this backup was made from), falling back to the latest release if that exact version is no longer archived."
                        : 'Not found; will download the latest WordPress release from wordpress.org during install.';
                    $checks[] = ['name' => 'WordPress core', 'ok' => true, 'note' => $note];
                } else {
                    $checks[] = ['name' => 'WordPress core', 'ok' => false, 'note' => 'No WP core in ZIP, WP not installed, and server cannot download files (enable cURL or allow_url_fopen).'];
                }

                // "Include Plugin Files" was unchecked on export — plugins_from_repo
                // lists which plugin directories are NOT in this ZIP and need
                // fetching from WordPress.org during install (see TickFilesAction's
                // 'plugins_download' phase). Re-checked against WordPress.org again
                // at that point, not just trusted from export time — this check is
                // only about whether THIS server can reach WordPress.org at all.
                $plugins_from_repo = $manifest['full_backup']['plugins_from_repo'] ?? [];
                if (!empty($plugins_from_repo)) {
                    $count = count($plugins_from_repo);
                    if (Environment::canDownload()) {
                        $checks[] = [
                            'name' => 'Plugin files',
                            'ok'   => true,
                            'note' => $count . ' plugin(s) not included in this backup will be downloaded from WordPress.org during install (each is re-verified as still available at that point).',
                        ];
                    } else {
                        $checks[] = [
                            'name' => 'Plugin files',
                            'ok'   => false,
                            'note' => $count . ' plugin(s) were left out of this backup to be fetched from WordPress.org, but this server cannot download files (enable cURL or allow_url_fopen). Re-export with "Include Plugin Files" checked, or fix downloading on this server.',
                        ];
                    }
                }
            }
        }

        $all_ok = array_reduce($checks, fn($c, $x) => $c && $x['ok'], true);

        $source_url_display = '';
        if ($manifest !== null && $real_zip !== '' && !$is_backup_mode) {
            // Prefer wp-config constant (what WP actually used) over DB options row
            $config_url = Manifest::readSourceUrlFromWpConfig($real_zip);
            if ($config_url !== '') {
                $source_url_display = $config_url;
            } else {
                $src_prefix  = $manifest['source']['db_prefix'] ?? 'wp_';
                $sql_dir_pfx = rtrim($manifest['sql_dir'] ?? 'sql/tables', '/') . '/';
                $db_url = Manifest::readSourceUrlFromBackup($real_zip, $sql_dir_pfx, $src_prefix);
                $source_url_display = $db_url ?: rtrim($manifest['source']['site_url'] ?? '', '/');
            }
        }

        // Lets Step 2 offer a "disable after restore" checklist — only meaningful
        // for a Full Backup, which is the only package type that carries a full
        // active_plugins list restored wholesale.
        $active_plugins = [];
        if ($manifest !== null && $real_zip !== '' && $mode === 'full_backup' && !empty($manifest['is_pro'])) {
        }

        // Free-tier packages carrying a full_backup never populate $active_plugins
        // above (is_pro gate), so this tells the wizard to show an upgrade note
        // instead of silently omitting the checklist section.
        $plugin_checklist_locked = $manifest !== null && $mode === 'full_backup' && empty($manifest['is_pro']);

        // Drives Step 2's destructive-import advisory sentence ("wp-content
        // already exists...") — purely informational, not a blocking check,
        // so it's a plain response field rather than another $checks row.
        $wp_content_exists = $mode === 'full_backup'
            && Environment::wpCoreExists()
            && is_dir(DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-content');

        return [
            'checks'                  => $checks,
            'all_ok'                  => $all_ok,
            'source_url'              => $source_url_display,
            'mode'                    => $mode,
            'active_plugins'          => $active_plugins,
            'plugin_checklist_locked' => $plugin_checklist_locked,
            'wp_content_exists'       => $wp_content_exists,
            // Drives Step 2's "Create or reset an admin account" box — Pro
            // only (see TickSqlAction.php's own docblock on where this is
            // actually acted on). Meaningful for full_backup only; a plain
            // bare bool here regardless, same as $wp_content_exists above.
            'admin_account_available' => $mode === 'full_backup' && !empty($manifest['is_pro']),
        ];
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
