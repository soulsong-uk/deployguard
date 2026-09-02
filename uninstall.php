<?php

/**
 * Uninstall cleanup — runs once when the plugin is deleted from wp-admin
 * (never on plain deactivation). Always removes DeployGuard's own options,
 * any leftover backup/staging DB tables, and the maintenance-bypass
 * mu-plugin — none of that is ever meaningful content a user would want to
 * keep. Optionally (opt-in via the Misc settings tab's "On Uninstall"
 * checkbox, SettingsAdmin::saveUninstall(), the deployguard_uninstall
 * option) also deletes the deployguard-packages/-imports/-tmp directories —
 * real backup ZIP files a user may still want, so that part is never
 * unconditional. Off by default.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

// Runs once, in complete isolation (WordPress core's own uninstall.php
// inclusion mechanism — no other plugin/theme code shares this request), so
// the DELETE FROM/DROP TABLE queries below have no WP_Query/dbDelta()
// equivalent and no realistic global-scope collision risk to guard against
// with a plugin-specific variable prefix.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

// Remove plugin options
$deployguard_option_prefixes = [
    'deployguard_export_state_',
    'deployguard_import_state_',
    // One prefix covers all of timestamp/tables/mode/staging_intact/
    // has_stale_menus — TableSwapper's whole deployguard_last_backup_* family
    // — rather than naming each key individually, which had already silently
    // missed has_stale_menus (never listed here, so it survived every past
    // uninstall) and would otherwise need editing again each time a new one
    // is added.
    'deployguard_last_backup_',
    'deployguard_opts_pre_import',
    'deployguard_customcss_pre_import',
    'deployguard_import_history',
    'deployguard_restore_active_at',
    // Without these, an uninstall-then-reinstall found the tracker option
    // still present and skipped Plugin::activate()'s one-shot seeding (see
    // DeployTracker::ensureSeeded()'s docblock) — silently inheriting the
    // PREVIOUS install's baseline instead of genuinely starting fresh.
    'deployguard_deploy_tracker',
    'deployguard_deploy_tracking',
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

// Opt-in only (Misc settings tab's "On Uninstall" checkbox, deployguard_uninstall
// option, default off) — these directories can hold real backup ZIP packages a
// user may still want even after removing the plugin, so deleting them is never
// automatic. Plugin::activate() creates all three directly under WP_CONTENT_DIR
// (not wp_upload_dir() — kept out of the media library on purpose, see
// CLAUDE.md), which is what this uses.
$deployguard_uninstall_settings = get_option('deployguard_uninstall', []);
if (!empty($deployguard_uninstall_settings['remove_all_data'])) {
    foreach (['deployguard-packages', 'deployguard-imports', 'deployguard-tmp'] as $deployguard_dir) {
        deployguard_uninstall_rrmdir(WP_CONTENT_DIR . '/' . $deployguard_dir);
    }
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
