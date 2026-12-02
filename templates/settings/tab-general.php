<?php
/**
 * Settings screen — "General" tab content. Required unconditionally (this
 * is the default tab) from templates/settings/index.php, which computes
 * every local variable used below ($domain_root_override, $domain_root_display,
 * etc.) before the tab switch — see that file for the full variable setup
 * this tab relies on.
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card deployguard-card--half">
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('General', 'slnwp-deployguard'); ?></p>
        <p><?php esc_html_e('Site-wide DeployGuard settings.', 'slnwp-deployguard'); ?></p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_general_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_general" />
            <input type="hidden" name="tab" value="general" />

            <div class="deployguard-option-rows">
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section" id="deployguard-domain-root-th"><?php esc_html_e('Domain Root Override', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <input type="text" name="deployguard_domain_root" aria-labelledby="deployguard-domain-root-th" class="regular-text" value="<?php echo esc_attr($domain_root_override); ?>" placeholder="<?php echo esc_attr($domain_root_display); ?>" />
                        <p class="description">
                            <?php esc_html_e('Auto-generated export filenames include a short label derived from your site\'s domain (e.g. "dg-example-full-backup-....dg.zip"). Leave blank to auto-detect it from your site URL (shown greyed out above when blank) — type a value here only to override it.', 'slnwp-deployguard'); ?>
                        </p>
                    </div>
                </div>
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section" id="deployguard-import-auto-apply-th"><?php esc_html_e('Selective Imports', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <label>
                            <input type="checkbox" name="deployguard_import_auto_apply" value="1" <?php checked($import_auto_apply); ?> />
                            <?php esc_html_e('Apply Selective imports without the Preview step', 'slnwp-deployguard'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('When an import has nothing for you to decide, it is applied to the live site straight away and you go to the finished screen, where you can still Accept or Rollback. Imports with choices to make (content that matches content here in a way DeployGuard cannot decide on its own) always stop at Preview. Full Restores always ask you to confirm.', 'slnwp-deployguard'); ?>
                        </p>
                    </div>
                </div>
            </div>

            <?php submit_button(__('Save General Settings', 'slnwp-deployguard')); ?>
        </form>
    </div>
</div>
