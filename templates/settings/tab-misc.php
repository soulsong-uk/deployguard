<?php
/**
 * Settings screen — "Misc" tab content (Verbose Logging, On Uninstall,
 * Reset Settings). Required from templates/settings/index.php, which
 * computes $export_verbose, $uninstall_remove_database_data, and
 * $uninstall_remove_packages before the tab switch.
 * "Regenerate Missing Image Sizes" used to live here — moved to the Cleanup
 * tab (templates/settings/tab-cleanup.php), alongside the same background-
 * regen status the admin bar and import wizard now surface.
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card deployguard-card--columns">
<div class="deployguard-section-group">
<div class="deployguard-section">
<p class="deployguard-option-section"><?php esc_html_e('On Uninstall', 'slnwp-deployguard'); ?></p>
<p class="description">
    <?php esc_html_e('Controls what happens when DeployGuard is deleted from the Plugins screen — not on plain deactivation, only a full removal.', 'slnwp-deployguard'); ?>
</p>

<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php wp_nonce_field('deployguard_uninstall_nonce'); ?>
    <input type="hidden" name="action" value="deployguard_save_uninstall" />
    <input type="hidden" name="tab" value="misc" />

    <div class="deployguard-option-rows">
        <div class="deployguard-option-row">
            <p class="deployguard-option-section"><?php esc_html_e('Remove All Data', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <label>
                    <input type="checkbox" name="deployguard_uninstall_remove_database_data" value="1" <?php checked($uninstall_remove_database_data); ?> />
                    <?php esc_html_e('Delete all DeployGuard settings and database data when the plugin is deleted', 'slnwp-deployguard'); ?>
                </label>
                <p class="description">
                    <?php esc_html_e('Checked (default), deleting DeployGuard also permanently removes every setting configured on this Settings screen (General, Auto-backup, Features, Export, Update Notifications, Automatic Updates, Daily Summary, this On Uninstall setting itself, etc.) along with any leftover internal staging tables — none of this is content, just configuration and bookkeeping. Uncheck this if you plan to reinstall later and want your settings to still be there. This does not affect your packages — see Remove Packages below for those.', 'slnwp-deployguard'); ?>
                </p>
            </div>
        </div>
        <div class="deployguard-option-row">
            <p class="deployguard-option-section"><?php esc_html_e('Remove Packages', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <label>
                    <input type="checkbox" name="deployguard_uninstall_remove_packages" value="1" <?php checked($uninstall_remove_packages); ?> />
                    <?php esc_html_e('Delete all DeployGuard packages when the plugin is deleted', 'slnwp-deployguard'); ?>
                </label>
                <p class="description">
                    <?php esc_html_e('Unchecked (default), deleting DeployGuard leaves every package under wp-content/deployguard-packages, -imports, and -tmp in place — these are real backup ZIP files you may still want, so nothing here is deleted until you delete the files yourself. The same goes for wp-content/deployguard-quarantine, where quarantined plugins are kept. Check this only if you genuinely want all of those removed too.', 'slnwp-deployguard'); ?>
                </p>
            </div>
        </div>
    </div>

    <?php submit_button(__('Save Uninstall Settings', 'slnwp-deployguard')); ?>
</form>
</div>

<div class="deployguard-section deployguard-section--last-in-one-column">
<p class="deployguard-option-section"><?php esc_html_e('Reset Settings', 'slnwp-deployguard'); ?></p>
<p class="description">
    <?php esc_html_e('Deletes every DeployGuard setting on this screen (General, Auto-backup, Features, Reinstall, Advanced, Misc, Deploy Change Tracking preference, On Uninstall, Automatic Updates, Update Notifications) and restores their defaults. Does not affect packages, import history, remembered export package names, or the change tracker\'s own recorded baseline — use "Reset Current Export Baseline" above for that.', 'slnwp-deployguard'); ?>
</p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Reset all DeployGuard settings to their defaults? This cannot be undone.', 'slnwp-deployguard')); ?>');">
    <?php wp_nonce_field('deployguard_reset_settings_nonce'); ?>
    <input type="hidden" name="action" value="deployguard_reset_settings" />
    <?php submit_button(__('Reset All Settings', 'slnwp-deployguard'), 'secondary', 'submit', false); ?>
</form>
</div>
</div>

<div class="deployguard-section">
<p class="deployguard-option-section"><?php esc_html_e('Verbose Logging', 'slnwp-deployguard'); ?></p>
<p>
    <?php esc_html_e('Controls how much detail appears in the progress log while an export or import/restore runs.', 'slnwp-deployguard'); ?>
</p>

<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php wp_nonce_field('deployguard_export_settings_nonce'); ?>
    <input type="hidden" name="action" value="deployguard_save_export_settings" />
    <input type="hidden" name="tab" value="misc" />

    <div class="deployguard-option-rows">
        <div class="deployguard-option-row">
            <p class="deployguard-option-section"><?php esc_html_e('Verbose Logging', 'slnwp-deployguard'); ?></p>
            <div class="deployguard-option-value">
                <label>
                    <input type="checkbox" name="deployguard_export_verbose" value="1" <?php checked($export_verbose); ?> />
                    <?php esc_html_e('Show every database table, file, and batch individually as it exports or imports', 'slnwp-deployguard'); ?>
                </label>
                <p class="description">
                    <?php esc_html_e('When unchecked (default), the progress log shows a single summary line per phase instead — e.g. "Exported 20 database tables" while exporting, or "Restored 342 files" / "All tables imported" while restoring — rather than one line per table, file, or batch. Applies to both exporting and importing/restoring packages.', 'slnwp-deployguard'); ?>
                </p>
            </div>
        </div>
    </div>

    <?php submit_button(__('Save Logging Settings', 'slnwp-deployguard')); ?>
</form>
</div>
</div>
