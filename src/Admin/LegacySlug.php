<?php

namespace DeployGuard\Admin;

use DeployGuard\Plugin;

defined('ABSPATH') || exit;

/**
 * Handles the copy of DeployGuard installed under its old folder name.
 *
 * The plugin's slug changed from deployguard to slnwp-deployguard, so a site
 * that had the old version gets the new one as a second plugin rather than an
 * update. Both copies share every deployguard_* option, so:
 *   - the guard at the top of slnwp-deployguard.php deactivates the old copy
 *     on the request that activates this one; finishTakeover() then runs this
 *     copy's activation setup (it couldn't on that request) and shows a notice.
 *   - deleting the old copy from the Plugins page would run ITS uninstall.php,
 *     which by default deletes the settings, import history, change-tracking
 *     baseline and pending-rollback state this copy is using.
 *     keepSharedDataOnLegacyUninstall() stops it deleting any of that.
 *
 * The same applies to the free copy once Pro is installed: Freemius puts Pro
 * in slnwp-deployguard-premium/, a second plugin beside the free
 * slnwp-deployguard/. The guard switches the free copy off (the transient then
 * holds 'free' instead of 'legacy'/1) and deleting it later is protected too.
 */
final class LegacySlug
{
    public const LEGACY_FILE = 'deployguard/deployguard.php';
    /** Every main-file path a DeployGuard copy can have (see PluginDirs::COPY_SLUGS). */
    public const COPY_FILES = [
        self::LEGACY_FILE,
        'slnwp-deployguard/slnwp-deployguard.php',
        'slnwp-deployguard-premium/slnwp-deployguard.php',
    ];
    private const REPLACED_TRANSIENT = 'deployguard_legacy_copy_replaced';

    public function register(): void
    {
        if (self::isLegacyCopy()) {
            return;
        }
        add_action('admin_init', [$this, 'finishTakeover']);
        add_action('admin_notices', [$this, 'noticeReplaced']);
        add_action('pre_uninstall_plugin', [$this, 'keepSharedDataOnLegacyUninstall']);
    }

    /** True when this running copy is itself the old deployguard/ folder. */
    public static function isLegacyCopy(): bool
    {
        return plugin_basename(DEPLOYGUARD_PLUGIN_FILE) === self::LEGACY_FILE;
    }

    /**
     * Also catches the old copy still being active, e.g. when the guard ran on
     * a front-end request where deactivate_plugins() wasn't loaded.
     */
    public function finishTakeover(): void
    {
        if (is_plugin_active(self::LEGACY_FILE)) {
            deactivate_plugins(self::LEGACY_FILE, true);
            set_transient(self::REPLACED_TRANSIENT, 1, HOUR_IN_SECONDS);
        }
        if (get_transient(self::REPLACED_TRANSIENT) && !get_transient(self::REPLACED_TRANSIENT . '_setup')) {
            Plugin::activate();
            // Pro with Freemius: its own activation step (which registers
            // the uninstall callback that replaces uninstall.php in the Pro
            // build) didn't run on the takeover request either.
            if (function_exists('deployguard_fs') && deployguard_fs() && class_exists('Freemius')) {
                register_uninstall_hook(DEPLOYGUARD_PLUGIN_FILE, ['Freemius', '_uninstall_plugin_hook']);
            }
            set_transient(self::REPLACED_TRANSIENT . '_setup', 1, HOUR_IN_SECONDS);
        }
    }

    public function noticeReplaced(): void
    {
        $replaced = get_transient(self::REPLACED_TRANSIENT);
        if (!current_user_can('activate_plugins') || !$replaced) {
            return;
        }
        delete_transient(self::REPLACED_TRANSIENT);
        delete_transient(self::REPLACED_TRANSIENT . '_setup');
        if ($replaced === 'free') {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html__('DeployGuard Pro has replaced the free version, which is now deactivated. Your settings, packages and import history are kept, and you can delete the free version from the Plugins page.', 'slnwp-deployguard')
            );
            return;
        }
        printf(
            '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            esc_html__('DeployGuard has replaced the copy installed in its old "deployguard" folder, which is now deactivated. Your settings, packages and import history are kept, and you can delete the old copy from the Plugins page.', 'slnwp-deployguard')
        );
    }

    /**
     * Runs just before WordPress includes the old copy's uninstall.php. Its
     * file can't simply be removed first: the web server often can't write to
     * a plugin folder uploaded over FTP/SSH (mytest's is 755, owned by the SSH
     * user). So for the rest of that uninstall:
     *   - its "On Uninstall" toggles read as "keep settings, keep packages"
     *     (removing the packages folders would delete this copy's backups);
     *   - any DELETE/DROP query naming deployguard_ options or dgrd_ tables is
     *     dropped (state, import history, change tracking, rollback tables).
     * Both filters come off at 'delete_plugin', which WordPress fires straight
     * after the uninstall. The one file it removes, the maintenance-bypass
     * mu-plugin, only exists during a restore and is written again by the next.
     *
     * @param string $plugin plugin file being uninstalled, e.g. 'deployguard/deployguard.php'
     */
    public function keepSharedDataOnLegacyUninstall($plugin): void
    {
        // Any other DeployGuard copy, not just the old folder: once Pro (from
        // Freemius, in slnwp-deployguard-premium/) has replaced the free copy,
        // deleting the free one would wipe Pro's data the same way. The copy
        // being deleted is never this one (WordPress only deletes inactive
        // plugins), so no self check is needed.
        if (!in_array(plugin_basename((string) $plugin), self::COPY_FILES, true)) {
            return;
        }
        $keep = static fn() => ['remove_database_data' => false, 'remove_packages' => false];
        add_filter('pre_option_deployguard_uninstall', $keep, PHP_INT_MAX);
        add_filter('query', [self::class, 'blockSharedDataDeletion'], PHP_INT_MAX);

        $off = static function () use ($keep, &$off): void {
            remove_filter('pre_option_deployguard_uninstall', $keep, PHP_INT_MAX);
            remove_filter('query', [self::class, 'blockSharedDataDeletion'], PHP_INT_MAX);
            remove_action('delete_plugin', $off);
        };
        add_action('delete_plugin', $off);
    }

    /**
     * 'query' filter: an empty string makes wpdb::query() skip the query.
     * The uninstall's LIKE patterns come from esc_like(), so the SQL reads
     * 'deployguard\_export\_state\_%' (escaped underscores) - match both forms.
     */
    public static function blockSharedDataDeletion($query)
    {
        if (is_string($query)
            && preg_match('/^\s*(DELETE|DROP)\b/i', $query)
            && preg_match('/(deployguard|dgrd)\\\\*_/i', $query)
        ) {
            return '';
        }
        return $query;
    }
}
