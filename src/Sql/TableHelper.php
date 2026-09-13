<?php

namespace DeployGuard\Sql;

defined('ABSPATH') || exit;

/**
 * Small shared SQL utilities used by both export (SqlExporter, ChunkedWriter)
 * and import (SqlImporter, TableSwapper): backtick-quoting, value escaping
 * for hand-built (not $wpdb->prepare()'d) INSERT statements, SHOW CREATE
 * TABLE, DESCRIBE column lists (cached per table per instance), and table
 * existence checks. Column lists are cached because SqlImporter's
 * parseValues() calls getColumns() once per row.
 *
 * SHOW CREATE TABLE / DESCRIBE / SHOW TABLES LIKE have no WP API equivalent
 * at all — this is exactly the shared low-level utility class other DB-
 * manipulation classes in this plugin (SqlExporter, SqlImporter, TableSwapper,
 * ChunkedWriter — see their own phpcs:disable docblocks) delegate to instead
 * of duplicating this logic. $table is always backquote()'d (which escapes
 * embedded backticks) before use, never raw-interpolated.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class TableHelper
{
    private array $column_cache = [];
    private array $primary_key_cache = [];

    public function backquote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * The table's real primary-key column(s), in index order (SHOW KEYS
     * already returns rows in Seq_in_index order — no extra sort needed) —
     * used by exportTableChunk() (arbitrary full-backup table dump) to build
     * a deterministic ORDER BY for its own offset-paginated SELECT, since a
     * plain SELECT * with no ORDER BY has no MySQL-guaranteed row order
     * across separate paginated queries. Empty array for a table with
     * genuinely no primary key (rare, but real — some third-party plugin log
     * tables have none) — callers must degrade to unordered pagination
     * rather than emit an invalid `ORDER BY` with no columns.
     *
     * @return string[]
     */
    public function getPrimaryKeyColumns(string $table): array
    {
        if (!isset($this->primary_key_cache[$table])) {
            global $wpdb;
            $rows = $wpdb->get_results(
                "SHOW KEYS FROM {$this->backquote($table)} WHERE Key_name = 'PRIMARY'",
                ARRAY_A
            );
            $cols = [];
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $cols[] = $row['Column_name'];
                }
            }
            $this->primary_key_cache[$table] = $cols;
        }
        return $this->primary_key_cache[$table];
    }

    /**
     * ' ORDER BY `col1`, `col2`' for $table's real primary key, or '' when
     * the table has none — see getPrimaryKeyColumns()'s own docblock.
     */
    public function orderByPrimaryKey(string $table): string
    {
        $cols = $this->getPrimaryKeyColumns($table);
        if (empty($cols)) {
            return '';
        }
        return ' ORDER BY ' . implode(', ', array_map([$this, 'backquote'], $cols));
    }

    public function escapeValue($value): string
    {
        global $wpdb;
        if (is_null($value)) {
            return 'NULL';
        }
        // remove_placeholder_escape() is required: _escape() replaces % with a hash
        // token so prepare() won't treat it as a format specifier, but we write the
        // result directly to a file (not back through prepare()), so we must undo it.
        return '"' . $wpdb->remove_placeholder_escape($wpdb->_escape($value)) . '"';
    }

    public function getCreateStatement(string $table): string
    {
        global $wpdb;
        $row = $wpdb->get_row("SHOW CREATE TABLE {$this->backquote($table)}", ARRAY_N);
        return $row ? $row[1] : '';
    }

    public function getColumns(string $table): array
    {
        if (!isset($this->column_cache[$table])) {
            global $wpdb;
            $this->column_cache[$table] = $wpdb->get_col("DESCRIBE {$this->backquote($table)}", 0) ?: [];
        }
        return $this->column_cache[$table];
    }

    public function tableExists(string $table): bool
    {
        global $wpdb;
        return $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
        ) === $table;
    }

    /**
     * Strips a source site's table prefix off a full table name, if present —
     * e.g. 'wp_posts' with prefix 'wp_' becomes 'posts'. Used when a package's
     * source $wpdb->prefix differs from this destination's own, so table names
     * read from the manifest/SQL files need re-prefixing before use here.
     * Returns $table unchanged if it doesn't start with $prefix. Also defined,
     * identically, as DeployGuard\Installer\Environment::stripPrefix() on the
     * standalone-installer side (no WordPress loaded there, separate
     * autoloader, can't reference this class) — keep both in sync.
     */
    public function stripPrefix(string $table, string $prefix): string
    {
        if ($prefix !== '' && strncmp($table, $prefix, strlen($prefix)) === 0) {
            return substr($table, strlen($prefix));
        }
        return $table;
    }

    /**
     * Strips every `CONSTRAINT `name`` FOREIGN KEY clause from a SHOW CREATE
     * TABLE statement, for use when cloning a table into a staging/backup
     * copy (TableSwapper's dgrd_bak_ or dgrd_tmp_ tables). Two
     * independent, real failure modes a cloned FK clause causes, neither
     * relevant to a staging/backup copy that's never subject to live
     * referential-integrity requirements: (1) InnoDB foreign key CONSTRAINT
     * names are unique per SCHEMA, not per table, so a verbatim clone
     * collides with the still-live original's constraint of the same name
     * (confirmed against WooCommerce's own `wp_wc_download_log`, which
     * declares a named FK to `wp_woocommerce_downloadable_product_
     * permissions` — cloning it during a Full Restore/rollback throws
     * "Duplicate foreign key constraint name" and aborts the whole
     * swap/upsert); (2) the constraint's REFERENCES table may be mid-swap
     * (already dropped/renamed) at the exact moment the clone is created.
     *
     * SHOW CREATE TABLE formats each column/key/constraint definition on its
     * own line, comma-separated, with the closing `) ENGINE=...` line last —
     * a plain per-line filter is enough (no real SQL parser needed). Removing
     * a middle line needs no other fixup (the surviving lines on either side
     * already carry their own separating commas); removing what was the
     * LAST clause line does need its new-last-line's trailing comma dropped,
     * which the loop below does explicitly.
     */
    public function stripForeignKeyConstraints(string $createSql): string
    {
        $lines = explode("\n", $createSql);
        $kept  = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*CONSTRAINT\s+`[^`]*`\s+FOREIGN KEY/i', $line)) {
                continue;
            }
            $kept[] = $line;
        }

        // Find the closing ") ENGINE=..." line (search from the end, skipping
        // trailing blank lines), then walk back from just before it to the
        // last real clause line and drop ITS trailing comma if the removal
        // above made it the new last clause. A middle removal needs none of
        // this — the clauses on either side already carry their own correct
        // separating commas regardless of what was removed between them.
        $closeIdx = null;
        for ($i = count($kept) - 1; $i >= 0; $i--) {
            if (trim($kept[$i]) === '') {
                continue;
            }
            if (ltrim($kept[$i])[0] === ')') {
                $closeIdx = $i;
            }
            break;
        }
        if ($closeIdx !== null) {
            for ($i = $closeIdx - 1; $i >= 0; $i--) {
                if (trim($kept[$i]) === '') {
                    continue;
                }
                if (substr(rtrim($kept[$i]), -1) === ',') {
                    $kept[$i] = rtrim(rtrim($kept[$i]), ',');
                }
                break;
            }
        }

        return implode("\n", $kept);
    }
}
