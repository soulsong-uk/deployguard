<?php
/**
 * Settings screen — "Cleanup" tab content. Only added to the tab list at
 * all when SettingsAdmin::detectLeftoverInstallerFiles() finds something —
 * see templates/settings/index.php, which computes $deployguard_leftover_items
 * before the tab switch.
 */
defined('ABSPATH') || exit;
?>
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
