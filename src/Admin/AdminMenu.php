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

        wp_localize_script('deployguard-' . $script, 'deployguard', [
            'ajax_url'  => admin_url('admin-ajax.php'),
            'admin_url' => admin_url(),
            'nonce'     => wp_create_nonce('deployguard_ajax'),
            'autoBackupRetentionDays' => (int) (((array) get_option('deployguard_auto_backup', []))['retention_days'] ?? 0),
            'is_pro'    => Tier::isPro(),
            'package_name_defaults' => (array) get_option('deployguard_package_name_defaults', []),
        ]);
    }
}
