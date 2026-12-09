<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

use DeployGuard\Sql\TableHelper;
use DeployGuard\Replace\Replace;

/**
 * Reads SQL files from the package and imports them into temp tables.
 * Applies URL replacement and conflict/author resolution per row.
 *
 * Assumes every input file is a stream of single-line `INSERT INTO
 * \`table\` VALUES(...);` statements produced by SqlExporter/ChunkedWriter —
 * this is a hand-rolled tokenizer (parseValues()), not a general SQL parser,
 * so it only has to cope with the exact positional-VALUES, no-column-list
 * shape this plugin's own exporter always writes, not arbitrary SQL dumps.
 * Chunked by byte offset (CHUNK_BYTES per tick) rather than row count, since
 * the caller only knows a file's size up front, not how many rows it holds.
 *
 * Reads each chunk via fopen()/fclose() rather than WP_Filesystem's
 * get_contents() (whole-string only — buffering an entire potentially
 * multi-GB import file in PHP memory defeats the point of chunking by byte
 * offset). Table names reaching a query here come from this plugin's own
 * fixed, hardcoded table list (ImportManager::SQL_FILES) or from manifest
 * data already validated by ImportManager (see the security-audit work
 * adding sanitizeSlugs()/table-name whitelisting there) before it ever
 * reaches this class — not re-validated a second time here, so %i isn't
 * applied at this layer specifically; suppressed file-wide instead. The same
 * scope covers DirectDatabaseQuery/SchemaChange/InterpolatedNotPrepared
 * (staging-table INSERT/UPSERT execution has no WP_Query equivalent), the
 * one slow_db_query_meta_key flag (a meta_key match is the only correct way
 * to detect/dedupe a specific meta row during UPSERT conflict resolution,
 * same reasoning WordPress core's own get_post_meta() internals rely on),
 * and the error_log() calls (genuine row-level import-failure logging a
 * data-restore tool needs to survive regardless of WP_DEBUG, so a real
 * corrupted-import symptom is diagnosable in production, not routine debug
 * chatter).
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.PHP.DevelopmentFunctions.error_log_error_log
class SqlImporter
{
    const CHUNK_BYTES = 524288; // 512 KB per tick

    // Row cap applied only to the direct_upsert (wp_options) path, independent of
    // CHUNK_BYTES. UrlReplacer::replace() -> Replace::recursive_unserialize_replace()
    // fully unserializes, recursively walks, and re-serializes every value — its cost
    // scales with a value's element count/nesting depth, not its raw byte size, so a
    // handful of compact-but-deeply-nested rows (e.g. a per-page settings map with many
    // keys) can still add up to real processing time well within the 512KB byte budget.
    // Options rows are typically far fewer in number than posts/postmeta, so a small
    // per-tick cap here trades a few extra AJAX round-trips for bounded worst-case time.
    const MAX_DIRECT_UPSERT_ROWS_PER_TICK = 25;

    // Companion to the row cap above, for the same reason MAX_OPTION_COMPLEXITY
    // exists on the export side (SqlExporter): a flat row count doesn't bound
    // aggregate cost when several large/deeply-nested rows land in the same tick
    // — confirmed live when 16+ Astra Sites/Astra Blocks cache rows (each ~2,000+
    // via Replace::estimateComplexity()) clustered together in one options.sql and
    // stalled a tick well past its time budget despite being under the 25-row cap.
    // Tracked as a running total across the tick; once accepting another row would
    // exceed this, that row is DEFERRED (not skipped/dropped) to the next tick by
    // rewinding the file handle to its start — except the tick's first row, which
    // is always accepted regardless of size so a single pathological row can never
    // stall forever. Name-agnostic: no theme/plugin ever needs to be known here.
    const MAX_DIRECT_UPSERT_COMPLEXITY_PER_TICK = 3000;

    // WordPress core's own table-prefix-embedded meta_key/option_name conventions —
    // see WP_User::_init_caps()/update_user_level_from_caps()/the back_compat_keys
    // constructor array, and WP_Roles::for_site() ($this->role_key), all confirmed
    // against WordPress core source. A curated list of confirmed core keys, not a
    // blanket "starts with the source prefix" rule — usermeta/options rows can
    // legitimately have unrelated values that happen to start with the same text as
    // a short prefix like "wp_", and this project's own history (OptionsWhitelist's
    // autoload-driven rewrite, which replaced an earlier guess-by-prefix approach)
    // already found that guessing broadly by prefix causes real false positives.
    private const PREFIXED_USERMETA_SUFFIXES = ['capabilities', 'user_level', 'user-settings', 'user-settings-time'];
    private const PREFIXED_OPTION_SUFFIXES   = ['user_roles'];

    private TableHelper    $helper;
    private UrlReplacer    $url_replacer;
    private ConflictResolver $conflict_resolver;
    private AuthorMapper   $author_mapper;

    // Lazily-built source_term_id => taxonomy lookup, scanned once from term_taxonomy.sql
    // (a sibling of whatever terms.sql is being processed) — see buildTermIdTaxonomyMap().
    private ?array $term_id_taxonomy_map = null;

    // Every term_taxonomy_id seen during that same pre-scan — fed to ConflictResolver via
    // setPackageTermTaxonomyIds() so it can allocate collision replacement ids that can't
    // clash with anything else the package still intends to insert. See ConflictResolver's
    // property docblock for why this matters.
    private array $package_term_taxonomy_ids = [];

    // Guards the one-time pre-scan of posts.sql itself (mirrors $term_id_taxonomy_map's
    // null-guard above, but scans the same file about to be streamed rather than a
    // sibling) — see buildPackagePostMaps(). Populated once, before the first posts.sql
    // row of the job is resolved, and fed to ConflictResolver via setPackagePostIds()/
    // setPackagePostSlugs() so it can tell a genuine slug/ID conflict apart from a page
    // duplicated-then-renamed in the same package (see ConflictResolver's class docblock).
    private bool $package_posts_scanned = false;

    /** Set by processStatement() when the row it just saw couldn't be read and was skipped. */
    private bool $row_unparsed = false;

    /**
     * Set by ensureTempTable() when a Full Restore couldn't build a staging
     * table from the package's own CREATE TABLE (the database refused it) and
     * fell back to this site's layout. Holds the database's message; ''
     * otherwise. Returned by importFile() as 'schema_fallback'.
     */
    private string $schema_fallback = '';

    public function __construct(
        UrlReplacer $url_replacer,
        ConflictResolver $conflict_resolver,
        AuthorMapper $author_mapper
    ) {
        \DeployGuard\Sql\SqlMode::ensureBackslashEscapes();
        $this->helper            = new TableHelper();
        $this->url_replacer      = $url_replacer;
        $this->conflict_resolver = $conflict_resolver;
        $this->author_mapper     = $author_mapper;
    }

    /**
     * Returns the source_id → dest_id mapping accumulated by the ConflictResolver
     * during this instance's lifetime. ImportManager uses this to remap postmeta.
     *
     * @return array<int,int>
     */
    public function getIdRemap(): array
    {
        return $this->conflict_resolver->getIdRemap();
    }

    public function getNewPosts(): array
    {
        return $this->conflict_resolver->getNewPosts();
    }

    /** @return array<string,array<int,array>> [taxonomy => [source_term_id => diagnostic]], accumulated this instance's lifetime. */
    public function getNewTerms(): array
    {
        return $this->conflict_resolver->getNewTerms();
    }

    /** @return array<string,array<int,int>> [taxonomy => [source_term_id => dest_term_id]], accumulated this instance's lifetime. */
    public function getTermRemap(): array
    {
        return $this->conflict_resolver->getTermRemap();
    }

    /** @return array<string,array<string,int>> [taxonomy => [slug => dest_term_id]], accumulated this instance's lifetime. */
    public function getTermSlugMap(): array
    {
        return $this->conflict_resolver->getTermSlugMap();
    }

    /** @return array<int,int> source_term_taxonomy_id => dest_term_taxonomy_id, accumulated this instance's lifetime. */
    public function getTermTaxonomyRemap(): array
    {
        return $this->conflict_resolver->getTermTaxonomyRemap();
    }

    /**
     * Import a SQL file into a temp-prefixed table (or directly for options).
     *
     * @param string $sql_file_path   Absolute path to the extracted .sql file.
     * @param string $target_table    Base table name without prefix (e.g. 'posts').
     * @param int    $byte_offset     Byte offset to resume from.
     * @param bool   $full_restore    When true: apply URL replacement but skip conflict/author resolution.
     * @param bool   $direct_upsert  When true: bypass temp table and UPSERT directly into the live table.
     *                                Use this for wp_options — swapping the whole table would destroy all other options.
     * @param string $source_prefix  The table prefix baked into this file's own INSERT/CREATE
     *                                TABLE statements (manifest.source.db_prefix — the SOURCE
     *                                site's $wpdb->prefix at export time). Every exported .sql
     *                                file's table names use this prefix, not the destination's —
     *                                when it differs from $wpdb->prefix here, every row would
     *                                otherwise silently fail to match (see remapTablePrefix()).
     *                                '' (default) is treated as "same as destination", i.e. a
     *                                no-op remap — today's behavior for any caller that omits it.
     * @return array ['bytes_read' => int, 'rows' => int, 'done' => bool, 'error'? => string]
     */
    public function importFile(string $sql_file_path, string $target_table, int $byte_offset = 0, bool $full_restore = false, bool $direct_upsert = false, string $source_prefix = ''): array
    {
        global $wpdb;

        if (!file_exists($sql_file_path)) {
            return ['error' => "SQL file not found: $sql_file_path", 'done' => true];
        }

        $handle = fopen($sql_file_path, 'r');
        if (!$handle) {
            return ['error' => "Cannot open SQL file: $sql_file_path", 'done' => true];
        }

        // Suppress wpdb error output — any DB error (e.g. table doesn't exist) must not
        // inject HTML into our JSON response. Also clear accumulated query log to free memory.
        $prev_suppress = $wpdb->suppress_errors(true);
        $wpdb->queries = [];

        $prefix     = $wpdb->prefix;
        $live_table = $prefix . $target_table;
        $tmp_table  = $prefix . TableSwapper::TMP_PREFIX . $target_table;

        if (!$direct_upsert) {
            // When starting from the beginning (byte_offset=0), always drop and recreate
            // the tmp table so stale data from a previous failed import never blocks new rows.
            // On continuation ticks (byte_offset>0) just ensure the table exists.
            $this->schema_fallback = '';
            if (!$this->ensureTempTable($target_table, $tmp_table, $byte_offset === 0, $sql_file_path, $full_restore)) {
                fclose($handle);
                $wpdb->suppress_errors($prev_suppress);
                return [
                    'error' => "Could not create the staging table for \"{$target_table}\" ({$wpdb->last_error})",
                    'done'  => true,
                ];
            }
        }

        if ($byte_offset > 0) {
            fseek($handle, $byte_offset);
        }

        // wp_terms rows have no taxonomy column of their own — a term's taxonomy lives on
        // its term_taxonomy row instead. Scan that sibling file once (read-only, no DB
        // writes) so 'terms' rows below can be resolved with taxonomy-scoped slug matching.
        if ($target_table === 'terms' && $this->term_id_taxonomy_map === null) {
            $this->term_id_taxonomy_map = $this->buildTermIdTaxonomyMap(
                dirname($sql_file_path) . '/term_taxonomy.sql',
                $source_prefix
            );
            $this->conflict_resolver->setPackageTermIds(array_keys($this->term_id_taxonomy_map));
            $this->conflict_resolver->setPackageTermTaxonomyIds($this->package_term_taxonomy_ids);
        }

        // Read-only pre-scan of posts.sql itself (not a sibling file — see
        // buildPackagePostMaps()), before any posts row of this job is resolved, so
        // ConflictResolver has whole-package knowledge for the slug-vs-ID disambiguation
        // described in its class docblock. Uses its own file handle; doesn't disturb
        // $handle's byte-offset position in the real streaming pass below.
        if ($target_table === 'posts' && !$this->package_posts_scanned) {
            [$package_post_ids, $package_post_slugs] = $this->buildPackagePostMaps($sql_file_path, $source_prefix);
            $this->conflict_resolver->setPackagePostIds($package_post_ids);
            $this->conflict_resolver->setPackagePostSlugs($package_post_slugs);
            $this->package_posts_scanned = true;
        }

        $buffer                   = '';
        $rows                     = 0;
        $skipped                  = 0;
        $failed                   = 0;
        $last_error               = '';
        $bytes_read               = 0;
        $direct_upsert_rows       = 0;
        $direct_upsert_complexity = 0;
        $row_start_bytes_read     = 0;

        while (!feof($handle) && $bytes_read < self::CHUNK_BYTES) {
            if ($direct_upsert && $direct_upsert_rows >= self::MAX_DIRECT_UPSERT_ROWS_PER_TICK) {
                break;
            }

            if ($buffer === '') {
                $row_start_bytes_read = $bytes_read;
            }

            $line        = fgets($handle);
            $bytes_read += strlen($line);
            $line        = rtrim($line);

            if (empty($line) || strncmp($line, '--', 2) === 0 || strncmp($line, '/*', 2) === 0) {
                continue;
            }

            if (strncasecmp($line, 'CREATE TABLE', 12) === 0 || strncasecmp($line, 'SET FOREIGN', 11) === 0) {
                // Consume the rest of a multi-line CREATE block, COUNTING its
                // bytes. They weren't counted before (2026-11-14), so new_offset
                // fell short of the file size by the CREATE block's length:
                // 'done' came back false, and the next tick seeked back into
                // the end of the file, reading a partial line as an
                // "unrecognised statement" and inserting the last rows again
                // ("Duplicate entry") — false warnings on every Full Restore.
                // A one-line CREATE (already ending in ';') has nothing more
                // to consume; looping then would swallow the next INSERT.
                if (strncasecmp($line, 'CREATE TABLE', 12) === 0 && substr($line, -1) !== ';') {
                    while (!feof($handle)) {
                        $create_line = fgets($handle);
                        if ($create_line === false) {
                            break;
                        }
                        $bytes_read += strlen($create_line);
                        if (substr(rtrim($create_line), -1) === ';') {
                            break;
                        }
                    }
                }
                continue;
            }

            $buffer .= $line;

            if (substr($buffer, -1) === ';') {
                // Rewrite the SOURCE-prefixed table name this line actually carries (e.g.
                // `wpsoul_options`) to the DESTINATION's prefix (`$live_table`'s prefix)
                // before any matching below — see remapTablePrefix()'s docblock. A no-op
                // when the prefixes are already the same.
                $buffer = $this->remapTablePrefix($buffer, $source_prefix, $prefix);
                if ($direct_upsert) {
                    // Defer this row to the next tick if accepting it would blow the
                    // tick's complexity budget — but never defer the tick's first row,
                    // so one pathological row can't stall forever (see class docblock).
                    $row_complexity = Replace::estimateComplexity($buffer);
                    if ($direct_upsert_rows > 0
                        && ($direct_upsert_complexity + $row_complexity) > self::MAX_DIRECT_UPSERT_COMPLEXITY_PER_TICK
                    ) {
                        $bytes_read = $row_start_bytes_read;
                        fseek($handle, $byte_offset + $bytes_read);
                        break;
                    }
                    $direct_upsert_complexity += $row_complexity;
                    $direct_upsert_rows++;
                    $row = $this->parseAndReplaceRow($buffer, $live_table);
                    if ($row !== null) {
                        $stmt = $this->buildUpsert($live_table, $row);
                        if (false !== $wpdb->query($stmt)) {
                            $rows++;
                        } else {
                            $failed++;
                            $last_error = $wpdb->last_error;
                            error_log('[DEPLOYGUARD] UPSERT error: ' . $last_error . ' | stmt: ' . substr($stmt, 0, 200));
                        }
                    } else {
                        $skipped++;
                    }
                } else {
                    $stmt = $this->processStatement($buffer, $live_table, $tmp_table, $full_restore, $source_prefix, $prefix);
                    if ($stmt === null && $this->row_unparsed) {
                        $skipped++;
                    }
                    if ($stmt) {
                        if (false !== $wpdb->query($stmt)) {
                            $rows++;
                            // Feeds a resolved slug/ID collision's real auto-assigned ID back
                            // into $id_remap — a no-op whenever nothing is actually pending
                            // (every ordinary row), so safe to call unconditionally here.
                            // Scoped to 'posts' since that's the only table whose rows can
                            // have had their ID nulled by ConflictResolver this way — terms/
                            // term_taxonomy collisions are resolved synchronously instead
                            // (see ConflictResolver::allocateFreeTermId()/
                            // allocateFreeTermTaxonomyId()), no capture needed.
                            if ($target_table === 'posts') {
                                $this->conflict_resolver->captureAssignedId((int) $wpdb->insert_id);
                            }
                        } else {
                            // Counted and returned, not only logged: before, a
                            // row that failed to stage simply vanished and the
                            // import still reported success.
                            $failed++;
                            $last_error = $wpdb->last_error;
                            error_log('[DEPLOYGUARD] SQL import error: ' . $wpdb->last_error . ' | stmt: ' . substr($stmt, 0, 200));
                            // A failed posts INSERT for a row overwriteBySlug() nulled the ID
                            // for must not leave pending_insert_id_source dangling — see
                            // abandonPendingCapture()'s docblock for why that would silently
                            // corrupt a later, unrelated row's id_remap entry.
                            if ($target_table === 'posts') {
                                $this->conflict_resolver->abandonPendingCapture();
                            }
                        }
                    }
                }
                $buffer = '';
            }
        }

        $file_size  = filesize($sql_file_path);
        $new_offset = $byte_offset + $bytes_read;
        $done       = $new_offset >= $file_size;

        fclose($handle);
        $wpdb->suppress_errors($prev_suppress);

        $result = [
            'bytes_read'    => $bytes_read,
            'new_offset'    => $new_offset,
            'rows'          => $rows,
            'done'          => $done,
        ];
        // Rows that couldn't be read (skipped) or couldn't be written
        // (failed), in either mode — ImportManager::recordRowProblems() adds
        // them up across ticks and reports them on the finished screen.
        if ($skipped > 0) {
            $result['rows_skipped'] = $skipped;
        }
        if ($failed > 0) {
            $result['rows_failed'] = $failed;
            $result['row_error']   = $last_error;
        }
        // Full Restore only: the package's table layout was refused, so this
        // site's layout was used instead (see ensureTempTable()).
        if ($this->schema_fallback !== '') {
            $result['schema_fallback'] = $this->schema_fallback;
        }
        return $result;
    }

    /**
     * One-time, read-only scan of term_taxonomy.sql to build a source_term_id => taxonomy
     * lookup — wp_terms rows have no taxonomy column of their own, so this is needed to
     * resolve them with taxonomy-scoped slug matching (see processStatement()). No DB writes,
     * no conflict resolution; term_taxonomy.sql is still processed normally, in full, later.
     *
     * @return array<int,string>
     */
    private function buildTermIdTaxonomyMap(string $term_taxonomy_sql_path, string $source_prefix = ''): array
    {
        $map = [];
        if (!file_exists($term_taxonomy_sql_path)) {
            return $map;
        }

        $handle = fopen($term_taxonomy_sql_path, 'r');
        if (!$handle) {
            return $map;
        }

        global $wpdb;
        $table   = $wpdb->prefix . 'term_taxonomy';
        $pattern = '/^INSERT INTO\s+`' . preg_quote($table, '/') . '`\s+VALUES\s*\((.+)\);$/si';
        $buffer  = '';

        while (!feof($handle)) {
            $line = rtrim(fgets($handle));
            if ($line === '' || strncmp($line, '--', 2) === 0 || strncmp($line, '/*', 2) === 0) {
                continue;
            }
            $buffer .= $line;
            if (substr($buffer, -1) === ';') {
                $buffer = $this->remapTablePrefix($buffer, $source_prefix, $wpdb->prefix);
                if (preg_match($pattern, $buffer, $m)) {
                    $row = $this->parseValues($m[1], $table);
                    if ($row !== null && isset($row['term_id'], $row['taxonomy'])) {
                        $map[(int) $row['term_id']] = (string) $row['taxonomy'];
                    }
                    // Same scan also gives us every term_taxonomy_id the package will try
                    // to insert — ConflictResolver needs this to allocate genuinely free
                    // replacement ids for collisions (see setPackageTermTaxonomyIds()).
                    if ($row !== null && isset($row['term_taxonomy_id'])) {
                        $this->package_term_taxonomy_ids[] = (int) $row['term_taxonomy_id'];
                    }
                }
                $buffer = '';
            }
        }

        fclose($handle);
        return $map;
    }

    /**
     * One-time, read-only scan of posts.sql itself (not a sibling file) to build
     * whole-package knowledge ConflictResolver needs before it can safely resolve the
     * first row: every source post ID the package contains, and every source post's
     * slug keyed by post_type. No DB writes, no conflict resolution — posts.sql is
     * still processed normally, in full, afterward via the real streaming pass. Uses
     * its own file handle so it never disturbs the byte-offset position of $handle in
     * importFile()'s caller.
     *
     * @return array{0: int[], 1: array<string,array<string,int>>} [package_post_ids, package_post_slugs]
     */
    private function buildPackagePostMaps(string $posts_sql_path, string $source_prefix = ''): array
    {
        $ids   = [];
        $slugs = [];
        if (!file_exists($posts_sql_path)) {
            return [$ids, $slugs];
        }

        $handle = fopen($posts_sql_path, 'r');
        if (!$handle) {
            return [$ids, $slugs];
        }

        global $wpdb;
        $table   = $wpdb->prefix . 'posts';
        $pattern = '/^INSERT INTO\s+`' . preg_quote($table, '/') . '`\s+VALUES\s*\((.+)\);$/si';
        $buffer  = '';

        while (!feof($handle)) {
            $line = rtrim(fgets($handle));
            if ($line === '' || strncmp($line, '--', 2) === 0 || strncmp($line, '/*', 2) === 0) {
                continue;
            }
            $buffer .= $line;
            if (substr($buffer, -1) === ';') {
                $buffer = $this->remapTablePrefix($buffer, $source_prefix, $wpdb->prefix);
                if (preg_match($pattern, $buffer, $m)) {
                    $row = $this->parseValues($m[1], $table);
                    if ($row !== null && isset($row['ID'])) {
                        $ids[] = (int) $row['ID'];
                        $post_type = (string) ($row['post_type'] ?? 'post');
                        $slug      = (string) ($row['post_name'] ?? '');
                        if ($slug !== '') {
                            // Last one wins on a genuine duplicate slug within the package
                            // itself (rare edge case, not the scenario this map exists for)
                            // — same accepted-limitation spirit as elsewhere in this class.
                            $slugs[$post_type][$slug] = (int) $row['ID'];
                        }
                    }
                }
                $buffer = '';
            }
        }

        fclose($handle);
        return [$ids, $slugs];
    }

    /**
     * Rewrites every backtick-quoted `{source_prefix}whatever` identifier in $stmt to
     * `{dest_prefix}whatever` — mirrors the standalone installer's proven
     * DeployGuard\Installer\Sql\SqlEscaping::remapPrefix(), needed for the exact same
     * reason: an exported .sql file's INSERT/CREATE TABLE statements always carry the
     * SOURCE site's own table prefix baked in (SqlExporter always writes using the
     * source's own $wpdb), which only happens to already equal the destination's prefix
     * when both sites use the same one — this project's own mytest/improv NAS test pair
     * (both 'wp_') masked this for a long time. A real cross-prefix source (confirmed
     * live: 'wpsoul_' -> 'wp_') meant every INSERT line failed processStatement()'s /
     * parseAndReplaceRow()'s regex match, silently skipping every single row with no
     * error — this remap runs first so those methods' existing matching logic, built
     * from the destination's prefix, keeps working unchanged.
     */
    private function remapTablePrefix(string $stmt, string $source_prefix, string $dest_prefix): string
    {
        if ($source_prefix === $dest_prefix || $source_prefix === '') {
            return $stmt;
        }
        return preg_replace('/`' . preg_quote($source_prefix, '/') . '([^`]+)`/', '`' . $dest_prefix . '$1`', $stmt);
    }

    /**
     * If $key is exactly {$source_prefix}{one of $suffixes}, returns the same suffix
     * re-prefixed with $dest_prefix instead. Otherwise returns $key unchanged. See
     * PREFIXED_USERMETA_SUFFIXES/PREFIXED_OPTION_SUFFIXES's docblock for why this is
     * an exact-match curated list rather than a generic strip-prefix rewrite.
     */
    private function remapPrefixedKey(string $key, string $source_prefix, string $dest_prefix, array $suffixes): string
    {
        foreach ($suffixes as $suffix) {
            if ($key === $source_prefix . $suffix) {
                return $dest_prefix . $suffix;
            }
        }
        return $key;
    }

    /**
     * Process an INSERT statement: rewrite table name to temp, apply URL replacement,
     * author mapping, and conflict resolution.
     *
     * Returns the modified SQL statement, or null to skip.
     */
    private function processStatement(string $stmt, string $source_table, string $tmp_table, bool $full_restore = false, string $source_prefix = '', string $dest_prefix = ''): ?string
    {
        $this->row_unparsed = false;

        // Only handle INSERT INTO `source_table` statements. The exporter
        // writes nothing else that reaches here (comments and CREATE TABLE are
        // skipped by importFile()), so a statement that doesn't match is
        // unreadable data, counted rather than silently dropped.
        $pattern = '/^INSERT INTO\s+`' . preg_quote($source_table, '/') . '`\s+VALUES\s*\((.+)\);$/si';

        if (!preg_match($pattern, $stmt, $m)) {
            $this->row_unparsed = true;
            error_log('[DEPLOYGUARD] unrecognised statement for ' . $source_table . ' — skipped. stmt: ' . substr($stmt, 0, 200));
            return null;
        }

        // Parse the VALUES clause into a row array. Fails mainly when the
        // source table has a different number of columns than this site's
        // (e.g. a plugin version that added a column). Full Restore checks
        // against the staging table the row goes into: it has the package's
        // own layout (ensureTempTable()), which can differ from the live one.
        $row = $this->parseValues($m[1], $full_restore ? $tmp_table : $source_table);

        if (null === $row) {
            if (!$full_restore) {
                // Selective: never insert it raw. A raw row keeps its source
                // ID and skips conflict resolution, so the merge's REPLACE
                // would overwrite whichever unrelated live post/term shares
                // that ID (audit M1). Skipped and reported instead.
                $this->row_unparsed = true;
                error_log('[DEPLOYGUARD] parseValues() could not parse a row for ' . $source_table . ' — skipped (not inserted raw: it would bypass conflict resolution). stmt: ' . substr($stmt, 0, 200));
                return null;
            }
            // Full restore keeps every source ID anyway and replaces the whole
            // table, so the row goes in with just the table renamed. If its
            // column count really differs, that INSERT fails and is counted.
            error_log('[DEPLOYGUARD] parseValues() could not parse a row for ' . $source_table . ' — inserted unchanged (full restore). stmt: ' . substr($stmt, 0, 200));
            return str_replace(
                'INSERT INTO `' . $source_table . '`',
                'INSERT INTO `' . $tmp_table . '`',
                $stmt
            );
        }

        // Apply URL replacement (always — handles staging→live URL differences)
        $row = $this->url_replacer->replaceRow($row);

        // Rewrite table-prefix-embedded meta_key/option_name values (see the class
        // constants' docblock) — applies regardless of full_restore, unlike the
        // conflict-resolution block below, since this is correctness for ANY
        // cross-prefix import, not a collision-handling concern.
        if ($source_prefix !== $dest_prefix && $source_prefix !== '') {
            if (substr($source_table, -8) === 'usermeta' && isset($row['meta_key'])) {
                $row['meta_key'] = $this->remapPrefixedKey((string) $row['meta_key'], $source_prefix, $dest_prefix, self::PREFIXED_USERMETA_SUFFIXES);
            } elseif (substr($source_table, -7) === 'options' && isset($row['option_name'])) {
                $row['option_name'] = $this->remapPrefixedKey((string) $row['option_name'], $source_prefix, $dest_prefix, self::PREFIXED_OPTION_SUFFIXES);
            }
        }

        // For full restore, preserve original IDs and authors as-is
        if (!$full_restore) {
            if (substr($source_table, -5) === 'posts') {
                $row = $this->author_mapper->mapRow($row);
                $row = $this->conflict_resolver->resolve($row);
                if (null === $row) {
                    return null; // skip this row
                }
            } elseif (substr($source_table, -13) === 'term_taxonomy') {
                // sql/term_taxonomy.sql covers every taxonomy referenced by the exported
                // content (nav_menu, categories, tags, Divi Library's scope/layout_type/
                // module_width, etc. — see ExportManager::tickSqlTerms()). The row's own
                // `taxonomy` column drives resolution.
                $row = $this->conflict_resolver->resolveTermTaxonomy($row);
            } elseif (substr($source_table, -5) === 'terms') {
                // wp_terms has no taxonomy column — look it up via the pre-scanned
                // term_taxonomy.sql map (see importFile()). Falls back to a collision-only
                // check if this term_id has no matching term_taxonomy row in the package.
                $taxonomy = $this->term_id_taxonomy_map[(int) ($row['term_id'] ?? 0)] ?? null;
                $row = $taxonomy !== null
                    ? $this->conflict_resolver->resolveTerm($row, $taxonomy)
                    : $this->conflict_resolver->resolveTermUnknownTaxonomy($row);
            }
            // term_relationships rows are left as-is here — they can carry a mix of
            // nav_menu membership rows and unrelated taxonomy assignments (Polylang
            // language/translation, categories, tags) for whatever posts were exported.
            // ImportManager::remapTmpTermRelationships() fixes up object_id/term_taxonomy_id
            // afterward, once the full accumulated remap maps are known (see its docblock).
        }

        // Rebuild INSERT statement
        return $this->buildInsert($tmp_table, $row);
    }

    /**
     * Very basic VALUES parser — splits on ', ' being careful about quoted strings.
     * Returns associative row using column names from the table, or null on failure.
     */
    private function parseValues(string $values_clause, string $table): ?array
    {
        global $wpdb;

        $columns = $this->helper->getColumns($table);
        if (empty($columns)) {
            return null;
        }

        $tokens = self::splitValues($values_clause);

        if (count($tokens) !== count($columns)) {
            return null;
        }

        return array_combine($columns, $tokens);
    }

    /**
     * Splits an INSERT's VALUES(...) contents into its values, un-escaping
     * quoted strings; an unquoted NULL becomes null. Shared by parseValues()
     * and SettingsRiskScanner, so a package's rows are read exactly as an
     * import reads them.
     *
     * @return array<int, string|null>
     */
    public static function splitValues(string $values_clause): array
    {
        $tokens = [];
        $len    = strlen($values_clause);
        $i      = 0;
        $token  = '';
        $in_str = false;
        $quote  = '';
        // Whether the current token was quoted: only an unquoted NULL is SQL NULL,
        // a quoted 'NULL' is the four-letter string.
        $quoted = false;

        while ($i < $len) {
            $c = $values_clause[$i];

            if (!$in_str && ($c === '"' || $c === "'")) {
                $in_str = true;
                $quoted = true;
                $quote  = $c;
                $i++;
                continue;
            }

            if ($in_str) {
                if ($c === '\\' && $i + 1 < $len) {
                    switch ($values_clause[$i + 1]) {
                        case 'n':  $token .= "\n";    break;
                        case 'r':  $token .= "\r";    break;
                        case 't':  $token .= "\t";    break;
                        case '0':  $token .= "\0";    break;
                        case 'Z':  $token .= "\x1a";  break;
                        default:   $token .= $values_clause[$i + 1]; break;
                    }
                    $i += 2;
                    continue;
                }
                if ($c === $quote) {
                    $in_str = false;
                    $i++;
                    continue;
                }
                $token .= $c;
                $i++;
                continue;
            }

            if ($c === ',' && !$in_str) {
                $tokens[] = (!$quoted && ltrim($token) === 'NULL') ? null : $token;
                $token    = '';
                $quoted   = false;
                $i++;
                continue;
            }

            // Skip whitespace between values — the `, ` separator leaves a space
            // outside any quoted string, which must not be prepended to the next token.
            if ($c === ' ' || $c === "\t") {
                $i++;
                continue;
            }

            $token .= $c;
            $i++;
        }
        $tokens[] = (!$quoted && trim($token) === 'NULL') ? null : $token;

        return $tokens;
    }

    /**
     * Parse an INSERT statement and apply URL replacement, returning the row array.
     * Used in $direct_upsert mode — we need the row to build an ON DUPLICATE KEY UPDATE statement.
     */
    private function parseAndReplaceRow(string $stmt, string $source_table): ?array
    {
        $pattern = '/^INSERT INTO\s+`' . preg_quote($source_table, '/') . '`\s+VALUES\s*\((.+)\);$/si';
        if (!preg_match($pattern, $stmt, $m)) {
            return null;
        }
        $row = $this->parseValues($m[1], $source_table);
        if ($row === null) {
            return null;
        }
        return $this->url_replacer->replaceRow($row);
    }

    /**
     * Build an INSERT ... ON DUPLICATE KEY UPDATE statement using named columns.
     *
     * option_id is excluded from the INSERT so MySQL resolves conflicts via the
     * UNIQUE key on option_name rather than the auto-increment PK. Source and
     * destination option_ids routinely diverge; matching on PK would silently
     * overwrite the wrong option row on the destination.
     */
    private function buildUpsert(string $table, array $row): string
    {
        global $wpdb;

        unset($row['option_id']);

        $cols   = array_keys($row);
        $values = [];
        foreach ($row as $col => $value) {
            // wp_options.option_value is NOT NULL — a source row with a genuinely NULL
            // value (confirmed live on a legacy 'post_by_email_address1' row) would
            // otherwise fail the UPSERT outright rather than just importing as empty.
            if ($value === null && $col === 'option_value') {
                $values[] = '""';
                continue;
            }
            $values[] = is_null($value) ? 'NULL' : ('"' . $wpdb->remove_placeholder_escape($wpdb->_escape($value)) . '"');
        }
        $col_list = implode(', ', array_map(function (string $c): string { return "`{$c}`"; }, $cols));
        $val_list = implode(', ', $values);

        $updates = [];
        foreach ($cols as $col) {
            $updates[] = "`{$col}` = VALUES(`{$col}`)";
        }

        return "INSERT INTO `{$table}` ({$col_list}) VALUES({$val_list}) ON DUPLICATE KEY UPDATE " . implode(', ', $updates) . ";";
    }

    private function buildInsert(string $table, array $row): string
    {
        global $wpdb;
        $values = [];
        foreach ($row as $value) {
            $values[] = is_null($value) ? 'NULL' : ('"' . $wpdb->remove_placeholder_escape($wpdb->_escape($value)) . '"');
        }
        return "INSERT INTO `{$table}` VALUES(" . implode(', ', $values) . ");";
    }

    /**
     * Returns whether the tmp table actually ends up existing and ready —
     * previously void, so a failed CREATE (return value ignored) silently
     * left importFile() streaming INSERT statements at a table that was
     * never created, reporting a normal-looking `done => true, rows => 0`
     * with no error anywhere. A destination missing the source table
     * entirely (no live table to clone the structure from) is reported the
     * same way as a failed CREATE, since either way there is nowhere for
     * this table's rows to land.
     */
    /**
     * @param string $sql_file_path Absolute path to this table's own exported .sql
     *                               file — only needed for the fallback below (a table
     *                               that doesn't exist on the destination at all yet,
     *                               e.g. a Full Backup restoring a plugin's table onto
     *                               a site that doesn't have that plugin installed).
     *                               The fallback's captured CREATE TABLE statement is
     *                               self-describing (its own table identifier is read
     *                               straight back off the statement, see
     *                               readCreateFromSqlFile()'s caller below), so unlike
     *                               most of this class's other methods, no separate
     *                               source-prefix parameter is needed here at all.
     * @param bool   $package_schema Full Restore: build the staging table from the
     *                               package's own CREATE TABLE first, so the swap puts
     *                               back the backed-up table layout too (2026-11-14 —
     *                               before, it copied THIS site's layout, and a column
     *                               added here since the backup made every row
     *                               "unreadable"). Same result as the standalone
     *                               installer, which drops and re-creates each table
     *                               from the package. Falls back to this site's layout
     *                               when the package has no CREATE TABLE for the table,
     *                               or the database refuses it (e.g. a MySQL 8-only
     *                               collation on MariaDB) — the latter is reported via
     *                               $schema_fallback. Selective imports never pass
     *                               this: they merge into live tables, so a layout
     *                               difference there is a real problem to report.
     */
    private function ensureTempTable(string $source_table, string $tmp_table, bool $fresh = false, string $sql_file_path = '', bool $package_schema = false): bool
    {
        global $wpdb;

        if ($fresh) {
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp_table)}");
        } elseif ($this->helper->tableExists($tmp_table)) {
            return true; // continuation tick — keep existing data
        }

        if ($package_schema && $sql_file_path !== '') {
            $package_create = $this->readCreateFromSqlFile($sql_file_path);
            if ($package_create !== '' && preg_match('/CREATE TABLE\s+`([^`]+)`/i', $package_create, $pm)) {
                $create_tmp = $this->helper->stripForeignKeyConstraints(str_replace(
                    $this->helper->backquote($pm[1]),
                    $this->helper->backquote($tmp_table),
                    $package_create
                ));
                if ($wpdb->query($create_tmp) !== false) {
                    return true;
                }
                $this->schema_fallback = (string) $wpdb->last_error;
                $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp_table)}");
            }
        }

        $live_table = $wpdb->prefix . $source_table;
        $create     = $this->helper->getCreateStatement($live_table);
        $create_source_name = $this->helper->backquote($live_table);

        // Destination has no live copy of this table to clone a schema from at
        // all — not necessarily an error: a Full Backup can legitimately carry
        // a table belonging to a plugin that isn't installed on this
        // destination yet (confirmed live: "Table 'x.wp_duplicator_packages'
        // doesn't exist" when Duplicator isn't active here). SqlExporter
        // already writes this exact table's own SHOW CREATE TABLE statement
        // at the top of its .sql file (exportTableChunk(), offset 0) — read
        // it back from there instead of giving up, so a brand-new table can
        // still be created from the package's own captured schema. Only
        // attempted when the live table is GENUINELY absent (not some other
        // SHOW CREATE TABLE failure) so an existing table's real schema
        // (collation, engine, any manual column changes) always wins when
        // there's one to clone at all.
        if (!$create && $sql_file_path !== '' && !$this->helper->tableExists($live_table)) {
            $create             = $this->readCreateFromSqlFile($sql_file_path);
            $create_source_name = null; // resolved per-statement below — the source's own prefix may differ from a guess
            if ($create !== '') {
                // The captured statement names the SOURCE-prefixed table
                // (e.g. `wp_sbi_feeds` under the source's own prefix, which
                // may differ from this destination's $wpdb->prefix) — find
                // and replace whatever backquoted identifier immediately
                // follows CREATE TABLE, rather than assuming a specific name,
                // since the source prefix is only a best-effort guess here.
                if (preg_match('/CREATE TABLE\s+`([^`]+)`/i', $create, $m)) {
                    $create_source_name = $this->helper->backquote($m[1]);
                } else {
                    $create = ''; // unrecognized shape — don't attempt a blind replace
                }
            }
        }

        if (!$create) {
            return false;
        }
        // Strips FOREIGN KEY constraints before creating — see TableHelper::
        // stripForeignKeyConstraints()'s own docblock: a cloned named FK
        // constraint collides schema-wide with the still-live original
        // (confirmed against WooCommerce's wp_wc_download_log), which
        // silently failed this CREATE with no error checked below it.
        $create_tmp = $this->helper->stripForeignKeyConstraints(str_replace(
            $create_source_name,
            $this->helper->backquote($tmp_table),
            $create
        ));
        return $wpdb->query($create_tmp) !== false;
    }

    /**
     * Reads back the CREATE TABLE statement SqlExporter::exportTableChunk()
     * writes at the very start of every full-backup table .sql file (as
     * "/* TABLE: x *\/\nCREATE TABLE ...;\n\n") — the schema fallback
     * ensureTempTable() needs when the destination has no live copy of this
     * table to clone from at all. Bounded to the file's first ~64KB / 300
     * lines so a malformed or unexpectedly huge file can't be read in full;
     * any real CREATE TABLE statement is a tiny fraction of that. Returns ''
     * (not an error — this is the expected, common case) for anything that
     * doesn't start with a CREATE TABLE block, including every selective-
     * export file and any full-backup file exported before this capture
     * existed, both of which never carry one at all.
     */
    private function readCreateFromSqlFile(string $sql_file_path): string
    {
        $handle = @fopen($sql_file_path, 'r');
        if (!$handle) {
            return '';
        }

        $create      = '';
        $found_start = false;
        $lines_read  = 0;
        $bytes_read  = 0;

        while (!feof($handle) && $lines_read < 300 && $bytes_read < 65536) {
            $line = fgets($handle);
            if ($line === false) {
                break;
            }
            $lines_read++;
            $bytes_read += strlen($line);
            $trimmed = rtrim($line);

            if (!$found_start) {
                if ($trimmed === '' || strncmp($trimmed, '/*', 2) === 0) {
                    continue; // blank line or the "/* TABLE: x */" comment above it
                }
                if (strncasecmp($trimmed, 'CREATE TABLE', 12) !== 0) {
                    break; // first real line isn't a CREATE — nothing to capture here
                }
                $found_start = true;
            }

            $create .= $trimmed . "\n";
            if (substr($trimmed, -1) === ';') {
                break;
            }
        }
        fclose($handle);

        if (!$found_start) {
            return '';
        }
        return rtrim(rtrim($create), ';');
    }
}
