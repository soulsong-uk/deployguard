<?php

/**
 * Uninstall cleanup — runs once when the plugin is deleted from wp-admin
 * (never on plain deactivation). Removes DeployGuard's own options, any
 * leftover backup/staging DB tables, and its private upload directories.
 *
 * Known gap: the directory cleanup below uses wp_upload_dir(), but
 * Plugin::activate() actually creates deployguard-packages/-imports/-tmp
 * directly under WP_CONTENT_DIR, not under the uploads directory — so on a
 * default WP install (wp-content/uploads) this cleanup silently does nothing
 * to those real directories. Not yet fixed; noted here so it isn't mistaken
 * for working cleanup. See CLAUDE.md's forward-compatibility notes for
 * background on why the packages/tmp dirs live outside uploads/ in the
 * first place (kept out of the media library).
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

// Remove plugin options
$option_prefixes = [
    'deployguard_export_state_',
    'deployguard_import_state_',
    'deployguard_last_backup_timestamp',
    'deployguard_last_backup_tables',
    'deployguard_last_backup_mode',
    'deployguard_opts_pre_import',
    'deployguard_customcss_pre_import',
    'deployguard_import_history',
    'deployguard_restore_active_at',
];

global $wpdb;
foreach ($option_prefixes as $prefix) {
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like($prefix) . '%'
        )
    );
}

// Drop any leftover backup/staging tables. In the normal case there are none —
// the accept/rollback/expiry lifecycle drops them as it resolves each import —
// but uninstall is the last chance to avoid leaving permanent DB debris behind
// if that cleanup never ran (e.g. a pending import at the moment of uninstall).
foreach (['deployguard_bak_', 'deployguard_tmp_'] as $table_prefix) {
    $like  = $wpdb->esc_like($wpdb->prefix . $table_prefix) . '%';
    $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
    foreach ($found as $table) {
        $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
    }
}

// Remove packages and imports directories. uninstall.php runs standalone before
// WordPress loads the plugin's own bootstrap/autoloader (unlike every other file
// here), so it can't safely depend on the plugin's own Filesystem\Fs helper class
// being available; kept deliberately dependency-free.
// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
$upload_dir = wp_upload_dir();
foreach (['deployguard-packages', 'deployguard-imports'] as $dir) {
    $path = $upload_dir['basedir'] . '/' . $dir;
    if (is_dir($path)) {
        array_map('unlink', glob($path . '/*'));
        rmdir($path);
    }
}

// Remove the mu-plugin MaintenanceMode::ensureAjaxBypass() drops into
// wp-content/mu-plugins/ — it's inert once DeployGuard itself is gone, but
// there's no reason to leave a stray file with this plugin's name in it
// behind after an uninstall.
$mu_plugin_bypass = WPMU_PLUGIN_DIR . '/deployguard-maintenance-bypass.php';
if (file_exists($mu_plugin_bypass)) {
    unlink($mu_plugin_bypass);
}
// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
