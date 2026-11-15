<?php

namespace DeployGuard\Import;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Two layered mechanisms, because neither one alone can do the whole job:
 *
 * 1. WordPress's own core-update maintenance gate — a `.maintenance` file in
 *    ABSPATH, read by wp-includes/load.php's wp_maintenance() on EVERY
 *    request (front-end, wp-admin, admin-ajax.php, everything). Confirmed
 *    against WordPress core's own wp-settings.php: wp_maintenance() runs
 *    before ANY plugin — must-use plugins included — has loaded, so nothing
 *    running as a plugin can ever exempt its own later admin-ajax.php
 *    requests from it. That means this file can only ever be held open for
 *    the span of a single synchronous request (enable() at the start,
 *    disable() in a finally before the response is sent) — never across the
 *    tick loop's polling gaps, or the wizard's own next poll gets blocked
 *    exactly like a real visitor would be (this is what broke the import
 *    wizard's JSON response the first two times this was attempted). Bracketed
 *    this tightly, it's only ever "on" for milliseconds at a time — genuine,
 *    but too brief to ever be the visible thing a real visitor sees.
 *
 * 2. A DeployGuard-owned continuous flag (the `deployguard_restore_active_at`
 *    option, a refreshed timestamp) enforced by maybeBlockFrontend(), hooked
 *    on `template_redirect` in Plugin::boot() — this fires only for actual
 *    front-end page renders, never for admin-ajax.php or wp-admin, so it can
 *    never collide with DeployGuard's own tick loop or the Import Wizard
 *    admin page the way the raw .maintenance file does. This is what actually
 *    gives real visitors a continuous "site under maintenance" experience for
 *    the restore's full duration, self-expiring the same way WordPress's own
 *    file does (10 minutes with no refresh) if a restore is abandoned.
 *
 * startRestore() (refreshed via enable())/endRestore() manage #2; enable()/
 * disable() manage #1. ImportManager's init()/tick() calls only touch #1 per
 * request (via enable(), which also refreshes #2's timestamp); only the true
 * end-of-restore points (tickDone(), swap(), rollback()) call endRestore() to
 * actually clear #2.
 */
class MaintenanceMode
{
    private const OPTION  = 'deployguard_restore_active_at';
    private const MAX_AGE = 600; // 10 minutes — matches wp_maintenance()'s own staleness window.

    /**
     * Written into every .maintenance file DeployGuard creates, so disable()
     * only ever removes its own (audit L1): a .maintenance file without it
     * belongs to someone else — usually WordPress itself mid-update — and is
     * never overwritten or deleted.
     */
    public const MARKER = '/* DeployGuard restore */';

    private static bool $shutdown_registered = false;

    private static function file(): string
    {
        return rtrim(ABSPATH, '/\\') . '/.maintenance';
    }

    /** Whether the .maintenance file at $file was written by DeployGuard. */
    public static function isOurs(string $file): bool
    {
        $head = @file_get_contents($file, false, null, 0, 256);
        return is_string($head) && strpos($head, self::MARKER) !== false;
    }

    public static function enable(): void
    {
        self::startRestore();
        $file = self::file();
        if (file_exists($file) && !self::isOurs($file)) {
            // Someone else's maintenance (e.g. a core update) — the site is
            // already in maintenance; leave their file exactly as it is.
            return;
        }
        Fs::putContents($file, "<?php " . self::MARKER . "\n\$upgrading = " . time() . ";\n");

        // If PHP dies mid-request (fatal error, max_execution_time), the
        // finally that normally calls disable() never runs and the site
        // would stay down for up to 10 minutes. Shutdown functions still run
        // after a fatal error, so the file goes straight away instead.
        if (!self::$shutdown_registered) {
            self::$shutdown_registered = true;
            register_shutdown_function([self::class, 'disable']);
        }
    }

    public static function disable(): void
    {
        $file = self::file();
        if (file_exists($file) && self::isOurs($file)) {
            Fs::delete($file);
        }

        // One-time cleanup of an earlier, broken attempt at this feature that
        // shipped a must-use plugin meant to exempt DeployGuard's own AJAX
        // calls from wp_maintenance() — since that check runs before ANY
        // plugin loads, must-use plugins included, the file could never have
        // worked and is purely stray clutter wherever it was already written.
        $stray_mu_plugin = rtrim(WPMU_PLUGIN_DIR, '/\\') . '/deployguard-maintenance-bypass.php';
        if (file_exists($stray_mu_plugin)) {
            Fs::delete($stray_mu_plugin);
        }
    }

    /**
     * Marks a restore as in progress (or extends one already in progress).
     * Called from enable() so every bracketed request during a restore keeps
     * this fresh with no extra call sites needed.
     */
    public static function startRestore(): void
    {
        update_option(self::OPTION, time(), false);
    }

    public static function isRestoreActive(): bool
    {
        $ts = (int) get_option(self::OPTION, 0);
        return $ts > 0 && (time() - $ts) < self::MAX_AGE;
    }

    /**
     * Clears the continuous flag — call only from the points that mean the
     * whole restore is actually over (successfully or not), never from a
     * per-tick bracket (that would end front-end protection after the very
     * first tick).
     */
    public static function endRestore(): void
    {
        delete_option(self::OPTION);
    }

    /**
     * Hooked on `template_redirect` (see Plugin::boot()) — this action only
     * ever fires for a real front-end page render, never for admin-ajax.php
     * or any wp-admin screen, so it can't collide with DeployGuard's own
     * tick loop or the Import Wizard page the way the raw .maintenance file
     * check does. Mirrors WordPress core's own maintenance page's status
     * code and message for a consistent visitor experience.
     */
    public static function maybeBlockFrontend(): void
    {
        if (!self::isRestoreActive()) {
            return;
        }

        header('Retry-After: 600');
        status_header(503);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'
            . esc_html__('Maintenance', 'deployguard') . '</title></head><body><h1>'
            . esc_html__('Briefly unavailable for scheduled maintenance. Check back in a minute.', 'deployguard')
            . '</h1></body></html>';
        exit;
    }
}
