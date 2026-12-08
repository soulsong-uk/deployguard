<?php

namespace DeployGuard;

defined('ABSPATH') || exit;

use DeployGuard\Admin\AdminMenu;
use DeployGuard\Admin\PostDownload;
use DeployGuard\Filesystem\Fs;
use DeployGuard\Admin\CompatibilityNotice;
use DeployGuard\Admin\LegacySlug;
use DeployGuard\Admin\SettingsAdmin;
use DeployGuard\Admin\SafeUpdateAdmin;
use DeployGuard\Admin\UpgradeMenu;
use DeployGuard\Admin\Ajax\DiviCacheAjax;
use DeployGuard\Admin\Ajax\ExportAjax;
use DeployGuard\Admin\Ajax\ImportAjax;
use DeployGuard\Admin\Ajax\ImportHistoryAjax;
use DeployGuard\Admin\Ajax\PackageAjax;
use DeployGuard\Admin\Ajax\ReinstallAjax;
use DeployGuard\Admin\Ajax\ThumbnailRegenAjax;
use DeployGuard\Admin\Ajax\PluginIntegrityAjax;
use DeployGuard\Export\DeployTracker;
use DeployGuard\AutoBackup\AutoBackupHooks;
use DeployGuard\Import\ImportCleanupHooks;
use DeployGuard\Import\MaintenanceMode;
use DeployGuard\Licensing\Tier;
use DeployGuard\Notifications\UpdateNotificationHooks;
use DeployGuard\Notifications\DailySummaryHooks;
use DeployGuard\Notifications\PluginIntegrityHooks;
use DeployGuard\Security\PluginQuarantine;

/**
 * Central bootstrap: registers every hook-owning class the plugin needs, and
 * owns activation/deactivation (private upload-dir creation + cron scheduling).
 *
 * boot() splits registration into "runs everywhere" (backup/update/cleanup
 * hooks — these must fire in cron and REST contexts too, not just wp-admin
 * page loads) versus "admin screens/AJAX only" (gated behind is_admin()).
 * A singleton purely to give plugins_loaded a single stable entry point;
 * nothing here depends on repeated instantiation being safe.
 */
class Plugin
{
    private static ?Plugin $instance = null;

    public static function instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    public function boot(): void
    {
        // WordPress 4.6+ auto-loads translations for a wporg-hosted plugin
        // whose text domain matches its slug, making this call genuinely
        // unnecessary on THAT one distribution channel — but this plugin also
        // ships as pro/free builds distributed directly from GitHub (see this
        // project's own CLAUDE.md), which get no such auto-loading and need
        // this explicit call for translations to work at all. Keeping it is
        // correct for a multi-channel-distributed plugin, not an oversight.
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
        load_plugin_textdomain('slnwp-deployguard', false, dirname(plugin_basename(DEPLOYGUARD_PLUGIN_FILE)) . '/languages');

        // Self-heals an in-place update that added a new cron event —
        // register_activation_hook() (activate()) never re-fires for those,
        // only for a genuinely fresh activation. 'init' (not admin_init) so
        // this also runs on a real wp-cron.php execution request, not just a
        // wp-admin page load — see maybeScheduleCrons()'s own docblock.
        add_action('init', [self::class, 'maybeScheduleCrons']);


        // Runs in all contexts (admin, cron, REST) — upgrader hooks fire in cron for auto-updates.
        // Automatic pre-update backups are Pro (2026-11-14). Free/wporg still
        // get Safe Update for one plugin or one theme at a time, which backs
        // up through the export endpoints, not through these hooks.
        if (Tier::isPro()) {
            (new AutoBackupHooks())->register();
        }
        (new UpdateNotificationHooks())->register();
        (new DailySummaryHooks())->register();
        (new ImportCleanupHooks())->register();
        // Pro-only feature — must still register outside is_admin() since its
        // cron hook needs to fire in a real wp-cron.php execution, not just a
        // wp-admin page load (same reasoning as the classes above).
        if (Tier::isPro()) {
            (new PluginIntegrityHooks())->register();
            // Its admin bar node and script are also needed on front-end page loads.
            (new PostDownload())->register();
        }
        // Also runs everywhere, deliberately NOT inside the is_admin() block
        // below — its admin_bar_menu hook needs to fire on front-end page
        // loads too (the whole point: a logged-in admin sees the "still
        // regenerating" indicator no matter where they browse to, not just
        // while sitting in wp-admin). Its wp_ajax_ hook is harmless to
        // register here as well — that only ever actually fires from within
        // an admin-ajax.php request regardless of where it's registered.
        (new ThumbnailRegenAjax())->register();

        // Front-end-only enforcement of a restore's continuous "maintenance
        // mode" flag (see MaintenanceMode's docblock) — template_redirect
        // only fires for a real front-end page render, never admin-ajax.php
        // or wp-admin, so it can never collide with the Import Wizard's own
        // tick loop the way holding WordPress's own .maintenance file open
        // across requests would.
        // Priority -1000 so it runs before WooCommerce's wc-ajax handler
        // (template_redirect, priority 0), which takes shop requests such as
        // the classic checkout. The same blocking covers REST requests from
        // non-admins and holds scheduled tasks while a restore or a paused
        // Full Backup runs (MaintenanceMode::isBlockingActive()).
        add_action('template_redirect', [MaintenanceMode::class, 'maybeBlockFrontend'], -1000);
        add_filter('rest_pre_dispatch', [MaintenanceMode::class, 'maybeBlockRest'], 10, 1);
        add_filter('pre_get_ready_cron_jobs', [MaintenanceMode::class, 'maybeHoldCron']);
        add_filter('action_scheduler_allow_async_request_runner', [MaintenanceMode::class, 'maybeHoldAsyncRunner']);

        if (is_admin()) {
            (new AdminMenu())->register();
            (new CompatibilityNotice())->register();
            (new LegacySlug())->register();
            (new SettingsAdmin())->register();
            (new ExportAjax())->register();
            (new ImportAjax())->register();
            (new ImportHistoryAjax())->register();
            (new PackageAjax())->register();
            (new DiviCacheAjax())->register();

            // Safe Update is on every tier (free/wporg: one plugin on the
            // Plugins screen or one theme on Dashboard → Updates; Pro: also
            // bulk plugins and WordPress core — see safe-update.js). Its
            // on/off switch lives on the Pro-only Features tab, so on free it
            // is always on (a stored "off" from an earlier Pro install is
            // ignored rather than leaving a switch nobody can reach).
            // SafeUpdateAdmin enqueues the one JS/CSS pair that injects UI for
            // both Safe Update and Reinstall, so it registers if either is on.
            $features       = (array) get_option('deployguard_features', []);
            $safe_update_on = !Tier::isPro() || !isset($features['safe_update']) || (bool) $features['safe_update'];
            $reinstall_on   = Tier::isPro() && (!isset($features['reinstall']) || (bool) $features['reinstall']);
            if ($safe_update_on || $reinstall_on) {
                (new SafeUpdateAdmin())->register();
            }

            // These classes are physically absent from the free build's zip
            // (see build/free-exclude-files.txt) — Tier::isPro() is baked false
            // there, so this branch never executes and the missing files never
            // get autoloaded. Keep this conditional; it's the only thing that
            // makes the whole-file exclusion safe.
            if (Tier::isPro()) {
                // Safe Update has no AJAX handler of its own: safe-update.js
                // backs up through the normal export endpoints, then submits
                // WordPress's own update form. (A deployguard_safe_upgrade
                // endpoint existed but nothing ever called it, and it could
                // update code while skipping the backup — removed, audit P2-M3.)
                if ($reinstall_on) {
                    (new ReinstallAjax())->register();
                }
                // Always registered on Pro regardless of the "enable automatic
                // scanning" checkbox (deployguard_plugin_integrity['enabled'])
                // — that only gates the hourly cron's own behavior
                // (PluginIntegrityHooks::maybeScan()); a manual "Scan Now" and
                // the quarantine/restore/delete actions should work
                // independently of whether automatic scanning is on.
                (new PluginIntegrityAjax())->register();
            } else {
                // Free-only upsell entry — physically absent from the Pro
                // build too (see build/pro-exclude-files.txt); this check is
                // the belt to that build step's suspenders. Also absent from
                // the wporg build (build/wporg-exclude-files.txt), which has
                // no upsell surface at all; the marker pair just below strips
                // this call there too, since Tier::isPro() is false for
                // wporg just like free, so this branch is reached either way.
            }
        }
    }

    public static function activate(): void
    {
        // Stored under wp-content/ (not uploads/) so packages never appear in the media library.
        $dirs = [
            WP_CONTENT_DIR . '/deployguard-packages',
            WP_CONTENT_DIR . '/deployguard-imports',
            WP_CONTENT_DIR . '/deployguard-tmp',
        ];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                wp_mkdir_p($dir);
            }
            // Ensure the web server can read/traverse but not list the directory.
            Fs::chmod($dir, 0755);
            // Block direct HTTP access (Apache) and prevent directory listing.
            // Downloads are served through the authenticated endpoint only.
            if (!file_exists($dir . '/.htaccess')) {
                Fs::putContents($dir . '/.htaccess',
                    "Options -Indexes\n"
                    . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n"
                );
                Fs::chmod($dir . '/.htaccess', 0644);
            }
            if (!file_exists($dir . '/index.php')) {
                Fs::putContents($dir . '/index.php', '<?php // Silence is golden.');
                Fs::chmod($dir . '/index.php', 0644);
            }
        }

        // Own directory (not one of the loop above's) since it needs
        // different contents (no index.php-only, holds quarantined plugin
        // files) — see PluginQuarantine::ensureDir() for the actual
        // .htaccess/index.php hardening, identical in spirit to the loop
        // above. Created regardless of tier so an in-place Free-to-Pro
        // upgrade doesn't need a fresh activation to get it (matches
        // maybeScheduleCrons()'s own self-heal reasoning below).
        PluginQuarantine::ensureDir();

        self::maybeScheduleCrons();

        // Seed the deploy change-tracker on a genuinely first-ever activation
        // only — the existence check (not just "is this activate() running")
        // stops a plain deactivate/reactivate cycle from silently wiping real
        // tracking history that already exists. Pro only (see DeployTracker::
        // isEnabled()) — a Free/wporg install would never see or use this
        // data, so there's no point writing it.
        if (Tier::isPro() && get_option('deployguard_deploy_tracker', null) === null) {
            (new DeployTracker())->resetAll();
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(ImportCleanupHooks::CRON_HOOK);
        wp_clear_scheduled_hook(DailySummaryHooks::CRON_HOOK);
        wp_clear_scheduled_hook(PluginIntegrityHooks::CRON_HOOK);
        // Beta builds' lease renewal (Licensing\Lease::CRON_HOOK; a literal so
        // the free build, which has no Lease class, can run this too).
        wp_clear_scheduled_hook('deployguard_lease_refresh');
        // Pro's daily rules download (Licensing\RulesFeed::CRON_HOOK).
        wp_clear_scheduled_hook('deployguard_rules_refresh');
    }

    /**
     * (Re-)schedules this plugin's recurring cron events if either is
     * missing. Called from activate() for a genuinely fresh install, and
     * also hooked on 'init' (see boot()) so an EXISTING install that
     * upgrades in place picks up a newly-added cron event too —
     * register_activation_hook() only fires on a real activation, never on
     * an in-place version bump, so DailySummaryHooks::CRON_HOOK (added in
     * 1.8.34) was never scheduled for any site already running an older
     * version at the time, and the same would silently happen again for any
     * future cron event added the same way. wp_next_scheduled()'s own guard
     * already makes every call after the first a cheap no-op, so running
     * this on every request has no real cost.
     */
    public static function maybeScheduleCrons(): void
    {
        if (!wp_next_scheduled(ImportCleanupHooks::CRON_HOOK)) {
            wp_schedule_event(time(), 'hourly', ImportCleanupHooks::CRON_HOOK);
        }

        if (!wp_next_scheduled(DailySummaryHooks::CRON_HOOK)) {
            wp_schedule_event(time(), 'hourly', DailySummaryHooks::CRON_HOOK);
        }

        if (!wp_next_scheduled(PluginIntegrityHooks::CRON_HOOK)) {
            wp_schedule_event(time(), 'hourly', PluginIntegrityHooks::CRON_HOOK);
        }
    }
}
