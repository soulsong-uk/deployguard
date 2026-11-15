<?php
/**
 * Settings screen — tabbed: General, Auto-backup, Features, Automatic
 * Updates, Update Notifications, Security, Cleanup, Misc, and (free tier
 * only) Upgrade.
 * Each form POSTs to admin-post.php and is handled by SettingsAdmin's
 * matching save*()/cleanupLeftovers() method; a hidden "tab" field on each
 * form makes the post-save redirect land back on the same tab. Tab
 * switching is real page navigation (?tab=X), no JS needed.
 */
defined('ABSPATH') || exit;
$deployguard_is_pro = \DeployGuard\Licensing\Tier::isPro();
// Dev-only visual aid (see DevPreview's own docblock) — '' for every real
// user; only ever renders anything for the plugin's own developer, so this
// is safe to echo unescaped everywhere below (it already escapes itself).
$deployguard_pro_badge = \DeployGuard\Licensing\DevPreview::badge();

// Cleanup tab is always present (unlike the Upgrade tab below, which really
// is conditional) — it now always hosts "Regenerate Missing Image Sizes",
// with the leftover-installer-files section inside it (tab-cleanup.php)
// staying conditional on this being non-empty.
$deployguard_leftover_items = \DeployGuard\Admin\SettingsAdmin::detectLeftoverInstallerFiles();

$deployguard_tabs = [
    'general'     => __('General', 'deployguard'),
    'auto_update' => __('Automatic Updates', 'deployguard'),
    'notify'      => __('Update Notifications', 'deployguard'),
    // 6th tab, deliberately positioned here (not appended at the end) —
    // see this feature's own design notes.
    'security'    => __('Security', 'deployguard'),
    'cleanup'     => __('Cleanup', 'deployguard'),
    'misc'        => __('Misc', 'deployguard'),
];
// Read-only tab navigation / "saved" notice display, not a state-changing
// action — no nonce is needed per WordPress's own security guidance (nonces
// protect POST-style mutations, not GET page views), hence .Recommended
// rather than .Missing severity; sanitize_key()/!empty() already cover input
// handling for these two.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$active_tab = sanitize_key($_GET['tab'] ?? 'general');
if (!array_key_exists($active_tab, $deployguard_tabs)) {
    $active_tab = 'general';
}

$general               = (array) get_option('deployguard_general', []);
$domain_root_override  = (string) ($general['domain_root_override'] ?? '');
$domain_root_display   = $domain_root_override !== '' ? $domain_root_override : \DeployGuard\Export\DomainRoot::detect();

$features       = (array) get_option('deployguard_features', []);
$safe_update_on = !isset($features['safe_update']) ? true : (bool) $features['safe_update'];
$reinstall_on   = !isset($features['reinstall'])   ? true : (bool) $features['reinstall'];
// Must default the same as SafeUpdateAdmin.
$safe_update_bundle_files = !isset($features['safe_update_bundle_files'])
    ? false
    : (bool) $features['safe_update_bundle_files'];

$settings = (array) get_option('deployguard_auto_backup', []);
$plugins  = !isset($settings['plugins']) ? true : (bool) $settings['plugins'];
$themes   = !isset($settings['themes'])  ? true : (bool) $settings['themes'];
$core     = !empty($settings['core']);
// Both default ON when never saved — must match AutoBackupHooks (2026-11-15).
$block    = !isset($settings['block_on_failure']) || (bool) $settings['block_on_failure'];
$bundle   = !isset($settings['bundle_plugin_files']) || (bool) $settings['bundle_plugin_files'];
// Defaults to 30 when never saved — see AutoBackupRetention::sweep()'s
// matching default (and AdminMenu's localized autoBackupRetentionDays) for
// why: this is the same "settings screen and enforcement must default
// identically" pattern as uninstall.php's On Uninstall toggles.
$retention_days = isset($settings['retention_days']) ? max(0, (int) $settings['retention_days']) : 30;

$reinstall_settings = (array) get_option('deployguard_reinstall', []);
// Checked when never saved. Must default the same as SafeUpdateAdmin.
$reinstall_skip      = !isset($reinstall_settings['skip_backup']) || (bool) $reinstall_settings['skip_backup'];

$export_settings = (array) get_option('deployguard_export', []);
$export_verbose  = !empty($export_settings['verbose']);

$deploy_tracking_settings = (array) get_option('deployguard_deploy_tracking', []);
$deploy_tracking_enabled  = !isset($deploy_tracking_settings['enabled']) ? true : (bool) $deploy_tracking_settings['enabled'];

$uninstall_settings = (array) get_option('deployguard_uninstall', []);
// Two independent toggles — see SettingsAdmin::saveUninstall()'s docblock
// for the risk-profile reasoning behind their different defaults.
// uninstall.php's own independent get_option() reads must default the same
// way as these, or a fresh install (never visited Settings) would show one
// state here while uninstall.php silently did something else.
$uninstall_remove_database_data = !isset($uninstall_settings['remove_database_data']) ? true : (bool) $uninstall_settings['remove_database_data'];
$uninstall_remove_packages      = !empty($uninstall_settings['remove_packages']);

$auto_update_defaults = ['core' => 'default', 'plugins' => 'default', 'themes' => 'default'];
$auto_update_settings = array_merge($auto_update_defaults, (array) get_option('deployguard_auto_update', []));

// DeployGuard's own policy above can only restrict/extend an item already
// individually opted into WordPress's own native auto-update toggle — it can
// never itself switch that native toggle on. These reflect whether anything
// would actually happen right now, independent of the policy value.
$current_stylesheet         = get_stylesheet();
$native_auto_update_themes  = (array) get_site_option('auto_update_themes', []);
$native_auto_update_plugins = (array) get_site_option('auto_update_plugins', []);
// Read-only: this ONLY reads the filter's current effective value to show the
// admin whether core auto-updates are actually enabled right now — it never
// calls add_filter() to register a callback and change WordPress's own
// update behavior. Flagged anyway since Plugin Check's update-modification
// check can't distinguish reading a core update filter from mutating it.
// 'allow_minor_auto_core_updates' is a WordPress CORE hook name (not one this
// plugin defines), so PrefixAllGlobals.NonPrefixedHooknameFound is also a
// false positive here — there's nothing to prefix, this isn't a new hook.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
$core_native_enabled    = (($auto_update_settings['core'] ?? 'default') !== 'none')
                            && (bool) apply_filters('allow_minor_auto_core_updates', true);
$theme_native_enabled   = in_array($current_stylesheet, $native_auto_update_themes, true);
$plugins_native_enabled = !empty($native_auto_update_plugins);

$notify_settings   = (array) get_option('deployguard_update_notify', []);
$notify_core       = !isset($notify_settings['notify_core']) ? false : (bool) $notify_settings['notify_core'];
// Defaults to checked (true) when never saved — matches
// UpdateNotificationHooks::maybeNotify()'s own default-on behavior for this
// setting (see its class docblock: "Plugins & Themes has no such native
// equivalent and defaults on"). Defaulting the checkbox to unchecked here
// while the enforcement code defaults to enabled meant a site that never
// saved this form showed "off" while still emailing on every update — the
// admin had no reason to click Save on a checkbox that already looked correct.
$notify_plugtheme  = !isset($notify_settings['notify_plugins_themes']) ? true : (bool) $notify_settings['notify_plugins_themes'];
$notify_email      = $notify_settings['email'] ?? '';
$notify_scope      = ($notify_settings['scope'] ?? 'auto_only') === 'all' ? 'all' : 'auto_only';
$notify_heading_text = $notify_settings['heading_text'] ?? '';
$notify_any_enabled  = $notify_core || $notify_plugtheme;

$daily_summary_settings = (array) get_option('deployguard_daily_summary', []);
$daily_summary_enabled  = !isset($daily_summary_settings['enabled']) ? false : (bool) $daily_summary_settings['enabled'];
$daily_summary_hour     = isset($daily_summary_settings['hour']) ? max(0, min(23, (int) $daily_summary_settings['hour'])) : 6;
$daily_summary_replace_default_emails = !empty($daily_summary_settings['replace_default_emails']);

$plugin_integrity_settings = (array) get_option(\DeployGuard\Notifications\PluginIntegrityHooks::OPTION, []);
$plugin_integrity_enabled  = !empty($plugin_integrity_settings['enabled']);
$plugin_integrity_email    = $plugin_integrity_settings['email'] ?? '';
$plugin_integrity_quarantine = ($plugin_integrity_settings['on_detect'] ?? '') === \DeployGuard\Notifications\PluginIntegrityHooks::ON_DETECT_QUARANTINE;

// Master on/off switch for the "create/reset an admin account" Full Backup
// restore feature (see ImportManager::createOrResetAdminAfterFullRestore()) —
// separate from that feature's own per-restore opt-in checkbox (unchecked by
// default there). Defaults to enabled/true when never saved, since the
// per-restore checkbox already means this can only ever matter to someone
// who deliberately turns it off. Only gates the in-admin Import Wizard's
// Full Restore path — the standalone installer has no live Settings to
// check at all (see that feature's own docblock for why).
$admin_account_reset_settings = (array) get_option('deployguard_admin_account_reset', []);
$admin_account_reset_enabled  = !isset($admin_account_reset_settings['enabled']) ? true : (bool) $admin_account_reset_settings['enabled'];

// "Require the database password to run the installer" — off unless saved
// on (see SettingsAdmin::saveInstallerSecurity()).
$installer_require_db_password = !empty(((array) get_option('deployguard_installer_security', []))['require_db_password']);
?>
<div class="wrap deployguard-wrap deployguard-settings-page">
    <h1><?php esc_html_e('DeployGuard — Settings', 'deployguard'); ?></h1>

    <?php if (!empty($_GET['updated'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'deployguard'); ?></p></div>
    <?php endif; ?>

    <h2 class="nav-tab-wrapper">
        <?php foreach ($deployguard_tabs as $deployguard_tab_key => $deployguard_tab_label) : ?>
            <a href="<?php echo esc_url(add_query_arg(['page' => 'deployguard-settings', 'tab' => $deployguard_tab_key], admin_url('admin.php'))); ?>" class="nav-tab<?php echo $active_tab === $deployguard_tab_key ? ' nav-tab-active' : ''; ?>"><?php echo esc_html($deployguard_tab_label); ?></a>
        <?php endforeach; ?>
    </h2>

    <div style="margin-top:20px">

    <?php if ($active_tab === 'general') : ?>
        <?php require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/tab-general.php'; ?>
    <?php endif; ?>



    <?php if ($active_tab === 'auto_update') : ?>
        <?php require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/tab-auto-update.php'; ?>
    <?php endif; ?>

    <?php if ($active_tab === 'notify') : ?>
        <?php require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/tab-notify.php'; ?>
    <?php endif; ?>

    <?php if ($active_tab === 'security') : ?>
        <?php require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/tab-security.php'; ?>
    <?php endif; ?>

    <?php if ($active_tab === 'misc') : ?>
        <?php require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/tab-misc.php'; ?>
    <?php endif; ?>

    <?php if ($active_tab === 'cleanup') : ?>
        <?php require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/tab-cleanup.php'; ?>
    <?php endif; ?>


    </div>
</div>
