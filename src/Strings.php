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

        // Shared/common
        'package_name_label' => 'Package Name',
        'scan_button' => 'Scan &rarr;',
        'scan_button_plain' => 'Scan',
        'select_all' => 'Select all',
        'select_none' => 'Select none',
        'upgrade_to_pro' => 'Upgrade to Pro',
        'no_pages_found' => 'No pages found.',
        'th_page' => 'Page',
        'th_modified' => 'Modified',
        'th_theme' => 'Theme',
        'th_plugin' => 'Plugin',
        'th_version' => 'Version',
        'theme_active_suffix' => 'active',
        'more_info' => 'More info',
        'exclude_file_extensions' => 'Exclude File Extensions',

        // Step 1 — Content
        'step1_label' => 'Step 1 of 6 — Content',
        'step1_question' => 'What content would you like to export?',
        'step1_desc' => 'Select the types of content you want to move to your target site. Only published, draft, private and scheduled items are included — user accounts, orders and transients are never exported.',
        'post_types_heading' => 'Post Types',
        'post_types_desc' => 'Choose which content types to export.',
        'select_specific_pages' => 'Select specific pages…',
        'pages_pro_notice' => 'Selecting individual pages instead of exporting all of them is a DeployGuard Pro feature.',
        'no_title' => '(no title)',
        'page_list_view_aria' => 'Page list view',
        'tab_recent' => 'Recent',
        'tab_all_pages' => 'All Pages',
        'filter_by_title_placeholder' => 'Filter by title…',
        'builder_types_heading' => 'Page builder &amp; system content (not publicly visible on the front end):',
        'selective_notice' => 'Users, orders, memberships, and transients are never exported in selective mode.',

        // Step 2 — Navigation
        'step2_label' => 'Step 2 of 6 — Navigation',
        'step2_question' => 'Do you want to include navigation menus?',
        'step2_desc' => 'Navigation menus control your site\'s header, footer and sidebar links. Enable this if you\'ve added, removed or re-arranged any menus since the last deploy. This covers classic WordPress menus, block-based navigation, and menu location assignments.',
        'navigation_heading' => 'Navigation',
        'navigation_menus_label' => 'Navigation Menus',
        'navigation_menus_desc' => 'Includes classic menus, block-based navigation and menu location assignments.',

        // Step 3 — Media
        'step3_label' => 'Step 3 of 6 — Media',
        'step3_question' => 'Do you want to include media files?',
        'step3_desc' => 'This covers images, PDFs and documents from your uploads folder, plus the database records for each file. If your posts use featured images or embedded photos that don\'t yet exist on the target site, enable this. You can export all uploads or only the files attached to the content you\'re exporting.',
        'media_heading' => 'Files — Media',
        'media_files_label' => 'Media Files',
        'media_files_desc' => 'Exports image and document files from your uploads folder and attachment database records.',
        'media_mode_all' => 'All uploads',
        'media_mode_all_desc' => 'Export everything in wp-content/uploads (can be large)',
        'media_mode_related' => 'Files used by selected posts only',
        'media_mode_related_desc' => 'Only images and files attached to the posts you\'re exporting',

        // Step 4 — Theme & Plugin Files
        'step4_label' => 'Step 4 of 6 — Theme & Plugin Files',
        'step4_question' => 'Do you want to include theme or plugin files?',
        'step4_desc' => 'The file checkboxes below are only needed if you have directly edited theme or plugin PHP, CSS or template files on this server. Changes made through the WordPress Customiser or plugin settings screens are saved as database settings instead — use the Settings checkboxes alongside each one, independently of whether you also export files.',
        'files_theme_plugin_heading' => 'Files — Theme &amp; Plugins',
        'theme_files_label' => 'Theme Files',
        'theme_files_desc' => 'PHP, CSS and template files for whichever installed themes you select below. Only needed if you\'ve edited theme files directly — not just the Customiser.',
        'themes_pro_notice' => 'Including individual themes\' files instead of all of them is a DeployGuard Pro feature.',
        'plugin_files_label' => 'Plugin Files',
        'plugin_files_desc' => 'PHP and other files for whichever installed plugins you select below. Only needed if you\'ve manually modified plugin files on this server.',
        'plugin_files_pro_notice' => 'Including individual plugins\' files instead of all of them is a DeployGuard Pro feature.',
        'theme_settings_label' => 'Theme Settings',
        'plugin_settings_label' => 'Plugin Settings',

        // Step 5 — Settings
        'step5_label' => 'Step 5 of 6 — Settings',
        'step5_question' => 'Which site settings would you like to include?',
        'step5_desc' => 'WordPress stores configuration as database options. Tick any settings groups you have changed on this source site — for example, if you\'ve updated your site name, changed your comment settings, or added widgets. Theme and plugin settings now live alongside Theme Files and Plugin Files in the previous step. Only options that already exist in your database will be exported.',
        'options_settings_heading' => 'Options &amp; Settings',
        'options_settings_desc' => 'Tick any settings groups you\'ve changed on this site. Only options that already exist in your database will be exported.',
        'settings_pro_notice' => 'Including WordPress Settings, Widgets, and Divi options is a DeployGuard Pro feature.',

        // Step 6 — Review
        'step6_label' => 'Step 6 of 6 — Review',
        'step6_question' => 'Here\'s your export — ready to scan?',
        'step6_desc' => 'Check the summary of your selections below. Give your package a name, then click Scan to verify exactly what will be included before the archive is built.',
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

        // Theme backup panel
        'theme_backup_pro_notice' => 'Selecting individual themes to back up is a DeployGuard Pro feature.',
        'theme_backup_warning' => 'Only the selected theme directories are backed up. The database is not included — use Full Backup or Selective Deploy for that.',

        // Full backup panel
        'database_only_label' => 'Database Only',
        'database_only_desc' => 'Export the database only — no wp-content or WordPress core files. The options below do not apply and are hidden while this is checked.',
        'include_core_label' => 'Include WordPress Core Files',
        'include_core_desc' => 'Include WordPress core files (wp-admin/wp-includes — large; the latest WordPress is installed if not included). Other content at your WordPress root is always included regardless of this checkbox — exclude specific folders below.',
        'chunked_build_label' => 'Chunked Build (Large Sites)',
        'chunked_build_desc' => 'Build the backup archive in small batches across several requests instead of one continuous process. A little slower, but avoids the request time limit a very large site\'s file archiving can run into. Leave this off unless a build times out.',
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
    ];

    public static function get(string $key): string
    {
        // __()'s first argument is necessarily dynamic here: this accessor's
        // whole purpose (see class docblock) is one central lookup table of
        // literal English strings, each already a real string literal a few
        // lines above in self::ALL, not a translator-hostile runtime-built
        // string.
        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
        return __(self::ALL[$key] ?? $key, 'deployguard');
    }
}
