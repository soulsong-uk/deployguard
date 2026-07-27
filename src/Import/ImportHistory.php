<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Persisted, capped log of past import backup points — an audit trail
 * alongside the single-slot deployguard_last_backup_* options TableSwapper
 * actually operates on. Entries are written by TableSwapper only.
 */
class ImportHistory
{
    const OPTION = 'deployguard_import_history';
    const CAP    = 50;

    /**
     * Record a newly-created backup as 'pending'.
     *
     * @param string   $id        The YmdHis backup timestamp — unique key.
     * @param int      $timestamp Unix time the backup was created.
     * @param string   $mode      'swap'|'upsert'
     * @param string[] $tables    Short table names affected.
     */
    public static function record(string $id, int $timestamp, string $mode, array $tables): void
    {
        $entries = self::all();
        $entries = array_values(array_filter($entries, function (array $entry) use ($id): bool {
            return ($entry['id'] ?? '') !== $id;
        }));

        array_unshift($entries, [
            'id'          => $id,
            'timestamp'   => $timestamp,
            'mode'        => $mode,
            'tables'      => $tables,
            'status'      => 'pending',
            'resolved_at' => null,
            'reason'      => null,
        ]);

        update_option(self::OPTION, array_slice($entries, 0, self::CAP), false);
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
     * @return array[] All history entries, newest first.
     */
    public static function all(): array
    {
        $entries = get_option(self::OPTION, []);
        return is_array($entries) ? $entries : [];
    }

    /**
     * @return array|null The single pending entry, if any.
     */
    public static function findPending(): ?array
    {
        foreach (self::all() as $entry) {
            if (($entry['status'] ?? '') === 'pending') {
                return $entry;
            }
        }
        return null;
    }
}
