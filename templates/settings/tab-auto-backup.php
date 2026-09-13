<?php
/**
 * Settings screen — "Auto-backup" tab content. Required from
 * templates/settings/index.php, which computes every local variable used
 * below ($plugins, $themes, $core, $block, $retention_days) before the tab
 * switch — see that file for the full variable setup this tab relies on.
 */
defined('ABSPATH') || exit;
?>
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
                    <th scope="row" id="deployguard-ab-retention-th"><?php esc_html_e('Delete Auto-backups After', 'deployguard'); ?></th>
                    <td>
                        <input type="number" min="0" step="1" style="width:6em" aria-labelledby="deployguard-ab-retention-th"
                               name="deployguard_ab_retention_days" value="<?php echo esc_attr($retention_days); ?>" />
                        <?php esc_html_e('days', 'deployguard'); ?>
                        <p class="description">
                            <?php esc_html_e('Defaults to 30 days. Set to 0 to never delete automatically. The most recent auto-backup for each plugin, theme, or WordPress Core is always kept, no matter how old. Manual backups and exports are never affected by this setting.', 'deployguard'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Auto-backup Settings', 'deployguard')); ?>
        </form>
    </div>
</div>
