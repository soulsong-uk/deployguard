<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Db;
use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Maintenance;
use DeployGuard\Installer\Manifest;
use DeployGuard\Installer\State;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress — the
 * scratch tmp_dir created here (sys_get_temp_dir()-based, outside any
 * WordPress directory) has to use raw mkdir(), since WP_Filesystem requires
 * WordPress to already be loaded, which this restore may run before at all.
 * No WordPress nonce exists here either — bootstrap.php's dispatch calls
 * State::verifySecret() (per-download secret, hash_equals()) before routing
 * to this class, the standalone-installer equivalent. $_POST values reaching
 * this class are (string)-cast connection/path parameters used the same way
 * PreflightAction's are (see its own docblock) — attempted directly against
 * the filesystem/DB, never echoed or built into a raw query unescaped.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class StartAction
{
    public function run(): array
    {
        $zip_path = (string) ($_POST['zip_path'] ?? '');
        $real_zip = Manifest::validateZipPath($zip_path);
        $manifest = Manifest::readManifest($real_zip);
        $mode     = $manifest['mode'] ?? 'full_backup';

        if (in_array($mode, ['plugin_backup', 'theme_backup', 'core_backup', 'media_backup'], true)) {
            return $this->startBackupMode($real_zip, $manifest);
        }

        $dest_url  = rtrim((string) ($_POST['dest_url'] ?? Environment::detectDestUrl()), '/');
        if ($dest_url === '') {
            // Reachable even though the wizard pre-fills this field from
            // Environment::detectDestUrl(): if the user clears it entirely,
            // the browser submits an explicit empty string, which the ??
            // fallback above does NOT catch (it only fires on a missing key,
            // not an empty one) — so a blank field silently flowed through
            // as ''. TickSqlAction's "force siteurl/home to dest" step has
            // no guard of its own (unlike its buildUrlPairs() calls, which
            // already treat a blank dest_url as a no-op) and would blindly
            // set both options to an empty string, breaking the site outright.
            // Fail here, before anything is written, rather than discover it
            // only after the whole database has already been imported.
            throw new \Exception('A destination URL is required to restore this backup — enter the full URL of this site (e.g. https://example.com) and try again.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        $db_host   = (string) ($_POST['db_host']   ?? 'localhost');
        $db_user   = (string) ($_POST['db_user']   ?? '');
        $db_pass   = (string) ($_POST['db_pass']   ?? '');
        $db_name   = (string) ($_POST['db_name']   ?? '');
        $db_prefix = (string) ($_POST['db_prefix'] ?? 'wp_');
        $db_prefix = preg_replace('/[^a-zA-Z0-9_]/', '', $db_prefix) ?: 'wp_';

        // Step 2's "Delete existing wp-content before restoring" checkbox — a
        // single boolean, unlike plugins_to_disable below, so no JSON decode
        // is needed. Only meaningful when core_exists (below), since that's
        // the only case where wp-content could already have anything in it.
        $destructive_import = !empty($_POST['destructive_import']);

        // If wp-config.php exists, override DB settings from it
        $wp_config_exists = Environment::wpConfigExists();
        if ($wp_config_exists) {
            $cfg = Db::readWpConfigDb();
            if (!empty($cfg['DB_HOST']))     { $db_host   = $cfg['DB_HOST']; }
            if (!empty($cfg['DB_USER']))     { $db_user   = $cfg['DB_USER']; }
            if (isset($cfg['DB_PASSWORD']))  { $db_pass   = $cfg['DB_PASSWORD']; }
            if (!empty($cfg['DB_NAME']))     { $db_name   = $cfg['DB_NAME']; }
            if (!empty($cfg['TABLE_PREFIX'])) { $db_prefix = $cfg['TABLE_PREFIX']; }
        }

        $src_prefix  = $manifest['source']['db_prefix'] ?? 'wp_';
        $source_url  = rtrim($manifest['source']['site_url'] ?? '', '/');

        // Priority 1: WP_SITEURL/WP_HOME constant from backed-up wp-config.php.
        // WordPress uses the constant over the DB value, so page links in the content
        // match the constant — not whatever is stored in wp_options.siteurl.
        $config_source_url = Manifest::readSourceUrlFromWpConfig($real_zip);
        if ($config_source_url !== '') {
            $source_url = $config_source_url;
        }

        // Priority 2: actual siteurl row from the options SQL file.
        // If it differs from the primary source URL (e.g. an old value masked by the constant),
        // store it separately so tick_sql can replace both occurrences.
        $sql_dir       = rtrim($manifest['sql_dir'] ?? 'sql/tables', '/') . '/';
        $db_source_url = Manifest::readSourceUrlFromBackup($real_zip, $sql_dir, $src_prefix);
        $aux_source_url = ($db_source_url !== '' && $db_source_url !== $source_url) ? $db_source_url : '';
        $tables = $manifest['full_backup']['tables'] ?? [];

        // Preflight: confirm every table the manifest claims to include actually has a
        // SQL file in the ZIP, before starting the restore — rather than discovering a
        // missing table mid-tick (TickSqlAction's getStream()===false skip) or, worse,
        // only after all tables report done, via an unrelated query against a table that
        // never got imported. Catches an incomplete/corrupt package immediately with a
        // clear message instead of a late, confusing failure.
        $missing_tables = [];
        if (!empty($tables)) {
            $zip = new \ZipArchive();
            if ($zip->open($real_zip) === true) {
                foreach ($tables as $table) {
                    if ($zip->locateName($sql_dir . $table . '.sql') === false) {
                        $missing_tables[] = $table;
                    }
                }
                $zip->close();
            }
        }
        if (!empty($missing_tables)) {
            // esc_html() has no fallback here (see Wizard.php's class-level note:
            // this whole installer runs before WordPress loads). Not actually an
            // HTML-injection risk either way: bootstrap.php's catch handler
            // JSON-encodes getMessage() and assets/wizard.js's showErr() renders
            // it via .textContent, never innerHTML. The ignore must sit on the
            // throw line itself, not the assignment above it — PHPCS flags
            // wherever the string actually enters new \Exception(), not where
            // it was built.
            $missing_tables_message = 'This backup package is incomplete — missing SQL for: ' . implode(', ', $missing_tables)
                . '. Re-export from the source site and try again.';
            throw new \Exception($missing_tables_message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $core_exists = Environment::wpCoreExists();
        $core_in_zip = !$core_exists && !empty($manifest['full_backup']['include_core']);

        // Only an existing WordPress install has anything for wp_maintenance()
        // to check a `.maintenance` file against — a fresh restore onto an
        // empty server (no core_exists) has no WordPress yet to protect.
        $maintenance_enabled = $core_exists;
        if ($maintenance_enabled) {
            Maintenance::enable();
        }

        $plugins_to_disable = [];

        $admin_account = null;

        // Determine first files phase
        if ($core_exists) {
            $files_phase = $destructive_import ? 'wipe' : 'content';
        } elseif ($core_in_zip) {
            $files_phase = 'core';
        } else {
            $files_phase = 'download';
        }

        $token   = bin2hex(random_bytes(16));
        $tmp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'deployguard-installer-' . bin2hex(random_bytes(8));
        @mkdir($tmp_dir, 0755, true);

        $state = [
            'token'            => $token,
            // Fixed for the rest of this session — see State::dbPasswordRequired().
            'auth_mode'        => State::dbPasswordRequired() ? 'db_password' : 'secret',
            'zip_path'         => $real_zip,
            'manifest'         => $manifest,
            'dest_url'         => $dest_url,
            'source_url'       => $source_url,
            'aux_source_url'   => $aux_source_url,
            'db_host'          => $db_host,
            'db_user'          => $db_user,
            'db_pass'          => $db_pass,
            'db_name'          => $db_name,
            'db_prefix'        => $db_prefix,
            'src_prefix'       => $src_prefix,
            'wp_config_exists' => $wp_config_exists,
            'tables'           => $tables,
            'sql_dir'          => $sql_dir,
            'phase'            => 'files',
            'files_phase'      => $files_phase,
            'files_index'      => 0,
            'files_num'        => 0,
            'sql_index'        => 0,
            'sql_offset'       => 0,
            'tmp_dir'          => $tmp_dir,
            'plugins_to_disable' => $plugins_to_disable,
            'maintenance_enabled' => $maintenance_enabled,
            'destructive_import' => $destructive_import,
            'admin_account'    => $admin_account,
        ];

        State::write($state);
        return ['token' => $token];
    }

    /**
     * Simplified state setup for Plugin/Theme/Core Backup packages — no DB
     * credentials, no URL detection, no wp-config writing. TickFilesAction
     * branches on manifest.mode to run the simpler single-phase extraction, and
     * the JS skips straight from "files done" to the completion step (no SQL
     * phase exists for these package types).
     */
    private function startBackupMode(string $real_zip, array $manifest): array
    {
        $token   = bin2hex(random_bytes(16));
        $tmp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'deployguard-installer-' . bin2hex(random_bytes(8));
        @mkdir($tmp_dir, 0755, true);

        // Plugin/Theme/Core Backup packages only ever restore into an
        // existing WordPress install (PreflightAction requires it), so
        // WordPress is always present here — unlike the full_backup branch
        // above, no core_exists check is needed before enabling.
        Maintenance::enable();

        $state = [
            'token'       => $token,
            'auth_mode'   => State::dbPasswordRequired() ? 'db_password' : 'secret',
            'zip_path'    => $real_zip,
            'manifest'    => $manifest,
            'phase'       => 'files',
            'files_index' => 0,
            'files_num'   => 0,
            'tmp_dir'     => $tmp_dir,
            'maintenance_enabled' => true,
        ];

        State::write($state);
        return ['token' => $token];
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
