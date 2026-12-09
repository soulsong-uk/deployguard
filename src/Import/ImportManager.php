<?php

namespace DeployGuard\Import;

use DeployGuard\Export\DeployTracker;
use DeployGuard\Export\ExportManager;
use DeployGuard\Filesystem\Fs;
use DeployGuard\Licensing\Tier;
use DeployGuard\Media\ThumbnailRegenerator;
use DeployGuard\Sql\TableHelper;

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
 * maps once the relevant tick reports done, using a single CASE-based UPDATE
 * per column (see buildRemapCaseUpdate()'s own docblock — this replaced an
 * earlier two-phase negative-placeholder technique that silently corrupted
 * data on the `bigint UNSIGNED` columns involved). Actually applying the
 * imported data to live tables happens in TableSwapper, not here — this
 * class only populates dgrd_tmp_* tables and then calls swap()/upsert().
 *
 * Direct, uncached $wpdb queries throughout (staging-table existence checks,
 * bulk remap UPDATEs, per-row conflict lookups) — dgrd_tmp_* tables
 * are this plugin's own internal staging tables, with no WP_Query/get_post()
 * equivalent. Table names are always $wpdb->prefix plus this plugin's own
 * hardcoded TableSwapper::TMP_PREFIX constant + a fixed suffix (never
 * external input). error_log() calls are genuine tick-failure/row-import-
 * failure logging a data-restore tool needs to survive regardless of
 * WP_DEBUG, not routine debug chatter.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.PHP.DevelopmentFunctions.error_log_error_log
class ImportManager
{
    /**
     * Matches a plugin's main file path exactly as WordPress itself identifies
     * a plugin ('slug/main-file.php' or a flat 'file.php'), used to validate
     * plugin-file-path strings read from user input (plugins_to_disable) before
     * they're trusted. Also defined, identically, as
     * DeployGuard\Installer\Manifest::PLUGIN_FILE_PATTERN — the standalone
     * installer runs with no WordPress loaded and its own separate autoloader,
     * so it can't reference this class; keep both in sync if this ever changes.
     */
    public const PLUGIN_FILE_PATTERN = '#^[A-Za-z0-9_.\-]+(?:/[A-Za-z0-9_.\-]+)?\.php$#';

    const SQL_FILES = [
        'posts'               => ['sql/posts.sql',              'posts'],
        'postmeta'            => ['sql/postmeta.sql',           'postmeta'],
        'terms'               => ['sql/terms.sql',              'terms'],
        'term_taxonomy'       => ['sql/term_taxonomy.sql',      'term_taxonomy'],
        'term_relationships'  => ['sql/term_relationships.sql', 'term_relationships'],
        'termmeta'            => ['sql/termmeta.sql',           'termmeta'],
        'options'             => ['sql/options.sql',            'options'],
    ];

    /**
     * Post types that land in a selective package's flat post_ids list but are never DeployTracker
     * content categories of their own: attachments are the separate media category, menu items are
     * the separate menu category (bool, no per-ID tracking), revisions are never tracked at all.
     */
    private const UNTRACKED_IMPORTED_POST_TYPES = ['revision', 'nav_menu_item', 'wp_navigation'];

    private TableHelper $helper;

    public function __construct()
    {
        \DeployGuard\Sql\SqlMode::ensureBackslashEscapes();
        $this->helper = new TableHelper();
    }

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
     *
     * $data['verbose_override'], when present, is the Progress panel's own
     * "Show detailed log" checkbox (SettingsAdmin::ajaxToggleVerbose()) — a
     * TEMPORARY, per-job setting stored only in this job's own ImportState
     * row (naturally gone once the job finishes/expires), never written back
     * to the persisted deployguard_export option — see
     * ExportManager::verboseExportLogging()'s identical note.
     */
    private function verboseImportLogging(array $data = []): bool
    {
        if (array_key_exists('verbose_override', $data)) {
            return (bool) $data['verbose_override'];
        }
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

            if (in_array($import_mode, ['plugin_backup', 'theme_backup', 'core_backup', 'media_backup'], true)) {
                $state->set([
                    'job'       => $job->toArray(),
                    'manifest'  => $manifest,
                    'next_tick' => 'restore_backup_scan',
                    'progress'  => 0,
                ]);
                return $state->id();
            }

            // Every dgrd_tmp_* name is shared by every import run (no timestamp
            // namespacing), so the moment THIS job starts staging, any staging
            // table still on disk from an earlier run stops being that run's —
            // and stops being safe. Two distinct things go wrong if it's left:
            //   1. upsert() is always called with the full SQL_FILES table list,
            //      but tickSql() skips any table this package has no .sql for —
            //      so a stale tmp table from an earlier import would be picked
            //      up and merged into live by THIS import, silently re-applying
            //      (or reverting) content this package never contained.
            //   2. doRollbackUpsert() uses the tmp table as its authoritative
            //      "which rows did this import touch" reference. A tmp table
            //      refilled by a different run would make it delete live rows
            //      the pending backup never actually touched.
            // Clearing here — before a single row is staged — is the only
            // point where dropping them is unambiguously safe (see
            // TableSwapper::commitBackup()'s own docblock for why the same
            // drop can't be done from inside upsert() itself). Covers both the
            // full_restore and selective branches below; the file-only modes
            // above never stage any DB tables at all.
            (new TableSwapper())->invalidateStagedTables();
            // From here the staging tables are this job's — see
            // TableSwapper::STAGING_OWNER_OPTION and stagingProblem().
            TableSwapper::claimStaging($state->id());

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
                // (dgrd_tmp_*/dgrd_bak_*) — SqlExporter::getAllTables()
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
                        $short = $this->helper->stripPrefix($table, $source_prefix);
                        return strncmp($short, TableSwapper::TMP_PREFIX, strlen(TableSwapper::TMP_PREFIX)) !== 0
                            && strncmp($short, TableSwapper::BACKUP_PREFIX, strlen(TableSwapper::BACKUP_PREFIX)) !== 0;
                    }
                ));

                $short_tables = [];
                foreach ($all_tables as $table) {
                    $short = $this->helper->stripPrefix($table, $source_prefix);
                    $short_tables[$table] = $short ?: $table;
                }

                $tmp_dir = $this->tmpDir($state->id());
                wp_mkdir_p($tmp_dir);

                $reader = new PackageReader($job->package_path);
                $extract_errors = [];
                foreach ($all_tables as $table) {
                    $ok = $reader->extractSqlFile('sql/tables/' . $table . '.sql', $tmp_dir . '/' . $table . '.sql');
                    if (!$ok) {
                        $extract_errors[] = $table;
                    }
                }
                // Unlike the selective branch below (which only logs and continues —
                // missing options.sql/posts.sql etc. there are non-fatal), a Full Restore
                // is all-or-nothing: proceeding with a partial $all_tables set would let
                // TableSwapper::swap() drop a live table (e.g. wp_options) and rename in a
                // tmp table that was never actually populated. Fail here, before next_tick
                // is ever set to restore_table, with a clear message instead of surfacing
                // deep into the tick loop or via TableSwapper's own generic SQL error.
                if (!empty($extract_errors)) {
                    throw new \Exception(
                        'This backup package is incomplete — missing SQL for: ' . implode(', ', $extract_errors)
                        . '. Re-export from the source site and try again.'
                    );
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
                    // A missing entry is expected and non-fatal here — options.sql/
                    // terms.sql/term_taxonomy.sql/termmeta.sql are only ever written
                    // by the export in the first place when there was something to
                    // put in them (see ExportManager::tickSqlOptions() and
                    // SqlExporter's term/termmeta export methods, all of which skip
                    // creating the file entirely for an empty set) — a Selective
                    // Deploy that didn't touch settings/terms simply won't have
                    // these files, and that's correct, not a failure. Only an entry
                    // that's genuinely PRESENT in the package but failed to extract
                    // (corruption, a truncated/partial write) is worth logging.
                    if (!$ok && $reader->entryExists($archive_path)) {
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

    /** Ticks that read the package ZIP itself (the SQL ticks read files extracted at init). */
    private const PACKAGE_READING_TICKS = [
        'plugin_files_scan_import', 'plugin_files_batch_import',
        'theme_files_scan_import', 'theme_files_batch_import',
        'media_scan_import', 'media_batch_import',
        'restore_files_scan', 'restore_files_batch',
        'restore_backup_scan', 'restore_backup_batch',
        'restore_plugin_scan', 'restore_plugin_batch',
    ];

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

        $started = microtime(true);
        try {
            $job         = ImportJob::fromArray($data['job']);
            $tick        = $data['next_tick'];
            $import_mode = ($data['manifest']['mode'] ?? 'selective');

            // The file steps read straight from the package ZIP, and every
            // FileImporter call treats a ZIP it can't open as "no files" — so
            // a package removed mid-import used to finish with nothing
            // restored and no warning (manual test P5-H1 step 7). Stop
            // instead; cancel() puts back settings this import already wrote.
            if (in_array($tick, self::PACKAGE_READING_TICKS, true)
                && !is_file((string) ($data['job']['package_path'] ?? ''))) {
                $this->cancel($job_id);
                return ['error' => 'The package file is no longer on the server, so the import stopped before restoring its files. Settings it had already written were put back; files it had already copied stay in place. Upload the package again to retry.', 'done' => true];
            }

            if (in_array($import_mode, ['plugin_backup', 'theme_backup', 'core_backup', 'media_backup'], true)) {
                $result = $this->tickBackupRestore($state, $data, $job, $tick, $import_mode);
            } elseif ($job->full_restore) {
                $result = $this->tickFullRestore($state, $data, $job, $tick);
            } else {
                $result = $this->tickSelective($state, $data, $job, $tick);
            }

            // Surfaced in the wizard's own log panel (import-wizard.js) so slow steps are
            // visible from the browser alone — no server access/WP_DEBUG needed to see
            // where an import's time is actually going.
            $result['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
            return $result;
        } catch (\Throwable $e) {
            error_log('[DEPLOYGUARD] Import tick fatal for job ' . $job_id . ': ' . $e->getMessage());
            // Only safe to wipe this job's tmp tables/state if nothing has actually
            // been applied to live yet. Once TableSwapper::swap()/upsert() has run, a
            // real pending accept/rollback decision exists (see hasPendingBackup()) and
            // must be left intact for the user to resolve on the Imports page — not
            // silently deleted out from under them just because a LATER, less-critical
            // tick (e.g. history recording right after a real, successful swap) happened
            // to be the one that failed.
            if ((new TableSwapper())->hasPendingBackup()) {
                return ['error' => 'The import ran into an unexpected error after applying changes (' . $e->getMessage() . '). Go to the Imports page to Accept or Rollback the pending changes.', 'done' => true];
            }
            $this->cancel($job_id);
            return ['error' => 'The import failed unexpectedly (' . $e->getMessage() . ') and any partial data has been cleaned up.', 'done' => true];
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
            case 'restore_plugin_repo_download': return $this->tickRestorePluginRepoDownload($state, $data, $mode);
            case 'done':
                $this->recordBackupRestoreHistory($data, $mode);
                $this->baselineDeployTrackerAfterBackupRestore($data, $mode);
                // Resolved BEFORE tickDone(), which may delete a temporary
                // uploaded package — the ZIP listing needs it to still exist.
                $want_regen  = $mode === 'media_backup' && empty($data['manifest']['media_backup']['include_image_sizes']);
                $regen_scope = null;
                if ($want_regen) {
                    $regen_scope = $this->resolveRegenScopeIds((string) ($data['job']['package_path'] ?? ''), 'uploads/');
                }
                $response = $this->tickDone($state, $state->id(), $job);
                // No database restore in this mode to wait for (files-only,
                // like every other backup-restore mode) — safe to signal the
                // client to start polling deployguard_regen_thumbs_tick
                // immediately, unlike full_restore/selective which must wait
                // for $swapper->swap()/upsert() to finish first (see swap()'s
                // own comment on this).
                if ($want_regen && $regen_scope !== []) {
                    $response['regen_thumbs'] = true;
                    if ($regen_scope !== null) {
                        ThumbnailRegenerator::storeScope($regen_scope);
                        $response['regen_thumbs_scoped'] = true;
                        $response['regen_thumbs_count']  = count($regen_scope);
                    }
                }
                return $response;
        }
        return ['error' => 'Unknown backup restore tick: ' . $tick, 'done' => true];
    }

    /**
     * Works out which attachments a media restore brought in, so thumbnail
     * regeneration can be scoped to just those instead of scanning the whole
     * library. Returns null = fall back to the full-library scan (ZIP
     * unavailable/too large, or more than SCOPED_MAX_IDS attachments); []
     * = files were restored but none map to attachment rows, so nothing any
     * scan could fix — skip regeneration.
     *
     * Enumerates the package ZIP's own media entries once, here, rather than
     * tracking paths during extraction: the system-unzip fast path
     * (FileImporter::extractAllViaExec()) only returns a file count, never
     * the individual paths that were written.
     */
    private function resolveRegenScopeIds(string $zip_path, string $zip_prefix): ?array
    {
        if ($zip_path === '' || !file_exists($zip_path)) {
            return null;
        }

        $listing = (new FileImporter())->listRelPaths($zip_path, $zip_prefix, ThumbnailRegenerator::SCOPED_MAX_PATHS);
        if ($listing['capped']) {
            return null;
        }

        $ids = (new ThumbnailRegenerator())->resolveAttachmentIdsByRelPaths($listing['paths']);
        if (count($ids) > ThumbnailRegenerator::SCOPED_MAX_IDS) {
            return null;
        }

        return $ids;
    }

    /**
     * Records a Plugin/Theme/Core Backup restore into Import History. These
     * never touch TableSwapper::swap()/upsert() (pure file copies, no database
     * change), so unlike Full Restore/Selective — which TableSwapper itself
     * records — they had no history entry at all before this. Recorded as
     * already 'restored' (not 'pending'): there's no accept/rollback decision
     * to make for a file-only restore, unlike a database change.
     *
     * @param array  $data Full import state — needs manifest for subject names
     *                     (plugin/theme names, core directories).
     * @param string $mode 'plugin_backup'|'theme_backup'|'core_backup'.
     */
    private function recordBackupRestoreHistory(array $data, string $mode): void
    {
        $manifest = $data['manifest'] ?? [];
        $subjects = [];

        switch ($mode) {
            case 'plugin_backup':
                foreach (($manifest['plugin_backup']['plugins'] ?? []) as $p) {
                    $subjects[] = is_array($p) ? ($p['name'] ?? $p['slug'] ?? '') : (string) $p;
                }
                break;
            case 'theme_backup':
                foreach (($manifest['theme_backup']['themes'] ?? []) as $t) {
                    $subjects[] = is_array($t) ? ($t['name'] ?? $t['slug'] ?? '') : (string) $t;
                }
                break;
            case 'core_backup':
                $subjects = ($manifest['core_backup']['dirs'] ?? []) ?: ['wp-admin', 'wp-includes'];
                break;
            case 'media_backup':
                // No per-item picker for media_backup (always the whole
                // uploads folder) — nothing to list, unlike the other modes.
                $subjects = ['uploads'];
                break;
        }
        $subjects = array_values(array_filter($subjects));

        ImportHistory::record(
            gmdate('YmdHis'),
            time(),
            $mode,
            [],
            'restored',
            time(),
            __('Files restored — no database changes were made.', 'slnwp-deployguard'),
            $subjects,
            basename((string) ($data['job']['package_path'] ?? ''))
        );
    }

    /**
     * Plugin Backup's own opt-in mirror of the standalone installer's
     * plugins_download phase (TickFilesAction::tickPluginsDownload()) — a
     * package built with "Include Plugin Files" unchecked never had files for
     * its confirmed-fetchable plugins in the ZIP at all, so every completion
     * point below (system-unzip's immediate done, the PHP-ZipArchive
     * fallback's zero-files case, and the normal batch-extraction finish)
     * must route through this instead of straight to 'done' whenever any
     * are pending — otherwise this live restore path would silently finish
     * "successfully" with those plugins simply missing, which is exactly
     * the bug reported: dg-installer.php downloads them correctly because
     * it already has this phase; this in-admin path never did.
     */
    private function nextTickAfterBackupFiles(array $data, string $mode): string
    {
        if ($mode === 'plugin_backup' && !empty($data['manifest']['plugin_backup']['plugins_from_repo'] ?? [])) {
            return 'restore_plugin_repo_download';
        }
        return 'done';
    }

    private function backupPrefixDest(string $mode): array
    {
        switch ($mode) {
            case 'theme_backup': return ['prefix' => 'themes/', 'dest' => get_theme_root()];
            case 'core_backup':  return ['prefix' => 'core/',   'dest' => rtrim(str_replace('\\', '/', ABSPATH), '/')];
            // wp_get_upload_dir() rather than assuming WP_CONTENT_DIR . '/uploads' —
            // matches ExportManager::resolveBackupDirs()'s own media_backup case,
            // so a custom UPLOADS path/legacy upload_path option is honored on
            // restore the same way it was on export.
            case 'media_backup': return ['prefix' => 'uploads/', 'dest' => rtrim(str_replace('\\', '/', wp_get_upload_dir()['basedir']), '/')];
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

            // A backup made before updating DeployGuard itself holds its own
            // folder (ExportManager::resolveBackupDirs()). Never write it here:
            // this restore runs inside DeployGuard's own AJAX ticks, and
            // overwriting its files mid-run risks a later tick loading a half-
            // written copy (same reason as the in-admin Full Restore's skip).
            // The standalone installer restores it normally.
            $kept = array_values(array_filter($selected_slugs, static fn(string $s): bool => !\DeployGuard\Export\PluginDirs::isDeployGuardSlug($s)));
            if (count($kept) !== count($selected_slugs)) {
                $state->update(['skipped_self_plugin' => true]);
                $selected_slugs = $kept;
                if (empty($kept)) {
                    // DeployGuard was the only plugin in the backup: nothing to write.
                    $next = $this->nextTickAfterBackupFiles($data, $mode);
                    $state->update(['next_tick' => $next, 'progress' => 95]);
                    return [
                        'tick'      => 'restore_backup_scan',
                        'done'      => false,
                        'progress'  => 95,
                        'next_tick' => $next,
                        'message'   => 'Files restored',
                    ];
                }
            }
        }

        if ($importer->canUseSystemUnzip()) {
            $unzip_ok = true;
            if (!empty($selected_slugs)) {
                // Extract each selected slug individually so unselected plugins are
                // untouched. Same all-or-nothing shape as tickPluginFilesScanImport()'s
                // equivalent loop — a single slug's extraction failure now falls through
                // to the PHP ZipArchive path below instead of being silently ignored.
                foreach ($selected_slugs as $slug) {
                    $result = $importer->extractAllViaExec($zip_path, $prefix . $slug . '/', $dest . '/' . $slug, $tmp_dir);
                    $this->recordFileProblems($state, $result);
                    if (!$result['success']) {
                        $unzip_ok = false;
                        break;
                    }
                }
            } else {
                $result   = $importer->extractAllViaExec($zip_path, $prefix, $dest, $tmp_dir);
                $this->recordFileProblems($state, $result);
                $unzip_ok = $result['success'];
            }

            if ($unzip_ok) {
                $this->clearUpdateCache($mode);
                $next = $this->nextTickAfterBackupFiles($data, $mode);
                $state->update(['next_tick' => $next, 'progress' => 95]);
                return [
                    'tick'      => 'restore_backup_scan',
                    'done'      => false,
                    'progress'  => 95,
                    'next_tick' => $next,
                    'message'   => 'Files restored',
                ];
            }
            // Fall through to the PHP ZipArchive path below on unzip failure.
        }

        return $this->tickRestoreBackupScanPhpZipFallback($state, $data, $mode, $zip_path, $tmp_dir, $prefix, $dest, $selected_slugs);
    }

    /**
     * PHP ZipArchive fallback for tickRestoreBackupScan() — used when the system
     * unzip binary isn't available, or a system-unzip extraction failed (either the
     * single "extract everything under $prefix" case, or any one slug in the
     * per-slug loop above, same all-or-nothing shape as
     * tickPluginFilesScanImport()'s equivalent fallback). Re-extracting slugs that
     * already succeeded before the failure is harmless — extraction is idempotent.
     */
    private function tickRestoreBackupScanPhpZipFallback(
        ImportState $state,
        array $data,
        string $mode,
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

        $next_when_empty = $this->nextTickAfterBackupFiles($data, $mode);
        $state->update([
            'next_tick'       => $total > 0 ? 'restore_backup_batch' : $next_when_empty,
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
            'next_tick' => $total > 0 ? 'restore_backup_batch' : $next_when_empty,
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
        $this->recordFileProblems($state, $result);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $progress = 20 + (int) (($result['new_offset'] / max($total, 1)) * 75);
        $done     = $result['done'];

        if ($done) {
            $this->clearUpdateCache($mode);
        }

        $next = $done ? $this->nextTickAfterBackupFiles($data, $mode) : 'restore_backup_batch';
        $state->update([
            'files_offset' => $result['new_offset'],
            'progress'     => $progress,
            'next_tick'    => $next,
        ]);

        return [
            'tick'      => 'restore_backup_batch',
            'extracted' => $result['extracted'],
            'done'      => false,
            'progress'  => $progress,
            'next_tick' => $next,
            'message'   => $this->verboseImportLogging($data)
                ? 'Restoring files (' . $result['new_offset'] . '/' . $total . ')'
                : ($done ? "Restored {$total} files" : ''),
        ];
    }

    private function clearUpdateCache(string $mode): void
    {
        if ($mode === 'plugin_backup') { delete_site_transient('update_plugins'); }
        if ($mode === 'theme_backup')  { delete_site_transient('update_themes');  }
    }

    /**
     * Per-mode config for tickRestorePluginRepoDownload(): which manifest key
     * holds this restore's plugins_from_repo list, and what slice of the
     * overall progress bar this phase occupies. Plugin Backup's own restore
     * has nothing left after this but 'done'; Selective Deploy still has
     * theme files/media/swap potentially ahead of it (see progressFor()'s
     * map); Full Restore continues on to its own swap-preview step (see
     * afterFullRestoreFiles()) — a live in-admin mirror of the standalone
     * installer's TickFilesAction::tickPluginsDownload() phase for a Full
     * Backup restore, which Full Restore never had until now.
     *
     * @return array{manifest_key: string, progress_base: int, progress_span: int}
     */
    private function pluginRepoDownloadConfig(string $mode): array
    {
        switch ($mode) {
            case 'selective':
                return ['manifest_key' => 'content', 'progress_base' => 77, 'progress_span' => 2];
            case 'full_restore':
                return ['manifest_key' => 'full_backup', 'progress_base' => 88, 'progress_span' => 7];
            default:
                return ['manifest_key' => 'plugin_backup', 'progress_base' => 90, 'progress_span' => 8];
        }
    }

    /**
     * Shared by Plugin Backup, Selective/Tracking Deploy, and Full Restore's
     * own live in-admin restore paths — one plugin per tick via WordPress's
     * own Plugin_Upgrader (the same mechanism ReinstallAjax.php already uses
     * successfully for its repair-in-place feature), rather than the
     * standalone installer's raw-cURL + manual ZIP extraction (unnecessary
     * here since WordPress is already loaded). If the pinned/backed-up
     * version's own install fails, re-queries plugins_api() for whatever
     * version WordPress.org currently serves and installs THAT instead
     * (PluginVersionResolver's 'latest' mode), with a clear warning — same
     * fallback logic the installer applies, just reached through
     * plugins_api() instead of a raw JSON call since WordPress is available
     * here. Only falls through to "not restored" if that also fails.
     */
    private function tickRestorePluginRepoDownload(ImportState $state, array $data, string $mode = 'plugin_backup'): array
    {
        ['manifest_key' => $manifest_key, 'progress_base' => $progress_base, 'progress_span' => $progress_span]
            = $this->pluginRepoDownloadConfig($mode);
        $plugins_from_repo = $data['manifest'][$manifest_key]['plugins_from_repo'] ?? [];
        $slugs = array_keys($plugins_from_repo);
        $total = count($slugs);
        $index = (int) ($data['plugins_download_index'] ?? 0);
        $warnings = $data['plugin_download_warnings'] ?? [];

        if ($index >= $total) {
            switch ($mode) {
                case 'selective':
                    $next = $this->selectiveNextTick(
                        'plugin_files_batch_import',
                        $data['has_media'] ?? false,
                        $data['has_plugin_files'] ?? false,
                        $data['has_theme_files'] ?? false
                    );
                    $progress = $this->progressFor($next);
                    break;
                case 'full_restore':
                    $next     = 'swap';
                    $progress = $progress_base + $progress_span;
                    break;
                default:
                    $next     = 'done';
                    $progress = 98;
            }
            $state->update(['next_tick' => $next, 'progress' => $progress]);
            $msg = 'Plugin files downloaded.' . (!empty($warnings) ? ' ' . count($warnings) . ' warning(s) — see the log.' : '');
            return ['tick' => 'restore_plugin_repo_download', 'done' => false, 'progress' => $progress, 'next_tick' => $next, 'message' => $msg];
        }

        $slug  = $slugs[$index];
        $entry = $plugins_from_repo[$slug];
        $name  = (string) ($entry['name'] ?? $slug);

        // Split into an announce tick (this one — returns immediately, no
        // work done yet) and a work tick (the next poll, which actually
        // blocks on the download) so the log genuinely shows "Downloading
        // X" BEFORE the slow part happens, not just "Downloaded X" once the
        // whole thing is already over — Plugin_Upgrader::install() below is
        // a single blocking call with no progress callback of its own, so
        // there's no other point during the download itself a message could
        // come from.
        if ((int) ($data['plugins_download_announced'] ?? -1) !== $index) {
            $progress = $progress_base + (int) round($index / max($total, 1) * $progress_span);
            $state->update([
                'plugins_download_announced' => $index,
                'progress'                   => min($progress, $progress_base + $progress_span),
                'next_tick'                  => 'restore_plugin_repo_download',
            ]);
            return [
                'tick'      => 'restore_plugin_repo_download',
                'done'      => false,
                'progress'  => min($progress, $progress_base + $progress_span),
                'next_tick' => 'restore_plugin_repo_download',
                'message'   => "Downloading \"{$name}\" from WordPress.org… (" . ($index + 1) . "/{$total})",
            ];
        }

        if (!function_exists('plugins_api')) {
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        }
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader-skin.php';
        require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';

        // Reported per-plugin below (not just a bare index count) — each of
        // these Plugin_Upgrader::install() calls is a real, potentially
        // slow, blocking download, and this tick's response is the only
        // point the browser learns anything happened, since the whole
        // download already finished by the time this method returns.
        $item_message = '';

        $installed = false;
        // Only a real WordPress.org download URL is installed straight from
        // the manifest; anything else falls through to the plugins_api()
        // lookup by slug below, which gets its URL from WordPress.org itself.
        if (class_exists('\WP_Ajax_Upgrader_Skin') && class_exists('\Plugin_Upgrader') && !empty($entry['download_url'])
            && \DeployGuard\Export\PluginVersionResolver::isWordPressOrgDownloadUrl((string) $entry['download_url'])) {
            $skin     = new \WP_Ajax_Upgrader_Skin();
            $upgrader = new \Plugin_Upgrader($skin);
            $result   = $upgrader->install((string) $entry['download_url'], ['overwrite_package' => true]);
            $installed = !is_wp_error($result) && $result !== false && $result !== null;
        }

        if ($installed) {
            $item_message = "Downloaded \"{$name}\" from WordPress.org.";
        } else {
            $info   = plugins_api('plugin_information', ['slug' => $slug, 'fields' => \DeployGuard\Export\PluginVersionResolver::trimmedFields()]);
            $latest = \DeployGuard\Export\PluginVersionResolver::resolveDownloadUrl($info, (string) ($entry['version'] ?? ''), 'latest');
            $fallback_installed = false;

            if (!empty($latest['download_url']) && class_exists('\WP_Ajax_Upgrader_Skin') && class_exists('\Plugin_Upgrader')
                && \DeployGuard\Export\PluginVersionResolver::isWordPressOrgDownloadUrl((string) $latest['download_url'])) {
                $skin2     = new \WP_Ajax_Upgrader_Skin();
                $upgrader2 = new \Plugin_Upgrader($skin2);
                $result2   = $upgrader2->install($latest['download_url'], ['overwrite_package' => true]);
                $fallback_installed = !is_wp_error($result2) && $result2 !== false && $result2 !== null;
            }

            if ($fallback_installed) {
                $item_message = "Downloaded \"{$name}\" (current version — its exact backed-up version is no longer on WordPress.org).";
                $warnings[] = sprintf(
                    'Plugin "%s" version %s is no longer available on WordPress.org — installed the current version (%s) instead. Verify it still works as expected.',
                    $name,
                    $entry['version'] ?? '?',
                    $latest['version'] ?? 'latest'
                );
            } else {
                $item_message = "Could not download \"{$name}\" from WordPress.org — skipped.";
                $warnings[] = sprintf(
                    'Could not download "%s" from WordPress.org — it was not included in this backup and was not restored. Reinstall it manually if needed.',
                    $name
                );
            }
        }

        $index++;
        $progress = $progress_base + (int) round($index / max($total, 1) * $progress_span);
        $state->update([
            'plugins_download_index'   => $index,
            'plugin_download_warnings' => $warnings,
            'progress'                 => min($progress, $progress_base + $progress_span),
            'next_tick'                => 'restore_plugin_repo_download',
        ]);

        return [
            'tick'      => 'restore_plugin_repo_download',
            'done'      => false,
            'progress'  => min($progress, $progress_base + $progress_span),
            'next_tick' => 'restore_plugin_repo_download',
            'message'   => "{$item_message} ({$index}/{$total})",
        ];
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
        $this->recordFileProblems($state, $result);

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
            'message'   => $this->verboseImportLogging($data)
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
            case 'restore_plugin_repo_download':
                return $this->tickRestorePluginRepoDownload($state, $data, 'full_restore');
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

        // Same fix as tickSql()'s selective-import path — see SqlImporter::remapTablePrefix().
        $source_prefix = $data['manifest']['source']['db_prefix'] ?? '';
        $result = $importer->importFile($sql_file, $short, $byte_offset, true, false, $source_prefix);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }
        $this->recordRowProblems($state, $short, $result);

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
        if ($this->verboseImportLogging($data)) {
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
        // Full Backup always includes DeployGuard's own plugin folder (like
        // any other plugin), and the standalone installer restores it fine —
        // but THIS is the live, in-admin restore path, running inside
        // DeployGuard's own actively-executing AJAX tick loop. Overwriting
        // its own files mid-request risks a later tick loading a half-
        // written copy of itself, the same reason PluginDirs::all() already
        // self-excludes everywhere else a plugin gets selected/replaced.
        // Skip it here unconditionally rather than write it and hope nothing
        // reloads it before the request ends.
        $exclude = ['plugins/' . \DeployGuard\Export\PluginDirs::selfSlug() . '/'];
        $total    = $importer->listFiles($zip_path, $files_dir . 'wp-content/', $list_file, $exclude);
        $next     = $total > 0 ? 'restore_files_batch' : $this->afterFullRestoreFiles($data);

        $state->update([
            'next_tick'       => $next,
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
            'next_tick' => $next,
            'message'   => "Found {$total} files to restore",
        ];
    }

    /**
     * Every exit point of Full Restore's files phase (no wp-content files at
     * all, or the batch loop finishing) must route through
     * 'restore_plugin_repo_download' first whenever this Full Backup left
     * any confirmed-WordPress.org-fetchable plugins out of the ZIP
     * (manifest.full_backup.plugins_from_repo) — mirrors
     * afterSelectivePluginFiles()'s identical reasoning for Selective/
     * Tracking Deploy. Without this, a Full Backup built with "Include
     * Plugin Files" unchecked and restored through the live Import Wizard
     * (as opposed to the standalone installer, which already has this via
     * TickFilesAction::tickPluginsDownload()) finished with those plugins
     * silently missing from disk while the restored active_plugins option
     * still listed them as active.
     */
    private function afterFullRestoreFiles(array $data): string
    {
        if (!empty($data['manifest']['full_backup']['plugins_from_repo'])) {
            return 'restore_plugin_repo_download';
        }
        return 'swap';
    }

    private function tickRestoreFilesBatch(ImportState $state, array $data, ImportJob $job): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $list_file = $data['files_list_file']     ?? '';
        $offset    = (int) ($data['files_offset'] ?? 0);
        $total     = (int) ($data['files_total']  ?? 0);

        $importer = new FileImporter();
        $result   = $importer->extractBatch($zip_path, $list_file, $offset, WP_CONTENT_DIR);
        $this->recordFileProblems($state, $result);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $progress = 62 + (int) (($result['new_offset'] / max($total, 1)) * 26);
        $state->update([
            'files_offset' => $result['new_offset'],
            'progress'     => $progress,
            'next_tick'    => $result['done'] ? $this->afterFullRestoreFiles($data) : 'restore_files_batch',
        ]);

        $current = $state->get();
        return [
            'tick'      => 'restore_files_batch',
            'extracted' => $result['extracted'],
            'done'      => false,
            'progress'  => $current['progress'] ?? 0,
            'next_tick' => $current['next_tick'] ?? 'restore_files_batch',
            'message'   => $this->verboseImportLogging($data)
                ? 'Restoring files (' . $result['new_offset'] . '/' . $total . ')'
                : ($result['done'] ? "Restored {$total} files" : ''),
        ];
    }

    private function tickRestoreSwapPreview(ImportState $state, array $data): array
    {
        $short_tables = $data['short_tables'] ?? [];
        $package_path = $data['job']['package_path'] ?? '';
        $manifest     = $data['manifest'] ?? [];

        $plugin_names = $manifest['full_backup']['plugin_names'] ?? [];

        // Waiting on Confirm, visitors stay on the maintenance page: the
        // restored wp-content (new plugin/theme code) is already live while
        // the old database still is, a mix plugins may not survive (user
        // decision 2026-12-02). The lock set by this tick is renewed by the
        // open wizard (ImportAjax::ajax_keepalive()); with the tab closed it
        // lifts on its own after MaintenanceMode::MAX_AGE.
        return [
            'tick'                    => 'preview',
            'site_blocked'            => MaintenanceMode::isBlockingActive(),
            'preview_mode'            => 'full_restore',
            'table_count'             => count(array_unique(array_values($short_tables))),
            'package_size'            => $package_path ? (int) @filesize($package_path) : 0,
            'active_plugins'          => $this->activePluginsForFullRestoreChecklist($data),
            // Mirrors the standalone installer's identical upsell: a free-tier
            // package never populates full_backup.plugin_names, so the wizard
            // shows a "Pro feature" note instead of silently omitting the
            // checklist section (see activePluginsForFullRestoreChecklist()).
            'plugin_checklist_locked' => empty($manifest['is_pro']) && !empty($plugin_names),
            'done'                    => false,
            'progress'                => 90,
        ];
    }

    /**
     * Lets the Full Restore preview screen offer a "disable after restore"
     * checklist, mirroring the standalone installer's identical Preflight-step
     * feature (resources/installer/src/Manifest.php::readActivePluginsFromBackup()) —
     * but this runs inside a fully booted WordPress, after every table has
     * already been staged into dgrd_tmp_* tables (see tickRestoreTable()),
     * so unlike the installer (which has to tokenize raw SQL text before
     * WordPress even exists) this can just read the already-correctly-
     * unserialized value straight out of the tmp options table.
     *
     * Pro-gated: manifest.full_backup.plugin_names (slug => display Name) is
     * only populated by a Pro-tier export (see ManifestBuilder::build()), and
     * is the authoritative record of which plugin folders this specific
     * package actually contains — active_plugins alone just reflects the
     * source DB's state, not what got bundled, so each candidate is only kept
     * if its slug also appears in plugin_names.
     *
     * @return array<int,array{file:string,name:string}>
     */
    private function activePluginsForFullRestoreChecklist(array $data): array
    {
        global $wpdb;

        $manifest = $data['manifest'] ?? [];
        if (($manifest['mode'] ?? '') !== 'full_backup' || empty($manifest['is_pro'])) {
            return [];
        }

        $plugin_names = $manifest['full_backup']['plugin_names'] ?? [];
        if (empty($plugin_names)) {
            return [];
        }

        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'options';
        $raw = $wpdb->get_var($wpdb->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
            $tmp_table,
            'active_plugins'
        ));
        if ($raw === null) {
            return [];
        }

        $plugins = @unserialize((string) $raw);
        if (!is_array($plugins)) {
            return [];
        }

        $result = [];
        foreach ($plugins as $p) {
            if (!is_string($p) || !preg_match(self::PLUGIN_FILE_PATTERN, $p)) {
                continue;
            }
            $slug = strpos($p, '/') !== false ? strtok($p, '/') : basename($p, '.php');
            if ($slug !== '' && $slug !== false && isset($plugin_names[$slug])) {
                $result[] = ['file' => $p, 'name' => $plugin_names[$slug]];
            }
        }

        return $result;
    }

    // =========================================================================
    // Selective ticks
    // =========================================================================

    private function tickSelective(ImportState $state, array $data, ImportJob $job, string $tick): array
    {
        $url_replacer      = new UrlReplacer(
            $job->source_url,
            $job->destination_url,
            (string) ($data['manifest']['source']['uploads_url'] ?? ''),
            (string) (wp_get_upload_dir()['baseurl'] ?? '')
        );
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
            // Coalesce consecutive small/empty sql_* tables into this same request
            // instead of one dedicated AJAX round-trip per table — a real small
            // selective package (e.g. Pages + Settings, no menus) otherwise pays for
            // a full round-trip (client-side poll delay + WordPress bootstrap) for
            // terms/term_taxonomy/term_relationships/termmeta even when those files
            // total a few KB or are entirely empty. Bounded by the same per-tick byte
            // budget SqlImporter already uses for a single large file, so this can
            // never do meaningfully more work per request than one big file already
            // could; options.sql's own row/complexity caps (see SqlImporter) still
            // apply unchanged once coalescing reaches it.
            $bytes_budget = SqlImporter::CHUNK_BYTES;
            $bytes_used   = 0;
            $current_tick = $tick;

            while (true) {
                $result = $this->tickSql($state, $data, $importer, $current_tick, $sql_map[$current_tick]);

                if (!empty($result['error'])) {
                    return $result;
                }

                // 'done_tick' means this table's own file finished this call; 'skipped'
                // means the file was missing/empty and already advanced — either way
                // this table is fully handled and it's safe to consider the next one.
                // Anything else means this table still needs another tick of its own.
                $table_finished = !empty($result['done_tick']) || !empty($result['skipped']);
                if (!$table_finished) {
                    return $result;
                }

                $next = $result['next_tick'] ?? null;
                if ($next === null || !isset($sql_map[$next])) {
                    return $result;
                }

                // tickSql() persisted its accumulated remaps/offsets via $state->update()
                // — refresh $data so the next table's tickSql() call sees this request's
                // own updates rather than the stale snapshot this request started with.
                $data = $state->get();

                $next_file   = $this->tmpDir($state->id()) . '/' . $sql_map[$next] . '.sql';
                $bytes_used += file_exists($next_file) ? (int) @filesize($next_file) : 0;
                if ($bytes_used > $bytes_budget) {
                    return $result;
                }

                $current_tick = $next;
            }
        }

        // Pro option "Back up the plugins and themes this import replaces":
        // runs before the first plugin/theme file is written (whichever file
        // stage comes first), one item per tick, then lets that stage start.
        if (($tick === 'plugin_files_scan_import' || $tick === 'theme_files_scan_import')
            && !empty($data['job']['backup_replaced_files']) && empty($data['pre_import_backup_done'])) {
            return $this->tickPreImportBackup($state, $data, $tick);
        }

        if ($tick === 'plugin_files_scan_import') {
            return $this->tickPluginFilesScanImport($state, $data);
        }

        if ($tick === 'plugin_files_batch_import') {
            return $this->tickPluginFilesBatchImport($state, $data);
        }

        if ($tick === 'restore_plugin_repo_download') {
            return $this->tickRestorePluginRepoDownload($state, $data, 'selective');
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

            // termmeta.sql is missing whenever there's no real term-meta content at all —
            // the common case, since most sites have none — but nav menu items still need
            // their _menu_item_object_id remapped whenever id_remap/term_id_remap exist.
            // The "done" branch below only runs when this table's own file DID exist, so
            // this early-return path must also fire it, or this fix would silently never
            // apply on the majority of real imports.
            if ($table === 'termmeta') {
                $flat_term_id_remap = [];
                foreach ($data['term_id_remap'] ?? [] as $per_taxonomy_map) {
                    $flat_term_id_remap += $per_taxonomy_map;
                }
                $this->remapMenuItemObjectReferences($state->id(), $data['id_remap'] ?? [], $flat_term_id_remap);
            }

            $next = $this->selectiveNextTick($tick, $has_media, $has_plugin_files, $has_theme_files);
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => $tick, 'skipped' => true, 'done' => false, 'next_tick' => $next, 'progress' => $this->progressFor($next)];
        }

        $offsets      = $data['offsets'] ?? [];
        $byte_offset  = (int) ($offsets[$table] ?? 0);
        $direct_upsert = ($table === 'options');
        // The exported .sql file's INSERT statements carry the SOURCE site's own table
        // prefix, not the destination's — see SqlImporter::remapTablePrefix()'s docblock.
        // '' falls back to "same as destination" (a no-op remap) for a manifest missing
        // this field, matching prior behavior.
        $source_prefix = $data['manifest']['source']['db_prefix'] ?? '';

        // Snapshot current option values before the first options tick so rollback can restore them.
        if ($direct_upsert && $byte_offset === 0) {
            // Recorded even when there is nothing to snapshot: the same tick
            // can still write Customizer CSS, which has its own snapshot.
            update_option(self::OPTS_OWNER_OPTION, $state->id(), false);
            $this->snapshotOptions($data['manifest']['options_keys'] ?? [], (string) $source_prefix);
        }

        $result = $importer->importFile($sql_file, $table, $byte_offset, false, $direct_upsert, $source_prefix);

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

            // Accumulate ambiguous ID-collision rows (a source ID occupied by unrelated-
            // by-slug destination content — the "renamed copy" case) across every posts
            // tick, for the Preview screen's per-row "create new / update in place"
            // decision (see buildSelectivePreview()/applyAmbiguousMatchDecisions()). A
            // plain list, not keyed — order doesn't matter for correctness here, only for
            // id_remap's integer-key preservation above.
            //
            // Filtered on 'decidable', not the broader 'id_collision' — every id_collision
            // row still gets its fresh-ID reassignment regardless (that's
            // ConflictResolver::overwriteBySlug()'s job, unaffected by this filter), but
            // ConflictResolver::NON_DECIDABLE_POST_TYPES (nav_menu_item/wp_navigation/
            // revision, on either side of the collision) is never worth putting in front of
            // the user — reported live: a Navigation Menus-only import presented ~12 real
            // menu items as if they were page-vs-page decisions, one radio away from
            // silently overwriting unrelated WordPress revision rows on a live production
            // site. See NON_DECIDABLE_POST_TYPES's own docblock for the full incident.
            $ambiguous = array_values(array_filter(
                $importer->getNewPosts(),
                fn(array $p): bool => !empty($p['decidable'])
            ));
            if (!empty($ambiguous)) {
                $state_patch['ambiguous_matches'] = array_merge($data['ambiguous_matches'] ?? [], $ambiguous);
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

            // Accumulate ambiguous term-ID-collision rows across every terms tick, for
            // the Preview screen's per-term "Update / Replace" decision — the term
            // side of $ambiguous_matches above. See mergeNewTerms()'s docblock for why
            // this needs a deeper merge than mergeTaxonomyMap() (a term_taxonomy_id
            // collision recorded later, in the term_taxonomy tick below, must combine
            // into the SAME entry a term_id collision already created here, not
            // overwrite it).
            $partial_new_terms = $importer->getNewTerms();
            if (!empty($partial_new_terms)) {
                $state_patch['term_collisions'] = $this->mergeNewTerms($data['term_collisions'] ?? [], $partial_new_terms);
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

            // Same accumulation as the terms tick above — a term_taxonomy_id collision
            // recorded here merges into the same per-term entry a term_id collision
            // may have already created during the terms tick (terms.sql always runs
            // to completion before term_taxonomy.sql begins, so that entry — if any —
            // already exists in $data['term_collisions'] by the time this runs).
            $partial_new_terms = $importer->getNewTerms();
            if (!empty($partial_new_terms)) {
                $state_patch['term_collisions'] = $this->mergeNewTerms($data['term_collisions'] ?? [], $partial_new_terms);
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

            // Nav menu item link targets (_menu_item_object_id): needs BOTH $id_remap (from
            // posts) and this same flattened term map — the first point in the tick sequence
            // both are guaranteed fully populated, since terms/term_taxonomy/termmeta all run
            // after postmeta. See remapMenuItemObjectReferences()'s own docblock.
            $this->remapMenuItemObjectReferences($state->id(), $data['id_remap'] ?? [], $flat_term_id_remap);
        }

        if ($result['done']) {
            $next = $this->selectiveNextTick($tick, $has_media, $has_plugin_files, $has_theme_files);
            $state->update(array_merge($state_patch, [
                'next_tick'        => $next,
                'progress'         => $this->progressFor($next),
                'progress_message' => '',
                'offsets'          => array_merge($offsets, [$table => 0]),
            ]));
        } else {
            // Some sql_* files (options.sql especially — confirmed live: a real
            // Theme & Plugin Settings export took ~174 ticks) can take far more than
            // one tick to finish. Without this, progress sat at a single flat value
            // (e.g. 72 for the whole options step) with no message the entire time —
            // indistinguishable from a genuine hang in the browser, even though the
            // import was working correctly the whole time. Interpolate within this
            // tick's [base, next-step's base) range using how far through the file
            // byte-offset-wise we are, and surface a matching log message so both
            // the progress bar and the log visibly move every tick.
            $base_progress = $this->progressFor($tick);
            $next_progress = $this->progressFor(
                $this->selectiveNextTick($tick, $has_media, $has_plugin_files, $has_theme_files)
            );
            $file_size = @filesize($sql_file) ?: 0;
            $fraction  = $file_size > 0 ? min(1.0, $result['new_offset'] / $file_size) : 0.0;
            $progress  = $base_progress + (int) round(($next_progress - $base_progress) * $fraction);

            // The progress BAR moves every tick regardless (below), but the LOG only
            // gets a new line when the rounded percentage actually changes — a file
            // needing ~174 ticks would otherwise flood the log with near-duplicate
            // "42%... 42%... 43%..." lines instead of a handful of real updates.
            $percent       = (int) round($fraction * 100);
            $last_reported = $data['progress_pct_reported'] ?? [];
            $message       = '';
            if (($last_reported[$table] ?? -1) !== $percent) {
                $message               = sprintf('Importing %s… %d%%', $this->tableLabel($table), $percent);
                $last_reported[$table] = $percent;
            }

            $state->update(array_merge($state_patch, [
                'offsets'               => array_merge($offsets, [$table => $result['new_offset']]),
                'progress'              => $progress,
                'progress_message'      => $message,
                'progress_pct_reported' => $last_reported,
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

        if (!empty($current['progress_message'])) {
            $response['message'] = $current['progress_message'];
        }

        // Per-row problems are added up in state and shown on the finished
        // screen (rowProblemWarnings()). They used to be forwarded here as
        // upsert_* fields that no script ever read, so they were invisible.
        $this->recordRowProblems($state, $table, $result);

        if ($table === 'posts') {
            $response['new_posts'] = $importer->getNewPosts();
        }
        return $response;
    }

    /**
     * Every exit point of the plugin-files phase (empty selection, system-unzip
     * fast path, PHP-fallback with nothing to batch, PHP-fallback batch done)
     * must route through 'restore_plugin_repo_download' first whenever this
     * package left any confirmed-WordPress.org-fetchable plugins out of the
     * ZIP (manifest.content.plugins_from_repo — see ExportManager::init()'s
     * Selective Deploy mirror of plugin_backup's own "Include Plugin Files"
     * flag) — those were never real files in the package to begin with. The
     * Import Wizard's restore picker now lists these alongside bundled plugin
     * files and narrows manifest.content.plugins_from_repo to whatever's still
     * checked (renderPluginFileRestorePicker()/the Step 3 submit handler in
     * import-wizard.js), same as plugin_backup's own restore already does —
     * so only the checked subset is read here; an unchecked repo plugin is
     * simply absent from the map this method reads, not downloaded at all.
     * $current is passed straight through to selectiveNextTick() unchanged
     * so the no-repo-download case behaves exactly as it did before this
     * existed.
     */
    private function afterSelectivePluginFiles(array $data, string $current): string
    {
        if (!empty($data['manifest']['content']['plugins_from_repo'])) {
            return 'restore_plugin_repo_download';
        }
        return $this->selectiveNextTick(
            $current,
            $data['has_media'] ?? false,
            $data['has_plugin_files'] ?? false,
            $data['has_theme_files'] ?? false
        );
    }

    private function pluginFileRestoreKind(): FileRestoreKind
    {
        return new FileRestoreKind(
            label: 'plugin',
            manifestSlugsKey: 'plugin_slugs',
            zipPrefix: 'plugins/',
            destDir: static fn(): string => WP_PLUGIN_DIR,
            transientToDelete: 'update_plugins',
            offsetStateKey: 'plugin_files_offset',
            listFileName: 'plugin_files_import_list.json',
            scanTick: 'plugin_files_scan_import',
            batchTick: 'plugin_files_batch_import',
            batchProgress: 77,
            nextTickResolver: fn(array $data, string $current): string => $this->afterSelectivePluginFiles($data, $current)
        );
    }

    private function themeFileRestoreKind(): FileRestoreKind
    {
        return new FileRestoreKind(
            label: 'theme',
            manifestSlugsKey: 'theme_slugs',
            zipPrefix: 'themes/',
            destDir: static fn(): string => get_theme_root(),
            transientToDelete: 'update_themes',
            offsetStateKey: 'theme_files_offset',
            listFileName: 'theme_files_import_list.json',
            scanTick: 'theme_files_scan_import',
            batchTick: 'theme_files_batch_import',
            batchProgress: 81,
            nextTickResolver: fn(array $data, string $current): string => $this->selectiveNextTick(
                $current,
                $data['has_media'] ?? false,
                $data['has_plugin_files'] ?? false,
                $data['has_theme_files'] ?? false
            )
        );
    }

    private function tickPluginFilesScanImport(ImportState $state, array $data): array
    {
        return $this->tickFilesScanImport($state, $data, $this->pluginFileRestoreKind());
    }

    private function tickPluginFilesBatchImport(ImportState $state, array $data): array
    {
        return $this->tickFilesBatchImport($state, $data, $this->pluginFileRestoreKind());
    }

    private function tickThemeFilesScanImport(ImportState $state, array $data): array
    {
        return $this->tickFilesScanImport($state, $data, $this->themeFileRestoreKind());
    }

    private function tickThemeFilesBatchImport(ImportState $state, array $data): array
    {
        return $this->tickFilesBatchImport($state, $data, $this->themeFileRestoreKind());
    }

    /**
     * Shared "scan" phase for both plugin-files and theme-files selective
     * restore — was two near-identical, independently-maintained copies of
     * this exact logic (differing only in the strings/callbacks FileRestoreKind
     * now carries). See that class's own docblock for why media's restore
     * isn't unified onto this too.
     */
    private function tickFilesScanImport(ImportState $state, array $data, FileRestoreKind $kind): array
    {
        $zip_path = $data['job']['package_path'] ?? '';
        $tmp_dir  = $this->tmpDir($state->id());
        $importer = new FileImporter();
        $dest_dir = ($kind->destDir)();

        // Scoped to whatever's still checked in the Import Wizard's restore picker
        // (import-wizard.js's filteredManifest logic) — this tick only ever runs when
        // has_plugin_files/has_theme_files was true (see selectiveNextTick()), so an
        // empty list here unambiguously means everything was unchecked, not "no
        // filter, restore all."
        $selected_slugs = $this->sanitizeSlugs($data['manifest']['content'][$kind->manifestSlugsKey] ?? []);

        if (empty($selected_slugs)) {
            $next = ($kind->nextTickResolver)($data, $kind->scanTick);
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => $kind->scanTick, 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next,
                    'message' => "No {$kind->label} files selected to restore"];
        }

        if ($importer->canUseSystemUnzip()) {
            $all_ok = true;
            $count  = 0;
            foreach ($selected_slugs as $slug) {
                $result = $importer->extractAllViaExec($zip_path, $kind->zipPrefix . $slug . '/', $dest_dir . '/' . $slug, $tmp_dir);
                $this->recordFileProblems($state, $result);
                if (!$result['success']) {
                    $all_ok = false;
                    break;
                }
                $count += $result['count'] ?? 0;
            }
            if ($all_ok) {
                if ($kind->transientToDelete !== null) {
                    delete_site_transient($kind->transientToDelete);
                }
                $next = ($kind->nextTickResolver)($data, $kind->batchTick);
                $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
                return ['tick' => $kind->scanTick, 'done' => false,
                        'progress' => $this->progressFor($next), 'next_tick' => $next,
                        'message' => "Restored {$count} {$kind->label} files"];
            }
            // Fall through to the PHP path on system-unzip failure.
        }

        $list_file = $tmp_dir . '/' . $kind->listFileName;
        $importer->listFiles($zip_path, $kind->zipPrefix, $list_file);

        // Filter the file list to selected slugs only (first path segment of rel path) —
        // same approach as tickRestoreBackupScan()'s PHP ZipArchive fallback.
        $entries = json_decode(file_get_contents($list_file), true) ?: [];
        $entries = array_values(array_filter($entries, function (array $e) use ($selected_slugs): bool {
            $slug = strtok((string) ($e[1] ?? ''), '/');
            return in_array($slug, $selected_slugs, true);
        }));
        file_put_contents($list_file, json_encode($entries));
        $total = count($entries);

        $next = $total > 0 ? $kind->batchTick : ($kind->nextTickResolver)($data, $kind->scanTick);
        $state->update(['next_tick' => $next, $kind->offsetStateKey => 0, 'progress' => $this->progressFor($next)]);
        return ['tick' => $kind->scanTick, 'files' => $total, 'done' => false,
                'progress' => $this->progressFor($next), 'next_tick' => $next, 'message' => "Found {$total} {$kind->label} files…"];
    }

    /**
     * Shared "batch extract" phase for both plugin-files and theme-files
     * selective restore — see tickFilesScanImport()'s own docblock.
     */
    private function tickFilesBatchImport(ImportState $state, array $data, FileRestoreKind $kind): array
    {
        $zip_path  = $data['job']['package_path'] ?? '';
        $tmp_dir   = $this->tmpDir($state->id());
        $list_file = $tmp_dir . '/' . $kind->listFileName;
        $offset    = (int) ($data[$kind->offsetStateKey] ?? 0);
        $dest_dir  = ($kind->destDir)();

        $importer = new FileImporter();
        // Relative paths have their zip prefix already stripped (e.g.
        // "woocommerce/woocommerce.php" for plugins), so extracting into
        // $dest_dir reconstructs the plugin/theme's own layout.
        $result = $importer->extractBatch($zip_path, $list_file, $offset, $dest_dir);
        $this->recordFileProblems($state, $result);

        if (!empty($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        if ($result['done']) {
            if ($kind->transientToDelete !== null) {
                delete_site_transient($kind->transientToDelete);
            }
            $next = ($kind->nextTickResolver)($data, $kind->batchTick);
            $state->update(['next_tick' => $next, 'progress' => $this->progressFor($next)]);
            return ['tick' => $kind->batchTick, 'extracted' => $result['extracted'], 'done' => false,
                    'progress' => $this->progressFor($next), 'next_tick' => $next,
                    'message' => ucfirst($kind->label) . ' files extracted'];
        }

        $state->update([$kind->offsetStateKey => $result['new_offset'], 'progress' => $kind->batchProgress]);
        return ['tick' => $kind->batchTick, 'extracted' => $result['extracted'], 'done' => false,
                'progress' => $kind->batchProgress, 'next_tick' => $kind->batchTick,
                'message' => $this->verboseImportLogging($data)
                    ? "Extracting {$kind->label} files ({$result['new_offset']}/{$result['total']})…"
                    : ''];
    }

    private function tickMediaScanImport(ImportState $state, array $data): array
    {
        $zip_path = $data['job']['package_path'] ?? '';
        $tmp_dir  = $this->tmpDir($state->id());
        $importer = new FileImporter();

        if ($importer->canUseSystemUnzip()) {
            // The site's real uploads folder (custom UPLOADS path or upload_path
            // option), as the export and Media Backup restore use (audit P5-L1).
            $result = $importer->extractAllViaExec($zip_path, 'files/wp-content/uploads/', $this->backupPrefixDest('media_backup')['dest'], $tmp_dir);
            $this->recordFileProblems($state, $result);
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
        // Extract into the real uploads folder, so the final path is <uploads>/2024/01/image.jpg.
        $result   = $importer->extractBatch($zip_path, $list_file, $offset, $this->backupPrefixDest('media_backup')['dest']);
        $this->recordFileProblems($state, $result);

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
                'message' => $this->verboseImportLogging($data)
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
            // "Nothing to review" (no tmp-table content) is NOT the same as "nothing
            // changed" — a Theme & Plugin Settings import writes directly to wp_options
            // via direct_upsert, bypassing tmp tables/this preview entirely, so a
            // settings-only import always lands here despite having made real changes.
            // snapshotOptions() (called before the first options tick, well before this
            // point) already recorded a working rollback point for exactly this case.
            // Must read this BEFORE calling swap() below: swap() -> TableSwapper::upsert()
            // starts with commitBackup('superseded'), which unconditionally clears this
            // same option as a side effect whenever ANY prior import's backup is still
            // unresolved — even this run's own snapshot, since the option isn't scoped
            // to a specific import. Reading it first means this flag always reflects
            // what THIS run actually did, regardless of that unrelated cleanup.
            $options_changed = is_array(get_option('deployguard_opts_pre_import', null));

            $result = $this->swap($state->id());
            if (!empty($result['error'])) {
                return $result;
            }
            return array_merge($result, [
                'tick'            => 'swap',
                'preview_mode'    => 'selective',
                'preview'         => [],
                'auto_applied'    => true,
                'options_changed' => $options_changed,
            ]);
        }

        // Flatten term_collisions ([taxonomy][source_term_id] => diagnostic, needed
        // in that nested shape so mergeNewTerms() can combine a term_id collision and
        // an independent term_taxonomy_id collision into one entry across ticks) into
        // a plain list for the client — each entry already self-describes its
        // taxonomy/source_term_id, matching how ambiguous_matches is a flat list too.
        $ambiguous_term_matches = [];
        foreach ($data['term_collisions'] ?? [] as $entries) {
            foreach ($entries as $entry) {
                $ambiguous_term_matches[] = $entry;
            }
        }

        // Settings > General > "Apply Selective imports without the Preview
        // step" (off by default, 2026-12-02, user decision): with nothing for
        // the user to decide, apply now instead of waiting on Confirm. Rollback
        // covers everything Confirm would apply. ID-collision choices always
        // stop here.
        $general = (array) get_option('deployguard_general', []);
        if (!empty($general['import_auto_apply']) && empty($data['ambiguous_matches']) && empty($ambiguous_term_matches)) {
            $options_changed = is_array(get_option('deployguard_opts_pre_import', null));
            $result = $this->swap($state->id());
            if (!empty($result['error'])) {
                return $result;
            }
            return array_merge($result, [
                'tick'            => 'swap',
                'preview_mode'    => 'selective',
                'preview'         => $preview,
                'auto_applied'    => true,
                'content_applied' => true,
                'options_changed' => $options_changed,
            ]);
        }

        // Waiting for the user's choices: nothing is written to live until
        // Confirm (swap() locks the site again for that moment), so visitors
        // aren't held at the maintenance page meanwhile.
        MaintenanceMode::endRestore();

        return [
            'tick'              => 'preview',
            'site_blocked'      => MaintenanceMode::isBlockingActive(),
            'preview_mode'      => 'selective',
            'preview'           => $preview,
            // Rows where a source post's ID collided with unrelated-by-slug destination
            // content (typically: an existing page was copied and reworked into a new
            // page under a new slug, keeping the original ID) — surfaced so the user can
            // choose, per row, whether this is really a rename (update the existing page
            // in place) or genuinely new content (create as a separate page, the default
            // if nothing is chosen). See applyAmbiguousMatchDecisions().
            'ambiguous_matches' => array_values($data['ambiguous_matches'] ?? []),
            // Same idea, for terms (categories, tags, nav_menu, any taxonomy) whose
            // term_id/term_taxonomy_id collided with unrelated live content — default
            // is "Update" (a safe, freshly-allocated id, already applied); "Replace"
            // is an explicit opt-in. See applyAmbiguousTermMatchDecisions().
            'ambiguous_term_matches' => $ambiguous_term_matches,
            'done'              => false,
            'progress'          => 95,
        ];
    }

    private function tickDone(ImportState $state, string $job_id, ImportJob $job): array
    {
        // Read before the state is deleted. ($warnings used to be checked
        // below without ever being set, so this screen never had any.)
        $warnings = array_merge($this->rowProblemWarnings($state->get() ?? []), $this->preImportBackupNotes($state->get() ?? []));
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

        $response = ['tick' => 'done', 'done' => true, 'progress' => 100];
        if (!empty($warnings)) {
            $response['warnings'] = $warnings;
        }
        return $response;
    }

    /**
     * Applies the Preview screen's per-row "update in place" decisions for ambiguous ID
     * collisions (see ConflictResolver::overwriteBySlug()'s id_collision case and
     * ImportManager::tickSwapPreview()'s ambiguous_matches). The tick loop's default
     * outcome for every such row is already "treat as new" — a fresh ID was auto-assigned
     * and captured into $data['id_remap'] (SqlImporter::captureAssignedId()), and every
     * reference to it (postmeta, menu items, post_parent, Divi templates, term
     * relationships) already correctly follows that fresh ID, via the exact same remap
     * helpers this method reuses below.
     *
     * For each row the user chose to merge instead, this reverses that specific
     * source_id/fresh_id pair back (fresh_id -> source_id) across every one of those same
     * tables, then physically moves the tmp posts row itself back to source_id — so the
     * later upsert()/REPLACE INTO merge overwrites the original destination page in place,
     * exactly as if no collision had ever been detected.
     *
     * Must run BEFORE TableSwapper::upsert() reads the tmp tables (see swap()'s call site).
     *
     * @param string $job_id
     * @param array  $data              Full import state — needs id_remap and
     *                                  ambiguous_matches (both accumulated during the
     *                                  posts tick(s), see tickSql()).
     * @param int[]  $merge_source_ids  source_ids the user chose "update in place" for.
     */
    private function applyAmbiguousMatchDecisions(string $job_id, array $data, array $merge_source_ids): void
    {
        if (empty($merge_source_ids)) {
            return;
        }

        // Never trust arbitrary client-submitted ID pairs for something this
        // consequential — only ever act on a source_id THIS import's own
        // ConflictResolver actually flagged as an ambiguous collision, never anything
        // else a crafted request might submit.
        $ambiguous_source_ids = array_column($data['ambiguous_matches'] ?? [], 'source_id');
        $id_remap = $data['id_remap'] ?? [];

        global $wpdb;
        $tmp_posts = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'posts';

        foreach ($merge_source_ids as $source_id) {
            $source_id = (int) $source_id;
            if (!in_array($source_id, $ambiguous_source_ids, true)) {
                continue;
            }
            $fresh_id = (int) ($id_remap[$source_id] ?? 0);
            if (!$fresh_id || $fresh_id === $source_id) {
                continue;
            }

            $flip = [$fresh_id => $source_id];
            $this->remapTmpPostmeta($job_id, $flip);
            $this->remapTmpPostParent($job_id, $flip);
            $this->remapDiviTemplateReferences($job_id, $flip);
            $this->remapFeaturedImageReferences($job_id, $flip);
            $this->remapMenuItemObjectReferences($job_id, $flip, []);
            $this->remapTmpTermRelationships($job_id, $flip, []);

            if ($this->helper->tableExists($tmp_posts)) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$tmp_posts}` SET ID = %d WHERE ID = %d",
                    $source_id, $fresh_id
                ));
            }
        }
    }

    /**
     * Applies the Preview screen's per-term "Replace" decisions for ambiguous term
     * ID collisions (see ConflictResolver::resolveTerm()/resolveTermTaxonomy()'s
     * collision branches and tickSwapPreview()'s ambiguous_term_matches). The tick
     * loop's default outcome for every such term is already "Update" (safe) — a
     * fresh, guaranteed-free id was allocated (ConflictResolver::
     * allocateFreeTermId()/allocateFreeTermTaxonomyId()) and every reference to it
     * (term_relationships.term_taxonomy_id, via remapTmpTermRelationships() already
     * called during the term_relationships tick) already correctly follows that
     * fresh id.
     *
     * For each term the user chose "Replace" for, this reverses whichever of
     * term_id/term_taxonomy_id actually collided for that term back to the
     * original source id, then physically moves the tmp terms/term_taxonomy rows
     * back to the source ids — so the later upsert()/REPLACE INTO merge overwrites
     * the destination's colliding term in place, exactly as if no collision had
     * ever been detected. A term_id is one global sequence shared by every
     * taxonomy, so this can overwrite content in a completely different, unrelated
     * taxonomy — the Preview screen warns about this explicitly before the user
     * opts in (see assets/js/import-wizard.js's renderAmbiguousTermMatches()).
     *
     * Must run BEFORE TableSwapper::upsert() reads the tmp tables (see swap()'s call site).
     *
     * @param string   $job_id
     * @param array    $data             Full import state — needs term_collisions
     *                                    (accumulated during the terms/term_taxonomy
     *                                    ticks, see tickSql()).
     * @param string[] $merge_term_keys  "{taxonomy}:{source_term_id}" keys the user
     *                                    chose "Replace" for.
     */
    private function applyAmbiguousTermMatchDecisions(string $job_id, array $data, array $merge_term_keys): void
    {
        if (empty($merge_term_keys)) {
            return;
        }

        $collisions = $data['term_collisions'] ?? [];

        global $wpdb;
        $tmp_terms = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'terms';
        $tmp_tt    = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'term_taxonomy';

        $flip_tt = [];

        foreach ($merge_term_keys as $key) {
            $key = (string) $key;
            $sep = strrpos($key, ':');
            if ($sep === false) {
                continue;
            }
            $taxonomy  = substr($key, 0, $sep);
            $source_id = (int) substr($key, $sep + 1);

            // Never trust arbitrary client-submitted taxonomy/id pairs for something
            // this consequential — only ever act on an entry THIS import's own
            // ConflictResolver actually flagged as an ambiguous collision.
            $entry = $collisions[$taxonomy][$source_id] ?? null;
            if (!$entry) {
                continue;
            }

            $assigned_term_id = (int) ($entry['assigned_term_id'] ?? 0);
            $term_id_collided = $assigned_term_id && $assigned_term_id !== $source_id;
            if ($term_id_collided && $this->helper->tableExists($tmp_terms)) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$tmp_terms}` SET term_id = %d WHERE term_id = %d",
                    $source_id, $assigned_term_id
                ));
            }

            $assigned_tt_id = (int) ($entry['assigned_tt_id'] ?? 0);
            $source_tt_id   = (int) ($entry['source_tt_id'] ?? 0);
            $tt_id_collided = $assigned_tt_id && $source_tt_id && $assigned_tt_id !== $source_tt_id;

            if ($tt_id_collided && $this->helper->tableExists($tmp_tt)) {
                // $source_tt_id is the SOURCE package's own term_taxonomy_id — tt_ids
                // are assigned independently per site, so it has no necessary
                // relationship to whatever tt_id the DESTINATION already uses for
                // this same (term_id, taxonomy) pair. wp_term_taxonomy carries a
                // secondary UNIQUE KEY (term_id, taxonomy) in addition to its PK, so
                // blindly flipping to $source_tt_id here (as this method used to)
                // could point tmp at an unrelated/unoccupied tt_id while a DIFFERENT,
                // real destination term_taxonomy row already occupies
                // (source_id, taxonomy) — TableSwapper's REPLACE INTO merge deletes
                // THAT row via the unique-key collision, invisibly to
                // backupAffectedRows() (which backs up by term_taxonomy_id only),
                // destroying it with no way to restore it — on Accept as well as on
                // a later Rollback, since neither ever saw it. Confirmed live: two
                // sites with the same category term_id colliding is exactly the
                // "Replace" scenario this branch exists for.
                //
                // Fix: look up the destination's OWN tt_id for this exact
                // (term_id, taxonomy) pair and flip there instead — restoring the
                // same live-lookup invariant resolveTermTaxonomy() itself already
                // maintains for the non-ambiguous path (its own
                // findLiveTermTaxonomyId() call). This turns the operation back into
                // a genuine same-ID overwrite: backupAffectedRows() captures the real
                // row, REPLACE hits exactly that one row, and rollback restores it.
                $live_tt_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT term_taxonomy_id FROM `{$wpdb->prefix}term_taxonomy` WHERE term_id = %d AND taxonomy = %s",
                    $source_id, $taxonomy
                ));
                $target_tt_id = $live_tt_id ?: $source_tt_id;

                // Defensive: if some OTHER row already staged in tmp happens to carry
                // this exact target_tt_id (e.g. the source package's own original,
                // untouched term_taxonomy row for a different term coincidentally
                // numbered the same as the destination's), the UPDATE below would
                // collide with tmp's own PK and fail outright. Skip this term's flip
                // entirely rather than risk a half-applied one — it simply keeps
                // whatever resolveTermTaxonomy() already resolved it to (a fresh,
                // guaranteed-free id — see this method's own docblock on why that's
                // already a safe default), so the user's "Replace" choice silently
                // doesn't take effect for this one term rather than corrupting
                // anything.
                $target_occupied = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM `{$tmp_tt}` WHERE term_taxonomy_id = %d AND term_taxonomy_id != %d",
                    $target_tt_id, $assigned_tt_id
                ));
                if ($target_occupied > 0) {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                        error_log("[DEPLOYGUARD] applyAmbiguousTermMatchDecisions(): skipped term_taxonomy flip for \"{$taxonomy}:{$source_id}\" — target tt_id {$target_tt_id} is already staged by another row in this package.");
                    }
                    continue;
                }

                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$tmp_tt}` SET term_id = %d, term_taxonomy_id = %d WHERE term_taxonomy_id = %d",
                    $source_id, $target_tt_id, $assigned_tt_id
                ));
                $flip_tt[$assigned_tt_id] = $target_tt_id;
            } elseif ($term_id_collided && $this->helper->tableExists($tmp_tt)) {
                // term_id collided but term_taxonomy_id didn't — the term_taxonomy row
                // still needs its term_id FK corrected back to the source, even though
                // its own term_taxonomy_id was never reassigned. Scoped by taxonomy too,
                // in case of the rare pre-4.3 shared-term case (same term_id, multiple
                // taxonomies) — see resolveTermUnknownTaxonomy()'s docblock.
                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$tmp_tt}` SET term_id = %d WHERE term_id = %d AND taxonomy = %s",
                    $source_id, $assigned_term_id, $taxonomy
                ));
            }
        }

        if (!empty($flip_tt)) {
            $this->remapTmpTermRelationships($job_id, [], $flip_tt);
        }
    }

    /**
     * Post-import sanity check: do this import's menu items still point at real content on
     * the destination? A nav menu item's target is stored as postmeta
     * (_menu_item_type/_menu_item_object/_menu_item_object_id — see
     * remapMenuItemObjectReferences()'s docblock for the full shape); this runs AFTER swap(),
     * against live tables, to catch anything that ended up broken regardless of cause (a
     * genuinely unresolvable ID collision, content excluded from the package, etc.) — not
     * just the specific remap gap Part 1/2 of this fix closed.
     *
     * Scoped to menus THIS import actually touched via $data['term_slug_map']['nav_menu']
     * (populated for every nav_menu term seen, matched or new — see ConflictResolver::
     * resolveTerm(), which is the more complete source for this than $data['term_id_remap'],
     * since that array only gets an entry when the ID actually CHANGED).
     *
     * Also checks — before anything else below — that every one of those menus actually
     * EXISTS live at all. Root-caused via two separate Opus-orchestrated live investigations
     * into a real report ("the menus export ... imports to create Main Menu ... but only if
     * it is imported twice! ... intermittant" — and later "I am now completely unable to add
     * the Main menu"): TableSwapper::mergeIntoLive() only ever checks $wpdb->query() !== false,
     * never the actual row count landed, so a merge that silently wrote fewer rows than
     * staged still reports success with nothing downstream ever noticing. The investigation's
     * own live testing found the plugin's merge logic itself provably correct every time (12+
     * live reproduction imports, all succeeding) — the actual live incident turned out to be
     * WordPress's own wp_delete_nav_menu() removing the menu again from OUTSIDE this plugin,
     * sometime after a genuinely successful import — but that distinction was only reachable
     * after two expensive live investigations, precisely because nothing on screen ever said
     * "the menu this import just resolved doesn't actually exist here any more." This check
     * closes that gap for ANY cause (a genuine merge failure, or something external removing
     * it moments later) rather than requiring a live DB investigation to even notice.
     *
     * @return string[] Human-readable warning messages, empty if nothing looks broken.
     */
    /**
     * The import's source-ID → live-ID map as it stands after the Preview's
     * "update in place" choices. The tick loop recorded a fresh ID for every
     * colliding post; applyAmbiguousMatchDecisions() moves the chosen ones
     * back to their source ID, so those entries no longer apply. Only
     * choices that function would really have applied are dropped (the
     * same "this import flagged it" check), so a crafted request can't
     * remove a genuine remap. Used by everything that reads id_remap after
     * the merge (audit P5-L2).
     *
     * @param int[] $merge_source_ids
     * @return array<int,int>
     */
    private function finalIdRemap(array $data, array $merge_source_ids): array
    {
        $remap = [];
        foreach ((array) ($data['id_remap'] ?? []) as $source => $dest) {
            $remap[(int) $source] = (int) $dest;
        }
        $flagged = array_map('intval', array_column((array) ($data['ambiguous_matches'] ?? []), 'source_id'));
        foreach ($merge_source_ids as $kept) {
            $kept = (int) $kept;
            if (in_array($kept, $flagged, true)) {
                unset($remap[$kept]);
            }
        }
        return $remap;
    }

    /**
     * Settings that hold a post or attachment ID, and what that ID must be.
     * WordPress's own; theme mods are handled separately (see
     * remapSettingIds()).
     */
    private const ID_SETTINGS = [
        'site_icon'                  => ['attachment', 'site icon'],
        // WordPress 5.8+ keeps this in step with the Customizer logo and, when
        // set, it overrides theme_mods custom_logo (core's
        // _override_custom_logo_theme_mod filter) — see remapSettingIds().
        'site_logo'                  => ['attachment', 'site logo'],
        'page_on_front'              => ['page', 'homepage'],
        'page_for_posts'             => ['page', 'posts page'],
        'wp_page_for_privacy_policy' => ['page', 'privacy policy page'],
    ];

    /**
     * Selective imports write settings with the SOURCE site's values, but an
     * imported post or image can get a fresh ID here (its ID was taken —
     * ConflictResolver). Settings that store such an ID then pointed at the
     * wrong item or at nothing: a missing site icon or logo, the wrong
     * homepage (audit P5-M4). This rewrites them through the import's
     * id_remap — minus the "update in place" choices, which kept the source
     * ID — for the settings this package actually carried, and returns a
     * warning for any that still point at something not on this site.
     * Covers site_icon, the Reading/Privacy page settings, and the
     * Customizer logo and header image inside theme_mods_*. Favicons a theme
     * keeps as a URL need no remap: the file keeps its path and the URL
     * replacement fixes the host.
     *
     * Direct SQL like rollback(): update_option() fires theme hooks (Divi
     * rebuilds CSS on theme_mods) that can break the AJAX response. The
     * settings snapshot taken before the options tick still covers these
     * names, so Rollback reverts this too.
     *
     * @param int[] $merge_source_ids "update in place" choices from the Preview
     * @return string[] warnings
     */
    private function remapSettingIds(array $data, array $merge_source_ids): array
    {
        $names = array_values(array_filter((array) ($data['manifest']['options_keys'] ?? []), 'is_string'));
        if (empty($names)) {
            return [];
        }
        global $wpdb;

        $remap     = $this->finalIdRemap($data, $merge_source_ids);
        $translate = static fn(int $id): int => $remap[$id] ?? $id;

        $read = static function (string $name) use ($wpdb) {
            return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name));
        };
        $write = static function (string $name, string $value) use ($wpdb): void {
            $wpdb->query($wpdb->prepare("UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s", $value, $name));
            wp_cache_delete($name, 'options');
        };
        // An image also needs its file: a package made with media off still
        // carries the images' Media Library rows (so the IDs resolve) but not
        // the files, so on a site without them the icon/logo pointed at a
        // real attachment whose image was missing, and nothing said so
        // (manual test P5-M4 step 5).
        $uploads = wp_get_upload_dir();
        $basedir = is_array($uploads) ? (string) ($uploads['basedir'] ?? '') : '';
        $is_type = static function (int $id, string $type) use ($wpdb, $basedir): bool {
            if ($id <= 0 || (string) $wpdb->get_var($wpdb->prepare("SELECT post_type FROM `{$wpdb->posts}` WHERE ID = %d", $id)) !== $type) {
                return false;
            }
            if ($type !== 'attachment' || $basedir === '') {
                return true;
            }
            $file = (string) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_wp_attached_file'", $id));
            return $file !== '' && strpos('/' . $file . '/', '/../') === false && file_exists(trailingslashit($basedir) . $file);
        };

        $warnings     = [];
        $changed      = false;
        $active_theme = (string) $read('stylesheet');
        $active_logo  = null; // the active theme's imported Customizer logo, after remapping

        foreach (self::ID_SETTINGS as $name => [$type, $label]) {
            if (!in_array($name, $names, true)) {
                continue;
            }
            $raw = $read($name);
            if (!is_string($raw) || !ctype_digit($raw) || (int) $raw === 0) {
                continue;
            }
            $new = $translate((int) $raw);
            if ($new !== (int) $raw) {
                $write($name, (string) $new);
                $changed = true;
            }
            // The homepage/posts page settings only matter when the site
            // shows a static front page.
            $matters = $type === 'attachment' || $name === 'wp_page_for_privacy_policy'
                || (string) $read('show_on_front') === 'page';
            if ($matters && !$is_type($new, $type)) {
                $warnings[] = sprintf(
                    /* translators: 1: what the setting is for (e.g. "site icon"), 2: the ID it holds. */
                    __('The %1$s setting points at an item that is not on this site (ID %2$d). Set it again under Settings or Appearance.', 'slnwp-deployguard'),
                    $label,
                    $new
                );
            }
        }

        foreach ($names as $name) {
            if (strncmp($name, 'theme_mods_', 11) !== 0) {
                continue;
            }
            $raw  = $read($name);
            $mods = is_string($raw) ? @unserialize($raw, ['allowed_classes' => ['stdClass']]) : false;
            if (!is_array($mods)) {
                continue;
            }
            $mods_changed = false;

            if (!empty($mods['custom_logo']) && is_numeric($mods['custom_logo'])) {
                $new = $translate((int) $mods['custom_logo']);
                if ($new !== (int) $mods['custom_logo']) {
                    $mods['custom_logo'] = $new;
                    $mods_changed = true;
                }
                if ($name === 'theme_mods_' . $active_theme) {
                    $active_logo = $new;
                }
                // With site_logo in the package its own check below reports
                // a missing image, so this one would only repeat it.
                if (!in_array('site_logo', $names, true) && !$is_type($new, 'attachment')) {
                    $warnings[] = sprintf(
                        /* translators: %d: the attachment ID the logo setting holds. */
                        __('The site logo points at an image that is not on this site (ID %d). Set it again under Appearance → Customize.', 'slnwp-deployguard'),
                        $new
                    );
                }
            }

            $header = $mods['header_image_data'] ?? null;
            if (is_object($header) && isset($header->attachment_id) && is_numeric($header->attachment_id)) {
                $new = $translate((int) $header->attachment_id);
                if ($new !== (int) $header->attachment_id) {
                    $header->attachment_id = $new;
                    $mods_changed = true;
                }
            } elseif (is_array($header) && isset($header['attachment_id']) && is_numeric($header['attachment_id'])) {
                $new = $translate((int) $header['attachment_id']);
                if ($new !== (int) $header['attachment_id']) {
                    $mods['header_image_data']['attachment_id'] = $new;
                    $mods_changed = true;
                }
            }

            if ($mods_changed) {
                $write($name, serialize($mods));
                $changed = true;
            }
        }

        // WordPress keeps site_logo equal to the Customizer logo when the
        // logo is saved (_sync_custom_logo_to_site_logo), and a set site_logo
        // overrides custom_logo wherever the logo is shown. These writes are
        // direct SQL, so that sync never ran: the site kept showing its old
        // logo (manual test P5-M4). Mirror it — but only when the package
        // carried site_logo, so the settings snapshot covers it and Rollback
        // reverts it; otherwise say why the logo may not change.
        if ($active_logo !== null) {
            $site_logo = $read('site_logo');
            if (in_array('site_logo', $names, true)) {
                if ((string) $site_logo !== (string) $active_logo && $site_logo !== null) {
                    $write('site_logo', (string) $active_logo);
                    $changed = true;
                }
            } elseif (is_string($site_logo) && ctype_digit($site_logo) && (int) $site_logo > 0 && (int) $site_logo !== $active_logo) {
                $warnings[] = sprintf(
                    /* translators: %d: the attachment ID in this site's own site_logo setting. */
                    __('This site\'s own logo setting (site_logo, image ID %d) overrides the imported Customizer logo, so the old logo may still show. Include WordPress Settings in the package, or set the logo again under Appearance → Customize.', 'slnwp-deployguard'),
                    (int) $site_logo
                );
            }
        }

        if ($changed) {
            wp_cache_delete('alloptions', 'options');
        }
        return $warnings;
    }

    private function checkMenuItemReferences(array $data): array
    {
        $slug_to_id    = $data['term_slug_map']['nav_menu'] ?? [];
        $menu_term_ids = array_values($slug_to_id);
        if (empty($menu_term_ids)) {
            return [];
        }

        global $wpdb;
        $tid_placeholders = implode(',', array_fill(0, count($menu_term_ids), '%d'));

        $tt_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT term_id, term_taxonomy_id FROM `{$wpdb->term_taxonomy}` WHERE taxonomy = 'nav_menu' AND term_id IN ({$tid_placeholders})",
            ...$menu_term_ids
        ), ARRAY_A);

        $warnings = [];

        $found_term_ids = array_map('intval', array_column((array) $tt_rows, 'term_id'));
        $missing_slugs  = [];
        foreach ($slug_to_id as $slug => $term_id) {
            if (!in_array((int) $term_id, $found_term_ids, true)) {
                $missing_slugs[] = $slug;
            }
        }
        if (!empty($missing_slugs)) {
            $warnings[] = sprintf(
                /* translators: %s is a comma-separated list of navigation menu slugs. */
                __('The following imported menu(s) could not be found on the destination right after the import finished and may not have applied: %s. If this keeps happening, try the import again; if it persists, something else (another plugin, or a manual "Delete Menu" action) may be removing the menu immediately after each import.', 'slnwp-deployguard'),
                implode(', ', $missing_slugs)
            );
        }

        $tt_ids = array_map('intval', array_column((array) $tt_rows, 'term_taxonomy_id'));
        if (empty($tt_ids)) {
            return $warnings;
        }
        $tt_placeholders = implode(',', array_fill(0, count($tt_ids), '%d'));

        $item_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT object_id FROM `{$wpdb->term_relationships}` WHERE term_taxonomy_id IN ({$tt_placeholders})",
            ...array_map('intval', $tt_ids)
        ));
        if (empty($item_ids)) {
            return $warnings;
        }
        $item_placeholders = implode(',', array_fill(0, count($item_ids), '%d'));

        $meta_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_id, meta_key, meta_value FROM `{$wpdb->postmeta}`
                 WHERE post_id IN ({$item_placeholders})
                   AND meta_key IN ('_menu_item_type', '_menu_item_object', '_menu_item_object_id', '_menu_item_title')",
                ...array_map('intval', $item_ids)
            ),
            ARRAY_A
        );

        $items = [];
        foreach ($meta_rows as $row) {
            $items[$row['post_id']][$row['meta_key']] = $row['meta_value'];
        }

        // Appended to, not reassigned — $warnings may already hold the
        // missing-menu warning collected above.
        foreach ($items as $item) {
            $type = $item['_menu_item_type'] ?? '';
            $object = $item['_menu_item_object'] ?? '';
            $object_id = (int) ($item['_menu_item_object_id'] ?? 0);
            $label = $item['_menu_item_title'] ?? ('menu item referencing ' . $object . ' #' . $object_id);

            if ($type === 'post_type') {
                $exists = $object_id && (bool) $wpdb->get_var($wpdb->prepare(
                    "SELECT ID FROM `{$wpdb->posts}` WHERE ID = %d AND post_type = %s AND post_status != 'trash'",
                    $object_id, $object
                ));
                if (!$exists) {
                    $warnings[] = sprintf(
                        'Menu item "%s" points at a %s (ID %d) that doesn\'t exist on the destination — this menu link may be broken.',
                        $label, $object ?: 'post', $object_id
                    );
                }
            } elseif ($type === 'taxonomy') {
                $exists = $object_id && (bool) $wpdb->get_var($wpdb->prepare(
                    "SELECT term_taxonomy_id FROM `{$wpdb->term_taxonomy}` WHERE term_id = %d AND taxonomy = %s",
                    $object_id, $object
                ));
                if (!$exists) {
                    $warnings[] = sprintf(
                        'Menu item "%s" points at a %s term (ID %d) that doesn\'t exist on the destination — this menu link may be broken.',
                        $label, $object ?: 'taxonomy', $object_id
                    );
                }
            }
            // 'custom' (a manually-typed URL) has no ID reference to check.
        }

        return $warnings;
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

        // Read the raw siteurl value actually imported — BEFORE the UPDATE
        // below overwrites it — as a second source-URL candidate alongside
        // $job->source_url. Mirrors the standalone installer's aux_source_url
        // (see resources/installer/src/Manifest.php's readSourceUrlFromBackup()
        // docblock): if the SOURCE site had a WP_SITEURL/WP_HOME constant
        // overriding an older wp_options.siteurl value, $job->source_url
        // (captured via get_site_url() at export time, which is constant-
        // aware) never sees that older raw value, even though some serialized
        // content on the source may still literally reference it. The
        // freshly-restored wp_options row read here IS that raw value — no
        // new file-parsing needed the way the installer requires (it has no
        // WordPress loaded to just query this directly).
        $raw_source_siteurl = (string) $wpdb->get_var(
            "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = 'siteurl' LIMIT 1"
        );

        $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name IN ('siteurl', 'home')",
            $dest
        ));

        $pairs = UrlReplacer::buildPairs([$job->source_url, $raw_source_siteurl], $dest);

        foreach ($pairs['search'] as $i => $search) {
            $replace = $pairs['replace'][$i];
            if ($search === $replace) {
                continue;
            }
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$wpdb->posts}` SET guid = REPLACE(guid, %s, %s)",
                $search,
                $replace
            ));
        }
    }

    // =========================================================================
    // Swap (operator confirmation)
    // =========================================================================

    /**
     * @param int[]    $merge_source_ids Ambiguous-match source_ids (see
     *                 ImportManager::checkMenuItemReferences()'s sibling
     *                 applyAmbiguousMatchDecisions()) the user chose "update in place" for,
     *                 from the Preview screen — i.e. overwrite the existing destination page
     *                 rather than create the renamed copy as a separate new page (the
     *                 default for anything not listed here).
     * @param string[] $merge_term_keys "{taxonomy}:{source_term_id}" keys (see
     *                 applyAmbiguousTermMatchDecisions()) the user chose "Replace" for —
     *                 same idea as $merge_source_ids, for terms instead of posts.
     */
    public function swap(string $job_id, array $merge_source_ids = [], array $merge_term_keys = [], array $plugins_to_disable = [], ?array $admin_account = null): array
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

        $owns_staging = false;
        try {
            $job     = ImportJob::fromArray($data['job']);
            $swapper = new TableSwapper();

            // Checked before anything live is touched: TableSwapper skips a
            // staging table that isn't there, so staged data that was dropped
            // or replaced since the ticks finished would otherwise "apply"
            // nothing and still report success (audit P4-H1).
            $staging_problem = $this->stagingProblem($job_id, $data, $job);
            if ($staging_problem !== '') {
                return ['error' => $staging_problem, 'done' => true];
            }
            $owns_staging = true;

            // A settings snapshot owned by a DIFFERENT import is a leftover
            // (an import abandoned at its Preview: this job now owns the
            // staging tables, so that one can never be applied). Drop it, or
            // this import's Rollback would put back that import's old values
            // — TableSwapper::commitBackup() keeps a snapshot while an owner
            // is set (audit P5-L4).
            $snapshot_owner = (string) get_option(self::OPTS_OWNER_OPTION, '');
            if ($snapshot_owner !== '' && $snapshot_owner !== $job_id) {
                delete_option('deployguard_opts_pre_import');
                delete_option(self::OPTS_CREATED_OPTION);
                delete_option('deployguard_customcss_pre_import');
                delete_option(self::OPTS_OWNER_OPTION);
            }

            if ($job->full_restore) {
                // A Full Restore replaces wp_options wholesale along with every other
                // table (by design — see the Import Wizard's own "replaces ALL site
                // content" warning) — which would otherwise silently wipe this
                // destination site's own deployguard_import_history back to whatever
                // the SOURCE site's history said (usually empty/irrelevant), losing
                // the audit trail of what's actually happened here. Snapshot before,
                // restore after, mirroring restoreMenuSettings()'s identical pattern
                // below for nav_menu_locations/auto_add — deliberately scoped to just
                // this one option; every other DeployGuard-internal option (Settings,
                // auto-backup config, etc.) still follows the source snapshot, since
                // a Full Restore genuinely replacing "everything" is otherwise the point.
                $pre_swap_history = get_option('deployguard_import_history', []);

                $short_tables = array_unique(array_values($data['short_tables'] ?? []));
                $result       = $swapper->swap($short_tables);

                // swap() itself writes deployguard_last_backup_{timestamp,tables,mode}
                // BEFORE its per-table loop runs — but that same loop swaps wp_options
                // wholesale along with every other table, silently overwriting those
                // writes with the SOURCE package's own copy the moment 'options' is
                // processed (which, alphabetically, is before nearly every real table,
                // WooCommerce's included). Without this, the rollback pointer this run
                // needs is either missing entirely or points at a foreign timestamp,
                // and rollback() silently no-ops. Re-applied here (success or abort —
                // swap()/abortSwap() both return 'backup_timestamp'/'tables' for this
                // exact purpose) under whichever wp_options row is now actually live.
                if (isset($result['backup_timestamp'])) {
                    update_option('deployguard_last_backup_timestamp', $result['backup_timestamp'], false);
                    update_option('deployguard_last_backup_tables', $result['tables'] ?? [], false);
                    update_option('deployguard_last_backup_mode', 'swap', false);
                }

                // TableSwapper::swap() itself already called ImportHistory::record()
                // for THIS run — but wp_options had already been wholesale replaced by
                // the RENAME TABLE swap above by the time it ran, so that new entry got
                // prepended onto the SOURCE site's own (foreign) history, not this
                // destination's. Recover it (always first — record() uses
                // array_unshift()) and re-prepend it onto the real, destination-owned
                // history snapshotted above, instead of either losing that new entry
                // (a blind overwrite) or leaving the source's foreign entries in place.
                $post_swap_history = get_option('deployguard_import_history', []);
                $new_entry         = $post_swap_history[0] ?? null;
                $restored_history  = $pre_swap_history;
                if (is_array($new_entry) && isset($new_entry['id'])) {
                    // Package filename, for the Import History list — TableSwapper::swap()
                    // has no way to know it (that's ImportManager/$data['job'] context only).
                    $new_entry['package_name'] = basename((string) ($data['job']['package_path'] ?? ''));
                    $restored_history = array_values(array_filter($restored_history, function (array $e) use ($new_entry): bool {
                        return ($e['id'] ?? '') !== $new_entry['id'];
                    }));
                    array_unshift($restored_history, $new_entry);
                }
                update_option('deployguard_import_history', array_slice($restored_history, 0, ImportHistory::CAP), false);

                // Ticked on the "Ready to Apply Full Restore" preview screen (see
                // activePluginsForFullRestoreChecklist()) — active_plugins is only
                // genuinely live once the RENAME TABLE swap above has completed, so
                // this must run after $swapper->swap(), never before. Only acted on
                // once the swap itself actually succeeded.
                if (empty($result['error']) && !empty($plugins_to_disable)) {
                    $this->disablePluginsAfterFullRestore($plugins_to_disable);
                }

                // Pro-only (see createOrResetAdminAfterFullRestore()'s own
                // docblock) and gated on the master Settings toggle
                // (deployguard_admin_account_reset — see templates/settings/
                // index.php's own comment on why this option only applies
                // here, not on the standalone installer's equivalent
                // feature). $admin_account itself is already the per-restore
                // opt-in — null/absent whenever that checkbox wasn't ticked.
                $admin_account_settings = (array) get_option('deployguard_admin_account_reset', []);
                $admin_account_enabled  = !isset($admin_account_settings['enabled']) ? true : (bool) $admin_account_settings['enabled'];
                if (empty($result['error']) && $admin_account !== null && Tier::isPro() && $admin_account_enabled) {
                    $admin_account_warning = $this->createOrResetAdminAfterFullRestore($admin_account);
                    if ($admin_account_warning !== '') {
                        $admin_account_warnings = [$admin_account_warning];
                    }
                }

                // Last: the steps above read this site's own pre-restore
                // settings from the cache on purpose (the admin-account
                // switch), but nothing after this point may.
                if (empty($result['error'])) {
                    $this->clearOptionCachesAfterFullRestore();
                }
            } else {
                // Must run BEFORE upsert() below merges tmp tables into live — corrects
                // any ambiguous-match rows the user chose to merge back into their
                // original page rather than leave as the default new-page outcome.
                $this->applyAmbiguousMatchDecisions($job_id, $data, $merge_source_ids);
                $this->applyAmbiguousTermMatchDecisions($job_id, $data, $merge_term_keys);

                // Selective deploy: merge only the exported rows into live tables.
                // Options were already UPSERTed directly; exclude them from the row merge too.
                $tables = array_values(array_unique(array_column(array_values(self::SQL_FILES), 1)));
                $tables = array_values(array_filter($tables, fn($t) => $t !== 'options'));
                $result = $swapper->upsert($tables);

                // Same reasoning as the full_restore branch above: TableSwapper::upsert()
                // already called ImportHistory::record() for this run but has no way to
                // know the package filename — patch it in now that we do.
                if (!empty($result['backup_timestamp'])) {
                    ImportHistory::attachPackageName(
                        $result['backup_timestamp'],
                        basename((string) ($data['job']['package_path'] ?? ''))
                    );
                }
            }

            if (!empty($result['error'])) {
                return $result;
            }

            $setting_id_warnings = [];
            if (!$job->full_restore) {
                $this->restoreMenuSettings($data);
                $this->invalidateTermPostCaches($data);
                // After the merge, so the items the settings point at exist,
                // and after the "update in place" choices, which decide the
                // final IDs (audit P5-M4).
                $setting_id_warnings = $this->remapSettingIds($data, $merge_source_ids);
            }

            // DeployTracker baselining — covers BOTH the full_restore branch
            // (resets the whole tracker) and the selective branch (precise
            // per-item baseline) internally, see baselineDeployTracker()'s
            // own docblock. Must run after $id_remap is fully accumulated
            // (it is, by this point — the merge above is complete) and only
            // once the merge has genuinely succeeded (the early return on
            // $result['error'] above already guarantees that).
            // With the final ID map: after an "update in place" choice the
            // post kept its source ID, and baselining the discarded fresh ID
            // left it showing as changed on the next check (audit P5-L2).
            $this->baselineDeployTracker($job, array_merge($data, ['id_remap' => $this->finalIdRemap($data, $merge_source_ids)]));

            // Scope for post-import thumbnail regeneration — resolved here
            // (after upsert() so attachment rows exist, before the package
            // file is deleted below, since it reads the package ZIP).
            $regen_scope = null;
            if (!$job->full_restore && !empty($data['has_media'])) {
                $regen_scope = $this->resolveRegenScopeIds((string) ($data['job']['package_path'] ?? ''), 'files/wp-content/uploads/');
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

            $response = array_merge($result, ['done' => true, 'progress' => 100]);

            // Tells the client to start polling the existing
            // deployguard_regen_thumbs_tick action (ThumbnailRegenAjax — the
            // same one the Settings page's manual button uses) AFTER this
            // response returns, never before: live tables only became real
            // just now, via $swapper->swap()/upsert() above. Regenerating any
            // earlier (as an original version of this feature did) reads the
            // pre-restore database and can silently miss every attachment
            // the restore just added/updated. Not run as a resumable tick
            // inside this same tick loop because swap() itself is a single,
            // non-resumable call the wizard never polls again after —
            // there's no further tick of THIS loop for a thumbnail step to
            // hook into.
            //
            // A Full Restore runs this whenever files were actually part of
            // the package — it replaces the whole media library's metadata
            // wholesale, so there's no cheaper way to know whether it's
            // needed than just checking, UNLESS this was a Database Only
            // Full Backup (ManifestBuilder::build() correctly records
            // full_backup.include_files as false for one — see its own
            // comment). A DB-only restore never wrote a single file to disk
            // at all (no files/ in the package to begin with), so there is
            // nothing here for ThumbnailRegenerator to ever find missing —
            // running it anyway just shows a confusing "regenerating
            // thumbnails in the background" notice for a media library that
            // was never touched. Reported live: exactly this, on a
            // Database-Only Full Backup restore. A Selective Deploy only
            // runs it when Media Files was actually part of THIS import
            // ($data['has_media'], set from the package's own manifest at
            // job-init time — see $state->set()'s 'has_media' key above;
            // ImportJob itself has no include_media property at all, unlike
            // ExportJob, so reading $job->include_media here always silently
            // evaluated false via a PHP warning rather than ever gating
            // anything real) — gated, unlike full_restore, because
            // scanForMissing() walks every attachment site-wide regardless of
            // what changed, and most selective deploys don't touch media at
            // all; running a full-library scan after every one of those would
            // be pure overhead for no benefit.
            $full_restore_included_files = $job->full_restore && !empty($data['manifest']['full_backup']['include_files']);
            //
            // A Selective Deploy's regeneration is scoped to just the
            // attachments this import's package brought in (capped, see
            // resolveRegenScopeIds()); null falls back to the full-library
            // scan, and [] (files restored but none map to attachment rows)
            // skips regeneration since no scan could fix anything. Deliberate
            // behaviour change: a media-only restore no longer incidentally
            // rescans the whole library — the Cleanup tab's manual button
            // remains for that.
            if ($full_restore_included_files) {
                $response['regen_thumbs'] = true; // always full-library, never scoped
            } elseif (!empty($data['has_media']) && $regen_scope !== []) {
                $response['regen_thumbs'] = true;
                if ($regen_scope !== null) {
                    ThumbnailRegenerator::storeScope($regen_scope);
                    $response['regen_thumbs_scoped'] = true;
                    $response['regen_thumbs_count']  = count($regen_scope);
                }
            }

            // Post-import sanity check, run here (not tickDone()) since this is the actual
            // single point both the interactive Preview -> Confirm & Apply flow (ajax_swap()
            // calling this method directly) and the auto-applied "nothing to preview" flow
            // (tickSwapPreview() calling this method internally) funnel through — neither
            // resumes the tick-polling loop afterward, so tickDone() itself is never
            // reliably reached and isn't a safe place for this. Live tables are fully
            // updated by this point (menus included, via restoreMenuSettings() just above).
            if (!$job->full_restore) {
                $warnings = array_merge($setting_id_warnings, $this->checkMenuItemReferences($data));
                if (!empty($warnings)) {
                    $response['warnings'] = $warnings;
                }
            } elseif (!empty($admin_account_warnings)) {
                // A full_restore job never reaches checkMenuItemReferences()
                // above (menu items aren't touched differently than anything
                // else in a whole-database swap), so 'warnings' is otherwise
                // never set on this branch — the admin-account step (see its
                // own call site above) is the one thing on this path that
                // can produce a real, worth-surfacing failure without
                // aborting the restore itself.
                $response['warnings'] = $admin_account_warnings;
            }

            // Rows that couldn't be read or written during staging (see
            // recordRowProblems()) — first, as they mean content is missing.
            $row_warnings = array_merge($this->rowProblemWarnings($data), $this->preImportBackupNotes($data));
            if (!empty($row_warnings)) {
                $response['warnings'] = array_merge($row_warnings, (array) ($response['warnings'] ?? []));
            }

            return $response;
        } catch (\Throwable $e) {
            // Previously absent — unlike tick()'s own identical catch a few
            // methods up, any uncaught exception/error here (e.g. a plugin's
            // update_option hook throwing while running against the
            // just-swapped database — see TableSwapper::swap()'s own docblock
            // on this exact hazard) escaped as a raw PHP fatal, which the
            // browser sees as malformed HTML instead of JSON — surfaced as
            // util.js's generic "unexpected response" error with no
            // indication anything ever ran, even though TableSwapper::swap()
            // may have already fully replaced the live database by the time
            // this fires. hasPendingBackup() is the same signal tick()'s own
            // catch uses to tell "nothing was actually applied yet" apart
            // from "changes ARE live, go resolve them," so the message and
            // cleanup decision below match that established precedent exactly.
            error_log('[DEPLOYGUARD] Import swap fatal for job ' . $job_id . ': ' . $e->getMessage());
            if ((new TableSwapper())->hasPendingBackup()) {
                return ['error' => 'The restore ran into an unexpected error after applying changes (' . $e->getMessage() . '). Go to the Imports page to Accept or Rollback the pending changes.', 'done' => true];
            }
            $this->cancel($job_id);
            return ['error' => 'The restore failed unexpectedly (' . $e->getMessage() . ') and any partial data has been cleaned up.', 'done' => true];
        } finally {
            // Applied (or failed part-way): either way this job's claim on the
            // staging tables is spent. Never released when the check above
            // refused, since the claim then belongs to another import.
            if ($owns_staging) {
                TableSwapper::releaseStaging($job_id);
                // From here the settings snapshot belongs to Rollback, not
                // to cancel() — see cancel().
                delete_option(self::OPTS_OWNER_OPTION);
            }
            MaintenanceMode::disable();
            // swap() is the actual end of the restore for both the interactive
            // Preview → Confirm & Apply path and the auto-applied path (neither
            // polls again after this call, success or error) — clear the
            // continuous front-end flag here too.
            MaintenanceMode::endRestore();
        }
    }

    /**
     * Why this job's staged data can't be applied, or '' when it can. Two
     * checks, both before swap() changes anything: this job must still own
     * the shared dgrd_tmp_* tables (a newer import takes them over when it
     * starts), and every table it staged must still exist. A Full Restore
     * stages every table in its list; a Selective import stages one per .sql
     * file extracted into its temp folder (options are written directly and
     * have no staging table).
     */
    private function stagingProblem(string $job_id, array $data, ImportJob $job): string
    {
        $restart = ' ' . $this->notAppliedNote($job_id, $data, $job) . ' Start the import again.';

        if (TableSwapper::stagingOwner() !== $job_id) {
            return 'This import can no longer be applied: another import was started after it and replaced its staged data.' . $restart;
        }

        global $wpdb;
        $expected = [];
        if ($job->full_restore) {
            $expected = array_unique(array_values($data['short_tables'] ?? []));
        } else {
            $tmp_dir = $this->tmpDir($job_id);
            foreach (self::SQL_FILES as [, $table]) {
                if ($table !== 'options' && file_exists($tmp_dir . '/' . $table . '.sql')) {
                    $expected[] = $table;
                }
            }
        }

        $missing = [];
        foreach (array_unique($expected) as $short) {
            if (!$this->helper->tableExists($wpdb->prefix . TableSwapper::TMP_PREFIX . $short)) {
                $missing[] = $short;
            }
        }
        if (!empty($missing)) {
            return 'This import can no longer be applied: its staged data is missing ('
                . implode(', ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? ', …' : '') . ').' . $restart;
        }

        return '';
    }

    /**
     * What a refused import already left on the site. Settings (Selective)
     * and files are written before the Preview, so "nothing was changed" is
     * only true when neither happened. Settings are still this job's to put
     * back while it owns the snapshot (cancel() restores them); files stay.
     */
    private function notAppliedNote(string $job_id, array $data, ImportJob $job): string
    {
        $content  = $data['manifest']['content'] ?? [];
        $settings = !$job->full_restore && (string) get_option(self::OPTS_OWNER_OPTION, '') === $job_id;
        $files    = $job->full_restore
            ? (($data['manifest']['full_backup']['include_files'] ?? true) !== false)
            : (!empty($content['include_media'])
                || (!empty($content['include_plugins']) && !empty($content['plugin_slugs']))
                || (!empty($content['include_themes']) && !empty($content['theme_slugs'])));

        if (!$settings && !$files) {
            return 'Nothing on this site was changed.';
        }
        $note = $job->full_restore ? 'The database was not restored.' : 'Its pages, posts and menus were not applied.';
        if ($settings) {
            $note .= ' The settings it already wrote are still in place: click Cancel Import to put them back.';
        }
        if ($files) {
            $note .= ' Files it already copied to this site stay in place.';
        }
        return $note;
    }

    /**
     * Splits a flat list of SOURCE post IDs (manifest.content.post_ids ∪
     * manifest.content.attachment_ids — both present in a selective package,
     * neither broken down by type) into DESTINATION IDs grouped by post_type,
     * for DeployTracker::baselineAfterImport(). One grouped, id_remap-resolved,
     * chunked query rather than per-ID get_post_type() calls.
     *
     * @param int[]          $source_ids SOURCE post IDs from the package manifest
     * @param array<int,int> $id_remap   source_id => dest_id (accumulated during the merge)
     * @return array{content: array<string,int[]>, media: int[]}
     */
    private function resolveImportedPostIdsByType(array $source_ids, array $id_remap): array
    {
        $live_ids = array_values(array_unique(array_filter(array_map(
            static fn($id) => (int) ($id_remap[(int) $id] ?? $id),
            $source_ids
        ))));

        if (empty($live_ids)) {
            return ['content' => [], 'media' => []];
        }

        global $wpdb;
        $content = [];
        $media   = [];

        // Chunked the same way snapshotOptions() chunks a large IN() list
        // (see its own comment) — a large selective package can carry
        // thousands of post/attachment IDs, well past a safe single IN()
        // clause.
        foreach (array_chunk($live_ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_type FROM `{$wpdb->posts}` WHERE ID IN ({$placeholders})",
                    ...$chunk
                ),
                ARRAY_A
            );
            foreach ((array) $rows as $row) {
                $id        = (int) $row['ID'];
                $post_type = (string) $row['post_type'];
                if ($post_type === 'attachment') {
                    $media[] = $id;
                } elseif (!in_array($post_type, self::UNTRACKED_IMPORTED_POST_TYPES, true)) {
                    $content[$post_type][] = $id;
                }
            }
        }

        return ['content' => $content, 'media' => $media];
    }

    /**
     * DeployTracker baselining for a Selective/Tracking Deploy import and for
     * a Full Restore — called from swap() once the merge has genuinely
     * succeeded (see that method's own call site). A Full Restore resets the
     * WHOLE tracker to "everything baseline, right now" (it replaces
     * wp_options — including this destination's own tracker option — and
     * every other table wholesale, so there is no meaningful "just what was
     * imported" distinction to make); a Selective/Tracking import instead
     * baselines only the specific rows it actually merged, via
     * DeployTracker::baselineAfterImport() — see that method's own docblock
     * for why this is always precise, never whole-category.
     */
    private function baselineDeployTracker(ImportJob $job, array $data): void
    {
        $tracker = new DeployTracker();
        if (!$tracker->isEnabled()) {
            return;
        }

        if ($job->full_restore) {
            $tracker->resetAll();
            return;
        }

        $content    = $data['manifest']['content'] ?? [];
        $source_ids = array_merge(
            (array) ($content['post_ids'] ?? []),
            (array) ($content['attachment_ids'] ?? [])
        );
        $id_remap = (array) ($data['id_remap'] ?? []);
        $split    = $this->resolveImportedPostIdsByType($source_ids, $id_remap);

        // Cheap insurance against a stale in-request cache: get_plugins()/
        // wp_get_themes()/filemtime() are all memoised, and this tick could
        // theoretically share a request with an earlier plugin/theme file
        // write (e.g. a plugin-file restore ticked earlier in the same job).
        wp_cache_delete('plugins', 'plugins');
        wp_clean_themes_cache(false);
        clearstatcache();

        $plugin_slugs = array_values(array_unique(array_merge(
            $this->sanitizeSlugs((array) ($content['plugin_slugs'] ?? [])),
            $this->sanitizeSlugs(array_keys((array) ($content['plugins_from_repo'] ?? [])))
        )));
        $theme_slugs = $this->sanitizeSlugs((array) ($content['theme_slugs'] ?? []));

        $tracker->baselineAfterImport([
            'post_ids_by_type' => $split['content'],
            'media_ids'        => $split['media'],
            'menu'             => !empty($content['include_menus']),
            // Top-level manifest key (ManifestBuilder::build() writes
            // $manifest['options_keys'] directly, NOT nested under 'content')
            // — confirmed against the real source.
            'option_names'     => array_values((array) ($data['manifest']['options_keys'] ?? [])),
            'plugin_slugs'     => $plugin_slugs,
            'theme_slugs'      => $theme_slugs,
        ]);
    }

    /**
     * DeployTracker baselining for a Plugin/Theme Backup restore — called
     * from tickBackupRestore()'s 'done' case. core_backup and media_backup
     * are deliberately excluded: core files have no DeployTracker category
     * at all, and media_backup is a pure file restore (uploads/ copied
     * verbatim) with no attachment POST rows written — nothing either mode
     * could ever baseline.
     */
    private function baselineDeployTrackerAfterBackupRestore(array $data, string $mode): void
    {
        if ($mode !== 'plugin_backup' && $mode !== 'theme_backup') {
            // core_backup: core files aren't a DeployTracker category.
            // media_backup: a pure files-only restore — no attachment post
            // rows are written, so there is nothing here for the tracker to
            // baseline either.
            return;
        }

        $tracker = new DeployTracker();
        if (!$tracker->isEnabled()) {
            return;
        }

        // Same stale-cache insurance as baselineDeployTracker() above.
        wp_cache_delete('plugins', 'plugins');
        wp_clean_themes_cache(false);
        clearstatcache();

        if ($mode === 'plugin_backup') {
            $manifest = $data['manifest']['plugin_backup'] ?? [];
            $plugin_slugs = array_values(array_unique(array_merge(
                $this->sanitizeSlugs(array_column((array) ($manifest['plugins'] ?? []), 'slug')),
                $this->sanitizeSlugs(array_keys((array) ($manifest['plugins_from_repo'] ?? [])))
            )));
            $tracker->baselineAfterImport(['plugin_slugs' => $plugin_slugs]);
            return;
        }

        $manifest    = $data['manifest']['theme_backup'] ?? [];
        $theme_slugs = $this->sanitizeSlugs(array_column((array) ($manifest['themes'] ?? []), 'slug'));
        $tracker->baselineAfterImport(['theme_slugs' => $theme_slugs]);
    }

    /**
     * Removes the ticked plugins from the just-restored active_plugins option —
     * the in-admin equivalent of the standalone installer's identical
     * TickSqlAction.php step. Unlike the installer (which runs before
     * WordPress boots and has to hand-write the option's SQL UPDATE itself),
     * this runs inside a live WordPress straight after the RENAME TABLE swap.
     *
     * Reads and writes the row directly, never get_option()/update_option():
     * WordPress loaded every autoloaded option (active_plugins included) into
     * its 'alloptions' cache at the start of this request, BEFORE the swap,
     * so get_option() here returns this site's old plugin list, not the
     * restored one. Reported live (Wordfence ticked, stayed active): the old
     * list didn't contain Wordfence, so nothing was removed; had it contained
     * it, update_option() would have written the old site's whole plugin
     * list over the restored one. The cache is cleared at the end of
     * swap()'s full_restore branch (clearOptionCachesAfterFullRestore()).
     *
     * @param array<int,string> $plugins_to_disable plugin file paths, e.g. 'wordfence/wordfence.php'
     */
    private function disablePluginsAfterFullRestore(array $plugins_to_disable): void
    {
        global $wpdb;

        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'active_plugins'));
        if (!is_string($raw)) {
            return;
        }
        $active = maybe_unserialize($raw);
        if (!is_array($active)) {
            return;
        }

        $filtered = array_values(array_diff($active, $plugins_to_disable));
        if ($filtered !== array_values($active)) {
            $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($filtered)], ['option_name' => 'active_plugins']);
        }
    }

    /**
     * Drops WordPress's cached options after a Full Restore swap, so nothing
     * later in this request, and no later request on a site with a
     * persistent object cache, keeps reading the pre-restore values (see
     * disablePluginsAfterFullRestore()). Runs only after the swap and the
     * steps that follow it have finished, never mid-swap.
     */
    private function clearOptionCachesAfterFullRestore(): void
    {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('active_plugins', 'options');
    }

    /**
     * Creates a brand-new administrator, or resets an existing user's
     * password and ensures they hold the administrator role, right after a
     * Full Restore's RENAME TABLE swap has made wp_users/wp_usermeta
     * genuinely live — same call-site reasoning as
     * disablePluginsAfterFullRestore() just above (must run AFTER the swap,
     * never before: wp_users is only real from this point on).
     *
     * A Full Restore overwrites wp_users/wp_usermeta wholesale with
     * whatever the source database contained — if the admin performing this
     * restore doesn't have those source credentials (or their own session's
     * account no longer exists/matches afterward), they'd otherwise be
     * locked out of wp-admin with no recovery path. This is opt-in per
     * restore (the Import Wizard's own checkbox, unchecked by default —
     * $admin_account is null unless it was ticked), Pro-only, and further
     * gated by the deployguard_admin_account_reset master Settings toggle
     * — all three checked by swap()'s own call site before this is ever
     * invoked; the validation below is a defensive second check, not the
     * only one, since this creates/mutates a real WordPress account.
     *
     * Never throws — any failure is caught and returned as a plain-English
     * warning for the caller to surface via the same post-import warnings
     * mechanism checkMenuItemReferences() already feeds, rather than
     * failing the whole restore over a problem with this one optional step
     * (the DB restore itself is the operation that actually matters here).
     *
     * add_role() (not set_role()) for an existing user deliberately —
     * "ensure this account can log in as an administrator" should never
     * strip whatever other roles that account already legitimately had.
     *
     * Deliberately does NOT use get_user_by('login', ...) to look up an
     * existing account — reported live: the password reset "didn't work,
     * still used the old password." Root cause: get_user_by() reads
     * WordPress's own user object cache first, which can still hold an
     * entry populated BEFORE TableSwapper::swap()'s raw RENAME TABLE —
     * most concretely, the admin performing this very restore is already
     * logged in, so wp_get_current_user() already cached their own user
     * object at the very start of this request, long before the swap ran.
     * A stale cached object here can point at a since-superseded row (or
     * miss a real post-swap match entirely), silently updating the wrong
     * account — or none — while the actual live row's password never
     * changes. Queried directly against the just-swapped table instead,
     * with an explicit clean_user_cache() before touching it further, so
     * this is never fooled by anything cached earlier in the request.
     *
     * @param array{username:string,email:string,password:string} $admin_account
     * @return string empty on success, a warning message on failure
     */
    private function createOrResetAdminAfterFullRestore(array $admin_account): string
    {
        $username = sanitize_user((string) ($admin_account['username'] ?? ''), true);
        $email    = sanitize_email((string) ($admin_account['email'] ?? ''));
        $password = (string) ($admin_account['password'] ?? '');

        if ($username === '' || !is_email($email) || strlen($password) < 5) {
            return __('Could not create/reset the admin account: the username, email, or password did not pass validation.', 'slnwp-deployguard');
        }

        global $wpdb;

        try {
            $existing_id = $wpdb->get_var($wpdb->prepare('SELECT ID FROM %i WHERE user_login = %s', $wpdb->users, $username));
            if ($existing_id) {
                $existing_id = (int) $existing_id;
                // clean_user_cache($id) itself has to look the user back up
                // BY ID first (internally: new WP_User($id)) to know which
                // login/email cache keys to purge — on a site running a
                // PERSISTENT object cache (confirmed live on a real site
                // this feature ships to: a LiteSpeed object-cache.php
                // drop-in), that internal by-ID lookup can itself return a
                // pre-restore-swap cached object, so it may purge the wrong
                // (or miss the right) 'userlogins' entry. $username here is
                // already confirmed correct — it's what the direct query
                // just above found in the REAL, live, post-swap table — so
                // purge that exact cache key explicitly rather than relying
                // on clean_user_cache()'s own by-ID rediscovery of it.
                wp_cache_delete($username, 'userlogins');
                clean_user_cache($existing_id);
                wp_set_password($password, $existing_id);
                $existing = get_userdata($existing_id);
                if ($existing && !in_array('administrator', (array) $existing->roles, true)) {
                    $existing->add_role('administrator');
                }
                return '';
            }

            // wp_insert_user() refuses a username or email that
            // username_exists()/email_exists() say is taken, and both read
            // the user cache first. The admin running this restore was loaded
            // into that cache at the start of the request, before the swap,
            // so entering their own pre-restore username or email was refused
            // ("already used") although the restored users table doesn't have
            // it (reported live). Drop exactly those two keys; the direct
            // query above already showed the username is free, and a real
            // email clash in the restored table is still found by the query
            // email_exists() then runs.
            wp_cache_delete($username, 'userlogins');
            wp_cache_delete($email, 'useremail');

            $new_id = wp_insert_user([
                'user_login' => $username,
                'user_email' => $email,
                'user_pass'  => $password,
                'role'       => 'administrator',
            ]);
            if (is_wp_error($new_id)) {
                // translators: %s is the underlying WordPress error message (e.g. "Sorry, that email address is already used!").
                return sprintf(__('Could not create the admin account: %s', 'slnwp-deployguard'), $new_id->get_error_message());
            }
        } catch (\Throwable $e) {
            // translators: %s is the underlying PHP exception message.
            return sprintf(__('Could not create/reset the admin account: %s', 'slnwp-deployguard'), $e->getMessage());
        }

        return '';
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
    /**
     * Adds one SqlImporter::importFile() tick's skipped/failed row counts to
     * this import's running totals (state 'row_problems', per table), so the
     * finished screen can say what didn't make it (rowProblemWarnings()).
     */
    private function recordRowProblems(ImportState $state, string $table, array $result): void
    {
        $skipped  = (int) ($result['rows_skipped'] ?? 0);
        $failed   = (int) ($result['rows_failed'] ?? 0);
        $fallback = (string) ($result['schema_fallback'] ?? '');
        if ($skipped === 0 && $failed === 0 && $fallback === '') {
            return;
        }
        $problems = (array) (($state->get() ?? [])['row_problems'] ?? []);
        $entry    = (array) ($problems[$table] ?? []);
        $entry['skipped'] = (int) ($entry['skipped'] ?? 0) + $skipped;
        $entry['failed']  = (int) ($entry['failed'] ?? 0) + $failed;
        if (!empty($result['row_error'])) {
            $entry['error'] = (string) $result['row_error'];
        }
        // Full Restore: the package's table layout was refused and this
        // site's was used instead (SqlImporter::ensureTempTable()).
        if ($fallback !== '') {
            $entry['schema_fallback'] = $fallback;
        }
        $problems[$table] = $entry;
        $state->update(['row_problems' => $problems]);
    }

    /**
     * Adds one FileImporter extraction's count of files it couldn't write
     * (plus a few example paths) to this import's running total (state
     * 'file_problems'), for rowProblemWarnings() (audit M2).
     */
    private function recordFileProblems(ImportState $state, array $result): void
    {
        $failed = (int) ($result['failed'] ?? 0);
        if ($failed === 0) {
            return;
        }
        $problems = (array) (($state->get() ?? [])['file_problems'] ?? []);
        $problems['failed'] = (int) ($problems['failed'] ?? 0) + $failed;
        $examples = array_merge((array) ($problems['examples'] ?? []), (array) ($result['failed_paths'] ?? []));
        $problems['examples'] = array_slice(array_values(array_unique($examples)), 0, FileImporter::MAX_FAILED_PATHS);
        $state->update(['file_problems' => $problems]);
    }

    /**
     * One plain-English warning per table that had rows skipped or failed
     * during this import (see recordRowProblems()), plus one for files that
     * couldn't be written (recordFileProblems()). Shown on the finished
     * screen alongside the import's other warnings.
     *
     * @return string[]
     */
    private function rowProblemWarnings(array $data): array
    {
        $warnings = [];
        if (!empty($data['skipped_self_plugin'])) {
            $warnings[] = 'DeployGuard\'s own files were not restored: it can\'t replace itself while it is running. To go back to the DeployGuard version in this backup, use the standalone installer from the Packages page, or install that version\'s zip on the Plugins screen.';
        }
        $files = (array) ($data['file_problems'] ?? []);
        if (!empty($files['failed'])) {
            $warnings[] = sprintf(
                '%d file(s) could not be written and were not restored — usually a folder the web server isn\'t allowed to write to. For example: %s',
                (int) $files['failed'],
                implode(', ', (array) ($files['examples'] ?? []))
            );
        }
        foreach ((array) ($data['row_problems'] ?? []) as $table => $p) {
            $label   = $this->tableLabel((string) $table);
            $skipped = (int) ($p['skipped'] ?? 0);
            $failed  = (int) ($p['failed'] ?? 0);
            if (!empty($p['schema_fallback'])) {
                $warnings[] = sprintf(
                    'The %s table could not be restored with its backed-up layout, so this site\'s current layout was used (database said: %s). Its columns may differ from the backup; any rows that didn\'t fit are listed below.',
                    $label,
                    (string) $p['schema_fallback']
                );
            }
            if ($skipped > 0) {
                $warnings[] = sprintf(
                    '%d %s row(s) in the package could not be read and were not imported — usually because that table has different columns on this site (for example a different plugin version). Those items are missing from this import.',
                    $skipped,
                    $label
                );
            }
            if ($failed > 0) {
                $warnings[] = sprintf(
                    '%d %s row(s) could not be written and were not imported%s.',
                    $failed,
                    $label,
                    !empty($p['error']) ? ' (database said: ' . $p['error'] . ')' : ''
                );
            }
        }
        return $warnings;
    }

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

    /**
     * TableSwapper::upsert() merges terms/term_taxonomy/term_relationships/
     * posts into live via raw `REPLACE INTO ... SELECT * FROM tmp` SQL —
     * never wp_insert_term()/wp_set_object_terms()/wp_insert_post(), so none
     * of WordPress's own cache invalidation for those (clean_term_cache(),
     * the 'terms'/'posts' groups' 'last_changed' cache key) ever runs.
     *
     * Root-caused via an Opus-orchestrated live investigation into a real
     * report: "the menus export ... imports to create Main Menu on the mem
     * website but only if it is imported twice! it seem intermittant as to
     * whether a menu is created or not!" 12 live reproduction imports on
     * the same site all merged completely correctly on the FIRST try — the
     * DB was always right — but confirmed live, in the SAME request right
     * after a fully successful swap: raw SQL showed the new nav_menu term
     * present, while wp_get_nav_menus() (WordPress's own cached term query)
     * still returned the OLD list without it. On a site with no real
     * persistent object cache this self-corrects on the very next request
     * (which is why this specific investigation's own dozen imports never
     * reproduced anything looking broken) — but on a site with a genuine
     * persistent cache (Redis/Memcached/etc — confirmed present on the
     * user's own production site elsewhere in this codebase's notes), the
     * 'terms' group's 'last_changed' key never advances on its own, so
     * get_terms()/wp_get_nav_menus() keep serving the pre-import list
     * indefinitely — until something else (e.g. a second import, or
     * literally anything that happens to touch that cache key) incidentally
     * busts it. That's an exact match for "only works if imported twice /
     * intermittent".
     *
     * Deliberately targeted, not a blanket wp_cache_flush() — see
     * ImportAjax::ajax_swap()'s own docblock for why a flush right after a
     * swap risks triggering other plugins' hooks against tables mid-request.
     * clean_term_cache() is scoped to exactly the term IDs term_slug_map
     * already tracks (every taxonomy this import actually resolved terms
     * for, not just nav_menu) using the same data restoreMenuSettings()
     * itself reads. The direct wp_cache_set('last_changed', ...) calls
     * (rather than the wp_cache_set_terms_last_changed()/
     * wp_cache_set_posts_last_changed() wrapper functions) are deliberate —
     * those wrappers were only added in WP 6.3, and this plugin's own
     * "Requires at least" is 6.2; the raw cache-group key they wrap has
     * existed since long before either version.
     */
    private function invalidateTermPostCaches(array $data): void
    {
        foreach ((array) ($data['term_slug_map'] ?? []) as $taxonomy => $slug_to_id) {
            $ids = array_map('intval', array_values((array) $slug_to_id));
            if (!empty($ids)) {
                clean_term_cache($ids, (string) $taxonomy);
            }
        }
        if (!empty($data['term_slug_map'])) {
            wp_cache_set('last_changed', microtime(), 'terms');
        }
        // The posts table is part of the same raw-SQL merge regardless of
        // whether this specific import touched any terms — covers
        // nav_menu_item/wp_navigation posts (this bug's own trigger) and
        // any other post type a selective import might include.
        wp_cache_set('last_changed', microtime(), 'posts');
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
            $this->restoreSettingsSnapshot();

            $this->rollbackCustomCss();

            $swapper = new TableSwapper();
            $result  = $swapper->rollback();

            // TableSwapper::rollback() restores backed-up rows via the same
            // kind of raw SQL as upsert()'s own merge — same cache-staleness
            // risk, same fix (see invalidateTermPostCaches()'s own docblock
            // for the live-confirmed root cause). No term_slug_map here to
            // scope a targeted clean_term_cache() call to (a rollback
            // restores PREVIOUS state from a backup, not this import's own
            // newly-resolved term IDs) — a blanket last_changed bump for
            // both groups is the correct, still-cheap fix for this path.
            wp_cache_set('last_changed', microtime(), 'terms');
            wp_cache_set('last_changed', microtime(), 'posts');

            return $result;
        } finally {
            MaintenanceMode::disable();
            // rollback() always means the restore lifecycle is over — clear
            // the continuous front-end flag too, not just the per-request file.
            MaintenanceMode::endRestore();
        }
    }

    /** The import job whose settings snapshot is currently stored (see cancel()). */
    public const OPTS_OWNER_OPTION = 'deployguard_opts_snapshot_owner';

    /**
     * Puts wp_options back to how the settings snapshot recorded it: restores
     * changed values and removes settings the import created. Shared by
     * rollback() and cancel(). Returns true when a snapshot existed.
     *
     * Direct SQL rather than update_option() — plugins like Divi hook
     * update_option_et_divi and update_option_theme_mods_* to rebuild
     * CSS/caches, which causes fatal errors in the AJAX context before
     * wp_send_json_success() can run.
     */
    private function restoreSettingsSnapshot(): bool
    {
        {
            global $wpdb;
            $snapshot = get_option('deployguard_opts_pre_import', null);
            $created  = get_option(self::OPTS_CREATED_OPTION, null);
            if (is_array($snapshot) && !empty($snapshot)) {
                foreach ($snapshot as $name => $value) {
                    $wpdb->query(
                        $wpdb->prepare(
                            "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s",
                            $value,
                            $name
                        )
                    );
                    wp_cache_delete((string) $name, 'options');
                }
            }
            // Settings the import CREATED (absent before it ran) have no old
            // value to put back — undoing them means removing them, or a
            // rolled-back import leaves its new settings live (audit P4-L2).
            if (is_array($created)) {
                foreach ($created as $name) {
                    if (!is_string($name) || $name === '' || self::isOwnOption($name)) {
                        continue;
                    }
                    $wpdb->query(
                        $wpdb->prepare("DELETE FROM `{$wpdb->options}` WHERE option_name = %s", $name)
                    );
                    wp_cache_delete($name, 'options');
                }
            }
            if (is_array($snapshot) || is_array($created)) {
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete('notoptions', 'options');
                delete_option('deployguard_opts_pre_import');
                delete_option(self::OPTS_CREATED_OPTION);
            }
            delete_option(self::OPTS_OWNER_OPTION);

            return is_array($snapshot) || is_array($created);
        }
    }

    /**
     * Discards an import that finished ticking (package extracted, tmp tables
     * populated) but was never confirmed — the preview/"awaiting a decision"
     * window, before swap()/upsert() have touched anything live. Distinct from
     * rollback(): rollback() reverts already-applied live changes by swapping a
     * backup back in; cancel() simply throws away staged data that was never
     * applied at all, so there's nothing to revert on the live site.
     *
     * Previously this window had no on-demand cleanup at all — navigating away
     * left dgrd_tmp_* tables and the tmp directory to be swept only by
     * the hourly cron, hours to 24h+ later (see ImportCleanupHooks). The next
     * import's own init() (invalidateStagedTables()) is now also a guaranteed
     * cleanup point regardless, but this explicit call still means a cancelled
     * import doesn't leave debris sitting around in the meantime.
     */
    public function cancel(string $job_id): array
    {
        // Settings are written straight to wp_options while the import runs,
        // before the Preview — so discarding an import means putting them
        // back, not just dropping staged tables (audit P5-H1). Only for the
        // import that took the snapshot (a stale job cancelled from another
        // tab must not revert a different import's settings), only while its
        // state still exists, and never once anything has been applied: from
        // then on Rollback is the way back (swap() clears the owner).
        $settings_restored = false;
        if (get_option(self::OPTS_OWNER_OPTION, '') === $job_id
            && ImportState::load($job_id)->get() !== null
            && !(new TableSwapper())->hasPendingBackup()
        ) {
            $settings_restored = $this->restoreSettingsSnapshot();
            $this->rollbackCustomCss();
        }

        // cancel() is itself a lifecycle-ending operation (same category as
        // rollback()/tickDone()/swap() — see MaintenanceMode's docblock) but,
        // unlike those, is never wrapped by tick()'s own enable()/finally-disable()
        // bracket — it's invoked directly from ajax_cancel(), including as a
        // best-effort cleanup after a network-level failure (a reverse-proxy
        // 502/503/504) the client detected on its own. If the LAST tick before
        // the cancel was itself killed hard enough to skip its own finally block
        // (a PHP fatal, OOM, or the web server terminating a timed-out worker),
        // its .maintenance file is left stranded with nothing left to clear it —
        // disable() here is defensive cleanup for exactly that stray-file case.
        // endRestore() clears the continuous front-end-blocking flag, which
        // otherwise keeps blocking real visitors for up to its own 10-minute
        // self-expiry even though the admin already cancelled the restore.
        MaintenanceMode::disable();
        MaintenanceMode::endRestore();

        // Reuses the exact same immediate, no-age-gate table drop ExportManager
        // already relies on before a Full Backup — its gate condition
        // (deployguard_last_backup_timestamp empty) is guaranteed true here,
        // since that option is only ever set inside TableSwapper::swap()/
        // upsert(), neither of which has run yet at this point in the flow.
        // Passing $job_id limits the drop to staging tables THIS job owns (or
        // that nobody does) — cancelling a stale job from another tab must
        // not empty a different import that is waiting to be applied.
        (new ImportCleanupHooks())->sweepIfNoPendingRollback($job_id);

        // Same realpath() confinement ExportManager::cleanupJob() applies —
        // this is a RECURSIVE delete of a path built directly from a POSTed
        // job_id, and sanitize_text_field() (ImportAjax::ajax_cancel()) does
        // not strip '../'. ImportAjax also validates job_id's shape before
        // ever calling in here (ImportState::isValidId()), but this method has
        // no is_dir() pre-check of its own at all, so the confinement is
        // load-bearing here, not just defence in depth.
        $tmp_dir = $this->tmpDir($job_id);
        $anchor  = realpath(WP_CONTENT_DIR . '/deployguard-tmp');
        $real    = realpath($tmp_dir);
        if ($real && $anchor && strncmp($real, $anchor . DIRECTORY_SEPARATOR, strlen($anchor) + 1) === 0) {
            Fs::delete($tmp_dir, true);
        }

        // Same one-off-upload check tickDone()'s success path already does — never
        // delete a package restored directly from the Packages page (the admin's
        // actual saved backup), only a temporary upload made just for this attempt.
        // Previously this only happened on a SUCCESSFUL import; a cancelled/abandoned
        // one left its uploaded package in deployguard-imports/ indefinitely, since
        // nothing else ever swept that directory.
        $state        = ImportState::load($job_id);
        $data         = $state->get();
        $package_path = $data['job']['package_path'] ?? '';
        if ($package_path && file_exists($package_path) && $this->isTemporaryUpload($package_path)) {
            Fs::delete($package_path);
        }

        $state->delete();

        return ['settings_restored' => $settings_restored];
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
     *
     * Names with no row yet are recorded separately (OPTS_CREATED_OPTION):
     * the import is about to create them, and rollback() removes them again.
     * $source_prefix lets the one prefix-renamed option ({prefix}user_roles,
     * see SqlImporter::PREFIXED_OPTION_SUFFIXES) be looked up under the name
     * it will actually be written as on this site.
     */
    private function snapshotOptions(array $option_names, string $source_prefix = ''): void
    {
        if (empty($option_names)) {
            return;
        }
        global $wpdb;
        $option_names = array_values(array_unique(array_filter(array_map(
            static function ($name) use ($source_prefix, $wpdb) {
                if (!is_string($name) || $name === '') {
                    return '';
                }
                if ($source_prefix !== '' && $source_prefix !== $wpdb->prefix && $name === $source_prefix . 'user_roles') {
                    return $wpdb->prefix . 'user_roles';
                }
                return $name;
            },
            $option_names
        ), 'strlen')));
        $complete = true;
        $snapshot = [];
        // Chunked rather than one query with a placeholder per option name: a large
        // Selective export (WordPress Settings + Plugin + Other Settings combined) can carry
        // several thousand option names, and a single IN() with that many %s placeholders is a
        // realistic candidate to fail outright (packet size/memory/IN()-clause limits). That
        // failure was silent — get_results() on error just returns nothing, so the snapshot
        // saved as empty, and rollback()'s `!empty($snapshot)` guard then skipped restoring any
        // options at all, even though the rest of the rollback (posts/postmeta/etc.) succeeded.
        foreach (array_chunk($option_names, 300) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT option_name, option_value FROM `{$wpdb->options}` WHERE option_name IN ({$placeholders})",
                    ...$chunk
                ),
                ARRAY_A
            );
            if (!empty($wpdb->last_error)) {
                error_log('DeployGuard: snapshotOptions() chunk failed: ' . $wpdb->last_error);
                $complete = false;
            }
            foreach ((array) $rows as $row) {
                $snapshot[$row['option_name']] = $row['option_value'];
            }
        }
        update_option('deployguard_opts_pre_import', $snapshot, false);

        // If any lookup failed, "not in the snapshot" no longer means "did not
        // exist" — record nothing rather than risk deleting a real setting.
        $created = [];
        if ($complete) {
            foreach ($option_names as $name) {
                if (!array_key_exists($name, $snapshot) && !self::isOwnOption($name)) {
                    $created[] = $name;
                }
            }
        }
        update_option(self::OPTS_CREATED_OPTION, $created, false);
    }

    /** Settings a Selective import is about to create, so Rollback can remove them. */
    public const OPTS_CREATED_OPTION = 'deployguard_opts_created_by_import';

    /**
     * DeployGuard's own bookkeeping is never removed by a Rollback: the
     * rollback markers (deployguard_last_backup_*) are created AFTER the
     * snapshot, so a package naming one would otherwise have it deleted just
     * before TableSwapper::rollback() needs it.
     */
    private static function isOwnOption(string $name): bool
    {
        return strncmp($name, 'deployguard_', 12) === 0;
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
        // rollback (only tracks the exported dgrd_tmp_* tables, and the custom_css post isn't
        // one of them since it's applied here via direct SQL, not the normal row-merge path).
        $mods_key_for_snapshot = 'theme_mods_' . $stylesheet;
        // This runs after the options tick, so when the package carried this
        // theme's mods the row already holds the IMPORTED value. Taking that
        // as "before" made Rollback (rollbackCustomCss() runs after
        // restoreSettingsSnapshot()) write the import's theme mods back over
        // the correctly restored ones — the logo ID stayed the source's
        // (manual test P5-M4 step 6). The settings snapshot has the real
        // pre-import value whenever it covers this name.
        $settings_snapshot = get_option('deployguard_opts_pre_import', null);
        $mods_before       = is_array($settings_snapshot) && array_key_exists($mods_key_for_snapshot, $settings_snapshot)
            ? $settings_snapshot[$mods_key_for_snapshot]
            : $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $mods_key_for_snapshot));
        update_option('deployguard_customcss_pre_import', [
            'existed'     => (bool) $post_id,
            'post_id'     => $post_id,
            'content'     => $post_id ? (string) $wpdb->get_var(
                $wpdb->prepare("SELECT post_content FROM `{$wpdb->posts}` WHERE ID = %d", $post_id)
            ) : '',
            'created_id'  => 0,
            'mods_key'    => $mods_key_for_snapshot,
            'mods_before' => $mods_before,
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
     * After the postmeta tick completes, update dgrd_tmp_postmeta.post_id to use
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
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }

        $wpdb->query($this->buildRemapCaseUpdate($tmp_table, 'post_id', $id_remap)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see buildRemapCaseUpdate()'s docblock
    }

    /**
     * Builds a single `UPDATE table SET col = CASE col WHEN a THEN b ... END WHERE col
     * IN (...)` statement for an id_remap pass. MySQL evaluates the CASE expression
     * against each row's own pre-update value, so this correctly handles chained remaps
     * (one entry's dest_id equal to a different entry's source_id) in a single query —
     * no intermediate placeholder needed.
     *
     * Replaced the previous two-phase "swap to a negative placeholder, then to the real
     * destination id" approach, which relied on a negative sentinel never colliding with
     * a real id. That's true for the id itself, but every column this remaps
     * (wp_postmeta.post_id, wp_termmeta.term_id, wp_posts.post_parent,
     * wp_term_relationships.object_id/term_taxonomy_id) is `bigint UNSIGNED` in
     * WordPress's own core schema — outside strict SQL mode (common on shared/NAS-hosted
     * MySQL/MariaDB), `UPDATE ... SET col = -1` silently clamps to 0 instead of erroring.
     * Confirmed live via diagnostic logging: phase one reported rows_affected=24, phase
     * two (immediately after, querying for that same placeholder) reported
     * rows_affected=0 — every affected row was silently stranded at 0, never reaching
     * either its old or its real destination id. This is why a page created via the
     * "create as new page" collision path (a fresh, reassigned id) could end up with
     * none of its own postmeta.
     *
     * Every dynamic value this builds into the returned SQL string is either
     * (int)-cast ($id_remap's keys/values) or a hardcoded literal the caller
     * passes for $column (never variable/external input) — genuinely safe to
     * build as a plain string despite not going through $wpdb->prepare(),
     * which has no placeholder syntax for a dynamic CASE...WHEN...END list
     * anyway. Every $wpdb->query(...) call site below is scoped
     * phpcs:ignore'd against WordPress.DB.PreparedSQL.NotPrepared for exactly
     * this reason.
     *
     * @param array<int,int> $id_remap source id => dest id pairs
     */
    private function buildRemapCaseUpdate(string $tmp_table, string $column, array $id_remap): string
    {
        $case_parts = [];
        $ids        = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $case_parts[] = sprintf('WHEN %d THEN %d', (int) $source_id, (int) $dest_id);
            $ids[]        = (int) $source_id;
        }
        $case = "CASE `{$column}` " . implode(' ', $case_parts) . " ELSE `{$column}` END";
        $in   = implode(',', $ids);
        return "UPDATE `{$tmp_table}` SET `{$column}` = {$case} WHERE `{$column}` IN ({$in})";
    }

    /**
     * After the termmeta tick completes, update dgrd_tmp_termmeta.term_id to use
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
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }

        // See buildRemapCaseUpdate()'s docblock — a single CASE-based UPDATE, not the
        // previous two-phase negative-placeholder swap, which silently broke on this
        // column: wp_termmeta.term_id is `bigint UNSIGNED`.
        $wpdb->query($this->buildRemapCaseUpdate($tmp_table, 'term_id', $id_remap)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see buildRemapCaseUpdate()'s docblock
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
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }

        // See buildRemapCaseUpdate()'s docblock — a single CASE-based UPDATE, not the
        // previous two-phase negative-placeholder swap, which silently broke on this
        // column: wp_posts.post_parent is `bigint UNSIGNED`.
        $wpdb->query($this->buildRemapCaseUpdate($tmp_table, 'post_parent', $id_remap)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see buildRemapCaseUpdate()'s docblock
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
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }

        $meta_keys         = ['_et_body_layout_id', '_et_header_layout_id', '_et_footer_layout_id', '_et_template'];
        $placeholders_sql  = implode(',', array_fill(0, count($meta_keys), '%s'));

        // Two-phase remap via negative placeholders: a single pass of sequential
        // per-pair UPDATEs is unsafe when remap entries chain (one entry's dest_id
        // equal to a different entry's source_id) — phase one moves every source_id
        // to a placeholder no real id can collide with, phase two moves every
        // placeholder to its real destination id, so a chained pair can never be
        // double-remapped mid-pass. This target column (meta_value) is longtext/
        // varchar, storing the id as a STRING — unlike remapTmpPostmeta(), which
        // used to do the same thing against wp_postmeta.post_id itself (a real
        // `bigint UNSIGNED` COLUMN) and was switched to buildRemapCaseUpdate()'s
        // single CASE-based UPDATE after that two-phase form silently clamped a
        // negative placeholder to 0 outside strict SQL mode (see that method's own
        // docblock for the full incident). That failure mode is specific to a
        // numeric column's storage type — it doesn't apply to a text value holding
        // a stringified id, so two-phase remains correct and necessary here.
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
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }

        // Two-phase remap via negative placeholders: a single pass of sequential
        // per-pair UPDATEs is unsafe when remap entries chain (one entry's dest_id
        // equal to a different entry's source_id) — phase one moves every source_id
        // to a placeholder no real id can collide with, phase two moves every
        // placeholder to its real destination id, so a chained pair can never be
        // double-remapped mid-pass. This target column (meta_value) is longtext/
        // varchar, storing the id as a STRING — unlike remapTmpPostmeta(), which
        // used to do the same thing against wp_postmeta.post_id itself (a real
        // `bigint UNSIGNED` COLUMN) and was switched to buildRemapCaseUpdate()'s
        // single CASE-based UPDATE after that two-phase form silently clamped a
        // negative placeholder to 0 outside strict SQL mode (see that method's own
        // docblock for the full incident). That failure mode is specific to a
        // numeric column's storage type — it doesn't apply to a text value holding
        // a stringified id, so two-phase remains correct and necessary here.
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
     * Fix up nav menu items' link targets (_menu_item_object_id postmeta) AND their
     * position in the menu's hierarchy (_menu_item_menu_item_parent postmeta) after a remap.
     *
     * A menu item's target is stored as postmeta, not a foreign key: _menu_item_object_id
     * holds the target's ID, and a SIBLING row _menu_item_type says what kind of ID it is —
     * 'post_type' (a post/page ID, remapped via $id_remap, same map
     * remapFeaturedImageReferences()/remapDiviTemplateReferences() already use) or 'taxonomy'
     * (a term ID, remapped via $flat_term_id_remap instead — a DIFFERENT ID space entirely).
     * 'custom' (a manually-typed URL menu item) has no ID reference at all and is untouched.
     * Without this, a menu item pointing at a post that collided with existing destination
     * content and got a fresh ID via ConflictResolver would keep pointing at the old,
     * no-longer-correct (or now unrelated) ID — exactly the "menu doesn't match the imported
     * pages" symptom from a renamed-page-with-unchanged-ID re-sync.
     *
     * _menu_item_menu_item_parent is a SEPARATE reference, on the CHILD item, holding its
     * PARENT item's own post ID — this is how WordPress builds a dropdown/nested menu at
     * all (Walker_Nav_Menu matches this value against other items' actual post IDs; no
     * match means "top-level", not an error). It's a post ID reference regardless of the
     * CHILD's own _menu_item_type (a 'custom' child can still be nested under a 'post_type'
     * parent, or vice versa), so — unlike _menu_item_object_id above — it's remapped via
     * $id_remap unconditionally, with no type-based branching. Reported live: "some of the
     * new items added under Courses lost their position in the menu ... the page links
     * ended up outside of the courses menu level" — root-caused against the real reported
     * package: it has TWO separate "Courses" parent items (both type=post_type, targeting
     * the same page, a leftover WordPress duplicate from menu editing on the source site,
     * confirmed harmless in itself), each with its own distinct set of children. Whichever
     * one's OWN post ID happened to collide with unrelated content on the destination (far
     * more likely on a real, long-established production site than on a small test site —
     * exactly why this surfaced on a live Hostinger import, not earlier NAS testing) got
     * silently reassigned a fresh ID by ConflictResolver — and since nothing remapped its
     * children's _menu_item_menu_item_parent value to match, every one of THOSE children
     * lost their parent link and fell to the top level, while the OTHER "Courses" item's
     * children (whose parent's ID never changed) stayed correctly nested throughout.
     *
     * Must run after BOTH $id_remap (from posts) and $flat_term_id_remap (from terms) are
     * fully populated — the tick sequence resolves terms/term_taxonomy/termmeta AFTER
     * postmeta, so this can't run at the same point remapTmpPostmeta()/
     * remapFeaturedImageReferences() do; it runs alongside remapTmpTermMeta() instead, once
     * every earlier tick this depends on has completed.
     *
     * @param string         $job_id
     * @param array<int,int> $id_remap           source post_id => dest post_id pairs
     * @param array<int,int> $flat_term_id_remap source term_id => dest term_id pairs (flattened
     *                                            across taxonomies — see termmeta's own remap call)
     */
    private function remapMenuItemObjectReferences(string $job_id, array $id_remap, array $flat_term_id_remap): void
    {
        if (empty($id_remap) && empty($flat_term_id_remap)) {
            return;
        }
        global $wpdb;
        $tmp_table = $wpdb->prefix . TableSwapper::TMP_PREFIX . 'postmeta';
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }

        // For each menu item post_id, look up its _menu_item_type so we know which remap
        // map (if any) applies to that specific item's _menu_item_object_id value — a plain
        // "remap every _menu_item_object_id value found in either map" would be wrong, since
        // post_ids and term_ids are different, overlapping-by-coincidence ID spaces.
        $type_rows = $wpdb->get_results(
            "SELECT post_id, meta_value FROM `{$tmp_table}` WHERE meta_key = '_menu_item_type'",
            ARRAY_A
        );
        if (empty($type_rows)) {
            return;
        }

        $post_type_item_ids = [];
        $taxonomy_item_ids  = [];
        foreach ($type_rows as $row) {
            if ($row['meta_value'] === 'post_type') {
                $post_type_item_ids[] = (int) $row['post_id'];
            } elseif ($row['meta_value'] === 'taxonomy') {
                $taxonomy_item_ids[] = (int) $row['post_id'];
            }
        }

        $this->remapMenuItemObjectIdsForMap($tmp_table, $post_type_item_ids, $id_remap);
        $this->remapMenuItemObjectIdsForMap($tmp_table, $taxonomy_item_ids, $flat_term_id_remap);
        $this->remapMenuItemParentIds($tmp_table, $id_remap);
    }

    /**
     * Remap _menu_item_menu_item_parent — see remapMenuItemObjectReferences()'s own
     * docblock for the full incident this fixes. Not scoped to a specific subset of item
     * post_ids the way remapMenuItemObjectIdsForMap() is for _menu_item_object_id (that
     * scoping exists there only to keep post-ID-space and term-ID-space remaps from
     * colliding on the same meta_key) — every row using THIS meta_key is, by WordPress's
     * own convention, always a nav menu item's parent reference, in the post ID space,
     * regardless of the child's own _menu_item_type.
     */
    private function remapMenuItemParentIds(string $tmp_table, array $id_remap): void
    {
        if (empty($id_remap)) {
            return;
        }
        global $wpdb;

        // Same two-phase remap via negative placeholders as remapMenuItemObjectIdsForMap()
        // — see that method's own docblock for why a single sequential pass is unsafe when
        // remap entries chain (one entry's dest_id equal to a different entry's source_id).
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_remap as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d
                 WHERE meta_key = '_menu_item_menu_item_parent' AND meta_value = %s",
                $placeholder, (string) $source_id
            ));
        }
        foreach ($id_remap as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d
                 WHERE meta_key = '_menu_item_menu_item_parent' AND meta_value = %s",
                (int) $dest_id, (string) $placeholder_of[$source_id]
            ));
        }
    }

    /**
     * Shared remap pass for one _menu_item_object_id subset (post_type items or taxonomy
     * items — see remapMenuItemObjectReferences()), scoped to just those menu items' own
     * post_ids so a coincidental value match on an unrelated menu item's target can never
     * be touched by the wrong map.
     *
     * @param string         $tmp_table
     * @param int[]          $item_post_ids The tmp-table post_ids of menu items in this subset.
     * @param array<int,int> $id_map        source ID => dest ID pairs for this subset's ID space.
     */
    private function remapMenuItemObjectIdsForMap(string $tmp_table, array $item_post_ids, array $id_map): void
    {
        if (empty($item_post_ids) || empty($id_map)) {
            return;
        }
        global $wpdb;
        $item_placeholders = implode(',', array_fill(0, count($item_post_ids), '%d'));

        // Two-phase remap via negative placeholders: a single pass of sequential
        // per-pair UPDATEs is unsafe when remap entries chain (one entry's dest_id
        // equal to a different entry's source_id) — phase one moves every source_id
        // to a placeholder no real id can collide with, phase two moves every
        // placeholder to its real destination id, so a chained pair can never be
        // double-remapped mid-pass. This target column (meta_value) is longtext/
        // varchar, storing the id as a STRING — unlike remapTmpPostmeta(), which
        // used to do the same thing against wp_postmeta.post_id itself (a real
        // `bigint UNSIGNED` COLUMN) and was switched to buildRemapCaseUpdate()'s
        // single CASE-based UPDATE after that two-phase form silently clamped a
        // negative placeholder to 0 outside strict SQL mode (see that method's own
        // docblock for the full incident). That failure mode is specific to a
        // numeric column's storage type — it doesn't apply to a text value holding
        // a stringified id, so two-phase remains correct and necessary here.
        $placeholder    = 0;
        $placeholder_of = [];
        foreach ($id_map as $source_id => $dest_id) {
            $placeholder--;
            $placeholder_of[$source_id] = $placeholder;
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d
                 WHERE meta_key = '_menu_item_object_id' AND meta_value = %s AND post_id IN ({$item_placeholders})",
                array_merge([$placeholder, (string) $source_id], $item_post_ids)
            ));
        }
        foreach ($id_map as $source_id => $dest_id) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$tmp_table}` SET meta_value = %d
                 WHERE meta_key = '_menu_item_object_id' AND meta_value = %s AND post_id IN ({$item_placeholders})",
                array_merge([(int) $dest_id, (string) $placeholder_of[$source_id]], $item_post_ids)
            ));
        }
    }

    /**
     * After the term_relationships tick completes, update dgrd_tmp_term_relationships so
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
        if (!$this->helper->tableExists($tmp_table)) {
            return;
        }
        // See buildRemapCaseUpdate()'s docblock — a single CASE-based UPDATE per column,
        // not the previous two-phase negative-placeholder swap, which silently broke on
        // both these columns: wp_term_relationships.object_id and .term_taxonomy_id are
        // both `bigint UNSIGNED`. Each column's CASE is independent (they never interact),
        // so the "two themes' term_relationships got cross-wired" chaining hazard the old
        // per-pair loop was vulnerable to doesn't apply here either — CASE evaluates every
        // row against its own pre-update value in one pass, regardless of column.
        if (!empty($id_remap)) {
            $wpdb->query($this->buildRemapCaseUpdate($tmp_table, 'object_id', $id_remap)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see buildRemapCaseUpdate()'s docblock
        }
        if (!empty($tt_remap)) {
            $wpdb->query($this->buildRemapCaseUpdate($tmp_table, 'term_taxonomy_id', $tt_remap)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see buildRemapCaseUpdate()'s docblock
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

    /**
     * Merges partial ambiguous-term-collision diagnostic entries (SqlImporter::
     * getNewTerms(), via ConflictResolver::getNewTerms()) into an existing
     * accumulator. Unlike mergeTaxonomyMap() above (which only needs a shallow
     * per-taxonomy union), an entry for the same [taxonomy][source_term_id] must be
     * combined field-by-field, not replaced wholesale — resolveTerm() (terms tick)
     * and resolveTermTaxonomy() (term_taxonomy tick) populate different fields of
     * the SAME entry for a term whose term_id AND term_taxonomy_id both collided,
     * and a later tick's partial must not clobber fields an earlier tick already set.
     *
     * @param array<string,array<int,array>> $existing
     * @param array<string,array<int,array>> $partial
     * @return array<string,array<int,array>>
     */
    private function mergeNewTerms(array $existing, array $partial): array
    {
        foreach ($partial as $taxonomy => $entries) {
            foreach ($entries as $source_id => $entry) {
                $existing[$taxonomy][$source_id] = array_merge(
                    $existing[$taxonomy][$source_id] ?? [],
                    $entry
                );
            }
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
            if (!$this->helper->tableExists($tmp_table)) {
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
            $incoming  = $this->helper->tableExists($terms_tmp)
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

    /**
     * Pro option "Back up the plugins and themes this import replaces"
     * (2026-11-15). Before a Selective import writes any plugin/theme file,
     * each one the package will overwrite that is installed here gets a normal
     * pre-update style backup (ExportManager::createPreImportBackup(): listed
     * under Packages > Automatic Backups, restorable with the Import Wizard or
     * the standalone installer) — one item per tick, within time limits.
     * Rollback does not restore files; the finished screen lists the backups.
     *
     * A backup that fails stops the import here, before any file has been
     * written, and cancel() puts back the settings already imported — the user
     * asked not to have files replaced without a copy.
     */
    private function tickPreImportBackup(ImportState $state, array $data, string $tick): array
    {
        $progress = (int) ($data['progress'] ?? 0);
        if (!isset($data['pre_import_backup_queue'])) {
            $queue = $this->preImportBackupQueue((array) ($data['manifest'] ?? []));
            $state->update(['pre_import_backup_queue' => $queue, 'pre_import_backups' => [], 'pre_import_backup_done' => $queue === [], 'next_tick' => $tick]);
            return ['tick' => $tick, 'done' => false, 'progress' => $progress, 'next_tick' => $tick,
                    'message' => $queue === []
                        ? 'Nothing installed here will be replaced, so no backup is needed.'
                        : sprintf('Backing up %d installed plugin(s)/theme(s) this import replaces…', count($queue))];
        }

        $queue = (array) $data['pre_import_backup_queue'];
        $item  = array_shift($queue);
        $label = ($item['type'] === 'plugin' ? 'plugin ' : 'theme ') . $item['slug'];
        $bundle = !empty($data['job']['backup_bundle_plugin_files']);
        $result = (new ExportManager())->createPreImportBackup($item['type'], $item['slug'], $bundle);
        if (!$result['ok']) {
            $this->cancel($state->id());
            return ['error' => sprintf('Could not back up the %s before replacing it, so the import was stopped and nothing was replaced. Settings it had already imported were put back. Try again, or untick "Back up the plugins and themes this import replaces".', $label), 'done' => true];
        }
        $made   = (array) ($data['pre_import_backups'] ?? []);
        $made[] = ['type' => $item['type'], 'slug' => $item['slug'], 'package' => $result['package']];
        $state->update(['pre_import_backup_queue' => $queue, 'pre_import_backups' => $made, 'pre_import_backup_done' => $queue === [], 'next_tick' => $tick]);
        return ['tick' => $tick, 'done' => false, 'progress' => $progress, 'next_tick' => $tick,
                'message' => sprintf('Backed up the %s', $label)];
    }

    /**
     * The installed plugins and themes this package will overwrite: its bundled
     * plugins and its WordPress.org downloads (both replace the folder), and
     * its themes — as the wizard narrowed them (the manifest is the user's
     * filtered copy). Not-installed ones are new, so there's nothing to keep;
     * DeployGuard itself is never backed up this way (see PluginDirs).
     *
     * @return array<int, array{type:string, slug:string}>
     */
    private function preImportBackupQueue(array $manifest): array
    {
        $content = (array) ($manifest['content'] ?? []);
        $queue   = [];
        if (!empty($content['include_plugins'])) {
            $slugs = array_merge((array) ($content['plugin_slugs'] ?? []), array_keys((array) ($content['plugins_from_repo'] ?? [])));
            foreach (ExportManager::pluginInfo(array_values(array_unique($slugs))) as $p) {
                // This copy's own folder, plus every other DeployGuard copy's
                // folder (old name, free, Freemius "-premium").
                if (!\DeployGuard\Export\PluginDirs::isDeployGuardSlug((string) $p['slug'])) {
                    $queue[] = ['type' => 'plugin', 'slug' => $p['slug']];
                }
            }
        }
        if (!empty($content['include_themes'])) {
            foreach (ExportManager::themeInfo((array) ($content['theme_slugs'] ?? [])) as $t) {
                $queue[] = ['type' => 'theme', 'slug' => $t['slug']];
            }
        }
        return $queue;
    }

    /** Finished-screen note listing the pre-import backups made (if any). */
    private function preImportBackupNotes(array $data): array
    {
        $made = (array) ($data['pre_import_backups'] ?? []);
        if ($made === []) {
            return [];
        }
        $names = array_map(static fn($b) => $b['slug'], $made);
        return [sprintf('Backed up before this import replaced them: %s. Rollback does not put files back; to restore one, use Packages > Automatic Backups.', implode(', ', $names))];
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

    /**
     * Human-readable label for a sql_* tick's own progress message — see tickSql()'s
     * not-done branch. Falls back to the raw table name for anything unlisted.
     */
    private function tableLabel(string $table): string
    {
        $labels = [
            'posts'              => 'posts',
            'postmeta'           => 'post metadata',
            'terms'              => 'terms',
            'term_taxonomy'      => 'term taxonomy',
            'term_relationships' => 'term relationships',
            'termmeta'           => 'term metadata',
            'options'            => 'settings',
        ];
        return $labels[$table] ?? $table;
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
            'restore_plugin_repo_download' => 78,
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
