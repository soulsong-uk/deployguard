<?php
/**
 * Packages screen — static HTML shell only; the actual package list is
 * fetched and rendered client-side by assets/js/packages.js via the
 * deployguard_list_packages/deployguard_delete_packages AJAX actions
 * (PackageAjax). Each row also gets a per-package "Installer" link plus a
 * "Copy" button for that installer's filename (see packages.js's
 * appendPackageRow()) — the standalone dg-installer.php loader is named
 * after whichever package it's paired with, not generically, so there is no
 * single page-level download link for it here.
 */
defined('ABSPATH') || exit; ?>
<style>
.deployguard-type-badge{display:inline-block;padding:2px 7px;border-radius:3px;font-size:.8em;font-weight:600;white-space:nowrap}
/* The type badge is a <button> (View Contents trigger), not a <span>, for
   every mode except the always-plain .deployguard-auto-badge. Styled to
   look like an actual clickable button (border + box-shadow, like WP
   admin's own .button) rather than a flat pill — kept as our own rule
   rather than borrowing WP's .button/.button-small classes outright, since
   those carry a :hover background-color rule with higher specificity than
   our per-type background classes and would otherwise fight the
   color-coding on hover. A neutral border works for every type's pastel
   background without needing a border-color per type; filter:brightness()
   on hover/active darkens whatever background is already there instead of
   overriding it. */
button.deployguard-type-badge{
    display:inline-flex;
    align-items:center;
    gap:4px;
    border:1px solid #8c8f94;
    border-radius:3px;
    box-shadow:0 1px 0 rgba(0,0,0,.04);
    font-family:inherit;
    cursor:pointer;
}
button.deployguard-type-badge .dashicons{font-size:14px;width:14px;height:14px}
button.deployguard-type-badge:hover{filter:brightness(.95)}
button.deployguard-type-badge:active{filter:brightness(.9)}
button.deployguard-type-badge:focus-visible{outline:2px solid #2271b1;outline-offset:1px}
.deployguard-type-plugin_backup{background:#e6f4ea;color:#1a6131}
.deployguard-type-theme_backup{background:#f0e9ff;color:#5b2d8e}
.deployguard-type-full_backup{background:#e8f0fe;color:#1a56a0}
.deployguard-type-selective{background:#fff3cd;color:#6d4c00}
.deployguard-type-core_backup{background:#f0f0f1;color:#50575e}
.deployguard-type-media_backup{background:#e0f2f1;color:#00695c}
.deployguard-auto-badge{background:#fef9c3;color:#713f12;margin-left:4px}
.deployguard-pkg-group-note{font-weight:normal;font-size:.85em;color:#50575e;margin-left:8px}
.deployguard-pkg-popup-overlay{display:none;position:fixed;inset:0;z-index:999999;background:rgba(0,0,0,.65);align-items:center;justify-content:center}
.deployguard-pkg-popup-overlay.deployguard-pkg-popup-open{display:flex}
.deployguard-pkg-popup-dialog{background:#fff;border-radius:4px;box-shadow:0 4px 24px rgba(0,0,0,.35);width:560px;max-width:92vw;max-height:80vh;padding:20px 24px;display:flex;flex-direction:column;gap:10px}
.deployguard-pkg-popup-dialog h2{margin:0;font-size:15px;font-weight:600;color:#1d2327}
.deployguard-pkg-popup-body{color:#3c434a;font-size:13px;line-height:1.6;overflow-y:auto}
.deployguard-pkg-popup-footer{display:flex;justify-content:flex-end}
.deployguard-pkg-summary-cat{border-bottom:1px solid #f0f0f1;padding:6px 0}
.deployguard-pkg-summary-cat:last-child{border-bottom:none}
.deployguard-pkg-cat-toggle{background:none;border:none;padding:0;cursor:pointer;color:#2271b1;text-align:left;font-size:inherit;width:100%}
.deployguard-pkg-cat-toggle:focus-visible{outline:2px solid #2271b1;outline-offset:2px}
.deployguard-pkg-cat-toggle .dashicons{font-size:16px;width:16px;height:16px;vertical-align:text-bottom}
.deployguard-pkg-cat-detail{margin:8px 0 4px 4px;font-size:.95em}
.deployguard-pkg-cat-detail table{width:100%;border-collapse:collapse}
.deployguard-pkg-cat-detail td{padding:2px 6px 2px 0;border-bottom:1px solid #f6f7f7}
.deployguard-pkg-source-badge{display:inline-block;padding:1px 6px;border-radius:3px;font-size:.85em;font-weight:600;white-space:nowrap}
.deployguard-pkg-source-bundled{background:#e6f4ea;color:#1a6131}
.deployguard-pkg-source-download{background:#e8f0fe;color:#1a56a0}
/* Dark-mode override — same body.dark-mode convention as assets/css/admin.css
   (see that file's own comment for why: third-party WP dark-mode plugins
   restyle core chrome only, never a plugin's own markup). Popup dialog is
   treated like admin.css's .deployguard-card (background #2c3338, text
   #eceff1); borders match admin.css's #3c434a. The small colored source/type
   badges are deliberately left untouched — like admin.css's notice-border
   accents, their own light background + dark text pairing already has its
   own internal contrast regardless of the surrounding page theme. */
body.dark-mode .deployguard-pkg-popup-dialog{background:#2c3338;color:#eceff1}
body.dark-mode .deployguard-pkg-popup-dialog h2{color:#eceff1}
body.dark-mode .deployguard-pkg-popup-body{color:#eceff1}
body.dark-mode .deployguard-pkg-summary-cat{border-bottom-color:#3c434a}
body.dark-mode .deployguard-pkg-cat-detail td{border-bottom-color:#3c434a}
</style>

<div class="wrap deployguard-wrap">
    <h1><?php esc_html_e('DeployGuard — Packages', 'slnwp-deployguard'); ?></h1>

    <div id="deployguard-pkg-loading" role="status" aria-live="polite">
        <p><?php esc_html_e('Loading packages…', 'slnwp-deployguard'); ?></p>
    </div>

    <div id="deployguard-pkg-wrap" style="display:none">
        <div class="tablenav top">
            <div class="alignleft actions bulkactions" style="display:flex;align-items:center;gap:10px">
                <label style="display:inline-flex;align-items:center;gap:4px;margin:0">
                    <input type="checkbox" id="deployguard-cb-all" style="margin:0" />
                    <?php esc_html_e('Select All', 'slnwp-deployguard'); ?>
                </label>
                <select id="deployguard-bulk-action">
                    <option value=""><?php esc_html_e('Bulk Actions', 'slnwp-deployguard'); ?></option>
                    <option value="delete"><?php esc_html_e('Delete', 'slnwp-deployguard'); ?></option>
                </select>
                <button id="deployguard-bulk-apply" class="button action">
                    <?php esc_html_e('Apply', 'slnwp-deployguard'); ?>
                </button>
            </div>
            <div class="alignright actions">
                <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard')); ?>" class="button button-primary">
                    <?php esc_html_e('Export', 'slnwp-deployguard'); ?>
                </a>
            </div>
            <br class="clear">
        </div>

        <!-- Manual and Automatic packages each get their own bracketed card,
             including their own "select all" scoped to just that group — see
             #deployguard-cb-all above for the one that spans both. Either
             card is hidden entirely by packages.js when its group is empty,
             matching the previous behaviour of simply omitting that group's
             header row. -->
        <div class="deployguard-card" id="deployguard-packages-manual-card" style="display:none">
            <div class="deployguard-section">
                <p class="deployguard-option-section"><?php esc_html_e('Manual Exports & Backups', 'slnwp-deployguard'); ?></p>
                <div class="deployguard-list" id="deployguard-packages-table-manual" role="table" aria-label="<?php esc_attr_e('Manual Exports & Backups', 'slnwp-deployguard'); ?>">
                    <div class="deployguard-list-header" role="row">
                        <div class="deployguard-col deployguard-col-cb" role="columnheader">
                            <input type="checkbox" id="deployguard-cb-all-manual" aria-label="<?php esc_attr_e('Select all manual exports & backups', 'slnwp-deployguard'); ?>" />
                        </div>
                        <div class="deployguard-col deployguard-col-name" role="columnheader"><?php esc_html_e('Name', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-type" role="columnheader"><?php esc_html_e('Type', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-size" role="columnheader"><?php esc_html_e('Size', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-created" role="columnheader"><?php esc_html_e('Created', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-downloads" role="columnheader"><?php esc_html_e('Downloads', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-actions" role="columnheader"><?php esc_html_e('Actions', 'slnwp-deployguard'); ?></div>
                    </div>
                    <div id="deployguard-packages-tbody-manual"></div>
                </div>
            </div>
        </div>

        <div class="deployguard-card" id="deployguard-packages-auto-card" style="display:none;margin-top:20px">
            <div class="deployguard-section">
                <p class="deployguard-option-section">
                    <?php esc_html_e('Automatic Backups', 'slnwp-deployguard'); ?>
                    <span id="deployguard-auto-retention-note" class="deployguard-pkg-group-note"></span>
                </p>
                <div class="deployguard-list" id="deployguard-packages-table-auto" role="table" aria-label="<?php esc_attr_e('Automatic Backups', 'slnwp-deployguard'); ?>">
                    <div class="deployguard-list-header" role="row">
                        <div class="deployguard-col deployguard-col-cb" role="columnheader">
                            <input type="checkbox" id="deployguard-cb-all-auto" aria-label="<?php esc_attr_e('Select all automatic backups', 'slnwp-deployguard'); ?>" />
                        </div>
                        <div class="deployguard-col deployguard-col-name" role="columnheader"><?php esc_html_e('Name', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-type" role="columnheader"><?php esc_html_e('Type', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-size" role="columnheader"><?php esc_html_e('Size', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-created" role="columnheader"><?php esc_html_e('Created', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-downloads" role="columnheader"><?php esc_html_e('Downloads', 'slnwp-deployguard'); ?></div>
                        <div class="deployguard-col deployguard-col-actions" role="columnheader"><?php esc_html_e('Actions', 'slnwp-deployguard'); ?></div>
                    </div>
                    <div id="deployguard-packages-tbody-auto"></div>
                </div>
            </div>
        </div>

        <div class="tablenav bottom">
            <div class="alignleft actions bulkactions">
                <select class="deployguard-bulk-action-bottom">
                    <option value=""><?php esc_html_e('Bulk Actions', 'slnwp-deployguard'); ?></option>
                    <option value="delete"><?php esc_html_e('Delete', 'slnwp-deployguard'); ?></option>
                </select>
                <button class="deployguard-bulk-apply-bottom button action">
                    <?php esc_html_e('Apply', 'slnwp-deployguard'); ?>
                </button>
            </div>
            <br class="clear">
        </div>
    </div>

    <p id="deployguard-pkg-empty" style="display:none">
        <?php esc_html_e('No packages found. Create one via the Export page.', 'slnwp-deployguard'); ?>
    </p>

    <div id="deployguard-pkg-error" class="notice notice-error" role="alert" aria-live="assertive" tabindex="-1" style="display:none">
        <p id="deployguard-pkg-error-msg"></p>
    </div>

    <div id="deployguard-pkg-notice" class="notice notice-success" role="status" aria-live="polite" tabindex="-1" style="display:none">
        <p id="deployguard-pkg-notice-msg"></p>
    </div>

    <div id="deployguard-pkg-popup-overlay" class="deployguard-pkg-popup-overlay">
        <div class="deployguard-pkg-popup-dialog" role="dialog" aria-modal="true" aria-labelledby="deployguard-pkg-popup-title">
            <h2 id="deployguard-pkg-popup-title"></h2>
            <div id="deployguard-pkg-popup-body" class="deployguard-pkg-popup-body"></div>
            <div class="deployguard-pkg-popup-footer">
                <button type="button" id="deployguard-pkg-popup-close" class="button"><?php esc_html_e('Close', 'slnwp-deployguard'); ?></button>
            </div>
        </div>
    </div>
</div>
