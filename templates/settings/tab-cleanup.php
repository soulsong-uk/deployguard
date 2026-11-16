<?php
/**
 * Settings screen — "Cleanup" tab content. Always in the tab list (unlike
 * before, when it only existed when SettingsAdmin::detectLeftoverInstallerFiles()
 * found something) now that it also hosts the generally-useful "Regenerate
 * Missing Image Sizes" tool — see templates/settings/index.php. The leftover-
 * installer-files section below stays conditional on
 * $deployguard_leftover_items, computed by index.php before the tab switch.
 */
defined('ABSPATH') || exit;
?>
<div class="deployguard-card deployguard-card--columns deployguard-card--half-when-single">
<div class="deployguard-section">
<p class="deployguard-option-section"><?php esc_html_e('Regenerate Missing Image Sizes', 'slnwp-deployguard'); ?></p>
<p class="description">
    <?php esc_html_e('A Full Backup made with "Include Generated Image Sizes" unchecked regenerates thumbnail/medium/large sizes automatically during restore. Use this if that didn\'t complete on its own (e.g. WP-Cron not running), or to repair any attachment with missing image sizes for any other reason. Safe to run any time — it only regenerates what\'s actually missing on disk.', 'slnwp-deployguard'); ?>
</p>
<p>
    <button type="button" id="deployguard-regen-thumbs-btn" class="button button-secondary"><?php esc_html_e('Regenerate Missing Image Sizes', 'slnwp-deployguard'); ?></button>
    <button type="button" id="deployguard-regen-thumbs-pause-btn" class="button button-secondary" hidden><?php esc_html_e('Pause', 'slnwp-deployguard'); ?></button>
    <button type="button" id="deployguard-regen-thumbs-resume-btn" class="button button-secondary" hidden><?php esc_html_e('Resume', 'slnwp-deployguard'); ?></button>
    <button type="button" id="deployguard-regen-thumbs-cancel-btn" class="button" hidden><?php esc_html_e('Cancel', 'slnwp-deployguard'); ?></button>
    <span id="deployguard-regen-thumbs-status" role="status" aria-live="polite" style="margin-left:8px"></span>
</p>
<!-- A previous/concurrent pass being interrupted or superseded (see
     ThumbnailRegenAjax::ajax_tick()'s $note) is distinct from ongoing
     progress above it — kept as its own line, not appended to
     #deployguard-regen-thumbs-status, so a new pass's normal "Checking…"
     text doesn't immediately overwrite/hide it. -->
<p id="deployguard-regen-thumbs-note" class="notice notice-warning inline" role="alert" style="display:none;margin-left:0"></p>
<!-- The detailed regenerated/errors/unrepairable/editor-incapable breakdown
     used to be crammed into the admin-bar's completed message, which made
     it too long — it now lives here instead (settings.js's own
     showResults()/initFromPersistedStatus(), populated from the same
     persisted status the admin bar reads), with its own dismiss "×"
     (deployguard-regen-dismiss — the SAME class/delegated click handler
     assets/js/regen-dismiss.js already wires up for the admin-bar node's
     own "×", so one click here clears both). Auto-cleared client-side the
     moment a new pass is started (see the "Regenerate Missing Image Sizes"
     button's own click handler). -->
<div id="deployguard-regen-thumbs-results" class="notice notice-success inline" role="status" style="display:none;margin-left:0">
    <p>
        <span id="deployguard-regen-thumbs-results-text"></span>
        <span class="deployguard-regen-dismiss" style="display:inline-block;margin-left:8px;font-size:16px;line-height:1;vertical-align:middle;opacity:.65;cursor:pointer" role="button" tabindex="0" aria-label="<?php esc_attr_e('Clear', 'slnwp-deployguard'); ?>">&times;</span>
    </p>
</div>
</div>

<?php if (!empty($deployguard_leftover_items)) : ?>
<div class="deployguard-section">
<p class="deployguard-option-section"><?php esc_html_e('Clean Up Leftover Installer Files', 'slnwp-deployguard'); ?></p>
<p class="description">
    <?php esc_html_e('The standalone installer restore tool (its loader file and dg-installer-… folder) is normally removed via its own "Delete Installer" button once a restore finishes. These were found sitting in your WordPress root — leaving them in place means a live restore tool and/or a full site backup (database + files) stays publicly reachable indefinitely.', 'slnwp-deployguard'); ?>
</p>

<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Permanently delete the selected leftover installer/backup files? This cannot be undone.', 'slnwp-deployguard')); ?>');">
    <?php wp_nonce_field('deployguard_cleanup_leftovers_nonce'); ?>
    <input type="hidden" name="action" value="deployguard_cleanup_leftovers" />

    <div class="deployguard-option-rows">
        <?php foreach ($deployguard_leftover_items as $deployguard_i => $deployguard_item) : ?>
        <div class="deployguard-option-row">
            <div class="deployguard-option-value">
                <label>
                    <input type="checkbox" name="deployguard_cleanup_items[]" value="<?php echo esc_attr((string) $deployguard_i); ?>" checked="checked" />
                    <code><?php echo esc_html($deployguard_item['name']); ?></code>
                    (<?php echo esc_html(size_format($deployguard_item['size'])); ?>)
                </label>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php submit_button(__('Delete Selected', 'slnwp-deployguard'), 'secondary', 'submit', false, ['style' => 'margin-top:20px']); ?>
</form>
</div>
<?php endif; ?>
</div>
