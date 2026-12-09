<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

use DeployGuard\Filesystem\Fs;
use DeployGuard\Import\MaintenanceMode;
use DeployGuard\Options\OptionsWhitelist;
use DeployGuard\Runtime\ServerLimits;
use DeployGuard\Sql\TableHelper;

/**
 * Orchestrates both export modes via AJAX ticks.
 *
 * SELECTIVE tick sequence:
 *   sql_posts → sql_postmeta → sql_terms → sql_term_taxonomy
 *   → sql_term_relationships → sql_termmeta → sql_options → [media_scan → media_batch(×N) →] manifest → done
 *
 * FULL BACKUP tick sequence:
 *   sql_table (repeats per table) → files_scan → files_batch (repeats) → manifest → done
 *   (Database Only mode skips straight from sql_table to manifest — see
 *   tickFullSqlTable()'s $job->database_only branch.)
 *
 * Assumption: every tick method is idempotent-safe to re-run with the same
 * ExportState (a client retry must not duplicate rows/progress) and always
 * writes its file(s) under tmpDirForJob($job_id), which tickManifest() later
 * zips up via its own hardcoded per-file list — see the note on
 * ManifestBuilder for why that list and this one must be kept in sync by hand.
 *
 * Direct, uncached $wpdb queries throughout (related-media cross-referencing,
 * post-type/table counts for the scan preview) — bulk ID-list lookups against
 * arbitrary post types/tables with no WP_Query equivalent that wouldn't mean
 * one API call per row (see the per-call phpcs:ignore comments further down
 * for the ones with a genuinely dynamic placeholder count, which additionally
 * trip the static ReplacementsWrongNumber/InterpolatedNotPrepared checks).
 * createSyncBackup()'s ServerLimits::raiseTimeLimit(300) call (the synchronous,
 * non-tick-loop backup path used from upgrader_pre_install) is the same "a
 * mid-request timeout half-finishing a backup is worse than the lint"
 * reasoning as TableSwapper's own two raise attempts — see
 * DeployGuard\Runtime\ServerLimits for why this is now a verified raise
 * rather than a blind @set_time_limit(). error_log() calls are genuine
 * tick-failure/backup-creation-failure logging this tool needs to survive
 * regardless of WP_DEBUG.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.DevelopmentFunctions.error_log_error_log
class ExportManager
{
    // System-zip batching (runSystemZipExecBatch()) — every mode's system-zip
    // archiving now goes through this, not just what "Chunked Build" used to
    // gate. Unlike a
    // chunked PHP loop, which owns its own control flow and can check the clock
    // between units of work, a single exec() call can't be interrupted mid-command
    // — the batch size must be decided BEFORE the work starts. File count is a bad
    // predictor here (a batch of small PHP files vs. a batch of JPEGs can differ
    // ~100x in zip time for the same file count); bytes predict within ~2-3x. So
    // this adapts a BYTE budget toward a target duration using the previous
    // batch's own measured elapsed time, rather than using a fixed count (like
    // FileExporter::FILES_PER_BATCH) or a wall-clock loop budget (like
    // SqlExporter::CHUNK_SIZE's $maxSeconds) the way the rest of this codebase's
    // chunking does — neither of those patterns fits a single uninterruptible
    // shell call. Damped scaling (grow ≤2x, shrink ≤4x per batch) avoids
    // oscillating wildly on a run of incompressible files (e.g. video).
    const ZIP_EXEC_TARGET_SECONDS         = 5.0;
    const ZIP_EXEC_INITIAL_BYTES_PER_BATCH = 67108864;  // 64 MB — conservative; tick 1 runs blind
    const ZIP_EXEC_MIN_BYTES_PER_BATCH     = 8388608;   // 8 MB
    const ZIP_EXEC_MAX_BYTES_PER_BATCH     = 536870912; // 512 MB
    // Secondary cap for the many-tiny-files case, where per-file/per-line overhead
    // (not bytes) dominates and the byte budget alone would under-predict.
    const ZIP_EXEC_MAX_FILES_PER_BATCH = 5000;
    // Safety valve, not an expected limit — a single job legitimately needing more
    // than this many batches suggests something's gone wrong elsewhere.
    const ZIP_EXEC_MAX_BATCHES = 2000;

    private SqlExporter     $exporter;
    private ManifestBuilder $manifest_builder;
    private TableHelper     $table_helper;

    public function __construct()
    {
        \DeployGuard\Sql\SqlMode::ensureBackslashEscapes();
        $this->exporter         = new SqlExporter();
        $this->manifest_builder = new ManifestBuilder();
        $this->table_helper     = new TableHelper();
    }

    /**
     * Build a FileExporter configured with the job's excluded extensions.
     * Created per-call so the job's choices are always reflected.
     */
    private function makeFileExporter(
        ExportJob $job,
        array $extra_patterns = [],
        array $top_level_excludes = [],
        bool $exclude_top_level_files = false,
        array $exact_excludes = [],
        bool $exclude_folders_relative_to_wp_content = false
    ): FileExporter {
        $patterns = array_map(function (string $ext): string {
            $ext = ltrim(trim($ext), '.');
            return $ext !== '' ? ('*.' . $ext) : '';
        }, $job->exclude_extensions ?: []);

        // A bare name (e.g. 'plugins') from a manual custom-path entry is
        // intentionally left to match ANYWHERE in the tree — that's the whole
        // point of letting an admin type a free-text fragment. A value that
        // already contains a '/' (e.g. 'wp-content/cache', from the Exclude
        // Folders grid picker — see ExportAjax::ajax_list_wp_dirs()) is a
        // specific known location, not a fragment, and needs anchoring rather
        // than the bare value's match-anywhere '*/' + folder + '/*' shape.
        //
        // Crucially, Excludes::pathMatches() anchors the WHOLE compiled
        // pattern to the path FileExporter checks it against, and that path
        // is always relative to whichever directory this exporter is walked
        // against ($base in FileExporter::classifyEntry()) — never the WP
        // root. For the 'files/wp-content/' scan pass (resolveScanFileExporter()),
        // $base IS WP_CONTENT_DIR itself, so a relative path there NEVER
        // contains the literal substring "wp-content/" — a pattern built as
        // '*/wp-content/cache/*' can therefore never match anything during
        // that walk, no matter what's checked. $exclude_folders_relative_to_wp_content
        // (true only for that one call site) strips the redundant prefix and
        // anchors the pattern to THIS base instead ('/cache/*'), which is
        // what actually needs to match. Every other caller (the ABSPATH-rooted
        // 'files/core/' pass — where wp-content is dedupe-excluded at the top
        // level anyway — and the whole-root size estimate in scan(), which
        // walks wp-content as part of the same ABSPATH tree) keeps the fuller
        // value and anchors from the root instead ('/wp-content/cache/*'),
        // which both matches correctly there AND (unlike the old '*/'-prefixed
        // form) can no longer also match a sibling WordPress install's own
        // nested wp-content folder elsewhere in the tree.
        foreach ($job->exclude_folders as $folder) {
            $folder = trim($folder, '/\\ ');
            if ($folder === '') {
                continue;
            }
            if (strpos($folder, '/') === false) {
                // Bare name: a root-section grid entry or a manually-typed
                // free-text fragment — both intentionally match anywhere.
                $patterns[] = '*/' . $folder . '/*';
                continue;
            }
            if ($exclude_folders_relative_to_wp_content && strncmp($folder, 'wp-content/', 11) === 0) {
                $rest = substr($folder, 11);
                if ($rest !== '') {
                    $patterns[] = '/' . $rest . '/*';
                }
                continue;
            }
            $patterns[] = '/' . $folder . '/*';
        }

        return new FileExporter(array_filter(array_merge($patterns, $extra_patterns)), $top_level_excludes, $exclude_top_level_files, $exact_excludes);
    }

    /**
     * WordPress's own core FOLDERS (wp-admin/wp-includes) are the one thing
     * "Include Core" still gates at the folder level — everything else at the
     * WordPress root is always scanned regardless (see resolveBackupDirs()).
     * Returned as exact top-level names (see FileExporter's $top_level_excludes),
     * not glob patterns — a glob like '*\/wp-admin/*' would also match a sibling
     * WordPress install's own wp-admin subfolder nested elsewhere in the tree,
     * which is real content that must NOT be discarded.
     *
     * The loose FILES WordPress core ships at the root alongside these two
     * folders (index.php, wp-login.php, wp-config.php, etc.) are handled
     * separately, by resolveScanFileExporter()/scan() passing
     * FileExporter's blanket $exclude_top_level_files flag instead of a
     * hand-maintained name list — a non-WordPress root-level FILE isn't a
     * realistic scenario the way a non-WordPress root-level FOLDER (e.g. a
     * sibling subdomain install) is, so "every loose file at the root" is a
     * simpler and more robust rule than trying to enumerate WordPress's own
     * file set (which would need to track new files across WP releases).
     *
     * Single source of truth for the folder list, used both by the unified
     * scan-size estimate and by resolveScanFileExporter()'s per-target
     * archiving pass, so they can never diverge on what counts as excluded.
     */
    private function coreFolderTopLevelExcludes(ExportJob $job): array
    {
        return $job->include_core ? [] : ['wp-admin', 'wp-includes'];
    }

    /**
     * Resolves which FileExporter to use for a given full-backup scan dir/prefix
     * pair. For the 'files/core/' (WordPress root) pass, this dedupes wp-content
     * (already captured separately under 'files/wp-content/', so it must NOT be
     * double-counted in this per-target archiving pass — unlike the unified
     * scan-size estimate in scan(), which deliberately does its own single
     * whole-root walk instead of calling this, precisely so it isn't split
     * across two dirs_to_scan entries the same way) and, when include_core is
     * off, also excludes wp-admin/wp-includes (coreFolderTopLevelExcludes()) and
     * every loose root-level file (FileExporter's $exclude_top_level_files).
     * The wp-content dedup itself is an exact top-level-only exclusion (see
     * FileExporter's $top_level_excludes) rather than a glob pattern, so a
     * sibling WordPress install's own nested wp-content folder — real content —
     * is never mistaken for the site's own top-level one. Any other prefix
     * passes through $default unchanged, except 'files/wp-content/' — see the
     * "Include Plugin Files" branch below.
     */
    private function resolveScanFileExporter(ExportJob $job, string $dir, string $prefix, FileExporter $default, ?string $image_size_excludes_file = null): FileExporter
    {
        // "Include Plugin Files" unchecked: job->plugins_from_repo (decided once,
        // at init() time — see resolvePluginRepoAvailability()) lists the plugin
        // slugs confirmed re-fetchable from WordPress.org; exclude just those
        // directories from the wp-content walk, leaving mu-plugins, drop-ins,
        // themes, and any plugin NOT on that list (custom/commercial/unarchived
        // version) to be scanned and included as real files exactly as today.
        if ($prefix === 'files/wp-content/') {
            // '/cache/*' — anchored to THIS walk's own base (WP_CONTENT_DIR),
            // not '*/wp-content/cache/*' the way FileExporter::DEFAULT_EXCLUDES
            // used to carry this same built-in default. That form was
            // completely dead here: this pass's relative paths are already
            // inside wp-content, so they can never contain the literal
            // substring "wp-content/" for the pattern to match against (see
            // makeFileExporter()'s own docblock for the identical bug already
            // fixed there for the user-facing Exclude Folders picker — this is
            // the same class of bug in the plugin's own hardcoded default,
            // previously missed since it lives in a different file). The
            // 'files/core/' pass never reaches wp-content content at all (it's
            // excluded at the top level below), so this is the ONLY place
            // wp-content/cache can actually be excluded from a Full Backup —
            // worth doing unconditionally, not just when the user's own
            // Exclude Folders picker happens to have it checked, since a
            // populated cache directory (WP Rocket/LiteSpeed/W3TC/etc.) can be
            // hundreds of thousands of constantly-churning files that both
            // inflate a backup with pure regenerable junk and, on a chunked
            // scan spanning many ticks, are exactly the kind of mid-scan
            // directory churn that confuses the scan's own resume cursor.
            $extra_patterns = ['/cache/*'];
            if (!empty($job->plugins_from_repo)) {
                $extra_patterns = array_merge($extra_patterns, $this->pluginExcludePatterns($job->plugins_from_repo));
            }
            // Chunked scan calls this once PER TICK (potentially hundreds of
            // times on a large site) — passing $image_size_excludes_file (a
            // path computed ONCE by tickFilesScanChunked()'s bootstrap block)
            // avoids re-running the whole-media-library query and re-unserializing
            // every attachment's metadata on every single tick, which was
            // confirmed during review to risk OOM/timeout on a large library.
            // The unchunked tickFilesScan() path calls this once per dir (two
            // calls total for a whole export), where recomputing fresh really
            // is cheap enough not to bother caching — it never passes this param.
            if ($job->include_image_sizes) {
                $exact_excludes = [];
            } elseif ($image_size_excludes_file !== null) {
                $exact_excludes = file_exists($image_size_excludes_file)
                    ? file($image_size_excludes_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
                    : [];
            } else {
                $exact_excludes = $this->resolveGeneratedSizeExcludeSet();
            }
            // Never falls back to $default here (unlike every other branch in
            // this method) — $default was built generically by makeFileExporter($job)
            // with no base context, so any wp-content-prefixed exclude-folder
            // value in it would be anchored wrong for this specific walk (see
            // makeFileExporter()'s own docblock on $exclude_folders_relative_to_wp_content).
            // This walk is always rooted at WP_CONTENT_DIR itself, so it always
            // needs its own exporter built with that flag on, even when there
            // are no extra plugin-repo/image-size exclusions to add.
            return $this->makeFileExporter($job, $extra_patterns, [], false, $exact_excludes, true);
        }

        // Media Files mode (media_backup) — its scan is rooted directly at the
        // uploads dir (see resolveBackupDirs()), so exclude paths need to be
        // bare uploads-relative (resolveGeneratedSizeRelPaths()), not the
        // wp-content-relative shape the 'files/wp-content/' branch above uses.
        if ($prefix === 'uploads/') {
            if ($job->include_image_sizes) {
                return $default;
            }
            $exact_excludes = $image_size_excludes_file !== null
                ? (file_exists($image_size_excludes_file) ? file($image_size_excludes_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] : [])
                : $this->resolveGeneratedSizeRelPaths();
            if (empty($exact_excludes)) {
                return $default;
            }
            return $this->makeFileExporter($job, [], [], false, $exact_excludes);
        }

        if ($prefix !== 'files/core/') {
            return $default;
        }

        $top_level = $this->coreFolderTopLevelExcludes($job);
        $extra     = [];

        $wpc_abs  = rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/');
        $dir_norm = rtrim(str_replace('\\', '/', $dir), '/');
        if (strpos($wpc_abs . '/', $dir_norm . '/') === 0) {
            $wpc_rel = substr($wpc_abs, strlen($dir_norm) + 1);
            if (strpos($wpc_rel, '/') === false) {
                // Common case: WP_CONTENT_DIR is a direct child of $dir.
                $top_level[] = $wpc_rel;
            } else {
                // Rare: WP_CONTENT_DIR overridden to a nested location. Falls back to
                // a glob pattern, which can't be exactly anchored the way a single
                // top-level name can — an acceptable residual risk for a setup this
                // unusual, versus the common single-segment case above.
                $extra[] = '*/' . $wpc_rel;
                $extra[] = '*/' . $wpc_rel . '/*';
            }
        }

        // $top_level is only ever empty when include_core is true (see
        // coreFolderTopLevelExcludes()), so reaching here with both empty
        // already implies include_core is on and there's nothing to exclude.
        if (empty($extra) && empty($top_level)) {
            return $default;
        }
        return $this->makeFileExporter($job, $extra, $top_level, !$job->include_core);
    }

    /**
     * "Include Plugin Files" unchecked: checks every installed plugin against
     * WordPress.org's plugin_information API and returns which ones can be
     * safely excluded from the file scan (their EXACT installed version is
     * still archived there — the installer re-downloads it on restore
     * instead) versus which should stay as real files.
     *
     * Shares its version-resolution decision with ReinstallAjax.php via
     * PluginVersionResolver — the "exact version no longer archived" case is
     * handled in exactly one place, not reimplemented per caller.
     *
     * One request per installed plugin (api.wordpress.org), sent in parallel
     * batches and cached per plugin by PluginRepoLookup — still a real
     * wall-clock cost on a slow server, which is why the UI suggests
     * ticking "Include Plugin Files" there. On top of that per-plugin cache
     * the whole-site result is cached here in a short-lived transient:
     * scan() (the Export Wizard's preview) and init() (when the export
     * actually starts) both call this method, and without caching, a normal
     * "scan, then click start" flow would pay this network cost TWICE in a
     * row. 5 minutes is long enough to cover that flow but short enough that
     * installing/removing a plugin mid-flow can't leave a stale answer for
     * long — and even a stale answer is low-risk: anything not confirmed
     * fetchable just falls back to being included as real files, never lost.
     *
     * DeployGuard's own plugin is never a candidate here — inherited for free
     * from PluginDirs::all()'s own hard self-exclusion (same reasoning as
     * AutoUpdateHooks postponing DeployGuard's own auto-update while a job runs):
     * replacing DeployGuard's own files while its own AJAX tick loop is
     * mid-restore risks a later tick loading a half-written copy of itself.
     * So DeployGuard's plugin is always backed up as real files, regardless
     * of "Include Plugin Files", and never re-downloaded by the installer.
     *
     * @param string[] $only_slugs   Empty = every installed plugin (full_backup's
     *        own use). Non-empty = check only these slugs (Plugin Backup mode,
     *        via its own $plugin_backup_slugs, gated the same as full_backup
     *        by the shared $include_plugin_files flag) —
     *        narrower and typically cheap enough not to need the transient
     *        cache below, which is scoped to the all-slugs/installed-mode
     *        case only so the two call shapes can never collide.
     * @param string   $version_mode 'installed' (pin to whatever's currently
     *        installed — full_backup's only mode) or 'latest' (always resolve
     *        to whatever WordPress.org currently serves, regardless of what's
     *        installed here — Plugin Backup's own opt-in switch).
     * @return array{fetchable: array<string,array{version:string,download_url:string,name:string}>, warnings: string[]}
     */
    private function resolvePluginRepoAvailability(array $only_slugs = [], string $version_mode = 'installed'): array
    {
        $use_cache = empty($only_slugs) && $version_mode === 'installed';
        if ($use_cache) {
            $cached = get_transient('deployguard_plugin_repo_availability');
            if (is_array($cached) && isset($cached['fetchable'], $cached['warnings'])) {
                return $cached;
            }
        }

        $all = PluginDirs::all();
        if (!empty($only_slugs)) {
            $all = array_intersect_key($all, array_flip($only_slugs));
        }

        $fetchable = [];
        $warnings  = [];

        // One parallel, per-plugin-cached pass instead of a blocking
        // plugins_api() call per plugin — see PluginRepoLookup's docblock for
        // why (a 47-plugin site took longer than a 60s gateway timeout).
        $installed_versions = [];
        foreach ($all as $slug => $info) {
            $installed_versions[$slug] = $info['version'];
        }
        $lookups = PluginRepoLookup::resolveAll($installed_versions, $version_mode);

        foreach ($all as $slug => $info) {
            $installed_version = $info['version'];
            $resolved = $lookups[$slug] ?? ['on_repo' => false, 'download_url' => null, 'version' => null];
            if ($resolved['download_url'] !== null) {
                $fetchable[$slug] = [
                    'version'      => $resolved['version'] ?? $installed_version,
                    'download_url' => $resolved['download_url'],
                    'name'         => $info['name'],
                ];
            } elseif ($resolved['on_repo']) {
                // Hosted on WordPress.org, but this exact version is no longer
                // archived there (an old site, or a pruned version) — the
                // "dead link" case. Falls back to including real files rather
                // than silently installing a different version on restore.
                // Never fires in 'latest' mode — there's no specific version
                // being pinned there to go missing.
                $warnings[] = sprintf(
                    'Plugin "%s" version %s is not or no longer available on WordPress.org — its files were included in this backup instead of being fetched during restore.',
                    $info['name'],
                    $installed_version
                );
            }
            // Not on WordPress.org at all (commercial/custom/private plugin)
            // -> silently keep as real files, no warning; that's the expected,
            // common case, not something worth alarming the admin about.
        }

        $result = ['fetchable' => $fetchable, 'warnings' => $warnings];
        if ($use_cache) {
            set_transient('deployguard_plugin_repo_availability', $result, 5 * MINUTE_IN_SECONDS);
        }
        return $result;
    }

    /**
     * Thin wrapper around resolvePluginRepoAvailability() that also stores
     * the result onto $job — the one place every "Include Plugin Files"
     * mode (full_backup, plugin_backup, Selective/Tracking Deploy) writes
     * $job->plugins_from_repo/$job->plugin_repo_warnings, so a future
     * behavior change to how that result is applied only needs to happen
     * here, not once per caller in init().
     */
    private function applyPluginRepoAvailability(ExportJob $job, array $slugs, string $version_mode): void
    {
        $availability              = $this->resolvePluginRepoAvailability($slugs, $version_mode);
        $job->plugins_from_repo    = $availability['fetchable'];
        $job->plugin_repo_warnings = $availability['warnings'];
    }

    /**
     * True when $slug's directory should be left out of a file scan/archive
     * entirely because "Include Plugin Files" is unchecked and this exact
     * slug was confirmed fetchable from WordPress.org at init() time (see
     * applyPluginRepoAvailability()) — shared by every mode's own directory-
     * resolution method (resolveBackupDirs()'s plugin_backup case,
     * resolveSelectiveFileDirs()'s plugin case) so the same decision is
     * never reimplemented per caller.
     */
    private function isPluginFetchedFromRepo(ExportJob $job, string $slug): bool
    {
        return !$job->include_plugin_files && isset($job->plugins_from_repo[$slug]);
    }

    /**
     * Glob patterns excluding each confirmed-fetchable plugin's directory from
     * the wp-content walk — same '*\/folder/*' shape $job->exclude_folders
     * already converts to (see makeFileExporter()), and matches a bare
     * directory entry too since FileExporter::classifyEntry() appends a
     * trailing '/' to a directory's own check path before matching.
     *
     * @param array<string,array{version:string,download_url:string,name:string}> $fetchable
     * @return string[]
     */
    private function pluginExcludePatterns(array $fetchable): array
    {
        return array_map(fn(string $slug): string => '*/plugins/' . $slug . '/*', array_keys($fetchable));
    }

    /**
     * "Include Image Sizes" unchecked: one bulk query across every
     * attachment's postmeta (not per-attachment — the Full-Backup-scale
     * generalization of resolveAttachmentPaths()'s equivalent per-attachment
     * sizes loop, used by Selective Deploy's "related media" mode) building
     * every generated-size file's path relative to WP_CONTENT_DIR (e.g.
     * 'uploads/2024/03/photo-150x150.jpg') — an exact-match set for
     * FileExporter's O(1) $exact_excludes, not a glob pattern (see
     * FileExporter's constructor docblock for why: a media library can have
     * tens of thousands of these, and a glob-pattern-per-file approach would
     * make the scan scale with exclude count).
     *
     * Only ever excludes a SIZE file, never the original — an attachment's
     * original stays in the backup regardless, so restore always has
     * something to regenerate from.
     *
     * @param string $rel_prefix Prepended to every returned path — empty for a
     *        walk based at WP_CONTENT_DIR (resolveScanFileExporter()'s real
     *        'files/wp-content/' archiving pass), or 'wp-content/' for scan()'s
     *        single whole-root estimate walk, which is based at ABSPATH instead.
     * @return string[] paths relative to $rel_prefix's own base directory
     */
    private function resolveGeneratedSizeExcludeSet(string $rel_prefix = ''): array
    {
        global $wpdb;

        // Derived rather than hardcoded as 'uploads/' — a site defining the
        // UPLOADS constant, the legacy upload_path option, or (on multisite)
        // a non-default per-site uploads location would otherwise make every
        // exclude path silently never match anything this walk produces, so
        // the checkbox would do nothing with no visible error. Bails out
        // entirely (excluding nothing) if uploads somehow lives outside
        // wp-content altogether, since neither of resolveScanFileExporter()'s
        // two walks (wp-content, or the whole root) could exclude it anyway —
        // Media Files mode (media_backup) doesn't have this limitation at all,
        // since its own scan is rooted directly at the uploads dir regardless
        // of where that is; see resolveGeneratedSizeRelPaths() for that case.
        $basedir     = rtrim(str_replace('\\', '/', wp_get_upload_dir()['basedir']), '/');
        $wpc         = rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/');
        if (strpos($basedir . '/', $wpc . '/') !== 0) {
            return [];
        }
        $uploads_rel = ltrim(substr($basedir, strlen($wpc)), '/') . '/';

        $bare = $this->resolveGeneratedSizeRelPaths();
        return array_values(array_unique(array_map(
            fn(string $rel): string => $rel_prefix . $uploads_rel . $rel,
            $bare
        )));
    }

    /**
     * Core query behind resolveGeneratedSizeExcludeSet() above, factored out
     * so Media Files mode (media_backup) — whose own scan is rooted directly
     * at the uploads dir, not wp-content — can use the SAME query without
     * that method's wp-content-relative prefix math, which doesn't apply to
     * a walk that's already based at the uploads folder itself.
     *
     * Two sources, unioned: every size an attachment's CURRENT
     * _wp_attachment_metadata['sizes'] actually lists (precise — no
     * false-positive risk at all), plus resolveOrphanedSizeRelPaths()'s
     * filename-pattern scan for size files a PAST add_image_size()
     * registration left behind that nothing in the database references any
     * more. See that method's own docblock for why both are needed.
     *
     * @return string[] paths relative to the uploads dir itself (e.g. '2024/03/photo-150x150.jpg')
     */
    private function resolveGeneratedSizeRelPaths(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results(
            "SELECT pm1.meta_value AS attached_file, pm2.meta_value AS metadata
             FROM `{$wpdb->postmeta}` pm1
             INNER JOIN `{$wpdb->postmeta}` pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = '_wp_attachment_metadata'
             WHERE pm1.meta_key = '_wp_attached_file'"
        );

        $excludes       = [];
        $attached_files = [];
        // Files that ARE an attachment (its attached file, or the untouched
        // original of a "-scaled"/"-rotated" image). Never excluded, even
        // when the filename looks like a size of another upload in the same
        // folder (photo.jpg + a real upload named photo-800x600.jpg) — the
        // orphan scan below matches by name only (audit P5-M2).
        $protected      = [];
        foreach ($rows as $row) {
            $attached_files[] = (string) $row->attached_file;
            $protected[]      = (string) $row->attached_file;

            $meta = @unserialize($row->metadata, ['allowed_classes' => false]);
            if (!is_array($meta)) {
                continue;
            }
            $dir = dirname((string) $row->attached_file);
            if (!empty($meta['original_image']) && is_string($meta['original_image'])) {
                $orig        = wp_basename($meta['original_image']);
                $protected[] = ($dir !== '' && $dir !== '.') ? $dir . '/' . $orig : $orig;
            }
            if (empty($meta['sizes']) || !is_array($meta['sizes'])) {
                continue;
            }
            foreach ($meta['sizes'] as $size) {
                if (empty($size['file'])) {
                    continue;
                }
                $excludes[] = ($dir !== '' && $dir !== '.') ? $dir . '/' . $size['file'] : $size['file'];
            }
        }

        $excludes = array_merge($excludes, $this->resolveOrphanedSizeRelPaths($attached_files));

        return array_values(array_diff(array_unique($excludes), $protected));
    }

    /**
     * Generated-size files a PAST add_image_size() registration left behind
     * that nothing in the database references any more — a theme/plugin
     * update that renamed, resized, or dropped a size doesn't retroactively
     * clean up the old files it already generated, and WordPress never
     * prunes an attachment's OWN metadata['sizes'] entries just because a
     * size stops being registered either. resolveGeneratedSizeRelPaths()'s
     * own database-driven list only ever reflects sizes registered RIGHT
     * NOW, so these orphaned files were still being exported even with
     * "Include Generated Image Sizes" unchecked — confirmed by a real user
     * report, defeating the point of a clean, minimal package: DeployGuard's
     * own regeneration feature rebuilds whatever's CURRENTLY registered on
     * the destination regardless, so a historical, no-longer-registered size
     * is never going to be regenerated or referenced by anything on either
     * side — shipping it is pure waste, and dropping it shrinks the package
     * further with nothing lost.
     *
     * Detected by WordPress's own generated-size filename convention —
     * "{original basename}-{width}x{height}.{extension}"
     * (WP_Image_Editor::generate_filename()) — rather than trying to
     * reconstruct what used to be registered, which nothing on the site
     * remembers any more. This is a filename-pattern HEURISTIC, not a
     * database-certain fact like the caller's own metadata-driven list: an
     * original file that genuinely happens to be named e.g.
     * "photo-150x150.jpg" would also match and get excluded. Scoped as
     * tightly as practical to keep that real but small risk low — matched
     * only against each attachment's OWN known basename, in its OWN known
     * directory, never a blind site-wide filename scan.
     *
     * One scandir() per distinct upload directory (not one glob() per
     * attachment) — a real media library clusters heavily into a small
     * number of year/month folders, so this stays cheap even on a library
     * with thousands of attachments.
     *
     * @param string[] $attached_files Every attachment's _wp_attached_file
     *        value (e.g. '2024/03/photo.jpg'), uploads-relative.
     * @return string[] paths relative to the uploads dir itself
     */
    private function resolveOrphanedSizeRelPaths(array $attached_files): array
    {
        $upload_dir = wp_get_upload_dir();
        $base_dir   = rtrim(str_replace('\\', '/', (string) $upload_dir['basedir']), '/');

        $basenames_by_dir = [];
        foreach ($attached_files as $attached_file) {
            if ($attached_file === '') {
                continue;
            }
            $dir = dirname($attached_file);
            $dir = ($dir === '.') ? '' : $dir;

            $filename = wp_basename($attached_file);
            $ext      = pathinfo($filename, PATHINFO_EXTENSION);
            $basename = $ext !== '' ? substr($filename, 0, -(strlen($ext) + 1)) : $filename;
            if ($basename === '') {
                continue;
            }
            $basenames_by_dir[$dir][] = $basename;
        }

        $excludes = [];
        foreach ($basenames_by_dir as $dir => $basenames) {
            $scan_dir = $base_dir . ($dir !== '' ? '/' . $dir : '');
            $entries  = @scandir($scan_dir);
            if ($entries === false) {
                continue;
            }
            // Longest basename first, so e.g. "photo" can't accidentally
            // claim a size file that actually belongs to a longer sibling
            // basename like "photo-2" when both exist in the same directory.
            usort($basenames, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                foreach ($basenames as $basename) {
                    $prefix = $basename . '-';
                    if (strncmp($entry, $prefix, strlen($prefix)) !== 0) {
                        continue;
                    }
                    $suffix = substr($entry, strlen($prefix));
                    if (preg_match('/^\d+x\d+\.[A-Za-z0-9]+$/', $suffix) === 1) {
                        $excludes[] = ($dir !== '') ? $dir . '/' . $entry : $entry;
                    }
                    break; // matched (or definitively didn't) against the longest-first basename
                }
            }
        }

        return $excludes;
    }

    // =========================================================================
    // Scan
    // =========================================================================

    public function scan(ExportJob $job): array
    {
        global $wpdb;

        $package_dir = $this->ensurePackageDir();
        $writable    = wp_is_writable($package_dir);
        $warnings    = [];

        if (!$writable) {
            $warnings[] = 'Package directory is not writable: ' . $package_dir;
        }
        if (!class_exists('ZipArchive')) {
            $warnings[] = 'PHP ZipArchive extension is not available.';
        }

        if ($job->plugin_backup || $job->theme_backup || $job->core_backup || $job->media_backup) {
            $fe   = new FileExporter();
            $dirs = $this->getBackupDirs($job);
            $plugin_repo_warnings = [];
            // Mirrors full_backup's own scan()-time inline availability check
            // below — $job->plugins_from_repo isn't populated until init()
            // runs (scan() is a separate, earlier preview request), so
            // getBackupDirs() above still returns every plugin's directory
            // at this point. Narrow the SIZE ESTIMATE only, here, without
            // mutating $job — init() makes the real, persisted decision.
            if ($job->plugin_backup && !$job->include_plugin_files) {
                $availability   = $this->resolvePluginRepoAvailability($job->plugin_backup_slugs, $job->plugin_backup_version_mode);
                $fetchable_dirs = array_map(
                    fn(string $slug): string => WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $slug,
                    array_keys($availability['fetchable'])
                );
                $dirs = array_diff_key($dirs, array_flip($fetchable_dirs));
                // Advisory only, same as full_backup's equivalent below — kept
                // in a SEPARATE variable and merged only into the returned
                // 'warnings' key, never into $warnings itself, so a plugin
                // whose exact version is no longer archived (still backed up
                // as real files either way) never blocks can_proceed the way
                // a real problem (unwritable dir, missing ZipArchive) does.
                $plugin_repo_warnings = $availability['warnings'];
            }
            // Media Files' own "Include Generated Image Sizes" estimate —
            // its scan is rooted directly at the uploads dir (see
            // resolveBackupDirs()'s media_backup case), so the exclude set
            // needs the bare uploads-relative paths, not resolveGeneratedSizeExcludeSet()'s
            // wp-content-relative ones (see resolveGeneratedSizeRelPaths()'s own docblock).
            if ($job->media_backup && !$job->include_image_sizes) {
                $fe = new FileExporter([], [], false, $this->resolveGeneratedSizeRelPaths());
            }
            $size = array_sum(array_map([$fe, 'estimateSize'], array_keys($dirs)));
            $mode = $job->plugin_backup ? 'plugin_backup' : ($job->theme_backup ? 'theme_backup' : ($job->media_backup ? 'media_backup' : 'core_backup'));
            return [
                'mode'         => $mode,
                'content_size' => $size,
                'writable'     => $writable,
                'warnings'     => array_merge($warnings, $plugin_repo_warnings),
                'can_proceed'  => $writable && class_exists('ZipArchive') && empty($warnings),
            ];
        }

        if ($job->full_backup) {
            $tables = $this->exporter->getAllTables();
            // Tables left out on Settings -> Advanced (Pro) aren't counted
            // (often the big ones, and COUNT(*) on a large InnoDB table is
            // slow); the wizard lists them as left out.
            $excluded_tables = AdvancedOptions::excludedFrom($tables, $wpdb->prefix);
            $tables          = array_values(array_diff($tables, $excluded_tables));
            $table_counts = [];
            foreach ($tables as $table) {
                $table_counts[$table] = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
            }

            // The WordPress root is always a scan target now (see resolveBackupDirs()),
            // so estimate from ABSPATH unconditionally — it already contains
            // WP_CONTENT_DIR, so one whole-root walk covers both without double-
            // counting wp-content. Deliberately NOT resolveScanFileExporter() here:
            // that method dedupes wp-content OUT (correct for the real archiving
            // pass, which scans wp-content and the root as two separate
            // dirs_to_scan entries), which would make this single-walk estimate
            // undercount by excluding wp-content from the only walk it does.
            // Database Only never scans/zips any files — skip the (potentially slow,
            // whole-root) size walk entirely rather than estimating a number the
            // export itself will never actually use.
            $plugin_repo_warnings = [];
            if ($job->database_only) {
                $content_size = 0;
            } else {
                // '/wp-content/cache/*' — this walk is rooted at ABSPATH (unlike
                // the real archiving pass's own wp-content-rooted exporter,
                // where the equivalent built-in default is '/cache/*' — see
                // resolveScanFileExporter()'s own comment on why these two
                // forms can't be the same string), and previously came from
                // FileExporter::DEFAULT_EXCLUDES' own '*/wp-content/cache/*'
                // entry — removed from there since it was dead code for the
                // OTHER (wp-content-rooted) pass that entry was actually meant
                // to protect. Added explicitly here so this size PREVIEW keeps
                // agreeing with what the real archive actually excludes.
                $extra_excludes = ['/wp-content/cache/*'];
                if (!$job->include_plugin_files) {
                    $availability         = $this->resolvePluginRepoAvailability();
                    $extra_excludes       = array_merge($extra_excludes, $this->pluginExcludePatterns($availability['fetchable']));
                    $plugin_repo_warnings = $availability['warnings'];
                }
                $exact_excludes = $job->include_image_sizes ? [] : $this->resolveGeneratedSizeExcludeSet('wp-content/');
                $fe           = $this->makeFileExporter($job, $extra_excludes, $this->coreFolderTopLevelExcludes($job), !$job->include_core, $exact_excludes);
                $content_size = $fe->estimateSize(ABSPATH);
            }

            return [
                'mode'         => 'full_backup',
                'table_count'  => count($tables),
                'total_rows'   => array_sum($table_counts),
                'excluded_tables' => $excluded_tables,
                // Full per-table breakdown is opt-in via Verbose Logging (see
                // verboseExportLogging()) — otherwise the JS falls back to the
                // table_count/total_rows summary above.
                'table_counts' => $this->verboseExportLogging() ? $table_counts : null,
                'content_size' => $content_size,
                'writable'     => $writable,
                // Advisory only, mirrors the selective-scan $advisory_warnings pattern
                // below — a plugin whose exact version is no longer archived on
                // WordPress.org still gets backed up as real files (see
                // resolvePluginRepoAvailability()), so this never blocks can_proceed.
                'warnings'     => array_merge($warnings, $plugin_repo_warnings),
                'can_proceed'  => $writable && class_exists('ZipArchive') && empty($warnings),
            ];
        }

        // Selective scan
        $narrowed_post_ids = $this->resolveNarrowedPostIds($job);
        $post_counts = [];
        foreach ($job->post_types as $type) {
            // A type narrowed to specific IDs (Pro's page picker, or the Export
            // Wizard's "Select these" changed-tracking auto-fill — see
            // DeployTracker) should be counted against that specific selection,
            // not every row of the type — otherwise this summary would
            // misleadingly show "50" when only 3 were actually picked.
            if (!empty($narrowed_post_ids[$type])) {
                $ids = $narrowed_post_ids[$type];
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                $post_counts[$type] = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM `{$wpdb->prefix}posts`
                         WHERE post_type = %s AND ID IN ({$placeholders})
                         AND post_status IN ('publish','draft','future','private','inherit')",
                        array_merge([$type], $ids)
                    )
                );
                continue;
            }
            $post_counts[$type] = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM `{$wpdb->prefix}posts`
                     WHERE post_type = %s AND post_status IN ('publish','draft','future','private','inherit')",
                    $type
                )
            );
        }

        $menu_count = 0;
        if ($job->include_menus) {
            $menu_count = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM `{$wpdb->prefix}terms` t
                 INNER JOIN `{$wpdb->prefix}term_taxonomy` tt ON t.term_id = tt.term_id
                 WHERE tt.taxonomy = 'nav_menu'"
            );
        }

        $divi_template_count = 0;
        if (in_array('divi', $job->option_groups, true)) {
            $divi_types = $this->resolveDiviTemplatePostTypes();
            if (!empty($divi_types)) {
                $placeholders = implode(',', array_fill(0, count($divi_types), '%s'));
                $divi_template_count = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM `{$wpdb->prefix}posts`
                         WHERE post_type IN ($placeholders) AND post_status IN ('publish','draft','future','private','inherit')",
                        ...$divi_types
                    )
                );
            }
        }

        // Options: discover per group
        $grouped_options = $this->exporter->getGroupedOptionNames(
            $job->option_groups,
            $this->resolveOptionThemeSlugs($job)
        );

        // Advisory only (does NOT gate can_proceed below, unlike $warnings above) —
        // Navigation Menus is all-or-nothing (no per-menu picker), so if it's checked,
        // ALL of the site's menu items are going, regardless of which post types are
        // selected. Warn when a menu item's own target post type isn't among them —
        // those links won't resolve on the destination — but still allow exporting
        // menu structure alone, or content alone, since both are legitimate workflows.
        $advisory_warnings = [];

        // Every media file the selected settings use — the site icon, the
        // Customizer logo/header (theme mods), or a favicon/logo a theme or
        // plugin keeps as an upload URL in its own settings (audit P5-M4).
        // Checked first: when it fires, the Customizer-only note below is
        // skipped, so there is one note and it counts everything (before, the
        // Customizer note won and the site icon/Divi favicon went unmentioned;
        // manual test P5-M4 step 2).
        if (!$job->include_media && !empty($grouped_options)) {
            $option_media = $this->collectOptionMediaReferences(array_merge(...array_values($grouped_options)));
            $media_count  = count($option_media['att_ids']) + count($option_media['files']);
            if ($media_count > 0) {
                $advisory_warnings[] = sprintf(
                    'The selected settings use %d media file(s) — for example a site icon, logo or favicon. Enable "Include Media Files" to include them in this package; otherwise they will be missing on the destination unless it already has them.',
                    $media_count
                );
            }
        }

        // Media dependency advisory: if 'theme_settings' group is included and customizer
        // references media attachments, warn the operator if media files aren't being
        // exported. Advisory only — a missing logo/header file is a real but non-fatal
        // gap the operator can accept or go back and fix; this previously lived in the
        // blocking $warnings bucket instead, which made a site with a Customizer logo
        // and media unticked unable to export at all.
        if (!$job->include_media && isset($grouped_options['theme_settings']) && empty($advisory_warnings)) {
            $active_theme = get_option('stylesheet', '');
            if ($active_theme) {
                $theme_mods = get_option('theme_mods_' . $active_theme, []);
                $media_keys = ['custom_logo', 'header_image_attachment', 'background_image_attachment'];
                foreach ($media_keys as $key) {
                    if (!empty($theme_mods[$key]) && is_numeric($theme_mods[$key])) {
                        $advisory_warnings[] = 'Customizer references media attachments (logo or header image). Enable "Include Media Files" to include them in this package.';
                        break;
                    }
                }
            }
        }

        if ($job->include_menus) {
            $referenced_types = $wpdb->get_col(
                "SELECT DISTINCT pm2.meta_value FROM `{$wpdb->postmeta}` pm1
                 INNER JOIN `{$wpdb->postmeta}` pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = '_menu_item_object'
                 WHERE pm1.meta_key = '_menu_item_type' AND pm1.meta_value = 'post_type'"
            );
            $missing_types = array_diff($referenced_types, $job->post_types);
            if (!empty($missing_types)) {
                $advisory_warnings[] = 'Your navigation menu(s) include links to ' . implode(', ', $missing_types)
                    . ', but ' . (count($missing_types) === 1 ? 'that type isn\'t' : 'those types aren\'t')
                    . ' selected for export — those menu links may not resolve correctly on the destination.';
            }
        }

        return [
            'mode'                => 'selective',
            'post_counts'         => $post_counts,
            'menu_count'          => $menu_count,
            'divi_template_count' => $divi_template_count,
            'safe_options'        => array_merge(...array_values($grouped_options) ?: [[]]),
            'grouped_options'     => $grouped_options,
            'writable'            => $writable,
            'warnings'            => array_merge($warnings, $advisory_warnings),
            'can_proceed'         => $writable && class_exists('ZipArchive') && empty($warnings),
        ];
    }

    // =========================================================================
    // Init
    // =========================================================================

    /** Settings fingerprints taken at init(), read back by tickDone(). */
    private const TRACKER_HASHES_FILE = 'tracker-settings-hashes.json';

    public function init(ExportJob $job): string
    {
        // Plugin/Theme/Core/Media Backup never had a Chunked Build control of
        // their own — the Export Wizard's checkbox used to be Full-Backup-only
        // (templates/export/wizard.php's .deployguard-full-file-row,
        // export-wizard.js's gatherJob() only set it in the isFullBackup()
        // branch) — and Safe Update's own bulk backup (assets/js/safe-update.js,
        // potentially a dozen-plus whole plugin/theme directory trees bundled
        // into ONE job) has no UI at all — yet all of these ran through the
        // exact same unchunked, single-call tickFilesScan()/tickFilesZipExec()
        // shape Chunked Build exists to fix. Confirmed root cause of two real
        // reports: a 17-plugin Safe Update backup, and (separately) a large
        // Full Backup's single unchunked `zip` exec() call — both exceeded
        // either PHP's max_execution_time or the host's own reverse-proxy/FPM
        // read timeout, either breaking the AJAX JSON response outright or
        // (the Full Backup case) leaving the client with nothing left to poll
        // and no way to tell the job hadn't just vanished. Forced on
        // unconditionally here rather than exposed as a setting for any of
        // these modes — the chunked code paths already complete in a single
        // tick when the work fits within one budget, so a small job costs the
        // same number of ticks it always has; there is no downside to always
        // chunking. Full Backup's own former checkbox is gone for the same
        // reason: once the file-archiving phase (see advanceZipExecBatch())
        // is unconditionally batched regardless of this flag, the only thing
        // left for the checkbox to control was the scan phase below, which
        // has the identical "no downside to always chunking" argument.
        if ($job->plugin_backup || $job->theme_backup || $job->core_backup || $job->media_backup || $job->full_backup) {
            $job->chunked_build = true;
        }

        // "Include Plugin Files" unchecked: resolve which installed plugins are
        // confirmed present on WordPress.org at their exact installed version
        // BEFORE the job is serialized into state, so resolveBackupDirs()'s/
        // resolveSelectiveFileDirs()'s file scan and ManifestBuilder both see
        // the same, once-decided exclusion list — mirrors this method's own
        // existing "decide once at init, not per-tick" approach for
        // chunked_build above. Every mode sharing this flag (full_backup,
        // plugin_backup, and Selective Deploy including its Tracking Deploy
        // variant) funnels through the one applyPluginRepoAvailability()
        // helper below — see its own docblock for why each call passes what
        // it does. Skipped for Database Only (no file scan happens at all)
        // and for theme/core Backup modes, which never touch this flag.
        if ($job->full_backup && !$job->include_plugin_files && !$job->database_only) {
            $this->applyPluginRepoAvailability($job, [], 'installed');
        }

        // Plugin Backup's own opt-in mirror of the above — only the
        // specifically selected slugs are checked (not every installed
        // plugin), and 'latest' mode resolves to whatever WordPress.org
        // currently serves rather than pinning to what's installed here.
        // Never applies to Reinstall's own plugin_backup jobs
        // (assets/js/safe-update.js), which build the job directly via POST
        // and always explicitly send include_plugin_files=1. It DOES apply to
        // Safe Update's jobs whenever the user unchecks that action's "Bundle
        // plugin files" checkbox — see ExportJob's own docblock.
        if ($job->plugin_backup && !$job->include_plugin_files) {
            $this->applyPluginRepoAvailability($job, $job->plugin_backup_slugs, $job->plugin_backup_version_mode);
        }

        // Selective Deploy's own mirror of the above (also covers Tracking
        // Deploy — export-wizard.js's gatherTrackingJob() sets the same
        // $job->include_plugins/include_plugin_files fields, so it's
        // indistinguishable from a manually configured Selective Deploy job
        // here) — hardcoded to 'installed' rather than a version-mode field:
        // neither has a version-mode UI at all, since a deploy should always
        // match the exact version currently running here, never WordPress.org's
        // 'latest'.
        if ($job->include_plugins && !$job->include_plugin_files) {
            $this->applyPluginRepoAvailability($job, $job->plugin_slugs, 'installed');
        }

        $state_data = [
            'job'      => $job->toArray(),
            'progress' => 0,
            // When this export began — DeployTracker baselines to this, not
            // to the moment the build finishes (see tickDone()).
            'started_at' => time(),
        ];

        if ($job->plugin_backup || $job->theme_backup || $job->core_backup || $job->media_backup) {
            $plugin_info = [];
            if ($job->plugin_backup) {
                // Capture plugin info at init time so the manifest can record versions
                if (!function_exists('get_plugins')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                $all_plugins  = get_plugins();
                $update_data  = get_site_transient('update_plugins');
                $needs_update = is_object($update_data) ? ($update_data->response ?? []) : [];
                foreach ($job->plugin_backup_slugs as $slug) {
                    $slug_lower = strtolower(sanitize_key($slug));
                    foreach ($all_plugins as $file => $data) {
                        $real_dir = dirname($file) === '.' ? basename($file, '.php') : dirname($file);
                        if (strtolower($real_dir) === $slug_lower || strtolower(basename($file, '.php')) === $slug_lower) {
                            $plugin_info[$slug_lower] = [
                                'slug'        => $real_dir,
                                'name'        => $data['Name'],
                                'version'     => $data['Version'],
                                'has_update'  => isset($needs_update[$file]),
                                'new_version' => isset($needs_update[$file]) ? $needs_update[$file]->new_version : null,
                            ];
                            break;
                        }
                    }
                }
            }
            $theme_info = [];
            if ($job->theme_backup) {
                // Same purpose as plugin_info above, for themes — lets the manifest
                // record each backed-up theme's version at export time so the Import
                // Wizard can show it next to the currently-installed version.
                foreach (self::themeInfo($job->theme_backup_slugs) as $info) {
                    $theme_info[] = $info;
                }
            }
            $state_data += [
                'next_tick'   => 'files_scan',
                'plugin_info' => $plugin_info,
                'theme_info'  => $theme_info,
            ];
        } elseif ($job->full_backup) {
            // getAllTables() already excludes dgrd_tmp_*/dgrd_bak_*
            // from the table LIST regardless, but this also actually DROPS any
            // lingering ones (from a crashed/abandoned import) right before that
            // list is built, rather than leaving that to the next hourly cron —
            // only when no accept/rollback decision is still outstanding.
            (new \DeployGuard\Import\ImportCleanupHooks())->sweepIfNoPendingRollback();

            $all_tables = $this->exporter->getAllTables();
            // Settings -> Advanced (Pro, off by default): tables left out of
            // every Full Backup. Never a core table. Recorded so the manifest
            // and both restore paths can say what the package lacks.
            global $wpdb;
            $excluded_tables = AdvancedOptions::excludedFrom($all_tables, $wpdb->prefix);
            if (!empty($excluded_tables)) {
                $all_tables = array_values(array_diff($all_tables, $excluded_tables));
            }
            $state_data += [
                'next_tick'    => 'sql_table',
                'excluded_tables' => $excluded_tables,
                'all_tables'   => $all_tables,
                'table_index'  => 0,
                'table_offset' => 0,
            ];
        } else {
            $state_data += [
                'next_tick'          => 'sql_posts',
                'offset'             => 0,
                'term_ids_to_export' => [],
                'term_taxonomy_ids'  => [],
                'options_keys'       => [],
            ];
        }

        $state = new ExportState();
        $state->set($state_data);

        // Ensure per-job temp directory exists before any tick tries to write to it
        wp_mkdir_p($this->tmpDirForJob($state->id()));

        // Selective Deploy with settings: fingerprint them now, for the same
        // reason as started_at above. Kept in a file, not in state — it can
        // be a few thousand entries and state is rewritten on every tick.
        // If the write fails, tickDone() falls back to fingerprinting then.
        $is_deploy = !$job->plugin_backup && !$job->theme_backup && !$job->core_backup && !$job->media_backup && !$job->full_backup;
        if ($is_deploy && !empty($job->option_groups)) {
            $tracker = new DeployTracker();
            if ($tracker->isEnabled()) {
                Fs::putContents(
                    $this->tmpDirForJob($state->id()) . '/' . self::TRACKER_HASHES_FILE,
                    (string) wp_json_encode($tracker->settingsHashesNow($job->option_groups))
                );
            }
        }

        // Pre-create the temp ZIP using file_put_contents so the file exists on disk
        // before ZipArchive touches it. ZipArchive then opens in modify mode (flag=0)
        // rather than create mode, which stages its temp file in the same directory
        // instead of the system temp dir. This avoids failures when open_basedir
        // restricts PHP to the web root (e.g. Synology NAS), since ZipArchive's
        // internal create-mode temp file would otherwise land outside the allowed path.
        $zip_path = $this->tempZipPath($state->id());
        // Minimal valid ZIP: end-of-central-directory record with zero entries (22 bytes)
        file_put_contents($zip_path, "PK\x05\x06" . str_repeat("\x00", 18));

        // Early canary: this is the first and cheapest point at which an
        // unwritable temp location can be detected. Note libzip defers file
        // creation to close(), so open() alone succeeding proves nothing —
        // both halves must be checked.
        $archive = new PackageArchive($zip_path);
        if (!$archive->open() || !$archive->close()) {
            // Not HTML output: ExportAjax sends the message as JSON and the
            // wizard shows it with textContent (util.js showError()), so
            // escaping here would only put entities into the path shown.
            throw new \RuntimeException(
                'Could not create the temporary package archive at ' . $zip_path // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see above.
                . ' (' . $archive->lastError() . '). Check that wp-content/deployguard-tmp is writable.' // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see above.
            );
        }

        return $state->id();
    }

    // =========================================================================
    // Tick dispatcher
    // =========================================================================

    public function tick(string $job_id): array
    {
        try {
            $state = ExportState::load($job_id);
            $data  = $state->get();

            if (!$data) {
                return ['error' => 'Export state not found or expired.', 'done' => true];
            }

            $job  = ExportJob::fromArray($data['job']);
            $tick = $data['next_tick'];

            if ($job->plugin_backup || $job->theme_backup || $job->core_backup || $job->media_backup) {
                return $this->tickFilesBackup($state, $data, $job, $tick, $job_id);
            }

            if ($job->full_backup) {
                return $this->tickFullBackup($state, $data, $job, $tick, $job_id);
            }

            return $this->tickSelective($state, $data, $job, $tick, $job_id);
        } catch (\Throwable $e) {
            // Unlike import, export never has a "changes already applied, pending
            // accept/rollback" state to protect — it only ever reads live data and
            // writes to its own per-job temp dir/zip, so cleanup here is always safe
            // regardless of which tick was in progress when this fired. Without this,
            // a thrown error mid-build (as opposed to a network-level failure the
            // client detects on its own — see cleanupJob()'s other caller,
            // ExportAjax::ajax_cancel()) left the temp dir, the partial .tmp.zip, and
            // the ExportState option sitting until the hourly cleanup cron's 4h+ age
            // gate caught them, with no feedback to the user in the meantime.
            error_log('[DEPLOYGUARD] Export tick fatal for job ' . $job_id . ': ' . $e->getMessage());
            $this->cleanupJob($job_id);
            return ['error' => 'The export failed unexpectedly (' . $e->getMessage() . ') and any partial data has been cleaned up.', 'done' => true];
        }
    }

    /**
     * Removes all temp state for a job that will never complete — an error caught
     * above, or an explicit cancel from the wizard (ExportAjax::ajax_cancel(), called
     * by the client as a best-effort cleanup the moment it detects a scan/build
     * request has failed, e.g. a reverse-proxy 504 that never even reached this tick()
     * method's own try/catch). Safe to call unconditionally — see tick()'s catch block
     * for why export has no "partially applied" state to protect, unlike
     * ImportManager::cancel().
     */
    public function cleanupJob(string $job_id): void
    {
        // Defence in depth behind ExportAjax::ajax_cancel()'s own shape check
        // (ExportState::isValidId()): both paths below concatenate $job_id into
        // a filesystem path, and the first is a RECURSIVE delete, so each
        // resolved path is confined to the directory it's supposed to live in
        // before anything is removed. Same realpath()+strncmp() idiom
        // ExportAjax::download_package() and ImportAjax::resolveRawPackagePath()
        // already use. Fs::delete() is symlink-safe but has no notion of path
        // confinement — see Fs::delete()'s own docblock.
        //
        // A failed or cancelled Full Backup must not leave the site paused.
        $state_data = ExportState::load($job_id)->get();
        if (is_array($state_data) && !empty($state_data['job']['pause_site'])) {
            MaintenanceMode::endBackupPause();
        }

        $tmp_dir = $this->tmpDirForJob($job_id);
        if (is_dir($tmp_dir) && self::pathIsInside($tmp_dir, $this->tmpDir())) {
            Fs::delete($tmp_dir, true);
        }
        $temp_zip = $this->tempZipPath($job_id);
        if (file_exists($temp_zip) && self::pathIsInside($temp_zip, $this->ensurePackageDir())) {
            Fs::delete($temp_zip);
        }
        // delete_option() is bounded by ExportState::OPTION_PREFIX, so an
        // out-of-shape id can never reach an unrelated option row — left
        // unconditional so a legitimately-expired job still clears its state.
        ExportState::load($job_id)->delete();
        AdvancedOptions::clearSkippedTables($job_id);
    }

    /**
     * True when $path resolves to something strictly inside $parent — the
     * realpath()+prefix-compare guard ExportAjax::download_package() and
     * ImportAjax::resolveRawPackagePath() already apply to their own inputs,
     * factored out here since cleanupJob() needs it against two different
     * parents. Comparing the realpath() (never the raw string) is what makes
     * it resistant both to '../' segments and to a symlink planted inside the
     * parent directory.
     */
    private static function pathIsInside(string $path, string $parent): bool
    {
        $real   = realpath($path);
        $anchor = realpath($parent);
        if (!$real || !$anchor) {
            return false;
        }
        return strncmp($real, $anchor . DIRECTORY_SEPARATOR, strlen($anchor) + 1) === 0;
    }

    // =========================================================================
    // Full backup ticks
    // =========================================================================

    private function tickFilesBackup(ExportState $state, array $data, ExportJob $job, string $tick, string $job_id): array
    {
        // Shared dispatcher for plugin, theme, and core backups.
        // All three use the same files_scan → (files_batch | manifest → files_zip_exec) → done sequence.
        // getBackupDirs() returns the appropriate directory map for each mode.
        switch ($tick) {
            case 'files_scan':     return $this->tickFilesScan($state, $data, $job, $job_id);
            case 'files_batch':    return $this->tickFilesBatch($state, $data, $job, $job_id);
            case 'files_zip_exec': return $this->tickFilesZipExec($state, $data, $job_id);
            case 'manifest':       return $this->tickManifest($state, $data, $job, $job_id);
            case 'done':           return $this->tickDone($state, $data, $job, $job_id);
        }
        return ['error' => 'Unknown files backup tick: ' . $tick, 'done' => true];
    }

    private function tickFullBackup(ExportState $state, array $data, ExportJob $job, string $tick, string $job_id): array
    {
        switch ($tick) {
            case 'sql_table':
                return $this->tickFullSqlTable($state, $data, $job);

            case 'files_scan':
                return $this->tickFilesScan($state, $data, $job, $job_id);

            case 'files_batch':
                return $this->tickFilesBatch($state, $data, $job, $job_id);

            case 'files_zip_exec':
                return $this->tickFilesZipExec($state, $data, $job_id);

            case 'manifest':
                return $this->tickManifest($state, $data, $job, $job_id);

            case 'done':
                return $this->tickDone($state, $data, $job, $job_id);
        }

        return ['error' => 'Unknown full backup tick: ' . $tick, 'done' => true];
    }

    /**
     * The last exported row's primary key, made safe to keep in the job state
     * (a wp_options row). A key that isn't valid UTF-8 text, such as
     * Wordfence's binary(16) wffilemods.filenameMD5, makes WordPress refuse the
     * whole option write ("contains invalid data"), so the export never moved
     * past its first page of that table and looped (found 2026-12-07 on a live
     * client site). Such values are stored as ['b64' => ...] and decoded by
     * keyFromState(); ordinary keys are stored unchanged.
     *
     * @param array<int,mixed>|null $key
     * @return array<int,mixed>|null
     */
    public static function keyForState(?array $key): ?array
    {
        if ($key === null) {
            return null;
        }
        return array_map(static function ($v) {
            if (is_string($v) && !preg_match('//u', $v)) {
                return ['b64' => base64_encode($v)];
            }
            return $v;
        }, $key);
    }

    /**
     * @param array<int,mixed> $key
     * @return array<int,mixed>
     */
    public static function keyFromState(array $key): array
    {
        return array_map(static function ($v) {
            if (is_array($v) && isset($v['b64']) && is_string($v['b64'])) {
                $raw = base64_decode($v['b64'], true);
                return $raw === false ? null : $raw;
            }
            return $v;
        }, $key);
    }

    /**
     * Settings screen's "Verbose Logging" checkbox (deployguard_export option) —
     * off by default, so a Full Backup's progress log shows one summary line for
     * the whole database phase instead of one line per table.
     *
     * $data['verbose_override'], when present, is the Progress panel's own
     * "Show detailed log" checkbox (SettingsAdmin::ajaxToggleVerbose()) — a
     * TEMPORARY, per-job setting stored only in this job's own ExportState row
     * (naturally gone once the job finishes/expires), never written back to
     * the persisted deployguard_export option. Checking it during one export
     * must not silently flip the Settings screen's own checkbox for every
     * future export. Callers with no job context yet (the pre-build size-
     * estimate scan()) simply omit $data and get the persisted default.
     */
    private function verboseExportLogging(array $data = []): bool
    {
        if (array_key_exists('verbose_override', $data)) {
            return (bool) $data['verbose_override'];
        }
        return !empty(get_option('deployguard_export', [])['verbose']);
    }

    private function tickFullSqlTable(ExportState $state, array $data, ExportJob $job): array
    {
        $all_tables   = $data['all_tables']   ?? [];
        $table_index  = (int) ($data['table_index']  ?? 0);
        $table_offset = (int) ($data['table_offset'] ?? 0);
        $total_tables = count($all_tables);

        // Opt-in pause: on (and refreshed) for every database tick, off as
        // soon as the last table is read, so files are copied with the site
        // back up. Failure/cancel clear it in cleanupJob(), a crash through
        // MaintenanceMode's shutdown check, and an abandoned run expires.
        if ($job->pause_site) {
            if ($table_index < $total_tables) {
                MaintenanceMode::startBackupPause();
            } else {
                MaintenanceMode::endBackupPause();
            }
        }

        if ($table_index >= $total_tables) {
            // Database Only skips files_scan/files_batch/files_zip_exec entirely —
            // tickManifest() already falls straight through to 'done' on its own
            // whenever system_zip_pending was never set (only files_scan/files_batch
            // set it), so no other tick needs to know about this flag.
            $next = $job->database_only ? 'manifest' : 'files_scan';
            $state->update(['next_tick' => $next, 'progress' => 60]);
            // Unconditional, regardless of the verbose setting below — this is the one
            // line non-verbose users get for the whole database phase, not silence.
            return ['tick' => 'sql_table', 'done' => false, 'progress' => 60, 'next_tick' => $next, 'message' => "Exported {$total_tables} database tables"];
        }

        $table   = $all_tables[$table_index];
        $tmp_dir = $this->tmpDirForJob($state->id());

        if (!is_dir($tmp_dir)) {
            wp_mkdir_p($tmp_dir);
        }

        // "Skip this table" (Settings -> Advanced, Pro): drop what was written
        // for it and move on. The skip lives in its own option, so the request
        // that was stuck on this table can't undo it (see the check below).
        if (in_array($table, AdvancedOptions::skippedTables($state->id()), true)) {
            $skipped_file = $tmp_dir . '/' . $table . '.sql';
            if (file_exists($skipped_file)) {
                Fs::delete($skipped_file);
            }
            $sql_bytes = $data['sql_bytes'] ?? [];
            unset($sql_bytes[$table]);
            $is_last_table = ($table_index + 1 >= $total_tables);
            if ($is_last_table && $job->pause_site) {
                MaintenanceMode::endBackupPause();
            }
            $state->update([
                'table_index'    => $table_index + 1,
                'table_offset'   => 0,
                'table_last_key' => null,
                'sql_bytes'      => $sql_bytes,
                'next_tick'      => $is_last_table ? ($job->database_only ? 'manifest' : 'files_scan') : 'sql_table',
            ]);
            return [
                'tick'          => 'sql_table',
                'done'          => false,
                'progress'      => (int) ((($table_index + 1) / max($total_tables, 1)) * 60),
                'next_tick'     => $is_last_table ? ($job->database_only ? 'manifest' : 'files_scan') : 'sql_table',
                'current_table' => $all_tables[$table_index + 1] ?? '',
                'table_number'  => min($table_index + 2, $total_tables),
                'table_count'   => $total_tables,
                'message'       => "Skipped table {$table}: it is not in this backup.",
            ];
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- appending chunked INSERT statements across many ticks; WP_Filesystem's put_contents() has no append mode and would require re-reading+rewriting the whole growing .sql file every tick.
        $sql_file  = $tmp_dir . '/' . $table . '.sql';
        $sql_bytes = $data['sql_bytes'] ?? [];

        // Idempotency guard: exportTableChunk() fwrite()s each row BEFORE this
        // method persists the resulting table_offset below — a retried tick
        // from the same $table_offset (a client retry, or a future crash-resume)
        // would otherwise re-write rows already on disk, duplicating them in the
        // restored database. Truncate back to the last ACKNOWLEDGED byte
        // position (recorded alongside table_offset, never ahead of it) before
        // writing anything new.
        $recorded_bytes = (int) ($sql_bytes[$table] ?? 0);
        clearstatcache(true, $sql_file);
        if (file_exists($sql_file) && filesize($sql_file) > $recorded_bytes) {
            $trunc_handle = fopen($sql_file, 'r+');
            if ($trunc_handle) {
                ftruncate($trunc_handle, $recorded_bytes);
                fclose($trunc_handle);
            }
        }

        $handle = fopen($sql_file, 'a');

        if (!$handle) {
            return ['error' => 'Cannot open temp file for table: ' . $table, 'done' => false];
        }

        // Persisted with table_offset and sql_bytes in the same update below,
        // so a retried tick truncates back and re-reads from the same key.
        $after_key = isset($data['table_last_key']) && is_array($data['table_last_key']) ? self::keyFromState($data['table_last_key']) : null;
        $result = $this->exporter->exportTableChunk($handle, $table, $table_offset, ServerLimits::tickBudget(SqlExporter::CHUNK_MAX_SECONDS), $after_key);
        fclose($handle);
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        // Skipped while this request was working on it (a stuck request that
        // finally returned): save nothing, or it would move the backup back
        // onto a table it has already left. The next request drops the file.
        if (in_array($table, AdvancedOptions::skippedTables($state->id()), true)) {
            return ['tick' => 'sql_table', 'done' => false, 'progress' => (int) (($table_index / max($total_tables, 1)) * 60), 'next_tick' => 'sql_table', 'message' => ''];
        }

        $sql_bytes[$table] = $result['bytes'];
        $progress          = (int) (($table_index / max($total_tables, 1)) * 60);

        if ($result['done']) {
            $is_last_table = ($table_index + 1 >= $total_tables);
            if ($is_last_table && $job->pause_site) {
                MaintenanceMode::endBackupPause();
            }
            $state->update([
                'table_index'  => $table_index + 1,
                'table_offset' => 0,
                'table_last_key' => null,
                'sql_bytes'    => $sql_bytes,
                'progress'     => $progress,
                // Stay on sql_table tick — next call will process the next table.
                // Same database_only gate as the entry-point branch above (this is
                // the path actually taken when the LAST table finishes within this
                // same call, which is the common case — the other branch only fires
                // on a follow-up call after table_index was already at the end).
                'next_tick'    => $is_last_table ? ($job->database_only ? 'manifest' : 'files_scan') : 'sql_table',
            ]);
        } else {
            $saved = $state->update([
                'table_offset'   => $result['new_offset'],
                'table_last_key' => self::keyForState($result['last_key'] ?? null),
                'sql_bytes'      => $sql_bytes,
                'progress'       => $progress,
            ]);
            // table_offset always moves on here, so false means the save
            // itself failed (update_option() also returns false for "no
            // change", which can't happen on this branch). Carrying on would
            // re-export the same rows forever from the last saved position.
            if (!$saved) {
                global $wpdb;
                return [
                    'error' => sprintf('Could not save the progress of the backup while exporting table %s%s.', $table, $wpdb->last_error ? ' (' . $wpdb->last_error . ')' : ''),
                    'done'  => false,
                ];
            }
        }

        return [
            'tick'        => 'sql_table',
            'table'       => $table,
            // The table the next request works on: the one a "Skip this
            // table" click means, even when that request never returns.
            'current_table' => $result['done'] ? ($all_tables[$table_index + 1] ?? '') : $table,
            'table_number'  => $result['done'] ? min($table_index + 2, $total_tables) : $table_index + 1,
            'table_count'   => $total_tables,
            'rows'        => $result['rows_written'],
            'done_table'  => $result['done'],
            'done'        => false,
            'progress'    => $progress,
            'next_tick'   => $state->get()['next_tick'] ?? 'sql_table',
            // Per-table messages are opt-in via the Verbose Logging setting (default
            // off — see verboseExportLogging()); continuation chunks stay silent
            // either way. The one-line "Exported N database tables" summary above
            // (when $table_index >= $total_tables) covers the non-verbose case.
            'message'     => ($this->verboseExportLogging($data) && $table_offset === 0)
                ? "Exporting table {$table} (" . ($table_index + 1) . "/{$total_tables})"
                : '',
        ];
    }

    /**
     * Where a keyset-paged selective query continues from (audit P5-M3):
     * 'after_id' (the last ID written, kept beside 'offset' and reset to 0
     * with it) when set; 0 at the start of a stage; null — meaning "keep
     * offset paging" — for a stage an export started before this change was
     * already part-way through. That legacy page returns a last_id, so the
     * stage switches to keyset paging on its next tick.
     */
    private function keysetAfterId(array $data, int $offset): ?int
    {
        $after_id = (int) ($data['after_id'] ?? 0);
        if ($after_id > 0 || $offset === 0) {
            return $after_id;
        }
        return null;
    }

    /**
     * Idempotency guard for the selective SQL ticks — the same mechanism
     * tickFullSqlTable() applies to Full Backup's per-table .sql files (see its
     * own inline comment above) and tickFilesScanChunked() applies to its
     * chunked scan list, generalized so the selective handlers below can share
     * it rather than each re-deriving it.
     *
     * Every selective export*() method fwrite()s its page of INSERT rows to
     * disk BEFORE the calling tick handler persists the resulting offset via
     * $state->update(). If the request dies in between (a PHP timeout, an OOM,
     * a reverse-proxy 504), ExportState still holds the OLD offset, so
     * export-wizard.js's poll() retry — which explicitly assumes retrying a
     * tick is safe — re-runs the same page and appends it a second time.
     * Truncating back to the last ACKNOWLEDGED byte position (recorded only
     * after a write actually completed, via ackSqlBytes() below, and always in
     * the SAME $state->update() call that persists the matching offset — never
     * ahead of it) makes the retry a byte-for-byte no-op.
     *
     * @param array  $data     This tick's ExportState data.
     * @param string $sql_path Full path of the .sql file about to be appended to.
     */
    private function truncateSqlToAcknowledged(array $data, string $sql_path): void
    {
        $sql_bytes      = $data['sql_bytes'] ?? [];
        $key            = pathinfo($sql_path, PATHINFO_FILENAME);
        $recorded_bytes = (int) ($sql_bytes[$key] ?? 0);

        clearstatcache(true, $sql_path);
        if (!file_exists($sql_path) || filesize($sql_path) <= $recorded_bytes) {
            return;
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- truncating a partially-written export .sql file back to a byte offset; WP_Filesystem has no truncate primitive at all.
        $trunc_handle = fopen($sql_path, 'r+');
        if ($trunc_handle) {
            ftruncate($trunc_handle, $recorded_bytes);
            fclose($trunc_handle);
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    /**
     * Companion to truncateSqlToAcknowledged() — returns the updated sql_bytes
     * map to merge into the SAME $state->update() call that persists this
     * tick's new offset. Keeping the two in one update() call is load-bearing:
     * persisting them separately would reopen exactly the window this guard
     * exists to close.
     *
     * Keyed by each file's basename without extension ('posts', 'postmeta',
     * 'terms', etc.) — this can never collide with tickFullSqlTable()'s own use
     * of the same 'sql_bytes' key (keyed by real table name, e.g. 'wp_posts')
     * because tick() dispatches a whole job's lifetime to exactly one of
     * tickFullBackup()/tickSelective(), never both, so one ExportState row is
     * always exactly one mode.
     *
     * @param  array    $data      This tick's ExportState data (for prior entries).
     * @param  string[] $sql_paths Every .sql file this tick actually wrote to.
     * @return array<string,int>
     */
    private function ackSqlBytes(array $data, array $sql_paths): array
    {
        $sql_bytes = $data['sql_bytes'] ?? [];
        foreach ($sql_paths as $path) {
            clearstatcache(true, $path);
            $sql_bytes[pathinfo($path, PATHINFO_FILENAME)] = file_exists($path) ? (int) filesize($path) : 0;
        }
        return $sql_bytes;
    }

    /**
     * Runs $query_fn once per SqlExporter::ID_BATCH_SIZE-sized group of
     * $ids, merging every call's array result into one flat, deduplicated
     * array. For a genuinely one-shot (never itself re-entered across ticks)
     * query that otherwise builds a single WHERE ... IN (...) clause
     * directly from a full, unbounded post-ID list — the content-term
     * discovery query and buildRelatedMediaList()'s several lookups both
     * need this, since none of them are paginated by rows the way
     * postmeta/term_relationships are.
     *
     * @param int[]    $ids
     * @param callable $query_fn function(int[] $batch): array — runs its own
     *                 $wpdb query against just that batch and returns a flat
     *                 array of results.
     * @return array
     */
    private function batchedByIds(array $ids, callable $query_fn): array
    {
        $results = [];
        foreach (array_chunk($ids, SqlExporter::ID_BATCH_SIZE) as $batch) {
            $results = array_merge($results, $query_fn($batch));
        }
        return array_values(array_unique($results));
    }

    /**
     * file_put_contents(), checked against the exact byte length written —
     * not just truthy/falsy. A partial write (some bytes land, then the disk
     * fills) returns a smaller int than the full content length, which a
     * bare "!file_put_contents(...)" check would miss. Several export writes
     * (buildRelatedMediaList()'s media file list, the system-zip batch file
     * list) previously discarded this return value entirely — a failure left
     * a missing or truncated list file that every downstream consumer
     * (addBatch(), `zip -@`) treats as "nothing/less to do", so the whole
     * tick chain reported success with real content silently missing from
     * the package. Mirrors the identical check FileExporter::scan() applies
     * to its own list-file write.
     */
    private function writeChecked(string $path, string $content): bool
    {
        $written = file_put_contents($path, $content);
        return $written !== false && $written === strlen($content);
    }

    private function tickFilesScan(ExportState $state, array $data, ExportJob $job, string $job_id): array
    {
        $tmp_dir = $this->tmpDirForJob($job_id);

        if ($job->chunked_build) {
            return $this->tickFilesScanChunked($state, $data, $job, $job_id, $tmp_dir);
        }

        $resolved     = $this->resolveBackupDirs($job);
        $dirs_to_scan = $resolved['dirs'];
        $missing      = $resolved['missing'];
        $skip_warning = null;

        if (!empty($missing)) {
            if (empty($dirs_to_scan)) {
                // Nothing at all could be resolved. Covers Safe Update's single-item
                // "no backup, no update" contract (one requested slug, that one is
                // missing) and the degenerate multi-item case where every requested
                // item is missing — either way there's nothing to hard-fail *from*,
                // so this stays a fatal error.
                return [
                    'error' => 'Could not find on disk: ' . implode(', ', $missing)
                        . '. No backup was created, so the update was not started.',
                    'done'  => true,
                ];
            }
            // Partial resolution: at least one requested item was found. A single
            // missing/renamed/emptied plugin or theme (e.g. a bare single-file
            // plugin like the classic "Hello Dolly" that never had its own
            // directory to begin with) shouldn't discard an entire multi-item
            // backup — skip it and continue with what was found.
            $skip_warning = 'Skipped (not found on disk): ' . implode(', ', $missing);
        }

        $fe        = $this->makeFileExporter($job);
        $total     = 0;
        $scan_map  = [];
        $dir_index = 0;
        foreach ($dirs_to_scan as $dir => $prefix) {
            $scan_fe = $this->resolveScanFileExporter($job, $dir, $prefix, $fe);
            // Indexed by loop position, not sanitize_key($prefix) —
            // sanitize_key() lowercases and strips non-alphanumeric
            // characters, so two distinct folder names (e.g. 'my.plugin'
            // and 'myplugin') can collide onto the exact same list
            // filename, silently overwriting one directory's file list with
            // another's.
            $list_file = $tmp_dir . '/dir_' . $dir_index . '_list.json';
            $dir_index++;
            $count = $scan_fe->scan($dir, $list_file);
            if ($count === null) {
                return ['error' => 'Could not write the file list (' . $list_file . ') — the disk may be full or the temp directory unwritable.', 'done' => true];
            }
            $total += $count;
            $scan_map[] = [
                'dir'       => $dir,
                'prefix'    => $prefix,
                'list_file' => $list_file,
                'total'     => $count,
            ];
        }

        $use_system_zip = $this->canUseSystemZip();
        $next_tick      = $use_system_zip ? 'manifest' : 'files_batch';

        $state->update([
            'next_tick'          => $next_tick,
            'system_zip_pending' => $use_system_zip,
            'scan_map'           => $scan_map,
            'scan_map_idx'       => 0,
            'files_offset'       => 0,
            'files_total'        => $total,
            'progress'           => 62,
        ]);

        $message = $this->filesFoundMessage($total, $job);
        $result  = [
            'tick'     => 'files_scan',
            'total'    => $total,
            'done'     => false,
            'progress' => 62,
            'next_tick'=> $next_tick,
            'message'  => $message,
        ];
        if ($skip_warning !== null) {
            $result['messages'] = [$message, $skip_warning];
        }
        return $result;
    }

    /**
     * Chunked Build's resumable variant of tickFilesScan()'s listing step —
     * walks the same dirs_to_scan set FileExporter::scanChunk() batch-by-batch
     * across as many ticks as needed instead of one unchunked scan() call per
     * dir. The outer dirs_to_scan loop itself needs its own cursor (which dir
     * index we're on) in addition to scanChunk()'s own inner per-dir cursor —
     * resolveBackupDirs() is cheap (directory resolution, not a file walk) but
     * is still only called ONCE (first tick) and its result persisted, so a
     * plugin/theme installed or removed mid-build can't change which
     * directories this job is scanning partway through.
     *
     * Output goes to a FileList (newline-delimited, streaming) rather than the
     * unchunked path's single JSON array — accumulating results across many
     * ticks via a growing JSON array would mean re-encoding the whole thing on
     * every tick. Named with a distinct .txt extension (vs the unchunked
     * path's .json) so FileExporter::addBatch()/ExportManager::
     * runSystemZipExecBatch() can tell which format a given list_file is in
     * and never misread one as the other.
     */
    private function tickFilesScanChunked(ExportState $state, array $data, ExportJob $job, string $job_id, string $tmp_dir): array
    {
        if (!isset($data['chunked_scan_dirs'])) {
            $resolved     = $this->resolveBackupDirs($job);
            $dirs_to_scan = $resolved['dirs'];
            $missing      = $resolved['missing'];

            if (!empty($missing) && empty($dirs_to_scan)) {
                return [
                    'error' => 'Could not find on disk: ' . implode(', ', $missing)
                        . '. No backup was created, so the update was not started.',
                    'done'  => true,
                ];
            }

            $indexed = [];
            foreach ($dirs_to_scan as $dir => $prefix) {
                $indexed[] = ['dir' => $dir, 'prefix' => $prefix];
            }

            // Computed once here, not per-tick — see resolveScanFileExporter()'s
            // own docblock for why re-running this whole-media-library query on
            // every chunked tick was a real OOM/timeout risk on a large site.
            // Scoped to full_backup/media_backup only — plugin/theme/core
            // backup have no include_image_sizes concept at all (their own
            // scan prefixes never match resolveScanFileExporter()'s image-
            // exclude branches below), so there's nothing to compute for them.
            // media_backup's own scan is rooted directly at the uploads dir
            // (see resolveBackupDirs()), so it needs the bare uploads-relative
            // paths (resolveGeneratedSizeRelPaths()), not the wp-content-relative
            // ones full_backup's 'files/wp-content/' walk needs.
            $image_size_excludes_file = null;
            if (($job->full_backup || $job->media_backup) && !$job->include_image_sizes) {
                $candidate_file = $tmp_dir . '/image_size_excludes.txt';
                $excludes = $job->media_backup ? $this->resolveGeneratedSizeRelPaths() : $this->resolveGeneratedSizeExcludeSet();
                // A failed write here is a soft-degrade, not a hard error:
                // resolveScanFileExporter() already guards every read with
                // file_exists() and falls back to an empty exclude set, which
                // just means generated thumbnail sizes get INCLUDED instead of
                // excluded — a larger backup, never data loss or a broken one —
                // so leave $image_size_excludes_file null rather than failing
                // the whole export over this one optimization.
                if ($this->writeChecked($candidate_file, implode("\n", $excludes))) {
                    $image_size_excludes_file = $candidate_file;
                }
            }

            $state->update([
                'chunked_scan_dirs'         => $indexed,
                'chunked_scan_idx'          => 0,
                'chunked_scan_cursor'       => null,
                'chunked_scan_map'          => [],
                'chunked_scan_total'        => 0,
                'chunked_scan_warning'      => !empty($missing) ? ('Skipped (not found on disk): ' . implode(', ', $missing)) : null,
                'image_size_excludes_file'  => $image_size_excludes_file,
            ]);
            $data = $state->get();
        }

        $dirs   = $data['chunked_scan_dirs'];
        $idx    = (int) $data['chunked_scan_idx'];
        $cursor = $data['chunked_scan_cursor'];

        if ($idx >= count($dirs)) {
            // Defensive only — normal flow always transitions away from this
            // tick (see finishFilesScan() below) the moment the last dir finishes.
            return $this->finishFilesScan($state, $data['chunked_scan_map'], (int) $data['chunked_scan_total'], $data['chunked_scan_warning'] ?? null, $job);
        }

        $entry_dir    = $dirs[$idx]['dir'];
        $entry_prefix = $dirs[$idx]['prefix'];
        $fe           = $this->makeFileExporter($job);
        $scan_fe      = $this->resolveScanFileExporter($job, $entry_dir, $entry_prefix, $fe, $data['image_size_excludes_file'] ?? null);

        // Indexed by $idx (this entry's position in $dirs), not
        // sanitize_key($entry_prefix) — see tickFilesScan()'s identical fix
        // and comment for why a sanitized prefix can collide two distinct
        // directories onto the same list filename.
        $list_file = $tmp_dir . '/dir_' . $idx . '_chunked_list.txt';
        $list      = new FileList($list_file);
        $dir_found = 0;
        if ($cursor === null) {
            // Checked — a failure here (the tmp dir vanished, a permissions
            // problem) previously passed unnoticed, and every scanChunk()
            // call for this whole directory would then silently write to
            // (or rather fail to write to) a list file that never got reset,
            // mixing in stale entries from an earlier failed attempt at best.
            if (!$list->reset()) {
                return ['error' => 'Could not create the file list (' . $list_file . ') — the disk may be full or the temp directory unwritable.', 'done' => true];
            }
        } else {
            $dir_found = (int) ($data['chunked_scan_dir_found'] ?? 0);
            // Idempotency guard: scanChunk() commits found entries to $list
            // via appendMany() BEFORE this method persists the resulting
            // chunked_scan_cursor below — a retried tick from the same
            // cursor (a client retry, or a future crash-resume) would
            // otherwise duplicate those entries. Truncate the list back to
            // the last ACKNOWLEDGED byte position first.
            $recorded_bytes = (int) ($data['chunked_scan_list_bytes'] ?? 0);
            clearstatcache(true, $list_file);
            if (file_exists($list_file) && filesize($list_file) > $recorded_bytes) {
                $list->truncateTo($recorded_bytes);
            }
        }

        $result = $scan_fe->scanChunk($entry_dir, $list, $cursor, ServerLimits::tickBudget(FileExporter::LIST_MAX_SECONDS));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => true];
        }

        if (!$result['done']) {
            // A running total (this directory's own count-so-far, via
            // scanChunk()'s own 'added' — never $list->count(), which would
            // mean re-reading the whole list file from scratch every single
            // tick purely to build this) rather than $list->count() itself.
            // Deliberately a SEPARATE 'scanned' field, not folded into
            // 'message' (which would print a new, permanent log-panel line
            // on every single tick — potentially thousands of them across a
            // large scan, reproducing the unrelated quadratic-log-growth
            // issue this codebase already avoids elsewhere for exactly this
            // tick type). 'message' stays '' as before; only the client-side
            // stall watchdog's fingerprint needs to see this value change.
            $dir_found += (int) ($result['added'] ?? 0);
            clearstatcache(true, $list_file);
            $state->update([
                'chunked_scan_cursor'     => $result['cursor'],
                'chunked_scan_dir_found'  => $dir_found,
                // High-water mark for the idempotency guard above — recorded
                // AFTER scanChunk()'s own appendMany() already committed, so
                // it always reflects bytes actually acknowledged as belonging
                // to this cursor position.
                'chunked_scan_list_bytes' => file_exists($list_file) ? filesize($list_file) : 0,
            ]);
            $total_so_far = (int) $data['chunked_scan_total'] + $dir_found;
            // Total file count isn't known until scanning finishes, so this phase
            // can't interpolate progress the way the byte-budgeted zip phase does
            // (see advanceZipExecBatch()) — hold at a flat value between the
            // 60% the SQL phase left off at and the 62% the unchunked scan jumps
            // straight to, rather than a misleading fake ramp.
            return [
                'tick'      => 'files_scan',
                'done'      => false,
                'progress'  => 60,
                'next_tick' => 'files_scan',
                'message'   => '',
                // See the comment above — read only by the client's stall
                // watchdog (progressFingerprint()), never displayed.
                'scanned'   => $total_so_far,
            ];
        }

        // This directory is fully scanned — record it and move to the next one.
        $dir_total  = $list->count();
        $scan_map   = $data['chunked_scan_map'];
        $scan_map[] = [
            'dir'       => $entry_dir,
            'prefix'    => $entry_prefix,
            'list_file' => $list_file,
            'total'     => $dir_total,
        ];
        $total    = (int) $data['chunked_scan_total'] + $dir_total;
        $next_idx = $idx + 1;

        if ($next_idx < count($dirs)) {
            $state->update([
                'chunked_scan_idx'        => $next_idx,
                'chunked_scan_cursor'     => null,
                'chunked_scan_map'        => $scan_map,
                'chunked_scan_total'      => $total,
                'chunked_scan_dir_found'  => 0,
                'chunked_scan_list_bytes' => 0,
            ]);
            return [
                'tick'      => 'files_scan',
                'done'      => false,
                'progress'  => 60,
                'next_tick' => 'files_scan',
                'message'   => '',
                // Consistent shape with the resume-tick response above — see
                // its own comment on why this field exists.
                'scanned'   => $total,
            ];
        }

        return $this->finishFilesScan($state, $scan_map, $total, $data['chunked_scan_warning'] ?? null, $job);
    }

    /**
     * "Found N files to include" reads as a failure when N is 0 — but a
     * plugin_backup/full_backup/selective job with every requested plugin
     * fetchable from WordPress.org (job->plugins_from_repo, populated by
     * applyPluginRepoAvailability() whenever "Bundle plugin files" is
     * unchecked — see Safe Update's own Settings description) legitimately
     * bundles zero files while still doing real, useful work: those plugins
     * are still fully accounted for in the manifest and will be reinstalled
     * on restore (ImportManager::tickRestorePluginRepoDownload()). Surface
     * that count affirmatively instead of leaving the reader to wonder
     * whether "0 files" means the backup is empty/broken.
     */
    private function filesFoundMessage(int $total, ExportJob $job, string $noun = 'files to include'): string
    {
        $repo_count = count($job->plugins_from_repo);
        if ($repo_count === 0) {
            return "Found {$total} {$noun}";
        }
        $plugin_word = $repo_count === 1 ? 'plugin' : 'plugins';
        if ($total === 0) {
            return "{$repo_count} {$plugin_word} will be fetched from WordPress.org on restore — no other {$noun}";
        }
        return "Found {$total} {$noun} ({$repo_count} {$plugin_word} will be fetched from WordPress.org on restore instead)";
    }

    /**
     * Shared tail end of tickFilesScan()/tickFilesScanChunked() — decides
     * files_batch vs manifest exactly as today's unchunked path already does
     * (canUseSystemZip() doesn't care how the list was built) and clears the
     * chunked-scan-only bookkeeping now that scan_map has fully absorbed it.
     */
    private function finishFilesScan(ExportState $state, array $scan_map, int $total, ?string $skip_warning, ExportJob $job): array
    {
        $use_system_zip = $this->canUseSystemZip();
        $next_tick      = $use_system_zip ? 'manifest' : 'files_batch';

        $state->update([
            'next_tick'            => $next_tick,
            'system_zip_pending'   => $use_system_zip,
            'scan_map'             => $scan_map,
            'scan_map_idx'         => 0,
            'files_offset'         => 0,
            'files_total'          => $total,
            'progress'             => 62,
            'chunked_scan_dirs'    => null,
            'chunked_scan_idx'     => null,
            'chunked_scan_cursor'  => null,
            'chunked_scan_map'     => null,
            'chunked_scan_total'   => null,
            'chunked_scan_warning' => null,
        ]);

        $message = $this->filesFoundMessage($total, $job);
        $result  = [
            'tick'     => 'files_scan',
            'total'    => $total,
            'done'     => false,
            'progress' => 62,
            'next_tick'=> $next_tick,
            'message'  => $message,
        ];
        if ($skip_warning !== null) {
            $result['messages'] = [$message, $skip_warning];
        }
        return $result;
    }

    private function tickFilesBatch(ExportState $state, array $data, ExportJob $job, string $job_id): array
    {
        $scan_map     = $data['scan_map']     ?? [];
        $scan_map_idx = (int) ($data['scan_map_idx'] ?? 0);
        $files_offset = (int) ($data['files_offset']  ?? 0);
        $files_total  = (int) ($data['files_total']   ?? 0);

        if ($scan_map_idx >= count($scan_map)) {
            $state->update(['next_tick' => 'manifest', 'progress' => 88]);
            return ['tick' => 'files_batch', 'done' => false, 'progress' => 88, 'next_tick' => 'manifest', 'message' => 'All files batched'];
        }

        $entry     = $scan_map[$scan_map_idx];
        $zip_path  = $this->tempZipPath($job_id);
        $archive   = new PackageArchive($zip_path);
        if (!$archive->open()) {
            return ['error' => 'Could not open the package archive for writing (' . $archive->lastError() . ').', 'done' => true];
        }

        $result = $this->makeFileExporter($job)->addBatch(
            $entry['list_file'],
            $entry['dir'],
            $entry['prefix'],
            $files_offset,
            $archive,
            $entry['total'] ?? null
        );

        // A failed close() silently discards this whole batch's queued entries
        // while leaving a still-valid archive — never advance the cursor past it.
        if (!$archive->close()) {
            return ['error' => 'Failed to write ' . $result['added'] . ' file(s) into the package (' . $archive->lastError() . '). The export was stopped so an incomplete package is not produced.', 'done' => true];
        }

        $entries_added = (int) ($data['zip_entries_added'] ?? 0) + (int) $result['added'];

        // Calculate overall progress: 62% → 88% across all files
        $files_done_so_far = 0;
        for ($i = 0; $i < $scan_map_idx; $i++) {
            $files_done_so_far += $scan_map[$i]['total'];
        }
        $files_done_so_far += $result['new_offset'];
        $progress = 62 + (int) (($files_done_so_far / max($files_total, 1)) * 26);

        // Folder currently being processed, for the else-branch message below —
        // computed before the state update so we can compare against the
        // previously-shown folder and only emit a line when it actually changes,
        // the same "one line per item, not per tick" convention plugin_backup/
        // theme_backup already use for their "Backed up <slug>" messages.
        $label       = $this->currentFolderLabel($result['last_rel'] ?? '');
        $folder_name = rtrim($label, '/');
        if ($folder_name === '') {
            $folder_name = trim(str_replace('files/', '', $entry['prefix']), '/');
        }
        $last_shown_folder = $data['last_shown_folder'] ?? '';

        if ($result['done']) {
            $next_idx = $scan_map_idx + 1;
            $state->update([
                'scan_map_idx'       => $next_idx,
                'files_offset'       => 0,
                'progress'           => $progress,
                'next_tick'          => ($next_idx >= count($scan_map)) ? 'manifest' : 'files_batch',
                'last_shown_folder'  => $folder_name,
                'zip_entries_added'  => $entries_added,
            ]);
        } else {
            $state->update([
                'files_offset'       => $result['new_offset'],
                'progress'           => $progress,
                'last_shown_folder'  => $folder_name,
                'zip_entries_added'  => $entries_added,
            ]);
        }

        $current = $state->get();

        // For named-dir backups: suppress chunk messages, log only when that dir is fully done.
        if ($job->plugin_backup) {
            $slug    = trim(str_replace('plugins/', '', $entry['prefix']), '/');
            $message = $result['done'] ? 'Backed up ' . $slug : '';
        } elseif ($job->theme_backup) {
            $slug    = trim(str_replace('themes/', '', $entry['prefix']), '/');
            $message = $result['done'] ? 'Backed up theme: ' . $slug : '';
        } else {
            $message = ($folder_name !== $last_shown_folder) ? $folder_name : '';
        }

        return [
            'tick'       => 'files_batch',
            'added'      => $result['added'],
            'done'       => false,
            'progress'   => $current['progress'] ?? 0,
            'next_tick'  => $current['next_tick'] ?? 'files_batch',
            'message'    => $message,
        ];
    }

    /**
     * Derives a short "currently processing" folder label from the relative
     * path of the last file archived in a batch — e.g. 'plugins/woocommerce/',
     * 'themes/twentytwentyfour/', 'uploads/2024/03/', 'mu-plugins/'. Used by
     * tickFilesBatch() to make Full Backup's single, undifferentiated
     * wp-content/core scan report which subfolder it's currently in, instead
     * of a static message that never changes across tens of thousands of files.
     */
    private function currentFolderLabel(string $rel): string
    {
        $dir = trim(dirname($rel), '/');
        if ($dir === '' || $dir === '.') {
            return '';
        }

        $segments = explode('/', $dir);
        $label    = implode('/', array_slice($segments, 0, 2));

        return $label . '/';
    }

    // =========================================================================
    // Selective ticks (unchanged logic, reorganised)
    // =========================================================================

    private function tickSelective(ExportState $state, array $data, ExportJob $job, string $tick, string $job_id): array
    {
        $tmp_dir = $this->tmpDirForJob($job_id);

        // Opt-in pause (Selective/Tracking Deploy): on, and refreshed, for
        // every step that reads the database; off for every other step, so
        // plugin/theme/media files are copied with the site back up. The
        // short sql_attach step between file steps pauses again briefly.
        // Failure/cancel/crash/expiry as for Full Backup (cleanupJob(),
        // MaintenanceMode::clearOnFatal(), MAX_AGE).
        if ($job->pause_site) {
            if (strncmp($tick, 'sql_', 4) === 0) {
                MaintenanceMode::startBackupPause();
            } else {
                MaintenanceMode::endBackupPause();
            }
        }

        switch ($tick) {
            case 'sql_posts':
                return $this->tickSqlPosts($state, $data, $job, $tmp_dir);
            case 'sql_postmeta':
                return $this->tickSqlPostmeta($state, $data, $job, $tmp_dir);
            case 'sql_terms':
                return $this->tickSqlTerms($state, $data, $job, $tmp_dir);
            case 'sql_term_taxonomy':
                return $this->tickSqlTermTaxonomy($state, $data, $job, $tmp_dir);
            case 'sql_term_relationships':
                return $this->tickSqlTermRelationships($state, $data, $job, $tmp_dir);
            case 'sql_termmeta':
                return $this->tickSqlTermMeta($state, $data, $job, $tmp_dir);
            case 'sql_options':
                return $this->tickSqlOptions($state, $data, $job, $tmp_dir);
            case 'plugin_theme_files_scan':
                return $this->tickPluginThemeFilesScan($state, $data, $job, $tmp_dir, $job_id);
            case 'plugin_theme_files_batch':
                return $this->tickPluginThemeFilesBatch($state, $data, $job, $tmp_dir, $job_id);
            case 'media_scan':
                return $this->tickMediaScan($state, $data, $job, $tmp_dir, $job_id);
            case 'sql_attach':
                return $this->tickSqlAttach($state, $data, $tmp_dir);
            case 'media_batch':
                return $this->tickMediaBatch($state, $data, $job, $tmp_dir, $job_id);
            case 'manifest':
                return $this->tickManifest($state, $data, $job, $job_id);
            case 'selective_zip_exec':
                return $this->tickSelectiveZipExec($state, $data, $job_id);
            case 'done':
                return $this->tickDone($state, $data, $job, $job_id);
        }

        return ['error' => 'Unknown selective tick: ' . $tick, 'done' => true];
    }

    private function tickSqlPosts(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $offset = (int) ($data['offset'] ?? 0);

        $divi_types  = in_array('divi', $job->option_groups, true) ? $this->resolveDiviTemplatePostTypes() : [];
        $style_types = in_array('theme_settings', $job->option_groups, true) ? $this->resolveGlobalStylesPostType() : [];
        $acf_types   = $this->resolveAcfConfigPostTypes($job);

        $types = array_unique(array_filter(array_merge(
            $job->post_types,
            $job->include_menus ? ['nav_menu_item', 'wp_navigation'] : [],
            ($job->include_media && $job->media_mode !== 'related') ? ['attachment'] : [],
            $divi_types,
            $style_types,
            $acf_types
        )));

        $sql_path      = $tmp_dir . '/posts.sql';
        $post_ids_path = $tmp_dir . '/post_ids.txt';
        $this->truncateSqlToAcknowledged($data, $sql_path);
        $this->truncateSqlToAcknowledged($data, $post_ids_path);
        $result = $this->exporter->exportPosts($types, $offset, $sql_path, $this->resolveNarrowedPostIds($job), $this->keysetAfterId($data, $offset));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        // Every exported post ID is appended to a newline-delimited file
        // instead of accumulated into an ExportState array — a full-site
        // export's post count is unbounded, and re-serializing an
        // ever-growing array into a single wp_options row on every tick (the
        // old behavior) doesn't scale, on top of the downstream IN(...)
        // placeholder-count risk this same list caused for postmeta/
        // term_relationships/content-term discovery/related-media queries
        // (see SqlExporter::ID_BATCH_SIZE and this file's other tick methods
        // that now batch by it). Uses the same generic truncate-guard
        // (truncateSqlToAcknowledged()/ackSqlBytes(), keyed by filename) a
        // retried tick already relies on for the .sql files alongside it.
        if (!(new FileList($post_ids_path))->appendMany(array_map('strval', $result['post_ids']))) {
            return ['error' => 'Could not write the post ID list (' . $post_ids_path . ') — the disk may be full or the temp directory unwritable.', 'done' => false];
        }

        $done = $result['done'];

        $state->update([
            'next_tick' => $done ? 'sql_postmeta' : 'sql_posts',
            'offset'    => $done ? 0 : $offset + SqlExporter::CHUNK_SIZE,
            'after_id'  => $done ? 0 : (int) ($result['last_id'] ?? 0),
            'sql_bytes' => $this->ackSqlBytes($data, [$sql_path, $post_ids_path]),
            'progress'  => $done ? 15 : max(5, (int) (($offset / max($result['total'], 1)) * 15)),
        ]);

        $current = $state->get();

        // Describe what's actually contributing to this tick's rows rather than a
        // blanket "Exporting posts..." — e.g. a Theme & Plugin Settings-only export
        // (no post types/menus ticked) still exports one hidden wp_global_styles
        // post, and "posts" reads as misleading when nothing from the Posts picker
        // is involved at all.
        $labels = [];
        if (!empty($job->post_types)) { $labels[] = 'posts'; }
        if ($job->include_menus) { $labels[] = 'menu items'; }
        if ($job->include_media && $job->media_mode !== 'related') { $labels[] = 'media'; }
        if (!empty($divi_types)) { $labels[] = 'Divi templates'; }
        if (!empty($style_types)) { $labels[] = 'theme style data'; }
        if (!empty($acf_types)) { $labels[] = 'SCF/ACF configuration'; }

        $message = ($result['row_count'] > 0 && !empty($labels))
            ? 'Exporting ' . implode(', ', $labels) . '…'
            : '';

        return ['tick' => 'sql_posts', 'rows' => $result['row_count'], 'done' => false,
                'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                'message' => $message];
    }

    /**
     * Post IDs feed postmeta's WHERE post_id IN (...) clause, and a
     * full-site export's post count is unbounded — so rather than one query
     * covering every exported post ID at once, this pages through the
     * post_ids.txt list (see tickSqlPosts()) in SqlExporter::ID_BATCH_SIZE
     * groups, fully exhausting each group's postmeta rows (the existing
     * row-offset pagination, now scoped to just the current group) before
     * advancing to the next. 'id_batch_index' is a generic, reused-across-
     * stages counter exactly like 'offset' already is — safe because each
     * stage resets it to 0 on its own completion before the next stage's
     * tick ever reads it.
     */
    private function tickSqlPostmeta(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $offset         = (int) ($data['offset'] ?? 0);
        $id_batch_index = (int) ($data['id_batch_index'] ?? 0);
        $batch_ids      = array_map('intval', (new FileList($tmp_dir . '/post_ids.txt'))->slice($id_batch_index * SqlExporter::ID_BATCH_SIZE, SqlExporter::ID_BATCH_SIZE));

        $sql_path = $tmp_dir . '/postmeta.sql';
        $this->truncateSqlToAcknowledged($data, $sql_path);

        if (empty($batch_ids)) {
            // No post IDs at all (an options/widgets-only export), or every
            // batch has already been fully consumed — either way, done.
            $state->update([
                'next_tick'      => 'sql_terms',
                'offset'         => 0,
                'after_id'       => 0,
                'id_batch_index' => 0,
                'sql_bytes'      => $this->ackSqlBytes($data, [$sql_path]),
                'progress'       => 30,
            ]);
            $current = $state->get();
            return ['tick' => 'sql_postmeta', 'rows' => 0, 'done' => false,
                    'progress' => $current['progress'], 'next_tick' => $current['next_tick'], 'message' => ''];
        }

        $result = $this->exporter->exportPostmeta($batch_ids, $offset, $sql_path, $this->keysetAfterId($data, $offset));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $batch_done    = $result['done'];
        $is_last_batch = count($batch_ids) < SqlExporter::ID_BATCH_SIZE;

        if ($batch_done && $is_last_batch) {
            $next_tick     = 'sql_terms';
            $next_offset   = 0;
            $next_id_batch = 0;
            $progress      = 30;
        } elseif ($batch_done) {
            // This batch's postmeta rows are fully exported, but the ID list
            // has more IDs after it — advance to the next batch, restarting
            // the row offset within it.
            $next_tick     = 'sql_postmeta';
            $next_offset   = 0;
            $next_id_batch = $id_batch_index + 1;
            $progress      = 20;
        } else {
            $next_tick     = 'sql_postmeta';
            $next_offset   = $offset + SqlExporter::CHUNK_SIZE;
            $next_id_batch = $id_batch_index;
            $progress      = 20;
        }

        $state->update([
            'next_tick'      => $next_tick,
            'offset'         => $next_offset,
            // Keyset position within this ID batch; restarts with each batch.
            'after_id'       => $batch_done ? 0 : (int) ($result['last_id'] ?? 0),
            'id_batch_index' => $next_id_batch,
            'sql_bytes'      => $this->ackSqlBytes($data, [$sql_path]),
            'progress'       => $progress,
        ]);

        $current = $state->get();
        return ['tick' => 'sql_postmeta', 'rows' => $result['row_count'], 'done' => false,
                'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                'message' => $result['row_count'] > 0 ? 'Exporting post meta…' : ''];
    }

    /**
     * Two internal sub-stages, both feeding the same 'term_ids_to_export' accumulator that
     * tickSqlTermTaxonomy() consumes:
     *   'menu'    — chunked export of ALL nav_menu terms site-wide (only when include_menus),
     *               unchanged from the original menu-only implementation.
     *   'content' — one-shot discovery, then chunked export of whatever OTHER terms
     *               (categories, tags, Divi Library's scope/layout_type/module_width,
     *               etc.) the exported posts' term_relationships actually reference —
     *               always runs, since term_relationships.sql already exports those
     *               rows for any exported post regardless of taxonomy
     *               (SelectiveQueryBuilder::termRelationshipsQuery()), so their
     *               term/term_taxonomy definitions must travel too or the
     *               relationship rows point at nothing on import.
     */
    private function tickSqlTerms(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $stage = $data['terms_stage'] ?? ($job->include_menus ? 'menu' : 'content');

        // Capture menu location assignments and auto-add-pages settings once, up front —
        // direct queries independent of the chunked terms export below (so they're
        // unaffected by which offset/chunk or stage we're on).
        $menu_locations = $data['menu_locations'] ?? null;
        if ($menu_locations === null) {
            $menu_locations = $job->include_menus ? $this->exporter->exportMenuLocations() : [];
        }
        $menu_auto_add = $data['menu_auto_add'] ?? null;
        if ($menu_auto_add === null) {
            $menu_auto_add = $job->include_menus ? $this->exporter->exportMenuAutoAdd() : [];
        }

        if ($stage === 'menu') {
            $offset   = (int) ($data['offset'] ?? 0);
            $sql_path = $tmp_dir . '/terms.sql';
            $this->truncateSqlToAcknowledged($data, $sql_path);
            $result = $this->exporter->exportMenuTerms($offset, $sql_path);

            if (isset($result['error'])) {
                return ['error' => $result['error'], 'done' => false];
            }

            $term_ids = array_unique(array_merge($data['term_ids_to_export'] ?? [], $result['term_ids']));
            $done     = $result['done'];

            $state->update([
                'next_tick'          => 'sql_terms',
                'terms_stage'        => $done ? 'content' : 'menu',
                'offset'             => $done ? 0 : $offset + SqlExporter::CHUNK_SIZE,
                'term_ids_to_export' => $term_ids,
                'menu_locations'     => $menu_locations,
                'menu_auto_add'      => $menu_auto_add,
                'sql_bytes'          => $this->ackSqlBytes($data, [$sql_path]),
                'progress'           => $done ? 38 : 35,
            ]);

            $current = $state->get();
            return ['tick' => 'sql_terms', 'rows' => $result['row_count'], 'done' => false,
                    'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                    'message' => $result['row_count'] > 0 ? 'Exporting menus…' : ''];
        }

        // 'content' stage — discovery runs ONCE (persisted as 'content_term_ids'),
        // then the export pages through that list across ticks exactly like the menu
        // stage above and tickSqlTermTaxonomy()/tickSqlTermRelationships()/
        // tickSqlTermMeta() below. It previously called exportTermsByIds() at a
        // hardcoded offset 0 and discarded the returned 'done' flag, so any site with
        // more than SqlExporter::CHUNK_SIZE (2,000) distinct content terms shipped
        // term_taxonomy rows — that stage IS chunked, over the full discovered id
        // list — with no matching wp_terms rows behind them.
        $existing_ids = $data['term_ids_to_export'] ?? [];

        // Discovery is deliberately NOT repeated per tick: array_diff() against
        // term_ids_to_export would return an empty set the moment the ids are merged
        // in, and re-running the DISTINCT term_relationships join over every exported
        // post ID is by far the most expensive query in this stage. array_key_exists()
        // (not ??) so a legitimately empty discovery isn't mistaken for "not yet run".
        if (array_key_exists('content_term_ids', $data)) {
            $new_ids = (array) $data['content_term_ids'];
        } else {
            // Batched by post-ID group (SqlExporter::ID_BATCH_SIZE) rather
            // than one query covering every exported post ID at once — see
            // batchedByIds()'s own docblock. Reads the full post_ids.txt
            // list into memory here (this is the one place in the whole
            // pipeline that does) since this discovery step is itself a
            // one-shot operation, not something re-entered per tick.
            $all_post_ids = array_map('intval', (new FileList($tmp_dir . '/post_ids.txt'))->slice(0, PHP_INT_MAX));
            $discovered_term_ids = $this->batchedByIds($all_post_ids, function (array $batch): array {
                return $this->exporter->exportContentTermTaxonomyIds($batch)['term_ids'];
            });
            $new_ids = array_values(array_diff($discovered_term_ids, $existing_ids));
        }

        $offset   = (int) ($data['offset'] ?? 0);
        $sql_path = $tmp_dir . '/terms.sql';
        $done     = true;
        $rows     = 0;

        if (!empty($new_ids)) {
            // Truncates back past only THIS tick's own prior attempt — the menu stage
            // (if any) acked its bytes on its own final tick, and every completed
            // content tick acks again, so the mark only ever moves forward and the
            // rows below it are never discarded.
            $this->truncateSqlToAcknowledged($data, $sql_path);
            $result = $this->exporter->exportTermsByIds($new_ids, $offset, $sql_path);
            if (isset($result['error'])) {
                return ['error' => $result['error'], 'done' => false];
            }
            $done = (bool) $result['done'];
            $rows = (int) $result['row_count'];
        }

        $state->update([
            'next_tick'   => $done ? 'sql_term_taxonomy' : 'sql_terms',
            // Persisted explicitly so a re-entry never has to fall back on the
            // include_menus-derived default at the top of this method.
            'terms_stage' => 'content',
            'offset'      => $done ? 0 : $offset + SqlExporter::CHUNK_SIZE,
            // Cleared on completion: 'offset' resets to 0 in the same update, so a
            // stale non-empty list plus offset 0 would re-export page one. Also frees
            // the transient duplicate of the id list from the state option.
            'content_term_ids'   => $done ? [] : $new_ids,
            // Merged only when the whole list has been written. Merging incrementally
            // would make a crash-then-rediscover diff away the ids already merged and
            // silently drop the un-exported tail — the exact class of bug being fixed.
            'term_ids_to_export' => $done
                ? array_values(array_unique(array_merge($existing_ids, $new_ids)))
                : $existing_ids,
            'menu_locations' => $menu_locations,
            'menu_auto_add'  => $menu_auto_add,
            'sql_bytes'      => $this->ackSqlBytes($data, [$sql_path]),
            'progress'       => $done ? 40 : 39,
        ]);

        $current = $state->get();
        return ['tick' => 'sql_terms', 'rows' => $rows, 'done' => false,
                'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                'message' => $rows > 0 ? 'Exporting terms…' : ''];
    }

    private function tickSqlTermTaxonomy(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $offset        = (int) ($data['offset'] ?? 0);
        $term_ids      = $data['term_ids_to_export'] ?? [];
        $all_tt_ids    = $data['term_taxonomy_ids'] ?? [];

        $sql_path = $tmp_dir . '/term_taxonomy.sql';
        $this->truncateSqlToAcknowledged($data, $sql_path);
        $result = $this->exporter->exportTermTaxonomy($term_ids, $offset, $sql_path);

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        // Accumulated across pages (not overwritten each tick) — tickSqlTermRelationships()
        // consumes the FULL set once this tick reports done, not just the last page's worth.
        $all_tt_ids = array_unique(array_merge($all_tt_ids, $result['term_taxonomy_ids']));
        $done       = $result['done'];

        $state->update([
            'next_tick'          => $done ? 'sql_term_relationships' : 'sql_term_taxonomy',
            'offset'             => $done ? 0 : $offset + SqlExporter::CHUNK_SIZE,
            'term_taxonomy_ids'  => $all_tt_ids,
            'sql_bytes'          => $this->ackSqlBytes($data, [$sql_path]),
            'progress'           => $done ? 50 : 45,
        ]);

        $current = $state->get();
        return ['tick' => 'sql_term_taxonomy', 'rows' => $result['row_count'], 'done' => false,
                'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                'message' => $result['row_count'] > 0 ? 'Exporting term taxonomy…' : ''];
    }

    /**
     * Two sub-stages, tracked via 'term_rel_stage':
     *   'tt'    — term_taxonomy_id-based rows (nav_menu membership, Divi
     *             Library taxonomies) — queried ONCE with no post_ids
     *             condition at all, since $data['term_taxonomy_ids'] is
     *             typically small (distinct term_taxonomy rows referenced,
     *             not one per exported post) and unaffected by this item.
     *   'posts' — object_id-based rows, batched by post-ID group
     *             (SqlExporter::ID_BATCH_SIZE) exactly like tickSqlPostmeta().
     * Split into two separate SelectiveQueryBuilder::termRelationshipsQuery()
     * calls (each already supports being given only one of its two ID lists —
     * no change needed there) rather than one combined
     * "object_id IN (batch) OR term_taxonomy_id IN (all_tt_ids)" query per
     * batch: that would re-match and re-export every term_taxonomy_id-based
     * row on EVERY post-ID batch, duplicating them in term_relationships.sql.
     */
    private function tickSqlTermRelationships(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $offset = (int) ($data['offset'] ?? 0);
        $stage  = $data['term_rel_stage'] ?? 'tt';
        $sql_path = $tmp_dir . '/term_relationships.sql';
        $this->truncateSqlToAcknowledged($data, $sql_path);

        if ($stage === 'tt') {
            $tt_ids = $data['term_taxonomy_ids'] ?? [];
            $result = $this->exporter->exportTermRelationships([], $tt_ids, $offset, $sql_path);

            if (isset($result['error'])) {
                return ['error' => $result['error'], 'done' => false];
            }

            $done = $result['done'];
            $state->update([
                'next_tick'      => 'sql_term_relationships',
                'term_rel_stage' => $done ? 'posts' : 'tt',
                'offset'         => $done ? 0 : $offset + SqlExporter::CHUNK_SIZE,
                'id_batch_index' => 0,
                'sql_bytes'      => $this->ackSqlBytes($data, [$sql_path]),
                'progress'       => 55,
            ]);

            $current = $state->get();
            return ['tick' => 'sql_term_relationships', 'rows' => $result['row_count'], 'done' => false,
                    'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                    'message' => $result['row_count'] > 0 ? 'Exporting term relationships…' : ''];
        }

        // 'posts' stage
        $id_batch_index = (int) ($data['id_batch_index'] ?? 0);
        $batch_ids      = array_map('intval', (new FileList($tmp_dir . '/post_ids.txt'))->slice($id_batch_index * SqlExporter::ID_BATCH_SIZE, SqlExporter::ID_BATCH_SIZE));

        if (empty($batch_ids)) {
            $state->update([
                'next_tick'      => 'sql_termmeta',
                'term_rel_stage' => 'tt',
                'offset'         => 0,
                'id_batch_index' => 0,
                'sql_bytes'      => $this->ackSqlBytes($data, [$sql_path]),
                'progress'       => 60,
            ]);
            $current = $state->get();
            return ['tick' => 'sql_term_relationships', 'rows' => 0, 'done' => false,
                    'progress' => $current['progress'], 'next_tick' => $current['next_tick'], 'message' => ''];
        }

        // Skip rows the 'tt' stage already wrote: menu items are exported
        // posts too, so their menu rows match both stages (they used to be
        // written twice, and every second copy failed on import as a
        // "Duplicate entry").
        $result = $this->exporter->exportTermRelationships($batch_ids, [], $offset, $sql_path, array_map('intval', $data['term_taxonomy_ids'] ?? []));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $batch_done    = $result['done'];
        $is_last_batch = count($batch_ids) < SqlExporter::ID_BATCH_SIZE;

        if ($batch_done && $is_last_batch) {
            $next_tick       = 'sql_termmeta';
            $next_stage      = 'tt';
            $next_offset     = 0;
            $next_id_batch   = 0;
            $progress        = 60;
        } elseif ($batch_done) {
            $next_tick     = 'sql_term_relationships';
            $next_stage    = 'posts';
            $next_offset   = 0;
            $next_id_batch = $id_batch_index + 1;
            $progress      = 55;
        } else {
            $next_tick     = 'sql_term_relationships';
            $next_stage    = 'posts';
            $next_offset   = $offset + SqlExporter::CHUNK_SIZE;
            $next_id_batch = $id_batch_index;
            $progress      = 55;
        }

        $state->update([
            'next_tick'      => $next_tick,
            'term_rel_stage' => $next_stage,
            'offset'         => $next_offset,
            'id_batch_index' => $next_id_batch,
            'sql_bytes'      => $this->ackSqlBytes($data, [$sql_path]),
            'progress'       => $progress,
        ]);

        $current = $state->get();
        return ['tick' => 'sql_term_relationships', 'rows' => $result['row_count'], 'done' => false,
                'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                'message' => $result['row_count'] > 0 ? 'Exporting term relationships…' : ''];
    }

    private function tickSqlTermMeta(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $offset    = (int) ($data['offset'] ?? 0);
        $term_ids  = $data['term_ids_to_export'] ?? [];
        $sql_path  = $tmp_dir . '/termmeta.sql';
        $this->truncateSqlToAcknowledged($data, $sql_path);
        $result    = $this->exporter->exportTermMeta($term_ids, $offset, $sql_path, $this->keysetAfterId($data, $offset));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $done = $result['done'];
        $state->update([
            'next_tick' => $done ? 'sql_options' : 'sql_termmeta',
            'offset'    => $done ? 0 : $offset + SqlExporter::CHUNK_SIZE,
            'after_id'  => $done ? 0 : (int) ($result['last_id'] ?? 0),
            'sql_bytes' => $this->ackSqlBytes($data, [$sql_path]),
            'progress'  => $done ? 65 : 62,
        ]);

        $current = $state->get();
        return ['tick' => 'sql_termmeta', 'rows' => $result['row_count'], 'done' => false,
                'progress' => $current['progress'], 'next_tick' => $current['next_tick'],
                'message' => $result['row_count'] > 0 ? 'Exporting term meta…' : ''];
    }

    private function tickSqlOptions(ExportState $state, array $data, ExportJob $job, string $tmp_dir): array
    {
        $names = $job->options_keys ?: $this->exporter->getSafeOptionNames(
            $job->option_groups,
            $this->resolveOptionThemeSlugs($job)
        );

        if (empty($names)) {
            $next = $this->afterOptionsTick($job);
            $state->update(['next_tick' => $next, 'options_keys' => [], 'progress' => 70]);
            return ['tick' => 'sql_options', 'rows' => 0, 'done' => false,
                    'progress' => 70, 'next_tick' => $next, 'message' => ''];
        }

        $offset       = (int) ($data['offset'] ?? 0);
        $options_path = $tmp_dir . '/options.sql';
        $this->truncateSqlToAcknowledged($data, $options_path);
        $result = $this->exporter->exportOptions($names, $offset, $options_path, $job->option_groups, $this->keysetAfterId($data, $offset));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => false];
        }

        $done           = $result['done'];
        $exported_names = array_merge($data['options_keys'] ?? [], $result['options_keys'] ?? []);
        $ack_paths      = [$options_path];

        $updates = [
            'next_tick'    => $done ? $this->afterOptionsTick($job) : 'sql_options',
            'offset'       => $done ? 0 : $offset + SqlExporter::OPTIONS_CHUNK_SIZE,
            'after_id'     => $done ? 0 : (int) ($result['last_id'] ?? 0),
            'options_keys' => $exported_names,
            'progress'     => $done ? 70 : 66,
        ];

        // Only run once the whole options list has actually been written —
        // both collectOptionAttachmentIds() (reads $names, the fixed full
        // request list, not just this page) and appendAttachmentSql() are
        // whole-export operations, not per-page ones.
        if ($done) {
            // Media the exported settings use: attachment IDs (site icon,
            // Customizer logo/header) and upload URLs in any setting (theme
            // favicons/logos). Forced into a "related media" package by
            // tickMediaScan() — see collectOptionMediaReferences().
            $option_media = $this->collectOptionMediaReferences($names);
            $updates['option_att_ids'] = $option_media['att_ids'];
            $updates['option_files']   = $option_media['files'];

            // ID-held ones (site icon, logo, header image) still travel as
            // attachment rows when media is NOT exported, as before.
            $option_att_ids = $this->collectOptionAttachmentIds($names);

            // When media is NOT being exported we still need the attachment posts + postmeta
            // in the SQL so the option value resolves to a real post on the destination.
            // appendAttachmentSql() appends to posts.sql/postmeta.sql long after those
            // files' own tick handlers already acked their marks — mutually exclusive
            // with tickSqlAttach() (that path requires include_media), so truncating
            // both here before the call can't collide with anything else in progress.
            if (!$job->include_media && !empty($option_att_ids)) {
                $posts_path    = $tmp_dir . '/posts.sql';
                $postmeta_path = $tmp_dir . '/postmeta.sql';
                $this->truncateSqlToAcknowledged($data, $posts_path);
                $this->truncateSqlToAcknowledged($data, $postmeta_path);
                $write_error = $this->appendAttachmentSql($option_att_ids, $tmp_dir);
                if ($write_error !== '') {
                    return ['error' => $write_error, 'done' => true];
                }
                $ack_paths[] = $posts_path;
                $ack_paths[] = $postmeta_path;
            }
        }

        $updates['sql_bytes'] = $this->ackSqlBytes($data, $ack_paths);
        $state->update($updates);

        return ['tick' => 'sql_options', 'rows' => $result['row_count'], 'done' => false,
                'progress' => $updates['progress'], 'next_tick' => $updates['next_tick'],
                'message' => $result['row_count'] > 0 ? 'Exporting options…' : ''];
    }

    /**
     * What comes after sql_options in the selective tick sequence: theme/plugin
     * files (Export Wizard Step 4), then media, then manifest — whichever of
     * these the job actually requested.
     */
    private function afterOptionsTick(ExportJob $job): string
    {
        if ($job->include_plugins || $job->include_themes) {
            return 'plugin_theme_files_scan';
        }
        return $job->include_media ? 'media_scan' : 'manifest';
    }

    /** What comes after the theme/plugin files step: media, or straight to manifest. */
    private function afterPluginThemeFilesTick(ExportJob $job): string
    {
        return $job->include_media ? 'media_scan' : 'manifest';
    }

    /**
     * What comes after media's own scan/attach steps: skip the PHP batch loop
     * straight to manifest when system zip is available (actual archiving is
     * deferred until tickManifest(), same reasoning as afterPluginThemeFilesTick),
     * otherwise fall through to the existing media_batch loop.
     */
    private function afterMediaFilesTick(bool $use_system_zip): string
    {
        return $use_system_zip ? 'manifest' : 'media_batch';
    }

    // =========================================================================
    // Theme/plugin files ticks (selective mode — Export Wizard Step 4)
    // =========================================================================

    /**
     * Theme slug(s) to scope the 'theme_settings' option group's theme_mods_
     * matching to. Mirrors resolveSelectiveFileDirs()'s theme resolution, but
     * for the "Theme Settings" checkbox rather than "Theme Files" — separate
     * wizard concerns that happen to share the same $job->theme_slugs picker
     * data.
     *
     * Only trusts $job->theme_slugs when Theme Files was actually enabled: the
     * picker checkboxes keep their checked state (including the active theme
     * being pre-checked by default) even when "Theme Files" itself is
     * unchecked, so gating on include_themes avoids that becoming an implicit,
     * accidental scoping signal. Empty return here means
     * OptionsWhitelist::filter() falls back to the currently active theme —
     * today's unchanged default for plain deploys that never touch Step 4.
     *
     * @return string[]
     */
    private function resolveOptionThemeSlugs(ExportJob $job): array
    {
        return ($job->include_themes && !empty($job->theme_slugs)) ? $job->theme_slugs : [];
    }

    /**
     * Divi Theme Builder / Library post types (et_template, et_header_layout,
     * et_body_layout, et_footer_layout, et_theme_builder, et_pb_layout, and any
     * other current or future Divi type following the same et_ convention).
     * These are registered show_ui => false, so they never appear in the Post
     * Types picker (templates\export\wizard.php only queries show_ui => true
     * types) — there's no way for a user to select them manually, so they're
     * bundled automatically whenever "Divi (Theme, Builder & Settings)" is ticked, mirroring
     * how tickSqlPosts() already auto-bundles nav_menu_item/wp_navigation for
     * Navigation Menus.
     *
     * Divi only registers its classic Library post type (et_pb_layout) on a
     * handful of specific wp-admin pages (checked via $pagenow in Divi's own
     * includes/builder/core.php) — deliberately skipped everywhere else,
     * including every admin-ajax.php request, for performance. Since this
     * plugin's whole export tick loop runs over admin-ajax.php, et_pb_layout
     * would silently never appear in get_post_types() here without forcing it —
     * confirmed live: it was present via WP-CLI/front-end bootstrap but absent
     * during a real deployguard_export_tick AJAX call, while sibling Theme Builder
     * types (et_template etc., registered unconditionally elsewhere) came
     * through fine. et_builder_load_library() is Divi's own public bootstrap
     * function for this (also used internally to backfill AJAX actions that
     * need it — see et_builder_should_load_library_only() in the same file);
     * calling it is safe to repeat (its requires are require_once, and
     * ET_Builder_Library::instance() is a singleton) if Divi already loaded it
     * for this request via its own $pagenow check. Guarded by function_exists()
     * since this is an internal Divi function, not documented Plugin API — see
     * CLAUDE.md's "Forward-compatibility watch list".
     *
     * @return string[]
     */
    private function resolveDiviTemplatePostTypes(): array
    {
        if (function_exists('et_builder_load_library')) {
            et_builder_load_library();
        }

        return array_values(array_filter(get_post_types(), function (string $post_type): bool {
            return strncmp($post_type, 'et_', 3) === 0;
        }));
    }

    /**
     * WordPress core's Global Styles post type (wp_global_styles) — where a block
     * theme's Site Editor "Styles" customizations (colors, typography, spacing
     * overrides) actually live: one post per theme ever activated, linked to that
     * theme via a wp_theme taxonomy term matching its stylesheet slug. Registered
     * show_ui => false, same as Divi's et_ types above, so it never appears in the
     * Post Types picker either — there's no way to select it manually. Bundled
     * automatically whenever "Theme & Plugin Settings" is ticked, since this is
     * unambiguously a theme setting, mirroring how Divi's types are bundled
     * whenever the Divi group is ticked.
     *
     * No further plumbing is needed beyond including the post itself:
     * tickSqlTerms()'s 'content' stage / exportContentTermTaxonomyIds() already
     * discover and export term/term_taxonomy definitions for whatever taxonomy an
     * exported post's term_relationships reference, regardless of which taxonomy
     * that is, and ConflictResolver::resolveTerm()/resolveTermTaxonomy() are
     * likewise already taxonomy-agnostic on import. Post-level conflict resolution
     * is the same slug-based matching used for every other post — wp_global_styles
     * posts have a deterministic slug ("wp-global-styles-{theme-slug}"), so an
     * existing destination post for the same theme is updated in place rather
     * than duplicated.
     *
     * @return string[]
     */
    private function resolveGlobalStylesPostType(): array
    {
        return post_type_exists('wp_global_styles') ? ['wp_global_styles'] : [];
    }

    /**
     * ACF's own post types: acf-field-group and acf-field (the individual field
     * definitions inside a group, post_parent = the owning group's post ID), plus
     * acf-post-type/acf-taxonomy/acf-ui-options-page (custom post types, taxonomies,
     * and options pages registered through ACF PRO's own UI, rather than code).
     * acf-field-group/acf-post-type/acf-taxonomy/acf-ui-options-page are all
     * show_ui => true and would otherwise each appear as their own Post Types
     * checkbox, but acf-field is show_ui => false and never would — confirmed
     * live — so a field group ticked on its own previously exported as an empty
     * shell with none of its actual fields. All five are bundled together behind
     * the single "SCF/ACF (Field Groups, Post Types & Taxonomies)" option group
     * instead of exposing each as its own Post Types checkbox, mirroring how
     * Divi's et_ templates are bundled behind its own settings group rather than
     * picked individually.
     *
     * No conflict-resolution changes needed: these all have a deterministic slug
     * (ACF's own generated key, e.g. field_6a5c23861aba8, or group_...), so the
     * existing slug-based post matching already resolves them correctly, same as
     * wp_global_styles above. acf-post-type/acf-taxonomy/acf-ui-options-page are
     * ACF PRO-only features, hence the individual post_type_exists() guards below.
     *
     * @return string[]
     */
    private function resolveAcfConfigPostTypes(ExportJob $job): array
    {
        if (!in_array('acf_config', $job->option_groups, true)) {
            return [];
        }
        return array_values(array_filter([
            post_type_exists('acf-field-group')     ? 'acf-field-group'     : null,
            post_type_exists('acf-field')            ? 'acf-field'          : null,
            post_type_exists('acf-post-type')        ? 'acf-post-type'      : null,
            post_type_exists('acf-taxonomy')         ? 'acf-taxonomy'       : null,
            post_type_exists('acf-ui-options-page')  ? 'acf-ui-options-page' : null,
        ]));
    }

    /**
     * Directories to include when a selective export additionally requests
     * theme and/or plugin files, bundled alongside the SQL/media content
     * selective mode already exports — not a substitute for the dedicated
     * Plugin/Theme Backup modes (plugin_backup_slugs/theme_backup_slugs).
     *
     * Themes: whichever themes were checked in the Export Wizard's theme
     * picker ($job->theme_slugs), each including its parent theme's directory
     * too if it's a child theme. Falls back to just the active theme if
     * theme_slugs is empty (e.g. a direct API call bypassing the wizard) —
     * the wizard's own JS validation normally prevents include_themes being
     * set with no theme selected.
     * Plugins: every installed plugin directory, matching the wizard's "All
     * plugin directories" description. Single-file plugins (no directory of
     * their own) are not included — there is no "plugins/{slug}/" layout for
     * them to travel in.
     */
    private function resolveSelectiveFileDirs(ExportJob $job): array
    {
        $dirs = [];

        if ($job->include_themes) {
            $slugs = !empty($job->theme_slugs) ? $job->theme_slugs : [get_stylesheet()];
            foreach ($slugs as $slug) {
                $theme = wp_get_theme($slug);
                if (!$theme->exists()) {
                    continue;
                }
                $stylesheet_dir = $theme->get_stylesheet_directory();
                $template_dir   = $theme->get_template_directory();
                if (is_dir($stylesheet_dir) && !isset($dirs[$stylesheet_dir])) {
                    $dirs[$stylesheet_dir] = 'themes/' . basename($stylesheet_dir) . '/';
                }
                if ($template_dir !== $stylesheet_dir && is_dir($template_dir) && !isset($dirs[$template_dir])) {
                    $dirs[$template_dir] = 'themes/' . basename($template_dir) . '/';
                }
            }
        }

        if ($job->include_plugins) {
            $narrow = !empty($job->plugin_slugs) ? array_flip($job->plugin_slugs) : null;
            foreach (PluginDirs::all() as $slug => $info) {
                if ($narrow !== null && !isset($narrow[$slug])) {
                    continue;
                }
                // "Include Plugin Files" unchecked (Selective/Tracking
                // Deploy's own default — same shared field/off-by-default
                // polarity as full_backup/plugin_backup, see ExportJob's
                // docblock): confirmed fetchable from WordPress.org at the
                // exact installed version (job->plugins_from_repo, decided
                // once at init() time — see applyPluginRepoAvailability()),
                // so this plugin's directory is skipped entirely; the Import
                // Wizard fetches it during restore instead
                // (ImportManager::tickRestorePluginRepoDownload()).
                if ($this->isPluginFetchedFromRepo($job, $slug)) {
                    continue;
                }
                $real_path = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $slug;
                if (is_dir($real_path) && !isset($dirs[$real_path])) {
                    $dirs[$real_path] = 'plugins/' . $slug . '/';
                }
            }
        }

        return $dirs;
    }

    /**
     * Chunked, resumable variant of Selective Deploy's plugin/theme file scan —
     * mirrors tickFilesScanChunked()'s shape (outer dirs-array cursor +
     * scanChunk()'s own inner per-dir cursor, same idempotency truncate-guard)
     * rather than the single unchunked FileExporter::scan() call this replaced.
     * On Free tier, "Include Plugin Files" with no specific plugins narrowed
     * walks EVERY installed plugin's directory in one request — confirmed the
     * same shape init()'s own docblock names as the root cause of two real
     * timeout reports for other modes (full_backup/plugin_backup/theme_backup/
     * core_backup/media_backup all force chunked_build=true there); Selective
     * Deploy's own plugin/theme and media scans were the two paths that never
     * got the same treatment. Unlike that shared path, no per-dir exporter
     * resolution (resolveScanFileExporter()) is needed here — its special
     * cases only ever match the 'files/wp-content/'/'uploads/'/'files/core/'
     * prefixes, never this method's 'plugins/{slug}/'/'themes/{slug}/' ones —
     * so a single $fe built once up front (identical to what the unchunked
     * code used for every dir) is reused across the whole scan.
     */
    private function tickPluginThemeFilesScan(ExportState $state, array $data, ExportJob $job, string $tmp_dir, string $job_id): array
    {
        if (!isset($data['pt_chunked_scan_dirs'])) {
            $dirs = $this->resolveSelectiveFileDirs($job);

            $indexed = [];
            // Derive the actual bundled plugin/theme slugs from the resolved zip
            // prefixes ('plugins/{slug}/', 'themes/{slug}/') rather than trusting
            // $job->plugin_slugs/theme_slugs directly — both fields fall back
            // (Free/wporg, or nothing explicitly checked) to broader defaults
            // ("every installed plugin", "the active theme") rather than "none",
            // so the resolved dirs are the only reliable source of what actually
            // got zipped. ManifestBuilder reads these resolved lists so
            // manifest.content.plugin_slugs/theme_slugs always reflects exactly
            // what got zipped, for the Import Wizard's restore picker. Computed
            // once here (dir resolution doesn't depend on scan results), not
            // re-derived after the scan finishes as the unchunked code did.
            $exported_plugin_slugs = [];
            $exported_theme_slugs  = [];
            foreach ($dirs as $dir => $prefix) {
                $indexed[] = ['dir' => $dir, 'prefix' => $prefix];
                if (strpos($prefix, 'plugins/') === 0) {
                    $exported_plugin_slugs[] = rtrim(substr($prefix, strlen('plugins/')), '/');
                } elseif (strpos($prefix, 'themes/') === 0) {
                    $exported_theme_slugs[] = rtrim(substr($prefix, strlen('themes/')), '/');
                }
            }

            $state->update([
                'pt_chunked_scan_dirs'       => $indexed,
                'pt_chunked_scan_idx'        => 0,
                'pt_chunked_scan_cursor'     => null,
                'pt_chunked_scan_map'        => [],
                'pt_chunked_scan_total'      => 0,
                'pt_chunked_scan_dir_found'  => 0,
                'pt_chunked_scan_list_bytes' => 0,
                'exported_plugin_slugs'      => $exported_plugin_slugs,
                'exported_theme_slugs'       => $exported_theme_slugs,
            ]);
            $data = $state->get();
        }

        $dirs   = $data['pt_chunked_scan_dirs'];
        $idx    = (int) $data['pt_chunked_scan_idx'];
        $cursor = $data['pt_chunked_scan_cursor'];

        if ($idx >= count($dirs)) {
            // Defensive only — normal flow always transitions away from this
            // tick (see finishPluginThemeFilesScan() below) the moment the
            // last dir finishes.
            return $this->finishPluginThemeFilesScan($state, $data['pt_chunked_scan_map'], (int) $data['pt_chunked_scan_total'], $job);
        }

        $entry_dir    = $dirs[$idx]['dir'];
        $entry_prefix = $dirs[$idx]['prefix'];
        $fe           = $this->makeFileExporter($job);

        // Indexed by $idx (this entry's position in $dirs), not
        // sanitize_key($entry_prefix) — see tickFilesScan()'s identical fix
        // and comment for why a sanitized prefix can collide two distinct
        // plugin/theme directories onto the same list filename (a real risk
        // here specifically, since these ARE literal user-installed folder
        // names).
        $list_file = $tmp_dir . '/dir_' . $idx . '_chunked_list.txt';
        $list      = new FileList($list_file);
        $dir_found = 0;
        if ($cursor === null) {
            if (!$list->reset()) {
                return ['error' => 'Could not create the file list (' . $list_file . ') — the disk may be full or the temp directory unwritable.', 'done' => true];
            }
        } else {
            $dir_found = (int) ($data['pt_chunked_scan_dir_found'] ?? 0);
            // Idempotency guard — same reasoning as tickFilesScanChunked()'s
            // own identical block: scanChunk() commits found entries to $list
            // BEFORE this method persists the resulting cursor below, so a
            // retried tick from the same cursor would otherwise duplicate them.
            $recorded_bytes = (int) ($data['pt_chunked_scan_list_bytes'] ?? 0);
            clearstatcache(true, $list_file);
            if (file_exists($list_file) && filesize($list_file) > $recorded_bytes) {
                $list->truncateTo($recorded_bytes);
            }
        }

        $result = $fe->scanChunk($entry_dir, $list, $cursor, ServerLimits::tickBudget(FileExporter::LIST_MAX_SECONDS));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => true];
        }

        if (!$result['done']) {
            $dir_found += (int) ($result['added'] ?? 0);
            clearstatcache(true, $list_file);
            $state->update([
                'pt_chunked_scan_cursor'     => $result['cursor'],
                'pt_chunked_scan_dir_found'  => $dir_found,
                'pt_chunked_scan_list_bytes' => file_exists($list_file) ? filesize($list_file) : 0,
            ]);
            return [
                'tick'      => 'plugin_theme_files_scan',
                'done'      => false,
                'progress'  => 68,
                'next_tick' => 'plugin_theme_files_scan',
                'message'   => '',
                // Read only by the client's stall watchdog (progressFingerprint()),
                // never displayed — same convention as tickFilesScanChunked()'s
                // own 'scanned' field.
                'scanned'   => (int) $data['pt_chunked_scan_total'] + $dir_found,
            ];
        }

        // This directory is fully scanned — record it and move to the next one.
        $dir_total  = $list->count();
        $scan_map   = $data['pt_chunked_scan_map'];
        $scan_map[] = [
            'dir'       => $entry_dir,
            'prefix'    => $entry_prefix,
            'list_file' => $list_file,
            'total'     => $dir_total,
        ];
        $total    = (int) $data['pt_chunked_scan_total'] + $dir_total;
        $next_idx = $idx + 1;

        if ($next_idx < count($dirs)) {
            $state->update([
                'pt_chunked_scan_idx'        => $next_idx,
                'pt_chunked_scan_cursor'     => null,
                'pt_chunked_scan_map'        => $scan_map,
                'pt_chunked_scan_total'      => $total,
                'pt_chunked_scan_dir_found'  => 0,
                'pt_chunked_scan_list_bytes' => 0,
            ]);
            return [
                'tick'      => 'plugin_theme_files_scan',
                'done'      => false,
                'progress'  => 68,
                'next_tick' => 'plugin_theme_files_scan',
                'message'   => '',
                'scanned'   => $total,
            ];
        }

        return $this->finishPluginThemeFilesScan($state, $scan_map, $total, $job);
    }

    /**
     * Shared tail end of tickPluginThemeFilesScan() — decides plugin_theme_files_batch
     * vs the system-zip skip exactly as the original unchunked code did, and clears
     * the chunked-scan-only bookkeeping now that pt_scan_map has fully absorbed it.
     */
    private function finishPluginThemeFilesScan(ExportState $state, array $scan_map, int $total, ExportJob $job): array
    {
        $after          = $this->afterPluginThemeFilesTick($job);
        $use_system_zip = $this->canUseSystemZip() && !empty($scan_map);
        // System zip available: skip the PHP batch loop entirely — the actual
        // shell exec is deferred until tickManifest() (see pt_system_zip_pending),
        // since it must run after the manifest/SQL files are already in the zip.
        $next = $use_system_zip ? $after : (!empty($scan_map) ? 'plugin_theme_files_batch' : $after);

        $state->update([
            'next_tick'                  => $next,
            'pt_scan_map'                => $scan_map,
            'pt_scan_map_idx'            => 0,
            'pt_files_offset'            => 0,
            'pt_files_total'             => $total,
            'pt_system_zip_pending'      => $use_system_zip,
            'progress'                   => 68,
            'pt_chunked_scan_dirs'       => null,
            'pt_chunked_scan_idx'        => null,
            'pt_chunked_scan_cursor'     => null,
            'pt_chunked_scan_map'        => null,
            'pt_chunked_scan_total'      => null,
            'pt_chunked_scan_dir_found'  => null,
            'pt_chunked_scan_list_bytes' => null,
        ]);

        return ['tick' => 'plugin_theme_files_scan', 'total' => $total, 'done' => false,
                'progress' => 68, 'next_tick' => $next, 'message' => $this->filesFoundMessage($total, $job, 'theme/plugin files')];
    }

    private function tickPluginThemeFilesBatch(ExportState $state, array $data, ExportJob $job, string $tmp_dir, string $job_id): array
    {
        $scan_map     = $data['pt_scan_map']     ?? [];
        $scan_map_idx = (int) ($data['pt_scan_map_idx'] ?? 0);
        $files_offset = (int) ($data['pt_files_offset']  ?? 0);

        $after = $this->afterPluginThemeFilesTick($job);

        if ($scan_map_idx >= count($scan_map)) {
            $state->update(['next_tick' => $after, 'progress' => 71]);
            return ['tick' => 'plugin_theme_files_batch', 'done' => false, 'progress' => 71,
                    'next_tick' => $after, 'message' => 'Theme/plugin files archived'];
        }

        $entry    = $scan_map[$scan_map_idx];
        $zip_path = $this->tempZipPath($job_id);
        $archive  = new PackageArchive($zip_path);
        if (!$archive->open()) {
            return ['error' => 'Could not open the package archive for writing (' . $archive->lastError() . ').', 'done' => true];
        }

        $result = $this->makeFileExporter($job)->addBatch(
            $entry['list_file'],
            $entry['dir'],
            $entry['prefix'],
            $files_offset,
            $archive,
            $entry['total'] ?? null
        );

        // A failed close() silently discards this whole batch's queued entries
        // while leaving a still-valid archive — never advance the cursor past it.
        if (!$archive->close()) {
            return ['error' => 'Failed to write ' . $result['added'] . ' file(s) into the package (' . $archive->lastError() . '). The export was stopped so an incomplete package is not produced.', 'done' => true];
        }

        $entries_added = (int) ($data['zip_entries_added'] ?? 0) + (int) $result['added'];

        if ($result['done']) {
            $next_idx  = $scan_map_idx + 1;
            $next_tick = ($next_idx >= count($scan_map)) ? $after : 'plugin_theme_files_batch';
            $state->update([
                'pt_scan_map_idx'    => $next_idx,
                'pt_files_offset'    => 0,
                'progress'           => 70,
                'next_tick'          => $next_tick,
                'zip_entries_added'  => $entries_added,
            ]);
            return ['tick' => 'plugin_theme_files_batch', 'added' => $result['added'], 'done' => false,
                    'progress' => 70, 'next_tick' => $next_tick, 'message' => 'Archiving theme/plugin files…'];
        }

        $state->update(['pt_files_offset' => $result['new_offset'], 'progress' => 69, 'zip_entries_added' => $entries_added]);
        return ['tick' => 'plugin_theme_files_batch', 'added' => $result['added'], 'done' => false,
                'progress' => 69, 'next_tick' => 'plugin_theme_files_batch',
                // Unconditional before this: a continuation tick repeats the exact same
                // "Archiving theme/plugin files…" line every tick with nothing new to
                // say, regardless of the Verbose Logging setting — the one thing that
                // actually made this phase look permanently verbose. Only the phase-entry
                // message above (fired once, when this phase starts) is unconditional;
                // this one now matches the same verbose-gated pattern already used for
                // media/SQL-table batches.
                'message' => $this->verboseExportLogging($data) ? 'Archiving theme/plugin files…' : ''];
    }

    // =========================================================================
    // Media file ticks (selective mode)
    // =========================================================================

    private function tickMediaScan(ExportState $state, array $data, ExportJob $job, string $tmp_dir, string $job_id): array
    {
        $uploads_dir = $this->uploadsBaseDir();

        if ($job->media_mode === 'related') {
            // Bounded by the number of already-exported posts (DB queries plus
            // a small per-attachment realpath resolution), not a filesystem
            // walk of the whole uploads folder — unlike the 'all uploads'
            // branch below, this never needed chunking.
            $list_file = $tmp_dir . '/media_files.json';
            $all_post_ids = array_map('intval', (new FileList($tmp_dir . '/post_ids.txt'))->slice(0, PHP_INT_MAX));
            $related = $this->buildRelatedMediaList($all_post_ids, $uploads_dir, $list_file);
            if ($related === null) {
                return ['error' => 'Could not write the media file list (' . $list_file . ') — the disk may be full or the temp directory unwritable.', 'done' => true];
            }
            [$total, $att_ids] = $related;

            // Attachments that must travel regardless of whether any exported post
            // references them: Customizer logo/icon IDs (collectOptionAttachmentIds())
            // and Tracking Deploy's explicitly-picked new uploads ($job->media_ids) —
            // the latter is the only route for a brand-new, unattached upload, which
            // buildRelatedMediaList() above can never find by definition (it only
            // finds attachments REFERENCED FROM the exported posts).
            $forced_att_ids = array_map('intval', array_merge(
                $data['option_att_ids'] ?? [],
                $job->media_ids
            ));
            $extra_att_ids  = array_values(array_unique(array_diff($forced_att_ids, $att_ids)));
            // Uploads settings refer to by URL that aren't Media Library items
            // (collectOptionMediaReferences(), audit P5-M4) — plain files.
            $forced_files   = array_values(array_filter((array) ($data['option_files'] ?? []), 'is_string'));
            if (!empty($extra_att_ids) || !empty($forced_files)) {
                $extra_paths = array_merge(
                    !empty($extra_att_ids) ? $this->resolveAttachmentPaths($extra_att_ids, $uploads_dir) : [],
                    array_values(array_filter($forced_files, 'is_file'))
                );
                if (!empty($extra_paths)) {
                    $existing = json_decode(file_get_contents($list_file), true) ?: [];
                    $merged   = array_values(array_unique(array_merge($existing, $extra_paths)));
                    if (!$this->writeChecked($list_file, json_encode($merged))) {
                        // This REPLACES the whole list file buildRelatedMediaList()
                        // already wrote successfully above — a failed write here
                        // doesn't just lose the extra paths, it risks leaving a
                        // truncated/corrupt list in place of a previously-good one.
                        return ['error' => 'Could not update the media file list (' . $list_file . ') — the disk may be full or the temp directory unwritable.', 'done' => true];
                    }
                    $total = count($merged);
                }
                $att_ids = array_values(array_unique(array_merge($att_ids, $extra_att_ids)));
            }

            $use_system_zip = $this->canUseSystemZip() && $total > 0;
            $media_scan_map = $total > 0
                ? [['dir' => $uploads_dir, 'prefix' => 'files/wp-content/uploads/', 'list_file' => $list_file, 'total' => $total]]
                : [];

            $next = !empty($att_ids) ? 'sql_attach' : $this->afterMediaFilesTick($use_system_zip);
            $state->update([
                'next_tick'               => $next,
                'media_offset'            => 0,
                'progress'                => 72,
                'att_ids'                 => $att_ids,
                'media_scan_map'          => $media_scan_map,
                'media_system_zip_pending'=> $use_system_zip,
            ]);
            return ['tick' => 'media_scan', 'files' => $total, 'done' => false,
                    'progress' => 72, 'next_tick' => $next, 'message' => "Found {$total} media files…"];
        }

        // 'All Uploads' mode — chunked, resumable walk of the whole uploads
        // folder across as many ticks as needed, the same fix
        // tickPluginThemeFilesScan() gets above (see its own docblock) rather
        // than one unchunked FileExporter::scan() call — a large media
        // library was the other confirmed real-world timeout shape.
        $list_file = $tmp_dir . '/media_files.txt';
        $list      = new FileList($list_file);
        $cursor    = $data['media_chunked_cursor'] ?? null;

        if ($cursor === null) {
            if (!$list->reset()) {
                return ['error' => 'Could not create the file list (' . $list_file . ') — the disk may be full or the temp directory unwritable.', 'done' => true];
            }
        } else {
            // Idempotency guard — same reasoning as tickFilesScanChunked()'s
            // own identical block: scanChunk() commits found entries to $list
            // BEFORE this method persists the resulting cursor below, so a
            // retried tick from the same cursor would otherwise duplicate them.
            $recorded_bytes = (int) ($data['media_chunked_list_bytes'] ?? 0);
            clearstatcache(true, $list_file);
            if (file_exists($list_file) && filesize($list_file) > $recorded_bytes) {
                $list->truncateTo($recorded_bytes);
            }
        }

        $fe     = $this->makeFileExporter($job);
        $result = $fe->scanChunk($uploads_dir, $list, $cursor, ServerLimits::tickBudget(FileExporter::LIST_MAX_SECONDS));

        if (isset($result['error'])) {
            return ['error' => $result['error'], 'done' => true];
        }

        if (!$result['done']) {
            $found = (int) ($data['media_chunked_found'] ?? 0) + (int) ($result['added'] ?? 0);
            clearstatcache(true, $list_file);
            $state->update([
                'media_chunked_cursor'     => $result['cursor'],
                'media_chunked_found'      => $found,
                'media_chunked_list_bytes' => file_exists($list_file) ? filesize($list_file) : 0,
            ]);
            return [
                'tick'      => 'media_scan',
                'done'      => false,
                'progress'  => 72,
                'next_tick' => 'media_scan',
                'message'   => '',
                // Read only by the client's stall watchdog (progressFingerprint()),
                // never displayed — same convention as tickFilesScanChunked()'s
                // own 'scanned' field.
                'scanned'   => $found,
            ];
        }

        $total          = $list->count();
        $use_system_zip = $this->canUseSystemZip() && $total > 0;
        $media_scan_map = $total > 0
            ? [['dir' => $uploads_dir, 'prefix' => 'files/wp-content/uploads/', 'list_file' => $list_file, 'total' => $total]]
            : [];

        $next = $this->afterMediaFilesTick($use_system_zip);
        $state->update([
            'next_tick'                => $next,
            'media_offset'             => 0,
            'progress'                 => 72,
            'media_scan_map'           => $media_scan_map,
            'media_system_zip_pending' => $use_system_zip,
            'media_chunked_cursor'     => null,
            'media_chunked_found'      => null,
            'media_chunked_list_bytes' => null,
        ]);
        return ['tick' => 'media_scan', 'files' => $total, 'done' => false,
                'progress' => 72, 'next_tick' => $next, 'message' => "Found {$total} media files…"];
    }

    private function tickSqlAttach(ExportState $state, array $data, string $tmp_dir): array
    {
        global $wpdb;
        $att_ids = array_map('intval', array_filter($data['att_ids'] ?? []));

        $posts_path    = $tmp_dir . '/posts.sql';
        $postmeta_path = $tmp_dir . '/postmeta.sql';

        if (!empty($att_ids)) {
            // Same write-before-persist hazard as the paginated SQL ticks above:
            // these rows land on disk before the $state->update() below advances
            // next_tick, so a retried tick would re-append them. (Unrelated to
            // the '%' escaping bug tracked separately for these same fwrite()s.)
            $this->truncateSqlToAcknowledged($data, $posts_path);
            $this->truncateSqlToAcknowledged($data, $postmeta_path);

            $write_error = $this->appendAttachmentSql($att_ids, $tmp_dir);
            if ($write_error !== '') {
                return ['error' => $write_error, 'done' => true];
            }
        }

        $next = $this->afterMediaFilesTick(!empty($data['media_system_zip_pending']));
        $state->update([
            'next_tick' => $next,
            'sql_bytes' => $this->ackSqlBytes($data, [$posts_path, $postmeta_path]),
            'progress'  => 74,
        ]);
        return ['tick' => 'sql_attach', 'done' => false, 'progress' => 74,
                'next_tick' => $next, 'message' => 'Exporting attachment records…'];
    }

    private function tickMediaBatch(ExportState $state, array $data, ExportJob $job, string $tmp_dir, string $job_id): array
    {
        // Read the actual path tickMediaScan() recorded rather than assuming
        // the extension: the 'related' mode's plain-JSON list and the 'All
        // Uploads' chunked scan's streaming FileList (see tickMediaScan())
        // now use different files ('.json' vs '.txt') — addBatch() already
        // auto-detects the format by extension, so this just needs to point
        // at whichever one was actually produced. Same for the source base
        // dir, which addBatch() strips to build each zip entry's relative
        // name — taking it from the map guarantees it can never disagree
        // with the dir the scan actually walked (uploadsBaseDir() as a
        // fallback only for a job started before this field existed).
        $list_file   = $data['media_scan_map'][0]['list_file'] ?? ($tmp_dir . '/media_files.json');
        $uploads_dir = $data['media_scan_map'][0]['dir'] ?? $this->uploadsBaseDir();
        $offset      = (int) ($data['media_offset'] ?? 0);

        $zip_path = $this->tempZipPath($job_id);
        $archive  = new PackageArchive($zip_path);
        if (!$archive->open()) {
            return ['error' => 'Could not open the package archive for writing (' . $archive->lastError() . ').', 'done' => true];
        }

        $result = $this->makeFileExporter($job)->addBatch(
            $list_file,
            $uploads_dir,
            'files/wp-content/uploads/',
            $offset,
            $archive,
            $data['media_scan_map'][0]['total'] ?? null
        );

        // A failed close() silently discards this whole batch's queued entries
        // while leaving a still-valid archive — never advance the cursor past it.
        if (!$archive->close()) {
            return ['error' => 'Failed to write ' . $result['added'] . ' file(s) into the package (' . $archive->lastError() . '). The export was stopped so an incomplete package is not produced.', 'done' => true];
        }

        $entries_added = (int) ($data['zip_entries_added'] ?? 0) + (int) $result['added'];

        if ($result['done']) {
            $state->update(['next_tick' => 'manifest', 'progress' => 88, 'zip_entries_added' => $entries_added]);
            return ['tick' => 'media_batch', 'added' => $result['added'], 'done' => false,
                    'progress' => 88, 'next_tick' => 'manifest', 'message' => 'Media files archived'];
        }

        $progress = 72 + (int) (($result['new_offset'] / max($result['total'], 1)) * 16);
        $state->update(['media_offset' => $result['new_offset'], 'progress' => $progress, 'zip_entries_added' => $entries_added]);
        return ['tick' => 'media_batch', 'added' => $result['added'], 'done' => false,
                'progress' => $progress, 'next_tick' => 'media_batch',
                // Per-tick progress detail — was unconditional (repeated every tick
                // regardless of the Verbose Logging setting); now matches the same
                // verbose-gated pattern already used for SQL-table batches and the
                // equivalent import-side media/plugin/theme extraction ticks.
                'message' => $this->verboseExportLogging($data)
                    ? "Archiving media files ({$result['new_offset']}/{$result['total']})…"
                    : ''];
    }

    /**
     * Build a media file list (as absolute paths) for the 'related' media mode.
     * Finds: featured images (_thumbnail_id), directly attached (post_parent),
     * Gutenberg block IDs ("id":N, wp-image-N), URL references (/uploads/…)
     * in post_content and postmeta (Divi, Elementor, ACF, WPBakery, etc.).
     * Returns [count, attachment IDs] written to $list_file, or null if the
     * list could not actually be written — every write below is checked
     * (writeChecked()) rather than discarded, since a failure here previously
     * still returned a non-zero/valid-looking tuple while $list_file was left
     * missing or truncated, and addBatch() treats that as "nothing to do".
     */
    /**
     * Meta keys never scanned for media references by buildRelatedMediaList().
     * The first six are WordPress core's own attachment/edit bookkeeping (they
     * either ARE the attachment record or contain no live reference). The rest
     * are page-builder STALE CONTENT COPIES — a complete snapshot of what the
     * post used to contain, kept for conversion/rollback, referencing images
     * the post no longer uses at all. Confirmed live on a real Divi site: one
     * _et_pb_old_content row (23KB) on a single page pulled 20 unrelated
     * attachments into a "related media" export that should have contained 3.
     */
    const RELATED_MEDIA_SKIP_META_KEYS = [
        '_wp_attached_file', '_wp_attachment_metadata', '_thumbnail_id',
        '_edit_lock', '_edit_last', '_wp_old_slug',
        '_et_pb_old_content',      // Divi: pre-builder / pre-conversion content copy
        '_et_pb_divi_4_content',   // Divi 5: retained Divi 4 content copy
    ];

    /**
     * SQL LIKE patterns for the same purpose, for builder keys whose exact name
     * isn't fixed. Deliberately conservative: a false positive here only means a
     * genuinely-referenced image is omitted (a soft, visible failure the operator
     * can fix by re-exporting with the dedicated Media Files type), whereas a
     * false negative ships the whole library — the failure this list exists for.
     */
    const RELATED_MEDIA_SKIP_META_KEY_PATTERNS = [
        '\_et\_pb\_old\_%',
        '\_oembed\_%', // cached third-party embed HTML; may reference foreign uploads
    ];

    private function buildRelatedMediaList(array $post_ids, string $uploads_dir, string $list_file): ?array
    {
        global $wpdb;

        if (empty($post_ids)) {
            return $this->writeChecked($list_file, '[]') ? [0, []] : null;
        }

        // Each of these three lookups previously ran as ONE query with a
        // WHERE ... IN (...) clause listing every exported post ID at
        // once — batched by SqlExporter::ID_BATCH_SIZE via batchedByIds()
        // instead, same reasoning as tickSqlPostmeta()/tickSqlTermRelationships().

        // Featured images: _thumbnail_id meta value is the attachment ID.
        $featured_ids = $this->batchedByIds($post_ids, function (array $batch) use ($wpdb): array {
            $placeholders = implode(',', array_fill(0, count($batch), '%d'));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            return $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT CAST(meta_value AS UNSIGNED) FROM `{$wpdb->postmeta}`
                 WHERE meta_key = '_thumbnail_id' AND post_id IN ({$placeholders})",
                ...$batch
            ));
        });

        // Directly attached media: classic [gallery] shortcode attachments and any other
        // attachment whose post_parent is one of the selected posts. This method's own
        // docblock has claimed post_parent coverage since it was first written, but no
        // such query actually existed until now — an attachment reachable ONLY via
        // post_parent (no featured-image meta, no inline block/URL reference in content,
        // e.g. a classic gallery image) was silently missed.
        $attached_ids = $this->batchedByIds($post_ids, function (array $batch) use ($wpdb): array {
            $placeholders = implode(',', array_fill(0, count($batch), '%d'));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            return $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM `{$wpdb->posts}`
                 WHERE post_type = 'attachment' AND post_parent IN ({$placeholders})",
                ...$batch
            ));
        });

        // For content scanning we only want non-attachment posts — attachment records have no
        // meaningful content that references other images.
        $content_post_ids = array_map('intval', $this->batchedByIds($post_ids, function (array $batch) use ($wpdb): array {
            $placeholders = implode(',', array_fill(0, count($batch), '%d'));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            return $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM `{$wpdb->posts}` WHERE ID IN ({$placeholders}) AND post_type != 'attachment'",
                ...$batch
            ));
        }));

        $inline_ids = [];
        $url_paths  = [];

        if (!empty($content_post_ids)) {
            // post_content scan (Gutenberg + classic editor) — batched the
            // same way as the post_ids-based queries above; $content_post_ids
            // is only a filtered subset of $post_ids, but on a site where
            // most exported posts aren't attachments it can still be just as
            // large, so it needs the identical batching treatment. Scanning
            // any accidentally-deduplicated identical post_content string
            // twice vs. once would find the same referenced IDs/paths either
            // way, so batchedByIds()'s own dedup here is harmless.
            $content_rows = $this->batchedByIds($content_post_ids, function (array $batch) use ($wpdb): array {
                $ph = implode(',', array_fill(0, count($batch), '%d'));
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                return $wpdb->get_col($wpdb->prepare(
                    "SELECT post_content FROM `{$wpdb->posts}` WHERE ID IN ({$ph})",
                    ...$batch
                ));
            });
            foreach ($content_rows as $content) {
                if (empty($content)) {
                    continue;
                }
                // Gutenberg core media blocks embed the attachment ID inside the opening block
                // comment: <!-- wp:image {"id":123} -->, <!-- wp:cover {"id":123} -->, etc.
                // Scope strictly to known Gutenberg media block types to avoid false positives
                // from Divi 5 / other builders whose JSON also contains numeric "id" fields for
                // structural elements (sections, rows, columns) that aren't attachment IDs.
                preg_match_all(
                    '/<!--\s*wp:(?:image|gallery|media-text|cover|audio|video|file)\s+[^-]*"id"\s*:\s*(\d+)/i',
                    $content,
                    $block_matches
                );
                foreach ($block_matches[1] as $id) {
                    $inline_ids[] = (int) $id;
                }
                // Classic editor / Gutenberg img markup: class="wp-image-123"
                preg_match_all('/wp-image-(\d+)/', $content, $class_matches);
                foreach ($class_matches[1] as $id) {
                    $inline_ids[] = (int) $id;
                }
                $this->extractUploadPaths($content, $url_paths);
            }

            // postmeta scan: Elementor JSON (_elementor_data), Divi, ACF, WPBakery, etc.
            // Builders store layout data including image URLs in postmeta, not post_content.
            // Batched the same way as content_rows above.
            $like_uploads  = '%' . $wpdb->esc_like('uploads') . '%';
            $skip_keys     = self::RELATED_MEDIA_SKIP_META_KEYS;
            $skip_patterns = self::RELATED_MEDIA_SKIP_META_KEY_PATTERNS;
            $meta_values   = $this->batchedByIds($content_post_ids, function (array $batch) use ($wpdb, $like_uploads, $skip_keys, $skip_patterns): array {
                $ph     = implode(',', array_fill(0, count($batch), '%d'));
                $key_ph = implode(',', array_fill(0, count($skip_keys), '%s'));
                $like_clauses = implode(' ', array_map(
                    static fn(): string => 'AND meta_key NOT LIKE %s',
                    $skip_patterns
                ));
                // Params built as one flat array (not `...$batch, $extra`) —
                // PHP 7.4 (this plugin's minimum) doesn't allow a positional
                // argument after a spread.
                $params = $batch;
                $params[] = $like_uploads;
                $params   = array_merge($params, $skip_keys, $skip_patterns);
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                return $wpdb->get_col($wpdb->prepare(
                    "SELECT meta_value FROM `{$wpdb->postmeta}`
                     WHERE post_id IN ({$ph})
                       AND meta_value LIKE %s
                       AND meta_key NOT IN ({$key_ph})
                       {$like_clauses}",
                    ...$params
                ));
            });
            foreach ($meta_values as $meta_value) {
                if (!empty($meta_value)) {
                    $this->extractUploadPaths($meta_value, $url_paths);
                }
            }
        }

        // Reverse-lookup attachment IDs for URL-based references
        $url_ids   = [];
        $url_paths = array_values(array_unique($url_paths));
        if (!empty($url_paths)) {
            $base_paths = $this->attachedFileCandidates($url_paths);
            $url_ph     = implode(',', array_fill(0, count($base_paths), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $url_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT post_id FROM `{$wpdb->postmeta}`
                 WHERE meta_key = '_wp_attached_file' AND meta_value IN ({$url_ph})",
                ...$base_paths
            ));
        }

        $att_ids = array_values(array_unique(array_filter(
            array_map('intval', array_merge($featured_ids, $attached_ids, $inline_ids, $url_ids))
        )));

        if (empty($att_ids)) {
            return $this->writeChecked($list_file, '[]') ? [0, []] : null;
        }

        $paths = $this->resolveAttachmentPaths($att_ids, $uploads_dir);
        if (!$this->writeChecked($list_file, json_encode($paths))) {
            return null;
        }
        return [count($paths), $att_ids];
    }

    /**
     * Every _wp_attached_file value a set of linked upload paths could belong
     * to: the path itself, the path with an image-size suffix stripped
     * (photo-300x200.jpg -> photo.jpg), and for each of those the "-scaled"
     * and "-rotated" names WordPress (5.3+) gives the attached file of a big
     * or EXIF-rotated upload. Those images keep their sizes named after the
     * original (photo-1024x683.jpg) while _wp_attached_file is
     * photo-scaled.jpg, so stripping the size alone matched nothing and the
     * image was left out of a "related media" package (audit P5-M1).
     *
     * @param string[] $url_paths uploads-relative paths found in content
     * @return string[]
     */
    private function attachedFileCandidates(array $url_paths): array
    {
        $candidates = [];
        foreach ($url_paths as $rel) {
            $rel          = (string) $rel;
            $candidates[] = $rel;
            $no_size      = (string) preg_replace('/-\d+x\d+(\.\w+)$/', '$1', $rel);
            $bases        = $no_size !== $rel ? [$rel, $no_size] : [$rel];
            if ($no_size !== $rel) {
                $candidates[] = $no_size;
            }
            foreach ($bases as $base) {
                if (preg_match('/-(?:scaled|rotated)\.\w+$/', $base)) {
                    continue;
                }
                foreach (['scaled', 'rotated'] as $suffix) {
                    $candidates[] = (string) preg_replace('/(\.\w+)$/', '-' . $suffix . '$1', $base);
                }
            }
        }
        return array_values(array_unique($candidates));
    }

    /**
     * Given a list of attachment post IDs, return absolute paths of all related files
     * (primary file, the untouched original of a "-scaled"/"-rotated" image, and
     * all generated image size variants) that exist on disk.
     *
     * @param int[]  $att_ids
     * @param string $uploads_dir  Absolute path to wp-content/uploads
     * @return string[]
     */
    private function resolveAttachmentPaths(array $att_ids, string $uploads_dir): array
    {
        global $wpdb;
        if (empty($att_ids)) {
            return [];
        }
        $uploads_dir = rtrim($uploads_dir, '/\\');
        $ph          = implode(',', array_fill(0, count($att_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $primary_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM `{$wpdb->postmeta}`
             WHERE post_id IN ({$ph}) AND meta_key = '_wp_attached_file'",
            ...$att_ids
        ));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $meta_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM `{$wpdb->postmeta}`
             WHERE post_id IN ({$ph}) AND meta_key = '_wp_attachment_metadata'",
            ...$att_ids
        ));

        $paths   = [];
        $dir_map = [];
        foreach ($primary_rows as $row) {
            $dir_map[$row->post_id] = dirname($row->meta_value);
            $abs = $uploads_dir . '/' . ltrim($row->meta_value, '/\\');
            if (file_exists($abs)) {
                $paths[] = $abs;
            }
        }
        foreach ($meta_rows as $row) {
            $meta = @unserialize($row->meta_value, ['allowed_classes' => false]);
            if (!is_array($meta)) { continue; }
            $dir = $dir_map[$row->post_id] ?? '';

            // The untouched original of a big ("-scaled") or EXIF-rotated
            // upload. The destination needs it to regenerate sizes under
            // the names pages link to (ThumbnailRegenerator, audit P4-M2)
            // and for WordPress's own image editing (audit P5-M1).
            if (!empty($meta['original_image']) && is_string($meta['original_image'])) {
                $orig = wp_basename($meta['original_image']);
                $rel  = ($dir !== '' && $dir !== '.') ? $dir . '/' . $orig : $orig;
                $abs  = $uploads_dir . '/' . ltrim($rel, '/\\');
                if (file_exists($abs)) {
                    $paths[] = $abs;
                }
            }

            if (empty($meta['sizes']) || !is_array($meta['sizes'])) { continue; }
            foreach ($meta['sizes'] as $size) {
                if (empty($size['file'])) { continue; }
                $rel = ($dir !== '' && $dir !== '.') ? $dir . '/' . $size['file'] : $size['file'];
                $abs = $uploads_dir . '/' . ltrim($rel, '/\\');
                if (file_exists($abs)) {
                    $paths[] = $abs;
                }
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * Collect attachment post IDs stored as values of the given option names.
     * Covers options like site_icon and custom_logo whose values are numeric IDs.
     *
     * @param  string[] $option_names
     * @return int[]
     */
    private function collectOptionAttachmentIds(array $option_names): array
    {
        // Known options whose values are attachment post IDs.
        $att_keys = ['site_icon', 'custom_logo', 'site_logo'];
        $ids      = [];
        foreach (array_intersect($att_keys, $option_names) as $key) {
            $val = get_option($key);
            if (!empty($val) && is_numeric($val) && (int) $val > 0) {
                $ids[] = (int) $val;
            }
        }
        // The Customizer logo and header image are theme mods, stored inside
        // theme_mods_{stylesheet} — not options of their own, so the
        // custom_logo lookup above never found the logo (audit P5-M4).
        foreach ($option_names as $name) {
            if (!is_string($name) || strncmp($name, 'theme_mods_', 11) !== 0) {
                continue;
            }
            $mods = get_option($name);
            if (!is_array($mods)) {
                continue;
            }
            if (!empty($mods['custom_logo']) && is_numeric($mods['custom_logo']) && (int) $mods['custom_logo'] > 0) {
                $ids[] = (int) $mods['custom_logo'];
            }
            $header = $mods['header_image_data'] ?? null;
            $header_id = is_object($header) ? ($header->attachment_id ?? 0) : (is_array($header) ? ($header['attachment_id'] ?? 0) : 0);
            if (is_numeric($header_id) && (int) $header_id > 0) {
                $ids[] = (int) $header_id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Every media file the given settings use: the ID-based ones above, plus
     * any upload URL inside any of the settings' values — which is how many
     * themes and plugins store a favicon or logo (Divi's et_divi
     * 'divi_favicon', Avada, Enfold, …) rather than WordPress's own site
     * icon (audit P5-M4). URLs are matched to Media Library items the same
     * way related media matches post content (attachedFileCandidates(), so
     * a linked size or "-scaled" image is found); a referenced upload that
     * isn't in the Media Library is returned as a plain file.
     *
     * @param string[] $option_names
     * @return array{att_ids: int[], files: string[]} files are absolute paths inside the uploads folder
     */
    private function collectOptionMediaReferences(array $option_names): array
    {
        global $wpdb;

        $ids       = $this->collectOptionAttachmentIds($option_names);
        $url_paths = [];
        foreach (array_chunk(array_values(array_filter($option_names, 'is_string')), 300) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            $values = $wpdb->get_col($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name IN ({$ph})", ...$chunk));
            foreach ((array) $values as $value) {
                if (is_string($value) && strpos($value, 'uploads') !== false) {
                    $this->extractUploadPaths($value, $url_paths);
                }
            }
        }
        // Never a path that climbs out of the uploads folder.
        $url_paths = array_values(array_unique(array_filter(
            $url_paths,
            static fn(string $rel): bool => strpos('/' . $rel . '/', '/../') === false
        )));

        $files = [];
        if (!empty($url_paths)) {
            $attached = [];
            foreach (array_chunk($this->attachedFileCandidates($url_paths), 300) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '%s'));
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT post_id, meta_value FROM `{$wpdb->postmeta}` WHERE meta_key = '_wp_attached_file' AND meta_value IN ({$ph})",
                    ...$chunk
                ));
                foreach ((array) $rows as $row) {
                    $attached[(string) $row->meta_value] = (int) $row->post_id;
                }
            }
            // Same base string resolveAttachmentPaths() uses, so the archive
            // step strips it from these paths the same way.
            $uploads      = rtrim($this->uploadsBaseDir(), '/\\');
            $uploads_real = realpath($uploads);
            foreach ($url_paths as $rel) {
                $owner = 0;
                foreach ($this->attachedFileCandidates([$rel]) as $candidate) {
                    if (isset($attached[$candidate])) {
                        $owner = $attached[$candidate];
                        break;
                    }
                }
                if ($owner > 0) {
                    $ids[] = $owner;
                    continue;
                }
                $abs  = $uploads . '/' . ltrim($rel, '/');
                $real = realpath($abs);
                if ($real !== false && $uploads_real !== false && is_file($real)
                    && strncmp(str_replace('\\', '/', $real), str_replace('\\', '/', $uploads_real) . '/', strlen($uploads_real) + 1) === 0
                ) {
                    $files[] = $abs;
                }
            }
        }

        return [
            'att_ids' => array_values(array_unique(array_map('intval', $ids))),
            'files'   => array_values(array_unique($files)),
        ];
    }

    /**
     * Append wp_posts and wp_postmeta INSERT rows for the given attachment IDs
     * directly into the SQL files in $tmp_dir (creating them if needed).
     * Used by tickSqlAttach() (related media) and when media files are not
     * being exported but the attachment records still need to travel (so
     * options like site_icon resolve on the destination).
     *
     * Every open and write is checked: before, a failure here (disk full, an
     * unwritable temp folder) silently left the rows out and the export
     * finished "successfully", with media whose records never arrived on
     * the destination (audit P5-L3).
     *
     * @param int[]  $att_ids
     * @param string $tmp_dir
     * @return string '' on success, otherwise an error message for the user
     */
    private function appendAttachmentSql(array $att_ids, string $tmp_dir): string
    {
        global $wpdb;
        if (empty($att_ids)) {
            return '';
        }
        $ph = implode(',', array_fill(0, count($att_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM `{$wpdb->posts}` WHERE ID IN ({$ph})",
            ...$att_ids
        ), ARRAY_A);
        if (!$this->appendInsertRows($tmp_dir . '/posts.sql', $wpdb->prefix . 'posts', (array) $rows)) {
            return 'Could not write the attachment records to ' . $tmp_dir . '/posts.sql — the disk may be full or the temp directory unwritable.';
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $meta_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM `{$wpdb->postmeta}` WHERE post_id IN ({$ph})",
            ...$att_ids
        ), ARRAY_A);
        if (!$this->appendInsertRows($tmp_dir . '/postmeta.sql', $wpdb->prefix . 'postmeta', (array) $meta_rows)) {
            return 'Could not write the attachment records to ' . $tmp_dir . '/postmeta.sql — the disk may be full or the temp directory unwritable.';
        }
        return '';
    }

    /**
     * Appends one INSERT per row to $path. False if the file can't be opened
     * or any write comes up short. Nothing to write is a success.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function appendInsertRows(string $path, string $table, array $rows): bool
    {
        if (empty($rows)) {
            return true;
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- appending INSERT statements to a growing export .sql file; WP_Filesystem's put_contents() has no append mode.
        $handle = @fopen($path, 'a');
        if (!$handle) {
            return false;
        }
        $ok = true;
        foreach ($rows as $row) {
            $values = array_map(
                fn($v) => $this->table_helper->escapeValue($v),
                array_values((array) $row)
            );
            $line = "INSERT INTO `{$table}` VALUES(" . implode(', ', $values) . ");\n";
            if (fwrite($handle, $line) !== strlen($line)) {
                $ok = false;
                break;
            }
        }
        if (!fclose($handle)) {
            $ok = false;
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        return $ok;
    }

    /** @var string|null Memoized per-instance — get_allowed_mime_types() itself is cheap, but this is called once per post scanned by extractUploadPaths(), potentially many times per related-media export. */
    private ?string $upload_extensions_pattern = null;

    /**
     * Every file extension the site itself accepts as an upload, as a
     * ready-to-interpolate regex alternation — derived from
     * get_allowed_mime_types() rather than a hand-curated, always-slightly-
     * stale list, so a document type this site genuinely allows (.docx,
     * .xlsx, .zip, .csv, or anything a plugin adds via the upload_mimes
     * filter) is never silently un-discoverable in related-media mode just
     * because it isn't one of a fixed handful of image/media types.
     */
    private function uploadExtensionsPattern(): string
    {
        if ($this->upload_extensions_pattern === null) {
            $exts = [];
            foreach (array_keys(get_allowed_mime_types()) as $key) {
                foreach (explode('|', $key) as $ext) {
                    $ext = trim($ext);
                    if ($ext !== '') {
                        $exts[] = preg_quote($ext, '#');
                    }
                }
            }
            $exts = array_unique($exts);
            // Longest-first — PCRE alternation tries branches left-to-right
            // and stops at the first one that matches, it does NOT pick the
            // longest possible match the way some other regex engines do.
            // get_allowed_mime_types() lists 'doc' before 'docx' and 'jpe'
            // before 'jpeg' — without this sort, matching "contract.docx"
            // would let the 'doc' branch succeed first and silently truncate
            // the captured filename to "contract.doc", one character short.
            usort($exts, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            $this->upload_extensions_pattern = implode('|', $exts);
        }
        return $this->upload_extensions_pattern;
    }

    /**
     * Extract relative upload paths from arbitrary text (post_content, postmeta JSON/shortcodes).
     * Appends to $paths in-place; deduplication happens at the caller.
     */
    private function extractUploadPaths(string $text, array &$paths): void
    {
        // JSON stored by PHP's json_encode escapes / as \/ — unescape before scanning.
        $text = str_replace('\\/', '/', $text);
        preg_match_all(
            '#/uploads/([\w/.\-]+\.(?:' . $this->uploadExtensionsPattern() . '))#i',
            $text,
            $matches
        );
        foreach ($matches[1] as $rel) {
            $paths[] = ltrim($rel, '/');
        }
    }

    // =========================================================================
    // Shared manifest + done ticks
    // =========================================================================

    private function tickManifest(ExportState $state, array $data, ExportJob $job, string $job_id): array
    {
        $tmp_dir       = $this->tmpDirForJob($job_id);
        if ($job->full_backup) {
            $skipped_tables = array_values(array_intersect($data['all_tables'] ?? [], AdvancedOptions::skippedTables($job_id)));
            $state->update(['skipped_tables' => $skipped_tables]);
            $data['skipped_tables'] = $skipped_tables;
        }
        $manifest      = $this->manifest_builder->build($job, $state, $tmp_dir);
        $manifest_json = $this->manifest_builder->toJson($manifest);

        $zip_path = $this->tempZipPath($job_id);
        $archive  = new PackageArchive($zip_path);
        if (!$archive->open()) {
            return ['error' => 'Could not open the package archive to write the manifest (' . $archive->lastError() . ').', 'done' => true];
        }

        if ($job->full_backup) {
            // SQL files are already in the ZIP from tickFilesBatch.
            // Add per-table SQL files that were written to tmp dir.
            $all_tables     = array_values(array_diff($data['all_tables'] ?? [], $data['skipped_tables'] ?? []));
            $missing_tables = [];
            foreach ($all_tables as $table) {
                $file = $tmp_dir . '/' . $table . '.sql';
                if (file_exists($file)) {
                    $archive->addFile($file, 'sql/tables/' . $table . '.sql');
                } else {
                    $missing_tables[] = $table;
                }
            }
            // manifest.full_backup.tables (below) is this same $all_tables list — if any
            // table's tmp SQL file never got written (interrupted tick, disk issue), the
            // manifest would otherwise list a table the package doesn't actually contain.
            // Both the standalone installer and the in-admin import path silently skip a
            // missing zip entry, so this previously surfaced as a late, confusing failure
            // (e.g. "wp_options did not exist") instead of a clear export-time error.
            if (!empty($missing_tables)) {
                $archive->close();
                return [
                    'error' => 'Export failed: table(s) missing from package: ' . implode(', ', $missing_tables),
                    'done'  => true,
                ];
            }
        } else {
            // Add selective SQL temp files. Plugin/Theme/Core Backup packages
            // fall into this branch too (only full_backup gets the dedicated
            // per-table path above) — none of these files exist for those
            // modes (they carry no DB content), so the file_exists() checks
            // below just add nothing for them.
            $sql_files = [
                'sql/posts.sql'              => $tmp_dir . '/posts.sql',
                'sql/postmeta.sql'           => $tmp_dir . '/postmeta.sql',
                'sql/terms.sql'              => $tmp_dir . '/terms.sql',
                'sql/term_taxonomy.sql'      => $tmp_dir . '/term_taxonomy.sql',
                'sql/term_relationships.sql' => $tmp_dir . '/term_relationships.sql',
                'sql/termmeta.sql'           => $tmp_dir . '/termmeta.sql',
                'sql/options.sql'            => $tmp_dir . '/options.sql',
            ];
            foreach ($sql_files as $archive_path => $abs_path) {
                if (file_exists($abs_path)) {
                    $archive->addFile($abs_path, $archive_path);
                }
            }
        }

        // Bundled into every installer-eligible package (full_backup,
        // plugin_backup, theme_backup, core_backup, media_backup —
        // ManifestBuilder only sets 'installer' for those, never for
        // 'selective'), not just Full Backup —
        // the standalone download (ExportAjax::download_installer()) now serves
        // a package-agnostic, un-zipped extractor loader that expects
        // dg-installer/ to already be bundled inside whatever package it's
        // paired with, for every restorable mode.
        if (!empty($manifest['installer'])) {
            $this->bundleInstaller($archive, $manifest['installer']);
        }

        $archive->addFromString('manifest.json', $manifest_json);
        // close() is when ZipArchive actually reads all queued addFile() paths —
        // unlinks must happen AFTER this, not before. It is also the only point
        // at which a failure to write the manifest/SQL/installer can be detected:
        // a failed close() drops all of them while leaving a still-valid-looking
        // archive, and tickDone() deletes the tmp dir holding the sources next.
        if (!$archive->close()) {
            return ['error' => 'Failed to write the manifest and SQL files into the package (' . $archive->lastError() . '). The package would have been unusable, so the export was stopped.', 'done' => true];
        }

        if (!empty($data['system_zip_pending'])) {
            // Dedicated backup/full-backup modes — unchanged existing behavior.
            $next = 'files_zip_exec';
            $state->update(['next_tick' => $next, 'progress' => 95]);
        } else {
            // Selective mode: merge whichever of plugin/theme files or media
            // deferred their archiving to the system-zip fast path. Both can be
            // pending at once (e.g. Plugin Files + Media both selected) — one
            // combined shell call handles all of it rather than sequencing
            // multiple separate zip-exec ticks.
            $deferred_map = array_merge(
                !empty($data['pt_system_zip_pending']) ? ($data['pt_scan_map'] ?? []) : [],
                !empty($data['media_system_zip_pending']) ? ($data['media_scan_map'] ?? []) : []
            );

            if (!empty($deferred_map)) {
                $next = 'selective_zip_exec';
                $state->update(['next_tick' => $next, 'selective_zip_exec_map' => $deferred_map, 'progress' => 95]);
            } else {
                $next = 'done';
                $state->update(['next_tick' => $next, 'progress' => 95]);
            }
        }

        return ['tick' => 'manifest', 'done' => false, 'progress' => 95, 'next_tick' => $next, 'message' => 'Building manifest…'];
    }

    /**
     * Copies the standalone installer (resources/installer/) into a Full Backup
     * package as real, unmodified files under dg-installer/ — no concatenation,
     * no build step. Ships each source file exactly as it sits on disk (see
     * D:\Dev\projects\migration\duplicator\installer for the precedent this
     * mirrors: real per-class files avoid WordPress.org Plugin Check's
     * application_detected heuristic in a way a reassembled single-file
     * installer would not). config.php is the only generated file — it carries
     * this specific package's installer secret/identity from $installer (the
     * manifest's 'installer' sub-array) so the bundled installer only works
     * against this package. Both entries are added unencrypted (placeholder for
     * the not-yet-built zip password protection feature — see PackageArchive's
     * $encrypted param) since the installer must be readable before anything
     * else in the archive can be decrypted.
     */
    private function bundleInstaller(PackageArchive $archive, array $installer): void
    {
        foreach (InstallerBundle::files() as $rel => $abs_path) {
            $archive->addFile($abs_path, 'dg-installer/' . $rel, false);
        }

        $archive->addFromString('dg-installer/config.php', InstallerBundle::configContents($installer), false);
    }

    private function tickSelectiveZipExec(ExportState $state, array $data, string $job_id): array
    {
        $scan_map = $data['selective_zip_exec_map'] ?? [];
        $zip_path = $this->tempZipPath($job_id);

        // Every entry in pt_scan_map/media_scan_map (merged into this map by
        // tickManifest()) already carries its own scan-phase 'total', so the
        // progress denominator needs no dedicated state key — same file-count
        // convention advanceZipExecBatch() already uses elsewhere, not bytes.
        $files_total = array_sum(array_map(static fn(array $e): int => (int) ($e['total'] ?? 0), $scan_map));

        $r = $this->advanceZipExecBatch($state, $data, $scan_map, $zip_path, $job_id, 'selective_zip_exec', $files_total);
        if ($r['outcome'] !== 'finished') {
            return $r['response'];
        }

        $messages = array_map(
            fn(array $entry): string => 'Archived: ' . trim($entry['prefix'], '/'),
            $scan_map
        );

        return [
            'tick'      => 'selective_zip_exec',
            'done'      => false,
            'progress'  => 97,
            'next_tick' => 'done',
            'messages'  => array_merge($messages, $r['notes']),
        ];
    }

    private function tickDone(ExportState $state, array $data, ExportJob $job, string $job_id): array
    {
        $package_dir  = WP_CONTENT_DIR . '/deployguard-packages';
        // Short 'dg-' prefix, not 'deployguard-' — the .dg.zip extension below
        // already identifies these as DeployGuard packages. Domain root right
        // after 'dg-' so packages from different sites are distinguishable at
        // a glance (e.g. dg-soulsong-full-backup-...) when several end up in
        // the same downloads folder. New exports use .dg.zip (not the older
        // .deployguard.zip) — imports still accept both, see PackageAjax,
        // AutoBackupRetention, and the installer's Manifest::findZips().
        $package_name = sanitize_file_name($job->package_name ?: 'dg-' . $this->domainRoot() . '-' . $this->defaultPackageName($job)) . '-' . self::unguessableSuffix() . '.dg.zip';
        $dest_path    = $package_dir . '/' . $package_name;

        $temp_zip = $this->tempZipPath($job_id);

        // If the temp ZIP doesn't exist the archive was never built (ZipArchive failed earlier).
        if (!file_exists($temp_zip)) {
            return ['error' => 'Package build failed: archive not found at ' . $temp_zip . '. ZipArchive may have been unable to write to that location.', 'done' => true];
        }

        $archive = new PackageArchive($temp_zip);

        // Integrity gate — previously only ever ran on the system-zip path
        // (advanceZipExecBatch()), so the plain-PHP ZipArchive route that most
        // shared hosts take shipped completely unverified. Skipped only when the
        // file-archiving phase already verified this exact archive: nothing is
        // added to the zip after files_zip_exec/selective_zip_exec, and CHECKCONS
        // on a multi-GB, six-figure-entry archive is a real per-tick cost worth
        // paying exactly once. Runs BEFORE moveTo() — moveTo() mutates the
        // archive's own path to the destination on success, and a corrupt
        // archive should never reach the packages folder in the first place.
        $completeness_warning = null;
        if (empty($data['archive_verified'])) {
            $verify = $archive->verify();
            if (!$verify['valid']) {
                return [
                    'error' => 'The finished package failed verification (' . $verify['error']
                        . '). It was not moved into the packages folder. Re-run the export.',
                    'done'  => true,
                ];
            }
            // Entries added via addFromString()/the manifest+SQL+installer adds are
            // deliberately NOT counted in zip_entries_added, so file_count can only
            // ever be HIGHER than this lower bound — a shortfall means entries were
            // counted as added but never landed on disk, which is exactly the shape
            // of a silently-failed close() (see PackageArchive::close()). Warning,
            // not a hard error, matching advanceZipExecBatch()'s identical check —
            // files can legitimately vanish mid-backup on a live site.
            $expected = (int) ($data['zip_entries_added'] ?? 0);
            if ($expected > 0 && $verify['file_count'] < $expected) {
                $shortfall = $expected - $verify['file_count'];
                $completeness_warning = 'Warning: the finished package has ' . $shortfall
                    . ' fewer file entries than were added during the build — it may be incomplete. '
                    . 'Re-run the export and, if this recurs, contact your host about disk space or resource limits.';
                error_log('[DeployGuard] Package completeness check failed: archive has ' . $verify['file_count']
                    . ' entries, expected at least ' . $expected . ' (added during the file-archiving phase).');
            }
        }

        $moved = $archive->moveTo($dest_path);

        // Cleanup per-job temp dir (SQL files etc.)
        $tmp_dir = $this->tmpDirForJob($job_id);
        // Read first: the settings fingerprints init() took live in there.
        $tracker_hashes = null;
        $hashes_file    = $tmp_dir . '/' . self::TRACKER_HASHES_FILE;
        if (is_file($hashes_file)) {
            $decoded        = json_decode((string) file_get_contents($hashes_file), true);
            $tracker_hashes = is_array($decoded) ? $decoded : null;
        }
        if (is_dir($tmp_dir)) {
            Fs::delete($tmp_dir, true);
        }
        AdvancedOptions::clearSkippedTables($job_id);

        // Flush stat cache so file_exists reflects the rename/copy result
        clearstatcache(true, $dest_path);

        if (!$moved || !file_exists($dest_path)) {
            $temp_still_exists = file_exists($temp_zip) ? 'source still exists' : 'source removed';
            $dest_writable     = wp_is_writable($package_dir) ? 'dest dir writable' : 'dest dir not writable';
            return ['error' => 'Failed to move ' . basename($temp_zip) . ' → ' . $package_dir . ' (' . $temp_still_exists . ', ' . $dest_writable . ').', 'done' => true];
        }

        $size = filesize($dest_path);

        Fs::putContents($dest_path . '.meta', json_encode($this->buildMeta($job)));

        // Only a genuine Selective Deploy export advances the change-tracker —
        // Plugin/Theme/Core/Media Backup are same-site pre-update safety
        // snapshots, not a deploy to another site, and Full Backup was never
        // in scope either. See DeployTracker's class docblock. The Settings →
        // Misc on/off toggle only gates this automatic path — resetAll() (seed
        // on activation, toggle turned on, the manual "Reset baseline" button)
        // always runs regardless, since those are explicit actions.
        if (!$job->plugin_backup && !$job->theme_backup && !$job->core_backup && !$job->full_backup && !$job->media_backup) {
            $tracker = new DeployTracker();
            if ($tracker->isEnabled()) {
                // $data['att_ids'] — the attachments this job actually shipped
                // (set by tickMediaScan(), also what ManifestBuilder records as
                // attachment_ids) — lets updateAfterExport() advance media's
                // per-ID baseline for exactly what was exported, not the whole
                // library. Harmless to pass when media wasn't included at all
                // (empty array; updateAfterExport() only reads it when
                // $job->include_media is also true).
                // started_at/$tracker_hashes: baseline to when the export
                // began, so anything edited while it ran still shows as
                // changed (audit P4-M1). Both absent for a job started by an
                // older version — the tracker then falls back to "now".
                $tracker->updateAfterExport(
                    $job,
                    array_map('intval', $data['att_ids'] ?? []),
                    isset($data['started_at']) ? (int) $data['started_at'] : null,
                    $tracker_hashes
                );
            }
        }

        $state->update(['next_tick' => 'done', 'progress' => 100, 'package_path' => $dest_path,
                        'package_name' => $package_name, 'package_size' => $size]);

        $response = [
            'tick'         => 'done',
            'done'         => true,
            'progress'     => 100,
            'package_name' => $package_name,
            'package_size' => $size,
            'message'      => 'Package complete!',
        ];
        if ($completeness_warning !== null) {
            $response['messages'] = ['Package complete!', $completeness_warning];
        }
        return $response;
    }

    // =========================================================================
    // Plugin backup helpers
    // =========================================================================

    /**
     * Return the directories to scan and their corresponding ZIP prefixes for the current job.
     * Plugin backup: one entry per selected plugin slug → plugins/{slug}/
     * Full backup:   wp-content (and optionally core)
     */
    public function getBackupDirs(ExportJob $job): array
    {
        return $this->resolveBackupDirs($job)['dirs'];
    }

    /**
     * Resolves plugin_backup_slugs/theme_backup_slugs to real directories and
     * reports any requested slugs that couldn't be found on disk, so a caller
     * can treat a partial resolution (renamed/deleted plugin, permissions) as
     * an outright backup failure instead of silently backing up fewer items
     * than were requested — see tickFilesScan(), which is what lets Safe
     * Update's "backup succeeded" signal decide whether the real WordPress
     * update is allowed to proceed.
     *
     * @return array{dirs: array<string,string>, missing: string[]}
     */
    private function resolveBackupDirs(ExportJob $job): array
    {
        if ($job->plugin_backup) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $all_plugins = get_plugins();
            $self        = plugin_basename(DEPLOYGUARD_PLUGIN_FILE);
            $dirs        = [];
            $missing     = [];
            foreach ($job->plugin_backup_slugs as $slug) {
                $slug_lower = strtolower(sanitize_key($slug));
                $found      = false;
                foreach ($all_plugins as $file => $data) {
                    $real_dir = dirname($file) === '.' ? basename($file, '.php') : dirname($file);
                    if (strtolower($real_dir) === $slug_lower || strtolower(basename($file, '.php')) === $slug_lower) {
                        // DeployGuard's own plugin is left out of every picker (see
                        // PluginDirs's class docblock), but (2026-11-17) its own folder IS
                        // backed up here,
                        // as real files. Pickers never offer it, so it only gets here
                        // when DeployGuard itself is being updated (Safe Update, the
                        // intercepted Update button, AutoBackupHooks); skipping it
                        // used to fail every such backup with "Could not find on
                        // disk", blocking DeployGuard's own updates whenever automatic
                        // backups were on. Copying files out is harmless; only an
                        // in-admin RESTORE over itself is not, and
                        // ImportManager::tickRestoreBackupScan() skips it there. Never
                        // "fetch from WordPress.org" for it: that would be the free
                        // edition, not this one.
                        if ($file === $self) {
                            $real_path = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $real_dir;
                            if (is_dir($real_path)) {
                                $dirs[$real_path] = 'plugins/' . $real_dir . '/';
                                $found = true;
                            }
                            break;
                        }
                        // "Include Plugin Files" unchecked for this slug (the
                        // same shared flag full_backup uses): it's confirmed
                        // fetchable from WordPress.org (job->plugins_from_repo,
                        // decided once at init() time — see resolvePluginRepoAvailability()),
                        // so no directory is scanned for it here at all; the installer
                        // fetches it during restore instead (TickFilesAction's
                        // tickFilesBackupMode() download step). Counted as found, not
                        // missing — a deliberate omission. Never reached for Reinstall's
                        // plugin_backup jobs, which always explicitly send
                        // include_plugin_files=1, but it IS reached for Safe Update's
                        // whenever that action's "Bundle plugin files" checkbox is
                        // unchecked.
                        if ($this->isPluginFetchedFromRepo($job, $real_dir)) {
                            $found = true;
                            break;
                        }
                        $real_path = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $real_dir;
                        if (is_dir($real_path)) {
                            $dirs[$real_path] = 'plugins/' . $real_dir . '/';
                            $found = true;
                        }
                        break;
                    }
                }
                if (!$found) {
                    $missing[] = $slug;
                }
            }
            return ['dirs' => $dirs, 'missing' => $missing];
        }

        if ($job->theme_backup) {
            $all_themes = wp_get_themes();
            $dirs       = [];
            $missing    = [];
            foreach ($job->theme_backup_slugs as $slug) {
                $slug_lower = strtolower(sanitize_key($slug));
                $found      = false;
                foreach ($all_themes as $theme_slug => $theme) {
                    if (strtolower($theme_slug) === $slug_lower) {
                        $real_path = $theme->get_stylesheet_directory();
                        if (is_dir($real_path)) {
                            $dirs[$real_path] = 'themes/' . $theme_slug . '/';
                            $found = true;
                        }
                        break;
                    }
                }
                if (!$found) {
                    $missing[] = $slug;
                }
            }
            return ['dirs' => $dirs, 'missing' => $missing];
        }

        if ($job->core_backup) {
            $abs = rtrim(str_replace('\\', '/', ABSPATH), '/');
            return [
                'dirs' => [
                    $abs . '/wp-admin'    => 'core/wp-admin/',
                    $abs . '/wp-includes' => 'core/wp-includes/',
                ],
                'missing' => [],
            ];
        }

        if ($job->media_backup) {
            // No per-item picker (unlike plugin/theme backup) — it's always
            // every attachment, so there's nothing meaningful to select.
            // uses wp_get_upload_dir() rather than assuming WP_CONTENT_DIR .
            // '/uploads', so a site with a custom UPLOADS path/legacy
            // upload_path option/multisite per-site uploads dir is still
            // backed up correctly.
            $uploads_dir = rtrim(str_replace('\\', '/', wp_get_upload_dir()['basedir']), '/');
            return [
                'dirs'    => [$uploads_dir => 'uploads/'],
                'missing' => [],
            ];
        }

        // ABSPATH (the WordPress root) is always a scan target — not gated behind
        // include_core — so a root-level folder (e.g. a sibling subdomain's own
        // WordPress install, picked in the "WordPress root/" section of the Export
        // Wizard's folder grid — see ExportAjax::ajax_list_wp_dirs()) can always be
        // found and excluded regardless of that checkbox. include_core instead
        // narrows to specifically mean "also include wp-admin/wp-includes" — see
        // resolveScanFileExporter(), which excludes those two folders from the
        // 'files/core/' scan whenever include_core is off.
        return [
            'dirs'    => [
                WP_CONTENT_DIR => 'files/wp-content/',
                ABSPATH        => 'files/core/',
            ],
            'missing' => [],
        ];
    }

    // =========================================================================

    /**
     * Absolute path to this site's real uploads directory — forward slashes,
     * no trailing slash.
     *
     * Derived from wp_get_upload_dir() rather than assuming WP_CONTENT_DIR .
     * '/uploads': a site defining the UPLOADS constant or the legacy
     * upload_path option keeps its media somewhere else entirely, so the
     * hardcoded path simply doesn't exist there. Every media scan then walked
     * a non-existent directory, found nothing, and reported a perfectly
     * plausible "Found 0 media files…" with no error at all — Selective
     * Deploy shipped a package with zero media and still said "Package
     * complete!". Media Files mode (resolveBackupDirs()) and the "Include
     * Image Sizes" exclude set (resolveGeneratedSizeExcludeSet()) already
     * derived this correctly; Selective Deploy's own media ticks were the
     * one place that didn't.
     *
     * NOTE: this is the SOURCE read path only. The zip-internal prefix
     * ('files/wp-content/uploads/') is a fixed package-format constant that
     * both this plugin's importer and the standalone installer strip on
     * restore — it is deliberately independent of where either site really
     * keeps its uploads, which is what makes a package portable between a
     * standard-uploads and a custom-uploads site.
     */
    private function uploadsBaseDir(): string
    {
        return rtrim(str_replace('\\', '/', wp_get_upload_dir()['basedir']), '/');
    }

    private function tmpDir(): string
    {
        return WP_CONTENT_DIR . '/deployguard-tmp';
    }

    /**
     * The end of every package filename: the creation time (still readable,
     * so packages sort and can be told apart) plus 16 random hex characters
     * (64 bits). Packages hold the whole site, database included, and their
     * folder is protected only by an .htaccess deny rule, which nginx and
     * some other servers ignore — with a date-only name, anyone could
     * download a backup by guessing when it was made (audit H3).
     */
    /**
     * Name and version of each installed theme in $slugs, keyed by the
     * theme's REAL folder name. Matched case-insensitively, like the
     * backup's own folder lookup: slugs from the Export Wizard arrive
     * lower-cased (sanitize_key()), but a theme folder can be capitalised
     * (Divi's is "Divi"), and an exact lookup silently left its version out
     * of the manifest — which also stopped the Import Wizard showing the
     * installed-vs-backup version (audit P2-L1).
     *
     * @param string[] $slugs
     * @return array<int, array{slug:string, name:string, version:string}>
     */
    public static function themeInfo(array $slugs): array
    {
        $all_themes = wp_get_themes();
        $by_lower   = [];
        foreach (array_keys($all_themes) as $real_slug) {
            $by_lower[strtolower((string) $real_slug)] = (string) $real_slug;
        }
        $info = [];
        foreach ($slugs as $slug) {
            $real = $by_lower[strtolower((string) $slug)] ?? null;
            if ($real !== null) {
                $info[] = [
                    'slug'    => $real,
                    'name'    => (string) $all_themes[$real]->get('Name'),
                    'version' => (string) $all_themes[$real]->get('Version'),
                ];
            }
        }
        return $info;
    }

    /**
     * Name and version of each installed plugin in $slugs (folder names, or a
     * single-file plugin's file name without .php), matched case-insensitively
     * like themeInfo(). Used for the plugin files a Selective Deploy bundles,
     * so the Import Wizard can show installed-vs-package versions (2026-11-15).
     *
     * @param string[] $slugs
     * @return array<int, array{slug:string, name:string, version:string}>
     */
    public static function pluginInfo(array $slugs): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $by_lower = [];
        foreach (get_plugins() as $file => $data) {
            $real_dir = dirname($file) === '.' ? basename($file, '.php') : dirname($file);
            $by_lower[strtolower($real_dir)] = ['slug' => $real_dir, 'name' => (string) ($data['Name'] ?? $real_dir), 'version' => (string) ($data['Version'] ?? '')];
        }
        $info = [];
        foreach ($slugs as $slug) {
            $hit = $by_lower[strtolower((string) $slug)] ?? null;
            if ($hit !== null) {
                $info[] = $hit;
            }
        }
        return $info;
    }

    /**
     * Backs up ONE installed plugin or theme that a Selective import is about
     * to overwrite (Import Wizard's Pro option "Back up the plugins and themes
     * this import replaces", 2026-11-15). Same package as an automatic
     * pre-update backup (createSyncBackup(): listed under Automatic Backups,
     * restorable with the Import Wizard or the standalone installer). One item
     * per call so the import can do one per tick, within request time limits.
     *
     * $bundle_plugin_files false: a plugin whose installed version is still on
     * WordPress.org is recorded for a reinstall instead of copied (like Safe
     * Update's "Bundle plugin files" off); other plugins are always copied.
     * Themes are always copied (no WordPress.org reinstall path for themes).
     *
     * @return array{ok:bool, package:string}
     */
    /**
     * Records the plugins of a plugin_backup job that are still on WordPress.org
     * at their installed version for a reinstall instead of copying them
     * (job->plugins_from_repo). For automatic pre-update backups with
     * Settings > Auto-backup > "Bundle plugin files" off (2026-11-15). A lookup
     * that fails leaves the plugin copied, as everywhere else.
     */
    public function recordPluginsForRepoReinstall(ExportJob $job): void
    {
        $this->applyPluginRepoAvailability($job, $job->plugin_backup_slugs, 'installed');
    }

    public function createPreImportBackup(string $type, string $slug, bool $bundle_plugin_files): array
    {
        $job = new ExportJob();
        if ($type === 'plugin') {
            $job->plugin_backup        = true;
            $job->plugin_backup_slugs  = [$slug];
            $job->include_plugin_files = $bundle_plugin_files;
            if (!$bundle_plugin_files) {
                $this->applyPluginRepoAvailability($job, [$slug], 'installed');
            }
        } else {
            $job->theme_backup        = true;
            $job->theme_backup_slugs  = [$slug];
        }
        $ok = $this->createSyncBackup($job);
        return ['ok' => $ok, 'package' => $ok ? $this->lastSyncBackupName() : ''];
    }

    public static function unguessableSuffix(): string
    {
        return current_time('Ymd-His') . '-' . bin2hex(random_bytes(8));
    }

    private function tmpDirForJob(string $job_id): string
    {
        return WP_CONTENT_DIR . '/deployguard-tmp/' . $job_id;
    }

    /**
     * Ensure deployguard-packages exists and return its path.
     * Called early (from tempZipPath) so the directory is always ready before writing begins.
     */
    private function ensurePackageDir(): string
    {
        $package_dir = WP_CONTENT_DIR . '/deployguard-packages';
        if (!is_dir($package_dir)) {
            wp_mkdir_p($package_dir);
            Fs::putContents($package_dir . '/.htaccess', 'deny from all' . PHP_EOL);
            Fs::putContents($package_dir . '/index.php', '<?php // Silence is golden.');
        }
        return $package_dir;
    }

    /**
     * In-progress ZIP lives inside deployguard-packages/ so the final rename never crosses
     * a filesystem boundary (system temp dir is often on a separate partition/tmpfs).
     */
    private function tempZipPath(string $job_id): string
    {
        return $this->ensurePackageDir() . DIRECTORY_SEPARATOR . 'deployguard-' . $job_id . '.tmp.zip';
    }

    private function defaultPackageName(ExportJob $job): string
    {
        if ($job->plugin_backup) { return 'plugin-backup'; }
        if ($job->theme_backup)  { return 'theme-backup'; }
        if ($job->core_backup)   { return 'core-backup'; }
        if ($job->media_backup)  { return 'media-backup'; }
        if ($job->full_backup)   { return 'full-backup'; }
        if ($job->tracking)      { return 'tracked'; }
        return 'content';
    }

    /**
     * The "root" label used in export filenames — an admin-set override
     * (Settings → General) if one exists, otherwise DomainRoot::detect()'s
     * auto-detection from the site's own URL.
     */
    public function domainRoot(): string
    {
        $general  = (array) get_option('deployguard_general', []);
        $override = trim((string) ($general['domain_root_override'] ?? ''));
        return $override !== '' ? $override : DomainRoot::detect();
    }

    /**
     * Merge the legacy page_ids field (Pages only — no longer sent by the
     * wizard, kept for cross-upgrade compatibility with an older
     * ExportState job, see ExportJob::$page_ids) with narrow_post_ids (any
     * post type, including Pages — populated by the per-post-type item
     * picker's manual selection, or by the Export Wizard's "Select these"
     * changed-tracking auto-fill) into one per-type ID map for
     * SelectiveQueryBuilder. Both are empty on Free/wporg, and empty for an
     * un-narrowed type either way.
     *
     * @return array<string,int[]>
     */
    private function resolveNarrowedPostIds(ExportJob $job): array
    {
        $map = $job->narrow_post_ids;
        if (!empty($job->page_ids)) {
            $map['page'] = $job->page_ids;
        }
        return $map;
    }

    private function buildMeta(ExportJob $job): array
    {
        $meta = $this->buildMetaBase($job);
        // A pre-update backup made by the Updates/Plugins screens' own buttons
        // when automatic backups are on (safe-update.js) is an automatic backup:
        // listed and cleaned up with the others (2026-11-15).
        if ($job->auto_backup) {
            $meta['auto'] = true;
        }
        return $meta;
    }

    private function buildMetaBase(ExportJob $job): array
    {
        if ($job->plugin_backup) { return ['mode' => 'plugin_backup', 'subjects' => $job->plugin_backup_slugs]; }
        if ($job->theme_backup)  { return ['mode' => 'theme_backup',  'subjects' => $job->theme_backup_slugs]; }
        if ($job->core_backup)   { return ['mode' => 'core_backup',   'subjects' => []]; }
        if ($job->media_backup)  { return ['mode' => 'media_backup',  'subjects' => []]; }
        if ($job->full_backup)   { return ['mode' => 'full_backup',   'subjects' => []]; }
        return ['mode' => 'selective', 'subjects' => $job->post_types ?: []];
    }

    private function canUseSystemZip(): bool
    {
        return Fs::systemBinaryAvailable('zip');
    }

    private function tickFilesZipExec(ExportState $state, array $data, string $job_id): array
    {
        $scan_map = $data['scan_map'] ?? [];
        $zip_path = $this->tempZipPath($job_id);

        $r = $this->advanceZipExecBatch($state, $data, $scan_map, $zip_path, $job_id, 'files_zip_exec', (int) ($data['files_total'] ?? 0));
        if ($r['outcome'] !== 'finished') {
            return $r['response'];
        }

        // For plugin/theme backups, emit one log line per backed-up directory.
        $first_prefix = $scan_map[0]['prefix'] ?? '';
        if (strpos($first_prefix, 'plugins/') === 0 || strpos($first_prefix, 'themes/') === 0) {
            $strip    = strpos($first_prefix, 'plugins/') === 0 ? 'plugins/' : 'themes/';
            $label    = $strip === 'themes/' ? 'Backed up theme: ' : 'Backed up ';
            $messages = array_map(function (array $entry) use ($strip, $label): string {
                return $label . trim(str_replace($strip, '', $entry['prefix']), '/');
            }, $scan_map);
            return [
                'tick'     => 'files_zip_exec',
                'done'     => false,
                'progress' => 97,
                'next_tick'=> 'done',
                'messages' => array_merge($messages, $r['notes']),
            ];
        }

        return [
            'tick'     => 'files_zip_exec',
            'done'     => false,
            'progress' => 97,
            'next_tick'=> 'done',
            'messages' => array_merge(['Files archived'], $r['notes']),
        ];
    }

    /**
     * Shared batched/resumable zip-exec tick body for both system-zip call
     * sites (files_zip_exec and selective_zip_exec) — every mode now
     * archives via runSystemZipExecBatch() unconditionally (the single-call
     * runSystemZipExec() this replaced is gone), so both callers need the
     * exact same cursor-persist/accumulate/complete mechanics; only the
     * mode-specific messages on completion differ, which is why this
     * returns an outcome for the caller to finish rendering rather than a
     * full tick response.
     *
     * Progress is interpolated by cumulative FILE count ($files_total from
     * the caller, zip_files_done accumulated here) across the 95→97 window
     * — the same file-count-based convention tickFilesBatch() already uses
     * for its own 62→88 window — rather than by bytes, since the adaptive
     * byte budget only predicts a single batch's duration, not the
     * archive's total size in advance.
     *
     * Reuses the same zip_batch_cursor/zip_files_done/zip_files_vanished
     * state keys for both tick names — safe because a job is exactly one
     * mode for its whole life (tick()'s dispatch is a one-time switch on
     * $job->full_backup/plugin_backup/etc.), so 'files_zip_exec' and
     * 'selective_zip_exec' can never coexist in one job's state.
     *
     * @return array{outcome: 'error'|'continue'|'finished', response?: array, notes?: string[]}
     */
    private function advanceZipExecBatch(ExportState $state, array $data, array $scan_map, string $zip_path, string $job_id, string $tick_name, int $files_total): array
    {
        $cursor = $data['zip_batch_cursor'] ?? [
            'map_idx'         => 0,
            'offset'          => 0,
            'bytes_per_batch' => self::ZIP_EXEC_INITIAL_BYTES_PER_BATCH,
            'batches_run'     => 0,
        ];
        $zip_files_done     = (int) ($data['zip_files_done'] ?? 0);
        $zip_files_vanished = (int) ($data['zip_files_vanished'] ?? 0);

        $result = $this->runSystemZipExecBatch($scan_map, $zip_path, $job_id, $cursor);

        if (!$result['success']) {
            return ['outcome' => 'error', 'response' => ['error' => $result['error'], 'done' => true]];
        }

        $zip_files_done     += (int) ($result['added'] ?? 0);
        $zip_files_vanished += (int) ($result['vanished'] ?? 0);

        // Files legitimately vanishing mid-scan on a live site is expected in
        // small numbers (runSystemZipExecBatch()'s own docblock covers why this
        // isn't fatal there) — but silently, that count was never tracked,
        // logged, or surfaced anywhere, so a systemic problem (e.g. an entire
        // large subtree becoming unreadable) looked identical to a normal,
        // healthy build. Log every tick where it's non-zero so a real
        // occurrence leaves a trace even before the build finishes.
        if ($zip_files_vanished > 0 && (int) ($result['vanished'] ?? 0) > 0 && defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[DeployGuard] File-archiving phase: ' . $zip_files_vanished . ' file(s) vanished/unreadable so far (cumulative).');
        }

        if (!$result['done']) {
            $progress = 95 + (int) round(($zip_files_done / max($files_total, 1)) * 2);
            $progress = max(95, min(97, $progress));
            $state->update([
                'zip_batch_cursor'    => $result['cursor'],
                'zip_files_done'      => $zip_files_done,
                'zip_files_vanished'  => $zip_files_vanished,
            ]);
            return ['outcome' => 'continue', 'response' => [
                'tick'      => $tick_name,
                'done'      => false,
                'progress'  => $progress,
                'next_tick' => $tick_name,
                'message'   => '',
            ]];
        }

        // Completeness check now that the archive is finished — cross-checks
        // the running "files successfully added" total against what actually
        // landed in the archive on disk. This can only ever find file_count
        // LOWER than expected (the archive also contains manifest/SQL/readme
        // entries added by earlier phases, so an exact match is never
        // expected — see PackageArchive::verify()'s own docblock), so a
        // shortfall here means entries were lost somewhere between being
        // counted as "added" and actually landing in the on-disk zip — e.g. a
        // corrupted `zip -g` append — which is a real integrity problem the
        // build previously had no way to detect at all.
        $completeness_warning = null;
        if (is_int($result['file_count'] ?? null) && $result['file_count'] < $zip_files_done) {
            $shortfall = $zip_files_done - $result['file_count'];
            $completeness_warning = 'Warning: the final archive has ' . $shortfall
                . ' fewer file entries than were added during the build — the package may be incomplete. '
                . 'Re-run the export and, if this recurs, contact your host about resource limits during file archiving.';
            error_log('[DeployGuard] File-archiving completeness check failed: archive has ' . $result['file_count']
                . ' entries, expected at least ' . $zip_files_done . ' (added during the file-archiving phase).');
        }

        $vanished_note = null;
        if ($zip_files_vanished > 0) {
            $vanished_note = $zip_files_vanished === 1
                ? '1 file could not be included (it was removed or became unreadable during the backup).'
                : $zip_files_vanished . ' files could not be included (they were removed or became unreadable during the backup).';
        }

        $state->update([
            'next_tick'           => 'done',
            'progress'            => 97,
            'zip_batch_cursor'    => null,
            'zip_files_done'      => null,
            'zip_files_vanished'  => null,
            // Tells tickDone() this exact archive was already CHECKCONS-verified
            // by runSystemZipExecBatch() (via the $result['file_count'] check
            // above) — skips a redundant second full-archive verify pass there.
            'archive_verified'    => true,
        ]);

        $notes = [];
        if ($vanished_note !== null) { $notes[] = $vanished_note; }
        if ($completeness_warning !== null) { $notes[] = $completeness_warning; }

        return ['outcome' => 'finished', 'notes' => $notes];
    }

    /**
     * Creates (idempotently — safe to call repeatedly across many batch ticks,
     * only ever creates what's missing) the symlink-based staging area
     * runSystemZipExecBatch() zips from, plus a README explaining what it is.
     * Extracted into one place specifically because of the symlink-safety
     * history here (see this project's CLAUDE.md — a real 1.7.2 production
     * incident where a recursive delete followed one of these symlinks into
     * live source content): every system-zip job now archives in batches
     * across many ticks (not just Full Backup with Chunked Build on), so
     * this staging area's exposure window on disk is minutes rather than one
     * request for every mode — the README is defense-in-depth against some
     * OTHER tool's non-symlink-aware recursive delete finding this directory
     * first.
     *
     * IMPORTANT: nothing that zips from this staging area may ever add `-r`
     * (recursive) to its zip command — each symlink here points at a real
     * source directory (e.g. ABSPATH) that itself CONTAINS this plugin's own
     * wp-content/deployguard-tmp/{job_id}/zip_staging — a recursive zip would
     * descend into its own staging symlink indefinitely. The explicit `-@`
     * file list is what prevents this and must stay that way. Never add `-y`
     * either — storing symlinks as links instead of following them breaks the
     * whole staging approach, which depends on `zip` following them to reach
     * the real files.
     */
    private function ensureZipStaging(array $scan_map, string $job_id): string
    {
        $staging = $this->tmpDirForJob($job_id) . '/zip_staging';
        wp_mkdir_p($staging);

        $readme = $staging . '/README.txt';
        if (!file_exists($readme)) {
            Fs::putContents($readme, "DeployGuard temporary export staging area.\n\n"
                . "The entries in this folder are SYMLINKS pointing directly at real "
                . "site content (WordPress core / wp-content), created only for the "
                . "duration of a Full Backup build. Do not follow a recursive delete "
                . "through them with a tool that isn't symlink-aware -- it will delete "
                . "the real content they point at, not just the link. This folder and "
                . "its contents are removed automatically once the build finishes or "
                . "is cancelled.\n");
        }

        foreach ($scan_map as $entry) {
            $prefix    = rtrim($entry['prefix'], '/');
            $link_path = $staging . '/' . $prefix;
            wp_mkdir_p(dirname($link_path));
            if (!file_exists($link_path)) {
                symlink($entry['dir'], $link_path);
            }
        }

        return $staging;
    }

    /**
     * Adapts runSystemZipExecBatch()'s byte-per-batch budget toward
     * ZIP_EXEC_TARGET_SECONDS using the previous batch's own measured elapsed
     * time — see the class-level docblock next to the ZIP_EXEC_* constants
     * for why bytes (not a file count or a wall-clock loop budget) is the
     * right thing to adapt here. Damped: grows at most 2x, shrinks at most
     * 4x, per call — undamped scaling would let one atypical batch (e.g. a
     * run of already-compressed video immediately after a run of tiny text
     * files) swing the budget wildly for several batches afterward.
     */
    private function nextZipByteBudget(int $currentBudget, float $elapsedSeconds): int
    {
        $ratio = self::ZIP_EXEC_TARGET_SECONDS / max($elapsedSeconds, 0.001);
        $ratio = $ratio > 1 ? min($ratio, 2.0) : max($ratio, 0.25);
        $next  = (int) round($currentBudget * $ratio);
        return max(self::ZIP_EXEC_MIN_BYTES_PER_BATCH, min(self::ZIP_EXEC_MAX_BYTES_PER_BATCH, $next));
    }

    /**
     * Archives a resolved scan_map (each entry: dir/prefix/list_file) across
     * multiple exec() calls (one per tick, resumable via a persisted cursor)
     * instead of one single call covering every file, using `zip -g` (--grow)
     * so each batch appends to the archive in roughly-O(1) additional work relative to
     * what's already in it, rather than the DEFAULT behaviour of `zip` adding
     * to an existing archive: writing a whole new archive to a temp file,
     * copying every already-added entry through, then renaming. Omitting -g
     * would make chunking itself an O(n²) trap — N batches on a growing
     * multi-GB archive means roughly N full rewrites of it. This flag is
     * load-bearing: removing it still produces a *correct* archive, just
     * catastrophically slowly, which is exactly the kind of regression that's
     * easy to silently reintroduce in a later refactor. Do not remove it.
     *
     * Never adds -r or -y — see ensureZipStaging()'s docblock for why.
     *
     * Never retries a failed batch: a `zip -g` process that fails partway
     * through (as opposed to a clean non-zero exit before writing anything)
     * can leave a stale central-directory record with wrong offsets — unsafe
     * to resume from. A build that fails mid-zip is a failed build, using the
     * same cleanup path (cleanupJob()) any other export failure already does.
     * The alternative — attempting to resume — risks silently shipping a
     * corrupt backup, the worst possible outcome for this specific product.
     *
     * @param array $cursor {map_idx:int, offset:int, bytes_per_batch:int, batches_run:int}
     * @return array{success: bool, done: bool, cursor?: ?array, added?: int, vanished?: int, file_count?: ?int, error?: string}
     */
    private function runSystemZipExecBatch(array $scan_map, string $zip_path, string $job_id, array $cursor): array
    {
        $map_idx     = $cursor['map_idx'] ?? 0;
        $offset      = $cursor['offset'] ?? 0;
        $budget      = $cursor['bytes_per_batch'] ?? self::ZIP_EXEC_INITIAL_BYTES_PER_BATCH;
        $batches_run = $cursor['batches_run'] ?? 0;

        if ($batches_run >= self::ZIP_EXEC_MAX_BATCHES) {
            return [
                'success' => false,
                'done'    => true,
                'error'   => 'File archiving exceeded its maximum batch count (' . self::ZIP_EXEC_MAX_BATCHES
                    . ') — this site\'s file set is larger than this safety valve currently allows.',
            ];
        }

        if (empty($scan_map) || $map_idx >= count($scan_map)) {
            return ['success' => true, 'done' => true, 'cursor' => null, 'added' => 0, 'vanished' => 0];
        }

        $staging = $this->ensureZipStaging($scan_map, $job_id);

        $entry       = $scan_map[$map_idx];
        $abs_dir     = rtrim(str_replace('\\', '/', $entry['dir']), '/');
        $prefix      = rtrim($entry['prefix'], '/');

        // Every zip-exec call site now routes through this one method (the
        // unbounded, single-call runSystemZipExec() this replaced is gone),
        // so a scan_map entry's list_file can be either format: the chunked
        // scan's streaming newline-delimited FileList ('.txt') or the
        // unchunked scan's single JSON array ('.json') — mirrors
        // FileExporter::addBatch()'s own identical extension-based branch
        // for the exact same dual-format problem. json_decode() happens once
        // per TICK here (not once per $peek_size sub-slice below), matching
        // addBatch()'s $known_total cost profile — re-decoding per slice
        // would reproduce the O(n^2) trap that parameter exists to avoid.
        $is_txt  = substr($entry['list_file'], -4) === '.txt';
        $list    = $is_txt ? new FileList($entry['list_file']) : null;
        $json    = $is_txt ? null : (json_decode((string) @file_get_contents($entry['list_file']), true) ?: []);
        $sliceAt = static function (int $off, int $lim) use ($is_txt, $list, $json): array {
            return $is_txt ? $list->slice($off, $lim) : array_slice($json, $off, $lim);
        };
        $entry_total = $entry['total'] ?? ($is_txt ? $list->count() : count($json));

        // Fill this batch up to the byte budget (or the file-count cap, or the
        // end of this entry's list), stat-ing candidates as we go — filesize()
        // is effectively free here (the same PHP single-entry stat cache
        // reasoning already established for the walk itself: is_file()/
        // filesize() right after each other on the same path are cache hits).
        $lines           = [];
        $bytes_so_far    = 0;
        $consumed        = 0;
        $vanished        = 0;
        $list_exhausted  = false;
        $peek_size       = 2000; // read candidates in modest sub-slices, not the whole remaining list

        while (($offset + $consumed) < $entry_total && count($lines) < self::ZIP_EXEC_MAX_FILES_PER_BATCH) {
            $take       = min($peek_size, self::ZIP_EXEC_MAX_FILES_PER_BATCH - count($lines));
            $candidates = $sliceAt($offset + $consumed, $take);
            if (empty($candidates)) {
                // List shorter than $entry_total claims (e.g. tickMediaScan()'s
                // array_unique(array_merge(...)) de-duplicating below the total
                // it computed before dedup) — treat as exhausted, not fatal.
                // Folded into $entry_done below so this entry actually advances
                // instead of returning the same unchanged cursor on every
                // subsequent tick until ZIP_EXEC_MAX_BATCHES' safety valve
                // eventually kills the build with a confusing error.
                $list_exhausted = true;
                break;
            }
            foreach ($candidates as $abs_file) {
                $consumed++;
                if (!is_file($abs_file) || !is_readable($abs_file)) {
                    // Files legitimately vanish mid-backup on a live site — skip,
                    // don't fail the whole batch over it (Info-ZIP's own exit code
                    // for a missing -@ entry would otherwise kill the entire batch).
                    $vanished++;
                    continue;
                }
                $size = @filesize($abs_file) ?: 0;
                // A single file larger than the whole budget still goes in on its
                // own — guarantees forward progress rather than looping forever.
                if (!empty($lines) && ($bytes_so_far + $size) > $budget) {
                    $consumed--; // put this one back for the next batch
                    break 2;
                }
                $rel            = ltrim(str_replace($abs_dir, '', str_replace('\\', '/', $abs_file)), '/');
                $lines[]        = $prefix . '/' . $rel;
                $bytes_so_far  += $size;
                if (count($lines) >= self::ZIP_EXEC_MAX_FILES_PER_BATCH) {
                    break;
                }
            }
        }

        $new_offset = $offset + $consumed;
        $entry_done = $new_offset >= $entry_total || $list_exhausted;

        if (empty($lines)) {
            // Nothing to add this round — either every remaining candidate in
            // this entry vanished, or it was already exhausted. No exec() call
            // needed; just advance the cursor.
            $next_idx = $entry_done ? $map_idx + 1 : $map_idx;
            $next_off = $entry_done ? 0 : $new_offset;
            $done     = $entry_done && $next_idx >= count($scan_map);

            // This can be the terminal batch of the whole file phase (e.g. the
            // last scan_map entry's remaining candidates all vanished) — verify
            // here too, same as the exec()'d branch below, so a build can never
            // reach 'done' without the archive's central directory ever having
            // been opened and checked at least once.
            if ($done) {
                $verify = (new PackageArchive($zip_path))->verify();
                if (!$verify['valid']) {
                    return ['success' => false, 'done' => true, 'error' => 'Archive failed verification after the final batch: ' . $verify['error']];
                }
            }

            // batches_run is incremented here too (not just on the exec()'d path
            // below), as a second line of defense — the real fix for a list
            // shorter than $entry_total claims is $list_exhausted folding into
            // $entry_done above, which now advances map_idx/offset on the very
            // next return instead of repeating this same cursor. Keeping the
            // counter incrementing here too still matters for a DIFFERENT
            // degenerate case: every remaining candidate in a very large
            // entry vanishing (all $vanished, none added) tick after tick,
            // which advances $offset/$consumed correctly but could otherwise
            // run for a very long time before naturally exhausting the list —
            // ZIP_EXEC_MAX_BATCHES still bounds that.
            return [
                'success'    => true,
                'done'       => $done,
                'cursor'     => $done ? null : ['map_idx' => $next_idx, 'offset' => $next_off, 'bytes_per_batch' => $budget, 'batches_run' => $batches_run + 1],
                'added'      => 0,
                'vanished'   => $vanished,
                'file_count' => $done ? $verify['file_count'] : null,
            ];
        }

        $batch_filelist = $this->tmpDirForJob($job_id) . '/zip_batch_filelist.txt';
        $filelist_content = implode("\n", $lines);
        if (!$this->writeChecked($batch_filelist, $filelist_content)) {
            // A failed/partial write here previously fell straight through to
            // the exec() below, which would run `zip -@` against a missing,
            // empty, or truncated file list — silently zipping fewer files
            // than this batch actually claimed to process (or none at all),
            // with the tick still reporting success and advancing its cursor
            // past them.
            return [
                'success' => false,
                'done'    => true,
                'error'   => 'Could not write the batch file list (' . $batch_filelist . ') — the disk may be full or the temp directory unwritable.',
            ];
        }

        $cmd = 'cd ' . escapeshellarg($staging)
             . ' && zip -q -g ' . escapeshellarg($zip_path)
             . ' -@ < ' . escapeshellarg($batch_filelist) . ' 2>&1';

        $start = microtime(true);
        exec($cmd, $output, $exit_code);
        $elapsed = microtime(true) - $start;

        if ($exit_code !== 0) {
            return [
                'success' => false,
                'done'    => true,
                'error'   => 'System zip failed (exit ' . $exit_code . '): ' . implode('; ', array_slice($output, 0, 3)),
            ];
        }

        $next_budget = $this->nextZipByteBudget($budget, $elapsed);
        $next_idx    = $entry_done ? $map_idx + 1 : $map_idx;
        $next_off    = $entry_done ? 0 : $new_offset;
        $done        = $entry_done && $next_idx >= count($scan_map);

        if ($done) {
            // Last batch of the last entry — verify before declaring the file
            // phase complete. A failed open() is a hard error (the central
            // directory is unreadable — exactly the shape of corruption a bad
            // -g append could cause); a file-count mismatch against what was
            // scanned is only a warning (see PackageArchive::verify()'s own
            // docblock for why an exact-match assertion would be wrong here).
            $verify = (new PackageArchive($zip_path))->verify();
            if (!$verify['valid']) {
                return ['success' => false, 'done' => true, 'error' => 'Archive failed verification after the final batch: ' . $verify['error']];
            }
        }

        return [
            'success'    => true,
            'done'       => $done,
            'cursor'     => $done ? null : ['map_idx' => $next_idx, 'offset' => $next_off, 'bytes_per_batch' => $next_budget, 'batches_run' => $batches_run + 1],
            'added'      => count($lines),
            'vanished'   => $vanished,
            // Only present on the final batch (the one that just ran verify()
            // above) — lets the caller cross-check its own running zip_files_done
            // total against what actually landed in the archive on disk, since a
            // batched `zip -g` writer is different code from the rest of a
            // build's writes and previously had no completeness check at all.
            'file_count' => $done ? $verify['file_count'] : null,
        ];
    }

    // =========================================================================
    // Synchronous backup (for upgrader_pre_install / auto-update context)
    // =========================================================================

    /**
     * Create a backup package synchronously — no AJAX tick loop required.
     * Used by AutoBackupHooks when WordPress fires upgrader_pre_install.
     *
     * Returns true on success, false on failure (errors logged to error_log).
     */
    /** File name of the package the last successful createSyncBackup() wrote. */
    private string $last_sync_backup = '';

    public function lastSyncBackupName(): string
    {
        return $this->last_sync_backup;
    }

    public function createSyncBackup(ExportJob $job): bool
    {
        $this->last_sync_backup = '';
        if (!ServerLimits::raiseTimeLimit(300)) {
            error_log('[DEPLOYGUARD] createSyncBackup: host refused to raise max_execution_time; proceeding with the existing limit');
        }

        try {
            $dirs = $this->getBackupDirs($job);
            // A plugin backup made with "Bundle plugin files" off can legitimately
            // have no files at all: every plugin in it is recorded for a WordPress.org
            // reinstall instead (plugins_from_repo) — see createPreImportBackup().
            $repo_only = $job->plugin_backup && !empty($job->plugins_from_repo);
            if (empty($dirs) && !$repo_only) {
                error_log('[DEPLOYGUARD] createSyncBackup: no directories found for backup');
                return false;
            }

            $type = $job->plugin_backup ? 'plugin' : ($job->theme_backup ? 'theme' : 'core');
            $slug = $job->plugin_backup
                ? (implode('-', $job->plugin_backup_slugs) ?: 'plugin')
                : ($job->theme_backup ? (implode('-', $job->theme_backup_slugs) ?: 'theme') : 'core');

            $package_dir = WP_CONTENT_DIR . '/deployguard-packages';
            wp_mkdir_p($package_dir);
            $zip_name    = 'dg-auto-bak-' . $this->domainRoot() . '-' . $type . '-' . sanitize_file_name($slug) . '-' . self::unguessableSuffix() . '.dg.zip';
            $zip_path    = $package_dir . '/' . $zip_name;

            $archive = new PackageArchive($zip_path);
            if (!$archive->open()) {
                error_log('[DEPLOYGUARD] createSyncBackup: could not create archive at ' . $zip_path);
                return false;
            }

            $tmp_dir = WP_CONTENT_DIR . '/deployguard-tmp/autobak-' . uniqid('', true);
            wp_mkdir_p($tmp_dir);

            $fe = new FileExporter();
            $i  = 0;
            foreach ($dirs as $abs_dir => $zip_prefix) {
                $list_file = $tmp_dir . '/list_' . $i++ . '.json';
                $dir_total = $fe->scan($abs_dir, $list_file);
                if ($dir_total === null) {
                    // A failed write here previously fell through to addBatch()'s
                    // own !file_exists($list_file) check, which reports 'done' =>
                    // true with zero files added — the do-while below would exit
                    // immediately as if this directory were legitimately empty,
                    // and the automatic pre-update backup would report success
                    // with real content silently missing. Caught by this method's
                    // own try/catch (below), same as every other failure path here.
                    throw new \RuntimeException('Could not write the file list (' . $list_file . ') for automatic backup of ' . $abs_dir);
                }
                $offset = 0;
                do {
                    $result = $fe->addBatch($list_file, $abs_dir, $zip_prefix, $offset, $archive, $dir_total);
                    $offset = $result['new_offset'];
                } while (!$result['done']);
            }

            // The standalone installer goes in too, exactly as tickManifest()
            // does for wizard-built backups: this package exists for the case
            // where the update breaks wp-admin, which is when the Import
            // Wizard can't be reached (audit P4-H2).
            $sync_manifest = $this->buildSyncManifest($job);
            $this->bundleInstaller($archive, $sync_manifest['installer']);

            $archive->addFromString('manifest.json', json_encode(
                $sync_manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ));

            if (!$archive->close()) {
                // A failed close() silently discards everything queued above while
                // leaving a still-valid-looking archive on disk (see
                // PackageArchive::close()'s docblock) — the old unconditional
                // `$success = file_exists($zip_path)` below would otherwise report
                // a successful backup and let Safe Update's real plugin/theme/core
                // update proceed on the strength of a backup that never happened.
                // Must delete the partial zip too, or it shows up as a real
                // backup in the Packages list.
                error_log('[DEPLOYGUARD] createSyncBackup: archive close failed for ' . $zip_path . ' (' . $archive->lastError() . '); the backup is incomplete');
                Fs::delete($tmp_dir, true);
                Fs::delete($zip_path);
                return false;
            }

            $meta         = $this->buildMeta($job);
            $meta['auto'] = true;
            Fs::putContents($zip_path . '.meta', json_encode($meta));

            // Cleanup temp dir
            Fs::delete($tmp_dir, true);

            $success = file_exists($zip_path);
            if ($success) {
                $this->last_sync_backup = $zip_name;
                // Lets other code (e.g. UpdateNotificationHooks) learn which backup
                // package(s) were created for this update without needing shared
                // object state — createSyncBackup() is the only place that knows
                // $zip_name, and this fires before upgrader_process_complete since
                // AutoBackupHooks calls this from upgrader_pre_install/_pre_download,
                // both strictly earlier in the same request.
                do_action('deployguard_backup_created', $zip_name, $type, $slug);
            }
            return $success;

        } catch (\Throwable $e) {
            error_log('[DEPLOYGUARD] createSyncBackup exception: ' . $e->getMessage());
            return false;
        }
    }

    private function buildSyncManifest(ExportJob $job): array
    {
        global $wpdb;

        if ($job->plugin_backup)     { $mode = 'plugin_backup'; }
        elseif ($job->theme_backup)  { $mode = 'theme_backup'; }
        else                          { $mode = 'core_backup'; }

        $manifest = [
            'format_version' => '1.0',
            'created_at'     => gmdate('c'),
            'mode'           => $mode,
            'source'         => [
                'site_url'       => get_site_url(),
                'home_url'       => get_home_url(),
                'wp_version'     => get_bloginfo('version'),
                'php_version'    => PHP_VERSION,
                'db_prefix'      => $wpdb->prefix,
                'plugin_version' => DEPLOYGUARD_VERSION,
            ],
            // Same two keys ManifestBuilder::build() writes for these modes.
            'is_pro'         => \DeployGuard\Licensing\Tier::isPro(),
            'installer'      => ManifestBuilder::newInstallerIdentity(),
        ];

        if ($job->plugin_backup) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $all_plugins  = get_plugins();
            $update_data  = get_site_transient('update_plugins');
            $needs_update = is_object($update_data) ? ($update_data->response ?? []) : [];
            $plugin_info  = [];
            foreach ($job->plugin_backup_slugs as $slug) {
                $slug_lower = strtolower(sanitize_key($slug));
                foreach ($all_plugins as $file => $data) {
                    $real_dir = dirname($file) === '.' ? basename($file, '.php') : dirname($file);
                    if (strtolower($real_dir) === $slug_lower || strtolower(basename($file, '.php')) === $slug_lower) {
                        $plugin_info[] = [
                            'slug'        => $real_dir,
                            'name'        => $data['Name'],
                            'version'     => $data['Version'],
                            'has_update'  => isset($needs_update[$file]),
                            'new_version' => isset($needs_update[$file]) ? $needs_update[$file]->new_version : null,
                        ];
                        break;
                    }
                }
            }
            $manifest['plugin_backup'] = [
                'plugins'              => $plugin_info,
                'plugins_dir'          => 'plugins/',
                // Same keys as a wizard-built Plugin Backup (ManifestBuilder::
                // pluginRepoManifestFields()): with files bundled this is
                // include_plugin_files=true and an empty map, as before.
                'include_plugin_files' => $job->include_plugin_files,
                'plugins_from_repo'    => $job->plugins_from_repo,
            ];

        } elseif ($job->theme_backup) {
            $manifest['theme_backup'] = ['themes' => self::themeInfo($job->theme_backup_slugs), 'themes_dir' => 'themes/'];

        } else {
            $manifest['core_backup'] = ['dirs' => ['wp-admin', 'wp-includes']];
        }

        return $manifest;
    }
}
