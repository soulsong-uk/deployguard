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
 *
 * User-facing strings in this file are sourced from \DeployGuard\Strings —
 * see that class for the single editable list of PHP-rendered copy.
 */
defined('ABSPATH') || exit;

use DeployGuard\Strings;

$deployguard_is_pro = \DeployGuard\Licensing\Tier::isPro();
// Dev-only visual aid (see DevPreview's own docblock) — '' for every real
// user; only ever renders anything for the plugin's own developer, so this
// is safe to echo unescaped everywhere below (it already escapes itself).
$deployguard_pro_badge = \DeployGuard\Licensing\DevPreview::badge();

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
$deployguard_verbose_checked = !empty(((array) get_option('deployguard_export', []))['verbose']);

// Short one-line description + a "?" tooltip carrying the fuller explanation —
// used everywhere a settings group's description is shown (Step 4, Step 5, and
// the Tracking Deploy panel) so the wizard doesn't read as a wall of paragraphs.
// Pure CSS hover/focus reveal (see admin.css's .deployguard-tooltip-* rules).
$deployguard_tooltip = function (string $full): string {
    return '<span class="deployguard-tooltip-wrap">'
        . '<span class="dashicons dashicons-editor-help deployguard-tooltip-icon" tabindex="0" aria-label="' . esc_attr(Strings::get('more_info')) . '"></span>'
        . '<span class="deployguard-tooltip-text">' . esc_html($full) . '</span>'
        . '</span>';
};
?>

<div class="wrap deployguard-wrap" id="deployguard-app">

    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <h1><?php echo esc_html(Strings::get('export_heading')); ?></h1>
        <button id="deployguard-btn-toggle-wizard" class="button">
            <?php echo esc_html(Strings::get('export_step_wizard_toggle')); ?>
        </button>
    </div>

    <div class="deployguard-export-layout">

        <!-- ── Mode selector card ───────────────────────────────────── -->
        <div class="deployguard-card">
            <div class="deployguard-mode-toggle">
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-selective" value="selective"<?php echo $deployguard_is_pro ? '' : ' checked'; ?> />
                    <strong><?php echo esc_html(Strings::get('mode_selective_label')); ?></strong>
                    &mdash; <?php echo esc_html(Strings::get('mode_selective_desc')); ?>
                </label><br>

                <p class="description" style="margin:10px 0 4px"><strong><?php echo esc_html(Strings::get('restorable_via_installer')); ?></strong></p>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-full" value="full_backup" />
                    <strong><?php echo esc_html(Strings::get('mode_full_label')); ?></strong>
                    &mdash; <?php echo esc_html(Strings::get('mode_full_desc')); ?>
                </label><br>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-plugin" value="plugin_backup" />
                    <strong><?php echo esc_html(Strings::get('mode_plugin_label')); ?></strong>
                    &mdash; <?php echo esc_html(Strings::get('mode_plugin_desc')); ?>
                </label><br>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-theme" value="theme_backup" />
                    <strong><?php echo esc_html(Strings::get('mode_theme_label')); ?></strong>
                    &mdash; <?php echo esc_html(Strings::get('mode_theme_desc')); ?>
                </label><br>
                <label>
                    <input type="radio" name="deployguard_mode" id="deployguard-mode-media" value="media_backup" />
                    <strong><?php echo esc_html(Strings::get('mode_media_label')); ?></strong>
                    &mdash; <?php echo esc_html(Strings::get('mode_media_desc')); ?>
                </label>
            </div>
        </div>

        <!-- ── Config panel ─────────────────────────────────────────── -->
        <div class="deployguard-config-panel" style="margin-top:20px">

            <!-- Updated by syncModePanels() in export-wizard.js to name whichever
                 mode is currently selected above, so it's always clear which
                 panel is being looked at — text is copied straight from the
                 matching radio's own <strong> label, not a separate string. -->
            <h2 id="deployguard-mode-heading"></h2>

            <!-- ══════════════════════════════════════════════════════
                 SELECTIVE OPTIONS — split into wizard step sections
                 In default mode all sections are visible (scrollable form).
                 In wizard mode only the active section is shown.
            ═══════════════════════════════════════════════════════════ -->


            <div id="deployguard-selective-opts">

                <!-- Populated by export-wizard.js's renderChangesBanner() from
                     window.deployguard.deploy_changes (DeployTracker) — what's
                     changed since this content/settings was last exported, with
                     a one-click "Select these" auto-fill. Stays visible across
                     every step, not just Step 1. -->
                <div id="deployguard-changes-banner"></div>

                <!-- ── Step 1: Post Types ─────────────────────────── -->
                <div class="deployguard-step-section deployguard-section" data-step="1">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php echo esc_html(Strings::get('step1_label')); ?></p>
                        <h3 class="deployguard-step-question"><?php echo esc_html(Strings::get('step1_question')); ?></h3>
                        <p class="description"><?php echo esc_html(Strings::get('step1_desc')); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('post_types_heading')); ?></p>
                    <p class="description" style="margin-bottom:10px"><?php echo esc_html(Strings::get('post_types_desc')); ?></p>

                    <?php foreach ($public_types as $type) : ?>
                        <label>
                            <input type="checkbox" class="deployguard-post-type" value="<?php echo esc_attr($type->name); ?>" />
                            <?php echo esc_html($type->label); ?>
                        </label>
                        <?php if ($type->name === 'page') : ?>
                        <?php endif; ?>
                        <br>
                        <?php if ($type->name === 'page') : ?>
                        <?php endif; ?>
                    <?php endforeach;
                    if (!empty($builder_types)) : ?>
                        <p class="description" style="margin:10px 0 4px"><?php echo esc_html(Strings::get('builder_types_heading')); ?></p>
                        <?php foreach ($builder_types as $type) : ?>
                        <label>
                            <input type="checkbox" class="deployguard-post-type" value="<?php echo esc_attr($type->name); ?>" />
                            <?php echo esc_html($type->label); ?>
                        </label><br>
                    <?php endforeach; endif; ?>

                    <div style="margin-top:20px">
                        <p class="deployguard-option-section"><?php echo esc_html(Strings::get('media_heading')); ?></p>
                        <label>
                            <input type="checkbox" id="deployguard-include-media" />
                            <?php echo esc_html(Strings::get('media_for_post_types_label')); ?>
                        </label>
                        <p class="description" style="margin:2px 0 0 24px"><?php echo esc_html(Strings::get('media_for_post_types_desc')); ?></p>
                    </div>

                    <p class="deployguard-notice deployguard-notice-info" id="deployguard-selective-notice" style="margin-top:12px">
                        <?php echo esc_html(Strings::get('selective_notice')); ?>
                    </p>
                </div>

                <!-- ── Step 2: Navigation ─────────────────────────── -->
                <div class="deployguard-step-section deployguard-section" data-step="2">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php echo esc_html(Strings::get('step2_label')); ?></p>
                        <h3 class="deployguard-step-question"><?php echo esc_html(Strings::get('step2_question')); ?></h3>
                        <p class="description"><?php echo esc_html(Strings::get('step2_desc')); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('navigation_heading')); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-menus" />
                        <?php echo esc_html(Strings::get('navigation_menus_label')); ?>
                    </label>
                    <p class="description" style="margin:4px 0 0 24px"><?php echo esc_html(Strings::get('navigation_menus_desc')); ?></p>
                    <!-- Proactive "your menu(s) link to pages not currently selected" prompt —
                         populated by checkMenuPageCoverage() in export-wizard.js, live as the
                         user checks Navigation Menus / changes their page selection. Empty/
                         hidden whenever nothing needs flagging. -->
                    <div id="deployguard-menu-pages-warning" style="margin:8px 0 0 24px"></div>
                </div>

                <!-- ── Step 3: Theme & Plugin Files ──────────────── -->
                <div class="deployguard-step-section deployguard-section" data-step="3">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php echo esc_html(Strings::get('step3_label')); ?></p>
                        <h3 class="deployguard-step-question"><?php echo esc_html(Strings::get('step3_question')); ?></h3>
                        <p class="description"><?php echo esc_html(Strings::get('step3_desc')); ?></p>
                    </div>

                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('files_theme_plugin_heading')); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-themes" />
                        <strong><?php echo esc_html(Strings::get('theme_files_label')); ?></strong>
                    </label>
                    <p class="description" style="margin:2px 0 8px 24px"><?php echo esc_html(Strings::get('theme_files_desc')); ?></p>


                    <label>
                        <input type="checkbox" class="deployguard-option-group" value="theme_settings" />
                        <strong><?php echo esc_html(Strings::get('theme_settings_label')); ?></strong>
                        <span class="description deployguard-group-count" data-group="theme_settings"></span>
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
                    $deployguard_theme_settings_desc = $option_groups['theme_settings']['description'];
                    $deployguard_theme_settings_desc = str_replace(
                        " Divi's own settings (theme options, Customiser, Custom CSS) aren't included here — tick the separate Divi group for those.",
                        '',
                        $deployguard_theme_settings_desc
                    );
                    ?>
                    <p class="description" style="margin:2px 0 8px 24px">
                        <?php echo esc_html($option_groups['theme_settings']['short_description']); ?>
                        <?php echo $deployguard_tooltip($deployguard_theme_settings_desc); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $deployguard_tooltip() (defined above) already runs its input through esc_html()/esc_attr() internally before returning ?>
                    </p>

                    <label>
                        <input type="checkbox" id="deployguard-include-plugins" />
                        <strong><?php echo esc_html(Strings::get('plugin_files_label')); ?></strong>
                    </label>
                    <p class="description" style="margin:2px 0 8px 24px"><?php echo esc_html(Strings::get('plugin_files_desc')); ?></p>


                    <div id="deployguard-selective-plugin-repo-wrap" style="display:none;margin:0 0 16px 24px">
                        <label>
                            <input type="checkbox" id="deployguard-selective-include-plugin-files"<?php echo $deployguard_is_pro ? '' : ' checked disabled'; ?> />
                            <?php echo esc_html(Strings::get('include_plugin_files_label')); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?>
                        </label>
                        <p class="description" style="margin:2px 0 0 24px"><?php echo esc_html(Strings::get('selective_include_plugin_files_desc')); ?></p>
                        <?php if (!$deployguard_is_pro) : ?>
                        <p class="description" style="margin:2px 0 0 24px">
                            <?php echo esc_html(Strings::get('include_plugin_files_pro_notice')); ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
                        </p>
                        <?php endif; ?>
                    </div>

                    <label>
                        <input type="checkbox" class="deployguard-option-group" value="plugin_settings" />
                        <strong><?php echo esc_html(Strings::get('plugin_settings_label')); ?></strong>
                        <span class="description deployguard-group-count" data-group="plugin_settings"></span>
                    </label>
                    <p class="description" style="margin:2px 0 8px 24px">
                        <?php echo esc_html($option_groups['plugin_settings']['short_description']); ?>
                        <?php echo $deployguard_tooltip($option_groups['plugin_settings']['description']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see the first $deployguard_tooltip() call above ?>
                    </p>
                </div>


                <!-- ── Step 5 / Review ────────────────────────────── -->
                <div class="deployguard-step-section deployguard-section" data-step="review">
                    <div class="deployguard-step-intro">
                        <p class="deployguard-step-label"><?php echo esc_html(Strings::get('step5_label')); ?></p>
                        <h3 class="deployguard-step-question"><?php echo esc_html(Strings::get('step5_question')); ?></h3>
                        <p class="description"><?php echo esc_html(Strings::get('step5_desc')); ?></p>
                    </div>

                    <!-- Summary rendered by JS in wizard mode -->
                    <div id="deployguard-wizard-summary" class="deployguard-wizard-only"></div>

                    <hr class="deployguard-wizard-only">

                    <p>
                        <label for="deployguard-package-name"><strong><?php echo esc_html(Strings::get('package_name_label')); ?></strong></label><br>
                        <input type="text" id="deployguard-package-name" class="regular-text" placeholder="my-site-content" style="margin-top:4px" autocomplete="off" />
                        <span id="deployguard-package-name-hint" class="description" style="display:none;margin-left:8px"><?php echo esc_html(Strings::get('package_name_hint')); ?></span>
                    </p>
                    <p>
                        <button id="deployguard-btn-scan" class="button button-primary deployguard-scan-btn">
                            <?php echo esc_html(Strings::get('scan_button')); ?>
                        </button>
                    </p>
                </div>

                <!-- ── Ext filter (selective mode, default view only) ── -->
                <div id="deployguard-ext-filter">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('exclude_file_extensions')); ?></p>
                    <p class="description" style="margin-bottom:10px">
                        <?php echo esc_html(Strings::get('ext_filter_desc')); ?>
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
                        <label><?php echo esc_html(Strings::get('additional_ext_label')); ?> <code>mp4, iso</code>):</label><br>
                        <input type="text" id="deployguard-custom-ext" class="regular-text" placeholder="mp4, iso, dmg" />
                    </p>
                </div>

                <!-- ── Wizard navigation bar ─────────────────────── -->
                <div class="deployguard-wizard-nav-bar" id="deployguard-wizard-nav-bar">
                    <div id="deployguard-step-dots" class="deployguard-step-dots"></div>
                    <div style="display:flex;gap:8px;align-items:center">
                        <button type="button" id="deployguard-wizard-prev" class="button" style="display:none">
                            &larr; <?php echo esc_html(Strings::get('wizard_back')); ?>
                        </button>
                        <button type="button" id="deployguard-wizard-next" class="button button-primary">
                            <?php echo esc_html(Strings::get('wizard_next')); ?> &rarr;
                        </button>
                        <button type="button" id="deployguard-wizard-scan" class="button button-primary" style="display:none">
                            <?php echo esc_html(Strings::get('scan_button_plain')); ?> &rarr;
                        </button>
                    </div>
                </div>

            </div>
            <!-- /selective-opts -->

            <!-- ── Plugin backup options ──────────────────────────── -->
            <div id="deployguard-plugin-opts" style="display:none">


                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('include_plugin_files_label')); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-plugin-backup-include-files"<?php echo $deployguard_is_pro ? '' : ' checked disabled'; ?> />
                        <?php echo esc_html(Strings::get('plugin_backup_include_files_desc')); ?>
                    </label>
                    <?php if (!$deployguard_is_pro) : ?>
                    <p class="description" style="margin:4px 0 0 24px">
                        <?php echo esc_html(Strings::get('include_plugin_files_pro_notice')); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
                    </p>
                    <?php endif; ?>

                    <div id="deployguard-plugin-backup-version-wrap">
                        <p class="deployguard-option-section" style="margin-top:20px"><?php echo esc_html(Strings::get('plugin_backup_version_mode_label')); ?></p>
                        <label style="display:block">
                            <input type="radio" name="deployguard_plugin_backup_version_mode" id="deployguard-plugin-backup-version-installed" value="installed" checked<?php echo $deployguard_is_pro ? '' : ' disabled'; ?> />
                            <?php echo esc_html(Strings::get('plugin_backup_version_installed_desc')); ?>
                        </label>
                        <label style="display:block">
                            <input type="radio" name="deployguard_plugin_backup_version_mode" id="deployguard-plugin-backup-version-latest" value="latest"<?php echo $deployguard_is_pro ? '' : ' disabled'; ?> />
                            <?php echo esc_html(Strings::get('plugin_backup_version_latest_desc')); ?>
                        </label>
                    </div>
                </div>

                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('package_name_label')); ?></p>
                    <input type="text" id="deployguard-package-name-plugin" class="regular-text" placeholder="plugin-backup" autocomplete="off" />
                </div>

                <div class="notice notice-warning inline">
                    <p><?php echo esc_html(Strings::get('plugin_backup_warning')); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-plugin" class="button button-primary deployguard-scan-btn">
                        <?php echo esc_html(Strings::get('scan_button')); ?>
                    </button>
                </p>
            </div>

            <!-- ── Theme backup options ───────────────────────────── -->
            <div id="deployguard-theme-backup-opts" style="display:none">


                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('package_name_label')); ?></p>
                    <input type="text" id="deployguard-package-name-theme" class="regular-text" placeholder="theme-backup" autocomplete="off" />
                </div>

                <div class="notice notice-warning inline">
                    <p><?php echo esc_html(Strings::get('theme_backup_warning')); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-theme" class="button button-primary deployguard-scan-btn">
                        <?php echo esc_html(Strings::get('scan_button')); ?>
                    </button>
                </p>
            </div>

            <!-- ── Media Files backup options ─────────────────────── -->
            <div id="deployguard-media-opts" style="display:none">

                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('include_image_sizes_label')); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-media-backup-include-image-sizes"<?php echo $deployguard_is_pro ? '' : ' checked disabled'; ?> />
                        <?php echo esc_html(Strings::get('include_image_sizes_desc')); ?>
                    </label>
                    <?php if (!$deployguard_is_pro) : ?>
                    <p class="description" style="margin:4px 0 0 24px">
                        <?php echo esc_html(Strings::get('include_image_sizes_pro_notice')); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
                    </p>
                    <?php endif; ?>
                </div>

                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('package_name_label')); ?></p>
                    <input type="text" id="deployguard-package-name-media" class="regular-text" placeholder="media-backup" autocomplete="off" />
                </div>

                <div class="notice notice-warning inline">
                    <p><?php echo esc_html(Strings::get('media_backup_warning')); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-media" class="button button-primary deployguard-scan-btn">
                        <?php echo esc_html(Strings::get('scan_button')); ?>
                    </button>
                </p>
            </div>

            <!-- ── Full backup options ────────────────────────────── -->
            <div id="deployguard-full-opts" style="display:none">

                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('database_only_label')); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-database-only" />
                        <?php echo esc_html(Strings::get('database_only_desc')); ?>
                    </label>
                </div>

                <div class="deployguard-section deployguard-full-file-row">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('include_core_label')); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-core" />
                        <?php echo esc_html(Strings::get('include_core_desc')); ?>
                    </label>
                </div>

                <div class="deployguard-section deployguard-full-file-row">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('include_plugin_files_label')); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-plugin-files"<?php echo $deployguard_is_pro ? '' : ' checked disabled'; ?> />
                        <?php echo esc_html(Strings::get('include_plugin_files_desc')); ?>
                    </label>
                    <?php if (!$deployguard_is_pro) : ?>
                    <p class="description" style="margin:4px 0 0 24px">
                        <?php echo esc_html(Strings::get('include_plugin_files_pro_notice')); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
                    </p>
                    <?php endif; ?>
                </div>

                <div class="deployguard-section deployguard-full-file-row">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('include_image_sizes_label')); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition above ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-include-image-sizes"<?php echo $deployguard_is_pro ? '' : ' checked disabled'; ?> />
                        <?php echo esc_html(Strings::get('include_image_sizes_desc')); ?>
                    </label>
                    <?php if (!$deployguard_is_pro) : ?>
                    <p class="description" style="margin:4px 0 0 24px">
                        <?php echo esc_html(Strings::get('include_image_sizes_pro_notice')); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php echo esc_html(Strings::get('upgrade_to_pro')); ?></a>
                    </p>
                    <?php endif; ?>
                </div>

                <div class="deployguard-section deployguard-full-file-row">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('exclude_folders_label')); ?></p>
                    <p id="deployguard-folder-loading" class="description" style="display:none">
                        <?php echo esc_html(Strings::get('scanning_folders')); ?>
                    </p>
                    <div id="deployguard-folder-grid-content" style="display:none"></div>
                    <div id="deployguard-exclude-folders-list" style="margin-top:8px"></div>
                    <button type="button" id="deployguard-add-folder" class="button button-small" style="margin-top:4px">
                        <?php echo esc_html(Strings::get('add_custom_path')); ?>
                    </button>
                    <p class="description">
                        <?php echo esc_html(Strings::get('exclude_folders_desc')); ?>
                        <code>uploads/client-files</code>.
                        <?php echo esc_html(Strings::get('saved_automatically')); ?>
                    </p>

                    <!-- WordPress-root-level folders live one level up from wp-content, so this
                         is kept visually separate, below the wp-content picker and custom-path
                         adder above. -->
                    <div id="deployguard-folder-grid-root" style="display:none;margin-top:14px"></div>
                </div>

                <div class="deployguard-section deployguard-full-file-row">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('exclude_file_extensions')); ?></p>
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
                        <label><?php echo esc_html(Strings::get('additional_ext_label_full')); ?></label><br>
                        <input type="text" id="deployguard-custom-ext-full" class="regular-text" placeholder="mp4, iso, dmg" />
                    </p>
                </div>

                <div class="deployguard-section deployguard-full-file-row">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('chunked_build_label')); ?></p>
                    <label>
                        <input type="checkbox" id="deployguard-chunked-build" />
                        <?php echo esc_html(Strings::get('chunked_build_desc')); ?>
                    </label>
                </div>

                <!-- Package Name deliberately last — it's the one field that
                     always applies regardless of Database Only, so it reads
                     naturally as "the final step" once everything else about
                     what's included has been decided above. -->
                <div class="deployguard-section">
                    <p class="deployguard-option-section"><?php echo esc_html(Strings::get('package_name_label')); ?></p>
                    <input type="text" id="deployguard-package-name-full" class="regular-text" placeholder="full-backup" autocomplete="off" />
                </div>

                <div class="notice notice-warning inline" id="deployguard-full-warning-files">
                    <p><?php echo esc_html(Strings::get('full_warning_files')); ?></p>
                </div>
                <div class="notice notice-warning inline" id="deployguard-full-warning-db-only" style="display:none">
                    <p><?php echo esc_html(Strings::get('full_warning_db_only')); ?></p>
                </div>
                <p>
                    <button id="deployguard-btn-scan-full" class="button button-primary deployguard-scan-btn">
                        <?php echo esc_html(Strings::get('scan_button')); ?>
                    </button>
                </p>
            </div>

        </div>
        <!-- /config-panel -->

        <!-- ── Results panel ────────────────────────────────────────── -->
        <div class="deployguard-results-panel" id="deployguard-results-panel" style="display:none">
            <p class="deployguard-panel-title"><?php echo esc_html(Strings::get('results_panel_title')); ?></p>
            <div id="deployguard-scan-results"></div>
            <div class="deployguard-results-actions">
                <button id="deployguard-btn-back-results" class="button">
                    &larr; <?php echo esc_html(Strings::get('back_to_options')); ?>
                </button>
                <button id="deployguard-btn-build" class="button button-primary">
                    <?php echo esc_html(Strings::get('build_package_button')); ?>
                </button>
            </div>
        </div>

        <!-- ── Progress panel ───────────────────────────────────────── -->
        <div class="deployguard-progress-panel" id="deployguard-progress-panel" style="display:none">
            <p class="deployguard-panel-title"><?php echo esc_html(Strings::get('building_package_title')); ?></p>
            <div class="deployguard-progress-wrap">
                <progress id="deployguard-progress" value="0" max="100" style="width:100%;height:24px"></progress>
                <p id="deployguard-progress-label">0%</p>
            </div>
            <p id="deployguard-verbose-toggle-wrap" style="margin:6px 0">
                <label>
                    <input type="checkbox" id="deployguard-verbose-toggle" <?php checked($deployguard_verbose_checked); ?> />
                    <?php echo esc_html(Strings::get('show_detailed_log')); ?>
                </label>
            </p>
            <div id="deployguard-build-log" class="deployguard-log"></div>
            <div id="deployguard-download-wrap" style="display:none">
                <h3><?php echo esc_html(Strings::get('package_ready_heading')); ?></h3>
                <a id="deployguard-download-link" class="button button-primary" href="#" download>
                    <?php echo esc_html(Strings::get('download_package_button')); ?>
                </a>
                <a id="deployguard-installer-link" class="button" href="#" style="display:none;margin-left:8px">
                    <?php echo esc_html(Strings::get('download_installer_button')); ?>
                </a>
                <button type="button" id="deployguard-btn-start-another" class="button" style="margin-left:8px">
                    <?php echo esc_html(Strings::get('start_another_export_button')); ?>
                </button>
            </div>
        </div>

    </div>
    <!-- /export-layout -->

    <div id="deployguard-error-banner" class="notice notice-error" style="display:none">
        <p id="deployguard-error-message"></p>
        <ul id="deployguard-error-suggestions" style="margin:0 0 12px 20px;display:none"></ul>
    </div>

</div>
