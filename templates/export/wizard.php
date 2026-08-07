<?php
/**
 * Export Wizard — multi-step HTML shell (Full Backup / Selective Deploy /
 * Plugin·Theme·Core Backup); assets/js/export-wizard.js drives step
 * visibility and every AJAX call (ExportAjax: scan/init/tick, plus the two
 * authenticated downloads).
 *
 * $public_types/$builder_types below only ever lists post types registered
 * with show_ui => true (get_post_types(['show_ui' => true])) — so Divi's
 * et_template/et_body_layout/etc. and ACF's acf-field-group/acf-post-type/
 * acf-taxonomy/acf-ui-options-page never appear here at all, since those are
 * all registered show_ui => false. $skip below is not what hides them (it
 * only additionally hides a handful of otherwise-visible internal types);
 * those CPTs are picked up automatically by ExportManager's
 * resolveDiviTemplatePostTypes()/resolveAcfConfigPostTypes() whenever
 * "Divi Page Builder" / "SCF/ACF" is ticked, with no picker entry of their
 * own — same pattern Navigation Menus already uses.
 */
defined('ABSPATH') || exit;

$deployguard_is_pro = \DeployGuard\Licensing\Tier::isPro();

$ext_options = [
    'zip'    => '.zip — ZIP archives',
    'tar.gz' => '.tar.gz — Gzipped tarballs',
    'gz'     => '.gz — Gzip files',
    'rar'    => '.rar — RAR archives',
    '7z'     => '.7z — 7-Zip archives',
    'sql'    => '.sql — SQL dump files',
];
$default_excluded = ['zip', 'tar.gz'];

$types = get_post_types(['show_ui' => true], 'objects');
$skip  = ['attachment', 'revision', 'nav_menu_item', 'custom_css', 'user_request', 'oembed_cache', 'wp_navigation',
          'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page'];
$public_types  = [];
$builder_types = [];
foreach ($types as $type) {
    if (in_array($type->name, $skip, true)) { continue; }
    if ($type->publicly_queryable || $type->public) {
        $public_types[] = $type;
    } else {
        $builder_types[] = $type;
    }
}

$option_groups = \DeployGuard\Options\OptionsWhitelist::getGroups();
?>

<div class="wrap deployguard-wrap" id="deployguard-app">

    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <h1><?php esc_html_e('DeployGuard — Export', 'deployguard'); ?></h1>
        <button id="deployguard-btn-toggle-wizard" class="button">
            <?php esc_html_e('Step-by-step wizard', 'deployguard'); ?>
        </button>
    </div>

    <div class="deployguard-export-layout">

        <!-- ── Config panel ─────────────────────────────────────────── -->
        <div class="deployguard-config-panel">

            <!-- Mode selector -->
            <div class="deployguard-mode-toggle">
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-selective" value="selective" checked />
                    <strong><?php esc_html_e('Selective Deploy', 'deployguard'); ?></strong>
                    &mdash; <?php esc_html_e('Export specific content only. Users, orders and transients are left untouched.', 'deployguard'); ?>
                </label><br>

                <p class="description" style="margin:10px 0 4px"><strong><?php esc_html_e('Restorable via the standalone installer:', 'deployguard'); ?></strong></p>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-full" value="full_backup" />
                    <strong><?php esc_html_e('Full Backup', 'deployguard'); ?></strong>
                    &mdash; <?php esc_html_e('Export all database tables and wp-content files. Use as a safety net before a selective deploy.', 'deployguard'); ?>
                </label><br>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-plugin" value="plugin_backup" />
                    <strong><?php esc_html_e('Plugin Backup', 'deployguard'); ?></strong>
                    &mdash; <?php esc_html_e('Back up specific Plugins before updating them.', 'deployguard'); ?>
                </label><br>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-theme" value="theme_backup" />
                    <strong><?php esc_html_e('Theme Backup', 'deployguard'); ?></strong>
                    &mdash; <?php esc_html_e('Back up specific Themes before updating them.', 'deployguard'); ?>
                </label>
            </div>

            <hr>

            <!-- ══════════════════════════════════════════════════════
                 SELECTIVE OPTIONS — split into wizard step sections
                 In default mode all sections are visible (scrollable form).
                 In wizard mode only the active section is shown.
            ═══════════════════════════════════════════════════════════ -->
            <div id="deployguard-selective-opts">

                <!-- ── Step 1: Post Types ─────────────────────────── -->
                <div class="deployguard-step-section" data-step="1">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php esc_html_e('Step 1 of 6 — Content', 'deployguard'); ?></p>
                        <h3 class="deployguard-step-question"><?php esc_html_e('What content would you like to export?', 'deployguard'); ?></h3>
                        <p class="description"><?php esc_html_e('Select the types of content you want to move to your target site. Only published, draft, private and scheduled items are included — user accounts, orders and transients are never exported.', 'deployguard'); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php esc_html_e('Post Types', 'deployguard'); ?></p>
                    <p class="description" style="margin-bottom:10px"><?php esc_html_e('Choose which content types to export.', 'deployguard'); ?></p>

                    <?php foreach ($public_types as $type) : ?>
                        <label>
                            <input type="checkbox" class="deployguard-post-type" value="<?php echo esc_attr($type->name); ?>" />
                            <?php echo esc_html($type->label); ?>
                        </label><br>
                        <?php if ($type->name === 'page') : ?>
                        <?php endif; ?>
                    <?php endforeach;
                    if (!empty($builder_types)) : ?>
                        <p class="description" style="margin:10px 0 4px"><?php esc_html_e('Page builder &amp; system content (not publicly visible on the front end):', 'deployguard'); ?></p>
                        <?php foreach ($builder_types as $type) : ?>
                        <label>
                            <input type="checkbox" class="deployguard-post-type" value="<?php echo esc_attr($type->name); ?>" />
                            <?php echo esc_html($type->label); ?>
                        </label><br>
                    <?php endforeach; endif; ?>

                    <p class="deployguard-notice deployguard-notice-info" id="deployguard-selective-notice" style="margin-top:12px">
                        <?php esc_html_e('Users, orders, memberships, and transients are never exported in selective mode.', 'deployguard'); ?>
                    </p>
                </div>

                <!-- ── Step 2: Navigation ─────────────────────────── -->
                <div class="deployguard-step-section" data-step="2">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php esc_html_e('Step 2 of 6 — Navigation', 'deployguard'); ?></p>
                        <h3 class="deployguard-step-question"><?php esc_html_e('Do you want to include navigation menus?', 'deployguard'); ?></h3>
                        <p class="description"><?php esc_html_e('Navigation menus control your site\'s header, footer and sidebar links. Enable this if you\'ve added, removed or re-arranged any menus since the last deploy. This covers classic WordPress menus, block-based navigation, and menu location assignments.', 'deployguard'); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php esc_html_e('Navigation', 'deployguard'); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-menus" />
                        <?php esc_html_e('Navigation Menus', 'deployguard'); ?>
                    </label>
                    <p class="description" style="margin:4px 0 0 24px"><?php esc_html_e('Includes classic menus, block-based navigation and menu location assignments.', 'deployguard'); ?></p>
                    <!-- Proactive "your menu(s) link to pages not currently selected" prompt —
                         populated by checkMenuPageCoverage() in export-wizard.js, live as the
                         user checks Navigation Menus / changes their page selection. Empty/
                         hidden whenever nothing needs flagging. -->
                    <div id="deployguard-menu-pages-warning" style="margin:8px 0 0 24px"></div>
                </div>

                <!-- ── Step 3: Media ──────────────────────────────── -->
                <div class="deployguard-step-section" data-step="3">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php esc_html_e('Step 3 of 6 — Media', 'deployguard'); ?></p>
                        <h3 class="deployguard-step-question"><?php esc_html_e('Do you want to include media files?', 'deployguard'); ?></h3>
                        <p class="description"><?php esc_html_e('This covers images, PDFs and documents from your uploads folder, plus the database records for each file. If your posts use featured images or embedded photos that don\'t yet exist on the target site, enable this. You can export all uploads or only the files attached to the content you\'re exporting.', 'deployguard'); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php esc_html_e('Files — Media', 'deployguard'); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-media" />
                        <strong><?php esc_html_e('Media Files', 'deployguard'); ?></strong>
                    </label>
                    <p class="description" style="margin:2px 0 0 24px"><?php esc_html_e('Exports image and document files from your uploads folder and attachment database records.', 'deployguard'); ?></p>
                    <div id="deployguard-media-mode-wrap" style="display:none;margin:8px 0 4px 24px">
                        <label>
                            <input type="radio" name="deployguard_media_mode" value="all" checked />
                            <?php esc_html_e('All uploads', 'deployguard'); ?>
                        </label>
                        <span class="description"> &mdash; <?php esc_html_e('Export everything in wp-content/uploads (can be large)', 'deployguard'); ?></span><br>
                        <label>
                            <input type="radio" name="deployguard_media_mode" value="related" />
                            <?php esc_html_e('Files used by selected posts only', 'deployguard'); ?>
                        </label>
                        <span class="description"> &mdash; <?php esc_html_e('Only images and files attached to the posts you\'re exporting', 'deployguard'); ?></span>
                    </div>
                </div>

                <!-- ── Step 4: Theme & Plugin Files ──────────────── -->
                <div class="deployguard-step-section" data-step="4">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php esc_html_e('Step 4 of 6 — Theme & Plugin Files', 'deployguard'); ?></p>
                        <h3 class="deployguard-step-question"><?php esc_html_e('Do you want to include theme or plugin files?', 'deployguard'); ?></h3>
                        <p class="description"><?php esc_html_e('The file checkboxes below are only needed if you have directly edited theme or plugin PHP, CSS or template files on this server. Changes made through the WordPress Customiser or plugin settings screens are saved as database settings instead — use the Settings checkboxes alongside each one, independently of whether you also export files.', 'deployguard'); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php esc_html_e('Files — Theme &amp; Plugins', 'deployguard'); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-themes" />
                        <strong><?php esc_html_e('Theme Files', 'deployguard'); ?></strong>
                    </label>
                    <p class="description" style="margin:2px 0 8px 24px"><?php esc_html_e('PHP, CSS and template files for whichever installed themes you select below. Only needed if you\'ve edited theme files directly — not just the Customiser.', 'deployguard'); ?></p>


                    <label>
                        <input type="checkbox" id="deployguard-include-plugins" />
                        <strong><?php esc_html_e('Plugin Files', 'deployguard'); ?></strong>
                    </label>
                    <p class="description" style="margin:2px 0 8px 24px"><?php esc_html_e('All plugin directories. Only needed if you\'ve manually modified plugin files on this server.', 'deployguard'); ?></p>

                    <label>
                        <input type="checkbox" class="deployguard-option-group" value="theme_plugins" />
                        <strong><?php esc_html_e('Theme & Plugin Settings', 'deployguard'); ?></strong>
                        <span class="description deployguard-group-count" data-group="theme_plugins"></span>
                    </label>
                    <?php
                    // OptionsWhitelist::getGroups() appends a sentence to this description
                    // whenever Divi is the active theme, pointing at the separate "Divi"
                    // option group checkbox in Step 5 (Options & Settings). Default here is
                    // the safe (sentence-stripped) version — correct for wporg, which has no
                    // Step 5 at all so that reference would dangle. Stripped at the template
                    // level, not in OptionsWhitelist itself, since that class's Divi
                    // detection is also used for real export filtering and must stay
                    // accurate regardless of build tier — this only affects displayed text.
                    $deployguard_theme_plugins_desc = str_replace(
                        " Divi's theme, Customiser and Custom CSS settings are excluded from this group — tick the separate Divi group below to export those.",
                        '',
                        $option_groups['theme_plugins']['description']
                    );
                    ?>
                    <p class="description" style="margin:2px 0 0 24px"><?php echo esc_html($deployguard_theme_plugins_desc); ?></p>
                    <p class="description" style="margin:2px 0 0 24px"><?php esc_html_e('For block themes, this includes Site Editor color/typography/spacing style customizations. Custom fonts uploaded via the Site Editor\'s Font Library are not included.', 'deployguard'); ?></p>
                </div>


                <!-- ── Step 6 / Review ────────────────────────────── -->
                <div class="deployguard-step-section" data-step="review">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php esc_html_e('Step 6 of 6 — Review', 'deployguard'); ?></p>
                        <h3 class="deployguard-step-question"><?php esc_html_e('Here\'s your export — ready to scan?', 'deployguard'); ?></h3>
                        <p class="description"><?php esc_html_e('Check the summary of your selections below. Give your package a name, then click Scan to verify exactly what will be included before the archive is built.', 'deployguard'); ?></p>
                    </div>

                    <!-- Summary rendered by JS in wizard mode -->
                    <div id="deployguard-wizard-summary" class="deployguard-wizard-only"></div>

                    <hr class="deployguard-wizard-only">

                    <p>
                        <label for="deployguard-package-name"><strong><?php esc_html_e('Package Name', 'deployguard'); ?></strong></label><br>
                        <input type="text" id="deployguard-package-name" class="regular-text" placeholder="my-site-content" style="margin-top:4px" />
                        <span id="deployguard-package-name-hint" class="description" style="display:none;margin-left:8px"><?php esc_html_e('Auto-generated from your selections — you can edit it.', 'deployguard'); ?></span>
                    </p>
                    <p>
                        <button id="deployguard-btn-scan" class="button button-primary deployguard-scan-btn">
                            <?php esc_html_e('Scan &rarr;', 'deployguard'); ?>
                        </button>
                    </p>
                </div>

                <!-- ── Ext filter (selective mode, default view only) ── -->
                <div id="deployguard-ext-filter">
                    <p class="deployguard-option-section"><?php esc_html_e('Exclude File Extensions', 'deployguard'); ?></p>
                    <p class="description" style="margin-bottom:10px">
                        <?php esc_html_e('Files with these extensions will be skipped. Pre-selected extensions are often large backup archives created by plugins.', 'deployguard'); ?>
                    </p>
                    <fieldset>
                        <?php foreach ($ext_options as $ext => $label) :
                            $checked = in_array($ext, $default_excluded, true) ? ' checked' : ''; ?>
                            <label style="display:inline-block;min-width:260px;margin:3px 0">
                                <input type="checkbox" class="deployguard-exclude-ext" value="<?php echo esc_attr($ext); ?>"<?php echo esc_attr($checked); ?> />
                                <?php echo esc_html($label); ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p style="margin-top:8px">
                        <label><?php esc_html_e('Additional extensions (comma-separated, e.g.', 'deployguard'); ?> <code>mp4, iso</code>):</label><br>
                        <input type="text" id="deployguard-custom-ext" class="regular-text" placeholder="mp4, iso, dmg" />
                    </p>
                </div>

                <!-- ── Wizard navigation bar ─────────────────────── -->
                <div class="deployguard-wizard-nav-bar" id="deployguard-wizard-nav-bar">
                    <div id="deployguard-step-dots" class="deployguard-step-dots"></div>
                    <div style="display:flex;gap:8px;align-items:center">
                        <button type="button" id="deployguard-wizard-prev" class="button" style="display:none">
                            &larr; <?php esc_html_e('Back', 'deployguard'); ?>
                        </button>
                        <button type="button" id="deployguard-wizard-next" class="button button-primary">
                            <?php esc_html_e('Next', 'deployguard'); ?> &rarr;
                        </button>
                        <button type="button" id="deployguard-wizard-scan" class="button button-primary" style="display:none">
                            <?php esc_html_e('Scan', 'deployguard'); ?> &rarr;
                        </button>
                    </div>
                </div>

            </div>
            <!-- /selective-opts -->

            <!-- ── Plugin backup options ──────────────────────────── -->
            <div id="deployguard-plugin-opts" style="display:none">
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Package Name', 'deployguard'); ?></th>
                        <td><input type="text" id="deployguard-package-name-plugin" class="regular-text" placeholder="plugin-backup" /></td>
                    </tr>
                </table>
                <div class="notice notice-info inline">
                    <p><?php esc_html_e('Click Scan to load your installed plugins. You can then select which ones to back up — including filtering to only those with available updates.', 'deployguard'); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-plugin" class="button button-primary deployguard-scan-btn">
                        <?php esc_html_e('Scan &rarr;', 'deployguard'); ?>
                    </button>
                </p>
            </div>

            <!-- ── Theme backup options ───────────────────────────── -->
            <div id="deployguard-theme-backup-opts" style="display:none">
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Package Name', 'deployguard'); ?></th>
                        <td><input type="text" id="deployguard-package-name-theme" class="regular-text" placeholder="theme-backup" /></td>
                    </tr>
                </table>


                <div class="notice notice-warning inline">
                    <p><?php esc_html_e('Only the selected theme directories are backed up. The database is not included — use Full Backup or Selective Deploy for that.', 'deployguard'); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-theme" class="button button-primary deployguard-scan-btn">
                        <?php esc_html_e('Scan &rarr;', 'deployguard'); ?>
                    </button>
                </p>
            </div>

            <!-- ── Full backup options ────────────────────────────── -->
            <div id="deployguard-full-opts" style="display:none">
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Package Name', 'deployguard'); ?></th>
                        <td><input type="text" id="deployguard-package-name-full" class="regular-text" placeholder="full-backup" /></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Database Only', 'deployguard'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" id="deployguard-database-only" />
                                <?php esc_html_e('Export the database only — no wp-content or WordPress core files. The options below do not apply and are hidden while this is checked.', 'deployguard'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr class="deployguard-full-file-row">
                        <th><?php esc_html_e('Include WordPress Core Files', 'deployguard'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" id="deployguard-include-core" />
                                <?php esc_html_e('Include WordPress core files (wp-admin/wp-includes — large; the latest WordPress is installed if not included). Other content at your WordPress root is always included regardless of this checkbox — exclude specific folders below.', 'deployguard'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr class="deployguard-full-file-row">
                        <th><?php esc_html_e('Exclude Folders', 'deployguard'); ?></th>
                        <td>
                            <p id="deployguard-folder-loading" class="description" style="display:none">
                                <?php esc_html_e('Scanning folders…', 'deployguard'); ?>
                            </p>
                            <div id="deployguard-folder-grid-content" style="display:none"></div>
                            <div id="deployguard-exclude-folders-list" style="margin-top:8px"></div>
                            <button type="button" id="deployguard-add-folder" class="button button-small" style="margin-top:4px">
                                <?php esc_html_e('+ Add custom path', 'deployguard'); ?>
                            </button>
                            <p class="description">
                                <?php esc_html_e('Check folders above to exclude them. Use "Add custom path" for deeper paths like', 'deployguard'); ?>
                                <code>uploads/client-files</code>.
                                <?php esc_html_e('Saved automatically.', 'deployguard'); ?>
                            </p>

                            <!-- WordPress-root-level folders live one level up from wp-content, so this
                                 is kept visually separate, below the wp-content picker and custom-path
                                 adder above. -->
                            <div id="deployguard-folder-grid-root" style="display:none;margin-top:14px"></div>
                        </td>
                    </tr>
                    <tr class="deployguard-full-file-row">
                        <th><?php esc_html_e('Exclude File Extensions', 'deployguard'); ?></th>
                        <td>
                            <fieldset>
                                <?php foreach ($ext_options as $ext => $label) :
                                    $checked = in_array($ext, $default_excluded, true) ? ' checked' : ''; ?>
                                    <label style="display:inline-block;min-width:260px;margin:3px 0">
                                        <input type="checkbox" class="deployguard-exclude-ext" value="<?php echo esc_attr($ext); ?>"<?php echo esc_attr($checked); ?> />
                                        <?php echo esc_html($label); ?>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p style="margin-top:8px">
                                <label><?php esc_html_e('Additional extensions (comma-separated):', 'deployguard'); ?></label><br>
                                <input type="text" id="deployguard-custom-ext-full" class="regular-text" placeholder="mp4, iso, dmg" />
                            </p>
                        </td>
                    </tr>
                </table>

                <div class="notice notice-warning inline" id="deployguard-full-warning-files">
                    <p><?php esc_html_e('Full backup includes ALL database tables (including users, orders, and memberships) and all wp-content files. Do not use this for routine content deploys.', 'deployguard'); ?></p>
                </div>
                <div class="notice notice-warning inline" id="deployguard-full-warning-db-only" style="display:none">
                    <p><?php esc_html_e('Full backup (Database Only) includes ALL database tables, including users, orders, and memberships. No files are included. Do not use this for routine content deploys.', 'deployguard'); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-full" class="button button-primary deployguard-scan-btn">
                        <?php esc_html_e('Scan &rarr;', 'deployguard'); ?>
                    </button>
                </p>
            </div>

        </div>
        <!-- /config-panel -->

        <!-- ── Results panel ────────────────────────────────────────── -->
        <div class="deployguard-results-panel" id="deployguard-results-panel" style="display:none">
            <p class="deployguard-panel-title"><?php esc_html_e('What will be exported', 'deployguard'); ?></p>
            <div id="deployguard-scan-results"></div>
            <div class="deployguard-results-actions">
                <button id="deployguard-btn-back-results" class="button">
                    &larr; <?php esc_html_e('Back to Options', 'deployguard'); ?>
                </button>
                <button id="deployguard-btn-build" class="button button-primary">
                    <?php esc_html_e('Build Package &rarr;', 'deployguard'); ?>
                </button>
            </div>
        </div>

        <!-- ── Progress panel ───────────────────────────────────────── -->
        <div class="deployguard-progress-panel" id="deployguard-progress-panel" style="display:none">
            <p class="deployguard-panel-title"><?php esc_html_e('Building package…', 'deployguard'); ?></p>
            <div class="deployguard-progress-wrap">
                <progress id="deployguard-progress" value="0" max="100" style="width:100%;height:24px"></progress>
                <p id="deployguard-progress-label">0%</p>
            </div>
            <div id="deployguard-build-log" class="deployguard-log"></div>
            <div id="deployguard-download-wrap" style="display:none">
                <h3><?php esc_html_e('Package Ready!', 'deployguard'); ?></h3>
                <a id="deployguard-download-link" class="button button-primary" href="#" download>
                    <?php esc_html_e('Download Package', 'deployguard'); ?>
                </a>
                <a id="deployguard-installer-link" class="button" href="#" style="display:none;margin-left:8px">
                    <?php esc_html_e('Download Installer', 'deployguard'); ?>
                </a>
            </div>
        </div>

    </div>
    <!-- /export-layout -->

    <div id="deployguard-error-banner" class="notice notice-error" style="display:none">
        <p id="deployguard-error-message"></p>
    </div>

</div>
