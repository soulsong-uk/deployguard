<?php

/**
 * Uninstall cleanup — runs once when the plugin is deleted from wp-admin
 * (never on plain deactivation). Always removes DeployGuard's transient/state
 * options, any leftover backup/staging DB tables, and the maintenance-bypass
 * mu-plugin — none of that is ever meaningful content a user would want to
 * keep. Two further, independent toggles (Misc settings tab's "On Uninstall"
 * section, SettingsAdmin::saveUninstall(), the deployguard_uninstall option —
 * see its docblock for the full risk-profile reasoning):
 *   - remove_database_data (on by default): also deletes the plugin's own
 *     SETTINGS options — real user configuration, but not content, so
 *     defaulting to a clean removal makes sense.
 *   - remove_packages (off by default): also deletes the
 *     deployguard-packages/-imports/-tmp directories — real backup ZIP
 *     files a user may still want, so this stays opt-in.
 *
 * Loaded from two places (2026-11-17): the free/WordPress.org builds'
 * uninstall.php, and in the Pro build deployguard_fs_uninstall_cleanup() on
 * Freemius's 'after_uninstall' action. Freemius refuses to deploy a plugin
 * with an uninstall.php in its main folder (WordPress then never runs its
 * uninstall tracking), so the Pro build leaves uninstall.php out
 * (build/pro-exclude-files.txt). Either way it runs inside a function, as
 * WordPress's own include of uninstall.php does.
 */
// WordPress is always loaded when this runs (uninstall.php, or Freemius's
// after_uninstall in Pro); the ABSPATH guard is the one Plugin Check
// recognises outside uninstall.php itself.
defined('ABSPATH') || exit;
defined('WP_UNINSTALL_PLUGIN') || defined('DEPLOYGUARD_FS_UNINSTALL') || exit;

// Runs once, in complete isolation (WordPress core's own uninstall.php
// inclusion mechanism — no other plugin/theme code shares this request), so
// the DELETE FROM/DROP TABLE queries below have no WP_Query/dbDelta()
// equivalent and no realistic global-scope collision risk to guard against
// with a plugin-specific variable prefix.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

// Read both "On Uninstall" toggles up front — before anything below deletes
// deployguard_uninstall itself (it's one of the settings options removed by
// remove_database_data), so the read always sees the real saved state.
$deployguard_uninstall_settings = get_option('deployguard_uninstall', []);
$deployguard_remove_database_data = !isset($deployguard_uninstall_settings['remove_database_data'])
    ? true
    : (bool) $deployguard_uninstall_settings['remove_database_data'];
$deployguard_remove_packages = !empty($deployguard_uninstall_settings['remove_packages']);

// Always-removed: transient/state options — never meaningful content.
$deployguard_option_prefixes = [
    'deployguard_export_state_',
    'deployguard_export_skip_',
    'deployguard_import_state_',
    // One prefix covers all of timestamp/tables/mode/staging_intact/
    // has_stale_menus — TableSwapper's whole deployguard_last_backup_* family
    // — rather than naming each key individually, which had already silently
    // missed has_stale_menus (never listed here, so it survived every past
    // uninstall) and would otherwise need editing again each time a new one
    // is added.
    'deployguard_last_backup_',
    'deployguard_staging_owner',
    'deployguard_opts_pre_import',
    'deployguard_opts_created_by_import',
    'deployguard_opts_snapshot_owner',
    'deployguard_customcss_pre_import',
    'deployguard_import_history',
    'deployguard_restore_active_at',
    'deployguard_backup_pause_at',
    // Covers both deployguard_thumbnail_regen_status and
    // deployguard_thumbnail_regen_scope (scoped post-import regeneration).
    'deployguard_thumbnail_regen_',
    // Without these, an uninstall-then-reinstall found the tracker option
    // still present and skipped Plugin::activate()'s one-shot seeding (see
    // DeployTracker::ensureSeeded()'s docblock) — silently inheriting the
    // PREVIOUS install's baseline instead of genuinely starting fresh.
    'deployguard_deploy_tracker',
    'deployguard_deploy_tracking',
    // Daily Summary's pending-update log — bookkeeping, not a setting.
    'deployguard_daily_summary_log',
    // Beta builds' lease and its last renewal attempt (deployguard_lease,
    // deployguard_lease_status).
    'deployguard_lease',
    'deployguard_lease_status',
    // Pro's downloaded rules and the last download attempt (deployguard_rules,
    // deployguard_rules_status).
    'deployguard_rules',
    'deployguard_rules_status',
];

global $wpdb;
foreach ($deployguard_option_prefixes as $deployguard_prefix) {
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like($deployguard_prefix) . '%'
        )
    );
}

// remove_database_data (default on) — the plugin's own SETTINGS options, as
// opposed to the transient/state ones above. Mirrors
// SettingsAdmin::resetSettings()'s own list exactly (this file can't depend
// on that class — see the symlink-safe rrmdir() docblock below for the same
// reasoning — so the list is duplicated here; keep both in sync), minus
// deployguard_deploy_tracking, which is already covered by the
// always-removed prefix list above (its LIKE '...deploy_tracking%' pattern
// matches that exact option name too).
if ($deployguard_remove_database_data) {
    foreach ([
        'deployguard_general',
        'deployguard_auto_backup',
        'deployguard_features',
        'deployguard_reinstall',
        'deployguard_export',
        'deployguard_auto_update',
        'deployguard_update_notify',
        'deployguard_daily_summary',
        'deployguard_uninstall',
        'deployguard_admin_account_reset',
        'deployguard_installer_security',
        'deployguard_plugin_integrity',
        'deployguard_advanced',
    ] as $deployguard_settings_option) {
        delete_option($deployguard_settings_option);
    }
}

// Drop any leftover backup/staging tables. In the normal case there are none —
// the accept/rollback/expiry lifecycle drops them as it resolves each import —
// but uninstall is the last chance to avoid leaving permanent DB debris behind
// if that cleanup never ran (e.g. a pending import at the moment of uninstall).
foreach (['dgrd_bak_', 'dgrd_tmp_'] as $deployguard_table_prefix) {
    $deployguard_like  = $wpdb->esc_like($wpdb->prefix . $deployguard_table_prefix) . '%';
    $deployguard_found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $deployguard_like));
    foreach ($deployguard_found as $deployguard_table) {
        $wpdb->query("DROP TABLE IF EXISTS `{$deployguard_table}`");
    }
}

// uninstall.php runs standalone before WordPress loads the plugin's own
// bootstrap/autoloader (unlike every other file here), so nothing below can
// safely depend on the plugin's own Filesystem\Fs helper class being
// available; kept deliberately dependency-free.
// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

/**
 * Recursively deletes a directory, refusing to follow a symlink into its
 * target — mirrors src/Filesystem/Fs.php's rrmdir() symlink-safety fix (a
 * real past incident: see CLAUDE.md's "Critical incident" note). This file
 * can't depend on that class, so the same safeguard is reimplemented here.
 */
function deployguard_uninstall_rrmdir(string $dir): void
{
    if (is_link($dir)) {
        unlink($dir); // remove the link only, never descend into its target
        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_link($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            deployguard_uninstall_rrmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

// remove_packages (default off, read at the top of this file before
// deployguard_uninstall itself could have been deleted above) — deleting
// these directories removes real backup ZIP packages a user may still want,
// so this stays opt-in. Plugin::activate() creates all three directly under
// WP_CONTENT_DIR (not wp_upload_dir() — kept out of the media library on
// purpose, see CLAUDE.md), which is what this uses.
if ($deployguard_remove_packages) {
    // The quarantine folder goes with the packages, not with the settings:
    // its items may be false positives someone wants back after a
    // reinstall, so it's only removed when files are being removed too
    // (audit P3-L1) — and its list option with it, so a reinstall doesn't
    // show entries whose files are gone.
    foreach (['deployguard-packages', 'deployguard-imports', 'deployguard-tmp', 'deployguard-quarantine'] as $deployguard_dir) {
        deployguard_uninstall_rrmdir(WP_CONTENT_DIR . '/' . $deployguard_dir);
    }
    delete_option('deployguard_quarantined_plugins');
}

// Remove the mu-plugin MaintenanceMode::ensureAjaxBypass() drops into
// wp-content/mu-plugins/ — it's inert once DeployGuard itself is gone, but
// there's no reason to leave a stray file with this plugin's name in it
// behind after an uninstall.
$deployguard_mu_plugin_bypass = WPMU_PLUGIN_DIR . '/deployguard-maintenance-bypass.php';
if (file_exists($deployguard_mu_plugin_bypass)) {
    unlink($deployguard_mu_plugin_bypass);
}
// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
