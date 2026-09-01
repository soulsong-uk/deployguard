<?php
/**
 * Settings screen — "Misc" tab content (Verbose Logging, On Uninstall,
 * Reset Settings, Regenerate Missing Image Sizes). Required from
 * templates/settings/index.php, which computes $export_verbose and
 * $uninstall_remove_all before the tab switch.
 */
defined('ABSPATH') || exit;
?>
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
