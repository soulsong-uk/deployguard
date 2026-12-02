<?php
/**
 * Import Wizard — static multi-step HTML shell (Upload → Review/Configure →
 * Progress → Done); assets/js/import-wizard.js drives step visibility and
 * all AJAX calls (ImportAjax: upload/analyse/init/tick/swap/accept/rollback).
 * No PHP-side state or option reads here — every value comes back from the
 * AJAX responses.
 */
defined('ABSPATH') || exit; ?>

<?php $deployguard_verbose_checked = !empty(((array) get_option('deployguard_export', []))['verbose']); ?>
<div class="wrap deployguard-wrap">
    <h1><?php esc_html_e('DeployGuard — Import', 'slnwp-deployguard'); ?></h1>

    <!-- Name of the package being imported; filled by import-wizard.js once a file is chosen/uploaded or ?restore= is used. -->
    <p id="deployguard-import-filename" style="display:none;margin:0 0 12px;font-size:14px"></p>

    <!-- Populated by JS when navigating here from the Packages page via ?restore= -->
    <div id="deployguard-restore-from-note" class="notice notice-info inline" style="display:none;margin-bottom:16px"></div>

    <!-- Step 1: Upload -->
    <div id="deployguard-step-1" class="deployguard-step">
        <h2><?php esc_html_e('Step 1: Upload Package', 'slnwp-deployguard'); ?></h2>
        <p id="deployguard-file-input-desc"><?php esc_html_e('Upload a .dg.zip package created by DeployGuard.', 'slnwp-deployguard'); ?></p>
        <input type="file" id="deployguard-file-input" accept=".zip" aria-labelledby="deployguard-file-input-desc" />
        <!-- The browser's own file box cuts long package names short, so the full
             name of the chosen file is shown here (import-wizard.js). -->
        <p id="deployguard-selected-file" class="description" style="display:none;margin:8px 0 0;overflow-wrap:anywhere"></p>
        <p style="margin:20px 0 0">
            <button id="deployguard-btn-upload" class="button button-primary" disabled>
                <?php esc_html_e('Upload &rarr;', 'slnwp-deployguard'); ?>
            </button>
        </p>
        <div id="deployguard-upload-progress" style="display:none">
            <p><?php esc_html_e('Uploading…', 'slnwp-deployguard'); ?></p>
        </div>
    </div>

    <!-- Step 2: Package details + import options (merged) -->
    <div id="deployguard-step-2" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Review &amp; Configure', 'slnwp-deployguard'); ?></h2>
        <div id="deployguard-analysis-results"></div>

        <!-- Import options — shown for selective deploy only -->
        <div id="deployguard-import-options-wrap" style="display:none">
            <div class="deployguard-option-rows">
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section"><?php esc_html_e('Conflict Strategy', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <!-- Each option's data-summary is the one-line summary shown beside
                             the dropdown (#deployguard-strategy-summary, updated by
                             import-wizard.js on change); the full explanation is in the
                             collapsible "What Conflict Strategy does" below. -->
                        <select id="deployguard-conflict-strategy" aria-describedby="deployguard-strategy-summary">
                            <option value="overwrite_by_slug" data-summary="<?php esc_attr_e('Updates pages with the same web address; adds the rest.', 'slnwp-deployguard'); ?>"><?php esc_html_e('Overwrite by slug (recommended)', 'slnwp-deployguard'); ?></option>
                            <option value="overwrite_by_id" data-summary="<?php esc_attr_e('Updates the page with the same ID (same kind of content only); adds the rest.', 'slnwp-deployguard'); ?>"><?php esc_html_e('Overwrite by ID', 'slnwp-deployguard'); ?></option>
                            <option value="skip_existing" data-summary="<?php esc_attr_e('Leaves existing pages alone; adds only new ones.', 'slnwp-deployguard'); ?>"><?php esc_html_e('Skip existing', 'slnwp-deployguard'); ?></option>
                            <option value="create_new" data-summary="<?php esc_attr_e('Adds everything as new drafts; changes nothing that exists.', 'slnwp-deployguard'); ?>"><?php esc_html_e('Create as new draft', 'slnwp-deployguard'); ?></option>
                        </select>
                        <span id="deployguard-strategy-summary" class="description deployguard-strategy-summary"><?php esc_html_e('Updates pages with the same web address; adds the rest.', 'slnwp-deployguard'); ?></span>
                    </div>
                </div>
                <div class="deployguard-option-row">
                    <div class="deployguard-option-value">
                        <details class="deployguard-details">
                        <summary><?php esc_html_e('What Conflict Strategy does', 'slnwp-deployguard'); ?></summary>
                        <!-- Conflict Strategy explainer — what each option actually does, what it
                             does/doesn't cover, and the cross-site risk warning. Placed directly
                             under the dropdown (its own table row, right after Conflict Strategy's
                             own row) rather than below the whole table, so it reads as "here's what
                             the option you just picked does" instead of a disconnected footnote.
                             Only the description matching the currently-selected dropdown value is
                             shown (see deployguard-strategy-desc-* below and the change listener in
                             import-wizard.js that toggles them); default-visible one here matches
                             the select's default (first option, overwrite_by_slug). -->
                        <div style="margin:0 0 16px;max-width:720px">
                            <div class="description deployguard-strategy-desc" data-strategy="overwrite_by_slug" style="margin:0 0 10px">
                                <p style="margin:0 0 8px"><?php esc_html_e('This option will use an incoming page\'s existing web address (slug) to update matching pages with the same web address (slug). If it doesn\'t match, it creates a new one.', 'slnwp-deployguard'); ?></p>
                                <p style="margin:0 0 8px"><?php esc_html_e('This is the best choice because it keeps all your data—like custom fields, page builder layouts, and menu links—connected to the right content.', 'slnwp-deployguard'); ?></p>
                                <ul style="margin:0 0 0 1.5em;list-style:disc">
                                    <li><?php esc_html_e('Note: If you change the URL (slug) of a page but want that page to still map to other data – like menus etc – then use the Overwrite by ID option (any URL (slug) related links to the page will be broken using Overwrite by ID).', 'slnwp-deployguard'); ?></li>
                                </ul>
                            </div>
                            <p class="description deployguard-strategy-desc" data-strategy="overwrite_by_id" style="margin:0 0 10px;display:none">
                                <strong><?php esc_html_e('Overwrite by ID:', 'slnwp-deployguard'); ?></strong>
                                <?php esc_html_e('no slug matching — each incoming post replaces the post with the same ID on this site, but only if it\'s the same kind of content (a page over a page). If something different has that ID here, such as an order or a product, it\'s left alone and the incoming post is added with a new ID. Related data is not fixed up afterward.', 'slnwp-deployguard'); ?>
                            </p>
                            <p class="description deployguard-strategy-desc" data-strategy="skip_existing" style="margin:0 0 10px;display:none">
                                <strong><?php esc_html_e('Skip existing:', 'slnwp-deployguard'); ?></strong>
                                <?php esc_html_e('any incoming post whose slug already exists on this site is left alone entirely — only genuinely new slugs are imported. Related data for skipped posts is not fixed up.', 'slnwp-deployguard'); ?>
                            </p>
                            <p class="description deployguard-strategy-desc" data-strategy="create_new" style="margin:0 0 10px;display:none">
                                <strong><?php esc_html_e('Create as new draft:', 'slnwp-deployguard'); ?></strong>
                                <?php esc_html_e('every incoming post is imported as a brand-new draft with a modified slug, even if a matching slug already exists — nothing existing is touched. Related data is not fixed up.', 'slnwp-deployguard'); ?>
                            </p>
                            <div class="description" style="margin-bottom:10px">
                                <p style="margin:0 0 4px"><strong><?php esc_html_e('Good to Know', 'slnwp-deployguard'); ?></strong></p>
                                <ul style="margin:0 0 0 1.5em;list-style:disc">
                                    <li><?php esc_html_e('Menus, Categories, and Tags: Always match by their web address, no matter which option you pick.', 'slnwp-deployguard'); ?></li>
                                    <li><?php esc_html_e('Images and Media: Always overwrite based on their original folder location (year/month/filename).', 'slnwp-deployguard'); ?></li>
                                    <li><?php esc_html_e('Site Settings: Always overwrite existing settings with the same name.', 'slnwp-deployguard'); ?></li>
                                </ul>
                            </div>
                        </div>
                        </details>
                    </div>
                </div>
                <div class="deployguard-option-row">
                    <p class="deployguard-option-section"><?php esc_html_e('Author Mapping', 'slnwp-deployguard'); ?></p>
                    <div class="deployguard-option-value">
                        <select id="deployguard-author-strategy">
                            <option value="map_to_admin"><?php esc_html_e('Map all to admin (recommended)', 'slnwp-deployguard'); ?></option>
                            <option value="preserve_by_login"><?php esc_html_e('Match by username', 'slnwp-deployguard'); ?></option>
                            <option value="preserve_id"><?php esc_html_e('Preserve original author IDs', 'slnwp-deployguard'); ?></option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Cross-site risk warning — kept in its original position, below the
                 whole table (not moved up alongside the Conflict Strategy explainer
                 above it), per explicit instruction: only the "What Conflict Strategy
                 does" explainer was meant to move under the dropdown. -->
            <div class="notice notice-warning inline deployguard-same-site-warning" style="max-width:720px;margin-left:auto;margin-right:auto">
                <p>
                    <span class="deployguard-warning-label"><span class="dashicons dashicons-warning" aria-hidden="true"></span><?php esc_html_e('Warning:', 'slnwp-deployguard'); ?></span>
                    <strong><?php esc_html_e('DeployGuard is primarily designed for deploying environments of the same site.', 'slnwp-deployguard'); ?></strong>
                    <?php esc_html_e('It assumes the package came from your own dev/staging copy of this site, where a matching slug reliably means "the same page."', 'slnwp-deployguard'); ?>
                </p>
                <details class="deployguard-details">
                    <summary><?php esc_html_e('Details', 'slnwp-deployguard'); ?></summary>
                    <p>
                        <?php esc_html_e('If you\'re importing a package from a genuinely different, unrelated site, a matching slug is a coincidence, not the same content — "Overwrite by slug" can silently update the wrong live page, and "Overwrite by ID" can silently replace whatever unrelated content currently has that numeric ID.', 'slnwp-deployguard'); ?>
                    </p>
                    <p>
                        <?php esc_html_e('Review the conflicts listed above carefully before proceeding, and remember a selective import can be rolled back afterward if the wrong content gets overwritten.', 'slnwp-deployguard'); ?>
                    </p>
                </details>
            </div>
        </div>

        <!-- Plugin/theme files restore pickers — siblings of deployguard-import-options-wrap
             (not children of it), since that wrap hides entirely when a package has no post
             content, but a plugin/theme-files-only package is exactly the case these need to
             show for. Populated by renderSlugRestoreList() in import-wizard.js from
             manifest.content.plugin_slugs/theme_slugs (what ExportManager actually bundled). -->
        <div id="deployguard-plugin-files-restore-wrap" style="display:none;margin-bottom:16px">
            <p><strong><?php esc_html_e('Plugin Files to Restore', 'slnwp-deployguard'); ?></strong></p>
            <p class="description"><?php esc_html_e('This package bundled the plugin files below. Uncheck any you don\'t want written to this site — useful if you just need to roll back a single plugin that broke something, without touching the rest.', 'slnwp-deployguard'); ?></p>
            <div id="deployguard-plugin-files-restore-list"></div>
        </div>
        <div id="deployguard-theme-files-restore-wrap" style="display:none;margin-bottom:16px">
            <p><strong><?php esc_html_e('Theme Files to Restore', 'slnwp-deployguard'); ?></strong></p>
            <p class="description"><?php esc_html_e('This package bundled the theme files below. Uncheck any you don\'t want written to this site.', 'slnwp-deployguard'); ?></p>
            <div id="deployguard-theme-files-restore-list"></div>
        </div>


        <!-- Settings risks (audit P2-H1/H2) — filled by import-wizard.js from the analyse result -->
        <div id="deployguard-settings-risk-wrap" style="display:none">
            <div id="deployguard-site-flags-warning" class="notice notice-warning inline" style="display:none">
                <p><strong><?php esc_html_e('This import changes site-wide settings:', 'slnwp-deployguard'); ?></strong></p>
                <ul id="deployguard-site-flags-list" style="margin:0 0 8px 18px;list-style:disc"></ul>
            </div>
            <div id="deployguard-credentials-warning" style="display:none">
                <div class="notice notice-warning inline">
                    <p>
                        <strong><?php esc_html_e('This package includes settings that contain passwords, API keys or secret tokens.', 'slnwp-deployguard'); ?></strong>
                        <?php esc_html_e('Importing them replaces this site\'s own values — for example a payment gateway\'s live keys would be swapped for the source site\'s. Settings affected:', 'slnwp-deployguard'); ?>
                    </p>
                    <ul id="deployguard-credentials-list" style="margin:0 0 8px 18px;list-style:disc"></ul>
                </div>
                <label>
                    <input type="checkbox" id="deployguard-credentials-confirm" />
                    <strong><?php esc_html_e('I understand these settings, including their passwords and keys, will replace this site\'s own.', 'slnwp-deployguard'); ?></strong>
                </label>
            </div>
        </div>

        <!-- Role/capability overwrite warning — shown only when the package contains role data -->
        <div id="deployguard-roles-warning-wrap" style="display:none">
            <div class="notice notice-warning inline">
                <p>
                    <strong><?php esc_html_e('This package includes User Roles & Capabilities.', 'slnwp-deployguard'); ?></strong>
                    <?php esc_html_e('Importing will completely replace this site\'s role and capability definitions with the version from the source site. Any custom roles or capability changes made only on this site will be lost. This cannot be undone once applied.', 'slnwp-deployguard'); ?>
                </p>
            </div>
            <label>
                <input type="checkbox" id="deployguard-roles-confirm" />
                <strong><?php esc_html_e('I understand this will overwrite all roles and capabilities on this site.', 'slnwp-deployguard'); ?></strong>
            </label>
        </div>

        <button id="deployguard-btn-back-1" class="button">&larr; <?php esc_html_e('Back', 'slnwp-deployguard'); ?></button>
        <button id="deployguard-btn-start-import" class="button button-primary" style="display:none">
            <?php esc_html_e('Start Import &rarr;', 'slnwp-deployguard'); ?>
        </button>
        <button id="deployguard-btn-options" class="button button-primary" style="display:none">
            <?php esc_html_e('Configure Import &rarr;', 'slnwp-deployguard'); ?>
        </button>
    </div>

    <!-- Step 3a: Full restore options -->
    <div id="deployguard-step-3-full" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Full Restore Options', 'slnwp-deployguard'); ?></h2>

        <div class="notice notice-error inline">
            <p>
                <strong><?php esc_html_e('Warning: Full Restore replaces ALL content on this site.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('All database tables (including users, orders, and memberships) will be overwritten with data from the backup. This cannot be undone without a rollback.', 'slnwp-deployguard'); ?>
            </p>
        </div>

        <label>
            <input type="checkbox" id="deployguard-full-restore-confirm" />
            <strong><?php esc_html_e('I understand this will overwrite all site content and user data.', 'slnwp-deployguard'); ?></strong>
        </label>

        <p>
            <button id="deployguard-btn-back-2-full" class="button">&larr; <?php esc_html_e('Back', 'slnwp-deployguard'); ?></button>
            <button id="deployguard-btn-start-restore" class="button button-primary" disabled>
                <?php esc_html_e('Start Full Restore &rarr;', 'slnwp-deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3b: Plugin backup restore -->
    <div id="deployguard-step-3-plugin" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore Plugin Files', 'slnwp-deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite plugin files on this site with the backed-up versions.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('Only the selected plugin directories are affected. The database is not changed.', 'slnwp-deployguard'); ?>
            </p>
        </div>

        <div id="deployguard-plugin-restore-list"></div>

        <p>
            <button id="deployguard-btn-back-2-plugin" class="button">&larr; <?php esc_html_e('Back', 'slnwp-deployguard'); ?></button>
            <button id="deployguard-btn-start-plugin-restore" class="button button-primary">
                <?php esc_html_e('Restore Plugin Files &rarr;', 'slnwp-deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3c: Theme backup restore -->
    <div id="deployguard-step-3-theme" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore Theme Files', 'slnwp-deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite theme files on this site with the backed-up versions.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('Only the backed-up theme directories are affected. The database is not changed.', 'slnwp-deployguard'); ?>
            </p>
        </div>

        <div id="deployguard-theme-restore-list"></div>

        <p>
            <button id="deployguard-btn-back-2-theme" class="button">&larr; <?php esc_html_e('Back', 'slnwp-deployguard'); ?></button>
            <button id="deployguard-btn-start-theme-restore" class="button button-primary">
                <?php esc_html_e('Restore Theme Files &rarr;', 'slnwp-deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3d: Core backup restore -->
    <div id="deployguard-step-3-core" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore WordPress Core Files', 'slnwp-deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite wp-admin and wp-includes on this site with the backed-up versions.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('The database is not changed.', 'slnwp-deployguard'); ?>
            </p>
        </div>

        <div id="deployguard-core-restore-info"></div>

        <p>
            <button id="deployguard-btn-back-2-core" class="button">&larr; <?php esc_html_e('Back', 'slnwp-deployguard'); ?></button>
            <button id="deployguard-btn-start-core-restore" class="button button-primary">
                <?php esc_html_e('Restore Core Files &rarr;', 'slnwp-deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3e: Media Files backup restore -->
    <div id="deployguard-step-3-media" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore Media Files', 'slnwp-deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite your uploads folder with the backed-up files.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('The database is not changed.', 'slnwp-deployguard'); ?>
            </p>
        </div>

        <p>
            <button id="deployguard-btn-back-2-media" class="button">&larr; <?php esc_html_e('Back', 'slnwp-deployguard'); ?></button>
            <button id="deployguard-btn-start-media-restore" class="button button-primary">
                <?php esc_html_e('Restore Media Files &rarr;', 'slnwp-deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3: Progress & Confirm -->
    <div id="deployguard-step-4" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 3: Importing', 'slnwp-deployguard'); ?></h2>
        <div class="deployguard-progress-wrap">
            <progress id="deployguard-progress" value="0" max="100" style="width:100%;height:24px"></progress>
            <p id="deployguard-progress-label"><span class="deployguard-tick-spinner" id="deployguard-tick-spinner" hidden></span><span id="deployguard-progress-pct">0%</span></p>
            <p id="deployguard-stall-note" class="deployguard-stall-note" hidden></p>
        </div>
        <!-- Live status for the automatic post-restore image-size regen
             (ImportManager sets 'regen_thumbs' on the final response when a
             restore skipped generated sizes) — separate from the scrolling
             log so many ticks over a large media library don't spam it with
             one line each; shown/updated in place by pollThumbnailRegen()
             in import-wizard.js. Also surfaced admin-wide via the toolbar
             (see ThumbnailRegenAjax::maybeAddAdminBarNode()) in case the
             admin navigates away before it finishes. -->
        <p id="deployguard-thumb-regen-status" class="description" style="display:none"></p>
        <p id="deployguard-verbose-toggle-wrap" style="margin:6px 0">
            <label>
                <input type="checkbox" id="deployguard-verbose-toggle" <?php checked($deployguard_verbose_checked); ?> />
                <?php esc_html_e('Show detailed log', 'slnwp-deployguard'); ?>
            </label>
        </p>
        <div id="deployguard-import-log" class="deployguard-log"></div>

        <!-- Selective preview diff shown before swap — role="status" since
             this appears once, when staging finishes and the user's
             attention/decision is needed, not on every tick. -->
        <div id="deployguard-preview-wrap" class="deployguard-section" role="status" aria-live="polite" style="display:none">
            <p class="deployguard-option-section"><?php esc_html_e('Preview Changes', 'slnwp-deployguard'); ?></p>
            <!-- Files (plugin/theme/media) extract immediately during their own ticks,
                 before this preview step — unlike posts/menus, they're not staged pending
                 confirm, so they need their own note here rather than appearing in the
                 Confirm & Apply table below. Populated by renderFilesSummary() in
                 import-wizard.js, hidden when the import had no files. -->
            <div id="deployguard-preview-files-note"></div>
            <p class="deployguard-notice deployguard-notice-warning">
                <?php esc_html_e('Content has been staged in temporary tables. Review the changes below, then confirm to apply.', 'slnwp-deployguard'); ?>
            </p>
            <div id="deployguard-preview-table"></div>
            <!-- Ambiguous ID-collision rows (e.g. an existing page was copied and reworked
                 into a new page, keeping the original ID under a new slug) — one per-row
                 choice each, populated by renderAmbiguousMatches() in import-wizard.js.
                 Hidden/empty when there's nothing ambiguous in this import. -->
            <div id="deployguard-ambiguous-matches"></div>
            <!-- Term-side sibling (categories, tags, nav_menu, any taxonomy) whose id
                 collided with an unrelated live term — populated by
                 renderAmbiguousTermMatches() in import-wizard.js. Hidden/empty when
                 there's nothing ambiguous in this import. -->
            <div id="deployguard-ambiguous-term-matches"></div>
            <p>
                <strong><?php esc_html_e('This action will modify live database tables.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('A rollback backup of those tables has been created automatically. Files already written to disk (media, plugin, or theme files, if any) are not covered by rollback and are not affected either way.', 'slnwp-deployguard'); ?>
            </p>
            <button id="deployguard-btn-confirm-swap" class="button button-primary">
                <?php esc_html_e('Confirm &amp; Apply to Live', 'slnwp-deployguard'); ?>
            </button>
            <button type="button" class="button deployguard-btn-cancel-import">
                <?php esc_html_e('Cancel Import', 'slnwp-deployguard'); ?>
            </button>
        </div>

        <!-- Full restore confirmation shown before swap — same one-time
             role="status" reasoning as the selective preview above. -->
        <div id="deployguard-full-preview-wrap" class="deployguard-section" role="status" aria-live="polite" style="display:none">
            <p class="deployguard-option-section"><?php esc_html_e('Ready to Apply Full Restore', 'slnwp-deployguard'); ?></p>
            <p class="deployguard-notice deployguard-notice-error">
                <strong><?php esc_html_e('All data has been staged. Confirming will replace ALL live database tables.', 'slnwp-deployguard'); ?></strong>
                <?php esc_html_e('A rollback backup of those tables has been created automatically. Files already restored to disk (uploads, plugins, themes, core) are not covered by rollback — they stay as restored regardless of whether you later roll back the database.', 'slnwp-deployguard'); ?>
            </p>
            <div id="deployguard-full-preview-info"></div>

            <!-- Plugins-to-disable checklist — populated from data.active_plugins by
                 renderFullRestorePreview() in import-wizard.js (Pro-only; see
                 ImportManager::activePluginsForFullRestoreChecklist()). Mirrors the
                 identical "disable after restore" checklist the standalone installer
                 already offers on its own Preflight step for a Full Backup package. -->
            <div id="deployguard-full-restore-plugins-wrap" style="display:none;margin:16px 0">
                <p><strong><?php esc_html_e('Plugins', 'slnwp-deployguard'); ?></strong></p>
                <p class="description"><?php esc_html_e('This backup had these plugins active. Tick any you want disabled immediately after the restore completes (e.g. a firewall or caching plugin that could interfere with a first look at the site).', 'slnwp-deployguard'); ?></p>
                <div id="deployguard-full-restore-plugins-list"></div>
            </div>

            <!-- Opt-in "create or reset an admin account" — see
                 ImportManager::createOrResetAdminAfterFullRestore()'s own
                 docblock. Unchecked by default; only shown at all when
                 deployguard.admin_account_reset_available is true (Pro +
                 the Security tab's master toggle — see AdminMenu.php's own
                 comment on that flag). A Full Restore overwrites wp_users
                 wholesale, which can otherwise leave whoever's performing
                 this restore locked out if their own account doesn't
                 survive the swap. -->
            <div id="deployguard-admin-account-wrap" style="display:none;margin:16px 0">
                <label>
                    <input type="checkbox" id="deployguard-admin-account-cb" />
                    <?php esc_html_e('Create or reset an admin account after this restore', 'slnwp-deployguard'); ?>
                </label>
                <p class="description"><?php esc_html_e('A Full Restore replaces your user accounts with whatever the backup contained. Use this to guarantee a working login regardless of what that turns out to be. If the username below already exists after the restore, its password is reset and it\'s ensured to have the administrator role — nothing else about that account is touched.', 'slnwp-deployguard'); ?></p>
                <div id="deployguard-admin-account-fields" style="display:none;margin-top:8px">
                    <p>
                        <label for="deployguard-admin-account-username"><?php esc_html_e('Username', 'slnwp-deployguard'); ?></label><br>
                        <input type="text" id="deployguard-admin-account-username" class="regular-text" autocomplete="off" />
                    </p>
                    <p>
                        <label for="deployguard-admin-account-email"><?php esc_html_e('Email', 'slnwp-deployguard'); ?></label><br>
                        <input type="email" id="deployguard-admin-account-email" class="regular-text" autocomplete="off" />
                    </p>
                    <p>
                        <label for="deployguard-admin-account-password"><?php esc_html_e('Password', 'slnwp-deployguard'); ?></label><br>
                        <span class="deployguard-password-wrap">
                            <input type="password" id="deployguard-admin-account-password" class="regular-text" autocomplete="new-password" />
                            <button type="button" class="button deployguard-password-reveal" aria-controls="deployguard-admin-account-password" aria-pressed="false" data-show="<?php esc_attr_e('Show', 'slnwp-deployguard'); ?>" data-hide="<?php esc_attr_e('Hide', 'slnwp-deployguard'); ?>"><?php esc_html_e('Show', 'slnwp-deployguard'); ?></button>
                        </span><br>
                        <span class="description"><?php esc_html_e('At least 5 characters.', 'slnwp-deployguard'); ?></span>
                    </p>
                </div>
            </div>

            <button id="deployguard-btn-confirm-restore" class="button button-primary">
                <?php esc_html_e('Confirm Full Restore', 'slnwp-deployguard'); ?>
            </button>
            <button type="button" class="button deployguard-btn-cancel-import">
                <?php esc_html_e('Cancel Import', 'slnwp-deployguard'); ?>
            </button>
        </div>

        <!-- Post-swap / post-restore success. role="status"/aria-live="polite"
             here (not on the percentage label or tick log above, which update
             far too often to announce every change) — this panel appears
             exactly ONCE when the import actually finishes, the one moment
             worth an automatic screen-reader announcement. -->
        <div id="deployguard-done-wrap" class="deployguard-section" role="status" aria-live="polite" style="display:none">
            <p id="deployguard-done-title" class="deployguard-option-section"><?php esc_html_e('Import Complete!', 'slnwp-deployguard'); ?></p>
            <p id="deployguard-done-text"><?php esc_html_e('The database changes have been applied to live. Accept to finalize now, or Rollback to undo just those database changes — files already written to disk, if any, are not affected either way.', 'slnwp-deployguard'); ?></p>
            <!-- What was actually imported (files and/or table data) — populated by
                 renderImportSummary() in import-wizard.js for Selective Deploy imports. -->
            <div id="deployguard-done-summary"></div>
            <!-- Post-import sanity-check warnings (e.g. a menu item pointing at content
                 that isn't on the destination) — populated by renderPostImportWarnings()
                 in import-wizard.js. Empty/hidden when nothing looks broken. -->
            <div id="deployguard-done-warnings"></div>
            <!-- Shown only when deployguard.divi_active (localized in
                 AdminMenu.php from DiviCacheAjax::isDiviActive()) and this
                 wasn't a file-only backup restore — see import-wizard.js's
                 'done' branch. Divi caches generated CSS and only refreshes
                 it via its own Builder/Theme Options UI, so content this
                 import wrote directly into the database never triggers
                 that refresh on its own. -->
            <div id="deployguard-divi-cache-wrap" class="notice notice-info inline" style="display:none">
                <p id="deployguard-divi-cache-note"><?php esc_html_e('This import may have included Divi content. Divi caches its generated CSS and only refreshes it when a change is made through its own Builder — imported pages or layouts may not show their real styling until that cache is cleared.', 'slnwp-deployguard'); ?></p>
                <p>
                    <button type="button" id="deployguard-divi-cache-btn" class="button button-secondary"><?php esc_html_e('Clear Divi Static CSS Cache', 'slnwp-deployguard'); ?></button>
                    <span id="deployguard-divi-cache-status" role="status" aria-live="polite" style="margin-left:8px"></span>
                </p>
            </div>
            <p id="deployguard-done-decision-note" class="description">
                <?php esc_html_e('If you leave this page without choosing, nothing is lost — this import will be automatically accepted after 24 hours. You can also come back and Accept or Rollback it any time before then from the Imports page.', 'slnwp-deployguard'); ?>
            </p>
            <button id="deployguard-btn-accept" class="button button-primary">
                <?php esc_html_e('Accept', 'slnwp-deployguard'); ?>
            </button>
            <button id="deployguard-btn-rollback" class="button">
                <?php esc_html_e('Rollback', 'slnwp-deployguard'); ?>
            </button>
            <a id="deployguard-link-import-history" href="<?php echo esc_url(admin_url('admin.php?page=deployguard-import-history')); ?>" class="button">
                <?php esc_html_e('Go to Imports Page', 'slnwp-deployguard'); ?>
            </a>
            <a href="<?php echo esc_url(home_url()); ?>" class="button" target="_blank">
                <?php esc_html_e('View Site', 'slnwp-deployguard'); ?>
            </a>
        </div>
    </div>

    <div id="deployguard-error-banner" class="notice notice-error" role="alert" aria-live="assertive" tabindex="-1" style="display:none">
        <p id="deployguard-error-message"></p>
        <ul id="deployguard-error-suggestions" style="margin:0 0 12px 20px;display:none"></ul>
    </div>
</div>
