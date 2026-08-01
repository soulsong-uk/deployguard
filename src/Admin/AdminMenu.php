<?php

namespace DeployGuard\Admin;

use DeployGuard\Licensing\Tier;

defined('ABSPATH') || exit;

/**
 * Registers the DeployGuard top-level admin menu and its five submenus
 * (Export, Import, Imports history, Packages, Settings), and enqueues each
 * screen's JS/CSS. Each render*Page() method is a thin require of the
 * matching templates/ file — no view logic lives here.
 *
 * enqueueAssets() matches on the WP-generated admin page $hook string rather
 * than $_GET['page'], so it depends on the exact menu-title/slug wiring in
 * addMenuPages() above (see the note on enqueueAssets() itself).
 */
class AdminMenu
{
    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenuPages']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    public function addMenuPages(): void
    {
        add_menu_page(
            __('DeployGuard', 'deployguard'),
            __('DeployGuard', 'deployguard'),
            'manage_options',
            'deployguard',
            [$this, 'renderExportPage'],
            'dashicons-migrate',
            80
        );

        add_submenu_page(
            'deployguard',
            __('Export', 'deployguard'),
            __('Export', 'deployguard'),
            'manage_options',
            'deployguard',
            [$this, 'renderExportPage']
        );

        add_submenu_page(
            'deployguard',
            __('Packages', 'deployguard'),
            __('Packages', 'deployguard'),
            'manage_options',
            'deployguard-packages',
            [$this, 'renderPackagesPage']
        );

        add_submenu_page(
            'deployguard',
            __('Import', 'deployguard'),
            __('Import', 'deployguard'),
            'manage_options',
            'deployguard-import',
            [$this, 'renderImportPage']
        );

        add_submenu_page(
            'deployguard',
            __('Imports', 'deployguard'),
            __('Imports', 'deployguard'),
            'manage_options',
            'deployguard-import-history',
            [$this, 'renderImportHistoryPage']
        );

        add_submenu_page(
            'deployguard',
            __('Settings', 'deployguard'),
            __('Settings', 'deployguard'),
            'manage_options',
            'deployguard-settings',
            [$this, 'renderSettingsPage']
        );

    }

    public function renderExportPage(): void
    {
        require DEPLOYGUARD_PLUGIN_DIR . 'templates/export/wizard.php';
    }

    public function renderImportPage(): void
    {
        require DEPLOYGUARD_PLUGIN_DIR . 'templates/import/wizard.php';
    }

    public function renderImportHistoryPage(): void
    {
        require DEPLOYGUARD_PLUGIN_DIR . 'templates/imports/history.php';
    }

    public function renderPackagesPage(): void
    {
        require DEPLOYGUARD_PLUGIN_DIR . 'templates/packages/list.php';
    }

    public function renderSettingsPage(): void
    {
        require DEPLOYGUARD_PLUGIN_DIR . 'templates/settings/index.php';
    }

    public function enqueueAssets(string $hook): void
    {
        // Submenu hook names are derived by WordPress from the sanitized top-level
        // MENU TITLE (not the menu slug) — see get_plugin_page_hookname() /
        // $admin_page_hooks in WP core. Must stay in sync with the menu title
        // passed to add_menu_page() above.
        $valid_hooks = [
            'toplevel_page_deployguard',
            'deployguard_page_deployguard-import',
            'deployguard_page_deployguard-import-history',
            'deployguard_page_deployguard-packages',
            'deployguard_page_deployguard-settings',
        ];

        if (!in_array($hook, $valid_hooks, true)) {
            return;
        }

        wp_enqueue_style(
            'deployguard-admin',
            DEPLOYGUARD_PLUGIN_URL . 'assets/css/admin.css',
            [],
            DEPLOYGUARD_VERSION
        );

        if (false !== strpos($hook, 'settings')) {
            return; // settings form — no wizard JS needed
        } elseif (false !== strpos($hook, 'import-history')) {
            $script = 'import-history';
        } elseif (false !== strpos($hook, 'import')) {
            $script = 'import-wizard';
        } elseif (false !== strpos($hook, 'packages')) {
            $script = 'packages';
        } else {
            $script = 'export-wizard';
        }

        wp_enqueue_script(
            'deployguard-' . $script,
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/' . $script . '.js',
            [],
            DEPLOYGUARD_VERSION,
            true
        );

        $deployguard_localize_data = [
            'ajax_url'  => admin_url('admin-ajax.php'),
            'admin_url' => admin_url(),
            'nonce'     => wp_create_nonce('deployguard_ajax'),
            'autoBackupRetentionDays' => (int) (((array) get_option('deployguard_auto_backup', []))['retention_days'] ?? 0),
            'is_pro'    => Tier::isPro(),
            'package_name_defaults' => (array) get_option('deployguard_package_name_defaults', []),
            'domain_root' => (function () {
                $general  = (array) get_option('deployguard_general', []);
                $override = trim((string) ($general['domain_root_override'] ?? ''));
                return $override !== '' ? $override : \DeployGuard\Export\DomainRoot::detect();
            })(),
        ];

        // Export Wizard only: pages any nav_menu_item on the site links to (site-wide,
        // since Navigation Menus is all-or-nothing — no per-menu picker — matching
        // ExportManager::scan()'s advisory-warning scope). Drives the Step 2 proactive
        // "these pages aren't selected yet" prompt (checkMenuPageCoverage() in
        // export-wizard.js) — cheap enough for a real site's menu count that computing
        // it on every wizard page load (rather than only after checking Nav Menus) is
        // fine, and simpler than adding a dedicated AJAX round trip for it.
        if ($script === 'export-wizard') {
            global $wpdb;
            $rows = $wpdb->get_results(
                "SELECT DISTINCT p.ID, p.post_title, p.post_name FROM `{$wpdb->postmeta}` pm1
                 INNER JOIN `{$wpdb->postmeta}` pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = '_menu_item_object' AND pm2.meta_value = 'page'
                 INNER JOIN `{$wpdb->posts}` p ON p.ID = pm1.meta_value AND p.post_status != 'trash'
                 WHERE pm1.meta_key = '_menu_item_object_id' AND pm1.meta_value != ''",
                ARRAY_A
            );
            $deployguard_localize_data['menu_referenced_pages'] = array_map(
                static fn(array $r): array => ['id' => (int) $r['ID'], 'title' => $r['post_title'], 'slug' => $r['post_name']],
                $rows
            );
        }

        wp_localize_script('deployguard-' . $script, 'deployguard', $deployguard_localize_data);
    }
}
