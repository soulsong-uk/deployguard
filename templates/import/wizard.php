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
    <h1><?php esc_html_e('DeployGuard — Import', 'deployguard'); ?></h1>

    <!-- Populated by JS when navigating here from the Packages page via ?restore= -->
    <div id="deployguard-restore-from-note" class="notice notice-info inline" style="display:none;margin-bottom:16px"></div>

    <!-- Step 1: Upload -->
    <div id="deployguard-step-1" class="deployguard-step">
        <h2><?php esc_html_e('Step 1: Upload Package', 'deployguard'); ?></h2>
        <p><?php esc_html_e('Upload a .deployguard.zip package created by DeployGuard.', 'deployguard'); ?></p>
        <input type="file" id="deployguard-file-input" accept=".zip" />
        <button id="deployguard-btn-upload" class="button button-primary" disabled>
            <?php esc_html_e('Upload &rarr;', 'deployguard'); ?>
        </button>
        <div id="deployguard-upload-progress" style="display:none">
            <p><?php esc_html_e('Uploading…', 'deployguard'); ?></p>
        </div>
    </div>

    <!-- Step 2: Package details + import options (merged) -->
    <div id="deployguard-step-2" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Review &amp; Configure', 'deployguard'); ?></h2>
        <div id="deployguard-analysis-results"></div>

        <!-- Import options — shown for selective deploy only -->
        <div id="deployguard-import-options-wrap" style="display:none">
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e('Conflict Strategy', 'deployguard'); ?></th>
                    <td>
                        <select id="deployguard-conflict-strategy">
                            <option value="overwrite_by_slug"><?php esc_html_e('Overwrite by slug (recommended)', 'deployguard'); ?></option>
                            <option value="overwrite_by_id"><?php esc_html_e('Overwrite by ID', 'deployguard'); ?></option>
                            <option value="skip_existing"><?php esc_html_e('Skip existing', 'deployguard'); ?></option>
                            <option value="create_new"><?php esc_html_e('Create as new draft', 'deployguard'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Author Mapping', 'deployguard'); ?></th>
                    <td>
                        <select id="deployguard-author-strategy">
                            <option value="map_to_admin"><?php esc_html_e('Map all to admin (recommended)', 'deployguard'); ?></option>
                            <option value="preserve_by_login"><?php esc_html_e('Match by username', 'deployguard'); ?></option>
                            <option value="preserve_id"><?php esc_html_e('Preserve original author IDs', 'deployguard'); ?></option>
                        </select>
                    </td>
                </tr>
            </table>

            <!-- Conflict Strategy explainer — what each option actually does, what it
                 does/doesn't cover, and the cross-site risk warning. Only the description
                 matching the currently-selected dropdown value is shown (see
                 deployguard-strategy-desc-* below and the change listener in import-wizard.js
                 that toggles them); default-visible one here matches the select's default
                 (first option, overwrite_by_slug). -->
            <div style="margin:10px 0 16px;max-width:720px">
                <p class="description" style="margin-bottom:6px"><strong><?php esc_html_e('What Conflict Strategy does', 'deployguard'); ?></strong></p>
                <p class="description deployguard-strategy-desc" data-strategy="overwrite_by_slug" style="margin:0 0 10px">
                    <strong><?php esc_html_e('Overwrite by slug (recommended):', 'deployguard'); ?></strong>
                    <?php esc_html_e('an incoming page/post is matched to an existing one with the same slug and updated in place; a slug that doesn\'t exist yet is created new. This is the only fully-supported option — it\'s also what keeps related data (custom fields, Divi layout assignments, menu/category links) correctly pointing at the right content afterward. If you duplicated a page in dev and then edited the original\'s own slug, this correctly treats the duplicate as new and updates the original in place by its own ID, as long as both are included in this same package — deploying them in two separate imports loses that whole-package context.', 'deployguard'); ?>
                </p>
                <p class="description deployguard-strategy-desc" data-strategy="overwrite_by_id" style="margin:0 0 10px;display:none">
                    <strong><?php esc_html_e('Overwrite by ID:', 'deployguard'); ?></strong>
                    <?php esc_html_e('no slug matching at all — whatever ID the incoming post had on the source site is written straight over the destination post with that same ID, whatever that happens to be. Related data is not fixed up afterward.', 'deployguard'); ?>
                </p>
                <p class="description deployguard-strategy-desc" data-strategy="skip_existing" style="margin:0 0 10px;display:none">
                    <strong><?php esc_html_e('Skip existing:', 'deployguard'); ?></strong>
                    <?php esc_html_e('any incoming post whose slug already exists on this site is left alone entirely — only genuinely new slugs are imported. Related data for skipped posts is not fixed up.', 'deployguard'); ?>
                </p>
                <p class="description deployguard-strategy-desc" data-strategy="create_new" style="margin:0 0 10px;display:none">
                    <strong><?php esc_html_e('Create as new draft:', 'deployguard'); ?></strong>
                    <?php esc_html_e('every incoming post is imported as a brand-new draft with a modified slug, even if a matching slug already exists — nothing existing is touched. Related data is not fixed up.', 'deployguard'); ?>
                </p>
                <p class="description" style="margin-bottom:10px">
                    <?php esc_html_e('Note: Menus, categories, and tags are always matched by slug, regardless of which option you choose above. Media files always overwrite by their upload path (year/month/filename), and Settings always overwrite by option name — neither is affected by this setting at all.', 'deployguard'); ?>
                </p>
                <div class="notice notice-warning inline">
                    <p>
                        <strong><?php esc_html_e('Built for deploying between environments of the same site.', 'deployguard'); ?></strong>
                        <?php esc_html_e('This plugin assumes the package came from your own dev/staging copy of this site, where a matching slug reliably means "the same page."', 'deployguard'); ?>
                    </p>
                    <p>
                        <?php esc_html_e('If you\'re importing a package from a genuinely different, unrelated site, a matching slug is a coincidence, not the same content — "Overwrite by slug" can silently update the wrong live page, and "Overwrite by ID" can silently replace whatever unrelated content currently has that numeric ID.', 'deployguard'); ?>
                    </p>
                    <p>
                        <?php esc_html_e('Review the conflicts listed above carefully before proceeding, and remember a selective import can be rolled back afterward if the wrong content gets overwritten.', 'deployguard'); ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- Plugin/theme files restore pickers — siblings of deployguard-import-options-wrap
             (not children of it), since that wrap hides entirely when a package has no post
             content, but a plugin/theme-files-only package is exactly the case these need to
             show for. Populated by renderSlugRestoreList() in import-wizard.js from
             manifest.content.plugin_slugs/theme_slugs (what ExportManager actually bundled). -->
        <div id="deployguard-plugin-files-restore-wrap" style="display:none;margin-bottom:16px">
            <p><strong><?php esc_html_e('Plugin Files to Restore', 'deployguard'); ?></strong></p>
            <p class="description"><?php esc_html_e('This package bundled the plugin files below. Uncheck any you don\'t want written to this site — useful if you just need to roll back a single plugin that broke something, without touching the rest.', 'deployguard'); ?></p>
            <div id="deployguard-plugin-files-restore-list"></div>
        </div>
        <div id="deployguard-theme-files-restore-wrap" style="display:none;margin-bottom:16px">
            <p><strong><?php esc_html_e('Theme Files to Restore', 'deployguard'); ?></strong></p>
            <p class="description"><?php esc_html_e('This package bundled the theme files below. Uncheck any you don\'t want written to this site.', 'deployguard'); ?></p>
            <div id="deployguard-theme-files-restore-list"></div>
        </div>

        <!-- Role/capability overwrite warning — shown only when the package contains role data -->
        <div id="deployguard-roles-warning-wrap" style="display:none">
            <div class="notice notice-warning inline">
                <p>
                    <strong><?php esc_html_e('This package includes User Roles & Capabilities.', 'deployguard'); ?></strong>
                    <?php esc_html_e('Importing will completely replace this site\'s role and capability definitions with the version from the source site. Any custom roles or capability changes made only on this site will be lost. This cannot be undone once applied.', 'deployguard'); ?>
                </p>
            </div>
            <label>
                <input type="checkbox" id="deployguard-roles-confirm" />
                <strong><?php esc_html_e('I understand this will overwrite all roles and capabilities on this site.', 'deployguard'); ?></strong>
            </label>
        </div>

        <button id="deployguard-btn-back-1" class="button">&larr; <?php esc_html_e('Back', 'deployguard'); ?></button>
        <button id="deployguard-btn-start-import" class="button button-primary" style="display:none">
            <?php esc_html_e('Start Import &rarr;', 'deployguard'); ?>
        </button>
        <button id="deployguard-btn-options" class="button button-primary" style="display:none">
            <?php esc_html_e('Configure Import &rarr;', 'deployguard'); ?>
        </button>
    </div>

    <!-- Step 3a: Full restore options -->
    <div id="deployguard-step-3-full" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Full Restore Options', 'deployguard'); ?></h2>

        <div class="notice notice-error inline">
            <p>
                <strong><?php esc_html_e('Warning: Full Restore replaces ALL content on this site.', 'deployguard'); ?></strong>
                <?php esc_html_e('All database tables (including users, orders, and memberships) will be overwritten with data from the backup. This cannot be undone without a rollback.', 'deployguard'); ?>
            </p>
        </div>

        <label>
            <input type="checkbox" id="deployguard-full-restore-confirm" />
            <strong><?php esc_html_e('I understand this will overwrite all site content and user data.', 'deployguard'); ?></strong>
        </label>

        <p>
            <button id="deployguard-btn-back-2-full" class="button">&larr; <?php esc_html_e('Back', 'deployguard'); ?></button>
            <button id="deployguard-btn-start-restore" class="button button-primary" disabled>
                <?php esc_html_e('Start Full Restore &rarr;', 'deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3b: Plugin backup restore -->
    <div id="deployguard-step-3-plugin" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore Plugin Files', 'deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite plugin files on this site with the backed-up versions.', 'deployguard'); ?></strong>
                <?php esc_html_e('Only the selected plugin directories are affected. The database is not changed.', 'deployguard'); ?>
            </p>
        </div>

        <div id="deployguard-plugin-restore-list"></div>

        <p>
            <button id="deployguard-btn-back-2-plugin" class="button">&larr; <?php esc_html_e('Back', 'deployguard'); ?></button>
            <button id="deployguard-btn-start-plugin-restore" class="button button-primary">
                <?php esc_html_e('Restore Plugin Files &rarr;', 'deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3c: Theme backup restore -->
    <div id="deployguard-step-3-theme" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore Theme Files', 'deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite theme files on this site with the backed-up versions.', 'deployguard'); ?></strong>
                <?php esc_html_e('Only the backed-up theme directories are affected. The database is not changed.', 'deployguard'); ?>
            </p>
        </div>

        <div id="deployguard-theme-restore-list"></div>

        <p>
            <button id="deployguard-btn-back-2-theme" class="button">&larr; <?php esc_html_e('Back', 'deployguard'); ?></button>
            <button id="deployguard-btn-start-theme-restore" class="button button-primary">
                <?php esc_html_e('Restore Theme Files &rarr;', 'deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3d: Core backup restore -->
    <div id="deployguard-step-3-core" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore WordPress Core Files', 'deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite wp-admin and wp-includes on this site with the backed-up versions.', 'deployguard'); ?></strong>
                <?php esc_html_e('The database is not changed.', 'deployguard'); ?>
            </p>
        </div>

        <div id="deployguard-core-restore-info"></div>

        <p>
            <button id="deployguard-btn-back-2-core" class="button">&larr; <?php esc_html_e('Back', 'deployguard'); ?></button>
            <button id="deployguard-btn-start-core-restore" class="button button-primary">
                <?php esc_html_e('Restore Core Files &rarr;', 'deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3e: Media Files backup restore -->
    <div id="deployguard-step-3-media" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 2: Restore Media Files', 'deployguard'); ?></h2>

        <div class="notice notice-warning inline">
            <p>
                <strong><?php esc_html_e('This will overwrite your uploads folder with the backed-up files.', 'deployguard'); ?></strong>
                <?php esc_html_e('The database is not changed.', 'deployguard'); ?>
            </p>
        </div>

        <p>
            <button id="deployguard-btn-back-2-media" class="button">&larr; <?php esc_html_e('Back', 'deployguard'); ?></button>
            <button id="deployguard-btn-start-media-restore" class="button button-primary">
                <?php esc_html_e('Restore Media Files &rarr;', 'deployguard'); ?>
            </button>
        </p>
    </div>

    <!-- Step 3: Progress & Confirm -->
    <div id="deployguard-step-4" class="deployguard-step" style="display:none">
        <h2><?php esc_html_e('Step 3: Importing', 'deployguard'); ?></h2>
        <div class="deployguard-progress-wrap">
            <progress id="deployguard-progress" value="0" max="100" style="width:100%;height:24px"></progress>
            <p id="deployguard-progress-label">0%</p>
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
                <?php esc_html_e('Show detailed log', 'deployguard'); ?>
            </label>
        </p>
        <div id="deployguard-import-log" class="deployguard-log"></div>

        <!-- Selective preview diff shown before swap -->
        <div id="deployguard-preview-wrap" class="deployguard-section" style="display:none">
            <p class="deployguard-option-section"><?php esc_html_e('Preview Changes', 'deployguard'); ?></p>
            <!-- Files (plugin/theme/media) extract immediately during their own ticks,
                 before this preview step — unlike posts/menus, they're not staged pending
                 confirm, so they need their own note here rather than appearing in the
                 Confirm & Apply table below. Populated by renderFilesSummary() in
                 import-wizard.js, hidden when the import had no files. -->
            <div id="deployguard-preview-files-note"></div>
            <p class="deployguard-notice deployguard-notice-warning">
                <?php esc_html_e('Content has been staged in temporary tables. Review the changes below, then confirm to apply.', 'deployguard'); ?>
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
                <strong><?php esc_html_e('This action will modify live database tables.', 'deployguard'); ?></strong>
                <?php esc_html_e('A rollback backup of those tables has been created automatically. Files already written to disk (media, plugin, or theme files, if any) are not covered by rollback and are not affected either way.', 'deployguard'); ?>
            </p>
            <button id="deployguard-btn-confirm-swap" class="button button-primary">
                <?php esc_html_e('Confirm &amp; Apply to Live', 'deployguard'); ?>
            </button>
            <button type="button" class="button deployguard-btn-cancel-import">
                <?php esc_html_e('Cancel Import', 'deployguard'); ?>
            </button>
        </div>

        <!-- Full restore confirmation shown before swap -->
        <div id="deployguard-full-preview-wrap" class="deployguard-section" style="display:none">
            <p class="deployguard-option-section"><?php esc_html_e('Ready to Apply Full Restore', 'deployguard'); ?></p>
            <p class="deployguard-notice deployguard-notice-error">
                <strong><?php esc_html_e('All data has been staged. Confirming will replace ALL live database tables.', 'deployguard'); ?></strong>
                <?php esc_html_e('A rollback backup of those tables has been created automatically. Files already restored to disk (uploads, plugins, themes, core) are not covered by rollback — they stay as restored regardless of whether you later roll back the database.', 'deployguard'); ?>
            </p>
            <div id="deployguard-full-preview-info"></div>

            <!-- Plugins-to-disable checklist — populated from data.active_plugins by
                 renderFullRestorePreview() in import-wizard.js (Pro-only; see
                 ImportManager::activePluginsForFullRestoreChecklist()). Mirrors the
                 identical "disable after restore" checklist the standalone installer
                 already offers on its own Preflight step for a Full Backup package. -->
            <div id="deployguard-full-restore-plugins-wrap" style="display:none;margin:16px 0">
                <p><strong><?php esc_html_e('Plugins', 'deployguard'); ?></strong></p>
                <p class="description"><?php esc_html_e('This backup had these plugins active. Tick any you want disabled immediately after the restore completes (e.g. a firewall or caching plugin that could interfere with a first look at the site).', 'deployguard'); ?></p>
                <div id="deployguard-full-restore-plugins-list"></div>
            </div>

            <button id="deployguard-btn-confirm-restore" class="button button-primary">
                <?php esc_html_e('Confirm Full Restore', 'deployguard'); ?>
            </button>
            <button type="button" class="button deployguard-btn-cancel-import">
                <?php esc_html_e('Cancel Import', 'deployguard'); ?>
            </button>
        </div>

        <!-- Post-swap / post-restore success -->
        <div id="deployguard-done-wrap" class="deployguard-section" style="display:none">
            <p id="deployguard-done-title" class="deployguard-option-section"><?php esc_html_e('Import Complete!', 'deployguard'); ?></p>
            <p id="deployguard-done-text"><?php esc_html_e('The database changes have been applied to live. Accept to finalize now, or Rollback to undo just those database changes — files already written to disk, if any, are not affected either way.', 'deployguard'); ?></p>
            <!-- What was actually imported (files and/or table data) — populated by
                 renderImportSummary() in import-wizard.js for Selective Deploy imports. -->
            <div id="deployguard-done-summary"></div>
            <!-- Post-import sanity-check warnings (e.g. a menu item pointing at content
                 that isn't on the destination) — populated by renderPostImportWarnings()
                 in import-wizard.js. Empty/hidden when nothing looks broken. -->
            <div id="deployguard-done-warnings"></div>
            <p id="deployguard-done-decision-note" class="description">
                <?php esc_html_e('If you leave this page without choosing, nothing is lost — this import will be automatically accepted after 24 hours. You can also come back and Accept or Rollback it any time before then from the Imports page.', 'deployguard'); ?>
            </p>
            <button id="deployguard-btn-accept" class="button button-primary">
                <?php esc_html_e('Accept', 'deployguard'); ?>
            </button>
            <button id="deployguard-btn-rollback" class="button">
                <?php esc_html_e('Rollback', 'deployguard'); ?>
            </button>
            <a id="deployguard-link-import-history" href="<?php echo esc_url(admin_url('admin.php?page=deployguard-import-history')); ?>" class="button">
                <?php esc_html_e('Go to Imports Page', 'deployguard'); ?>
            </a>
            <a href="<?php echo esc_url(home_url()); ?>" class="button" target="_blank">
                <?php esc_html_e('View Site', 'deployguard'); ?>
            </a>
        </div>
    </div>

    <div id="deployguard-error-banner" class="notice notice-error" style="display:none">
        <p id="deployguard-error-message"></p>
        <ul id="deployguard-error-suggestions" style="margin:0 0 12px 20px;display:none"></ul>
    </div>
</div>
