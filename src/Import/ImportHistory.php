<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Persisted, capped log of past import backup points — an audit trail
 * alongside the single-slot deployguard_last_backup_* options TableSwapper
 * actually operates on. Entries were originally written by TableSwapper only
 * (Full Restore/Selective, the only two flows that ever touch its
 * swap()/upsert() — 'mode' there is 'swap'|'upsert', a rollback-mechanism
 * label, not a package type). Plugin/Theme/Core Backup restores never went
 * through TableSwapper (pure file copies, no database change) and so were
 * never recorded here at all until ImportManager::recordBackupRestoreHistory()
 * started calling record() directly for those, passing the real package type
 * ('plugin_backup'/'theme_backup'/'core_backup', matching the vocabulary
 * ExportManager/PackageAjax already use) as $mode instead.
 *
 * The single error_log() call (resolve() failing to find an entry) is
 * WP_DEBUG-gated diagnostic logging, not something left in by accident.
 */
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log
class ImportHistory
{
    const OPTION = 'deployguard_import_history';
    const CAP    = 50;

    /**
     * Record a newly-created backup/restore entry.
     *
     * @param string      $id          The YmdHis backup timestamp — unique key.
     * @param int         $timestamp   Unix time the backup was created.
     * @param string      $mode        'swap'|'upsert' (TableSwapper's own two flows) or
     *                                 'plugin_backup'|'theme_backup'|'core_backup' (file-only
     *                                 restores — see class docblock).
     * @param string[]    $tables      Short table names affected — empty for file-only restores.
     * @param string      $status      Default 'pending' (Full Restore/Selective, awaiting an
     *                                 accept/rollback decision). File-only restores have no such
     *                                 decision to make, so ImportManager passes 'restored' —
     *                                 already resolved at creation time.
     * @param int|null    $resolved_at Set together with a non-'pending' $status.
     * @param string|null $reason      Set together with a non-'pending' $status.
     * @param string[]    $subjects    Display names of what was restored (plugin/theme names,
     *                                 core directories) — empty for table-based restores, which
     *                                 use $tables for the equivalent detail instead.
     * @param string      $package_name The restored package's filename, when known at record()
     *                                 time (plugin/theme/core restores, called directly by
     *                                 ImportManager). Full Restore/Selective don't know it here
     *                                 — TableSwapper calls record() without this context — so
     *                                 ImportManager patches it in afterward via attachPackageName().
     */
    public static function record(
        string $id,
        int $timestamp,
        string $mode,
        array $tables,
        string $status = 'pending',
        ?int $resolved_at = null,
        ?string $reason = null,
        array $subjects = [],
        string $package_name = ''
    ): void {
        $entries = self::all();
        // Untyped $entry, with an explicit is_array() guard, rather than a
        // typed `function (array $entry)` — the stored option is arbitrary
        // persisted data; one corrupted non-array element (manual DB
        // tampering, a bug in some other version) would otherwise throw a
        // TypeError straight out of array_filter() here, fatal-ing the
        // whole record() call. A corrupted entry is dropped rather than
        // kept, which also self-heals the option the next time this runs.
        $entries = array_values(array_filter($entries, function ($entry) use ($id): bool {
            return is_array($entry) && ($entry['id'] ?? '') !== $id;
        }));

        array_unshift($entries, [
            'id'           => $id,
            'timestamp'    => $timestamp,
            'mode'         => $mode,
            'tables'       => $tables,
            'subjects'     => $subjects,
            'status'       => $status,
            'resolved_at'  => $resolved_at,
            'reason'       => $reason,
            'package_name' => $package_name,
        ]);

        update_option(self::OPTION, self::applyCap($entries), false);
    }

    /**
     * Caps $entries down to CAP total — but a still-'pending' entry (an
     * open accept/rollback decision, same carve-out delete() already gives
     * one) is never capped away regardless of where it sits in the list;
     * only the resolved portion counts toward CAP. Without this, a run of
     * CAP direct plugin/theme/core restores (recordBackupRestoreHistory(),
     * which has no supersede step the way commitBackup('superseded') gives
     * Selective/Full imports) could silently slice a still-open
     * Selective/Full Restore decision off the end of the array, with no UI
     * path back to it ever again.
     *
     * Reuses findPending() — this class's own single-pending-entry
     * invariant (mirrored by the single-slot deployguard_last_backup_*
     * options TableSwapper actually operates on: there is provably never
     * more than one open decision at a time) — rather than filtering for
     * "any" pending entries, so the newest-first order of everything else
     * is preserved in a single pass instead of needing a partition-then-
     * remerge step.
     *
     * @param array[] $entries Newest-first, NOT yet persisted.
     * @return array[]
     */
    private static function applyCap(array $entries): array
    {
        $pending    = self::findPending($entries);
        $pending_id = $pending['id'] ?? null;

        $capped         = [];
        $resolved_count = 0;
        foreach ($entries as $entry) {
            if ($pending_id !== null && ($entry['id'] ?? '') === $pending_id) {
                $capped[] = $entry;
                continue;
            }
            if ($resolved_count < self::CAP) {
                $capped[] = $entry;
                $resolved_count++;
            }
        }
        return $capped;
    }

    /**
     * Resolve an existing entry (accepted / rolled_back / expired / superseded).
     * No-ops (and logs) if the entry has aged out of the cap or never existed —
     * must never block the caller's own commit/rollback logic.
     */
    public static function resolve(string $id, string $status, string $reason): void
    {
        $entries = self::all();
        $found   = false;

        foreach ($entries as &$entry) {
            if (($entry['id'] ?? '') === $id) {
                $entry['status']      = $status;
                $entry['resolved_at'] = time();
                $entry['reason']      = $reason;
                $found = true;
                break;
            }
        }
        unset($entry);

        if (!$found) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log("DeployGuard: ImportHistory::resolve() could not find entry '{$id}' (status={$status}) — likely aged out of the history cap.");
            }
            return;
        }

        update_option(self::OPTION, $entries, false);
    }

    /**
     * Patches package_name onto an already-recorded entry — used when the original
     * record() call (TableSwapper's own, for swap()/upsert()) had no way to know the
     * package filename, since that context lives one layer up in ImportManager
     * (which has $data['job']['package_path']). No-ops if the entry has aged out of
     * the cap or never existed, same reasoning as resolve().
     */
    public static function attachPackageName(string $id, string $package_name): void
    {
        if ($package_name === '') {
            return;
        }
        $entries = self::all();
        $found   = false;
        foreach ($entries as &$entry) {
            if (($entry['id'] ?? '') === $id) {
                $entry['package_name'] = $package_name;
                $found = true;
                break;
            }
        }
        unset($entry);
        if (!$found) {
            return;
        }
        update_option(self::OPTION, $entries, false);
    }

    /**
     * @return array[] All history entries, newest first.
     */
    public static function all(): array
    {
        $entries = get_option(self::OPTION, []);
        return is_array($entries) ? $entries : [];
    }

    /**
     * The single pending entry, if any. Searches $entries when given
     * (applyCap()'s own in-progress, not-yet-persisted list — checking the
     * persisted option here would still show the OLD state, one record()
     * call behind); reads the persisted option itself otherwise, for any
     * ordinary caller that just wants to know the site's current pending
     * decision.
     *
     * @param array[]|null $entries
     * @return array|null
     */
    public static function findPending(?array $entries = null): ?array
    {
        foreach ($entries ?? self::all() as $entry) {
            if (($entry['status'] ?? '') === 'pending') {
                return $entry;
            }
        }
        return null;
    }

    /**
     * Permanently removes history log entries — an audit-log deletion only,
     * never touches live site data (whatever a 'pending' entry's eventual
     * accept/rollback would have done to the database already happened, or
     * didn't, well before this runs). Never deletes a 'pending' entry even if
     * its id is passed in, regardless of what the caller checked client-side
     * — a pending entry still has an open accept/rollback decision and must
     * stay visible until it's resolved one way or the other.
     *
     * @param string[] $ids
     */
    public static function delete(array $ids): void
    {
        if (empty($ids)) {
            return;
        }
        // Untyped $entry + is_array() guard, same reasoning as record()'s
        // identical fix — a corrupted non-array entry is dropped rather
        // than throwing a TypeError and fatal-ing this whole delete() call.
        $entries = array_values(array_filter(self::all(), function ($entry) use ($ids): bool {
            if (!is_array($entry)) {
                return false;
            }
            $keep_because_not_targeted = !in_array($entry['id'] ?? '', $ids, true);
            $keep_because_pending      = ($entry['status'] ?? '') === 'pending';
            return $keep_because_not_targeted || $keep_because_pending;
        }));
        update_option(self::OPTION, $entries, false);
    }
}
