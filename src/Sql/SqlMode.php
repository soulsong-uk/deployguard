<?php

namespace DeployGuard\Sql;

defined('ABSPATH') || exit;

/**
 * Makes sure this request's database session reads backslash escapes.
 *
 * Every package's SQL is written with backslash escaping (\' \n \\, the
 * format mysqli_real_escape_string() produces in a normal session), and the
 * importer replays it as is. Under MySQL's NO_BACKSLASH_ESCAPES mode a
 * backslash is an ordinary character, so an export written in that mode and
 * any import replayed in it corrupt text holding quotes, line breaks or
 * backslashes (and break serialized settings).
 *
 * WordPress 7.2 switches the mode off on every connection (it joined
 * wpdb::$incompatible_modes), but DeployGuard supports WordPress 6.2+, and on
 * older versions a server whose default sql_mode includes it would still
 * corrupt packages. So the classes that read or write package SQL
 * (SqlExporter, SqlImporter, ExportManager, ImportManager, TableSwapper) call
 * ensureBackslashEscapes() in their constructors. Session only, never the
 * server's global setting; one SELECT per request, and nothing more unless
 * the mode is actually on. The standalone installer does the same on its own
 * connection (resources/installer/src/Db.php).
 */
final class SqlMode
{
    private static bool $checked = false;

    public static function ensureBackslashEscapes(): void
    {
        if (self::$checked) {
            return;
        }
        global $wpdb;
        // Tests stub $wpdb with plain objects; only a real wpdb is touched.
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'query') || !method_exists($wpdb, 'prepare')) {
            return;
        }
        self::$checked = true;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session setting, nothing to cache.
        $mode = $wpdb->get_var('SELECT @@SESSION.sql_mode');
        $kept = self::withoutNoBackslashEscapes(is_string($mode) ? $mode : '');
        if ($kept === null) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session setting, nothing to cache.
        $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', $kept));
    }

    /**
     * The sql_mode list without NO_BACKSLASH_ESCAPES, or null when it isn't
     * in the list (nothing to change). Shared logic with the installer's
     * Db::withoutNoBackslashEscapes(); keep the two the same.
     */
    public static function withoutNoBackslashEscapes(string $mode): ?string
    {
        $modes = array_filter(array_map('trim', explode(',', $mode)), static fn($m) => $m !== '');
        $kept  = array_filter($modes, static fn($m) => strcasecmp($m, 'NO_BACKSLASH_ESCAPES') !== 0);
        if (count($kept) === count($modes)) {
            return null;
        }
        return implode(',', $kept);
    }
}
