<?php
/**
 * Settings screen — tabbed: General, Auto-backup, Features, Automatic
 * Updates, Update Notifications, Misc, (only when leftover installer/backup
 * files are detected in ABSPATH) Cleanup, and (free tier only) Upgrade.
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

// Computed before $deployguard_tabs so the Cleanup tab below can be added
// conditionally — like the Upgrade tab, it only exists in the tab list at
// all when relevant, rather than always showing as an empty/irrelevant tab.
$deployguard_leftover_items = \DeployGuard\Admin\SettingsAdmin::detectLeftoverInstallerFiles();

$deployguard_tabs = [
    'general'     => __('General', 'deployguard'),
    'auto_backup' => __('Auto-backup', 'deployguard'),
    'auto_update' => __('Automatic Updates', 'deployguard'),
    'notify'      => __('Update Notifications', 'deployguard'),
    'misc'        => __('Misc', 'deployguard'),
];
if (!empty($deployguard_leftover_items)) {
    $deployguard_tabs['cleanup'] = __('Cleanup', 'deployguard');
}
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

$settings = (array) get_option('deployguard_auto_backup', []);
$plugins  = !isset($settings['plugins']) ? true : (bool) $settings['plugins'];
$themes   = !isset($settings['themes'])  ? true : (bool) $settings['themes'];
$core     = !empty($settings['core']);
$block    = !empty($settings['block_on_failure']);
$retention_days = isset($settings['retention_days']) ? max(0, (int) $settings['retention_days']) : 0;

$reinstall_settings = (array) get_option('deployguard_reinstall', []);
$reinstall_skip      = !empty($reinstall_settings['skip_backup']);

$export_settings = (array) get_option('deployguard_export', []);
$export_verbose  = !empty($export_settings['verbose']);

$deploy_tracking_settings = (array) get_option('deployguard_deploy_tracking', []);
$deploy_tracking_enabled  = !isset($deploy_tracking_settings['enabled']) ? true : (bool) $deploy_tracking_settings['enabled'];

$uninstall_settings   = (array) get_option('deployguard_uninstall', []);
$uninstall_remove_all = !empty($uninstall_settings['remove_all_data']);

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
?>
<div class="wrap deployguard-wrap">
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
    <div class="deployguard-card">
        <div class="deployguard-section">
            <p class="deployguard-option-section"><?php esc_html_e('General', 'deployguard'); ?></p>
            <p><?php esc_html_e('Site-wide DeployGuard settings.', 'deployguard'); ?></p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('deployguard_general_nonce'); ?>
                <input type="hidden" name="action" value="deployguard_save_general" />
                <input type="hidden" name="tab" value="general" />

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Domain Root Override', 'deployguard'); ?></th>
                        <td>
                            <input type="text" name="deployguard_domain_root" class="regular-text" value="<?php echo esc_attr($domain_root_display); ?>" />
                            <p class="description">
                                <?php esc_html_e('Auto-generated export filenames include a short label derived from your site\'s domain (e.g. "dg-example-full-backup-...deployguard.zip"). This shows the value currently in use — edit it to override, or clear the field to go back to auto-detecting it from your site URL.', 'deployguard'); ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <?php submit_button(__('Save General Settings', 'deployguard')); ?>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($active_tab === 'auto_backup') : ?>
    <div class="deployguard-card">
        <div class="deployguard-section">
            <p class="deployguard-option-section"><?php esc_html_e('Auto-backup Before Updates', 'deployguard'); ?></p>
            <p><?php esc_html_e('Automatically create a backup package before any WordPress update. Backup packages appear on the Packages page and can be restored via the Import wizard.', 'deployguard'); ?></p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('deployguard_auto_backup_nonce'); ?>
                <input type="hidden" name="action" value="deployguard_save_auto_backup" />
                <input type="hidden" name="tab" value="auto_backup" />

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Auto-backup Before Updates', 'deployguard'); ?></th>
                        <td>
                            <fieldset>
                                <label>
                                    <input type="checkbox" name="deployguard_ab_plugins" value="1" <?php checked($plugins); ?> />
                                    <?php esc_html_e('Plugins', 'deployguard'); ?>
                                </label><br>
                                <p class="description" style="margin-left:24px;margin-bottom:8px">
                                    <?php esc_html_e('Back up each plugin before it is updated (manual or automatic). One package per plugin.', 'deployguard'); ?>
                                </p>

                                <label>
                                    <input type="checkbox" name="deployguard_ab_themes" value="1" <?php checked($themes); ?> />
                                    <?php esc_html_e('Themes', 'deployguard'); ?>
                                </label><br>
                                <p class="description" style="margin-left:24px;margin-bottom:8px">
                                    <?php esc_html_e('Back up each theme before it is updated.', 'deployguard'); ?>
                                </p>

                                <label>
                                    <input type="checkbox" name="deployguard_ab_core" value="1" <?php checked($core); ?> />
                                    <?php esc_html_e('WordPress Core', 'deployguard'); ?>
                                </label><br>
                                <p class="description" style="margin-left:24px">
                                    <?php esc_html_e('Back up wp-admin and wp-includes before a core update. Packages are typically 30–60 MB. Off by default.', 'deployguard'); ?>
                                </p>
                            </fieldset>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('If Backup Fails', 'deployguard'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="deployguard_ab_block_on_failure" value="1" <?php checked($block); ?> />
                                <?php esc_html_e('Block the update if the backup fails', 'deployguard'); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e('When unchecked (default), a backup failure is logged but the update proceeds. Enable this if you want to be certain a backup exists before every update.', 'deployguard'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Delete Auto-backups After', 'deployguard'); ?></th>
                        <td>
                            <input type="number" min="0" step="1" style="width:6em"
                                   name="deployguard_ab_retention_days" value="<?php echo esc_attr($retention_days); ?>" />
                            <?php esc_html_e('days', 'deployguard'); ?>
                            <p class="description">
                                <?php esc_html_e('0 = never delete automatically. The most recent auto-backup for each plugin, theme, or WordPress Core is always kept, no matter how old. Manual backups and exports are never affected by this setting.', 'deployguard'); ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <?php submit_button(__('Save Auto-backup Settings', 'deployguard')); ?>
            </form>
        </div>
    </div>
    <?php endif; ?>


    <?php if ($active_tab === 'auto_update') : ?>
    <div class="deployguard-card">
    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('Automatic Updates', 'deployguard'); ?></p>
    <p>
        <?php esc_html_e('Controls WordPress\'s own silent/background updater only — manual updates from wp-admin, Safe Update, and Reinstall are never affected by these settings.', 'deployguard'); ?>
    </p>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('deployguard_auto_update_settings_nonce'); ?>
        <input type="hidden" name="action" value="deployguard_save_auto_update" />
        <input type="hidden" name="tab" value="auto_update" />

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('WordPress Core', 'deployguard'); ?></th>
                <td>
                    <select name="deployguard_au_core" <?php disabled(!$core_native_enabled); ?>>
                        <option value="default" <?php selected($auto_update_settings['core'], 'default'); ?>><?php esc_html_e('Default (no change)', 'deployguard'); ?></option>
                        <option value="none" <?php selected($auto_update_settings['core'], 'none'); ?>><?php esc_html_e('None', 'deployguard'); ?></option>
                        <option value="minor" <?php selected($auto_update_settings['core'], 'minor'); ?>><?php esc_html_e('Minor only', 'deployguard'); ?></option>
                        <option value="major" <?php selected($auto_update_settings['core'], 'major'); ?>><?php esc_html_e('Minor and major', 'deployguard'); ?></option>
                    </select>
                    <p class="description">
                        <?php esc_html_e('"Default (no change)" leaves WordPress\'s own behaviour untouched (out of the box that\'s "Minor only" — security/maintenance releases update automatically, major versions do not). The other options explicitly override it.', 'deployguard'); ?>
                    </p>
                    <?php if (!$core_native_enabled) : ?>
                        <div style="margin-top:14px;">
                            <p class="description" style="color:#b32d2e;">
                                <?php esc_html_e('Automatic updates are not currently active for WordPress core.', 'deployguard'); ?>
                            </p>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px;">
                                <?php wp_nonce_field('deployguard_enable_native_auto_update_nonce'); ?>
                                <input type="hidden" name="action" value="deployguard_enable_native_auto_update" />
                                <input type="hidden" name="target" value="core" />
                                <?php submit_button(__('Enable Core Auto-Updates', 'deployguard'), 'secondary', 'submit', false); ?>
                            </form>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Plugins', 'deployguard'); ?></th>
                <td>
                    <select name="deployguard_au_plugins" <?php disabled(!$plugins_native_enabled); ?>>
                        <option value="default" <?php selected($auto_update_settings['plugins'], 'default'); ?>><?php esc_html_e('Default (no change)', 'deployguard'); ?></option>
                        <option value="none" <?php selected($auto_update_settings['plugins'], 'none'); ?>><?php esc_html_e('None', 'deployguard'); ?></option>
                        <option value="minor" <?php selected($auto_update_settings['plugins'], 'minor'); ?>><?php esc_html_e('Minor only', 'deployguard'); ?></option>
                        <option value="major" <?php selected($auto_update_settings['plugins'], 'major'); ?>><?php esc_html_e('Minor and major', 'deployguard'); ?></option>
                    </select>
                    <p class="description">
                        <?php esc_html_e('"Default (no change)" leaves each plugin\'s existing "Enable auto-updates" toggle (Plugins page) exactly as it is. "None" disables auto-update for every plugin regardless of that toggle. "Minor only"/"Minor and major" only apply to plugins already individually enabled there — neither turns on auto-update for a plugin that isn\'t. The minor/major distinction is a best-effort guess based on comparing version numbers, since plugins don\'t all follow the same versioning scheme WordPress core does.', 'deployguard'); ?>
                    </p>
                    <?php if (!$plugins_native_enabled) : ?>
                        <div style="margin-top:14px;">
                            <p class="description" style="color:#b32d2e;">
                                <?php esc_html_e('No plugins currently have automatic updates enabled.', 'deployguard'); ?>
                            </p>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px;">
                                <?php wp_nonce_field('deployguard_enable_native_auto_update_nonce'); ?>
                                <input type="hidden" name="action" value="deployguard_enable_native_auto_update" />
                                <input type="hidden" name="target" value="plugins" />
                                <?php submit_button(__('Enable Auto-Updates for All Plugins', 'deployguard'), 'secondary', 'submit', false); ?>
                            </form>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Themes', 'deployguard'); ?></th>
                <td>
                    <select name="deployguard_au_themes" <?php disabled(!$theme_native_enabled); ?>>
                        <option value="default" <?php selected($auto_update_settings['themes'], 'default'); ?>><?php esc_html_e('Default (no change)', 'deployguard'); ?></option>
                        <option value="none" <?php selected($auto_update_settings['themes'], 'none'); ?>><?php esc_html_e('None', 'deployguard'); ?></option>
                        <option value="minor" <?php selected($auto_update_settings['themes'], 'minor'); ?>><?php esc_html_e('Minor only', 'deployguard'); ?></option>
                        <option value="major" <?php selected($auto_update_settings['themes'], 'major'); ?>><?php esc_html_e('Minor and major', 'deployguard'); ?></option>
                    </select>
                    <p class="description">
                        <?php esc_html_e('Same behaviour as Plugins above, applied to the individual "Enable auto-updates" toggle on the Themes page.', 'deployguard'); ?>
                    </p>
                    <?php if (!$theme_native_enabled) : ?>
                        <div style="margin-top:14px;">
                            <p class="description" style="color:#b32d2e;">
                                <?php
                                printf(
                                    /* translators: %s: current theme's stylesheet slug */
                                    esc_html__('Automatic updates are not enabled for the current theme (%s).', 'deployguard'),
                                    '<code>' . esc_html($current_stylesheet) . '</code>'
                                );
                                ?>
                            </p>
                            <div style="margin-top:10px;">
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;">
                                    <?php wp_nonce_field('deployguard_enable_native_auto_update_nonce'); ?>
                                    <input type="hidden" name="action" value="deployguard_enable_native_auto_update" />
                                    <input type="hidden" name="target" value="theme_current" />
                                    <?php submit_button(__('Enable for Current Theme', 'deployguard'), 'secondary', 'submit', false); ?>
                                </form>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block; margin-left:8px;">
                                    <?php wp_nonce_field('deployguard_enable_native_auto_update_nonce'); ?>
                                    <input type="hidden" name="action" value="deployguard_enable_native_auto_update" />
                                    <input type="hidden" name="target" value="themes_all" />
                                    <?php submit_button(__('Enable for All Themes', 'deployguard'), 'secondary', 'submit', false); ?>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Automatic Update Settings', 'deployguard')); ?>
    </form>
    </div>
    </div>
    <?php endif; ?>

    <?php if ($active_tab === 'notify') : ?>
    <div class="deployguard-card">
    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('Update Notifications', 'deployguard'); ?></p>
    <p>
        <?php esc_html_e('Email a summary whenever a plugin, theme, or WordPress core update completes — manual, Safe Update, or automatic.', 'deployguard'); ?>
    </p>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('deployguard_update_notify_nonce'); ?>
        <input type="hidden" name="action" value="deployguard_save_update_notify" />
        <input type="hidden" name="tab" value="notify" />

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Email on Update', 'deployguard'); ?></th>
                <td>
                    <fieldset>
                        <label>
                            <input type="checkbox" name="deployguard_notify_plugins_themes" id="deployguard-notify-plugins-themes" value="1" <?php checked($notify_plugtheme); ?> />
                            <?php esc_html_e('Plugins & Themes', 'deployguard'); ?>
                        </label><br>
                        <label>
                            <input type="checkbox" name="deployguard_notify_core" id="deployguard-notify-core" value="1" <?php checked($notify_core); ?> />
                            <?php esc_html_e('WordPress Core', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Use this feature to see what backups are created, replacing WordPress\'s default emails.', 'deployguard'); ?>
                        </p>
                        <p class="notice notice-warning inline" id="deployguard-notify-warning" style="margin:8px 0 0;padding:8px 12px;<?php echo $notify_any_enabled ? '' : 'display:none'; ?>">
                            <?php esc_html_e('Enabling either of these suppresses WordPress\'s own native update email for that type, to avoid sending two emails for the same event — but this plugin\'s email doesn\'t distinguish success from failure the way WordPress\'s native one does, so you\'ll lose that failure-specific detail.', 'deployguard'); ?>
                        </p>
                    </fieldset>
                </td>
            </tr>
            <tr id="deployguard-notify-heading-row" style="<?php echo $notify_any_enabled ? '' : 'display:none'; ?>">
                <th scope="row"><?php esc_html_e('Custom Heading Text', 'deployguard'); ?></th>
                <td>
                    <textarea name="deployguard_notify_heading_text" class="large-text" rows="4" placeholder="<?php esc_attr_e('The following were updated:', 'deployguard'); ?>"><?php echo esc_textarea($notify_heading_text); ?></textarea>
                    <p class="description">
                        <?php esc_html_e('Replaces the default "The following were updated:" line in the email above (whichever update types are enabled). Leave blank to keep the default. HTML is allowed.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Which Updates', 'deployguard'); ?></th>
                <td>
                    <fieldset>
                        <label>
                            <input type="radio" name="deployguard_notify_scope" value="all" <?php checked($notify_scope, 'all'); ?> />
                            <?php esc_html_e('Any update — manual, Safe Update, or automatic', 'deployguard'); ?>
                        </label><br>
                        <label>
                            <input type="radio" name="deployguard_notify_scope" value="auto_only" <?php checked($notify_scope, 'auto_only'); ?> />
                            <?php esc_html_e('Automatic updates only — WordPress\'s own silent background updater', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('"Automatic updates only" excludes updates you (or Safe Update / Reinstall) triggered yourself — you already know about those.', 'deployguard'); ?>
                        </p>
                    </fieldset>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Daily Summary', 'deployguard'); ?></th>
                <td>
                    <fieldset>
                        <label>
                            <input type="checkbox" name="deployguard_daily_summary_enabled" id="deployguard-daily-summary-enabled" value="1" <?php checked($daily_summary_enabled); ?> />
                            <?php esc_html_e('Send a daily summary email', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('One email per day listing everything that updated — independent of the Email on Update and Which Updates settings above, so it keeps working even if those are configured to send nothing. Covers manual, Safe Update, and automatic updates alike, sent to the Notify Email address below. Skipped on days with no updates.', 'deployguard'); ?>
                        </p>
                        <p style="margin-top:8px">
                            <label for="deployguard-daily-summary-hour"><?php esc_html_e('Send around:', 'deployguard'); ?></label>
                            <select name="deployguard_daily_summary_hour" id="deployguard-daily-summary-hour">
                                <?php for ($h = 0; $h < 24; $h++) :
                                    $label = date_i18n('g:i A', strtotime(sprintf('%02d:00', $h))); ?>
                                    <option value="<?php echo esc_attr($h); ?>" <?php selected($daily_summary_hour, $h); ?>><?php echo esc_html($label); ?></option>
                                <?php endfor; ?>
                            </select>
                            <span class="description"><?php esc_html_e('Site time. Checked hourly, so the actual send may land up to an hour after this.', 'deployguard'); ?></span>
                        </p>
                    </fieldset>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Notify Email', 'deployguard'); ?></th>
                <td>
                    <input type="email" name="deployguard_notify_email" class="regular-text" value="<?php echo esc_attr($notify_email); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>" />
                    <p class="description">
                        <?php esc_html_e('Leave blank to use the site\'s admin email.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Update Notification Settings', 'deployguard')); ?>
    </form>

    <script>
    (function () {
        var core = document.getElementById('deployguard-notify-core');
        var plugtheme = document.getElementById('deployguard-notify-plugins-themes');
        var warning = document.getElementById('deployguard-notify-warning');
        var headingRow = document.getElementById('deployguard-notify-heading-row');
        function refresh() {
            var show = (core && core.checked) || (plugtheme && plugtheme.checked);
            if (warning) { warning.style.display = show ? '' : 'none'; }
            if (headingRow) { headingRow.style.display = show ? '' : 'none'; }
        }
        if (core) { core.addEventListener('change', refresh); }
        if (plugtheme) { plugtheme.addEventListener('change', refresh); }
    })();
    </script>
    </div>
    </div>
    <?php endif; ?>

    <?php if ($active_tab === 'misc') : ?>
    <div class="deployguard-card">
    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('Verbose Logging', 'deployguard'); ?></p>
    <p>
        <?php esc_html_e('Controls how much detail appears in the progress log while an export or import/restore runs.', 'deployguard'); ?>
    </p>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('deployguard_export_settings_nonce'); ?>
        <input type="hidden" name="action" value="deployguard_save_export_settings" />
        <input type="hidden" name="tab" value="misc" />

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Verbose Logging', 'deployguard'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="deployguard_export_verbose" value="1" <?php checked($export_verbose); ?> />
                        <?php esc_html_e('Show every database table, file, and batch individually as it exports or imports', 'deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('When unchecked (default), the progress log shows a single summary line per phase instead — e.g. "Exported 20 database tables" while exporting, or "Restored 342 files" / "All tables imported" while restoring — rather than one line per table, file, or batch. Applies to both exporting and importing/restoring packages.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Logging Settings', 'deployguard')); ?>
    </form>
    </div>

    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('On Uninstall', 'deployguard'); ?></p>
    <p class="description">
        <?php esc_html_e('Controls what happens when DeployGuard is deleted from the Plugins screen — not on plain deactivation, only a full removal.', 'deployguard'); ?>
    </p>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('deployguard_uninstall_nonce'); ?>
        <input type="hidden" name="action" value="deployguard_save_uninstall" />
        <input type="hidden" name="tab" value="misc" />

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Remove All Data', 'deployguard'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="deployguard_uninstall_remove_all_data" value="1" <?php checked($uninstall_remove_all); ?> />
                        <?php esc_html_e('Delete all DeployGuard packages and database tables when the plugin is deleted', 'deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('When checked, deleting DeployGuard also permanently removes every package under wp-content/deployguard-packages, -imports, and -tmp — including real backup ZIP files you may still want — plus any leftover internal database tables. Unchecked (default), those are left in place so backups survive removing the plugin; nothing is deleted until you delete the files yourself.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Uninstall Settings', 'deployguard')); ?>
    </form>
    </div>

    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('Reset Settings', 'deployguard'); ?></p>
    <p class="description">
        <?php esc_html_e('Deletes every DeployGuard setting on this screen (General, Auto-backup, Features, Reinstall, Misc, Deploy Change Tracking preference, On Uninstall, Automatic Updates, Update Notifications) and restores their defaults. Does not affect packages, import history, remembered export package names, or the change tracker\'s own recorded baseline — use "Reset Current Export Baseline" above for that.', 'deployguard'); ?>
    </p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Reset all DeployGuard settings to their defaults? This cannot be undone.', 'deployguard')); ?>');">
        <?php wp_nonce_field('deployguard_reset_settings_nonce'); ?>
        <input type="hidden" name="action" value="deployguard_reset_settings" />
        <?php submit_button(__('Reset All Settings', 'deployguard'), 'secondary', 'submit', false); ?>
    </form>
    </div>

    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('Regenerate Missing Image Sizes', 'deployguard'); ?></p>
    <p class="description">
        <?php esc_html_e('A Full Backup made with "Include Generated Image Sizes" unchecked regenerates thumbnail/medium/large sizes automatically during restore. Use this if that didn\'t complete on its own (e.g. WP-Cron not running), or to repair any attachment with missing image sizes for any other reason. Safe to run any time — it only regenerates what\'s actually missing on disk.', 'deployguard'); ?>
    </p>
    <p>
        <button type="button" id="deployguard-regen-thumbs-btn" class="button button-secondary"><?php esc_html_e('Regenerate Missing Image Sizes', 'deployguard'); ?></button>
        <span id="deployguard-regen-thumbs-status" style="margin-left:8px"></span>
    </p>
    </div>
    </div>
    <?php endif; ?>

    <?php if ($active_tab === 'cleanup') : ?>
    <div class="deployguard-card">
    <div class="deployguard-section">
    <p class="deployguard-option-section"><?php esc_html_e('Clean Up Leftover Installer Files', 'deployguard'); ?></p>
    <p class="description">
        <?php esc_html_e('The standalone dg-installer.php restore tool (bundled with every Full Backup) is normally removed via its own "Delete Installer" button once a restore finishes. These were found sitting in your WordPress root — leaving them in place means a live restore tool and/or a full site backup (database + files) stays publicly reachable indefinitely.', 'deployguard'); ?>
    </p>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Permanently delete the selected leftover installer/backup files? This cannot be undone.', 'deployguard')); ?>');">
        <?php wp_nonce_field('deployguard_cleanup_leftovers_nonce'); ?>
        <input type="hidden" name="action" value="deployguard_cleanup_leftovers" />

        <table class="form-table" role="presentation">
            <?php foreach ($deployguard_leftover_items as $deployguard_i => $deployguard_item) : ?>
            <tr>
                <th scope="row"></th>
                <td>
                    <label>
                        <input type="checkbox" name="deployguard_cleanup_items[]" value="<?php echo esc_attr((string) $deployguard_i); ?>" checked="checked" />
                        <code><?php echo esc_html($deployguard_item['name']); ?></code>
                        (<?php echo esc_html(size_format($deployguard_item['size'])); ?>)
                    </label>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>

        <?php submit_button(__('Delete Selected', 'deployguard'), 'secondary', 'submit', false); ?>
    </form>
    </div>
    </div>
    <?php endif; ?>


    </div>
</div>
