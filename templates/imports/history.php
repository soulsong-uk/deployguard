<?php
/**
 * Imports history screen — static HTML shell only; the actual history list
 * (and the accept/rollback actions per pending row) is fetched and rendered
 * client-side by assets/js/import-history.js via ImportHistoryAjax /
 * ImportAjax's accept/rollback endpoints.
 */
defined('ABSPATH') || exit;
?>
<style>
.deployguard-imp-status{display:inline-block;padding:2px 7px;border-radius:3px;font-size:.8em;font-weight:600;white-space:nowrap}
.deployguard-imp-status-pending{background:#fff3cd;color:#6d4c00}
.deployguard-imp-status-accepted{background:#e6f4ea;color:#1a6131}
.deployguard-imp-status-rolled_back{background:#f0e9ff;color:#5b2d8e}
.deployguard-imp-status-expired{background:#f0f0f1;color:#50575e}
.deployguard-imp-status-superseded{background:#f0f0f1;color:#50575e}
.deployguard-imp-status-restored{background:#e7f1fd;color:#0a4b78}
.deployguard-imp-summary-toggle{background:none;border:none;padding:0;cursor:pointer;color:#2271b1;text-decoration:underline;font-size:inherit}
.deployguard-imp-summary-toggle:focus-visible{outline:2px solid #2271b1;outline-offset:2px}
.deployguard-imp-popup-overlay{display:none;position:fixed;inset:0;z-index:999999;background:rgba(0,0,0,.65);align-items:center;justify-content:center}
.deployguard-imp-popup-overlay.deployguard-imp-popup-open{display:flex}
.deployguard-imp-popup-dialog{background:#fff;border-radius:4px;box-shadow:0 4px 24px rgba(0,0,0,.35);width:480px;max-width:92vw;max-height:80vh;padding:20px 24px;display:flex;flex-direction:column;gap:10px}
.deployguard-imp-popup-dialog h2{margin:0;font-size:15px;font-weight:600;color:#1d2327}
.deployguard-imp-popup-body{color:#3c434a;font-size:13px;line-height:1.6;overflow-y:auto}
.deployguard-imp-popup-footer{display:flex;justify-content:flex-end}
</style>

<div class="wrap deployguard-wrap">
    <h1><?php esc_html_e('DeployGuard — Imports', 'slnwp-deployguard'); ?></h1>

    <p class="description">
        <?php esc_html_e('A pending import\'s database changes can be accepted (finalized) or rolled back here. If left unresolved, it is automatically accepted after 24 hours. Rollback only reverts database tables/options — any files the import wrote to disk (media, plugin, or theme files) are not affected.', 'slnwp-deployguard'); ?>
    </p>

    <div id="deployguard-imp-loading" role="status" aria-live="polite">
        <p><?php esc_html_e('Loading imports…', 'slnwp-deployguard'); ?></p>
    </div>

    <div class="deployguard-card" id="deployguard-imports-card" style="display:none">
        <div class="deployguard-section">
            <div class="tablenav top" style="margin:0 0 10px">
                <div class="alignleft actions bulkactions">
                    <label style="margin-right:10px">
                        <input type="checkbox" id="deployguard-imp-cb-all" />
                        <?php esc_html_e('Select All', 'slnwp-deployguard'); ?>
                    </label>
                    <button type="button" id="deployguard-imp-delete-selected" class="button">
                        <?php esc_html_e('Delete Selected', 'slnwp-deployguard'); ?>
                    </button>
                    <p class="description" style="display:inline-block;margin-left:8px">
                        <?php esc_html_e('Only resolved entries (not currently pending) can be deleted — this removes the log entry only, never any site data.', 'slnwp-deployguard'); ?>
                    </p>
                </div>
                <br class="clear">
            </div>
            <div class="deployguard-list" id="deployguard-imports-table" role="table" aria-label="<?php esc_attr_e('Import History', 'slnwp-deployguard'); ?>">
                <div class="deployguard-list-header" role="row">
                    <div class="deployguard-col deployguard-col-cb" role="columnheader"></div>
                    <div class="deployguard-col deployguard-col-created" role="columnheader"><?php esc_html_e('Created', 'slnwp-deployguard'); ?></div>
                    <div class="deployguard-col deployguard-col-type" role="columnheader"><?php esc_html_e('Type', 'slnwp-deployguard'); ?></div>
                    <div class="deployguard-col deployguard-col-summary" role="columnheader"><?php esc_html_e('Summary', 'slnwp-deployguard'); ?></div>
                    <div class="deployguard-col deployguard-col-status" role="columnheader"><?php esc_html_e('Status', 'slnwp-deployguard'); ?></div>
                    <div class="deployguard-col deployguard-col-resolution" role="columnheader"><?php esc_html_e('Actions / Resolution', 'slnwp-deployguard'); ?></div>
                </div>
                <div id="deployguard-imports-tbody"></div>
            </div>
        </div>
    </div>

    <p id="deployguard-imp-empty" style="display:none">
        <?php esc_html_e('No imports recorded yet.', 'slnwp-deployguard'); ?>
    </p>

    <div id="deployguard-imp-error" class="notice notice-error" role="alert" aria-live="assertive" tabindex="-1" style="display:none">
        <p id="deployguard-imp-error-msg"></p>
    </div>

    <div id="deployguard-imp-notice" class="notice notice-success" role="status" aria-live="polite" tabindex="-1" style="display:none">
        <p id="deployguard-imp-notice-msg"></p>
    </div>

    <div id="deployguard-imp-popup-overlay" class="deployguard-imp-popup-overlay">
        <div class="deployguard-imp-popup-dialog" role="dialog" aria-modal="true" aria-labelledby="deployguard-imp-popup-title">
            <h2 id="deployguard-imp-popup-title"></h2>
            <div id="deployguard-imp-popup-body" class="deployguard-imp-popup-body"></div>
            <div class="deployguard-imp-popup-footer">
                <button type="button" id="deployguard-imp-popup-close" class="button"><?php esc_html_e('Close', 'slnwp-deployguard'); ?></button>
            </div>
        </div>
    </div>
</div>
