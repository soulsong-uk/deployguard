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

        if (in_array($mode, ['plugin_backup', 'theme_backup', 'core_backup', 'media_backup'], true)) {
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
                if (!$this->streamZipEntryToDisk($zip, $name, $dest)) { State::noteFileFailure($state, $rel); }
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
            return ['done' => false, 'progress' => $pct, 'message' => $warning . 'Downloading WordPress core…', 'kind' => 'detail'];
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
            return ['done' => false, 'progress' => 33, 'message' => "Clearing existing wp-content… ({$idx}/{$num})", 'kind' => 'detail'];
        }

        if ($state['files_phase'] === 'plugins_download') {
            return $this->tickPluginsDownload($state, $budget, $start, $dest_dir);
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
            if (!$this->streamZipEntryToDisk($zip, $name, $dest)) { State::noteFileFailure($state, $rel); }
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
                // Done extracting the ZIP's own files — write wp-config.php if
                // needed, then either fetch any repo-confirmed plugins the
                // export left out (see the 'plugins_download' phase below) or
                // move straight to the SQL phase if there are none.
                if (!$state['wp_config_exists']) {
                    $this->writeWpConfig($state);
                }
                $plugins_from_repo = $state['manifest']['full_backup']['plugins_from_repo'] ?? [];
                if (!empty($plugins_from_repo)) {
                    $state['files_phase']            = 'plugins_download';
                    $state['files_index']            = 0;
                    $state['files_num']              = 0;
                    $state['plugins_download_index'] = 0;
                    State::write($state);
                    return ['done' => false, 'progress' => 66, 'message' => 'Files extracted. Downloading plugin files from WordPress.org…'];
                }
                $state['phase'] = 'sql';
                State::write($state);
                return ['done' => true, 'progress' => 66, 'message' => 'Files extracted.'];
            }
        }

        State::write($state);
        return ['done' => false, 'progress' => $progress, 'message' => $msg, 'kind' => 'detail'];
    }

    // ── Phase D: download confirmed-fetchable plugins from WordPress.org ──
    // Reached only when the export had "Include Plugin Files" unchecked and
    // plugins_from_repo (slug => {version, download_url, name}) is non-empty —
    // see ExportManager::resolvePluginRepoAvailability(). One plugin at a
    // time: download its whole ZIP in one blocking call (same shape as the
    // WordPress-core download in Phase A), then extract it across as many
    // ticks as needed. If the pinned version's own download fails (a real
    // signal it was pulled from WordPress.org since export — time can pass
    // between backup and restore), re-queries the plugin_information JSON
    // API (fetchLatestPluginInfo() — this installer runs outside WordPress
    // with no plugins_api() available) for whatever version WordPress.org
    // currently serves and installs THAT instead, with a clear warning that
    // it isn't the exact backed-up version. Only falls all the way through
    // to "not restored" if even that fails (plugin fully delisted, or this
    // server can't reach WordPress.org at all).
    private function tickPluginsDownload(array $state, float $budget, float $start, string $dest_dir, string $manifest_key = 'full_backup'): array
    {
        $plugins_from_repo = $state['manifest'][$manifest_key]['plugins_from_repo'] ?? [];
        $slugs             = array_keys($plugins_from_repo);
        $total             = count($slugs);
        $index             = (int) ($state['plugins_download_index'] ?? 0);
        // full_backup's overall progress spans files(0-66%) -> this phase
        // (66-100%); a plugin_backup restore has no earlier SQL/core phase
        // to share the scale with, so this phase alone covers 90-100%
        // (files extraction above already covers 0-90%).
        $pct_base  = $manifest_key === 'plugin_backup' ? 90 : 66;
        $pct_range = $manifest_key === 'plugin_backup' ? 10 : 34;

        while ($index < $total && (microtime(true) - $start) < $budget) {
            $raw_slug = $slugs[$index];
            $entry    = $plugins_from_repo[$raw_slug];
            $name     = (string) ($entry['name'] ?? $raw_slug);

            // $raw_slug comes straight from the manifest bundled inside the backup
            // ZIP — untrusted, external, user-suppliable JSON (see Manifest's own
            // docblock) — and was previously used unvalidated to build the
            // extraction destination path below (only ever sanitized for the temp
            // zip filename, not rejected). Reject anything that isn't a bare slug
            // outright rather than trying to filter it, same as
            // Environment::safeSlug()'s own docblock explains.
            $slug = Environment::safeSlug($raw_slug);
            if ($slug === null) {
                $state['plugin_download_warnings'][] = 'Skipped a plugin entry in this backup with an invalid slug — the package manifest may be corrupt or tampered with.';
                $index++;
                $state['plugins_download_index'] = $index;
                $state['files_index'] = 0;
                $state['files_num']   = 0;
                continue;
            }
            $plugin_zip = $state['tmp_dir'] . DIRECTORY_SEPARATOR . 'plugin-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $slug) . '.zip';

            // Announce tick: returns immediately, no work done yet, so the
            // log genuinely shows "Downloading X" BEFORE the slow blocking
            // download call below happens — not just "Downloaded X" once
            // it's already over. Only fires once per plugin (skipped once
            // $plugin_zip exists, meaning the download already happened on
            // an earlier tick and we're just resuming extraction).
            if (!file_exists($plugin_zip) && (int) ($state['plugins_download_announced'] ?? -1) !== $index) {
                $state['plugins_download_announced'] = $index;
                State::write($state);
                $pct = $pct_base + (int) round($index / max($total, 1) * $pct_range);
                return ['done' => false, 'progress' => min($pct, 99), 'message' => "Downloading \"{$name}\" from WordPress.org… (" . ($index + 1) . "/{$total})"];
            }

            if (!file_exists($plugin_zip)) {
                // Only a real WordPress.org download is fetched straight from
                // the manifest; anything else is treated as a failed download,
                // so the lookup by slug below gets the URL from WordPress.org.
                $manifest_url = (string) ($entry['download_url'] ?? '');
                $result = Db::isWordPressOrgDownload($manifest_url)
                    ? Db::downloadUrlToFile($manifest_url, $plugin_zip)
                    : ['ok' => false];
                if (!$result['ok']) {
                    $latest = self::fetchLatestPluginInfo($slug);
                    $fallback_ok = false;
                    if ($latest !== null && !empty($latest['download_link']) && Db::isWordPressOrgDownload((string) $latest['download_link'])) {
                        $fallback_result = Db::downloadUrlToFile($latest['download_link'], $plugin_zip);
                        if ($fallback_result['ok']) {
                            $fallback_ok = true;
                            $state['plugin_download_warnings'][] = 'Plugin "' . $name . '" version '
                                . ($entry['version'] ?? '?') . ' is no longer available on WordPress.org — '
                                . 'installed the current version (' . ($latest['version'] ?? 'latest') . ') instead. '
                                . 'Verify it still works as expected.';
                        }
                    }
                    if (!$fallback_ok) {
                        $state['plugin_download_warnings'][] = 'Could not download "' . $name
                            . '" from WordPress.org (' . ($result['error'] ?? 'unknown error') . ') — it was not '
                            . 'included in this backup and was not restored. Reinstall it manually if needed.';
                        @unlink($plugin_zip);
                        $index++;
                        $state['plugins_download_index'] = $index;
                        $state['files_index'] = 0;
                        $state['files_num']   = 0;
                        continue;
                    }
                }
            }

            $zip = new \ZipArchive();
            if ($zip->open($plugin_zip) !== true) {
                $state['plugin_download_warnings'][] = 'Downloaded "' . ($entry['name'] ?? $slug)
                    . '" but could not open it as a ZIP — it was not restored. Reinstall it manually if needed.';
                @unlink($plugin_zip);
                $index++;
                $state['plugins_download_index'] = $index;
                $state['files_index'] = 0;
                $state['files_num']   = 0;
                continue;
            }

            $num = $zip->numFiles;
            if ((int) ($state['files_num'] ?? 0) === 0) {
                $state['files_num'] = $num;
            }
            $dest_base = $dest_dir . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . $slug;

            $idx2 = (int) ($state['files_index'] ?? 0);
            for (; $idx2 < $num && (microtime(true) - $start) < $budget; $idx2++) {
                // Deliberately NOT $name — that already holds this plugin's
                // display name for the progress message below; reusing it
                // here for the raw ZIP entry path was a real bug (silently
                // clobbered the name shown to the admin) caught while adding
                // that message.
                $entry_name = $zip->getNameIndex($idx2);
                if ($entry_name === false || substr($entry_name, -1) === '/') { continue; }
                // A WordPress.org plugin ZIP's own top-level folder isn't
                // contractually guaranteed to equal $slug — strip whatever
                // single top-level folder it actually uses, same approach as
                // the WordPress-core ZIP's 'wordpress/' prefix above, rather
                // than assuming it matches.
                $rel = preg_replace('#^[^/]+/#', '', $entry_name, 1);
                if ($rel === '' || $rel === $entry_name) { continue; }
                $rel = Environment::safeRelPath($rel);
                if ($rel === null) { continue; }
                $dest = $dest_base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (!$this->streamZipEntryToDisk($zip, $entry_name, $dest)) { State::noteFileFailure($state, $rel); }
            }
            $zip->close();
            $state['files_index'] = $idx2;

            if ($idx2 >= $num) {
                // Fully extracted — clean up this plugin's temp zip, move to the next.
                // $index is only a local copy; without persisting it here too, a
                // subsequent early-return in this same while-loop iteration (the
                // "announce" block above, for the NEXT plugin) would call
                // State::write() with $state['plugins_download_index'] still at
                // this plugin's now-stale value — rolling the tick loop back to
                // an already-finished plugin (whose temp zip was just deleted
                // above) and re-downloading it forever. Confirmed live: this was
                // the exact cause of a reported infinite download loop.
                @unlink($plugin_zip);
                $index++;
                $state['plugins_download_index'] = $index;
                $state['files_index'] = 0;
                $state['files_num']   = 0;
            } else {
                // Ran out of budget mid-extraction — persist and resume this
                // exact plugin/offset next tick.
                $state['plugins_download_index'] = $index;
                State::write($state);
                $pct = $pct_base + (int) round($index / max($total, 1) * $pct_range);
                return ['done' => false, 'progress' => min($pct, 99), 'message' => "Extracting \"{$name}\"… (" . ($index + 1) . "/{$total})", 'kind' => 'detail'];
            }
        }

        $state['plugins_download_index'] = $index;

        if ($index >= $total) {
            $warnings = $state['plugin_download_warnings'] ?? [];
            $msg = 'Plugin files downloaded.' . (!empty($warnings) ? ' ' . count($warnings) . ' warning(s) — see the install log.' : '');
            if ($manifest_key === 'plugin_backup') {
                // No SQL phase for a Plugin Backup restore (files only) — this
                // is the actual end, matching tickFilesBackupMode()'s own
                // completion branch (mirrored here since that branch is
                // skipped entirely once files_phase routes here instead).
                $state['phase'] = 'done';
                if (!empty($state['maintenance_enabled'])) {
                    Maintenance::disable();
                }
                State::write($state);
                return ['done' => true, 'progress' => 100, 'message' => $msg !== '' ? $msg : 'Files restored.', 'warnings' => State::problemWarnings($state)];
            }
            $state['phase'] = 'sql';
            State::write($state);
            return ['done' => true, 'progress' => 66, 'message' => $msg];
        }

        State::write($state);
        $pct = $pct_base + (int) round($index / max($total, 1) * $pct_range);
        $next_name = isset($slugs[$index]) ? (string) ($plugins_from_repo[$slugs[$index]]['name'] ?? $slugs[$index]) : '';
        return ['done' => false, 'progress' => min($pct, 99), 'message' => "Downloading \"{$next_name}\" from WordPress.org… (" . ($index + 1) . "/{$total})"];
    }

    /**
     * Queries WordPress.org's public plugin_information JSON endpoint for
     * whatever version it currently serves for $slug — used only as a
     * fallback once the pinned/backed-up version's own download has already
     * failed (see tickPluginsDownload()). A plain GET with array-style query
     * params (request[slug]=..., request[fields][...]=0) returns JSON
     * directly; this is NOT the same wire format plugins_api() itself uses
     * internally (a POST with a PHP-serialized request body) — that format
     * isn't necessary here since this simpler GET+JSON form is genuinely
     * supported by the same public endpoint and avoids needing to replicate
     * PHP's serialize()/unserialize() wire contract in a context with no
     * WordPress loaded. Verified against the live API before shipping.
     *
     * @return array{version: ?string, download_link: ?string}|null null on any failure (network, JSON, or WordPress.org error response)
     */
    private static function fetchLatestPluginInfo(string $slug): ?array
    {
        $url = 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information'
            . '&request[slug]=' . rawurlencode($slug)
            . '&request[fields][sections]=0&request[fields][description]=0'
            . '&request[fields][reviews]=0&request[fields][banners]=0&request[fields][icons]=0';

        $result = Db::fetchUrl($url);
        if (!$result['ok'] || $result['body'] === null) {
            return null;
        }

        $data = json_decode($result['body'], true);
        if (!is_array($data) || !empty($data['error']) || empty($data['download_link'])) {
            return null;
        }

        return [
            'version'       => isset($data['version']) ? (string) $data['version'] : null,
            'download_link' => (string) $data['download_link'],
        ];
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
        // Plugin Backup's own opt-in mirror of full_backup's plugins_download
        // phase (Phase D above) — reuses the exact same tickPluginsDownload()
        // logic (pinned-version download, latest-version fallback, warnings),
        // just reading manifest.plugin_backup instead of manifest.full_backup
        // and writing into the plugin_backup destination dirs.
        if (($state['files_phase'] ?? '') === 'plugins_download') {
            return $this->tickPluginsDownload($state, $budget, $start, DEPLOYGUARD_INSTALLER_ROOT, 'plugin_backup');
        }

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
            if (!$this->streamZipEntryToDisk($zip, $name, $dest)) { State::noteFileFailure($state, $rel); }
        }
        $zip->close();
        $state['files_index'] = $idx;

        $progress = $num > 0 ? (int) round($idx / $num * 100) : 100;

        if ($idx >= $num) {
            $plugins_from_repo = $mode === 'plugin_backup' ? ($state['manifest']['plugin_backup']['plugins_from_repo'] ?? []) : [];
            if (!empty($plugins_from_repo)) {
                $state['files_phase']            = 'plugins_download';
                $state['files_index']            = 0;
                $state['files_num']              = 0;
                $state['plugins_download_index'] = 0;
                State::write($state);
                return ['done' => false, 'progress' => 90, 'message' => 'Files restored. Downloading plugin files from WordPress.org…'];
            }

            // Media Files backup restores never reach the SQL phase (there is no
            // SQL phase for this mode), so this is their only completion point —
            // drop the same self-deleting regen-thumbs mu-plugin Full Backup's
            // SQL-phase completion drops, when the package was exported without
            // every generated image size. See Environment::dropRegenThumbsMuPlugin()'s
            // docblock for the full reasoning.
            if ($mode === 'media_backup' && empty($state['manifest']['media_backup']['include_image_sizes'])) {
                $mu_dir = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'mu-plugins';
                Environment::dropRegenThumbsMuPlugin($mu_dir);
            }

            $state['phase'] = 'done';
            // Lift maintenance mode now the restore has actually finished — see the
            // matching fix/comment in TickSqlAction.php's SQL-phase completion path
            // (Plugin/Theme/Core Backup restores never run that phase, so this is
            // their only completion point).
            if (!empty($state['maintenance_enabled'])) {
                Maintenance::disable();
            }
            State::write($state);
            return ['done' => true, 'progress' => 100, 'message' => 'Files restored.', 'warnings' => State::problemWarnings($state)];
        }

        State::write($state);
        return ['done' => false, 'progress' => $progress, 'message' => 'Restoring files…', 'kind' => 'detail'];
    }

    /**
     * Streams one ZIP entry to disk at $dest, creating parent directories as
     * needed. Every phase in this file that walks a ZIP's entries (WordPress
     * core extraction, backup extraction, Plugin/Theme Backup mode
     * extraction, per-plugin repo-download extraction) repeated this exact
     * mkdir/getStream/fopen/stream_copy_to_stream/fclose sequence — only the
     * prefix-stripping/skip-decision that computes $dest differs per phase,
     * and that stays at each call site (each has its own reasoning for what
     * to skip, e.g. wp-config.php during core extraction, a ZIP's own
     * unpredictable top-level folder during a plugin download).
     */
    /** @return bool Whether the file was written (callers record a failure — audit P2-M1). */
    private function streamZipEntryToDisk(\ZipArchive $zip, string $entry_name, string $dest): bool
    {
        @mkdir(dirname($dest), 0755, true);
        $stream = $zip->getStream($entry_name);
        if ($stream === false) {
            return false;
        }
        $fp = @fopen($dest, 'wb');
        $ok = false;
        if ($fp) {
            $ok = stream_copy_to_stream($stream, $fp) !== false;
            $ok = fclose($fp) && $ok;
        }
        fclose($stream);
        return $ok;
    }

    private const SALT_KEYS = ['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'];

    /**
     * Reads the eight key/salt values out of an api.wordpress.org
     * secret-key response and rebuilds the define() lines from them. Returns
     * null unless every key is present exactly once with a plausible value
     * (no quote or backslash, at least 32 characters), so nothing else from
     * the response can reach wp-config.php.
     */
    public static function parseSaltResponse(string $body): ?string
    {
        if ($body === '') {
            return null;
        }
        $lines = [];
        foreach (self::SALT_KEYS as $key) {
            $count = preg_match_all("/define\\(\\s*'" . $key . "'\\s*,\\s*'([^'\\\\]{32,})'\\s*\\)\\s*;/", $body, $m);
            if ($count !== 1) {
                return null;
            }
            $lines[] = "define( '{$key}', '{$m[1][0]}' );";
        }
        return implode("\n", $lines);
    }

    private function writeWpConfig(array $state): void
    {
        // api.wordpress.org's response is treated as data, never pasted in as
        // code (audit P2-M2): an error page or a proxy's HTML page used to land
        // in wp-config.php verbatim and break the restored site. Only an HTTP
        // 200 whose eight values all parse is used (parseSaltResponse());
        // anything else falls back to local random values.
        $salts = '';
        if (Environment::canDownload()) {
            try {
                $body = '';
                if (function_exists('curl_init')) {
                    $ch = curl_init('https://api.wordpress.org/secret-key/1.1/salt/');
                    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
                    $r    = curl_exec($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if (is_string($r) && $code === 200) { $body = $r; }
                } else {
                    $r = @file_get_contents('https://api.wordpress.org/secret-key/1.1/salt/');
                    $status = isset($http_response_header[0]) ? (string) $http_response_header[0] : '';
                    if (is_string($r) && preg_match('#\s200\s#', $status . ' ')) { $body = $r; }
                }
                $salts = self::parseSaltResponse($body) ?? '';
            } catch (\Throwable $e) { /* fall through to local generation */ }
        }
        if ($salts === '') {
            $lines = [];
            foreach (self::SALT_KEYS as $k) {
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
