<?php
/**
 * Settings → Advanced (Pro, 2026-12-07, user request): options that can
 * leave a Full Backup incomplete, so they sit behind one "use with caution"
 * switch that is off by default.
 *
 * - Tables to leave out of every Full Backup (WordPress core tables can never
 *   be left out: without them a restore produces no working site).
 * - "Skip this table" while a Full Backup runs, for a table the backup is
 *   stuck on (ExportAjax::ajax_skip_table(), ExportManager::tickFullSqlTable()).
 *
 * Everything here answers "off" unless the site runs licensed Pro, so an
 * unlicensed Pro install and the free build back up every table, as before.
 * A restore of such a package leaves this site's own copies of the missing
 * tables as they are (both restore paths only replace tables the package
 * carries); the manifest records them so both restore paths can say so.
 */

namespace DeployGuard\Export;

use DeployGuard\Licensing\Tier;

defined('ABSPATH') || exit;

final class AdvancedOptions
{
    const OPTION = 'deployguard_advanced';

    /** WordPress core tables, without the table prefix. Never excluded or skipped. */
    const CORE_TABLES = [
        'options', 'users', 'usermeta', 'posts', 'postmeta', 'terms', 'termmeta',
        'term_taxonomy', 'term_relationships', 'comments', 'commentmeta', 'links',
    ];

    /** The switch is on and this site runs licensed Pro. */
    public static function enabled(): bool
    {
        if (!Tier::isPro()) {
            return false;
        }
        $settings = (array) get_option(self::OPTION, []);
        return !empty($settings['enabled']);
    }

    /**
     * Saved table choices (names without the prefix), whatever the switch says.
     *
     * @return string[]
     */
    public static function savedExcludes(): array
    {
        $settings = (array) get_option(self::OPTION, []);
        $names    = isset($settings['exclude_tables']) && is_array($settings['exclude_tables']) ? $settings['exclude_tables'] : [];
        return self::cleanShortNames($names);
    }

    /**
     * Full table names a Full Backup leaves out right now: none unless enabled().
     *
     * @param string[] $all_tables full names, as SqlExporter::getAllTables() lists them
     * @return string[]
     */
    public static function excludedFrom(array $all_tables, string $prefix): array
    {
        if (!self::enabled()) {
            return [];
        }
        $wanted = array_flip(self::savedExcludes());
        $out    = [];
        foreach ($all_tables as $table) {
            $short = self::shortName($table, $prefix);
            if ($short !== null && isset($wanted[$short]) && !self::isCoreTable($table, $prefix)) {
                $out[] = $table;
            }
        }
        return $out;
    }

    public static function isCoreTable(string $table, string $prefix): bool
    {
        $short = self::shortName($table, $prefix);
        return $short !== null && in_array($short, self::CORE_TABLES, true);
    }

    /** The table name without this site's prefix, or null when it doesn't carry it. */
    public static function shortName(string $table, string $prefix): ?string
    {
        if ($prefix === '' || strpos($table, $prefix) !== 0) {
            return null;
        }
        $short = substr($table, strlen($prefix));
        return $short === '' ? null : $short;
    }

    /**
     * @param mixed[] $names
     * @return string[]
     */
    public static function cleanShortNames(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $name = (string) $name;
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) && !in_array($name, self::CORE_TABLES, true)) {
                $out[$name] = true;
            }
        }
        return array_keys($out);
    }

    // ── Tables skipped while a backup runs ─────────────────────────────
    // Kept in their own option, apart from the job state: a request that is
    // still stuck on the skipped table must not be able to overwrite the skip
    // when it finally saves its own progress (see tickFullSqlTable()).

    public static function skipOptionName(string $job_id): string
    {
        return 'deployguard_export_skip_' . $job_id;
    }

    /**
     * Read straight from the database, never the object cache: the skip is
     * written by a different request while this one may already be running.
     *
     * @return string[]
     */
    public static function skippedTables(string $job_id): array
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::skipOptionName($job_id)
        ));
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $list = maybe_unserialize($raw);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    public static function addSkippedTable(string $job_id, string $table): bool
    {
        $list = self::skippedTables($job_id);
        if (in_array($table, $list, true)) {
            return true;
        }
        $list[] = $table;
        $name   = self::skipOptionName($job_id);
        wp_cache_delete($name, 'options');
        wp_cache_delete('notoptions', 'options');
        return (bool) update_option($name, $list, false);
    }

    public static function clearSkippedTables(string $job_id): void
    {
        delete_option(self::skipOptionName($job_id));
    }
}
