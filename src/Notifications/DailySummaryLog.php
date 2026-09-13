<?php

namespace DeployGuard\Notifications;

defined('ABSPATH') || exit;

/**
 * Accumulates completed-update entries between Daily Summary sends. Fed by
 * UpdateNotificationHooks::maybeNotify() (every completed update, regardless
 * of the instant per-event notify settings), drained and cleared by
 * DailySummaryHooks::maybeSend() once a day.
 *
 * Not autoloaded (update_option(..., false)) — this is transient, working
 * state cleared on every send, the same treatment this plugin already gives
 * export/import job state (ExportState/ImportState) rather than something
 * that needs to be in every page load's autoloaded options blob.
 */
class DailySummaryLog
{
    const OPTION = 'deployguard_daily_summary_log';

    // A single day's real update activity won't realistically approach this —
    // defensive cap against unbounded growth if sending is ever misconfigured
    // or fails silently for an extended period, mirroring this codebase's
    // existing habit of capping option growth (see SqlExporter::MAX_OPTION_VALUE_BYTES).
    const MAX_ENTRIES = 500;

    /**
     * Per-request record of which update types actually got logged this
     * request — read by DailySummaryHooks::maybeSuppressCoreEmail()/
     * maybeSuppressPluginsThemesEmail() as the same kind of safety guard
     * UpdateNotificationHooks uses for its own instant-email suppression
     * (see that class's $sent_plugins_themes_email/$sent_core_email
     * docblock): WordPress's native auto_*_update_send_email filters must
     * only be suppressed once we're sure THIS request's update actually
     * made it into the digest, not just that the setting is turned on —
     * otherwise a bail-out (Daily Summary disabled after the setting was
     * saved, an empty $lines) would silence the native email with nothing
     * to replace it.
     *
     * @var array<string,bool>
     */
    private static array $appended_types = [];

    public static function isEnabled(): bool
    {
        $settings = (array) get_option('deployguard_daily_summary', []);
        return !empty($settings['enabled']);
    }

    /**
     * @param string   $type         'plugin'|'theme'|'core'
     * @param string[] $lines        Display line(s) for this update (see
     *                                UpdateNotificationHooks::pluginLines()/
     *                                themeLines()/coreLine()) — one log entry
     *                                per line, so a bulk update's several
     *                                plugins each get their own entry.
     * @param string[] $backup_files Backup filename(s) created for this
     *                                specific update only (already isolated
     *                                per-item by maybeNotify()'s snapshot).
     */
    public static function append(string $type, array $lines, array $backup_files): void
    {
        if (!self::isEnabled() || empty($lines)) {
            return;
        }

        $log = (array) get_option(self::OPTION, []);
        foreach ($lines as $line) {
            $log[] = [
                'time'    => time(),
                'type'    => $type,
                'line'    => $line,
                'backups' => $backup_files,
            ];
        }
        if (count($log) > self::MAX_ENTRIES) {
            $log = array_slice($log, -self::MAX_ENTRIES);
        }

        update_option(self::OPTION, $log, false);
        self::$appended_types[$type] = true;
    }

    /**
     * Whether append() has actually logged at least one entry of $type
     * during this request — see $appended_types's own docblock.
     */
    public static function wasAppended(string $type): bool
    {
        return !empty(self::$appended_types[$type]);
    }
}
