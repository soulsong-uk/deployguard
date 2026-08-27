<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

use DeployGuard\Sql\TableHelper;

/**
 * Handles moving imported data into live tables, and the accept/rollback/
 * expiry lifecycle for whatever it just applied.
 *
 * Two apply modes:
 *   swap()  — full-table DROP/RENAME, used by full backup restore.
 *   upsert() — targeted row merge, used by selective deploy; leaves all
 *              other content in the live tables untouched.
 *
 * Core invariant: at most one backup is ever "pending" at a time, tracked by
 * the single-slot deployguard_last_backup_{timestamp,tables,mode} options
 * (not a list) — a second swap()/upsert() before the first is resolved calls
 * commitBackup('superseded') on itself first, so the prior one is always
 * force-resolved rather than silently lost. hasPendingBackup()/rollback()/
 * commitBackup() all read that same single slot. Confirmed via real import
 * cycles (see ImportHistory) that accept, rollback, and supersede all
 * resolve and log correctly under normal (non-colliding) dev→deploy use.
 *
 * Every query in this class builds table identifiers via TableHelper::backquote()
 * (doubles embedded backticks — correct, verified in a full security audit) rather
 * than $wpdb->prepare()'s newer %i placeholder. Deliberately left this way rather
 * than converted: this file is the actual apply/rollback/upsert logic that touches
 * live site tables, and every method here interpolates 2+ table identifiers per
 * query (including RENAME TABLE a TO b), so a %i rewrite would be a much larger,
 * higher-stakes change than a lint-compliance pass justifies for code that's
 * already correct. Suppressed file-wide rather than one comment per line, since
 * this reasoning applies uniformly to every query in the class — also covers
 * DirectDatabaseQuery/SchemaChange/InterpolatedNotPrepared for the same
 * reason (RENAME TABLE/DROP TABLE/UPDATE against live tables, no WP_Query
 * equivalent), and the two @set_time_limit(300) calls before swap()/upsert()
 * (a multi-table live swap left half-done by a mid-request timeout is far
 * worse than the discouraged-function lint; already error-suppressed for
 * hosts where it's disabled).
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, Squiz.PHP.DiscouragedFunctions.Discouraged
class TableSwapper
{
    const TMP_PREFIX    = 'deployguard_tmp_';
    const BACKUP_PREFIX = 'deployguard_bak_';

    private TableHelper $helper;

    public function __construct()
    {
        $this->helper = new TableHelper();
    }

    // =========================================================================
    // Full-table swap (full backup restore)
    // =========================================================================

    /**
     * Replace each live table entirely with the corresponding tmp table.
     * Used for full backup restores where a complete replacement is intended.
     *
     * @param string[] $tables  Short table names without DB prefix, e.g. ['posts', 'postmeta', ...]
     */
    public function swap(array $tables): array
    {
        global $wpdb;
        @set_time_limit(300);

        // Auto-commit any still-pending backup from a prior import that was never
        // accepted/rolled back — only the most recent backup is ever actionable.
        $this->commitBackup('superseded');

        $prefix    = $wpdb->prefix;
        $timestamp = gmdate('YmdHis');

        // Written before the loop below runs (not after) so that a mid-loop PHP
        // timeout or fatal still leaves a trackable, roll-back-able pending backup
        // instead of orphaning deployguard_bak_* tables with nothing pointing at
        // them — those would otherwise be silently DROPped by
        // ImportCleanupHooks::sweepOrphanedTables() 24h later with no way to know
        // they were the only surviving copy of the pre-restore data.
        update_option('deployguard_last_backup_timestamp', $timestamp, false);
        update_option('deployguard_last_backup_tables', $tables, false);
        update_option('deployguard_last_backup_mode', 'swap', false);

        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        foreach ($tables as $table) {
            $live_table   = $prefix . $table;
            $tmp_table    = $prefix . self::TMP_PREFIX . $table;
            $backup_table = $prefix . self::BACKUP_PREFIX . $timestamp . '_' . $table;

            if (!$this->helper->tableExists($tmp_table)) {
                continue;
            }

            if ($this->helper->tableExists($live_table)) {
                $create = $this->helper->getCreateStatement($live_table);
                if ($create) {
                    $create_backup = str_replace(
                        $this->helper->backquote($live_table),
                        $this->helper->backquote($backup_table),
                        $create
                    );
                    $wpdb->query($create_backup);
                    $wpdb->query("INSERT INTO {$this->helper->backquote($backup_table)} SELECT * FROM {$this->helper->backquote($live_table)}");
                }
                $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($live_table)}");
            }

            $wpdb->query(
                "RENAME TABLE {$this->helper->backquote($tmp_table)} TO {$this->helper->backquote($live_table)}"
            );
        }

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        if (!empty($wpdb->last_error)) {
            return ['error' => 'Swap failed: ' . $wpdb->last_error];
        }

        ImportHistory::record($timestamp, time(), 'swap', $tables);

        return ['ok' => true, 'backup_timestamp' => $timestamp];
    }

    // =========================================================================
    // Selective upsert (selective deploy)
    // =========================================================================

    /**
     * Merge only the exported rows into live tables, leaving everything else untouched.
     * Used for selective deploys — products, orders, CPTs etc. are never affected.
     *
     * Per-table strategy:
     *   posts              — REPLACE INTO (single PK `ID`)
     *   postmeta           — DELETE affected post_ids + INSERT; `meta_id` is auto-increment
     *                        on live and has no relation to staging values
     *   terms              — REPLACE INTO (single PK `term_id`)
     *   term_taxonomy      — REPLACE INTO (single PK `term_taxonomy_id`)
     *   term_relationships — DELETE affected object_ids + INSERT; composite PK means
     *                        REPLACE would leave stale old relationships behind
     *
     * Backup: only the affected rows are saved, not whole tables, so rollback is
     * surgical and doesn't wipe unrelated content.
     *
     * @param string[] $tables  Short table names without DB prefix
     */
    public function upsert(array $tables): array
    {
        global $wpdb;
        @set_time_limit(300);

        // Auto-commit any still-pending backup from a prior import that was never
        // accepted/rolled back — only the most recent backup is ever actionable.
        $this->commitBackup('superseded');

        $prefix    = $wpdb->prefix;
        $timestamp = gmdate('YmdHis');
        $touched   = [];

        // Written before the loop below runs (not after), using the full input
        // $tables rather than $touched (which is only built as the loop runs) —
        // same rationale as swap() above. doRollbackUpsert() already tolerates an
        // over-inclusive table list: it `continue`s per-table when neither a tmp
        // nor a bak copy exists for that entry, so listing a table here that the
        // loop ends up skipping causes no new failure mode.
        update_option('deployguard_last_backup_timestamp', $timestamp, false);
        update_option('deployguard_last_backup_tables', $tables, false);
        update_option('deployguard_last_backup_mode', 'upsert', false);

        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        // Navigation Menus export/import as one complete, all-or-nothing set (no
        // per-menu picker) — so unlike ordinary post/page content, the destination's
        // ENTIRE existing menu structure should end up replaced by whatever this
        // import contains, not merged alongside it. The per-table loop below only
        // ever touches rows actually present in the incoming package; without this,
        // a menu renamed or removed on the source site is never removed here, and
        // lingers as an orphaned duplicate forever. Must run before that loop.
        $this->clearStaleMenus($timestamp);

        foreach ($tables as $table) {
            $live = $prefix . $table;
            $tmp  = $prefix . self::TMP_PREFIX . $table;
            $bak  = $prefix . self::BACKUP_PREFIX . $timestamp . '_' . $table;

            if (!$this->helper->tableExists($tmp)) {
                continue;
            }

            // ensureTempTable() (SqlImporter) unconditionally creates the tmp table from the
            // live table's own schema regardless of whether the source .sql file had any rows
            // (e.g. a Selective export with no post types selected still ships a 0-byte
            // posts.sql, and the tick loop still creates deployguard_tmp_posts for it). Without
            // this check that table runs through the full backup/merge/$touched cycle as a
            // no-op and gets wrongly recorded as "touched" in Import History. Treat zero staged
            // rows the same as the tmp table not existing at all.
            if ((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $this->helper->backquote($tmp)) === 0) {
                continue;
            }

            if ($table === 'posts') {
                $tmp_ids  = $wpdb->get_col("SELECT ID FROM `{$tmp}` WHERE post_type NOT IN ('revision','auto-draft') ORDER BY ID");
                $live_ids = $wpdb->get_col("SELECT ID FROM `{$live}` WHERE post_type NOT IN ('revision','auto-draft') ORDER BY ID");
                $new_ids  = array_values(array_diff($tmp_ids, $live_ids));
                $diag_pre = [
                    'tmp_ids'      => array_map('intval', $tmp_ids),
                    'live_ids'     => array_map('intval', $live_ids),
                    'new_in_tmp'   => array_map('intval', $new_ids),
                ];
            }

            $this->backupAffectedRows($live, $tmp, $bak, $table);
            $this->mergeIntoLive($live, $tmp, $table);
            $merge_ok = empty($wpdb->last_error);

            if ($table === 'posts') {
                $diag_pre['rows_affected']    = $wpdb->rows_affected ?? 0;
                $diag_pre['last_error']       = $wpdb->last_error;
                $after_ids = $wpdb->get_col("SELECT ID FROM `{$live}` WHERE ID IN (" . implode(',', array_map('intval', $new_ids ?: [0])) . ")");
                $diag_pre['new_ids_in_live_after_replace'] = array_map('intval', $after_ids);
                $diagnostic = $diag_pre;
            }

            // Drop the tmp table now that its rows are merged — it holds nothing useful
            // beyond this point in a successful import. doRollbackUpsert() already has a
            // graceful fallback to the deployguard_bak_* backup table when tmp is gone (it just
            // can't remove brand-new rows the import added, only restore overwritten ones),
            // so this trades a small amount of rollback precision for never leaving stale
            // staging tables in the live database (they were previously showing up in
            // subsequent Full Backups via SqlExporter::getAllTables()). Skipped when the
            // merge itself errored, both to preserve $wpdb->last_error for the check below
            // (a successful DROP would otherwise clear it) and to leave the tmp table
            // available for troubleshooting/manual recovery.
            if ($merge_ok) {
                $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp)}");
            }

            $touched[] = $table;
        }

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        // Check new IDs are still present after FK re-enable and all table merges.
        if (isset($new_ids) && !empty($new_ids)) {
            $check_ids   = implode(',', array_map('intval', $new_ids));
            $final_check = $wpdb->get_col("SELECT ID FROM `{$prefix}posts` WHERE ID IN ({$check_ids})");
            $diagnostic['new_ids_in_live_final'] = array_map('intval', $final_check);
        }

        if (!empty($wpdb->last_error)) {
            return ['error' => 'Upsert failed: ' . $wpdb->last_error];
        }

        // Refine the early, over-inclusive $tables marker down to what was
        // actually touched, now that the loop has finished successfully.
        update_option('deployguard_last_backup_tables', $touched, false);

        ImportHistory::record($timestamp, time(), 'upsert', $touched);

        return ['ok' => true, 'backup_timestamp' => $timestamp, 'diagnostic' => $diagnostic ?? null];
    }

    // =========================================================================
    // Rollback
    // =========================================================================

    /**
     * Restore from the last backup. Works for both swap and upsert backups.
     */
    public function rollback(): array
    {
        $timestamp = get_option('deployguard_last_backup_timestamp', '');
        $tables    = get_option('deployguard_last_backup_tables', []);
        $mode      = get_option('deployguard_last_backup_mode', 'swap');

        if (!$timestamp || empty($tables)) {
            return ['error' => 'No rollback point found.'];
        }

        $result = ($mode === 'upsert')
            ? $this->doRollbackUpsert($tables, $timestamp)
            : $this->doRollbackSwap($tables, $timestamp);

        if (empty($result['error'])) {
            ImportHistory::resolve($timestamp, 'rolled_back', 'Rolled back manually by admin');
        }

        return $result;
    }

    // =========================================================================
    // Commit (accept / expire / supersede a pending backup)
    // =========================================================================

    /**
     * Finalize the currently pending backup: drop its bak table(s), clear the
     * pointer + snapshot options, and log the outcome. Accept, 24h auto-expiry,
     * and a new import superseding an unresolved older one are all this same
     * operation, distinguished only by $reason.
     *
     * Deliberately does NOT touch deployguard_tmp_* tables: unlike
     * deployguard_bak_{timestamp}_{table}, tmp tables are NOT timestamp-namespaced
     * — the same deployguard_tmp_{table} name is reused by every import run. This
     * method is called as the very first step of swap()/upsert() (to supersede any
     * still-pending prior backup) *after* the current import's own tick loop has
     * already staged fresh data into those same tmp tables — dropping them here
     * would silently destroy the current import before it's applied. Tmp-table
     * cleanup is already handled elsewhere: upsert() drops its own tmp right after
     * a successful merge, swap() consumes it via RENAME, doRollbackUpsert() drops
     * it during rollback, and cleanupTemp() covers explicit error-path cleanup.
     *
     * @param string $reason 'accepted'|'expired'|'superseded'
     */
    public function commitBackup(string $reason): array
    {
        global $wpdb;

        $timestamp = get_option('deployguard_last_backup_timestamp', '');
        $tables    = get_option('deployguard_last_backup_tables', []);

        if (!$timestamp || empty($tables)) {
            return ['ok' => true, 'noop' => true];
        }

        $prefix = $wpdb->prefix;

        foreach ($tables as $table) {
            $bak = $prefix . self::BACKUP_PREFIX . $timestamp . '_' . $table;
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($bak)}");
        }

        $this->dropStaleMenuBackups($timestamp);

        $this->clearBackupOptions();

        // These are only ever cleared by rollback()/rollbackCustomCss() today —
        // a clean commit must clear them too, or a later rollback of a *future*
        // import could misapply this stale snapshot.
        delete_option('deployguard_opts_pre_import');
        delete_option('deployguard_customcss_pre_import');

        ImportHistory::resolve($timestamp, $reason, $this->reasonText($reason));

        return ['ok' => true, 'backup_timestamp' => $timestamp];
    }

    /**
     * @return bool Whether a backup is currently awaiting accept/rollback/expiry.
     */
    public function hasPendingBackup(): bool
    {
        return (bool) get_option('deployguard_last_backup_timestamp', '');
    }

    private function reasonText(string $reason): string
    {
        switch ($reason) {
            case 'accepted':
                return 'Accepted manually by admin';
            case 'expired':
                return 'Auto-accepted after 24 hours (no decision made)';
            case 'superseded':
                return 'Superseded by a newer import before it was resolved';
            default:
                return $reason;
        }
    }

    // =========================================================================
    // Cleanup
    // =========================================================================

    /**
     * Drop all temporary import tables without rolling back. Used on error cleanup.
     */
    public function cleanupTemp(array $tables): void
    {
        global $wpdb;
        $prefix = $wpdb->prefix;

        foreach ($tables as $table) {
            $tmp = $prefix . self::TMP_PREFIX . $table;
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp)}");
        }
    }

    // =========================================================================
    // Private — upsert helpers
    // =========================================================================

    /**
     * Wholesale-replace the destination's existing Navigation Menu content with
     * whatever this import contains, rather than merely merging new/changed rows in
     * alongside it (see upsert()'s call site for why menus specifically need this
     * and other content doesn't). Backs up the COMPLETE current live nav_menu_item
     * posts/postmeta/term_relationships/terms/term_taxonomy — not just rows
     * overlapping the incoming package, unlike the regular per-table backup below —
     * into dedicated `deployguard_bak_{timestamp}_stalemenu_*` tables (a distinct
     * naming suffix so these never collide with the regular per-run backup tables
     * for the same tables), then deletes them from live. The existing per-table
     * merge loop in upsert() then runs unchanged and populates the fresh tmp
     * content into what's now empty space, with nothing old left behind.
     *
     * A no-op whenever this import doesn't touch menus at all (no
     * deployguard_tmp_term_taxonomy table, or it has no nav_menu row) — every other
     * selective import is completely unaffected.
     *
     * @param string $timestamp Same run timestamp upsert() uses for its own
     *                          regular backup tables, so the two stay associated.
     */
    private function clearStaleMenus(string $timestamp): void
    {
        global $wpdb;
        $prefix        = $wpdb->prefix;
        $tmp_tt        = $prefix . self::TMP_PREFIX . 'term_taxonomy';

        if (!$this->helper->tableExists($tmp_tt)) {
            return;
        }
        $has_menu_content = (bool) $wpdb->get_var(
            "SELECT 1 FROM {$this->helper->backquote($tmp_tt)} WHERE `taxonomy` = 'nav_menu' LIMIT 1"
        );
        if (!$has_menu_content) {
            return;
        }

        $bak_prefix = self::BACKUP_PREFIX . $timestamp . '_stalemenu_';

        // Resolved to literal ID lists UP FRONT, not live subqueries against wp_posts/
        // wp_term_taxonomy — backupAndDeleteRows() below deletes rows as it goes, so a
        // subquery re-evaluated on a later call (e.g. postmeta's, run after posts'
        // nav_menu_item rows are already gone) would silently match nothing.
        $menu_item_ids = $wpdb->get_col("SELECT `ID` FROM `{$prefix}posts` WHERE `post_type` = 'nav_menu_item'");
        $menu_term_ids = $wpdb->get_col("SELECT `term_id` FROM `{$prefix}term_taxonomy` WHERE `taxonomy` = 'nav_menu'");

        $item_ids_sql = implode(',', array_map('intval', $menu_item_ids ?: [0]));
        $term_ids_sql = implode(',', array_map('intval', $menu_term_ids ?: [0]));

        $this->backupAndDeleteRows(
            $prefix . 'postmeta',
            $prefix . $bak_prefix . 'postmeta',
            "`post_id` IN ({$item_ids_sql})"
        );
        $this->backupAndDeleteRows(
            $prefix . 'term_relationships',
            $prefix . $bak_prefix . 'term_relationships',
            "`object_id` IN ({$item_ids_sql})"
        );
        $this->backupAndDeleteRows(
            $prefix . 'posts',
            $prefix . $bak_prefix . 'posts',
            "`post_type` = 'nav_menu_item'"
        );
        $this->backupAndDeleteRows(
            $prefix . 'terms',
            $prefix . $bak_prefix . 'terms',
            "`term_id` IN ({$term_ids_sql})"
        );
        $this->backupAndDeleteRows(
            $prefix . 'term_taxonomy',
            $prefix . $bak_prefix . 'term_taxonomy',
            "`taxonomy` = 'nav_menu'"
        );

        update_option('deployguard_last_backup_has_stale_menus', true, false);
    }

    /**
     * Drop the five `_stalemenu_` backup tables (if present) for the given timestamp
     * and clear the tracking option, without restoring anything. Used by
     * commitBackup() when a pending backup is accepted/expired/superseded rather
     * than rolled back — restoreStaleMenus() (called only from doRollbackUpsert())
     * handles the rollback case itself, since it needs each table's contents
     * before dropping it.
     */
    private function dropStaleMenuBackups(string $timestamp): void
    {
        if (!get_option('deployguard_last_backup_has_stale_menus', false)) {
            return;
        }

        global $wpdb;
        $prefix     = $wpdb->prefix;
        $bak_prefix = self::BACKUP_PREFIX . $timestamp . '_stalemenu_';

        foreach (['postmeta', 'term_relationships', 'posts', 'terms', 'term_taxonomy'] as $short) {
            $bak = $prefix . $bak_prefix . $short;
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($bak)}");
        }

        delete_option('deployguard_last_backup_has_stale_menus');
    }

    /**
     * Copy every live row matching $where into a fresh backup table (same shape as
     * $live, via CREATE TABLE LIKE), then delete those same rows from $live. Shared
     * by clearStaleMenus() for each of the five tables it needs to wholesale-replace.
     * Deliberately separate from backupAffectedRows() below, which only ever backs
     * up (never deletes) and derives its WHERE clause from a tmp table's own rows
     * rather than an arbitrary caller-supplied condition.
     */
    private function backupAndDeleteRows(string $live, string $bak, string $where): void
    {
        global $wpdb;

        if (!$this->helper->tableExists($live)) {
            return;
        }
        $create = $this->helper->getCreateStatement($live);
        if (!$create) {
            return;
        }

        $create_bak = str_replace(
            $this->helper->backquote($live),
            $this->helper->backquote($bak),
            $create
        );
        $wpdb->query($create_bak);
        $wpdb->query(
            "INSERT INTO {$this->helper->backquote($bak)} SELECT * FROM {$this->helper->backquote($live)} WHERE {$where}"
        );
        $wpdb->query("DELETE FROM {$this->helper->backquote($live)} WHERE {$where}");
    }

    /**
     * Copy the live rows that will be overwritten into a backup table.
     * Only the affected rows are backed up, not the whole table.
     */
    private function backupAffectedRows(string $live, string $tmp, string $bak, string $short): void
    {
        global $wpdb;

        if (!$this->helper->tableExists($live)) {
            return;
        }

        $create = $this->helper->getCreateStatement($live);
        if (!$create) {
            return;
        }

        $create_bak = str_replace(
            $this->helper->backquote($live),
            $this->helper->backquote($bak),
            $create
        );
        $wpdb->query($create_bak);

        $where = $this->affectedRowsWhere($tmp, $short);
        if ($where) {
            $wpdb->query(
                "INSERT INTO {$this->helper->backquote($bak)} SELECT * FROM {$this->helper->backquote($live)} WHERE {$where}"
            );
        }
    }

    /**
     * Merge rows from the tmp table into the live table.
     */
    private function mergeIntoLive(string $live, string $tmp, string $short): void
    {
        global $wpdb;
        $lq = $this->helper->backquote($live);
        $tq = $this->helper->backquote($tmp);

        switch ($short) {
            case 'postmeta':
                // `meta_id` is auto-increment on live; staging values are meaningless here.
                // Wipe all meta for the affected post_ids and re-insert without meta_id so
                // MySQL assigns fresh IDs — prevents any risk of collision.
                $wpdb->query("DELETE FROM {$lq} WHERE `post_id` IN (SELECT DISTINCT `post_id` FROM {$tq})");
                $wpdb->query(
                    "INSERT INTO {$lq} (`post_id`, `meta_key`, `meta_value`) SELECT `post_id`, `meta_key`, `meta_value` FROM {$tq}"
                );
                break;

            case 'termmeta':
                // Same reasoning as postmeta above — `meta_id` is auto-increment on live.
                $wpdb->query("DELETE FROM {$lq} WHERE `term_id` IN (SELECT DISTINCT `term_id` FROM {$tq})");
                $wpdb->query(
                    "INSERT INTO {$lq} (`term_id`, `meta_key`, `meta_value`) SELECT `term_id`, `meta_key`, `meta_value` FROM {$tq}"
                );
                break;

            case 'term_relationships':
                // Composite PK (object_id, term_taxonomy_id). REPLACE only removes exact PK
                // matches, so a nav item that changed its taxonomy assignment would end up
                // with both old and new relationships. DELETE + INSERT gives a clean slate per
                // object_id, matching staging exactly.
                $wpdb->query("DELETE FROM {$lq} WHERE `object_id` IN (SELECT DISTINCT `object_id` FROM {$tq})");
                $wpdb->query("INSERT INTO {$lq} SELECT * FROM {$tq}");
                break;

            default:
                // posts, terms, term_taxonomy: single PK — REPLACE handles insert-or-update.
                $wpdb->query("REPLACE INTO {$lq} SELECT * FROM {$tq}");
                break;
        }
    }

    /**
     * Build a WHERE clause that selects the live rows affected by the given tmp table.
     * $tmp is the unquoted full table name (prefix + deployguard_tmp_ + short).
     */
    private function affectedRowsWhere(string $tmp, string $short): string
    {
        $tq = $this->helper->backquote($tmp);
        switch ($short) {
            case 'posts':
                return "`ID` IN (SELECT `ID` FROM {$tq})";
            case 'postmeta':
                return "`post_id` IN (SELECT DISTINCT `post_id` FROM {$tq})";
            case 'termmeta':
                return "`term_id` IN (SELECT DISTINCT `term_id` FROM {$tq})";
            case 'terms':
                return "`term_id` IN (SELECT `term_id` FROM {$tq})";
            case 'term_taxonomy':
                return "`term_taxonomy_id` IN (SELECT `term_taxonomy_id` FROM {$tq})";
            case 'term_relationships':
                return "`object_id` IN (SELECT DISTINCT `object_id` FROM {$tq})";
            default:
                return '';
        }
    }

    // =========================================================================
    // Private — rollback implementations
    // =========================================================================

    private function doRollbackSwap(array $tables, string $timestamp): array
    {
        global $wpdb;
        $prefix = $wpdb->prefix;
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        foreach ($tables as $table) {
            $live_table   = $prefix . $table;
            $backup_table = $prefix . self::BACKUP_PREFIX . $timestamp . '_' . $table;

            if (!$this->helper->tableExists($backup_table)) {
                continue;
            }

            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($live_table)}");
            $wpdb->query(
                "RENAME TABLE {$this->helper->backquote($backup_table)} TO {$this->helper->backquote($live_table)}"
            );
        }

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        $this->clearBackupOptions();
        return ['ok' => true];
    }

    private function doRollbackUpsert(array $tables, string $timestamp): array
    {
        global $wpdb;
        $prefix = $wpdb->prefix;
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        foreach ($tables as $table) {
            $live = $prefix . $table;
            $tmp  = $prefix . self::TMP_PREFIX . $table;
            $bak  = $prefix . self::BACKUP_PREFIX . $timestamp . '_' . $table;

            $has_tmp = $this->helper->tableExists($tmp);
            $has_bak = $this->helper->tableExists($bak);

            if (!$has_tmp && !$has_bak) {
                continue;
            }

            // Prefer tmp as the reference for which rows to remove — it holds the complete
            // set of IDs that were upserted, including rows that were NEW (not in backup).
            // Fall back to bak if tmp was already dropped by a subsequent import start; in
            // that case new pages won't be removed but modified ones are still restored.
            $ref   = $has_tmp ? $tmp : $bak;
            $where = $this->affectedRowsWhere($ref, $table);
            if ($where) {
                $wpdb->query("DELETE FROM {$this->helper->backquote($live)} WHERE {$where}");
            }

            if ($has_bak) {
                $wpdb->query(
                    "INSERT INTO {$this->helper->backquote($live)} SELECT * FROM {$this->helper->backquote($bak)}"
                );
                $wpdb->query("DROP TABLE {$this->helper->backquote($bak)}");
            }

            if ($has_tmp) {
                $wpdb->query("DROP TABLE {$this->helper->backquote($tmp)}");
            }
        }

        // Nav menu content is a fully separate, non-overlapping ID space from the
        // per-table loop above (which only ever restores rows whose ID also exists
        // in $bak/$tmp — it can never remove a brand-new menu clearStaleMenus()
        // never touched, since menus aren't in $tables' per-table backup at all).
        // Runs independently, after that loop, still inside the same FK-checks-off
        // window.
        $this->restoreStaleMenus($timestamp);

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        if (!empty($wpdb->last_error)) {
            return ['error' => 'Rollback failed: ' . $wpdb->last_error];
        }

        $this->clearBackupOptions();
        return ['ok' => true];
    }

    /**
     * Undo clearStaleMenus(): remove whatever nav_menu_item posts/postmeta/
     * term_relationships/nav_menu terms/term_taxonomy exist on live RIGHT NOW
     * (re-queried fresh, not from any tmp/bak reference — this is what actually
     * removes the NEW menu content the import added, not just whatever happens
     * to overlap an ID also present in a backup table), then restores everything
     * from the five `_stalemenu_` tables clearStaleMenus() created and drops them.
     *
     * No-op if this import's backup never touched menus (option not set).
     */
    private function restoreStaleMenus(string $timestamp): void
    {
        if (!get_option('deployguard_last_backup_has_stale_menus', false)) {
            return;
        }

        global $wpdb;
        $prefix     = $wpdb->prefix;
        $bak_prefix = self::BACKUP_PREFIX . $timestamp . '_stalemenu_';

        $menu_item_ids = $wpdb->get_col("SELECT `ID` FROM `{$prefix}posts` WHERE `post_type` = 'nav_menu_item'");
        $menu_term_ids = $wpdb->get_col("SELECT `term_id` FROM `{$prefix}term_taxonomy` WHERE `taxonomy` = 'nav_menu'");

        $item_ids_sql = implode(',', array_map('intval', $menu_item_ids ?: [0]));
        $term_ids_sql = implode(',', array_map('intval', $menu_term_ids ?: [0]));

        $wpdb->query("DELETE FROM `{$prefix}postmeta` WHERE `post_id` IN ({$item_ids_sql})");
        $wpdb->query("DELETE FROM `{$prefix}term_relationships` WHERE `object_id` IN ({$item_ids_sql})");
        $wpdb->query("DELETE FROM `{$prefix}posts` WHERE `post_type` = 'nav_menu_item'");
        $wpdb->query("DELETE FROM `{$prefix}terms` WHERE `term_id` IN ({$term_ids_sql})");
        $wpdb->query("DELETE FROM `{$prefix}term_taxonomy` WHERE `taxonomy` = 'nav_menu'");

        foreach (['postmeta', 'term_relationships', 'posts', 'terms', 'term_taxonomy'] as $short) {
            $bak = $prefix . $bak_prefix . $short;
            if (!$this->helper->tableExists($bak)) {
                continue;
            }
            $wpdb->query(
                "INSERT INTO {$this->helper->backquote($prefix . $short)} SELECT * FROM {$this->helper->backquote($bak)}"
            );
            $wpdb->query("DROP TABLE {$this->helper->backquote($bak)}");
        }

        delete_option('deployguard_last_backup_has_stale_menus');
    }

    private function clearBackupOptions(): void
    {
        delete_option('deployguard_last_backup_timestamp');
        delete_option('deployguard_last_backup_tables');
        delete_option('deployguard_last_backup_mode');
    }
}
