<?php

namespace DeployGuard\Admin;

use DeployGuard\Licensing\Tier;

defined('ABSPATH') || exit;

/**
 * Enqueues the Safe Update JS/CSS on WordPress's own Plugins and
 * Updates screens (update-core.php / plugins.php) — this is what lets
 * assets/js/safe-update.js scrape and augment those native screens with
 * DeployGuard's backup-before-update flow. Registers no admin_menu of its
 * own; it only attaches to screens WordPress already renders.
 */
class SafeUpdateAdmin
{
    public function register(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== 'update-core.php' && $hook !== 'plugins.php' && $hook !== 'themes.php') { // themes.php: backup before theme updates (Pro, automatic backups on)
            return;
        }

        wp_enqueue_style(
            'deployguard-safe-update',
            DEPLOYGUARD_PLUGIN_URL . 'assets/css/safe-update.css',
            [],
            DEPLOYGUARD_VERSION
        );

        wp_enqueue_script(
            'deployguard-strings',
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/strings.js',
            [],
            DEPLOYGUARD_VERSION,
            true
        );

        wp_enqueue_script(
            'deployguard-safe-update',
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/safe-update.js',
            ['deployguard-strings'],
            DEPLOYGUARD_VERSION,
            true
        );

        $reinstall_settings = (array) get_option('deployguard_reinstall', []);

        // Same rules as Plugin::boot(): Safe Update always on for free/wporg
        // (its switch is on the Pro-only Features tab), Reinstall Pro-only.
        $features       = (array) get_option('deployguard_features', []);
        $safe_update_on = !Tier::isPro() || !isset($features['safe_update']) || (bool) $features['safe_update'];
        $reinstall_on   = Tier::isPro() && (!isset($features['reinstall']) || (bool) $features['reinstall']);

        // Must default the same as templates/settings/index.php.
        $safe_update_bundle = !isset($features['safe_update_bundle_files'])
            ? false
            : (bool) $features['safe_update_bundle_files'];

        wp_localize_script('deployguard-safe-update', 'deployguard', [
            'ajax_url'              => admin_url('admin-ajax.php'),
            'nonce'                 => wp_create_nonce('deployguard_ajax'),
            // Checked when never saved: a reinstall is a like-for-like replacement.
            // Must default the same as templates/settings/index.php.
            'reinstall_skip_backup' => !isset($reinstall_settings['skip_backup']) || (bool) $reinstall_settings['skip_backup'],
            // Some hosts/security plugins remove update_core (managed-update
            // platforms in particular) while leaving update_plugins/update_themes
            // intact, so WordPress never renders an Update Now/Re-install Now
            // form at all — a permanent, legitimate state, not markup drift.
            'can_update_core'       => current_user_can('update_core'),
            // Free/wporg: Safe Update for one plugin (Plugins screen) or one
            // theme (Dashboard → Updates); bulk plugins and core are Pro. The
            // Pro-only code is stripped from those builds (DG_PRO_ONLY), and
            // the server enforces the same limits (ExportAjax::jobFromPost(),
            // ajax_init()).
            'is_pro'                => Tier::isPro(),
            // Which update types automatic backups already cover (Pro only;
            // same defaults as AutoBackupHooks). Safe Update is redundant for
            // those, so safe-update.js shows a short note instead of the
            // Safe Update link/button for that type (2026-11-15).
            'auto_backup'           => $this->autoBackupCoverage(),
            // Settings > Auto-backup > "Bundle plugin files" (default on), used
            // for the backups the Update buttons make when automatic backups are on.
            'auto_backup_settings_url' => admin_url('admin.php?page=deployguard-settings&tab=auto_backup'),
            'auto_backup_bundle'    => (bool) (((array) get_option('deployguard_auto_backup', []))['bundle_plugin_files'] ?? true),
            // This class only ever registers when at least one of these is true
            // (see Plugin::boot()) — but both are independently settable, so the
            // JS still needs to know which specific pieces to inject.
            'safe_update_enabled'   => $safe_update_on,
            // Only the starting state of the "Bundle plugin files" checkbox
            // safe-update.js renders beside each Safe Update action — the value
            // actually enforced is whatever include_plugin_files the POST
            // payload ends up carrying (see ExportAjax::jobFromPost(), which
            // still force-overrides it to true on non-Pro regardless of this).
            'safe_update_bundle_default' => $safe_update_bundle,
            'reinstall_enabled'     => $reinstall_on,
            // Gates safe-update.js's own attach-diagnostics console.log() calls —
            // useful when a future WP core release changes plugins.php/update-core.php's
            // DOM (see this plugin's own forward-compatibility watch list) and someone
            // needs to see what this script actually found, but not something every
            // admin should see logged on every page load of screens this plugin
            // doesn't own.
            'debug'                 => defined('WP_DEBUG') && WP_DEBUG,
        ]);
    }

    /**
     * @return array{plugins:bool, themes:bool, core:bool} Types whose updates
     *         are backed up automatically (Pro, Settings > Auto-backup).
     */
    private function autoBackupCoverage(): array
    {
        if (!Tier::isPro()) {
            return ['plugins' => false, 'themes' => false, 'core' => false];
        }
        $s = (array) get_option('deployguard_auto_backup', []);
        return [
            'plugins' => (bool) ($s['plugins'] ?? true),
            'themes'  => (bool) ($s['themes'] ?? true),
            'core'    => (bool) ($s['core'] ?? false),
        ];
    }
}
