<?php
/**
 * Settings screen — "Auto-backup" tab content. Required from
 * templates/settings/index.php, which computes every local variable used
 * below ($deployguard_is_pro, $deployguard_pro_badge, $plugins, $themes, $core,
 * $bundle, $block, $retention_days) before the tab
 * switch — see that file for the full variable setup this tab relies on.
 * The whole tab sits in a DG_UPSELL block there: Pro gets the settings, free
 * the upgrade note below, and the wporg build has no tab (automatic backups
 * are Pro since 2026-11-14).
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card">
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Auto-backup Before Updates', 'slnwp-deployguard'); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition in index.php ?></p>
        <p><?php esc_html_e('Every plugin, theme, or WordPress update is backed up by itself before it runs, including the automatic updates nobody is watching, so the update that breaks your site is one restore away. Backups appear on the Packages page and can be restored with the Import Wizard or the standalone installer.', 'slnwp-deployguard'); ?></p>

        <?php if (!$deployguard_is_pro) : ?>
        <p>
            <?php esc_html_e('Automatic backups before updates are a DeployGuard Pro feature. Safe Update on the Plugins and Updates screens still backs up one plugin or theme before you update it.', 'slnwp-deployguard'); ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php esc_html_e('Upgrade to Pro', 'slnwp-deployguard'); ?></a>
        </p>
        <?php endif; ?>

        <?php if ($deployguard_is_pro) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_auto_backup_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_auto_backup" />
            <input type="hidden" name="tab" value="auto_backup" />

            <div class="deployguard-option-rows">
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section"><?php esc_html_e('Auto-backup Before Updates', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <fieldset>
                            <label>
                                <input type="checkbox" name="deployguard_ab_plugins" value="1" <?php checked($plugins); ?> />
                                <?php esc_html_e('Plugins', 'slnwp-deployguard'); ?>
                            </label><br>
                            <p class="description" style="margin-left:24px;margin-bottom:8px">
                                <?php esc_html_e('Back up each plugin before it is updated (manual or automatic). One package per plugin.', 'slnwp-deployguard'); ?>
                            </p>

                            <label>
                                <input type="checkbox" name="deployguard_ab_themes" value="1" <?php checked($themes); ?> />
                                <?php esc_html_e('Themes', 'slnwp-deployguard'); ?>
                            </label><br>
                            <p class="description" style="margin-left:24px;margin-bottom:8px">
                                <?php esc_html_e('Back up each theme before it is updated.', 'slnwp-deployguard'); ?>
                            </p>

                            <label>
                                <input type="checkbox" name="deployguard_ab_core" value="1" <?php checked($core); ?> />
                                <?php esc_html_e('WordPress Core', 'slnwp-deployguard'); ?>
                            </label><br>
                            <p class="description" style="margin-left:24px">
                                <?php esc_html_e('Back up wp-admin and wp-includes before a core update. Packages are typically 30–60 MB. Off by default.', 'slnwp-deployguard'); ?>
                            </p>
                        </fieldset>
                    </div>
                </div>
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section"><?php esc_html_e('Plugin Backups', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <label>
                            <input type="checkbox" name="deployguard_ab_bundle_plugin_files" value="1" <?php checked($bundle); ?> />
                            <?php esc_html_e('Bundle plugin files', 'slnwp-deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('On (default): each backup holds the plugin\'s files, so it restores without WordPress.org. Off: a plugin whose installed version is still on WordPress.org is recorded and reinstalled from there on restore, keeping backups small. Other plugins are always copied.', 'slnwp-deployguard'); ?>
                        </p>
                    </div>
                </div>
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section"><?php esc_html_e('If Backup Fails', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <label>
                            <input type="checkbox" name="deployguard_ab_block_on_failure" value="1" <?php checked($block); ?> />
                            <?php esc_html_e('Block the update if the backup fails', 'slnwp-deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('On (default): if the backup can\'t be made, the update doesn\'t run, so nothing is replaced without a copy. Off: the failure is logged and the update goes ahead.', 'slnwp-deployguard'); ?>
                        </p>
                    </div>
                </div>
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section" id="deployguard-ab-retention-th"><?php esc_html_e('Delete Auto-backups After', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <input type="number" min="0" step="1" style="width:6em" aria-labelledby="deployguard-ab-retention-th"
                               name="deployguard_ab_retention_days" value="<?php echo esc_attr($retention_days); ?>" />
                        <?php esc_html_e('days', 'slnwp-deployguard'); ?>
                        <p class="description">
                            <?php esc_html_e('Defaults to 30 days. Set to 0 to never delete automatically. The most recent auto-backup for each plugin, theme, or WordPress Core is always kept, no matter how old. Manual backups and exports are never affected by this setting.', 'slnwp-deployguard'); ?>
                        </p>
                    </div>
                </div>
            </div>

            <?php submit_button(__('Save Auto-backup Settings', 'slnwp-deployguard')); ?>
        </form>
        <?php endif; ?>
    </div>
</div>
