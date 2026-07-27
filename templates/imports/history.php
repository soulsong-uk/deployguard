<?php
/**
 * Imports history screen — static HTML shell only; the actual history list
 * (and the accept/rollback actions per pending row) is fetched and rendered
 * client-side by assets/js/import-history.js via ImportHistoryAjax /
 * ImportAjax's accept/rollback endpoints.
 */
defined('ABSPATH') || exit; ?>
<style>
.deployguard-imp-status{display:inline-block;padding:2px 7px;border-radius:3px;font-size:.8em;font-weight:600;white-space:nowrap}
.deployguard-imp-status-pending{background:#fff3cd;color:#6d4c00}
.deployguard-imp-status-accepted{background:#e6f4ea;color:#1a6131}
.deployguard-imp-status-rolled_back{background:#f0e9ff;color:#5b2d8e}
.deployguard-imp-status-expired{background:#f0f0f1;color:#50575e}
.deployguard-imp-status-superseded{background:#f0f0f1;color:#50575e}
</style>

<div class="wrap deployguard-wrap">
    <h1><?php esc_html_e('DeployGuard — Imports', 'deployguard'); ?></h1>

    <p class="description">
        <?php esc_html_e('A pending import\'s database changes can be accepted (finalized) or rolled back here. If left unresolved, it is automatically accepted after 24 hours. Rollback only reverts database tables/options — any files the import wrote to disk (media, plugin, or theme files) are not affected.', 'deployguard'); ?>
    </p>

    <div id="deployguard-imp-loading">
        <p><?php esc_html_e('Loading imports…', 'deployguard'); ?></p>
    </div>

    <div class="deployguard-list" id="deployguard-imports-table" style="display:none">
        <div class="deployguard-list-header">
            <div class="deployguard-col deployguard-col-created"><?php esc_html_e('Created', 'deployguard'); ?></div>
            <div class="deployguard-col deployguard-col-mode"><?php esc_html_e('Mode', 'deployguard'); ?></div>
            <div class="deployguard-col deployguard-col-tables"><?php esc_html_e('Tables', 'deployguard'); ?></div>
            <div class="deployguard-col deployguard-col-status"><?php esc_html_e('Status', 'deployguard'); ?></div>
            <div class="deployguard-col deployguard-col-resolution"><?php esc_html_e('Actions / Resolution', 'deployguard'); ?></div>
        </div>
        <div id="deployguard-imports-tbody"></div>
    </div>

    <p id="deployguard-imp-empty" style="display:none">
        <?php esc_html_e('No imports recorded yet.', 'deployguard'); ?>
    </p>

    <div id="deployguard-imp-error" class="notice notice-error" style="display:none">
        <p id="deployguard-imp-error-msg"></p>
    </div>

    <div id="deployguard-imp-notice" class="notice notice-success" style="display:none">
        <p id="deployguard-imp-notice-msg"></p>
    </div>
</div>
