<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Db;
use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Filesystem;
use DeployGuard\Installer\Maintenance;
use DeployGuard\Installer\State;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress — for
 * Full Backup it may be extracting files onto a server where WordPress
 * doesn't exist on disk yet at all, so WP_Filesystem (which requires
 * WordPress to already be loaded) is never an option; raw mkdir/fopen/fclose
 * against the destination filesystem is the only way this can work. The
 * exception message thrown here (ExceptionNotEscaped) is never echoed as raw
 * HTML — bootstrap.php's AJAX dispatcher only ever surfaces it through
 * json_encode(). The one error_log() call (refusing to wipe through a
 * wp-content symlink) is a genuine safety-refusal log, not debug chatter.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions.error_log_error_log
class TickFilesAction
{
    public function run(): array
    {
        $state    = State::read();
        $mode     = $state['manifest']['mode'] ?? 'full_backup';
        $budget   = 3.0;
        $start    = microtime(true);

        // Re-stamp .maintenance's timestamp each tick — WP stops honouring the
        // file 10 minutes past whatever time it last saw here (see Maintenance's
        // docblock), so a restore spanning many ticks needs this refreshed on
        // every call, not just once in StartAction.
        if (!empty($state['maintenance_enabled'])) {
            Maintenance::enable();
        }

        if (in_array($mode, ['plugin_backup', 'theme_backup', 'core_backup'], true)) {
            return $this->tickFilesBackupMode($state, $mode, $budget, $start);
        }

        $zip_path = $state['zip_path'];
        $dest_dir = DEPLOYGUARD_INSTALLER_ROOT;

        // ── Phase A: download wordpress.org core ─────────────────────────────
        if ($state['files_phase'] === 'download') {
            $core_zip = $state['tmp_dir'] . DIRECTORY_SEPARATOR . 'wordpress-core.zip';
            $fell_back = false;
            if (!file_exists($core_zip)) {
                $source_version = trim((string) ($state['manifest']['source']['wp_version'] ?? ''));

                $result = ['ok' => false];
                if ($source_version !== '') {
                    $result = Db::downloadUrlToFile(
                        "https://wordpress.org/wordpress-{$source_version}-no-content.zip",
                        $core_zip
                    );
                }

                if (!$result['ok']) {
                    // wordpress.org has no "latest-no-content" alias (only version-pinned
                    // -no-content zips exist) — fall back to the full latest.zip instead.
                    // The extraction step below already discards wp-content/ regardless,
                    // so this only costs a bit of extra bandwidth in this fallback case.
                    $fell_back = $source_version !== ''; // only a fallback if we actually had a version to try
                    $result = Db::downloadUrlToFile('https://wordpress.org/latest.zip', $core_zip);
                    if (!$result['ok']) {
                        throw new \Exception('Cannot download WordPress core: ' . ($result['error'] ?? 'unknown error'));
                    }
                }

                $state['core_version_fallback'] = $fell_back;
                $state['core_version_wanted']   = $source_version;

                // Reset index now that we have the file
                $state['files_index'] = 0;
                $state['files_num']   = 0;
            }
            $fell_back = !empty($state['core_version_fallback']);

            $zip     = new \ZipArchive();
            if ($zip->open($core_zip) !== true) { throw new \Exception('Cannot open downloaded WordPress ZIP.'); }
            $num     = $zip->numFiles;
            if ($state['files_num'] === 0) { $state['files_num'] = $num; }

            $idx = $state['files_index'];
            for (; $idx < $num && (microtime(true) - $start) < $budget; $idx++) {
                $name = $zip->getNameIndex($idx);
                if ($name === false || substr($name, -1) === '/') { continue; }
                $rel = preg_replace('#^wordpress/#', '', $name);
                if ($rel === '' || $rel === $name) { continue; }
                if ($rel === 'wp-config-sample.php') { continue; }
                if (strncmp($rel, 'wp-content/', 11) === 0) { continue; }
                $rel = Environment::safeRelPath($rel);
                if ($rel === null) { continue; }
                $dest = $dest_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                @mkdir(dirname($dest), 0755, true);
                $stream = $zip->getStream($name);
                if ($stream !== false) {
                    $fp = @fopen($dest, 'wb');
                    if ($fp) { stream_copy_to_stream($stream, $fp); fclose($fp); }
                    fclose($stream);
                }
            }
            $zip->close();
            $state['files_index'] = $idx;

            $warning = $fell_back
                ? "⚠ WordPress {$state['core_version_wanted']} is no longer archived — installing the latest release instead. "
                : '';

            if ($idx >= $num) {
                $state['files_phase'] = !empty($state['destructive_import']) ? 'wipe' : 'content';
                $state['files_index'] = 0;
                $state['files_num']   = 0;
                State::write($state);
                return ['done' => false, 'progress' => 33, 'message' => $warning . 'WordPress core downloaded. Extracting wp-content…'];
            }
            State::write($state);
            $pct = $num > 0 ? (int) round($idx / $num * 33) : 0;
            return ['done' => false, 'progress' => $pct, 'message' => $warning . 'Downloading WordPress core…'];
        }

        // ── Phase (optional): wipe destination wp-content before extracting ──
        // Only ever entered when the Step 2 "Delete existing wp-content before
        // restoring" checkbox was ticked (StartAction sets destructive_import
        // and routes files_phase here instead of straight to 'content') — the
        // default, unticked behaviour is unchanged: extraction below only ever
        // adds/overwrites individual files, never clearing the destination
        // first. Budget-checked and resumable per top-level wp-content entry
        // (files_index), same shape as every other phase in this file — the
        // listing itself is one-shot (cheap: bounded by directory-entry count,
        // not file count), but each entry's actual delete only advances
        // files_index once fully removed, so a request that runs long mid-
        // delete just re-attempts (harmlessly) on the next tick rather than
        // skipping or double-processing anything.
        if ($state['files_phase'] === 'wipe') {
            $wipe_dir = $dest_dir . DIRECTORY_SEPARATOR . 'wp-content';

            // wp-content itself being a symlink (some hosts do this) is the one
            // case Filesystem::rrmdir()'s own top-level guard would also refuse —
            // checked here too so a clear reason gets logged and the restore
            // still makes forward progress instead of looping on this phase.
            // Likewise if wp-content simply doesn't exist yet (a fresh-bootstrap
            // restore that skipped the download/core phases some other way) —
            // nothing to wipe, move straight on.
            if (is_link($wipe_dir) || !is_dir($wipe_dir)) {
                if (is_link($wipe_dir)) {
                    error_log('[DeployGuard Installer] wp-content is a symlink — refusing to wipe through it. Skipping destructive import for this run.');
                }
                $state['files_phase'] = 'content';
                $state['files_index'] = 0;
                $state['files_num']   = 0;
                State::write($state);
                return ['done' => false, 'progress' => 33, 'message' => 'Extracting wp-content…'];
            }

            if (empty($state['wipe_entries']) && $state['files_index'] === 0) {
                $entries = [];
                foreach (scandir($wipe_dir) ?: [] as $item) {
                    if ($item === '.' || $item === '..') { continue; }
                    $entries[] = $item;
                }
                $state['wipe_entries'] = $entries;
                $state['files_num']    = count($entries);
            }

            $entries = $state['wipe_entries'];
            $idx     = $state['files_index'];
            $num     = $state['files_num'];
            for (; $idx < $num && (microtime(true) - $start) < $budget; $idx++) {
                $path = $wipe_dir . DIRECTORY_SEPARATOR . $entries[$idx];
                if (is_link($path)) {
                    @unlink($path);
                } elseif (is_dir($path)) {
                    Filesystem::rrmdir($path);
                } else {
                    @unlink($path);
                }
            }
            $state['files_index'] = $idx;

            if ($idx >= $num) {
                $state['files_phase'] = 'content';
                $state['files_index'] = 0;
                $state['files_num']   = 0;
                unset($state['wipe_entries']);
                State::write($state);
                return ['done' => false, 'progress' => 33, 'message' => 'wp-content cleared. Extracting backup contents…'];
            }

            State::write($state);
            return ['done' => false, 'progress' => 33, 'message' => "Clearing existing wp-content… ({$idx}/{$num})"];
        }

        // ── Phase B/C: extract from backup ZIP ───────────────────────────────
        $is_core     = ($state['files_phase'] === 'core');
        $prefix      = $is_core ? 'files/core/' : 'files/wp-content/';
        $prefix_len  = strlen($prefix);
        $dest_base   = $is_core ? $dest_dir : ($dest_dir . DIRECTORY_SEPARATOR . 'wp-content');

        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) { throw new \Exception('Cannot open backup ZIP.'); }
        $num = $zip->numFiles;
        if ($state['files_num'] === 0) { $state['files_num'] = $num; }

        $idx = $state['files_index'];
        for (; $idx < $num && (microtime(true) - $start) < $budget; $idx++) {
            $name = $zip->getNameIndex($idx);
            if ($name === false) { continue; }
            if (strncmp($name, $prefix, $prefix_len) !== 0 || strlen($name) <= $prefix_len) { continue; }
            $rel = substr($name, $prefix_len);
            if (substr($rel, -1) === '/') { continue; }
            if ($is_core && ($rel === 'wp-config.php' || $rel === 'wp-config-sample.php')) { continue; }
            $rel = Environment::safeRelPath($rel);
            if ($rel === null) { continue; }
            $dest = $dest_base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            @mkdir(dirname($dest), 0755, true);
            $stream = $zip->getStream($name);
            if ($stream !== false) {
                $fp = @fopen($dest, 'wb');
                if ($fp) { stream_copy_to_stream($stream, $fp); fclose($fp); }
                fclose($stream);
            }
        }
        $zip->close();
        $state['files_index'] = $idx;

        // Progress: core → 0–33, content → 33–66
        $phase_pct = $num > 0 ? round($idx / $num * 33) : 33;
        $progress  = $is_core ? (int) $phase_pct : (int) (33 + $phase_pct);
        $msg       = $is_core ? 'Extracting WordPress core…' : 'Extracting wp-content…';

        if ($idx >= $num) {
            if ($is_core) {
                // Move on to the (optional) wipe phase, then content
                $state['files_phase'] = !empty($state['destructive_import']) ? 'wipe' : 'content';
                $state['files_index'] = 0;
                $state['files_num']   = 0;
                State::write($state);
                return ['done' => false, 'progress' => 33, 'message' => 'Core extracted. Extracting wp-content…'];
            } else {
                // Done — write wp-config.php if needed, then move to SQL phase
                if (!$state['wp_config_exists']) {
                    $this->writeWpConfig($state);
                }
                $state['phase'] = 'sql';
                State::write($state);
                return ['done' => true, 'progress' => 66, 'message' => 'Files extracted.'];
            }
        }

        State::write($state);
        return ['done' => false, 'progress' => $progress, 'message' => $msg];
    }

    /**
     * Simplified single-phase file extraction for Plugin/Theme/Core Backup
     * packages: no WordPress core download, no wp-config writing, no SQL phase —
     * these packages contain only files under one zip prefix (plugins/, themes/,
     * or core/), extracted directly onto an assumed-already-existing WordPress
     * install (checked as a precondition in preflight).
     */
    private function tickFilesBackupMode(array $state, string $mode, float $budget, float $start): array
    {
        ['prefix' => $prefix, 'dest' => $dest_base] = Environment::backupPrefixDest($mode);
        $prefix_len = strlen($prefix);

        $zip = new \ZipArchive();
        if ($zip->open($state['zip_path']) !== true) {
            throw new \Exception('Cannot open backup ZIP.');
        }
        $num = $zip->numFiles;
        if (($state['files_num'] ?? 0) === 0) {
            $state['files_num'] = $num;
        }

        $idx = (int) ($state['files_index'] ?? 0);
        for (; $idx < $num && (microtime(true) - $start) < $budget; $idx++) {
            $name = $zip->getNameIndex($idx);
            if ($name === false) { continue; }
            if (strncmp($name, $prefix, $prefix_len) !== 0 || strlen($name) <= $prefix_len) { continue; }
            $rel = Environment::safeRelPath(substr($name, $prefix_len));
            if ($rel === null || substr($rel, -1) === '/') { continue; }
            $dest = rtrim($dest_base, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            @mkdir(dirname($dest), 0755, true);
            $stream = $zip->getStream($name);
            if ($stream !== false) {
                $fp = @fopen($dest, 'wb');
                if ($fp) { stream_copy_to_stream($stream, $fp); fclose($fp); }
                fclose($stream);
            }
        }
        $zip->close();
        $state['files_index'] = $idx;

        $progress = $num > 0 ? (int) round($idx / $num * 100) : 100;

        if ($idx >= $num) {
            $state['phase'] = 'done';
            // Lift maintenance mode now the restore has actually finished — see the
            // matching fix/comment in TickSqlAction.php's SQL-phase completion path
            // (Plugin/Theme/Core Backup restores never run that phase, so this is
            // their only completion point).
            if (!empty($state['maintenance_enabled'])) {
                Maintenance::disable();
            }
            State::write($state);
            return ['done' => true, 'progress' => 100, 'message' => 'Files restored.'];
        }

        State::write($state);
        return ['done' => false, 'progress' => $progress, 'message' => 'Restoring files…'];
    }

    private function writeWpConfig(array $state): void
    {
        $salts = '';
        if (Environment::canDownload()) {
            try {
                if (function_exists('curl_init')) {
                    $ch = curl_init('https://api.wordpress.org/secret-key/1.1/salt/');
                    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
                    $r = curl_exec($ch);
                    curl_close($ch);
                    if ($r) { $salts = $r; }
                } else {
                    $r = @file_get_contents('https://api.wordpress.org/secret-key/1.1/salt/');
                    if ($r) { $salts = $r; }
                }
            } catch (\Throwable $e) { /* fall through to local generation */ }
        }
        if (empty($salts)) {
            $keys  = ['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'];
            $lines = [];
            foreach ($keys as $k) {
                $val    = bin2hex(random_bytes(32));
                $lines[] = "define( '{$k}', '{$val}' );";
            }
            $salts = implode("\n", $lines);
        }

        // Escape values for PHP single-quoted strings
        $esc = function (string $v): string {
            return str_replace(['\\', "'"], ['\\\\', "\\'"], $v);
        };

        $db_name   = $esc($state['db_name']);
        $db_user   = $esc($state['db_user']);
        $db_pass   = $esc($state['db_pass']);
        $db_host   = $esc($state['db_host']);
        $db_prefix = $esc($state['db_prefix']);

        $config = "<?php\ndefine( 'DB_NAME',     '{$db_name}' );\ndefine( 'DB_USER',     '{$db_user}' );\ndefine( 'DB_PASSWORD', '{$db_pass}' );\ndefine( 'DB_HOST',     '{$db_host}' );\ndefine( 'DB_CHARSET',  'utf8mb4' );\ndefine( 'DB_COLLATE',  '' );\n\n{$salts}\n\n\$table_prefix = '{$db_prefix}';\n\ndefine( 'WP_MEMORY_LIMIT', '256M' );\ndefine( 'WP_MAX_MEMORY_LIMIT', '256M' );\n\ndefine( 'WP_DEBUG', false );\n\nif ( ! defined( 'ABSPATH' ) ) {\n    define( 'ABSPATH', __DIR__ . '/' );\n}\nrequire_once ABSPATH . 'wp-settings.php';\n";

        file_put_contents(DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-config.php', $config);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions
