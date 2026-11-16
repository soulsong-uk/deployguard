<?php
/**
 * Settings screen — "Security" tab content (hidden-plugin detection,
 * standalone installer protection, admin account reset). Required from
 * templates/settings/index.php, which computes every local variable used
 * below ($deployguard_is_pro, $deployguard_pro_badge, $plugin_integrity_enabled,
 * $plugin_integrity_email, $plugin_integrity_quarantine,
 * $installer_require_db_password, $admin_account_reset_enabled) before the
 * tab switch.
 *
 * The offenders/quarantine lists themselves are populated client-side via
 * AJAX (assets/js/settings.js) rather than PHP-rendered here — a scan is a
 * real filesystem operation (see PluginIntegrityScanner), not something to
 * run unconditionally on every Settings page load regardless of which tab
 * is active.
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card deployguard-card--columns">
    <div class="deployguard-section-group deployguard-section-group--joined">
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Hidden Plugin Detection', 'slnwp-deployguard'); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
        <p class="description">
            <?php esc_html_e('WordPress only recognizes a plugin if it contains a valid plugin header — anything else placed directly in your plugins folder is invisible to both the Plugins screen and DeployGuard\'s own backup pickers, even though it still physically exists there. This is a known technique malware uses to hide. This scan looks for exactly that mismatch and lets you quarantine anything it finds.', 'slnwp-deployguard'); ?>
        </p>

        <?php if (!$deployguard_is_pro) : ?>
        <p>
            <?php esc_html_e('Hidden plugin detection is a DeployGuard Pro feature.', 'slnwp-deployguard'); ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php esc_html_e('Upgrade to Pro', 'slnwp-deployguard'); ?></a>
        </p>
        <?php endif; ?>

        <?php if ($deployguard_is_pro) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_plugin_integrity_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_plugin_integrity" />
            <input type="hidden" name="tab" value="security" />

            <p class="deployguard-option-section"><?php esc_html_e('Automatic Scanning', 'slnwp-deployguard'); ?></p>
            <label>
                <input type="checkbox" name="deployguard_plugin_integrity_enabled" value="1" <?php checked($plugin_integrity_enabled); ?> />
                <?php esc_html_e('Scan hourly', 'slnwp-deployguard'); ?>
            </label>

            <p class="deployguard-option-section" id="deployguard-security-on-detect-th"><?php esc_html_e('When the Hourly Scan Finds Something', 'slnwp-deployguard'); ?></p>
            <fieldset aria-labelledby="deployguard-security-on-detect-th">
                <label style="display:block;margin-bottom:6px">
                    <input type="radio" name="deployguard_plugin_integrity_on_detect" value="alert" <?php checked(!$plugin_integrity_quarantine); ?> />
                    <?php esc_html_e('Email an alert report', 'slnwp-deployguard'); ?>
                </label>
                <p class="description" style="margin:0 0 10px 24px">
                    <?php esc_html_e('You review and quarantine items yourself. Re-alerts once if the list of offending items changes, and otherwise at most once every 24 hours for the same unresolved item(s) — not every single hour.', 'slnwp-deployguard'); ?>
                </p>
                <label style="display:block;margin-bottom:6px">
                    <input type="radio" name="deployguard_plugin_integrity_on_detect" value="quarantine" <?php checked($plugin_integrity_quarantine); ?> />
                    <?php esc_html_e('Quarantine automatically and email what was quarantined', 'slnwp-deployguard'); ?>
                </label>
                <p class="description" style="margin:0 0 0 24px">
                    <?php esc_html_e('Anything found is moved straight into quarantine (reversible — restore it from the Quarantined Items list below). A legitimate plugin with a damaged plugin header would be moved too, and if it was active WordPress will deactivate it until you restore it. Anything that can\'t be moved is reported in the email as needing action. The manual Scan Now button never quarantines on its own.', 'slnwp-deployguard'); ?>
                </p>
            </fieldset>

            <p class="deployguard-option-section" id="deployguard-security-email-th"><?php esc_html_e('Alert Email', 'slnwp-deployguard'); ?></p>
            <input type="email" name="deployguard_plugin_integrity_email" aria-labelledby="deployguard-security-email-th" class="regular-text" value="<?php echo esc_attr($plugin_integrity_email); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>" />
            <p class="description">
                <?php esc_html_e('A dedicated address for these alerts, independent of DeployGuard\'s other notification emails. Leave blank to use the site\'s admin email.', 'slnwp-deployguard'); ?>
            </p>

            <p style="margin-top:16px"><?php submit_button(__('Save Security Settings', 'slnwp-deployguard'), 'primary', 'submit', false); ?></p>
        </form>
        <?php endif; ?>
    </div>

    <?php if ($deployguard_is_pro) : ?>
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Scan Now', 'slnwp-deployguard'); ?></p>
        <p class="description"><?php esc_html_e('Runs the same check immediately, without waiting for the next hourly scan.', 'slnwp-deployguard'); ?></p>
        <p>
            <button type="button" class="button button-primary" id="deployguard-security-scan-btn"><?php esc_html_e('Scan Now', 'slnwp-deployguard'); ?></button>
            <span id="deployguard-security-scan-status" class="description" style="margin-left:8px" aria-live="polite"></span>
        </p>
        <div id="deployguard-security-offenders" style="margin-top:12px"></div>
    </div>

    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Quarantined Items', 'slnwp-deployguard'); ?></p>
        <p class="description">
            <?php esc_html_e('Items moved here are held in a protected, non-executable location — nothing here can run. Restore a false positive back to your plugins folder, or permanently delete it once you\'re sure it\'s malicious.', 'slnwp-deployguard'); ?>
        </p>
        <div id="deployguard-security-quarantine-list" style="margin-top:12px"></div>
    </div>
    <?php endif; ?>
    </div>

    <div class="deployguard-section-group">
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Standalone Installer Protection', 'slnwp-deployguard'); ?></p>
        <p class="description">
            <?php esc_html_e('While a restore is waiting to run, the standalone installer sits on your server. Its download name and folder include a random code, so nobody can find it by guessing — that\'s the protection by default.', 'slnwp-deployguard'); ?>
        </p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_installer_security_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_installer_security" />

            <label>
                <input type="checkbox" name="deployguard_installer_require_db_password" value="1" <?php checked($installer_require_db_password); ?> />
                <?php esc_html_e('Also require this site\'s database password to run the installer', 'slnwp-deployguard'); ?>
            </label>
            <p class="description">
                <?php esc_html_e('Even someone who learns the installer\'s address can\'t start a restore without the DB_PASSWORD value from wp-config.php. Applies to packages you export after saving, and only when restoring onto a server where WordPress already exists — on an empty server there is no password to check against, so the random address is the protection there.', 'slnwp-deployguard'); ?>
            </p>

            <p style="margin-top:16px"><?php submit_button(__('Save Security Settings', 'slnwp-deployguard'), 'primary', 'submit', false); ?></p>
        </form>
    </div>

    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Admin Account Reset on Restore', 'slnwp-deployguard'); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
        <p class="description">
            <?php esc_html_e('A Full Backup restore overwrites your user accounts with whatever the source site had. DeployGuard can optionally create or reset an admin account as part of that restore so you\'re never locked out — offered as a checkbox on the restore itself (standalone installer and the in-admin Import Wizard\'s Full Restore step), unchecked by default. This master switch lets you turn that capability off entirely.', 'slnwp-deployguard'); ?>
        </p>

        <?php if (!$deployguard_is_pro) : ?>
        <p>
            <?php esc_html_e('Admin account reset is a DeployGuard Pro feature.', 'slnwp-deployguard'); ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php esc_html_e('Upgrade to Pro', 'slnwp-deployguard'); ?></a>
        </p>
        <?php else : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_admin_account_reset_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_admin_account_reset" />
            <input type="hidden" name="tab" value="security" />

            <label>
                <input type="checkbox" name="deployguard_admin_account_reset_enabled" value="1" <?php checked($admin_account_reset_enabled); ?> />
                <?php esc_html_e('Allow creating or resetting an admin account during a Full Backup restore', 'slnwp-deployguard'); ?>
            </label>
            <p class="description">
                <?php esc_html_e('Only affects the in-admin Import Wizard\'s Full Restore step — the standalone installer has no site settings to check yet when it runs (that\'s the point of restoring onto a fresh server), so it\'s only gated by its own on-screen checkbox there.', 'slnwp-deployguard'); ?>
            </p>

            <p style="margin-top:16px"><?php submit_button(__('Save Security Settings', 'slnwp-deployguard'), 'primary', 'submit', false); ?></p>
        </form>
        <?php endif; ?>
    </div>
    </div>
</div>
