<?php

namespace DeployGuard\Sql;

defined('ABSPATH') || exit;

/**
 * Writes SELECT results as INSERT statements to an open file handle.
 * Core INSERT loop pattern from Duplicator phpDump() (duplicator/classes/package/class.pack.database.php).
 *
 * writeChunk()'s $sql is a fully-formed query string built and already
 * prepared by its caller (SelectiveQueryBuilder for selective exports); this
 * class just executes it and streams the result rows out as INSERT-statement
 * *text* via fwrite() — never through WP_Filesystem (whole-string only,
 * would buffer an entire chunked/potentially multi-GB export in memory) or
 * $wpdb->prepare()'s %i (these table names end up as literal file content,
 * never executed as a second query — see TableHelper::backquote(), already
 * correct). Suppressed file-wide, matching SqlExporter's identical reasoning
 * — also covers DirectDatabaseQuery/NoCaching for the same underlying query.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
class ChunkedWriter
{
    private TableHelper $helper;

    public function __construct(TableHelper $helper)
    {
        $this->helper = $helper;
    }

    /**
     * Execute a paginated SQL query and append INSERT statements to $handle.
     *
     * @param resource $handle   Open file handle (write mode).
     * @param string   $table    Destination table name (used in INSERT INTO).
     * @param string   $sql      The SELECT query to execute (must include LIMIT/OFFSET).
     * @return int               Number of rows written.
     */
    public function writeChunk($handle, string $table, string $sql): int
    {
        global $wpdb;

        if (empty($sql)) {
            return 0;
        }

        $rows = $wpdb->get_results($sql, ARRAY_A);

        if (empty($rows) || !is_array($rows)) {
            return 0;
        }

        $target = $this->helper->backquote($table);
        $count  = 0;

        foreach ($rows as $row) {
            $values = [];
            foreach ($row as $value) {
                $values[] = is_null($value) ? 'NULL' : $this->helper->escapeValue($value);
            }
            fwrite($handle, "INSERT INTO {$target} VALUES(" . implode(', ', $values) . ");\n");
            $count++;
        }

        return $count;
    }

    /**
     * Write a CREATE TABLE statement to the handle.
     */
    public function writeCreate($handle, string $table): void
    {
        $create = $this->helper->getCreateStatement($table);
        if ($create) {
            fwrite($handle, $create . ";\n\n");
        }
    }
}
