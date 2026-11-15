<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

use DeployGuard\AutoBackup\AutoBackupRetention;
use DeployGuard\Export\ExportState;

/**
 * Hourly backstop for the accept/rollback lifecycle: auto-accepts a pending
 * import backup after 24h with no user decision, and sweeps any orphaned
 * dgrd_bak_* / dgrd_tmp_* tables that ended up untracked by the
 * deployguard_last_backup_* options (e.g. left behind by a bug, a crashed
 * request, or an older plugin version predating this cleanup). Also runs
 * ExportState's and ImportState's own cleanup() methods — both existed but
 * neither was ever wired into anything before this class: confirmed live on
 * mytest/improv, 27 lingering deployguard_export_state_* options had
 * accumulated on each site with no expiry ever actually applied.
 * ImportState::cleanup() was added alongside ExportState's wiring to close
 * the same gap on the import side (it had no cleanup() at all until then).
 * Also runs AutoBackupRetention::sweep(), which deletes automatic backup
 * packages older than the admin-configured retention period (disabled/no-op
 * by default) — never touches manual backups or regular exports.
 *
 * Direct SHOW TABLES/DROP TABLE queries throughout — sweeping orphaned
 * dgrd_bak_ / dgrd_tmp_ staging tables is inherently schema-
 * level maintenance with no WP_Query/dbDelta() equivalent. Table names come
 * from $wpdb->prefix plus this plugin's own hardcoded TableSwapper::
 * TMP_PREFIX/BACKUP_PREFIX constants (never external input) or, for the
 * DROP itself, straight from a prior SHOW TABLES LIKE result — i.e. a name
 * MySQL itself just reported as an existing table, not attacker-influenced.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class ImportCleanupHooks
{
    const CRON_HOOK      = 'deployguard_import_cleanup';
    const EXPIRY_SECONDS = DAY_IN_SECONDS;

    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'sweep']);
    }

    public function sweep(): void
    {
        $this->expireStalePendingBackup();
        $this->sweepOrphanedTables();
        ExportState::cleanup();
        ExportState::cleanupOrphanedFiles();
        ImportState::cleanup();
        AutoBackupRetention::sweep();
    }

    /**
     * Immediate (no age gate, unlike sweepOrphanedTables()'s 24h-old cron sweep)
     * cleanup of dgrd_tmp_* / dgrd_bak_* tables — called by
     * ExportManager right before a Full Backup builds its table list, so a
     * lingering staging table from a crashed/abandoned import never sits around
     * until the next hourly cron. Only acts when there is definitively no
     * accept/rollback decision outstanding (deployguard_last_backup_timestamp
     * empty) — if one exists, these tables may still be needed for that
     * decision and must never be touched here, cron sweep or not.
     *
     * A dgrd_tmp_* table sitting alongside a live pending decision is no
     * longer itself evidence of a crash — TableSwapper::upsert() now KEEPS its
     * staging tables for the whole pending window on purpose (see its own
     * docblock), so this guard is more load-bearing than it used to be, not
     * less: it's the only thing standing between a normal, healthy pending
     * rollback and this method deleting the very data it needs.
     */
    public function sweepIfNoPendingRollback(string $releasing_job_id = ''): void
    {
        if (get_option('deployguard_last_backup_timestamp', '')) {
            return;
        }

        // An import that has staged its data but not been applied yet (it is
        // ticking, or waiting on its "Ready to apply" screen) has no pending
        // backup either, so the check above can't see it. Its tables are only
        // dropped by its own cancel ($releasing_job_id); a Full Backup or the
        // cancel of some other job leaves them alone (audit P4-H1). An owner
        // whose state has expired or gone is abandoned, and is swept.
        $owner = TableSwapper::stagingOwner();
        if ($owner !== '' && $owner !== $releasing_job_id && ImportState::load($owner)->get() !== null) {
            return;
        }
        if ($owner !== '') {
            delete_option(TableSwapper::STAGING_OWNER_OPTION);
        }

        global $wpdb;
        $prefix = $wpdb->prefix;

        foreach ([TableSwapper::TMP_PREFIX, TableSwapper::BACKUP_PREFIX] as $table_prefix) {
            $like   = $wpdb->esc_like($prefix . $table_prefix) . '%';
            $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
            foreach ($tables as $table) {
                $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            }
        }
    }

    /**
     * If the currently-tracked pending backup is >24h old, auto-accept it
     * (per the decided behaviour: expiry commits, it does not revert).
     */
    private function expireStalePendingBackup(): void
    {
        $timestamp = get_option('deployguard_last_backup_timestamp', '');
        if (!$timestamp) {
            return;
        }

        $created = \DateTime::createFromFormat('YmdHis', $timestamp);
        if (!$created) {
            return;
        }

        if (time() - $created->getTimestamp() < self::EXPIRY_SECONDS) {
            return;
        }

        (new TableSwapper())->commitBackup('expired');
    }

    /**
     * Defense-in-depth: directly scan for dgrd_bak_* / dgrd_tmp_*
     * tables older than 24h that aren't the currently-tracked pending backup
     * (which expireStalePendingBackup() above already handles), and drop them.
     */
    private function sweepOrphanedTables(): void
    {
        global $wpdb;
        $prefix = $wpdb->prefix;

        // Re-fetch — expireStalePendingBackup() may have just cleared it.
        $pending_timestamp = get_option('deployguard_last_backup_timestamp', '');

        // dgrd_tmp_* tables are no longer fleeting: TableSwapper::upsert() now
        // keeps them for the whole pending window, because they're the only
        // record of which rows an import ADDED (see its own comment). They
        // must therefore be exempted below — CREATE_TIME is stamped during the
        // tick phase, which can be far older than the backup's own timestamp
        // when an admin leaves the "Ready to apply" preview screen open
        // overnight before confirming, so the 24h age gate would otherwise
        // sweep a live, still-pending rollback point's staging tables out from
        // under it.
        $pending_tmp = [];
        if ($pending_timestamp && get_option('deployguard_last_backup_staging_intact', false)) {
            foreach ((array) get_option('deployguard_last_backup_tables', []) as $short) {
                $pending_tmp[$prefix . TableSwapper::TMP_PREFIX . $short] = true;
            }
        }

        $bak_like = $wpdb->esc_like($prefix . TableSwapper::BACKUP_PREFIX) . '%';
        $bak_tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $bak_like));

        foreach ($bak_tables as $table) {
            $short = substr($table, strlen($prefix . TableSwapper::BACKUP_PREFIX));
            if (!preg_match('/^(\d{14})_/', $short, $m)) {
                continue;
            }
            $table_timestamp = $m[1];

            if ($pending_timestamp && $table_timestamp === $pending_timestamp) {
                continue;
            }

            $created = \DateTime::createFromFormat('YmdHis', $table_timestamp);
            if (!$created || (time() - $created->getTimestamp()) < self::EXPIRY_SECONDS) {
                continue;
            }

            $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
        }

        // dgrd_tmp_* tables carry no embedded timestamp — fall back to
        // information_schema.TABLES.CREATE_TIME. Skip (never guess) if it's
        // unavailable, rather than risk dropping a tmp table an in-flight
        // import is still using — or, now that upsert() retains tmp for the
        // whole pending window, a table a resting-but-still-live rollback
        // point still needs (see $pending_tmp above, checked below).
        $tmp_like = $wpdb->esc_like($prefix . TableSwapper::TMP_PREFIX) . '%';
        $tmp_tables = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT TABLE_NAME, CREATE_TIME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s",
                $tmp_like
            )
        );

        foreach ((array) $tmp_tables as $row) {
            if (isset($pending_tmp[$row->TABLE_NAME])) {
                continue;
            }
            if (empty($row->CREATE_TIME)) {
                continue;
            }
            $created_ts = strtotime($row->CREATE_TIME);
            if (!$created_ts || (time() - $created_ts) < self::EXPIRY_SECONDS) {
                continue;
            }
            $wpdb->query("DROP TABLE IF EXISTS `{$row->TABLE_NAME}`");
        }
    }
}
