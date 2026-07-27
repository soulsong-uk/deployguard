<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

use DeployGuard\Sql\TableHelper;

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
 * applied at this layer specifically; suppressed file-wide instead.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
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

    private TableHelper    $helper;
    private UrlReplacer    $url_replacer;
    private ConflictResolver $conflict_resolver;
    private AuthorMapper   $author_mapper;

    // Lazily-built source_term_id => taxonomy lookup, scanned once from term_taxonomy.sql
    // (a sibling of whatever terms.sql is being processed) — see buildTermIdTaxonomyMap().
    private ?array $term_id_taxonomy_map = null;

    public function __construct(
        UrlReplacer $url_replacer,
        ConflictResolver $conflict_resolver,
        AuthorMapper $author_mapper
    ) {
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
     * @return array ['bytes_read' => int, 'rows' => int, 'done' => bool, 'error'? => string]
     */
    public function importFile(string $sql_file_path, string $target_table, int $byte_offset = 0, bool $full_restore = false, bool $direct_upsert = false): array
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
            $this->ensureTempTable($target_table, $tmp_table, $byte_offset === 0);
        }

        if ($byte_offset > 0) {
            fseek($handle, $byte_offset);
        }

        // wp_terms rows have no taxonomy column of their own — a term's taxonomy lives on
        // its term_taxonomy row instead. Scan that sibling file once (read-only, no DB
        // writes) so 'terms' rows below can be resolved with taxonomy-scoped slug matching.
        if ($target_table === 'terms' && $this->term_id_taxonomy_map === null) {
            $this->term_id_taxonomy_map = $this->buildTermIdTaxonomyMap(
                dirname($sql_file_path) . '/term_taxonomy.sql'
            );
        }

        $buffer             = '';
        $rows               = 0;
        $skipped            = 0;
        $failed             = 0;
        $last_error         = '';
        $bytes_read         = 0;
        $direct_upsert_rows = 0;

        while (!feof($handle) && $bytes_read < self::CHUNK_BYTES) {
            if ($direct_upsert && $direct_upsert_rows >= self::MAX_DIRECT_UPSERT_ROWS_PER_TICK) {
                break;
            }

            $line        = fgets($handle);
            $bytes_read += strlen($line);
            $line        = rtrim($line);

            if (empty($line) || strncmp($line, '--', 2) === 0 || strncmp($line, '/*', 2) === 0) {
                continue;
            }

            if (strncasecmp($line, 'CREATE TABLE', 12) === 0 || strncasecmp($line, 'SET FOREIGN', 11) === 0) {
                if (strncasecmp($line, 'CREATE TABLE', 12) === 0) {
                    while (!feof($handle) && substr(rtrim(fgets($handle)), -1) !== ';') {
                        // consume multi-line CREATE block
                    }
                }
                continue;
            }

            $buffer .= $line;

            if (substr($buffer, -1) === ';') {
                if ($direct_upsert) {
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
                    $stmt = $this->processStatement($buffer, $live_table, $tmp_table, $full_restore);
                    if ($stmt) {
                        if (false !== $wpdb->query($stmt)) {
                            $rows++;
                        } else {
                            error_log('[DEPLOYGUARD] SQL import error: ' . $wpdb->last_error . ' | stmt: ' . substr($stmt, 0, 200));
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
        if ($skipped > 0) {
            $result['upsert_skipped'] = $skipped;
        }
        if ($failed > 0) {
            $result['upsert_failed'] = $failed;
            $result['upsert_error']  = $last_error;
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
    private function buildTermIdTaxonomyMap(string $term_taxonomy_sql_path): array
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
                if (preg_match($pattern, $buffer, $m)) {
                    $row = $this->parseValues($m[1], $table);
                    if ($row !== null && isset($row['term_id'], $row['taxonomy'])) {
                        $map[(int) $row['term_id']] = (string) $row['taxonomy'];
                    }
                }
                $buffer = '';
            }
        }

        fclose($handle);
        return $map;
    }

    /**
     * Process an INSERT statement: rewrite table name to temp, apply URL replacement,
     * author mapping, and conflict resolution.
     *
     * Returns the modified SQL statement, or null to skip.
     */
    private function processStatement(string $stmt, string $source_table, string $tmp_table, bool $full_restore = false): ?string
    {
        // Only handle INSERT INTO `source_table` statements
        $pattern = '/^INSERT INTO\s+`' . preg_quote($source_table, '/') . '`\s+VALUES\s*\((.+)\);$/si';

        if (!preg_match($pattern, $stmt, $m)) {
            return null;
        }

        // Parse the VALUES clause into a row array
        // This is a simplified approach that handles most cases but may not handle
        // all edge cases (e.g. escaped quotes inside values). For production,
        // a proper SQL parser would be more robust.
        $row = $this->parseValues($m[1], $source_table);

        if (null === $row) {
            // Couldn't parse — use the stmt with just a table rename
            return str_replace(
                'INSERT INTO `' . $source_table . '`',
                'INSERT INTO `' . $tmp_table . '`',
                $stmt
            );
        }

        // Apply URL replacement (always — handles staging→live URL differences)
        $row = $this->url_replacer->replaceRow($row);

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

        // Tokenise the VALUES clause
        $tokens = [];
        $len    = strlen($values_clause);
        $i      = 0;
        $token  = '';
        $in_str = false;
        $quote  = '';

        while ($i < $len) {
            $c = $values_clause[$i];

            if (!$in_str && ($c === '"' || $c === "'")) {
                $in_str = true;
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
                $tokens[] = ltrim($token) === 'NULL' ? null : $token;
                $token    = '';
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
        $tokens[] = trim($token) === 'NULL' ? null : $token;

        if (count($tokens) !== count($columns)) {
            return null;
        }

        return array_combine($columns, $tokens);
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
        foreach ($row as $value) {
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

    private function ensureTempTable(string $source_table, string $tmp_table, bool $fresh = false): void
    {
        global $wpdb;

        if ($fresh) {
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp_table)}");
        } elseif ($this->helper->tableExists($tmp_table)) {
            return; // continuation tick — keep existing data
        }

        $create = $this->helper->getCreateStatement($wpdb->prefix . $source_table);
        if ($create) {
            $create_tmp = str_replace(
                $this->helper->backquote($wpdb->prefix . $source_table),
                $this->helper->backquote($tmp_table),
                $create
            );
            $wpdb->query($create_tmp);
        }
    }
}
