<?php
/**
 * Settings screen — "Features" tab content (Deploy Change Tracking, Safe
 * Update, Reinstall). Required from templates/settings/index.php inside its
 * own DG_UPSELL block (the whole Features tab is Pro-only — see the tabs-
 * array comment there), which computes every local variable used below
 * ($deployguard_is_pro, $deployguard_pro_badge, $deploy_tracking_enabled,
 * $safe_update_on, $safe_update_bundle_files, $reinstall_on, $reinstall_skip)
 * before the tab switch.
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card">
    <?php if ($deployguard_is_pro) : ?>
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Deploy Change Tracking', 'deployguard'); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
        <p class="description">
            <?php esc_html_e('Powers the Export Wizard\'s "Since your last deploy…" banner for Selective Deploy — it remembers, per content type and settings group, what was included the last time you deployed, so it can show you exactly what\'s changed and offer to select it for you.', 'deployguard'); ?>
        </p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_deploy_tracking_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_deploy_tracking" />
            <input type="hidden" name="tab" value="features" />

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Enable Change Tracking', 'deployguard'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="deployguard_deploy_tracking_enabled" value="1" <?php checked($deploy_tracking_enabled); ?> />
                            <?php esc_html_e('Track what\'s changed since your last Selective Deploy export', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Turning this on resets the tracker to start counting from right now. Turning it off hides the changes banner but does not delete what it has already recorded, so turning it back on later resumes from where it left off — unless you also reset the baseline below.', 'deployguard'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Change Tracking Settings', 'deployguard')); ?>
        </form>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:12px" onsubmit="return confirm('<?php echo esc_js(__('Reset the export baseline? DeployGuard will mark everything currently on this site as already deployed — nothing will show as "changed" the next time you open the Export Wizard, until you make further edits. This only affects DeployGuard\'s own tracking data; nothing on this site or any destination site is changed or deleted.', 'deployguard')); ?>');">
            <?php wp_nonce_field('deployguard_reset_deploy_baseline_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_reset_deploy_baseline" />
            <p class="description" style="margin-bottom:8px">
                <?php esc_html_e('Marks everything currently on this site as already deployed, so the next Export Wizard visit shows nothing as changed until you make further edits. Useful the first time you\'re setting this up, or if the destination site was updated outside DeployGuard and the tracker no longer reflects reality.', 'deployguard'); ?>
            </p>
            <?php submit_button(__('Reset Current Export Baseline', 'deployguard'), 'secondary', 'submit', false); ?>
        </form>
    </div>
    <?php endif; ?>

    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Features', 'deployguard'); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
        <p><?php esc_html_e('Enable or disable these optional protections. All are on by default.', 'deployguard'); ?></p>
        <?php if (!$deployguard_is_pro) : ?>
        <p>
            <?php esc_html_e('These features are a DeployGuard Pro feature.', 'deployguard'); ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php esc_html_e('Upgrade to Pro', 'deployguard'); ?></a>
        </p>
        <?php endif; ?>

        <?php if ($deployguard_is_pro) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_features_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_features" />
            <input type="hidden" name="tab" value="features" />

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Safe Update', 'deployguard'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="deployguard_feature_safe_update" value="1" <?php checked($safe_update_on); ?> />
                            <?php esc_html_e('Enable Safe Update', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Adds a Safe Update option to the Plugins and Updates screens, backing up a plugin, theme, or WordPress core automatically before it updates.', 'deployguard'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Safe Update Default', 'deployguard'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="deployguard_feature_safe_update_bundle_files" value="1" <?php checked($safe_update_bundle_files, true); ?> />
                            <?php esc_html_e('Bundle plugin files', 'deployguard'); ?> - <?php esc_html_e('Include the plugin\'s files in the backup', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Sets the default state for the "Bundle plugin files" checkbox during Safe Updates (toggleable per update). Including full files creates larger, offline-ready backups, while saving just the slug and version keeps backups small but relies on WordPress.org availability. Plugins not hosted on WordPress.org always bundle full files.', 'deployguard'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Reinstall', 'deployguard'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="deployguard_feature_reinstall" value="1" <?php checked($reinstall_on); ?> />
                            <?php esc_html_e('Enable Reinstall', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Adds a "Reinstall" option to the Plugins page, re-downloading a plugin\'s currently installed version from WordPress.org to repair corrupted or hand-edited files.', 'deployguard'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Safety Backup', 'deployguard'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="deployguard_reinstall_skip_backup" value="1" <?php checked($reinstall_skip); ?> />
                            <?php esc_html_e('Skip the automatic backup before reinstalling a plugin', 'deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('A reinstall replaces a plugin with a clean copy of the same version, so no backup is made by default. Untick this to back it up first, which keeps a copy of any changes made to its files.', 'deployguard'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Feature Settings', 'deployguard')); ?>
        </form>
        <?php else : ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Safe Update', 'deployguard'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" checked disabled />
                        <?php esc_html_e('Enable Safe Update', 'deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('Back up a plugin, theme, or WordPress core automatically before it updates, from the Plugins and Updates screens.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Safe Update Default', 'deployguard'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" checked disabled />
                        <?php esc_html_e('Bundle plugin files', 'deployguard'); ?> - <?php esc_html_e('Include the plugin\'s files in the backup', 'deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('Sets the starting state of the "Bundle plugin files" checkbox shown beside each Safe Update action on the Plugins and Updates screens. Part of Safe Update, above.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Reinstall', 'deployguard'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" checked disabled />
                        <?php esc_html_e('Enable Reinstall', 'deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('Re-download a plugin\'s currently installed version from WordPress.org to repair corrupted or hand-edited files.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Safety Backup', 'deployguard'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" checked disabled />
                        <?php esc_html_e('Skip the automatic backup before reinstalling a plugin', 'deployguard'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('A reinstall replaces a plugin with a clean copy of the same version, so no backup is made by default. Part of Reinstall, above.', 'deployguard'); ?>
                    </p>
                </td>
            </tr>
        </table>
        <?php endif; ?>
    </div>
</div>
