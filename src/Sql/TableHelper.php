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

    public function backquote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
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
}
