<?php

namespace DeployGuard\Import;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Orchestrates both import modes via AJAX ticks.
 *
 * SELECTIVE tick sequence:
 *   sql_posts → sql_postmeta → sql_terms → sql_term_taxonomy
 *   → sql_term_relationships → sql_termmeta → sql_options → swap → done
 *
 * FULL RESTORE tick sequence:
 *   restore_table (×N) → restore_files_scan → restore_files_batch (×M) → swap → done
 *
 * Owns every post-tick ID-remap fixup (remapTmpPostmeta, remapTmpPostParent,
 * remapTmpTermRelationships, remapTmpTermMeta, remapDiviTemplateReferences,
 * remapFeaturedImageReferences) — each rewrites a specific by-value ID
 * reference through ConflictResolver's accumulated id_remap/term_id_remap
 * maps once the relevant tick reports done, using the two-phase
 * negative-placeholder technique throughout (never a naive sequential
 * UPDATE ... WHERE col = X, which corrupts data if one entry's source value
 * equals another's destination value). Actually applying the imported data
 * to live tables happens in TableSwapper, not here — this class only
 * populates deployguard_tmp_* tables and then calls swap()/upsert().
 */
class ImportManager
{
    const SQL_FILES = [
        'posts'               => ['sql/posts.sql',              'posts'],
        'postmeta'            => ['sql/postmeta.sql',           'postmeta'],
        'terms'               => ['sql/terms.sql',              'terms'],
        'term_taxonomy'       => ['sql/term_taxonomy.sql',      'term_taxonomy'],
        'term_relationships'  => ['sql/term_relationships.sql', 'term_relationships'],
        'termmeta'            => ['sql/termmeta.sql',           'termmeta'],
        'options'             => ['sql/options.sql',            'options'],
    ];

    public function __construct() {}

    /**
     * Zip-bomb / disk-exhaustion guard — sums every entry's DECLARED uncompressed
     * size (zip central-directory metadata, read without decompressing anything)
     * and refuses to start the import if available disk space isn't comfortably
     * more than that. A highly-compressed package (a few KB expanding to
     * gigabytes) would otherwise be extracted in full across the tick loop with
     * no ceiling at all — this is checked once, up front, rather than per
     * extraction target, since it's simpler and errs safely conservative (the
     * real subset extracted for any one file type is always <= the whole zip).
     */
    private function checkDiskSpace(string $package_path): void
    {
        if (!class_exists('ZipArchive') || !file_exists($package_path)) {
            return;
        }

        $zip = new \ZipArchive();
        if ($zip->open($package_path) !== true) {
            return;
        }

        $total_uncompressed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $total_uncompressed += (int) ($stat['size'] ?? 0);
        }
        $zip->close();

        $free = @disk_free_space(WP_CONTENT_DIR);
        if ($free === false) {
            return; // can't verify on this host — don't block a legitimate import over it
        }

        // 25% headroom beyond the declared total, on top of the space needed —
        // temp files (tmp SQL extraction, unzip staging dir) coexist with the
        // final extracted copies during the tick loop.
        if ($free < $total_uncompressed * 1.25) {
            // size_format() only ever produces safe numeric+unit text; exception
            // messages aren't a display-layer concern to pre-escape (the caller
            // decides how to show them).
            throw new \Exception(sprintf(
                'Not enough free disk space to import this package: needs ~%s, only %s available.',
                size_format($total_uncompressed), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                size_format((int) $free) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            ));
        }
    }

    /**
     * Settings screen's "Verbose Logging" checkbox (deployguard_export option,
     * key 'verbose') — shared with ExportManager::verboseExportLogging(), not
     * a separate import-only flag; the setting means "show granular per-item
     * progress" regardless of which direction is running. Off by default, so
     * a restore's progress log shows one summary line per phase (e.g.
     * "Restored 342 files", "All tables imported") instead of one line per
     * file/table/batch.
     */
    private function verboseImportLogging(): bool
    {
        return !empty(get_option('deployguard_export', [])['verbose']);
    }

    // =========================================================================
    // Init
    // =========================================================================

    public function init(ImportJob $job, array $manifest): string
    {
        global $wpdb;

        $this->checkDiskSpace($job->package_path);

        // Bracketed to THIS request only, guaranteed off again before it
        // returns (see MaintenanceMode's docblock) — WordPress checks
        // .maintenance before any plugin has loaded, so holding it open past
        // this response would block DeployGuard's own next tick() request
        // exactly as badly as it blocks a real visitor.
        MaintenanceMode::enable();

        try {
            $state = new ImportState();

            $import_mode = $manifest['mode'] ?? 'selective';

            if (in_array($import_mode, ['plugin_backup', 'theme_backup', 'core_backup'], true)) {
                $state->set([
                    'job'       => $job->toArray(),
                    'manifest'  => $manifest,
                    'next_tick' => 'restore_backup_scan',
                    'progress'  => 0,
                ]);
                return $state->id();
            }

            if ($job->full_restore) {
                $source_prefix = $manifest['source']['db_prefix'] ?? $wpdb->prefix;

                // manifest.full_backup.tables is external (client-resubmitted JSON, not
                // re-derived from the package's own zip contents) and every entry ends up
                // concatenated straight into a filesystem path below (extractSqlFile()) and
                // into a live MySQL identifier later (TableSwapper::swap()). No legitimate
                // DeployGuard export ever produces a table name outside this charset, so
                // reject anything else rather than let it reach either a path or a query.
                //
                // Also excludes DeployGuard's own transient staging/rollback tables
                // (deployguard_tmp_*/deployguard_bak_*) — SqlExporter::getAllTables()
                // is supposed to keep these out of every export already, but a stray
                // leftover slipping through (an older package, a hand-edited manifest,
                // a future export-side regression) must never get written onto a
                // destination site as real content — mirrors getAllTables()'s own
                // TMP_PREFIX/BACKUP_PREFIX exclusion, checked against the table's
                // short name (source prefix stripped) the same way that method does.
                $all_tables = array_values(array_filter(
                    $manifest['full_backup']['tables'] ?? [],
                    function ($table) use ($source_prefix): bool {
                        if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                            return false;
                        }
                        $short = ($source_prefix && strncmp($table, $source_prefix, strlen($source_prefix)) === 0)
                            ? substr($table, strlen($source_prefix))
                            : $table;
                        return strncmp($short, TableSwapper::TMP_PREFIX, strlen(TableSwapper::TMP_PREFIX)) !== 0
                            && strncmp($short, TableSwapper::BACKUP_PREFIX, strlen(TableSwapper::BACKUP_PREFIX)) !== 0;
                    }
                ));

                $short_tables = [];
                foreach ($all_tables as $table) {
                    if ($source_prefix && strncmp($table, $source_prefix, strlen($source_prefix)) === 0) {
                        $short = substr($table, strlen($source_prefix));
                    } else {
                        $short = $table;
                    }
                    $short_tables[$table] = $short ?: $table;
                }

                $tmp_dir = $this->tmpDir($state->id());
                wp_mkdir_p($tmp_dir);

                $reader = new PackageReader($job->package_path);
                foreach ($all_tables as $table) {
                    $reader->extractSqlFile('sql/tables/' . $table . '.sql', $tmp_dir . '/' . $table . '.sql');
                }

                $state->set([
                    'job'           => $job->toArray(),
                    'manifest'      => $manifest,
                    'next_tick'     => 'restore_table',
                    'all_tables'    => $all_tables,
                    'short_tables'  => $short_tables,
                    'table_index'   => 0,
                    'table_offsets' => [],
                    'errors'        => [],
                    'progress'      => 0,
                ]);
            } else {
                $state->set([
                    'job'              => $job->toArray(),
                    'manifest'         => $manifest,
                    'next_tick'        => 'sql_posts',
                    'has_media'        => !empty($manifest['content']['include_media_files']),
                    'has_plugin_files' => !empty($manifest['content']['include_plugins']),
                    'has_theme_files'  => !empty($manifest['content']['include_themes']),
                    'offsets'          => [],
                    'done_ticks'       => [],
                    'errors'           => [],
                    'progress'         => 0,
                ]);

                $reader  = new PackageReader($job->package_path);
                $tmp_dir = $this->tmpDir($state->id());
                wp_mkdir_p($tmp_dir);

                $extract_errors = [];
                foreach (self::SQL_FILES as $key => [$archive_path, $table]) {
                    $ok = $reader->extractSqlFile($archive_path, $tmp_dir . '/' . $table . '.sql');
                    if (!$ok) {
                        $extract_errors[] = $archive_path;
                    }
                }
                if (!empty($extract_errors)) {
                    error_log('[DEPLOYGUARD] SQL extraction failed for: ' . implode(', ', $extract_errors));
                }
            }

            return $state->id();
        } finally {
            MaintenanceMode::disable();
        }
    }

    // =========================================================================
    // Tick dispatcher
    // =========================================================================

    public function tick(string $job_id): array
    {
        $state = ImportState::load($job_id);
        $data  = $state->get();

        if (!$data) {
            return ['error' => 'Import state not found or expired.', 'done' => true];
        }

        // Bracketed to THIS tick only — see MaintenanceMode's docblock. Held
        // open past this response would block the wizard's own next poll
        // exactly like it blocks a real visitor, since WordPress checks
        // .maintenance before any plugin (DeployGuard included) has loaded.
        MaintenanceMode::enable();

        try {
            $job         = ImportJob::fromArray($data['job']);
            $tick        = $data['next_tick'];
            $import_mode = ($data['manifest']['mode'] ?? 'selective');

            if (in_array($import_mode, ['plugin_backup', 'theme_backup', 'core_backup'], true)) {
                return $this->tickBackupRestore($state, $data, $job, $tick, $import_mode);
            }

            if ($job->full_restore) {
                return $this->tickFullRestore($state, $data, $job, $tick);
            }

            return $this->tickSelective($state, $data, $job, $tick);
        } finally {
            MaintenanceMode::disable();
        }
    }

    // =========================================================================
    // Backup restore ticks (plugin_backup, theme_backup, core_backup)
    // =========================================================================

    private function tickBackupRestore(ImportState $state, array $data, ImportJob $job, string $tick, string $mode): array
    {
        switch ($tick) {
            // Legacy ticks kept for any in-flight plugin_backup states
            case 'restore_plugin_scan':  return $this->tickRestorePluginScan($state, $data);
            case 'restore_plugin_batch': return $this->tickRestorePluginBatch($state, $data);
            // Unified restore ticks
            case 'restore_backup_scan':  return $this->tickRestoreBackupScan($state, $data, $mode);
            case 'restore_backup_batch': return $this->tickRestoreBackupBatch($state, $data, $mode);
            case 'done':                 return $this->tickDone($state, $state->id(), $job);
        }
        return ['error' => 'Unknown backup restore tick: ' . $tick, 'done' => true];
    }

    private function backupPrefixDest(string $mode): array
    {
        switch ($mode) {
            case 'theme_backup': return ['prefix' => 'themes/', 'dest' => get_theme_root()];
            case 'core_backup':  return ['prefix' => 'core/',   'dest' => rtrim(str_replace('\\', '/', ABSPATH), '/')];
            default:             return ['prefix' => 'plugins/', 'dest' => WP_PLUGIN_DIR];
        }
    }

    /**
     * Filters plugin/theme slugs read from a (client-resubmitted, external) manifest
     * down to ones safe to use as a single path segment appended to a destination
     * directory — see tickRestoreBackupScan()/tickPluginFilesScanImport()/
     * tickThemeFilesScanImport(), which each append a slug straight onto
     * WP_PLUGIN_DIR/get_theme_root() to build an extraction destination. Rejects
     * anything containing a path separator or consisting only of dots, which would
     * otherwise let a crafted slug like ".." or "../mu-plugins" escape the intended
     * plugins/themes directory (FileImporter::copyDir(), used on this path, has no
     * traversal check of its own — unlike FileImporter::extractBatch()'s PHP
     * ZipArchive fallback, which does).
     */
    private function sanitizeSlugs(array $slugs): array
    {
        return array_values(array_filter($slugs, static function ($slug): bool {
            return is_string($slug)
                && preg_match('/^[A-Za-z0-9._-]+$/', $slug) === 1
                && $slug !== '.'
                && $slug !== '..';
        }));
    }

    private function tickRestoreBackupScan(ImportState $state, array $data, string $mode): array
    {
        $zip_path = $data['job']['package_path'] ?? '';
        $tmp_dir  = $this->tmpDir($state->id());
        wp_mkdir_p($tmp_dir);

        ['prefix' => $prefix, 'dest' => $dest] = $this->backupPrefixDest($mode);
        $importer = new FileImporter();

        // For plugin_backup: scope extraction to the slugs listed in the (possibly filtered) manifest.
        $selected_slugs = [];
        if ($mode === 'plugin_backup') {
            $plugins        = $data['manifest']['plugin_backup']['plugins'] ?? [];
            $selected_slugs = $this->sanitizeSlugs(array_column($plugins, 'slug'));
        }

        if ($importer->canUseSystemUnzip()) {
            $unzip_ok = true;
            if (!empty($selected_slugs)) {
                // Extract each selected slug individually so unselected plugins are untouched.
                foreach ($selected_slugs as $slug) {
                    $importer->extractAllViaExec($zip_path, $prefix . $slug . '/', $dest . '/' . $slug, $tmp_dir);
                }
            } else {
                $result   = $importer->extractAllViaExec($zip_path, $prefix, $dest, $tmp_dir);
                $unzip_ok = $result['success'];
            }

            if ($unzip_ok) {
                $this->clearUpdateCache($mode);
                $state->update(['next_tick' => 'done', 'progress' => 95]);
                return [
                    'tick'      => 'restore_backup_scan',
                    'done'      => false,
                    'progress'  => 95,
                    'next_tick' => 'done',
                    'message'   => 'Files restored',
                ];
            }
            // Fall through to the PHP ZipArchive path below on unzip failure.
        }

        return $this->tickRestoreBackupScanPhpZipFallback($state, $zip_path, $tmp_dir, $prefix, $dest, $selected_slugs);
    }

    /**
     * PHP ZipArchive fallback for tickRestoreBackupScan() — used when the system
     * unzip binary isn't available, or failed for the "extract everything under
     * $prefix" case (per-slug extraction above doesn't have a single combined
     * success/failure to fall back on, so it's left as-is relying on system
     * unzip's per-file best-effort result).
     */
    private function tickRestoreBackupScanPhpZipFallback(
        ImportState $state,
        string $zip_path,
        string $tmp_dir,
        string $prefix,
        string $dest,
        array $selected_slugs
    ): array {
        $importer  = new FileImporter();
        $list_file = $tmp_dir . '/backup_files_list.json';
        $total     = $importer->listFiles($zip_path, $prefix, $list_file);

        // Filter the file list to selected slugs only (first path segment of rel path).
        if (!empty($selected_slugs)) {
            $entries  = json_decode(file_get_contents($list_file), true) ?: [];
            $entries  = array_values(array_filter($entries, function (array $e) use ($selected_slugs): bool {
                $slug = strtok((string) ($e[1] ?? ''), '/');
                return in_array($slug, $selected_slugs, true);
            }));
            file_put_contents($list_file, json_encode($entries));
            $total = count($entries);
        }

        $state->update([
            'next_tick'       => $total > 0 ? 'restore_backup_batch' : 'done',
            'files_total'     => $total,
            'files_offset'    => 0,
            'files_list_file' => $list_file,
            'backup_dest'     => $dest,
            'progress'        => 20,
        ]);

        return [
            'tick'      => 'restore_backup_scan',
            'total'     => $total,
            'done'      => false,
            'progress'  => 20,
            'next_tick' => $total > 0 ? 'restore_backup_batch' : 'done',
            'message'   => "Found {$total} files to restore",
        ];
    }

    private function tickRestoreBackupBatch(ImportState $state, array $data, string $mode): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $list_file = $data['files_list_file']     ?? '';
        $offset    = (int) ($data['files_offset'] ?? 0);
        $total     = (int) ($data['files_total']  ?? 0);
        $dest      = $data['backup_dest']         ?? WP_PLUGIN_DIR;

        $importer = new FileImporter();
        $result   = $importer->extractBatch($zip_path, $list_file, $offset, $dest);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $progress = 20 + (int) (($result['new_offset'] / max($total, 1)) * 75);
        $done     = $result['done'];

        if ($done) {
            $this->clearUpdateCache($mode);
        }

        $state->update([
            'files_offset' => $result['new_offset'],
            'progress'     => $progress,
            'next_tick'    => $done ? 'done' : 'restore_backup_batch',
        ]);

        return [
            'tick'      => 'restore_backup_batch',
            'extracted' => $result['extracted'],
            'done'      => false,
            'progress'  => $progress,
            'next_tick' => $done ? 'done' : 'restore_backup_batch',
            'message'   => $this->verboseImportLogging()
                ? 'Restoring files (' . $result['new_offset'] . '/' . $total . ')'
                : ($done ? "Restored {$total} files" : ''),
        ];
    }

    private function clearUpdateCache(string $mode): void
    {
        if ($mode === 'plugin_backup') { delete_site_transient('update_plugins'); }
        if ($mode === 'theme_backup')  { delete_site_transient('update_themes');  }
    }

    private function tickRestorePluginScan(ImportState $state, array $data): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $tmp_dir   = $this->tmpDir($state->id());
        wp_mkdir_p($tmp_dir);
        $list_file = $tmp_dir . '/plugin_files_list.json';

        $importer = new FileImporter();
        $total    = $importer->listFiles($zip_path, 'plugins/', $list_file);

        $state->update([
            'next_tick'       => $total > 0 ? 'restore_plugin_batch' : 'done',
            'files_total'     => $total,
            'files_offset'    => 0,
            'files_list_file' => $list_file,
            'progress'        => 20,
        ]);

        return [
            'tick'      => 'restore_plugin_scan',
            'total'     => $total,
            'done'      => false,
            'progress'  => 20,
            'next_tick' => $total > 0 ? 'restore_plugin_batch' : 'done',
            'message'   => "Found {$total} files to restore",
        ];
    }

    private function tickRestorePluginBatch(ImportState $state, array $data): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $list_file = $data['files_list_file']     ?? '';
        $offset    = (int) ($data['files_offset'] ?? 0);
        $total     = (int) ($data['files_total']  ?? 0);

        $importer = new FileImporter();
        // Extract into wp-content/plugins/ — FileImporter strips the leading plugin slug
        // from the relative path, so plugins/woocommerce/woocommerce.php → WP_PLUGIN_DIR/woocommerce/woocommerce.php
        $result = $importer->extractBatch($zip_path, $list_file, $offset, WP_PLUGIN_DIR);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $progress = 20 + (int) (($result['new_offset'] / max($total, 1)) * 75);
        $done     = $result['done'];

        if ($done) {
            // Clear the update transient so WordPress re-checks plugin versions
            delete_site_transient('update_plugins');
        }

        $state->update([
            'files_offset' => $result['new_offset'],
            'progress'     => $progress,
            'next_tick'    => $done ? 'done' : 'restore_plugin_batch',
        ]);

        return [
            'tick'      => 'restore_plugin_batch',
            'extracted' => $result['extracted'],
            'done'      => false,
            'progress'  => $progress,
            'next_tick' => $done ? 'done' : 'restore_plugin_batch',
            'message'   => $this->verboseImportLogging()
                ? 'Restoring plugin files (' . $result['new_offset'] . '/' . $total . ')'
                : ($done ? "Restored {$total} plugin files" : ''),
        ];
    }

    // =========================================================================
    // Full restore ticks
    // =========================================================================

    private function tickFullRestore(ImportState $state, array $data, ImportJob $job, string $tick): array
    {
        switch ($tick) {
            case 'restore_table':
                return $this->tickRestoreTable($state, $data, $job);
            case 'restore_files_scan':
                return $this->tickRestoreFilesScan($state, $data, $job);
            case 'restore_files_batch':
                return $this->tickRestoreFilesBatch($state, $data, $job);
            case 'swap':
                return $this->tickRestoreSwapPreview($state, $data);
            case 'done':
                return $this->tickDone($state, $state->id(), $job);
        }

        return ['error' => 'Unknown full restore tick: ' . $tick, 'done' => true];
    }

    private function tickRestoreTable(ImportState $state, array $data, ImportJob $job): array
    {
        $all_tables    = $data['all_tables']   ?? [];
        $short_tables  = $data['short_tables'] ?? [];
        $table_index   = (int) ($data['table_index'] ?? 0);
        $total         = count($all_tables);

        if ($table_index >= $total) {
            $state->update(['next_tick' => 'restore_files_scan', 'progress' => 60]);
            return ['tick' => 'restore_table', 'done' => false, 'progress' => 60, 'next_tick' => 'restore_files_scan', 'message' => 'All tables imported'];
        }

        $full_table    = $all_tables[$table_index];
        $short         = $short_tables[$full_table] ?? $full_table;
        $tmp_dir       = $this->tmpDir($state->id());
        $sql_file      = $tmp_dir . '/' . $full_table . '.sql';
        $table_offsets = $data['table_offsets'] ?? [];
        $byte_offset   = (int) ($table_offsets[$full_table] ?? 0);

        $source_url = $data['job']['source_url'] ?? ($data['manifest']['source']['site_url'] ?? '');
        $url_replacer = new UrlReplacer($source_url, get_site_url());
        $importer     = new SqlImporter(
            $url_replacer,
            new ConflictResolver('overwrite_by_id'),
            new AuthorMapper('preserve_id')
        );

        $result = $importer->importFile($sql_file, $short, $byte_offset, true);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $progress = (int) (($table_index / max($total, 1)) * 60);

        if ($result['done']) {
            $next_index = $table_index + 1;
            $state->update([
                'table_index'   => $next_index,
                'table_offsets' => array_merge($table_offsets, [$full_table => 0]),
                'progress'      => $progress,
                'next_tick'     => ($next_index >= $total) ? 'restore_files_scan' : 'restore_table',
            ]);
        } else {
            $state->update([
                'table_offsets' => array_merge($table_offsets, [$full_table => $result['new_offset']]),
                'progress'      => $progress,
            ]);
        }

        $current = $state->get();

        // Never repeats mid-table — $byte_offset === 0 means this is the first
        // tick for $full_table, so a large table needing several ticks to
        // finish only ever logs once, on its first tick, whichever branch below
        // fires. Verbose: one line per table as it starts. Non-verbose: a
        // single line for the whole phase, logged once on the very first
        // table's first tick, not repeated per table.
        $is_new_table = ($byte_offset === 0);
        if ($this->verboseImportLogging()) {
            // The actual destination table name (this site's own prefix + the
            // short name), not $full_table (the source site's raw name, which
            // can carry a different prefix and means nothing to this site's
            // admin) — e.g. wp_termmeta, using THIS site's wp_, regardless of
            // what prefix the source export used.
            global $wpdb;
            $target_table = $wpdb->prefix . $short;
            $message = $is_new_table ? "Importing {$target_table}" : '';
        } else {
            $message = ($table_index === 0 && $is_new_table) ? "Importing {$total} tables" : '';
        }

        return [
            'tick'      => 'restore_table',
            'table'     => $full_table,
            'rows'      => $result['rows'],
            'done'      => false,
            'progress'  => $current['progress'] ?? 0,
            'next_tick' => $current['next_tick'] ?? 'restore_table',
            'message'   => $message,
        ];
    }

    private function tickRestoreFilesScan(ImportState $state, array $data, ImportJob $job): array
    {
        $manifest  = $data['manifest'] ?? [];
        $files_dir = $manifest['files_dir'] ?? 'files/';
        $tmp_dir   = $this->tmpDir($state->id());
        $list_file = $tmp_dir . '/restore_files_list.json';
        $zip_path  = $data['job']['package_path'] ?? '';

        $importer = new FileImporter();
        $total    = $importer->listFiles($zip_path, $files_dir . 'wp-content/', $list_file);

        $state->update([
            'next_tick'       => $total > 0 ? 'restore_files_batch' : 'swap',
            'files_total'     => $total,
            'files_offset'    => 0,
            'files_list_file' => $list_file,
            'progress'        => 62,
        ]);

        return [
            'tick'      => 'restore_files_scan',
            'total'     => $total,
            'done'      => false,
            'progress'  => 62,
            'next_tick' => $total > 0 ? 'restore_files_batch' : 'swap',
            'message'   => "Found {$total} files to restore",
        ];
    }

    private function tickRestoreFilesBatch(ImportState $state, array $data, ImportJob $job): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $list_file = $data['files_list_file']     ?? '';
        $offset    = (int) ($data['files_offset'] ?? 0);
        $total     = (int) ($data['files_total']  ?? 0);

        $importer = new FileImporter();
        $result   = $importer->extractBatch($zip_path, $list_file, $offset, WP_CONTENT_DIR);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $progress = 62 + (int) (($result['new_offset'] / max($total, 1)) * 26);
        $state->update([
            'files_offset' => $result['new_offset'],
            'progress'     => $progress,
            'next_tick'    => $result['done'] ? 'swap' : 'restore_files_batch',
        ]);

        $current = $state->get();
        return [
            'tick'      => 'restore_files_batch',
            'extracted' => $result['extracted'],
            'done'      => false,
            'progress'  => $current['progress'] ?? 0,
            'next_tick' => $current['next_tick'] ?? 'restore_files_batch',
            'message'   => $this->verboseImportLogging()
                ? 'Restoring files (' . $result['new_offset'] . '/' . $total . ')'
                : ($result['done'] ? "Restored {$total} files" : ''),
        ];
    }

    private function tickRestoreSwapPreview(ImportState $state, array $data): array
    {
        $short_tables = $data['short_tables'] ?? [];
        return [
            'tick'         => 'preview',
            'preview_mode' => 'full_restore',
            'table_count'  => count(array_unique(array_values($short_tables))),
            'done'         => false,
            'progress'     => 90,
        ];
    }

    // =========================================================================
    // Selective ticks
    // =========================================================================

    private function tickSelective(ImportState $state, array $data, ImportJob $job, string $tick): array
    {
        $url_replacer      = new UrlReplacer($job->source_url, $job->destination_url);
        $conflict_resolver = new ConflictResolver($job->conflict_strategy);
        $author_mapper     = new AuthorMapper($job->author_strategy);
        $importer          = new SqlImporter($url_replacer, $conflict_resolver, $author_mapper);

        $sql_map = [
            'sql_posts'              => 'posts',
            'sql_postmeta'           => 'postmeta',
            'sql_terms'              => 'terms',
            'sql_term_taxonomy'      => 'term_taxonomy',
            'sql_term_relationships' => 'term_relationships',
            'sql_termmeta'           => 'termmeta',
            'sql_options'            => 'options',
        ];

        if (isset($sql_map[$tick])) {
            return $this->tickSql($state, $data, $importer, $tick, $sql_map[$tick]);
        }

        if ($tick === 'plugin_files_scan_import') {
            return $this->tickPluginFilesScanImport($state, $data);
        }

        if ($tick === 'plugin_files_batch_import') {
            return $this->tickPluginFilesBatchImport($state, $data);
        }

        if ($tick === 'theme_files_scan_import') {
            return $this->tickThemeFilesScanImport($state, $data);
        }

        if ($tick === 'theme_files_batch_import') {
            return $this->tickThemeFilesBatchImport($state, $data);
        }

        if ($tick === 'media_scan_import') {
            return $this->tickMediaScanImport($state, $data);
        }

        if ($tick === 'media_batch_import') {
            return $this->tickMediaBatchImport($state, $data);
        }

        if ($tick === 'swap') {
            return $this->tickSwapPreview($state, $data, $data['manifest']);
        }

        if ($tick === 'done') {
            return $this->tickDone($state, $state->id(), $job);
        }

        return ['error' => 'Unknown selective tick: ' . $tick, 'done' => true];
    }

    private function tickSql(ImportState $state, array $data, SqlImporter $importer, string $tick, string $table): array
    {
        $tmp_dir  = $this->tmpDir($state->id());
        $sql_file = $tmp_dir . '/' . $table . '.sql';

        if (!file_exists($sql_file)) {
            // posts.sql is always created during export (even with 0 posts it contains CREATE TABLE).
            // If it is missing here, extraction from the ZIP failed — surface this as an error.
            // All other tables are optional (postmeta absent when no posts; terms/etc. absent when menus excluded).
            $required = ['posts'];
            if (in_array($table, $required, true)) {
                return ['error' => "SQL file missing for '{$table}'. The package may be corrupt or the upload failed.", 'done' => true];
            }
            $has_media        = $data['has_media'] ?? false;
            $has_plugin_files = $data['has_plugin_files'] ?? false;
            $has_theme_files  = $data['has_theme_files'] ?? false;
            $next = $this->selectiveNextTick($tick, $has_media, $has_plugin_files, $has_theme_files);
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => $tick, 'skipped' => true, 'done' => false, 'next_tick' => $next, 'progress' => $this->progressFor($next)];
        }

        $offsets      = $data['offsets'] ?? [];
        $byte_offset  = (int) ($offsets[$table] ?? 0);
        $direct_upsert = ($table === 'options');

        // Snapshot current option values before the first options tick so rollback can restore them.
        if ($direct_upsert && $byte_offset === 0) {
            $this->snapshotOptions($data['manifest']['options_keys'] ?? []);
        }

        $result = $importer->importFile($sql_file, $table, $byte_offset, false, $direct_upsert);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $has_media        = $data['has_media'] ?? false;
        $has_plugin_files = $data['has_plugin_files'] ?? false;
        $has_theme_files  = $data['has_theme_files'] ?? false;
        $state_patch = [];

        // After each posts chunk: accumulate the source→dest ID remap so postmeta can be fixed.
        // Uses + (array union), not array_merge() — array_merge() renumbers integer keys
        // instead of preserving them, which would silently destroy the source_id=>dest_id
        // association the moment a real remap entry exists.
        if ($table === 'posts') {
            $partial = $importer->getIdRemap();
            if (!empty($partial)) {
                $state_patch['id_remap'] = ($data['id_remap'] ?? []) + $partial;
            }
        }

        // After all postmeta rows are imported: remap post_id values in the tmp table
        // so they reference destination IDs (not source IDs that were shifted by overwriteBySlug).
        if ($table === 'postmeta' && $result['done']) {
            $this->remapTmpPostmeta($state->id(), $data['id_remap'] ?? []);
            $this->remapDiviTemplateReferences($state->id(), $data['id_remap'] ?? []);
            $this->remapTmpPostParent($state->id(), $data['id_remap'] ?? []);
            $this->remapFeaturedImageReferences($state->id(), $data['id_remap'] ?? []);
        }

        // After each terms chunk: accumulate the source→dest term_id remap (by ID and by
        // slug — nav_menu_locations is resolved by slug since source term_ids don't survive
        // migration), nested per taxonomy so a category and an unrelated nav_menu/tag can't
        // collide on the same slug or source ID. Merged with mergeTaxonomyMap() rather than
        // array_merge() for the same integer-key-renumbering reason as id_remap above — it
        // applies at the taxonomy level (a string key, safe) AND at the term_id/slug level
        // inside each taxonomy (not safe under array_merge()).
        if ($table === 'terms') {
            $partial_ids   = $importer->getTermRemap();
            $partial_slugs = $importer->getTermSlugMap();
            if (!empty($partial_ids)) {
                $state_patch['term_id_remap'] = $this->mergeTaxonomyMap($data['term_id_remap'] ?? [], $partial_ids);
            }
            if (!empty($partial_slugs)) {
                $state_patch['term_slug_map'] = $this->mergeTaxonomyMap($data['term_slug_map'] ?? [], $partial_slugs);
            }
        }

        // After each term_taxonomy chunk: accumulate the source→dest term_taxonomy_id remap
        // so term_relationships can be fixed, for every taxonomy (nav_menu, categories, tags,
        // Divi Library's scope/layout_type/module_width, etc.) — flat, not nested, since
        // term_taxonomy_id is a single global sequence regardless of taxonomy.
        if ($table === 'term_taxonomy') {
            $partial_tt = $importer->getTermTaxonomyRemap();
            if (!empty($partial_tt)) {
                $state_patch['tt_id_remap'] = ($data['tt_id_remap'] ?? []) + $partial_tt;
            }
        }

        // After all term_relationships rows are imported: remap object_id/term_taxonomy_id
        // values in the tmp table so they reference destination IDs, not source IDs shifted
        // by overwriteBySlug()/resolveTermTaxonomy().
        if ($table === 'term_relationships' && $result['done']) {
            $this->remapTmpTermRelationships($state->id(), $data['id_remap'] ?? [], $data['tt_id_remap'] ?? []);
        }

        // After all termmeta rows are imported: remap term_id values in the tmp table
        // so they reference destination IDs. term_id_remap is nested by taxonomy (needed
        // for slug-scoped term resolution above), but wp_termmeta.term_id references the
        // single global wp_terms.term_id sequence shared by every taxonomy, so it's safe
        // to flatten across taxonomies here — using + (array union), NOT array_merge(),
        // for the same integer-key-renumbering reason documented above.
        if ($table === 'termmeta' && $result['done']) {
            $flat_term_id_remap = [];
            foreach ($data['term_id_remap'] ?? [] as $per_taxonomy_map) {
                $flat_term_id_remap += $per_taxonomy_map;
            }
            $this->remapTmpTermMeta($state->id(), $flat_term_id_remap);
        }

        if ($result['done']) {
            $next = $this->selectiveNextTick($tick, $has_media, $has_plugin_files, $has_theme_files);
            $state->update(array_merge($state_patch, [
                'next_tick' => $next,
                'progress'  => $this->progressFor($next),
                'offsets'   => array_merge($offsets, [$table => 0]),
            ]));
        } else {
            $state->update(array_merge($state_patch, [
                'offsets'  => array_merge($offsets, [$table => $result['new_offset']]),
                'progress' => $this->progressFor($tick),
            ]));
        }

        // After options import completes: flush WordPress options cache so the next
        // page load reads updated values from DB rather than a stale in-memory or
        // persistent object cache. Must delete both 'alloptions' and 'notoptions' —
        // 'notoptions' caches option names that were absent from the DB; if an option
        // did not exist on the destination before import (e.g. blogpublic never saved),
        // it will be in notoptions and get_option() will return the PHP default even
        // after we INSERT the row, until notoptions is explicitly cleared.
        if ($table === 'options' && $result['done']) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');

            // Apply Customizer Additional CSS exported as synthetic deployguard_customizer_css option.
            // Uses direct SQL throughout — update_option('theme_mods_*') triggers Divi hooks
            // that can output HTML and break the JSON response.
            global $wpdb;
            $css = $wpdb->get_var(
                "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = 'deployguard_customizer_css'"
            );
            if ($css !== null) {
                $this->applyCustomizerCss($css);
                $wpdb->query("DELETE FROM `{$wpdb->options}` WHERE option_name = 'deployguard_customizer_css'");
                wp_cache_delete('alloptions', 'options');
            }
        }

        $current  = $state->get();
        $response = [
            'tick'      => $tick,
            'rows'      => $result['rows'],
            'done_tick' => $result['done'],
            'done'      => false,
            'progress'  => $current['progress'] ?? 0,
            'next_tick' => $current['next_tick'] ?? $tick,
        ];

        if ($table === 'posts') {
            $response['new_posts'] = $importer->getNewPosts();
        }
        return $response;
    }

    private function tickPluginFilesScanImport(ImportState $state, array $data): array
    {
        $zip_path = $data['job']['package_path'] ?? '';
        $tmp_dir  = $this->tmpDir($state->id());
        $importer = new FileImporter();

        // Scoped to whatever's still checked in the Import Wizard's plugin-files restore
        // picker (import-wizard.js's filteredManifest logic) — this tick only ever runs
        // when has_plugin_files was true (see selectiveNextTick()), so an empty list here
        // unambiguously means every plugin was unchecked, not "no filter, restore all."
        $selected_slugs = $this->sanitizeSlugs($data['manifest']['content']['plugin_slugs'] ?? []);

        if (empty($selected_slugs)) {
            $next = $this->selectiveNextTick(
                'plugin_files_scan_import',
                $data['has_media'] ?? false,
                $data['has_plugin_files'] ?? false,
                $data['has_theme_files'] ?? false
            );
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => 'plugin_files_scan_import', 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next,
                    'message' => 'No plugin files selected to restore'];
        }

        if ($importer->canUseSystemUnzip()) {
            $all_ok = true;
            $count  = 0;
            foreach ($selected_slugs as $slug) {
                $result = $importer->extractAllViaExec($zip_path, 'plugins/' . $slug . '/', WP_PLUGIN_DIR . '/' . $slug, $tmp_dir);
                if (!$result['success']) {
                    $all_ok = false;
                    break;
                }
                $count += $result['count'] ?? 0;
            }
            if ($all_ok) {
                delete_site_transient('update_plugins');
                $next = $this->selectiveNextTick(
                    'plugin_files_batch_import',
                    $data['has_media'] ?? false,
                    $data['has_plugin_files'] ?? false,
                    $data['has_theme_files'] ?? false
                );
                $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
                return ['tick' => 'plugin_files_scan_import', 'done' => false,
                        'progress' => $this->progressFor($next), 'next_tick' => $next,
                        'message' => "Restored {$count} plugin files"];
            }
            // Fall through to the PHP path on system-unzip failure.
        }

        $list_file = $tmp_dir . '/plugin_files_import_list.json';
        $total     = $importer->listFiles($zip_path, 'plugins/', $list_file);

        // Filter the file list to selected slugs only (first path segment of rel path) —
        // same approach as tickRestoreBackupScan()'s PHP ZipArchive fallback.
        $entries = json_decode(file_get_contents($list_file), true) ?: [];
        $entries = array_values(array_filter($entries, function (array $e) use ($selected_slugs): bool {
            $slug = strtok((string) ($e[1] ?? ''), '/');
            return in_array($slug, $selected_slugs, true);
        }));
        file_put_contents($list_file, json_encode($entries));
        $total = count($entries);

        $next = $total > 0 ? 'plugin_files_batch_import' : $this->selectiveNextTick(
            'plugin_files_scan_import',
            $data['has_media'] ?? false,
            $data['has_plugin_files'] ?? false,
            $data['has_theme_files'] ?? false
        );
        $state->update(['next_tick' => $next, 'plugin_files_offset' => 0, 'progress' => $this->progressFor($next)]);
        return ['tick' => 'plugin_files_scan_import', 'files' => $total, 'done' => false,
                'progress' => $this->progressFor($next), 'next_tick' => $next, 'message' => "Found {$total} plugin files…"];
    }

    private function tickPluginFilesBatchImport(ImportState $state, array $data): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $tmp_dir   = $this->tmpDir($state->id());
        $list_file = $tmp_dir . '/plugin_files_import_list.json';
        $offset    = (int) ($data['plugin_files_offset'] ?? 0);

        $importer = new FileImporter();
        // Relative paths are like "woocommerce/woocommerce.php" (the "plugins/" prefix
        // was stripped), so extracting into WP_PLUGIN_DIR reconstructs the plugin layout.
        $result = $importer->extractBatch($zip_path, $list_file, $offset, WP_PLUGIN_DIR);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        if ($result['done']) {
            delete_site_transient('update_plugins');
            $next = $this->selectiveNextTick(
                'plugin_files_batch_import',
                $data['has_media'] ?? false,
                $data['has_plugin_files'] ?? false,
                $data['has_theme_files'] ?? false
            );
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => 'plugin_files_batch_import', 'extracted' => $result['extracted'], 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next, 'message' => 'Plugin files extracted'];
        }

        $state->update(['plugin_files_offset' => $result['new_offset'], 'progress' => 77]);
        return ['tick' => 'plugin_files_batch_import', 'extracted' => $result['extracted'], 'done' => false,
                'progress' => 77, 'next_tick' => 'plugin_files_batch_import',
                'message' => $this->verboseImportLogging()
                    ? "Extracting plugin files ({$result['new_offset']}/{$result['total']})…"
                    : ''];
    }

    private function tickThemeFilesScanImport(ImportState $state, array $data): array
    {
        $zip_path = $data['job']['package_path'] ?? '';
        $tmp_dir  = $this->tmpDir($state->id());
        $importer = new FileImporter();

        // Scoped to whatever's still checked in the Import Wizard's theme-files restore
        // picker (import-wizard.js's filteredManifest logic) — this tick only ever runs
        // when has_theme_files was true (see selectiveNextTick()), so an empty list here
        // unambiguously means every theme was unchecked, not "no filter, restore all."
        $selected_slugs = $this->sanitizeSlugs($data['manifest']['content']['theme_slugs'] ?? []);

        if (empty($selected_slugs)) {
            $next = $this->selectiveNextTick(
                'theme_files_scan_import',
                $data['has_media'] ?? false,
                $data['has_plugin_files'] ?? false,
                $data['has_theme_files'] ?? false
            );
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => 'theme_files_scan_import', 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next,
                    'message' => 'No theme files selected to restore'];
        }

        if ($importer->canUseSystemUnzip()) {
            $all_ok = true;
            $count  = 0;
            foreach ($selected_slugs as $slug) {
                $result = $importer->extractAllViaExec($zip_path, 'themes/' . $slug . '/', get_theme_root() . '/' . $slug, $tmp_dir);
                if (!$result['success']) {
                    $all_ok = false;
                    break;
                }
                $count += $result['count'] ?? 0;
            }
            if ($all_ok) {
                delete_site_transient('update_themes');
                $next = $this->selectiveNextTick(
                    'theme_files_batch_import',
                    $data['has_media'] ?? false,
                    $data['has_plugin_files'] ?? false,
                    $data['has_theme_files'] ?? false
                );
                $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
                return ['tick' => 'theme_files_scan_import', 'done' => false,
                        'progress' => $this->progressFor($next), 'next_tick' => $next,
                        'message' => "Restored {$count} theme files"];
            }
            // Fall through to the PHP path on system-unzip failure.
        }

        $list_file = $tmp_dir . '/theme_files_import_list.json';
        $total     = $importer->listFiles($zip_path, 'themes/', $list_file);

        // Filter the file list to selected slugs only (first path segment of rel path) —
        // same approach as tickRestoreBackupScan()'s PHP ZipArchive fallback.
        $entries = json_decode(file_get_contents($list_file), true) ?: [];
        $entries = array_values(array_filter($entries, function (array $e) use ($selected_slugs): bool {
            $slug = strtok((string) ($e[1] ?? ''), '/');
            return in_array($slug, $selected_slugs, true);
        }));
        file_put_contents($list_file, json_encode($entries));
        $total = count($entries);

        $next = $total > 0 ? 'theme_files_batch_import' : $this->selectiveNextTick(
            'theme_files_scan_import',
            $data['has_media'] ?? false,
            $data['has_plugin_files'] ?? false,
            $data['has_theme_files'] ?? false
        );
        $state->update(['next_tick' => $next, 'theme_files_offset' => 0, 'progress' => $this->progressFor($next)]);
        return ['tick' => 'theme_files_scan_import', 'files' => $total, 'done' => false,
                'progress' => $this->progressFor($next), 'next_tick' => $next, 'message' => "Found {$total} theme files…"];
    }

    private function tickThemeFilesBatchImport(ImportState $state, array $data): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $tmp_dir   = $this->tmpDir($state->id());
        $list_file = $tmp_dir . '/theme_files_import_list.json';
        $offset    = (int) ($data['theme_files_offset'] ?? 0);

        $importer = new FileImporter();
        // Relative paths are like "twentytwentyfour/style.css" (the "themes/" prefix
        // was stripped), so extracting into the theme root reconstructs the theme layout.
        $result = $importer->extractBatch($zip_path, $list_file, $offset, get_theme_root());

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        if ($result['done']) {
            delete_site_transient('update_themes');
            $next = $this->selectiveNextTick(
                'theme_files_batch_import',
                $data['has_media'] ?? false,
                $data['has_plugin_files'] ?? false,
                $data['has_theme_files'] ?? false
            );
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => 'theme_files_batch_import', 'extracted' => $result['extracted'], 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next, 'message' => 'Theme files extracted'];
        }

        $state->update(['theme_files_offset' => $result['new_offset'], 'progress' => 81]);
        return ['tick' => 'theme_files_batch_import', 'extracted' => $result['extracted'], 'done' => false,
                'progress' => 81, 'next_tick' => 'theme_files_batch_import',
                'message' => $this->verboseImportLogging()
                    ? "Extracting theme files ({$result['new_offset']}/{$result['total']})…"
                    : ''];
    }

    private function tickMediaScanImport(ImportState $state, array $data): array
    {
        $zip_path = $data['job']['package_path'] ?? '';
        $tmp_dir  = $this->tmpDir($state->id());
        $importer = new FileImporter();

        if ($importer->canUseSystemUnzip()) {
            $result = $importer->extractAllViaExec($zip_path, 'files/wp-content/uploads/', WP_CONTENT_DIR . '/uploads', $tmp_dir);
            if ($result['success']) {
                $next = $this->selectiveNextTick(
                    'media_batch_import',
                    $data['has_media'] ?? false,
                    $data['has_plugin_files'] ?? false,
                    $data['has_theme_files'] ?? false
                );
                $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
                return ['tick' => 'media_scan_import', 'done' => false,
                        'progress' => $this->progressFor($next), 'next_tick' => $next,
                        'message' => "Restored {$result['count']} media files"];
            }
            // Fall through to the PHP path on system-unzip failure.
        }

        $list_file = $tmp_dir . '/media_import_list.json';
        $total     = $importer->listFiles($zip_path, 'files/wp-content/uploads/', $list_file);

        $state->update(['next_tick' => 'media_batch_import', 'media_import_offset' => 0, 'progress' => 78]);
        return ['tick' => 'media_scan_import', 'files' => $total, 'done' => false,
                'progress' => 78, 'next_tick' => 'media_batch_import', 'message' => "Found {$total} media files…"];
    }

    private function tickMediaBatchImport(ImportState $state, array $data): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $tmp_dir   = $this->tmpDir($state->id());
        $list_file = $tmp_dir . '/media_import_list.json';
        $offset    = (int) ($data['media_import_offset'] ?? 0);

        $importer = new FileImporter();
        // Relative paths in the list are like "2024/01/image.jpg" (prefix "files/wp-content/uploads/" was stripped).
        // Extract into wp-content/uploads/ so the final path is wp-content/uploads/2024/01/image.jpg.
        $result   = $importer->extractBatch($zip_path, $list_file, $offset, WP_CONTENT_DIR . '/uploads');

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        if ($result['done']) {
            $has_media        = $data['has_media'] ?? false;
            $has_plugin_files = $data['has_plugin_files'] ?? false;
            $has_theme_files  = $data['has_theme_files'] ?? false;
            $next = $this->selectiveNextTick('media_batch_import', $has_media, $has_plugin_files, $has_theme_files);
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => 'media_batch_import', 'extracted' => $result['extracted'], 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next, 'message' => 'Media files extracted'];
        }

        $state->update(['media_import_offset' => $result['new_offset'], 'progress' => 83]);
        return ['tick' => 'media_batch_import', 'extracted' => $result['extracted'], 'done' => false,
                'progress' => 83, 'next_tick' => 'media_batch_import',
                'message' => $this->verboseImportLogging()
                    ? "Extracting media files ({$result['new_offset']}/{$result['total']})…"
                    : ''];
    }

    private function tickSwapPreview(ImportState $state, array $data, array $manifest): array
    {
        $preview = $this->buildSelectivePreview($manifest);

        if (empty($preview)) {
            // Nothing staged in tmp tables (a files/settings-only package, or one with
            // post types and menus both deselected) — there's nothing for the user to
            // review, so apply immediately instead of pausing on an empty "Preview
            // Changes" screen with a Confirm & Apply button that has nothing to apply.
            // swap() still needs to run for its cleanup (tmp dir, source zip) — its
            // per-table upsert() already no-ops safely on any table with no tmp
            // counterpart (TableSwapper::upsert()'s tableExists() guard), so calling
            // it unconditionally here is safe even though nothing will actually merge.
            $result = $this->swap($state->id());
            if (!empty($result['error'])) {
                return $result;
            }
            return array_merge($result, ['tick' => 'swap', 'preview_mode' => 'selective', 'preview' => [], 'auto_applied' => true]);
        }

        return [
            'tick'         => 'preview',
            'preview_mode' => 'selective',
            'preview'      => $preview,
            'done'         => false,
            'progress'     => 95,
        ];
    }

    private function tickDone(ImportState $state, string $job_id, ImportJob $job): array
    {
        $state->delete();
        $tmp_dir = $this->tmpDir($job_id);
        if (is_dir($tmp_dir)) {
            Fs::delete($tmp_dir, true);
        }

        if ($job->full_restore) {
            $this->postRestoreFixup($job);
        }

        // No disable() call here — tickDone() is only ever reached from
        // within tick()'s own try/finally (see tick()), which already
        // guarantees .maintenance is cleared before this response returns.
        // endRestore() IS needed here though: it's the actual "this whole
        // restore is over" signal for the continuous front-end gate, which
        // tick()'s per-request disable() deliberately doesn't touch.
        MaintenanceMode::endRestore();

        return ['tick' => 'done', 'done' => true, 'progress' => 100];
    }

    /**
     * Post-import fixups for full restore:
     *  - Force siteurl/home to the correct destination URL (backstop in case
     *    inline replacement missed a value due to serialisation edge cases).
     *  - Update wp_posts.guid for all known source URL variants.
     *
     * Uses WP_SITEURL/WP_HOME constants when defined (they override the DB
     * regardless), avoiding get_site_url() which reads the just-swapped options
     * table that may still contain the staging value.
     */
    private function postRestoreFixup(ImportJob $job): void
    {
        global $wpdb;

        $dest = rtrim(
            defined('WP_SITEURL') ? WP_SITEURL : (defined('WP_HOME') ? WP_HOME : $job->destination_url),
            '/'
        );
        if ($dest === '') {
            return;
        }

        $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name IN ('siteurl', 'home')",
            $dest
        ));

        $src       = rtrim($job->source_url, '/');
        $src_https = preg_replace('/^https?/i', 'https', $src);
        $src_http  = preg_replace('/^https?/i', 'http',  $src);
        $dst_http  = preg_replace('/^https?/i', 'http',  $dest);

        $guid_searches = array_unique(array_filter([$src_https, $src_http]));
        if ($dst_http !== $dest) {
            $guid_searches[] = $dst_http;
        }

        foreach ($guid_searches as $search) {
            if ($search === $dest) {
                continue;
            }
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$wpdb->posts}` SET guid = REPLACE(guid, %s, %s)",
                $search,
                $dest
            ));
        }
    }

    // =========================================================================
    // Swap (operator confirmation)
    // =========================================================================

    public function swap(string $job_id): array
    {
        $state = ImportState::load($job_id);
        $data  = $state->get();

        if (!$data) {
            return ['error' => 'Import state not found.'];
        }

        // Bracketed to THIS request only (see MaintenanceMode's docblock) —
        // swap() is a single synchronous call (the wizard JS doesn't poll
        // again until it returns), so this is actually the highest-value
        // place to hold it: it covers the exact moment live tables are
        // mutated, with zero risk of blocking a subsequent request the way
        // holding it across the tick loop's polls did.
        MaintenanceMode::enable();

        try {
            $job     = ImportJob::fromArray($data['job']);
            $swapper = new TableSwapper();

            if ($job->full_restore) {
                $short_tables = array_unique(array_values($data['short_tables'] ?? []));
                $result       = $swapper->swap($short_tables);
            } else {
                // Selective deploy: merge only the exported rows into live tables.
                // Options were already UPSERTed directly; exclude them from the row merge too.
                $tables = array_values(array_unique(array_column(array_values(self::SQL_FILES), 1)));
                $tables = array_values(array_filter($tables, fn($t) => $t !== 'options'));
                $result = $swapper->upsert($tables);
            }

            if (!empty($result['error'])) {
                return $result;
            }

            if (!$job->full_restore) {
                $this->restoreMenuSettings($data);
            }

            $state->update(['next_tick' => 'done', 'progress' => 100]);

            $tmp_dir = $this->tmpDir($job_id);
            if (is_dir($tmp_dir)) {
                Fs::delete($tmp_dir, true);
            }

            // Only delete a package that was a one-off upload for THIS import
            // (deployguard-imports/, via ajax_upload()) — never one restored
            // directly from the Packages page (deployguard-packages/), which is
            // the admin's actual saved backup and must survive a restore.
            $package_path = $data['job']['package_path'] ?? '';
            if ($package_path && file_exists($package_path) && $this->isTemporaryUpload($package_path)) {
                Fs::delete($package_path);
            }

            return array_merge($result, ['done' => true, 'progress' => 100]);
        } finally {
            MaintenanceMode::disable();
            // swap() is the actual end of the restore for both the interactive
            // Preview → Confirm & Apply path and the auto-applied path (neither
            // polls again after this call, success or error) — clear the
            // continuous front-end flag here too.
            MaintenanceMode::endRestore();
        }
    }

    /**
     * Restore menu settings that reference term_ids directly — nav_menu_locations
     * (Appearance → Menus → Manage Locations) and nav_menu_options['auto_add']
     * ("Automatically add new top-level pages to this menu") — after the term merge
     * above has actually created/updated the destination's menu terms. Must run here,
     * not during the tick loop — the ID *decisions* are made earlier
     * (ConflictResolver::resolveTerm(), mirroring how posts are resolved), but those
     * terms don't really exist on the live site until upsert() merges them in above.
     *
     * Both are resolved by menu slug (the 'nav_menu' slice of term_slug_map, accumulated
     * across every terms tick) rather than a precomputed term_id — the source term_id is
     * never guaranteed to survive migration. Both merge into whatever the destination
     * already has rather than replacing wholesale, so a location/auto-add setting this
     * export didn't touch isn't wiped. Anything that didn't resolve to a live term_id (menu
     * not selected for export, or the rare exact-ID-collision case documented in
     * ConflictResolver::resolveTerm()) is safely skipped.
     */
    private function restoreMenuSettings(array $data): void
    {
        $slug_map = $data['term_slug_map']['nav_menu'] ?? [];
        if (empty($slug_map)) {
            return;
        }

        $locations = $data['manifest']['content']['menu_locations'] ?? [];
        if (!empty($locations) && is_array($locations)) {
            $current = get_theme_mod('nav_menu_locations', []);
            if (!is_array($current)) {
                $current = [];
            }

            $changed = false;
            foreach ($locations as $location_slug => $menu_slug) {
                if (isset($slug_map[$menu_slug])) {
                    $current[$location_slug] = (int) $slug_map[$menu_slug];
                    $changed = true;
                }
            }

            if ($changed) {
                set_theme_mod('nav_menu_locations', $current);
            }
        }

        $auto_add = $data['manifest']['content']['menu_auto_add'] ?? [];
        if (!empty($auto_add) && is_array($auto_add)) {
            $nav_menu_options = get_option('nav_menu_options', []);
            if (!is_array($nav_menu_options)) {
                $nav_menu_options = [];
            }
            $current_auto_add = $nav_menu_options['auto_add'] ?? [];
            if (!is_array($current_auto_add)) {
                $current_auto_add = [];
            }

            $changed = false;
            foreach ($auto_add as $menu_slug) {
                if (isset($slug_map[$menu_slug])) {
                    $dest_id = (int) $slug_map[$menu_slug];
                    if (!in_array($dest_id, $current_auto_add, true)) {
                        $current_auto_add[] = $dest_id;
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $nav_menu_options['auto_add'] = array_values($current_auto_add);
                update_option('nav_menu_options', $nav_menu_options);
            }
        }
    }

    public function rollback(): array
    {
        // Bracketed to THIS request only (see MaintenanceMode's docblock) —
        // a single synchronous call, so covers the moment live tables are
        // reverted with no risk of blocking a subsequent request.
        MaintenanceMode::enable();

        try {
            // Restore options that were UPSERTed directly (not covered by the table swap rollback).
            // Use direct SQL rather than update_option() — plugins like Divi hook update_option_et_divi
            // and update_option_theme_mods_* to rebuild CSS/caches, which causes fatal errors in the
            // AJAX context before wp_send_json_success() can run.
            $snapshot = get_option('deployguard_opts_pre_import', null);
            if (is_array($snapshot) && !empty($snapshot)) {
                global $wpdb;
                foreach ($snapshot as $name => $value) {
                    $wpdb->query(
                        $wpdb->prepare(
                            "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s",
                            $value,
                            $name
                        )
                    );
                }
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete('notoptions', 'options');
                delete_option('deployguard_opts_pre_import');
            }

            $this->rollbackCustomCss();

            $swapper = new TableSwapper();
            return $swapper->rollback();
        } finally {
            MaintenanceMode::disable();
            // rollback() always means the restore lifecycle is over — clear
            // the continuous front-end flag too, not just the per-request file.
            MaintenanceMode::endRestore();
        }
    }

    /**
     * Finalize the pending import: drop its rollback backup and snapshot options,
     * keeping the imported data as final. Mirrors rollback()'s TableSwapper delegation.
     */
    public function accept(): array
    {
        $swapper = new TableSwapper();
        return $swapper->commitBackup('accepted');
    }

    /**
     * Undo applyCustomizerCss()'s direct wp_posts/wp_options writes: restore the
     * destination's custom_css post_content (or remove the post entirely if
     * applyCustomizerCss() had to create it) and its pre-import theme_mods_ value.
     * A no-op if no Customizer CSS was imported this run.
     */
    private function rollbackCustomCss(): void
    {
        $snapshot = get_option('deployguard_customcss_pre_import', null);
        if (!is_array($snapshot)) {
            return;
        }
        global $wpdb;

        if (!empty($snapshot['existed']) && !empty($snapshot['post_id'])) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$wpdb->posts}` SET post_content = %s WHERE ID = %d",
                $snapshot['content'],
                $snapshot['post_id']
            ));
            clean_post_cache((int) $snapshot['post_id']);
        } elseif (!empty($snapshot['created_id'])) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$wpdb->posts}` WHERE ID = %d AND post_type = 'custom_css'",
                $snapshot['created_id']
            ));
            clean_post_cache((int) $snapshot['created_id']);
        }

        if (!empty($snapshot['mods_key'])) {
            if ($snapshot['mods_before'] !== null) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s",
                    $snapshot['mods_before'],
                    $snapshot['mods_key']
                ));
            }
            wp_cache_delete($snapshot['mods_key'], 'options');
        }

        delete_option('deployguard_customcss_pre_import');
    }

    /**
     * Snapshot current values of the given option names so they can be restored on rollback.
     * Only runs on the first options tick (byte_offset === 0).
     */
    private function snapshotOptions(array $option_names): void
    {
        if (empty($option_names)) {
            return;
        }
        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($option_names), '%s'));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value FROM `{$wpdb->options}` WHERE option_name IN ({$placeholders})",
                ...$option_names
            ),
            ARRAY_A
        );
        $snapshot = [];
        foreach ($rows as $row) {
            $snapshot[$row['option_name']] = $row['option_value'];
        }
        update_option('deployguard_opts_pre_import', $snapshot, false);
    }

    /**
     * Find or create the destination's custom_css post for the active stylesheet,
     * write $css into its post_content, and fix custom_css_post_id in theme_mods.
     * All via direct SQL to avoid update_option() hooks (Divi rebuilds CSS on theme_mods write).
     */
    private function applyCustomizerCss(string $css): void
    {
        global $wpdb;

        $stylesheet = (string) $wpdb->get_var(
            "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = 'stylesheet'"
        );
        if (!$stylesheet) {
            return;
        }

        $post_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM `{$wpdb->posts}` WHERE post_type = 'custom_css' AND post_name = %s LIMIT 1",
                $stylesheet
            )
        );

        // Snapshot the destination's pre-import state so rollback() can undo this method's
        // direct wp_posts / wp_options writes — neither is covered by the normal options
        // snapshot (wp_options rows named in the export's whitelist only; theme_mods_ isn't
        // in that list unless "Theme & Plugin Settings" was also selected) or the table-swap
        // rollback (only tracks the exported deployguard_tmp_* tables, and the custom_css post isn't
        // one of them since it's applied here via direct SQL, not the normal row-merge path).
        $mods_key_for_snapshot = 'theme_mods_' . $stylesheet;
        update_option('deployguard_customcss_pre_import', [
            'existed'     => (bool) $post_id,
            'post_id'     => $post_id,
            'content'     => $post_id ? (string) $wpdb->get_var(
                $wpdb->prepare("SELECT post_content FROM `{$wpdb->posts}` WHERE ID = %d", $post_id)
            ) : '',
            'created_id'  => 0,
            'mods_key'    => $mods_key_for_snapshot,
            'mods_before' => $wpdb->get_var(
                $wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $mods_key_for_snapshot)
            ),
        ], false);

        $now     = current_time('mysql');
        $now_gmt = current_time('mysql', true);

        if ($post_id) {
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE `{$wpdb->posts}` SET post_content = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d",
                    $css, $now, $now_gmt, $post_id
                )
            );
        } else {
            $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO `{$wpdb->posts}`
                     (post_title, post_name, post_content, post_status, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt, comment_status, ping_status, guid)
                     VALUES (%s, %s, %s, 'publish', 'custom_css', %s, %s, %s, %s, 'closed', 'closed', '')",
                    $stylesheet, $stylesheet, $css,
                    $now, $now_gmt, $now, $now_gmt
                )
            );
            $post_id = (int) $wpdb->insert_id;

            // No custom_css post existed before import — remember the new one so
            // rollback() can remove it again rather than leaving it behind.
            $snapshot = get_option('deployguard_customcss_pre_import', []);
            if (is_array($snapshot)) {
                $snapshot['created_id'] = $post_id;
                update_option('deployguard_customcss_pre_import', $snapshot, false);
            }
        }

        if (!$post_id) {
            return;
        }

        // Fix custom_css_post_id in theme_mods — the imported value is the source site's post ID.
        $mods_key = 'theme_mods_' . $stylesheet;
        $mods_raw = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s",
                $mods_key
            )
        );
        if ($mods_raw !== null) {
            $mods = maybe_unserialize($mods_raw);
            if (is_array($mods)) {
                $mods['custom_css_post_id'] = $post_id;
                $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s",
                        maybe_serialize($mods),
                        $mods_key
                    )
                );
            }
        }

        wp_cache_delete($mods_key, 'options');
        clean_post_cache($post_id);
    }

    // =========================================================================

    /**
     * After the postmeta tick completes, update deployguard_tmp_postmeta.post_id to use
     * destination IDs rather than source IDs for any pages remapped by overwriteBySlug.
     *
     * Without this, postmeta for a remapped page (e.g. source_id=100 → dest_id=45)
     * would remain at post_id=100, causing it to be assigned to the wrong live post.
     *
     * @param string     $job_id
     * @param array<int,int> $id_remap  source_id => dest_id pairs
     */
    private function remapTmpPostmeta(string $job_id, array $id_remap): void
    {
        if (empty($id_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'postmeta';
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$tmp_table}'")) {
            return;
        }

        // Two-phase remap via negative placeholders: applying `UPDATE ... WHERE post_id
        // = source` one pair at a time is unsafe when remap entries chain (e.g. one
        // entry's source_id happens to equal a different entry's dest_id) — an earlier
        // update's result could get caught and re-rewritten by a later update's WHERE
        // clause. Real post IDs are always positive, so a negative placeholder can never
        // collide with a genuine source or destination ID in either phase.
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET post_id = %d WHERE post_id = %d",
                $placeholder, (int) $source_id
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET post_id = %d WHERE post_id = %d",
                (int) $dest_id, $placeholder_of[$source_id]
            ));
        }
    }

    /**
     * After the termmeta tick completes, update deployguard_tmp_termmeta.term_id to use
     * destination IDs rather than source IDs for any terms remapped by resolveTerm().
     *
     * Without this, term meta for a remapped term (e.g. source_id=100 → dest_id=45)
     * would remain at term_id=100, causing it to be assigned to the wrong live term.
     *
     * @param string         $job_id
     * @param array<int,int> $id_remap source term_id => dest term_id pairs (already
     *                                 flattened across taxonomies by the caller)
     */
    private function remapTmpTermMeta(string $job_id, array $id_remap): void
    {
        if (empty($id_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'termmeta';
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$tmp_table}'")) {
            return;
        }

        // Two-phase remap via negative placeholders — see remapTmpPostmeta() for why a
        // single pass of sequential per-pair UPDATEs is unsafe when remap entries chain.
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET term_id = %d WHERE term_id = %d",
                $placeholder, (int) $source_id
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET term_id = %d WHERE term_id = %d",
                (int) $dest_id, $placeholder_of[$source_id]
            ));
        }
    }

    /**
     * Rewrite post_parent values in the tmp posts table so hierarchical relationships
     * (a Page's parent, an ACF field's parent field group, etc.) point at destination
     * IDs rather than source IDs shifted by overwriteBySlug(). Without this, a child
     * post whose parent collided with existing destination content and got a fresh ID
     * would keep pointing at the old, no-longer-correct parent.
     *
     * @param string         $job_id
     * @param array<int,int> $id_remap source post_id => dest post_id pairs
     */
    private function remapTmpPostParent(string $job_id, array $id_remap): void
    {
        if (empty($id_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'posts';
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$tmp_table}'")) {
            return;
        }

        // Two-phase remap via negative placeholders — see remapTmpPostmeta() for why a
        // single pass of sequential per-pair UPDATEs is unsafe when remap entries chain.
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET post_parent = %d WHERE post_parent = %d",
                $placeholder, (int) $source_id
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET post_parent = %d WHERE post_parent = %d",
                (int) $dest_id, $placeholder_of[$source_id]
            ));
        }
    }

    /**
     * Fix up Divi Theme Builder's own ID-based cross-references after a remap.
     *
     * Unlike ordinary postmeta, Divi stores structural links between its own posts
     * as opaque post IDs inside specific meta *values*, keyed as follows:
     *   - et_template posts:     _et_body_layout_id / _et_header_layout_id / _et_footer_layout_id
     *                             (each pointing at an et_body_layout/et_header_layout/
     *                             et_footer_layout post)
     *   - et_theme_builder post: _et_template (one row per assigned et_template post;
     *                             a post can have several, hence no WHERE post_id qualifier)
     * remapTmpPostmeta() only fixes the post_id *column* (which post a meta row belongs
     * to) — it has no idea these particular meta_values are themselves post ID references,
     * so if any of these posts collide with existing destination content and get a fresh
     * ID via ConflictResolver, the layout assignment/Theme Builder structure would silently
     * point at whatever unrelated post now has the old ID (or nothing) without this.
     *
     * @param string         $job_id
     * @param array<int,int> $id_remap source post_id => dest post_id pairs
     */
    private function remapDiviTemplateReferences(string $job_id, array $id_remap): void
    {
        if (empty($id_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'postmeta';
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$tmp_table}'")) {
            return;
        }

        $meta_keys         = ['_et_body_layout_id', '_et_header_layout_id', '_et_footer_layout_id', '_et_template'];
        $placeholders_sql  = implode(',', array_fill(0, count($meta_keys), '%s'));

        // Two-phase remap via negative placeholders — see remapTmpPostmeta() for why a
        // single pass of sequential per-pair UPDATEs is unsafe when remap entries chain.
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d WHERE meta_key IN ($placeholders_sql) AND meta_value = %s",
                array_merge([$placeholder], $meta_keys, [(string) $source_id])
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d WHERE meta_key IN ($placeholders_sql) AND meta_value = %s",
                array_merge([(int) $dest_id], $meta_keys, [(string) $placeholder_of[$source_id]])
            ));
        }
    }

    /**
     * Fix up featured-image references (_thumbnail_id postmeta values) after a remap.
     *
     * _thumbnail_id stores a raw attachment post ID as its meta *value* — WordPress
     * core itself, not a plugin — so if that attachment collides with existing
     * destination content and gets a fresh ID via ConflictResolver, the referencing
     * post's featured image would silently point at whatever unrelated post now has
     * the old ID (or nothing). Same class of gap as remapDiviTemplateReferences()
     * above, just for a WordPress core relationship used on nearly every real site.
     *
     * @param string         $job_id
     * @param array<int,int> $id_remap source post_id => dest post_id pairs
     */
    private function remapFeaturedImageReferences(string $job_id, array $id_remap): void
    {
        if (empty($id_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'postmeta';
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$tmp_table}'")) {
            return;
        }

        // Two-phase remap via negative placeholders — see remapTmpPostmeta() for why a
        // single pass of sequential per-pair UPDATEs is unsafe when remap entries chain.
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
                $placeholder, (string) $source_id
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
                (int) $dest_id, (string) $placeholder_of[$source_id]
            ));
        }
    }

    /**
     * After the term_relationships tick completes, update deployguard_tmp_term_relationships so
     * object_id/term_taxonomy_id reference destination IDs rather than source IDs for any
     * rows shifted by overwriteBySlug()/resolveTermTaxonomy().
     *
     * Without this: a remapped post's (e.g. source_id=100 → dest_id=45) category/tag/menu
     * membership would remain attached to object_id=100 — either orphaned, or worse, silently
     * attached to whatever unrelated post already has that ID on the destination. Likewise a
     * remapped nav_menu term_taxonomy row would leave menu items pointing at the old,
     * no-longer-existing term_taxonomy_id, breaking the imported menu's structure.
     *
     * @param string         $job_id
     * @param array<int,int> $id_remap      source post_id => dest post_id pairs
     * @param array<int,int> $menu_tt_remap source term_taxonomy_id => dest term_taxonomy_id pairs
     */
    private function remapTmpTermRelationships(string $job_id, array $id_remap, array $tt_remap): void
    {
        if (empty($id_remap) && empty($tt_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'term_relationships';
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$tmp_table}'")) {
            return;
        }
        // Two-phase remap via negative placeholders for both columns — see
        // remapTmpPostmeta() for why sequential per-pair UPDATEs are unsafe when remap
        // entries chain. This is exactly what produced a real cross-wiring bug: two
        // themes' wp_global_styles term_relationships got swapped because one theme's
        // source term_taxonomy_id happened to equal the OTHER theme's destination
        // term_taxonomy_id, so the second UPDATE in the naive loop caught and rewrote
        // rows the first UPDATE had just written.
        $placeholder = 0;

        $obj_placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $obj_placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET object_id = %d WHERE object_id = %d",
                $placeholder, (int) $source_id
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET object_id = %d WHERE object_id = %d",
                (int) $dest_id, $obj_placeholder_of[$source_id]
            ));
        }

        $tt_placeholder_of = [];
        foreach ($tt_remap as $source_tt_id => $dest_tt_id) {
            $placeholder--;
            $tt_placeholder_of[$source_tt_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET term_taxonomy_id = %d WHERE term_taxonomy_id = %d",
                $placeholder, (int) $source_tt_id
            ));
        }
        foreach ($tt_remap as $source_tt_id => $dest_tt_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET term_taxonomy_id = %d WHERE term_taxonomy_id = %d",
                (int) $dest_tt_id, $tt_placeholder_of[$source_tt_id]
            ));
        }
    }

    /**
     * Merges a [taxonomy => [key => value]] partial (this tick's new term_id/slug remap
     * entries) into an existing accumulator. Uses + (array union) at both levels — the
     * outer taxonomy key is a safe string key for array_merge(), but the inner key (a
     * term_id or slug) is not: array_merge() renumbers integer keys and would silently
     * destroy the term_id=>dest_id association, and even string slug keys would have one
     * taxonomy's whole prior chunk of entries overwritten wholesale by the next chunk's
     * partial rather than accumulated.
     *
     * @param array<string,array<int|string,int>> $existing
     * @param array<string,array<int|string,int>> $partial
     * @return array<string,array<int|string,int>>
     */
    private function mergeTaxonomyMap(array $existing, array $partial): array
    {
        foreach ($partial as $taxonomy => $entries) {
            $existing[$taxonomy] = ($existing[$taxonomy] ?? []) + $entries;
        }
        return $existing;
    }

    private function buildSelectivePreview(array $manifest): array
    {
        global $wpdb;
        $preview    = [];
        $post_types = $manifest['content']['post_types'] ?? [];
        $tmp_prefix = $wpdb->prefix . TableSwapper::TMP_PREFIX;

        foreach ($post_types as $type) {
            $tmp_table = $tmp_prefix . 'posts';
            if (!$GLOBALS['wpdb']->get_var("SHOW TABLES LIKE '$tmp_table'")) {
                continue;
            }
            $incoming = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM `{$tmp_table}` WHERE post_type = %s", $type
            ));
            $live = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM `{$wpdb->prefix}posts` WHERE post_type = %s AND post_status != 'trash'", $type
            ));
            $preview[] = ['post_type' => $type, 'incoming' => $incoming, 'live_current' => $live];
        }

        if (!empty($manifest['content']['include_menus'])) {
            $terms_tmp = $tmp_prefix . 'terms';
            $incoming  = $GLOBALS['wpdb']->get_var("SHOW TABLES LIKE '{$terms_tmp}'")
                ? (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$terms_tmp}`")
                : 0;
            $live = (int) $wpdb->get_var(
                "SELECT COUNT(DISTINCT t.`term_id`) FROM `{$wpdb->prefix}terms` t
                 INNER JOIN `{$wpdb->prefix}term_taxonomy` tt ON t.`term_id` = tt.`term_id`
                 WHERE tt.`taxonomy` = 'nav_menu'"
            );
            $preview[] = ['post_type' => 'nav_menu', 'incoming' => $incoming, 'live_current' => $live];
        }

        return $preview;
    }

    private function selectiveNextTick(
        string $current,
        bool $has_media = false,
        bool $has_plugin_files = false,
        bool $has_theme_files = false
    ): string {
        $sequence = ['sql_posts', 'sql_postmeta', 'sql_terms', 'sql_term_taxonomy', 'sql_term_relationships', 'sql_termmeta', 'sql_options'];
        if ($has_plugin_files) {
            $sequence[] = 'plugin_files_scan_import';
            $sequence[] = 'plugin_files_batch_import';
        }
        if ($has_theme_files) {
            $sequence[] = 'theme_files_scan_import';
            $sequence[] = 'theme_files_batch_import';
        }
        if ($has_media) {
            $sequence[] = 'media_scan_import';
            $sequence[] = 'media_batch_import';
        }
        $sequence[] = 'swap';
        $sequence[] = 'done';
        $idx = array_search($current, $sequence, true);
        return $sequence[$idx + 1] ?? 'done';
    }

    private function progressFor(string $tick): int
    {
        $map = [
            'sql_posts'                 => 20,
            'sql_postmeta'              => 35,
            'sql_terms'                 => 50,
            'sql_term_taxonomy'         => 60,
            'sql_term_relationships'    => 65,
            'sql_termmeta'              => 68,
            'sql_options'               => 72,
            'plugin_files_scan_import'  => 74,
            'plugin_files_batch_import' => 77,
            'theme_files_scan_import'   => 79,
            'theme_files_batch_import'  => 81,
            'media_scan_import'         => 83,
            'media_batch_import'        => 87,
            'swap'                      => 90,
            'done'                      => 100,
        ];
        return $map[$tick] ?? 0;
    }

    private function tmpDir(string $job_id): string
    {
        return WP_CONTENT_DIR . '/deployguard-tmp/' . $job_id;
    }

    /**
     * True only for a package sitting in deployguard-imports/ — the scratch
     * landing spot ajax_upload() writes a just-uploaded file to for a single
     * import (see ImportAjax::redirectToImportsDir()). False for anything in
     * deployguard-packages/, the admin's permanent backup store, which a
     * restore driven from the Packages page reads directly and must never
     * delete after applying.
     */
    private function isTemporaryUpload(string $package_path): bool
    {
        $real_path = realpath($package_path);
        if (!$real_path) {
            return false;
        }
        $imports_dir = realpath(WP_CONTENT_DIR . '/deployguard-imports');
        return $imports_dir && strncmp($real_path, $imports_dir . DIRECTORY_SEPARATOR, strlen($imports_dir) + 1) === 0;
    }
}
