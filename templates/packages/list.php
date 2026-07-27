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
.deployguard-type-plugin_backup{background:#e6f4ea;color:#1a6131}
.deployguard-type-theme_backup{background:#f0e9ff;color:#5b2d8e}
.deployguard-type-full_backup{background:#e8f0fe;color:#1a56a0}
.deployguard-type-selective{background:#fff3cd;color:#6d4c00}
.deployguard-type-core_backup{background:#f0f0f1;color:#50575e}
.deployguard-auto-badge{background:#fef9c3;color:#713f12;margin-left:4px}
.deployguard-pkg-group-note{font-weight:normal;font-size:.85em;color:#50575e;margin-left:8px}
</style>

<div class="wrap deployguard-wrap">
    <h1><?php esc_html_e('DeployGuard — Packages', 'deployguard'); ?></h1>

    <div id="deployguard-pkg-loading">
        <p><?php esc_html_e('Loading packages…', 'deployguard'); ?></p>
    </div>

    <div id="deployguard-pkg-wrap" style="display:none">
        <div class="tablenav top">
            <div class="alignleft actions bulkactions">
                <select id="deployguard-bulk-action">
                    <option value=""><?php esc_html_e('Bulk Actions', 'deployguard'); ?></option>
                    <option value="delete"><?php esc_html_e('Delete', 'deployguard'); ?></option>
                </select>
                <button id="deployguard-bulk-apply" class="button action">
                    <?php esc_html_e('Apply', 'deployguard'); ?>
                </button>
            </div>
            <div class="alignright actions">
                <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard')); ?>" class="button button-primary">
                    <?php esc_html_e('Export', 'deployguard'); ?>
                </a>
            </div>
            <br class="clear">
        </div>

        <div class="deployguard-list" id="deployguard-packages-table">
            <div class="deployguard-list-header">
                <div class="deployguard-col deployguard-col-cb">
                    <input type="checkbox" id="deployguard-cb-all" />
                </div>
                <div class="deployguard-col deployguard-col-name"><?php esc_html_e('Name', 'deployguard'); ?></div>
                <div class="deployguard-col deployguard-col-type"><?php esc_html_e('Type', 'deployguard'); ?></div>
                <div class="deployguard-col deployguard-col-size"><?php esc_html_e('Size', 'deployguard'); ?></div>
                <div class="deployguard-col deployguard-col-created"><?php esc_html_e('Created', 'deployguard'); ?></div>
                <div class="deployguard-col deployguard-col-downloads"><?php esc_html_e('Downloads', 'deployguard'); ?></div>
                <div class="deployguard-col deployguard-col-actions"><?php esc_html_e('Actions', 'deployguard'); ?></div>
            </div>
            <div id="deployguard-packages-tbody"></div>
        </div>

        <div class="tablenav bottom">
            <div class="alignleft actions bulkactions">
                <select class="deployguard-bulk-action-bottom">
                    <option value=""><?php esc_html_e('Bulk Actions', 'deployguard'); ?></option>
                    <option value="delete"><?php esc_html_e('Delete', 'deployguard'); ?></option>
                </select>
                <button class="deployguard-bulk-apply-bottom button action">
                    <?php esc_html_e('Apply', 'deployguard'); ?>
                </button>
            </div>
            <br class="clear">
        </div>
    </div>

    <p id="deployguard-pkg-empty" style="display:none">
        <?php esc_html_e('No packages found. Create one via the Export page.', 'deployguard'); ?>
    </p>

    <div id="deployguard-pkg-error" class="notice notice-error" style="display:none">
        <p id="deployguard-pkg-error-msg"></p>
    </div>

    <div id="deployguard-pkg-notice" class="notice notice-success" style="display:none">
        <p id="deployguard-pkg-notice-msg"></p>
    </div>
</div>
