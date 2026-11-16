<?php
/**
 * Settings screen — "Update Notifications" tab content. Required from
 * templates/settings/index.php, which computes every local variable used
 * below ($notify_plugtheme, $notify_core, $notify_any_enabled,
 * $notify_heading_text, $notify_scope, $daily_summary_enabled,
 * $daily_summary_hour, $daily_summary_replace_default_emails, $notify_email)
 * before the tab switch.
 */
defined('ABSPATH') || exit;
// Plugin Check: this template is required from inside a method (AdminMenu, via templates/settings/index.php), so
// every variable below is local to that method, not a global, and can't
// clash with another plugin. PHPCS can't see the include context, hence
// one file-level exception rather than one per variable.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="deployguard-card">
<div class="deployguard-section">
<p class="deployguard-option-section"><?php esc_html_e('Update Notifications', 'slnwp-deployguard'); ?></p>
<p>
    <?php esc_html_e('Get an email when a plugin, theme, or WordPress core update completes. By default you only hear about automatic updates; choose "Any update" below to include the ones you run yourself.', 'slnwp-deployguard'); ?>
</p>

<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php wp_nonce_field('deployguard_update_notify_nonce'); ?>
    <input type="hidden" name="action" value="deployguard_save_update_notify" />
    <input type="hidden" name="tab" value="notify" />

    <div class="deployguard-option-rows">
        <div class="deployguard-option-group">
        <div class="deployguard-option-row">
            <p class="deployguard-option-section"><?php esc_html_e('Email on Update', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <fieldset>
                    <label>
                        <input type="checkbox" name="deployguard_notify_plugins_themes" id="deployguard-notify-plugins-themes" value="1" <?php checked($notify_plugtheme); ?> />
                        <?php esc_html_e('Plugins & Themes', 'slnwp-deployguard'); ?>
                    </label><br>
                    <label>
                        <input type="checkbox" name="deployguard_notify_core" id="deployguard-notify-core" value="1" <?php checked($notify_core); ?> />
                        <?php esc_html_e('WordPress Core', 'slnwp-deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('Use this feature to see what backups are created, replacing WordPress\'s default emails.', 'slnwp-deployguard'); ?>
                    </p>
                    <p class="notice notice-warning inline" id="deployguard-notify-warning" style="margin:8px 0 0;padding:8px 12px;<?php echo $notify_any_enabled ? '' : 'display:none'; ?>">
                        <?php esc_html_e('Enabling either of these suppresses WordPress\'s own native update email for that type, to avoid sending two emails for the same event — but this plugin\'s email doesn\'t distinguish success from failure the way WordPress\'s native one does, so you\'ll lose that failure-specific detail.', 'slnwp-deployguard'); ?>
                    </p>
                </fieldset>
            </div>
        </div>
        <div class="deployguard-option-row" id="deployguard-notify-heading-row" style="<?php echo $notify_any_enabled ? '' : 'display:none'; ?>">
            <p class="deployguard-option-section" id="deployguard-notify-heading-th"><?php esc_html_e('Custom Heading Text', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <textarea name="deployguard_notify_heading_text" aria-labelledby="deployguard-notify-heading-th" class="large-text" rows="4" placeholder="<?php esc_attr_e('The following were updated:', 'slnwp-deployguard'); ?>"><?php echo esc_textarea($notify_heading_text); ?></textarea>
                <p class="description">
                    <?php esc_html_e('Replaces the default "The following were updated:" line in the email above (whichever update types are enabled). Leave blank to keep the default. HTML is allowed.', 'slnwp-deployguard'); ?>
                </p>
            </div>
        </div>
        <div class="deployguard-option-row">
            <p class="deployguard-option-section"><?php esc_html_e('Which Updates', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <fieldset>
                    <label>
                        <input type="radio" name="deployguard_notify_scope" value="all" <?php checked($notify_scope, 'all'); ?> />
                        <?php esc_html_e('Any update — manual, Safe Update, or automatic', 'slnwp-deployguard'); ?>
                    </label><br>
                    <label>
                        <input type="radio" name="deployguard_notify_scope" value="auto_only" <?php checked($notify_scope, 'auto_only'); ?> />
                        <?php esc_html_e('Automatic updates only — WordPress\'s own silent background updater', 'slnwp-deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('"Automatic updates only" excludes updates you (or Safe Update / Reinstall) triggered yourself — you already know about those.', 'slnwp-deployguard'); ?>
                    </p>
                </fieldset>
            </div>
        </div>
        </div>
        <div class="deployguard-option-group">
        <div class="deployguard-option-row">
            <p class="deployguard-option-section"><?php esc_html_e('Daily Summary', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <fieldset>
                    <label>
                        <input type="checkbox" name="deployguard_daily_summary_enabled" id="deployguard-daily-summary-enabled" value="1" <?php checked($daily_summary_enabled); ?> />
                        <?php esc_html_e('Send a daily summary email', 'slnwp-deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('One email per day listing everything that updated — independent of the Email on Update and Which Updates settings above, so it keeps working even if those are configured to send nothing. Covers manual, Safe Update, and automatic updates alike, sent to the Notify Email address below. Skipped on days with no updates.', 'slnwp-deployguard'); ?>
                    </p>
                    <p style="margin-top:8px">
                        <label for="deployguard-daily-summary-hour"><?php esc_html_e('Send around:', 'slnwp-deployguard'); ?></label>
                        <select name="deployguard_daily_summary_hour" id="deployguard-daily-summary-hour">
                            <?php for ($h = 0; $h < 24; $h++) :
                                $label = date_i18n('g:i A', strtotime(sprintf('%02d:00', $h))); ?>
                                <option value="<?php echo esc_attr($h); ?>" <?php selected($daily_summary_hour, $h); ?>><?php echo esc_html($label); ?></option>
                            <?php endfor; ?>
                        </select>
                        <span class="description"><?php esc_html_e('Site time. Checked hourly, so the actual send may land up to an hour after this.', 'slnwp-deployguard'); ?></span>
                    </p>
                    <div id="deployguard-daily-summary-replace-row" style="margin-top:8px<?php echo $daily_summary_enabled ? '' : ';display:none'; ?>">
                        <label>
                            <input type="checkbox" name="deployguard_daily_summary_replace_default_emails" value="1" <?php checked($daily_summary_replace_default_emails); ?> />
                            <?php esc_html_e('Replace WordPress\'s default update emails with this digest', 'slnwp-deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Suppresses WordPress\'s own native per-update email (the one it sends automatically after a background auto-update) for any plugin, theme, or core update that made it into today\'s digest — so you get one summary a day instead of a summary plus a separate native email for the same updates. Like "Email on Update" above, WordPress\'s native email calls out per-item failures that this digest doesn\'t distinguish, and this only ever affects WordPress\'s own silent background updater — it has no native email to suppress for updates you (or Safe Update / Reinstall) trigger yourself.', 'slnwp-deployguard'); ?>
                        </p>
                    </div>
                </fieldset>
            </div>
        </div>
        <div class="deployguard-option-row">
            <p class="deployguard-option-section" id="deployguard-notify-email-th"><?php esc_html_e('Notify Email', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <input type="email" name="deployguard_notify_email" aria-labelledby="deployguard-notify-email-th" class="regular-text" value="<?php echo esc_attr($notify_email); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>" />
                <p class="description">
                    <?php esc_html_e('Leave blank to use the site\'s admin email.', 'slnwp-deployguard'); ?>
                </p>
            </div>
        </div>
        </div>
    </div>

    <?php submit_button(__('Save Update Notification Settings', 'slnwp-deployguard')); ?>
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

    var summaryEnabled = document.getElementById('deployguard-daily-summary-enabled');
    var summaryReplaceRow = document.getElementById('deployguard-daily-summary-replace-row');
    function refreshSummary() {
        if (summaryReplaceRow) { summaryReplaceRow.style.display = (summaryEnabled && summaryEnabled.checked) ? '' : 'none'; }
    }
    if (summaryEnabled) { summaryEnabled.addEventListener('change', refreshSummary); }
})();
</script>
</div>
</div>
