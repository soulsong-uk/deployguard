<?php

namespace DeployGuard;

defined('ABSPATH') || exit;

/**
 * Single editable source for user-facing PHP-rendered strings — one place to
 * find and change wizard/template copy instead of hunting across template
 * files. Strings::get() still routes every lookup through __() internally,
 * so WordPress's own translation tooling (.pot/.po/.mo) is unaffected; this
 * is additive, not a replacement for WordPress i18n.
 *
 * Converted so far: templates/export/wizard.php only (see the centralize-
 * strings plan) — other templates still call __()/_e() directly and will be
 * converted in separate follow-up passes.
 */
class Strings
{
    private const ALL = [
        // Header
        'export_heading' => 'DeployGuard — Export',
        'export_step_wizard_toggle' => 'Step-by-step wizard',

        // Mode toggle
        'mode_tracking_label' => 'Tracking Deploy',
        'mode_tracking_desc' => 'Deploy exactly what\'s changed since your last export, auto-detected.',
        'pro_feature_suffix' => '(Pro feature)',
        'mode_selective_label' => 'Selective Deploy',
        'mode_selective_desc' => 'Export specific content only. Users, orders and transients are left untouched.',
        'restorable_via_installer' => 'Restorable via the standalone installer or plugin import:',
        'mode_full_label' => 'Full Backup',
        'mode_full_desc' => 'Export all database tables and wp-content files. Use as a safety net before a selective deploy.',
        'mode_plugin_label' => 'Plugin Backup',
        'mode_plugin_desc' => 'Back up specific Plugins before updating them.',
        'mode_theme_label' => 'Theme Backup',
        'mode_theme_desc' => 'Back up specific Themes before updating them.',
        'mode_media_label' => 'Media Files',
        'mode_media_desc' => 'Back up your whole uploads folder — images, PDFs, and documents — on its own.',

        // Shared/common
        'package_name_label' => 'Package Name',
        'scan_button' => 'Scan &rarr;',
        'scan_button_plain' => 'Scan',
        'select_all' => 'Select all',
        'select_none' => 'Select none',
        'upgrade_to_pro' => 'Upgrade to Pro',
        'th_modified' => 'Modified',
        'th_theme' => 'Theme',
        'th_plugin' => 'Plugin',
        'th_version' => 'Version',
        'theme_active_suffix' => 'active',
        'more_info' => 'More info',
        'exclude_file_extensions' => 'Exclude File Extensions',

        // Step 1 — Content
        'step1_label' => 'Step 1 of 5 — Content',
        'step1_question' => 'What content would you like to export?',
        'step1_desc' => 'Select the types of content you want to move to your target site. Only published, draft, private and scheduled items are included — user accounts, orders and transients are never exported.',
        'post_types_heading' => 'Post Types',
        'post_types_desc' => 'Choose which content types to export.',
        // Generalized from the Pages-only picker this replaced (see
        // partial-item-picker.php) — same wording, no longer pages-specific.
        // The item ROWS themselves (titles, "No items found", etc.) are now
        // rendered client-side (assets/js/strings.js) since the list loads
        // lazily via AJAX rather than being PHP-rendered — only this shell's
        // own static labels stay here.
        'select_specific_items' => 'Select specific items…',
        'items_pro_notice' => 'Selecting individual items instead of exporting all of them is a DeployGuard Pro feature.',
        'item_list_view_aria' => 'Item list view',
        'tab_recent' => 'Recent',
        'tab_all_items' => 'All',
        'filter_by_title_placeholder' => 'Filter by title…',
        'builder_types_heading' => 'Page builder &amp; system content (not publicly visible on the front end):',
        'selective_notice' => 'Users, orders, memberships, and transients are never exported in selective mode.',
        // Moved here from its own wizard step — media only ever matters in
        // relation to the post types you're exporting (featured images,
        // embedded photos), so there's nothing to configure until you've
        // picked some. A whole-library export is now the dedicated Media
        // Files export type instead (see its own strings below), not an
        // option here.
        'media_heading' => 'Media',
        'media_for_post_types_label' => 'Files used by post types',
        'media_for_post_types_desc' => 'Includes images, PDFs and other files attached to or embedded in the post types you\'re exporting above, plus their database records. Enable this if your content uses featured images or embedded photos that don\'t yet exist on the target site.',

        // Step 2 — Navigation
        'step2_label' => 'Step 2 of 5 — Navigation',
        'step2_question' => 'Do you want to include navigation menus?',
        'step2_desc' => 'Navigation menus control your site\'s header, footer and sidebar links. Enable this if you\'ve added, removed or re-arranged any menus since the last deploy. This covers classic WordPress menus, block-based navigation, and menu location assignments.',
        'navigation_heading' => 'Navigation',
        'navigation_menus_label' => 'Navigation Menus',
        'navigation_menus_desc' => 'Includes classic menus, block-based navigation and menu location assignments.',

        // Step 3 — Theme & Plugin Files
        'step3_label' => 'Step 3 of 5 — Theme & Plugin Files',
        'step3_question' => 'Do you want to include theme or plugin files?',
        'step3_desc' => 'The file checkboxes below are only needed if you have directly edited theme or plugin PHP, CSS or template files on this server. Changes made through the WordPress Customiser or plugin settings screens are saved as database settings instead — use the Settings checkboxes alongside each one, independently of whether you also export files.',
        'files_theme_plugin_heading' => 'Files — Theme &amp; Plugins',
        'theme_files_label' => 'Theme Files',
        'theme_files_desc' => 'PHP, CSS and template files for whichever installed themes you select below. Only needed if you\'ve edited theme files directly — not just the Customiser.',
        'themes_pro_notice' => 'Including individual themes\' files instead of all of them is a DeployGuard Pro feature.',
        'plugin_files_label' => 'Plugin Files',
        'plugin_files_desc' => 'PHP and other files for whichever installed plugins you select below. Only needed if you\'ve manually modified plugin files on this server.',
        'plugin_files_pro_notice' => 'Including individual plugins\' files instead of all of them is a DeployGuard Pro feature.',
        // Same feature/wording as Tracking Deploy's own client-rendered
        // trackingIncludePluginFilesDesc (assets/js/strings.js) — kept as a
        // separate constant since that panel is client-rendered rather than
        // via Strings::get(), not a different behavior. Deliberately says
        // "import" not "install" (unlike Full/Plugin Backup's own wording) —
        // a Selective/Tracking Deploy package is only ever restorable via the
        // live in-admin Import Wizard, never the standalone installer (see
        // Manifest.php's supported-modes list). Also deliberately omits
        // Full/Plugin Backup's "with a warning shown here" clause: Selective
        // Deploy's own scan() never computes a plugin-repo-availability
        // preview the way full_backup/plugin_backup's do, so no such warning
        // can actually appear on this screen — the version sentence stays
        // (this is the one thing this mode's own panel never states
        // elsewhere, unlike Plugin Backup which has a whole separate
        // "Version to Fetch" section).
        'selective_include_plugin_files_desc' => 'Include plugin files (can be large). Plugins confirmed available on WordPress.org are re-downloaded during import if not included. Always fetches the exact version currently installed on this site. Custom, commercial, or unarchived plugins are always included as real files regardless of this checkbox. On a slow server or NAS, ticking this is faster and more reliable: it skips the WordPress.org lookup, which can time out.',
        'theme_settings_label' => 'Theme Settings',
        'plugin_settings_label' => 'Plugin Settings',

        // Step 4 — Settings
        'step4_label' => 'Step 4 of 5 — Settings',
        'step4_question' => 'Which site settings would you like to include?',
        'step4_desc' => 'WordPress stores configuration as database options. Tick any settings groups you have changed on this source site — for example, if you\'ve updated your site name, changed your comment settings, or added widgets. Theme and plugin settings now live alongside Theme Files and Plugin Files in the previous step. Only options that already exist in your database will be exported.',
        'options_settings_heading' => 'Options &amp; Settings',
        'options_settings_desc' => 'Tick any settings groups you\'ve changed on this site. Only options that already exist in your database will be exported.',
        'settings_pro_notice' => 'Including WordPress Settings, Widgets, and Divi options is a DeployGuard Pro feature.',

        // Step 5 — Review
        'step5_label' => 'Step 5 of 5 — Review',
        'step5_question' => 'Here\'s your export — ready to scan?',
        'step5_desc' => 'Check the summary of your selections below. Give your package a name, then click Scan to verify exactly what will be included before the archive is built.',
        'package_name_hint' => 'Auto-generated from your selections — you can edit it.',

        // Ext filter
        'ext_filter_desc' => 'Files with these extensions will be skipped. Pre-selected extensions are often large backup archives created by plugins.',
        'additional_ext_label' => 'Additional extensions (comma-separated, e.g.',
        'additional_ext_label_full' => 'Additional extensions (comma-separated):',

        // Wizard nav
        'wizard_back' => 'Back',
        'wizard_next' => 'Next',

        // Plugin backup panel
        'plugin_backup_pro_notice' => 'Selecting individual plugins to back up is a DeployGuard Pro feature.',
        'plugin_backup_warning' => 'Only the selected plugin directories are backed up. The database is not included — use Full Backup or Selective Deploy for that.',
        // Same field, same wording pattern as include_plugin_files_desc below
        // (Full Backup) — trimmed of the "themes/must-use plugins" sentence
        // since Plugin Backup mode never touches those at all.
        'plugin_backup_include_files_desc' => 'Include plugin files (can be large). Plugins confirmed available on WordPress.org are re-downloaded during install if not included, with a warning shown here if any plugin\'s exact version is no longer archived there. Custom, commercial, or unarchived plugins are always included as real files regardless of this checkbox. On a slow server or NAS, ticking this is faster and more reliable: it skips the WordPress.org lookup, which can time out.',
        'plugin_backup_version_mode_label' => 'Version To Fetch',
        'plugin_backup_version_installed_desc' => 'Currently installed version (recommended) — restoring this package reinstalls exactly what was running when it was backed up.',
        'plugin_backup_version_latest_desc' => 'Latest available version — always fetches whatever WordPress.org currently serves as newest, regardless of what\'s installed here. This is useful for making a default plugin install for a WordPress site.',

        // Theme backup panel
        'theme_backup_pro_notice' => 'Selecting individual themes to back up is a DeployGuard Pro feature.',
        'theme_backup_warning' => 'Only the selected theme directories are backed up. The database is not included — use Full Backup or Selective Deploy for that.',

        // Media Files backup panel
        'media_backup_warning' => 'Only your uploads folder is backed up. The database is not included — use Full Backup or Selective Deploy for that.',

        // Full backup panel
        'database_only_label' => 'Database Only',
        'database_only_desc' => 'Export the database only — no wp-content or WordPress core files. The options below do not apply and are hidden while this is checked.',
        'pause_site_label' => 'Pause the Site While the Database Is Read',
        'pause_site_desc' => 'On a busy live site, changes made during an export may be only partly included. Export at a quiet time, or tick this to take the site offline while the database is read.',
        'include_core_label' => 'Include WordPress Core Files',
        'include_core_desc' => 'Include WordPress core files (wp-admin/wp-includes — large; the latest WordPress is installed if not included). Other content at your WordPress root is always included regardless of this checkbox — exclude specific folders below.',
        'include_plugin_files_label' => 'Include Plugin Files',
        // Ends on its own sentence (themes/mu-plugins), not the generic
        // "Custom, commercial, or unarchived plugins…" ending plugin_backup_
        // include_files_desc/selective_include_plugin_files_desc use — this
        // is the one mode whose checkbox sits inside a whole-wp-content scan
        // (themes and mu-plugins are genuinely in scope here, unlike Plugin
        // Backup/Selective/Tracking Deploy, which each have their own
        // separate Theme Files checkbox and never touch mu-plugins at all).
        'include_plugin_files_desc' => 'Include plugin files (can be large). Plugins confirmed available on WordPress.org are re-downloaded during install if not included, with a warning shown here if any plugin\'s exact version is no longer archived there. Themes, must-use plugins, and any plugin not found on WordPress.org are always included as real files regardless of this checkbox. On a slow server or NAS, ticking this is faster and more reliable: it skips the WordPress.org lookup, which can time out.',
        'include_image_sizes_label' => 'Include Generated Image Sizes',
        'include_image_sizes_desc' => 'Include every generated thumbnail/medium/large image size (can be large). When unchecked, only the original upload is backed up and the other sizes are regenerated automatically during restore — a manual "Regenerate Missing Image Sizes" option is also available on the Settings page if that doesn\'t complete on its own.',
        // Shown next to every "Include Plugin Files"/"Include Generated Image
        // Sizes" checkbox on Free/wporg — both stay checked and disabled
        // there (ExportAjax::jobFromPost() also forces both true server-side
        // regardless of what's POSTed, so this can't be bypassed by a
        // crafted request either): shrinking a package by excluding
        // regenerable content (confirmed-fetchable plugins, generated image
        // sizes) is the Pro feature; Free always includes everything.
        'include_plugin_files_pro_notice' => 'Unchecking this to shrink your package by re-downloading confirmed plugins from WordPress.org during restore instead is a DeployGuard Pro feature — plugin files always stay included on Free.',
        'include_image_sizes_pro_notice' => 'Unchecking this to shrink your package by regenerating image sizes during restore instead is a DeployGuard Pro feature — every generated size always stays included on Free.',
        'exclude_folders_label' => 'Exclude Folders',
        'scanning_folders' => 'Scanning folders…',
        'add_custom_path' => '+ Add custom path',
        'exclude_folders_desc' => 'Check folders above to exclude them. Use "Add custom path" for deeper paths like',
        'saved_automatically' => 'Saved automatically.',
        'full_warning_files' => 'Full backup includes ALL database tables (including users, orders, and memberships) and all wp-content files. Do not use this for routine content deploys.',
        'full_warning_db_only' => 'Full backup (Database Only) includes ALL database tables, including users, orders, and memberships. No files are included. Do not use this for routine content deploys.',

        // Results / progress panel
        'results_panel_title' => 'What will be exported',
        'back_to_options' => 'Back to Options',
        'build_package_button' => 'Build Package &rarr;',
        'building_package_title' => 'Building package…',
        'show_detailed_log' => 'Show detailed log',
        'package_ready_heading' => 'Package Ready!',
        'download_package_button' => 'Download Package',
        'download_installer_button' => 'Download Installer',
        'start_another_export_button' => 'Start Another Export',

        // Safe Update (ExportAjax::ajax_init() refusing a bulk/core request on free)
        'safe_update_free_limit' => 'Safe Update here backs up one plugin or one theme at a time. Update one item, or use the standard Update button.',
    ];

    public static function get(string $key): string
    {
        // __()'s first argument is necessarily dynamic here: this accessor's
        // whole purpose (see class docblock) is one central lookup table of
        // literal English strings, each already a real string literal a few
        // lines above in self::ALL, not a translator-hostile runtime-built
        // string.
        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
        return __(self::ALL[$key] ?? $key, 'slnwp-deployguard');
    }
}
