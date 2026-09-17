<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

use DeployGuard\Sql\TableHelper;
use DeployGuard\Runtime\ServerLimits;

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
 * A fourth slot option, deployguard_last_backup_staging_intact, carries its
 * own invariant: present ⇒ every {prefix}dgrd_tmp_* table currently in the
 * database was staged by the pending backup named in
 * deployguard_last_backup_timestamp, and nothing has staged over them since.
 * This exists because upsert() (unlike swap()) now KEEPS its tmp tables
 * through the whole pending window rather than dropping them right after
 * merging — they're the only record of which rows an import ADDED as
 * opposed to overwrote, and a complete rollback needs to remove the former
 * as well as revert the latter (see upsert()'s and doRollbackUpsert()'s own
 * docblocks). But dgrd_tmp_{table} names are NOT timestamp-namespaced — the
 * same name is reused by every import run — so a tmp table's mere presence
 * is never enough to prove it belongs to the pending run once another run
 * could plausibly have started since. This one flag answers that for every
 * consumer at once: doRollbackUpsert() trusts tmp only while it's set,
 * commitBackup() may only drop tmp tables while it's set (see its own
 * docblock for the 'superseded' hazard this specifically guards against),
 * and ImportCleanupHooks' 24h sweep exempts a still-pending run's tables from
 * its orphan check only while it's set. Written by upsert() before its merge
 * loop runs; cleared by ImportManager::init() at the start of every new
 * DB-staging import (invalidateStagedTables()), by doSwap() (a swap-mode
 * backup never has usable staging tables to begin with), and by
 * clearBackupOptions(). Absence is the safe default — never written as
 * `false`, only ever deleted — so a crash between statements can only ever
 * leave the safe (degrade-to-bak-only) state, never the dangerous one.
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
 * equivalent), and the two ServerLimits::raiseTimeLimit(300) calls before
 * swap()/upsert() (a multi-table live swap left half-done by a mid-request
 * timeout is far worse than the discouraged-function lint; see
 * DeployGuard\Runtime\ServerLimits for why this is a verified raise attempt
 * rather than a blind @set_time_limit()).
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, Squiz.PHP.DiscouragedFunctions.Discouraged
class TableSwapper
{
    const TMP_PREFIX    = 'dgrd_tmp_';
    const BACKUP_PREFIX = 'dgrd_bak_';

    private TableHelper $helper;

    public function __construct()
    {
        $this->helper = new TableHelper();
    }

    /**
     * Builds a dgrd_bak_{timestamp}_{suffix} table name, kept within
     * MySQL's 64-character identifier limit. The straightforward
     * concatenation (prefix + BACKUP_PREFIX + 14-digit timestamp + '_' +
     * suffix) has 31 characters more fixed overhead than the corresponding
     * dgrd_tmp_{suffix} name's 16 — a gap wide enough that a real
     * WooCommerce install's stock table names (e.g.
     * `wc_product_download_directories`, `woocommerce_attribute_taxonomies`,
     * `woocommerce_downloadable_product_permissions`) fit under the tmp
     * budget but overflow the bak one. A `CREATE TABLE` with a >64-char
     * identifier fails outright, which previously aborted the whole
     * swap()/upsert() at that table — silently leaving every alphabetically-
     * later table (WooCommerce's own names sort near the end) with a tmp
     * table staged but no backup and nothing to roll back to. When the plain
     * name overflows, deterministically shortens $suffix and appends a short
     * content hash instead of letting the CREATE fail — reproducible (the
     * same $suffix+$timestamp always yields the same result), so rollback's
     * own reconstruction of this same name via this same method always finds
     * the table it created.
     */
    private function buildBackupTableName(string $suffix, string $timestamp): string
    {
        global $wpdb;
        $base   = $wpdb->prefix . self::BACKUP_PREFIX . $timestamp . '_';
        $budget = 64 - strlen($base);
        if ($budget < 9) {
            // Only reachable with an unusually long custom $wpdb->prefix —
            // fall back to a pure hash-suffixed name off whatever budget
            // remains, still deterministic and still a valid identifier.
            $budget = max(1, $budget);
        }
        if (strlen($suffix) <= $budget) {
            return $base . $suffix;
        }
        $hash = substr(md5($suffix), 0, 8);
        $keep = max(0, $budget - 9); // 8 hash chars + 1 separator
        return $base . substr($suffix, 0, $keep) . '_' . $hash;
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
        if (!ServerLimits::raiseTimeLimit(300)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[DEPLOYGUARD] swap(): host refused to raise max_execution_time; proceeding with the existing limit');
        }

        // Suppressed for the whole method (restored in the finally below,
        // covering every return point including abortSwap()'s, which runs
        // from inside this same try block) — mirrors SqlImporter::importFile()'s
        // identical guard and for the identical reason: this method runs
        // several raw queries per table against LIVE tables (CREATE/INSERT/
        // DROP/RENAME), and with WP_DEBUG on (which also flips $wpdb->show_errors
        // on), any one of them failing would otherwise have wpdb::print_error()
        // echo a raw HTML <div id="error"> block straight into this request's
        // output — corrupting the AJAX JSON response (including abortSwap()'s
        // own precise, actionable error message) into exactly the generic
        // "unexpected response" the client shows when JSON.parse() fails.
        $prev_suppress = $wpdb->suppress_errors(true);
        try {
            return $this->doSwap($wpdb, $tables);
        } finally {
            $wpdb->suppress_errors($prev_suppress);
        }
    }

    private function doSwap($wpdb, array $tables): array
    {
        // Auto-commit any still-pending backup from a prior import that was never
        // accepted/rolled back — only the most recent backup is ever actionable.
        $this->commitBackup('superseded');

        $prefix    = $wpdb->prefix;
        $timestamp = gmdate('YmdHis');

        // Written before the loop below runs (not after) so that a mid-loop PHP
        // timeout or fatal still leaves a trackable, roll-back-able pending backup
        // instead of orphaning dgrd_bak_* tables with nothing pointing at
        // them — those would otherwise be silently DROPped by
        // ImportCleanupHooks::sweepOrphanedTables() 24h later with no way to know
        // they were the only surviving copy of the pre-restore data.
        update_option('deployguard_last_backup_timestamp', $timestamp, false);
        update_option('deployguard_last_backup_tables', $tables, false);
        update_option('deployguard_last_backup_mode', 'swap', false);

        // A swap-mode pending backup never has usable staging tables — RENAME
        // consumes each tmp table into place as the new live table, so there
        // is nothing left to retain for it — the marker must never be left set
        // for one. Belt-and-braces: init() and commitBackup('superseded') have
        // both already cleared it by this point regardless.
        delete_option('deployguard_last_backup_staging_intact');

        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        $done = [];
        foreach ($tables as $table) {
            $live_table   = $prefix . $table;
            $tmp_table    = $prefix . self::TMP_PREFIX . $table;
            $backup_table = $this->buildBackupTableName($table, $timestamp);

            if (!$this->helper->tableExists($tmp_table)) {
                // Expected for a table the export legitimately had nothing to
                // stage for; logged anyway (WP_DEBUG only) since this is also
                // exactly what an earlier ensureTempTable()/SqlImporter
                // staging failure for this table looks like from here, with
                // no other trace left behind once that failure passes silently.
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log("[DEPLOYGUARD] swap(): no staging table for \"{$table}\" ({$tmp_table}) — skipping.");
                }
                continue;
            }

            if ($this->helper->tableExists($live_table)) {
                // Every step here is checked and the whole swap aborts immediately on
                // any failure — this used to run unconditionally (CREATE/INSERT return
                // values ignored, no `else` on a failed getCreateStatement(), and the
                // live table dropped regardless), so a failed safety backup still let
                // the live table be destroyed with nothing to roll back to. $done
                // (tables already fully swapped before the failure) is recorded via
                // ImportHistory/the backup-tables option below so a partial swap is
                // still trackable and its completed tables still roll back correctly.
                $create = $this->helper->getCreateStatement($live_table);
                if (!$create) {
                    return $this->abortSwap($wpdb, $timestamp, $done, $table,
                        "could not read \"{$table}\"'s structure to create its safety backup");
                }
                $create_backup = $this->helper->stripForeignKeyConstraints(str_replace(
                    $this->helper->backquote($live_table),
                    $this->helper->backquote($backup_table),
                    $create
                ));
                if ($wpdb->query($create_backup) === false) {
                    return $this->abortSwap($wpdb, $timestamp, $done, $table,
                        "failed to create the safety backup table for \"{$table}\" ({$wpdb->last_error})");
                }
                if ($wpdb->query("INSERT INTO {$this->helper->backquote($backup_table)} SELECT * FROM {$this->helper->backquote($live_table)}") === false) {
                    return $this->abortSwap($wpdb, $timestamp, $done, $table,
                        "failed to copy \"{$table}\"'s data into its safety backup ({$wpdb->last_error})");
                }
                // Row-count check, not a full content diff — cheap, and catches the
                // realistic failure shapes (INSERT...SELECT silently truncated by a
                // strict-mode conversion error partway through, a lock timeout after
                // partial progress) without the cost of comparing every row.
                $live_count   = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->helper->backquote($live_table)}");
                $backup_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->helper->backquote($backup_table)}");
                if ($backup_count !== $live_count) {
                    return $this->abortSwap($wpdb, $timestamp, $done, $table,
                        "safety backup for \"{$table}\" has {$backup_count} row(s) but the live table has {$live_count} — refusing to drop it without a verified backup");
                }
                if ($wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($live_table)}") === false) {
                    return $this->abortSwap($wpdb, $timestamp, $done, $table,
                        "failed to drop the live \"{$table}\" table ({$wpdb->last_error})");
                }
            }

            if ($wpdb->query("RENAME TABLE {$this->helper->backquote($tmp_table)} TO {$this->helper->backquote($live_table)}") === false) {
                // Worst case: the live table above was already dropped and its backup
                // (dgrd_bak_{$timestamp}_{$table}) exists but never got renamed
                // into place. Say so explicitly rather than a generic error — this
                // needs to be findable for manual recovery, not just logged.
                return $this->abortSwap($wpdb, $timestamp, $done, $table,
                    "the live \"{$table}\" table was dropped but renaming its replacement into place failed ({$wpdb->last_error})"
                    . " — its pre-import backup still exists as \"{$backup_table}\" and needs manual recovery");
            }

            $done[] = $table;
        }

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        $this->invalidateBackupOptionCache();
        ImportHistory::record($timestamp, time(), 'swap', $done);

        // 'tables' => $done (not the caller's original input list) — see
        // ImportManager's own call site: 'options' sorts alphabetically
        // before nearly every real table (including every WooCommerce one),
        // so by the time this method returns, the RENAME TABLE above has
        // already replaced wp_options with the SOURCE package's own copy —
        // silently overwriting whatever deployguard_last_backup_* this
        // method itself wrote before the loop started. The caller re-applies
        // these exact values (not $short_tables, which can legitimately be a
        // superset of $done when some tables had nothing staged) once this
        // method returns, restoring the correct pointer under whichever
        // wp_options row is now actually live.
        return ['ok' => true, 'backup_timestamp' => $timestamp, 'tables' => $done];
    }

    /**
     * Shared abort path for swap()'s per-table loop — re-enables FK checks, records
     * whatever tables were already fully swapped before the failure (so they still
     * roll back correctly rather than being lost along with the error), and returns
     * a precise error naming the table and the exact step that failed.
     *
     * @param string[] $done  Tables already fully swapped before this failure.
     */
    private function abortSwap($wpdb, string $timestamp, array $done, string $failed_table, string $reason): array
    {
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        $this->invalidateBackupOptionCache();
        if (empty($done)) {
            // Nothing was actually swapped before this failure — the live
            // site is untouched, so there is genuinely nothing to roll back
            // to. Clearing the pointer entirely (rather than leaving the
            // timestamp/mode this method's caller already wrote before the
            // loop started, with an empty table list) avoids
            // hasPendingBackup() reporting a rollback is available when
            // rollback() itself would find nothing to act on.
            $this->clearBackupOptions();
        } else {
            update_option('deployguard_last_backup_tables', $done, false);
            ImportHistory::record($timestamp, time(), 'swap', $done);
        }
        // Same 'options' sorts before WooCommerce's tables issue as the success
        // path above applies here too — an abort triggered by a table that sorts
        // after 'options' (which covers nearly everything, WooCommerce's tables
        // included) has already had wp_options replaced by the SOURCE package's
        // copy, so even the update_option() call above landed in the wrong row.
        // Returning $timestamp/$done lets the caller re-apply the full trio of
        // pointer options under whichever wp_options is now live — but only
        // when $done isn't empty; ImportManager's re-apply would otherwise
        // immediately undo the clearBackupOptions() call above by writing the
        // pointer straight back (isset() on these two keys is exactly what it
        // gates on).
        $result = [
            'error' => 'Swap aborted while processing "' . $failed_table . '": ' . $reason . '.'
                . (empty($done) ? ' No live tables were changed.' : ' Already swapped before the failure: ' . implode(', ', $done) . '.'),
        ];
        if (!empty($done)) {
            $result['backup_timestamp'] = $timestamp;
            $result['tables']           = $done;
        }
        return $result;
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
     * Rollback is driven from two sources, not one: the dgrd_bak_ table
     * supplies the ORIGINAL content of rows that already existed, and the
     * retained dgrd_tmp_ table (see the per-table loop's own comment on why
     * it's no longer dropped after a successful merge) supplies the complete
     * set of IDs this import touched — including rows it created, which
     * appear in no backup by definition. Both are needed for a rollback that
     * actually removes new content instead of only reverting changed content.
     *
     * @param string[] $tables  Short table names without DB prefix
     */
    public function upsert(array $tables): array
    {
        global $wpdb;
        if (!ServerLimits::raiseTimeLimit(300)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[DEPLOYGUARD] upsert(): host refused to raise max_execution_time; proceeding with the existing limit');
        }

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

        // Claims every dgrd_tmp_* table now in the database as this run's own
        // (see the option's invariant in invalidateStagedTables()'s own
        // docblock). Written here, before the merge loop, for the same reason
        // the three pointer options above are: a mid-loop fatal must still
        // leave a pending backup whose staging tables are known-good, not an
        // unmarked one that silently degrades to a bak-only rollback.
        update_option('deployguard_last_backup_staging_intact', true, false);

        // Recorded here too, not just at the end — ImportHistory::record() with
        // the same $id (the timestamp) replaces rather than duplicates, so the
        // final call below still refines this down to $touched on success. Without
        // this, a mid-loop PHP fatal/timeout (which never reaches that final call,
        // and which abortUpsert() below can no longer be relied on alone to cover —
        // see its own updated docblock) left the pointer options set with NO
        // ImportHistory entry at all, and the Import History page's Accept/Rollback
        // UI renders solely from a 'pending' history row — so the pending backup
        // existed in the database with no way to act on it from the UI.
        ImportHistory::record($timestamp, time(), 'upsert', $tables);

        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        // Navigation Menus export/import as one complete, all-or-nothing set (no
        // per-menu picker) — so unlike ordinary post/page content, the destination's
        // ENTIRE existing menu structure should end up replaced by whatever this
        // import contains, not merged alongside it. The per-table loop below only
        // ever touches rows actually present in the incoming package; without this,
        // a menu renamed or removed on the source site is never removed here, and
        // lingers as an orphaned duplicate forever. Must run before that loop.
        //
        // Checked and aborted on failure — this used to be a void call with no way
        // to know if it worked; clearStaleMenus() only ever deletes a live row once
        // its own backup has been verified, but a mid-way failure there still means
        // the destination is left in a partially-cleared state, so the whole upsert
        // stops here rather than proceeding to merge new content on top of it.
        if (!$this->clearStaleMenus($timestamp)) {
            $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
            return ['error' => 'Import failed while clearing stale navigation menu content — the destination\'s menu tables may be left partially cleared. Check the pre-import backup tables (dgrd_bak_' . $timestamp . '_stalemenu_*) for manual recovery, and see the PHP error log for the exact query that failed.'];
        }

        foreach ($tables as $table) {
            $live = $prefix . $table;
            $tmp  = $prefix . self::TMP_PREFIX . $table;
            $bak  = $this->buildBackupTableName($table, $timestamp);

            if (!$this->helper->tableExists($tmp)) {
                // Mirrors swap()'s own equivalent WP_DEBUG log (see its "no staging
                // table" branch) — upsert() previously had no diagnostic trail at
                // all for this skip, making a mismatch between what SqlImporter
                // staged and what this expects to find here (e.g. a stale
                // opcache still running an old TMP_PREFIX value on one file but
                // not another after a direct file-copy deploy) silently look
                // identical to "this table legitimately had nothing to import."
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log("[DEPLOYGUARD] upsert(): no staging table for \"{$table}\" ({$tmp}) — skipping.");
                }
                continue;
            }

            // ensureTempTable() (SqlImporter) unconditionally creates the tmp table from the
            // live table's own schema regardless of whether the source .sql file had any rows
            // (e.g. a Selective export with no post types selected still ships a 0-byte
            // posts.sql, and the tick loop still creates dgrd_tmp_posts for it). Without
            // this check that table runs through the full backup/merge/$touched cycle as a
            // no-op and gets wrongly recorded as "touched" in Import History. Treat zero staged
            // rows the same as the tmp table not existing at all for backup/merge/$touched
            // purposes — but unlike a genuinely nonexistent table (the `continue` above,
            // which has nothing to clean up), this one really does exist on disk and must
            // still be dropped here, or it lingers permanently: nothing else in the normal
            // accept/rollback flow ever revisits a table this loop skipped over. Confirmed
            // live — a Selective Deploy with no actual term/nav/category changes left
            // dgrd_tmp_term_relationships (created empty by ensureTempTable() regardless)
            // behind indefinitely.
            if ((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $this->helper->backquote($tmp)) === 0) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log("[DEPLOYGUARD] upsert(): \"{$table}\" ({$tmp}) staged zero rows — dropping and skipping.");
                }
                $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp)}");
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

            // Both checked now — previously void, so a failed backup still let
            // mergeIntoLive() proceed with no real backup underneath it, and
            // mergeIntoLive()'s own success was inferred from $wpdb->last_error,
            // which the NEXT table's queries silently reset before the one check
            // at the end of this method ever saw it (only the last table's last
            // query was ever actually being checked).
            if (!$this->backupAffectedRows($live, $tmp, $bak, $table)) {
                return $this->abortUpsert($wpdb, $timestamp, $touched, $table,
                    "failed to create the pre-import backup for \"{$table}\" — refusing to merge into it with no way to roll back");
            }
            $merge_ok = $this->mergeIntoLive($live, $tmp, $table);

            if ($table === 'posts') {
                $diag_pre['rows_affected']    = $wpdb->rows_affected ?? 0;
                $diag_pre['last_error']       = $wpdb->last_error;
                $after_ids = $wpdb->get_col("SELECT ID FROM `{$live}` WHERE ID IN (" . implode(',', array_map('intval', $new_ids ?: [0])) . ")");
                $diag_pre['new_ids_in_live_after_replace'] = array_map('intval', $after_ids);
                $diagnostic = $diag_pre;
            }

            if (!$merge_ok) {
                // Stop here rather than continuing to merge further tables once one
                // has failed — term_relationships/postmeta etc. depend on posts/terms
                // already being correct, and continuing compounds the damage rather
                // than limiting it. Every table's tmp (including this failing one) is
                // retained through the pending window regardless of outcome now, so
                // this is no longer a special case — but it's still worth stating that
                // the FAILED table's staging data specifically survives for
                // troubleshooting, and abortUpsert() lists it in
                // deployguard_last_backup_tables so a rollback can still drive off it.
                return $this->abortUpsert($wpdb, $timestamp, $touched, $table,
                    "failed to merge it into the live site ({$wpdb->last_error})");
            }

            // The tmp table is deliberately KEPT past its merge, until this import
            // is accepted, rolled back, expired, or superseded. It is the only
            // record of which rows this import ADDED as opposed to overwrote: the
            // dgrd_bak_* table above holds only rows that already existed on live,
            // so a rollback driven from it alone restores what was overwritten but
            // silently leaves every brand-new post/term/relationship in place —
            // which is not a complete rollback. Retaining tmp is what lets
            // doRollbackUpsert() delete by the complete touched-ID set and then
            // restore just the pre-existing subset from bak, landing exactly on
            // the pre-import state.
            //
            // Cleaned up at every real exit from the pending state: commitBackup()
            // (accept/expiry) drops it, doRollbackUpsert() drops it as it consumes
            // it, ImportManager::init() drops it when a new import starts, and
            // ImportCleanupHooks' 24h sweep is the final backstop. The stale-
            // staging-table leak this drop was originally added for is closed by
            // init()'s clean slate instead, which also covers tables an aborted
            // run never reached.
            $touched[] = $table;
        }

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        // Check new IDs are still present after FK re-enable and all table merges.
        if (isset($new_ids) && !empty($new_ids)) {
            $check_ids   = implode(',', array_map('intval', $new_ids));
            $final_check = $wpdb->get_col("SELECT ID FROM `{$prefix}posts` WHERE ID IN ({$check_ids})");
            $diagnostic['new_ids_in_live_final'] = array_map('intval', $final_check);
        }

        // Refine the early, over-inclusive $tables marker down to what was
        // actually touched, now that the loop has finished successfully.
        update_option('deployguard_last_backup_tables', $touched, false);

        ImportHistory::record($timestamp, time(), 'upsert', $touched);

        return ['ok' => true, 'backup_timestamp' => $timestamp, 'diagnostic' => $diagnostic ?? null];
    }

    /**
     * Shared abort path for upsert()'s per-table loop — re-enables FK checks,
     * records whatever tables were already fully merged before the failure PLUS
     * the failing table itself (so they still roll back/accept correctly rather
     * than being lost along with the error), and returns a precise error naming
     * the table and the exact step that failed.
     *
     * Including $failed_table matters: backupAffectedRows() already creates that
     * table's own dgrd_bak_* backup BEFORE mergeIntoLive() runs, so a merge
     * failure still leaves a real backup table on disk — previously excluded
     * from deployguard_last_backup_tables here, so nothing could ever find it
     * again (commitBackup() wouldn't drop it, doRollbackUpsert() wouldn't
     * restore from it). Harmless to include even when backupAffectedRows()
     * itself was what failed (no real bak table exists in that case) —
     * doRollbackUpsert()/commitBackup() already tolerate a listed table with no
     * actual bak/tmp present.
     *
     * Always calls ImportHistory::record() now (previously skipped when $touched
     * was empty) — $tracked below is never empty, it always contains at least
     * $failed_table, so there is always something for the Accept/Rollback UI to
     * act on rather than a pending backup with no visible history entry.
     *
     * @param string[] $touched  Tables already fully merged before this failure.
     */
    private function abortUpsert($wpdb, string $timestamp, array $touched, string $failed_table, string $reason): array
    {
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        $tracked = array_values(array_unique(array_merge($touched, [$failed_table])));
        update_option('deployguard_last_backup_tables', $tracked, false);
        ImportHistory::record($timestamp, time(), 'upsert', $tracked);
        return ['error' => 'Import aborted while processing "' . $failed_table . '": ' . $reason . '.'
            . (empty($touched) ? ' No live tables were changed.' : ' Already merged before the failure: ' . implode(', ', $touched) . '.')];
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

        // Keyed on $timestamp alone — see commitBackup()'s identical fix and its
        // own comment for why an empty $tables list is a real, valid pending
        // state (e.g. a settings/media/plugin-files-only Selective Deploy), not
        // "no rollback point found". doRollbackUpsert()/doRollbackSwap() already
        // handle an empty $tables list fine (their per-table loops simply do
        // nothing), still reaching clearBackupOptions() and reporting success.
        if (!$timestamp) {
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
     * Finalize the currently pending backup: drop its bak table(s) and staging
     * table(s), clear the pointer + snapshot options, and log the outcome.
     * Accept, 24h auto-expiry, and a new import superseding an unresolved
     * older one are all this same operation, distinguished only by $reason.
     *
     * Whether it's safe to also drop dgrd_tmp_* tables here depends entirely
     * on $reason, and that safety condition is exactly what
     * deployguard_last_backup_staging_intact means — see
     * TableSwapper::invalidateStagedTables()'s own docblock for the invariant.
     * dgrd_tmp_{table} names are NOT timestamp-namespaced — the same name is
     * reused by every import run — and this method's 'superseded' call site is
     * the FIRST line of swap()/upsert(), by which point the CURRENT import's
     * own tick loop has already staged fresh data into those very names. An
     * unconditional drop here would destroy that in-flight import moments
     * before it merges. The marker is absent in exactly that case:
     * ImportManager::init() deletes it before this run stages anything, so
     * 'superseded' can never reach the drop below, while 'accepted' (the
     * Accept button) and 'expired' (the hourly cron, 24h+ later) only ever run
     * with no import concurrently staging, so the marker is still present and
     * the drop is safe. Solved structurally here rather than by asking every
     * caller to know which reason values are safe.
     *
     * @param string $reason 'accepted'|'expired'|'superseded'
     */
    public function commitBackup(string $reason): array
    {
        global $wpdb;

        $timestamp = get_option('deployguard_last_backup_timestamp', '');
        $tables    = get_option('deployguard_last_backup_tables', []);

        // Keyed on $timestamp ALONE, not "$timestamp AND $tables non-empty" — a
        // real pending backup can legitimately have an empty $tables list (e.g.
        // a Selective Deploy of settings/plugin-files/media only, which never
        // touches any per-table tmp/bak tables at all). The old empty($tables)
        // check made THIS method return early before ever reaching
        // dropStaleMenuBackups()/clearBackupOptions()/ImportHistory::resolve()
        // below — permanently stranding the pending pointer options, any stale-
        // menu backup tables, and the ImportHistory row at 'pending' forever
        // (the hourly cron's expireStalePendingBackup() calls this exact method
        // with the exact same guard, so it could never self-heal either). The
        // foreach loop right below already does nothing useful for an empty
        // $tables list, which is the only thing that check was ever protecting.
        if (!$timestamp) {
            return ['ok' => true, 'noop' => true];
        }

        foreach ($tables as $table) {
            $bak = $this->buildBackupTableName($table, $timestamp);
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($bak)}");
        }

        $this->dropStaleMenuBackups($timestamp);

        // Drop this run's staging tables now that its outcome is settled —
        // they exist purely so doRollbackUpsert() can identify (and remove)
        // the rows this import ADDED, and a committed backup is never rolled
        // back. Gated on the marker — see this method's own docblock for why
        // that gate is exactly what makes the drop safe for every $reason
        // that can actually reach this point.
        if (get_option('deployguard_last_backup_staging_intact', false)) {
            $this->dropAllStagingTables();
        }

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
     * into dedicated `dgrd_bak_{timestamp}_stalemenu_*` tables (a distinct
     * naming suffix so these never collide with the regular per-run backup tables
     * for the same tables), then deletes them from live. The existing per-table
     * merge loop in upsert() then runs unchanged and populates the fresh tmp
     * content into what's now empty space, with nothing old left behind.
     *
     * A no-op whenever this import doesn't touch menus at all (no
     * dgrd_tmp_term_taxonomy table, or it has no nav_menu row) — every other
     * selective import is completely unaffected.
     *
     * @param string $timestamp Same run timestamp upsert() uses for its own
     *                          regular backup tables, so the two stay associated.
     */
    /**
     * Returns whether every table's backup+delete succeeded. Aborts at the first
     * failing table rather than continuing through the rest — same posture as
     * swap()/upsert() — so a failure stops compounding rather than silently
     * leaving some menu tables cleared with no way to restore them. Whatever
     * backup tables WERE created before a failure are still tracked (the
     * has_stale_menus option is set as soon as the first one succeeds, not only
     * on full success) so they're never orphaned/untracked even if the overall
     * call fails partway.
     */
    private function clearStaleMenus(string $timestamp): bool
    {
        global $wpdb;
        $prefix        = $wpdb->prefix;
        $tmp_tt        = $prefix . self::TMP_PREFIX . 'term_taxonomy';

        if (!$this->helper->tableExists($tmp_tt)) {
            return true;
        }
        $has_menu_content = (bool) $wpdb->get_var(
            "SELECT 1 FROM {$this->helper->backquote($tmp_tt)} WHERE `taxonomy` = 'nav_menu' LIMIT 1"
        );
        if (!$has_menu_content) {
            return true;
        }

        // Resolved to literal ID lists UP FRONT, not live subqueries against wp_posts/
        // wp_term_taxonomy — backupAndDeleteRows() below deletes rows as it goes, so a
        // subquery re-evaluated on a later call (e.g. postmeta's, run after posts'
        // nav_menu_item rows are already gone) would silently match nothing.
        $menu_item_ids = $wpdb->get_col("SELECT `ID` FROM `{$prefix}posts` WHERE `post_type` = 'nav_menu_item'");
        $menu_term_ids = $wpdb->get_col("SELECT `term_id` FROM `{$prefix}term_taxonomy` WHERE `taxonomy` = 'nav_menu'");

        $item_ids_sql = implode(',', array_map('intval', $menu_item_ids ?: [0]));
        $term_ids_sql = implode(',', array_map('intval', $menu_term_ids ?: [0]));

        $steps = [
            [$prefix . 'postmeta',           $this->buildBackupTableName('stalemenu_postmeta', $timestamp),           "`post_id` IN ({$item_ids_sql})"],
            [$prefix . 'term_relationships', $this->buildBackupTableName('stalemenu_term_relationships', $timestamp), "`object_id` IN ({$item_ids_sql})"],
            [$prefix . 'posts',              $this->buildBackupTableName('stalemenu_posts', $timestamp),              "`post_type` = 'nav_menu_item'"],
            [$prefix . 'terms',              $this->buildBackupTableName('stalemenu_terms', $timestamp),              "`term_id` IN ({$term_ids_sql})"],
            [$prefix . 'term_taxonomy',      $this->buildBackupTableName('stalemenu_term_taxonomy', $timestamp),      "`taxonomy` = 'nav_menu'"],
        ];

        $any_succeeded = false;
        foreach ($steps as [$live, $bak, $where]) {
            if (!$this->backupAndDeleteRows($live, $bak, $where)) {
                if ($any_succeeded) {
                    update_option('deployguard_last_backup_has_stale_menus', true, false);
                }
                return false;
            }
            $any_succeeded = true;
        }

        update_option('deployguard_last_backup_has_stale_menus', true, false);
        return true;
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

        foreach (['postmeta', 'term_relationships', 'posts', 'terms', 'term_taxonomy'] as $short) {
            $bak = $this->buildBackupTableName('stalemenu_' . $short, $timestamp);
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
    /**
     * Returns whether it's safe to consider $live's matching rows handled — true
     * if there's nothing to do (no live table) or the backup+delete both
     * succeeded; false if a live table exists but its backup could not be
     * created/populated. The DELETE is now gated on the backup actually
     * succeeding — previously it ran unconditionally regardless of whether the
     * preceding CREATE/INSERT (return values ignored) had worked, so a failed
     * backup still let the matching live rows (e.g. this plugin's own stale
     * nav-menu cleanup) be deleted with nothing to restore them from.
     */
    private function backupAndDeleteRows(string $live, string $bak, string $where): bool
    {
        global $wpdb;

        if (!$this->helper->tableExists($live)) {
            return true;
        }
        $create = $this->helper->getCreateStatement($live);
        if (!$create) {
            return false;
        }

        $create_bak = $this->helper->stripForeignKeyConstraints(str_replace(
            $this->helper->backquote($live),
            $this->helper->backquote($bak),
            $create
        ));
        if ($wpdb->query($create_bak) === false) {
            return false;
        }
        if ($wpdb->query(
            "INSERT INTO {$this->helper->backquote($bak)} SELECT * FROM {$this->helper->backquote($live)} WHERE {$where}"
        ) === false) {
            return false;
        }
        return $wpdb->query("DELETE FROM {$this->helper->backquote($live)} WHERE {$where}") !== false;
    }

    /**
     * Copy the live rows that will be overwritten into a backup table.
     * Only the affected rows are backed up, not the whole table.
     *
     * Returns whether this succeeded — a live table that doesn't exist yet is
     * vacuously true (nothing to back up, mergeIntoLive() can proceed safely).
     * A live table that DOES exist but whose backup couldn't be created/
     * populated returns false, so upsert() can refuse to merge into it rather
     * than proceeding with no way to roll back — previously this was void and
     * a failed CREATE/INSERT here (return values ignored) still let the merge
     * go ahead with no real backup underneath it.
     */
    private function backupAffectedRows(string $live, string $tmp, string $bak, string $short): bool
    {
        global $wpdb;

        if (!$this->helper->tableExists($live)) {
            return true;
        }

        $create = $this->helper->getCreateStatement($live);
        if (!$create) {
            return false;
        }

        $create_bak = $this->helper->stripForeignKeyConstraints(str_replace(
            $this->helper->backquote($live),
            $this->helper->backquote($bak),
            $create
        ));
        if ($wpdb->query($create_bak) === false) {
            return false;
        }

        $where = $this->affectedRowsWhere($tmp, $short);
        if ($where && $wpdb->query(
            "INSERT INTO {$this->helper->backquote($bak)} SELECT * FROM {$this->helper->backquote($live)} WHERE {$where}"
        ) === false) {
            return false;
        }

        return true;
    }

    /**
     * Merge rows from the tmp table into the live table. Returns whether every
     * query involved actually succeeded — previously this was void and callers
     * inferred success from $wpdb->last_error, which a LATER table's queries
     * silently reset (wpdb::flush() clears it on every call), so only the very
     * last query of the very last table was ever actually checked.
     *
     * The DELETE-then-INSERT tables (postmeta/termmeta/term_relationships) are
     * wrapped in a real transaction so a failed INSERT rolls back its own
     * DELETE instead of leaving live rows deleted with nothing to replace them
     * — this only protects tables using a transactional storage engine
     * (InnoDB, WordPress's own default since 5.5); on MyISAM, START
     * TRANSACTION/COMMIT/ROLLBACK are silent no-ops and the failure is still
     * detected and reported via the return value, just without the automatic
     * undo.
     */
    private function mergeIntoLive(string $live, string $tmp, string $short): bool
    {
        global $wpdb;
        $lq = $this->helper->backquote($live);
        $tq = $this->helper->backquote($tmp);

        switch ($short) {
            case 'postmeta':
                // `meta_id` is auto-increment on live; staging values are meaningless here.
                // Wipe all meta for the affected post_ids and re-insert without meta_id so
                // MySQL assigns fresh IDs — prevents any risk of collision.
                $wpdb->query('START TRANSACTION');
                $ok = $wpdb->query("DELETE FROM {$lq} WHERE `post_id` IN (SELECT DISTINCT `post_id` FROM {$tq})") !== false
                   && $wpdb->query("INSERT INTO {$lq} (`post_id`, `meta_key`, `meta_value`) SELECT `post_id`, `meta_key`, `meta_value` FROM {$tq}") !== false;
                $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
                return $ok;

            case 'termmeta':
                // Same reasoning as postmeta above — `meta_id` is auto-increment on live.
                $wpdb->query('START TRANSACTION');
                $ok = $wpdb->query("DELETE FROM {$lq} WHERE `term_id` IN (SELECT DISTINCT `term_id` FROM {$tq})") !== false
                   && $wpdb->query("INSERT INTO {$lq} (`term_id`, `meta_key`, `meta_value`) SELECT `term_id`, `meta_key`, `meta_value` FROM {$tq}") !== false;
                $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
                return $ok;

            case 'term_relationships':
                // Composite PK (object_id, term_taxonomy_id). REPLACE only removes exact PK
                // matches, so a nav item that changed its taxonomy assignment would end up
                // with both old and new relationships. DELETE + INSERT gives a clean slate per
                // object_id, matching staging exactly.
                $wpdb->query('START TRANSACTION');
                $ok = $wpdb->query("DELETE FROM {$lq} WHERE `object_id` IN (SELECT DISTINCT `object_id` FROM {$tq})") !== false
                   && $wpdb->query("INSERT INTO {$lq} SELECT * FROM {$tq}") !== false;
                $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
                return $ok;

            default:
                // posts, terms, term_taxonomy: single PK — REPLACE handles insert-or-update.
                return $wpdb->query("REPLACE INTO {$lq} SELECT * FROM {$tq}") !== false;
        }
    }

    /**
     * Build a WHERE clause that selects the live rows affected by the given tmp table.
     * $tmp is the unquoted full table name (prefix + dgrd_tmp_ + short).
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

        $restored = [];
        $skipped  = [];
        foreach ($tables as $table) {
            $live_table   = $prefix . $table;
            $backup_table = $this->buildBackupTableName($table, $timestamp);

            if (!$this->helper->tableExists($backup_table)) {
                // No backup for this table means it was never actually
                // protected (e.g. swap() aborted before reaching it, or its
                // own backup CREATE failed for an as-yet-unknown reason) —
                // tracked and surfaced below rather than a bare `continue`
                // silently making a partial rollback look identical to a
                // complete one.
                $skipped[] = $table;
                continue;
            }

            // Both checked now — this had NO error checking at all previously
            // (unlike doRollbackUpsert(), which checks once at the end). A DROP
            // failure is recoverable (the live table is untouched, its backup
            // still exists) — stop and report it without touching anything else.
            // A RENAME failure AFTER a successful DROP is the dangerous case: the
            // live table is already gone and its backup exists but isn't in
            // place — that must be called out explicitly, not folded into a
            // generic error, and clearBackupOptions() must NOT run so the
            // pointer to that orphaned backup table survives for manual recovery.
            if ($wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($live_table)}") === false) {
                $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
                return ['error' => 'Rollback aborted: failed to drop the current "' . $table . '" table before restoring its backup ('
                    . $wpdb->last_error . '). Already restored before the failure: ' . (empty($restored) ? 'none' : implode(', ', $restored)) . '.'];
            }
            if ($wpdb->query("RENAME TABLE {$this->helper->backquote($backup_table)} TO {$this->helper->backquote($live_table)}") === false) {
                $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
                return ['error' => 'Rollback aborted: the current "' . $table . '" table was dropped but renaming its backup ("' . $backup_table
                    . '") into place failed (' . $wpdb->last_error . ') — that backup table still exists and needs manual recovery ('
                    . 'RENAME TABLE ' . $backup_table . ' TO ' . $live_table . '). Already restored before the failure: '
                    . (empty($restored) ? 'none' : implode(', ', $restored)) . '.'];
            }
            $restored[] = $table;
        }

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
        $this->clearBackupOptions();
        $result = ['ok' => true];
        if (!empty($skipped)) {
            // Not an error — the tables that WERE backed up are still fully
            // rolled back — but a caller/UI showing an unqualified "success"
            // here would be indistinguishable from a complete rollback,
            // which is exactly the failure mode this is meant to prevent.
            $result['skipped'] = $skipped;
            $result['warning'] = 'Rollback completed, but no backup existed for: ' . implode(', ', $skipped)
                . ' — that data was NOT reverted.';
        }
        return $result;
    }

    /**
     * Every DELETE/INSERT/DROP below is checked individually — previously this
     * method ran them all unconditionally and relied on a single
     * `$wpdb->last_error` check at the very end, but `$wpdb->query()` calls
     * `flush()` internally, which resets `last_error` on every single call. That
     * end-of-method check could therefore only ever see the LAST query's error
     * (the final table's DROP, or restoreStaleMenus()'s own last query) — a
     * failed restoring INSERT for an EARLIER table was silently overwritten by
     * later successful queries, and the very next line still DROPped that
     * table's only backup regardless. The net effect: a real restore failure
     * could delete the live rows, destroy the one backup that could have
     * recovered them, and still return ['ok' => true]. Fixed by checking each
     * query's own return value and never DROPping a backup until its restoring
     * INSERT is confirmed to have actually succeeded.
     */
    private function doRollbackUpsert(array $tables, string $timestamp): array
    {
        global $wpdb;
        $prefix  = $wpdb->prefix;
        $skipped = [];
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0');

        // Presence of a dgrd_tmp_ table is NOT proof it belongs to THIS backup
        // — the names are shared by every import run. A newer import that
        // started (and was then cancelled or abandoned) before this rollback
        // was clicked will have refilled these same tables with ITS rows;
        // driving the DELETE below off those would remove live rows this
        // backup never touched. ImportManager::init() deletes this marker the
        // moment any new import begins (see invalidateStagedTables()), so it's
        // present only while the tmp tables really are still this run's.
        $staging_intact = (bool) get_option('deployguard_last_backup_staging_intact', false);

        foreach ($tables as $table) {
            $live = $prefix . $table;
            $tmp  = $prefix . self::TMP_PREFIX . $table;
            $bak  = $this->buildBackupTableName($table, $timestamp);

            $has_tmp = $staging_intact && $this->helper->tableExists($tmp);
            $has_bak = $this->helper->tableExists($bak);

            if (!$has_tmp && !$has_bak) {
                // Tracked and surfaced as a warning below (mirrors
                // doRollbackSwap()'s own $skipped handling) — previously silent,
                // so a rollback could skip half its tables and still report
                // unqualified success.
                $skipped[] = $table;
                continue;
            }

            // Prefer tmp as the reference for which rows to remove — while it's
            // confirmed ours (staging_intact), it holds the COMPLETE set of IDs
            // this import touched, including rows that were NEW (absent from any
            // backup by definition) — this is what makes the rollback actually
            // remove brand-new content instead of only reverting overwritten
            // content. Fall back to bak whenever tmp isn't both present AND
            // confirmed ours (a newer import started and either refilled it with
            // its own data, or this backup's own upsert() never got the chance
            // to retain it) — in that degraded case new rows can't be identified
            // and won't be removed, only overwritten rows are restored.
            $ref   = $has_tmp ? $tmp : $bak;
            $where = $this->affectedRowsWhere($ref, $table);
            if ($where && $wpdb->query("DELETE FROM {$this->helper->backquote($live)} WHERE {$where}") === false) {
                $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
                return ['error' => 'Rollback aborted while restoring "' . $table . '": failed to remove its current rows ('
                    . $wpdb->last_error . '). Nothing for this table was dropped — its backup is still available for manual recovery.'];
            }

            if ($has_bak) {
                if ($wpdb->query("INSERT INTO {$this->helper->backquote($live)} SELECT * FROM {$this->helper->backquote($bak)}") === false) {
                    $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
                    return ['error' => 'Rollback aborted while restoring "' . $table . '": failed to insert its backed-up rows back into the live table ('
                        . $wpdb->last_error . '). Its backup table (' . $bak . ') was NOT dropped — check it for manual recovery.'];
                }
                // Only drop the backup now that its rows are confirmed restored.
                $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($bak)}");
            }

            if ($has_tmp) {
                $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($tmp)}");
            }
        }

        // Nav menu content is a fully separate, non-overlapping ID space from the
        // per-table loop above (which only ever restores rows whose ID also exists
        // in $bak/$tmp — it can never remove a brand-new menu clearStaleMenus()
        // never touched, since menus aren't in $tables' per-table backup at all).
        // Runs independently, after that loop, still inside the same FK-checks-off
        // window. Now returns its own success/error rather than relying on the
        // same stale-last_error pattern this method itself used to have.
        $menu_result = $this->restoreStaleMenus($timestamp);

        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        if (!$menu_result['ok']) {
            return ['error' => $menu_result['error']];
        }

        // Catches staging tables the loop above never consumed — an aborted
        // upsert() stops at its first failing table, but the SQL tick phase
        // had already staged every table before it ran, so tables past the
        // failure point are absent from deployguard_last_backup_tables and
        // would otherwise linger until the 24h cron sweep. Same marker gate as
        // commitBackup()'s, for the same reason.
        if ($staging_intact) {
            $this->dropAllStagingTables();
        }

        $this->clearBackupOptions();

        $result = ['ok' => true];
        if (!empty($skipped)) {
            $result['warning'] = 'Rollback completed, but no backup existed for: ' . implode(', ', $skipped)
                . ' — that data was NOT reverted.';
        }
        return $result;
    }

    /**
     * Undo clearStaleMenus(): remove whatever nav_menu_item posts/postmeta/
     * term_relationships/nav_menu terms/term_taxonomy exist on live RIGHT NOW
     * (re-queried fresh, not from any tmp/bak reference — this is what actually
     * removes the NEW menu content the import added, not just whatever happens
     * to overlap an ID also present in a backup table), then restores everything
     * from the five `_stalemenu_` tables clearStaleMenus() created and drops them.
     *
     * No-op (returns ok) if this import's backup never touched menus (option not
     * set). Returns ['ok' => bool, 'error'? => string] rather than void — see
     * doRollbackUpsert()'s own docblock for why an unchecked void return here
     * was part of the same stale-last_error bug.
     */
    private function restoreStaleMenus(string $timestamp): array
    {
        if (!get_option('deployguard_last_backup_has_stale_menus', false)) {
            return ['ok' => true];
        }

        global $wpdb;
        $prefix = $wpdb->prefix;

        $menu_item_ids = $wpdb->get_col("SELECT `ID` FROM `{$prefix}posts` WHERE `post_type` = 'nav_menu_item'");
        $menu_term_ids = $wpdb->get_col("SELECT `term_id` FROM `{$prefix}term_taxonomy` WHERE `taxonomy` = 'nav_menu'");

        $item_ids_sql = implode(',', array_map('intval', $menu_item_ids ?: [0]));
        $term_ids_sql = implode(',', array_map('intval', $menu_term_ids ?: [0]));

        $deletes = [
            'postmeta'           => "DELETE FROM `{$prefix}postmeta` WHERE `post_id` IN ({$item_ids_sql})",
            'term_relationships' => "DELETE FROM `{$prefix}term_relationships` WHERE `object_id` IN ({$item_ids_sql})",
            'posts'              => "DELETE FROM `{$prefix}posts` WHERE `post_type` = 'nav_menu_item'",
            'terms'              => "DELETE FROM `{$prefix}terms` WHERE `term_id` IN ({$term_ids_sql})",
            'term_taxonomy'      => "DELETE FROM `{$prefix}term_taxonomy` WHERE `taxonomy` = 'nav_menu'",
        ];

        // Previously every DELETE/INSERT/DROP below ran unconditionally (only
        // gated on whether that table's backup exists at all) — now each query
        // is checked, and a backup is never dropped until its restoring INSERT
        // is confirmed to have succeeded, matching the per-table loop above.
        // Stops at the first failure (rather than continuing to the next table)
        // so a partial nav-menu restore is reported precisely instead of masked
        // by whatever query happens to run last.
        foreach ($deletes as $short => $delete_sql) {
            $bak = $this->buildBackupTableName('stalemenu_' . $short, $timestamp);
            if (!$this->helper->tableExists($bak)) {
                continue;
            }
            if ($wpdb->query($delete_sql) === false) {
                return ['ok' => false, 'error' => 'Rollback aborted while restoring stale navigation menu content: failed to clear current "'
                    . $short . '" rows (' . $wpdb->last_error . '). Its backup table (' . $bak . ') was NOT dropped.'];
            }
            if ($wpdb->query("INSERT INTO {$this->helper->backquote($prefix . $short)} SELECT * FROM {$this->helper->backquote($bak)}") === false) {
                return ['ok' => false, 'error' => 'Rollback aborted while restoring stale navigation menu content: failed to restore backed-up "'
                    . $short . '" rows (' . $wpdb->last_error . '). Its backup table (' . $bak . ') was NOT dropped — check it for manual recovery.'];
            }
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($bak)}");
        }

        delete_option('deployguard_last_backup_has_stale_menus');
        return ['ok' => true];
    }

    /**
     * Every deployguard_last_backup_* pointer, in one place — matches
     * uninstall.php's own reasoning for switching to a prefix match there
     * (its own comment: this list "had already silently missed
     * has_stale_menus ... and would otherwise need editing again each time
     * a new one is added"). has_stale_menus is ALSO already cleared by
     * dropStaleMenuBackups()/restoreStaleMenus() on every call site that
     * reaches them before calling this method — this is deliberate belt-
     * and-suspenders, not a sign those two don't already do their job: a
     * future call site that reaches clearBackupOptions() WITHOUT going
     * through either of those first (found as a latent, currently-harmless
     * gap — dropStaleMenuBackups()/restoreStaleMenus() both already gate on
     * tableExists() before touching anything, so a stale flag alone can't
     * cause damage — during the same live investigation that found and
     * fixed the term/post cache-invalidation bug elsewhere in this
     * session's ImportManager.php changes) would otherwise leave this one
     * flag behind indefinitely, pointing at a timestamp that's no longer
     * meaningful.
     */
    private function clearBackupOptions(): void
    {
        delete_option('deployguard_last_backup_timestamp');
        delete_option('deployguard_last_backup_tables');
        delete_option('deployguard_last_backup_mode');
        delete_option('deployguard_last_backup_staging_intact');
        delete_option('deployguard_last_backup_has_stale_menus');
    }

    /**
     * Drop every dgrd_tmp_* staging table and surrender any claim the
     * currently-pending backup had on them. Called by ImportManager::init() at
     * the very start of a new DB-staging import, before anything is staged.
     *
     * Deliberately does NOT resolve the pending backup itself (no
     * commitBackup() call here): a new import that's later cancelled or
     * abandoned should not silently destroy the previous import's ability to
     * roll back. What it DOES cost that import is rollback precision — without
     * its own tmp tables, doRollbackUpsert() falls back to restoring the rows
     * it overwrote and cannot remove the rows it added. That degradation is
     * pre-existing and unavoidable while tmp names are shared: SqlImporter::
     * ensureTempTable() would have dropped and refilled those same tables a few
     * ticks later anyway. Making it explicit here (rather than letting it
     * happen table-by-table as a side effect) is what lets doRollbackUpsert()
     * tell "this tmp table is mine" from "this tmp table is someone else's".
     *
     * Order matters: the marker goes first. A fatal between the two statements
     * then leaves the SAFE state (no marker, tables possibly still present ->
     * rollback degrades to bak-only) rather than the dangerous one (marker
     * still vouching for tables a new import is about to refill).
     */
    public function invalidateStagedTables(): void
    {
        delete_option('deployguard_last_backup_staging_intact');
        $this->dropAllStagingTables();
    }

    /**
     * Drop every {prefix}dgrd_tmp_* table in the database. Only ever called
     * where the caller has already established that no import is concurrently
     * staging into them — i.e. from invalidateStagedTables() (before this job
     * stages anything) or from a commit/rollback whose
     * deployguard_last_backup_staging_intact marker is still present (which,
     * by that option's own invariant, means no newer import has started).
     * Scans rather than rebuilding names from deployguard_last_backup_tables,
     * so it also catches tables an aborted upsert() never reached — its loop
     * stops at the first failing table, but the SQL tick phase had already
     * staged every table before it ever ran.
     */
    private function dropAllStagingTables(): void
    {
        global $wpdb;
        $like   = $wpdb->esc_like($wpdb->prefix . self::TMP_PREFIX) . '%';
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
        foreach ($tables as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$this->helper->backquote($table)}");
        }
    }

    /**
     * Clears the WP object cache entry for every option this class writes
     * around a Full Restore's own wp_options swap. update_option() caches a
     * non-autoloaded option under its own key in the 'options' cache group —
     * a plain DROP TABLE + RENAME TABLE (the mechanism swap() itself uses to
     * replace wp_options wholesale) never touches that cache, since it's DDL,
     * not a WordPress-API write. Without this, every update_option() call
     * AFTER the swap loop — this method's own ImportHistory::record() below,
     * and ImportManager's later re-application of the rollback pointer using
     * this call's own return value — reads back the STALE cached value from
     * the table that no longer exists: if the new value happens to match, WP
     * silently skips the write entirely ($old_value === $value short-circuit);
     * if it differs, $wpdb->update() runs against the option_name in the
     * NEW (just-swapped-in, source-package's) wp_options, matches zero rows,
     * and update_option() gives up rather than falling back to add_option()
     * (that fallback is only reached when get_option() itself returns false,
     * which the stale cache prevents). Net effect without this fix: every
     * Full Restore silently ends with no rollback point at all, regardless
     * of whether the swap itself succeeded — confirmed by reproducing this
     * exact sequence.
     */
    private function invalidateBackupOptionCache(): void
    {
        foreach ([
            'deployguard_last_backup_timestamp',
            'deployguard_last_backup_tables',
            'deployguard_last_backup_mode',
            'deployguard_last_backup_staging_intact',
            'deployguard_import_history',
        ] as $option_name) {
            wp_cache_delete($option_name, 'options');
        }
    }
}
