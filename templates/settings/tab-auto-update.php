<?php
/**
 * Settings screen — "Automatic Updates" tab content. Required from
 * templates/settings/index.php, which computes every local variable used
 * below ($auto_update_settings, $core_native_enabled, $theme_native_enabled,
 * $plugins_native_enabled, $current_stylesheet) before the tab switch.
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card deployguard-card--half">
<div class="deployguard-section">
<p class="deployguard-option-section"><?php esc_html_e('Automatic Updates', 'deployguard'); ?></p>
<p>
    <?php esc_html_e('Controls WordPress\'s own silent/background updater only — manual updates from wp-admin, Safe Update, and Reinstall are never affected by these settings.', 'deployguard'); ?>
</p>

<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php wp_nonce_field('deployguard_auto_update_settings_nonce'); ?>
    <input type="hidden" name="action" value="deployguard_save_auto_update" />
    <input type="hidden" name="tab" value="auto_update" />

    <div class="deployguard-option-rows">
        <div class="deployguard-option-row">
            <p class="deployguard-option-section" id="deployguard-au-core-th"><?php esc_html_e('WordPress Core', 'deployguard'); ?></p>
            <div class="deployguard-option-value">
                <select name="deployguard_au_core" aria-labelledby="deployguard-au-core-th" <?php disabled(!$core_native_enabled); ?>>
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
            </div>
        </div>
        <div class="deployguard-option-row">
            <p class="deployguard-option-section" id="deployguard-au-plugins-th"><?php esc_html_e('Plugins', 'deployguard'); ?></p>
            <div class="deployguard-option-value">
                <select name="deployguard_au_plugins" aria-labelledby="deployguard-au-plugins-th" <?php disabled(!$plugins_native_enabled); ?>>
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
            </div>
        </div>
        <div class="deployguard-option-row">
            <p class="deployguard-option-section" id="deployguard-au-themes-th"><?php esc_html_e('Themes', 'deployguard'); ?></p>
            <div class="deployguard-option-value">
                <select name="deployguard_au_themes" aria-labelledby="deployguard-au-themes-th" <?php disabled(!$theme_native_enabled); ?>>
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
            </div>
        </div>
    </div>

    <?php submit_button(__('Save Automatic Update Settings', 'deployguard')); ?>
</form>
</div>
</div>
