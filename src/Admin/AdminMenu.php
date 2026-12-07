<?php

namespace DeployGuard\Admin;

use DeployGuard\Export\DeployTracker;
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
 *
 * One direct, uncached $wpdb query below (finding pages already placed in any
 * nav menu via a self-joined postmeta lookup, for the Export Wizard's menu/
 * page-coverage check) — a two-hop postmeta-to-postmeta-to-posts cross-
 * reference has no WP_Query/get_posts() equivalent.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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
            __('DeployGuard', 'slnwp-deployguard'),
            __('DeployGuard', 'slnwp-deployguard'),
            'manage_options',
            'deployguard',
            [$this, 'renderExportPage'],
            'dashicons-migrate',
            80
        );

        add_submenu_page(
            'deployguard',
            __('Export', 'slnwp-deployguard'),
            __('Export', 'slnwp-deployguard'),
            'manage_options',
            'deployguard',
            [$this, 'renderExportPage']
        );

        add_submenu_page(
            'deployguard',
            __('Packages', 'slnwp-deployguard'),
            __('Packages', 'slnwp-deployguard'),
            'manage_options',
            'deployguard-packages',
            [$this, 'renderPackagesPage']
        );

        add_submenu_page(
            'deployguard',
            __('Import', 'slnwp-deployguard'),
            __('Import', 'slnwp-deployguard'),
            'manage_options',
            'deployguard-import',
            [$this, 'renderImportPage']
        );

        add_submenu_page(
            'deployguard',
            __('Imports', 'slnwp-deployguard'),
            __('Imports', 'slnwp-deployguard'),
            'manage_options',
            'deployguard-import-history',
            [$this, 'renderImportHistoryPage']
        );

        add_submenu_page(
            'deployguard',
            __('Settings', 'slnwp-deployguard'),
            __('Settings', 'slnwp-deployguard'),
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
            // The settings page is otherwise plain admin-post.php forms — no
            // wizard JS needed — except the "Regenerate Missing Image Sizes"
            // button, which needs a small tick-loop script of its own.
            wp_enqueue_script(
                'deployguard-settings',
                DEPLOYGUARD_PLUGIN_URL . 'assets/js/settings.js',
                [],
                DEPLOYGUARD_VERSION,
                true
            );
            // The Pause/Resume/Cancel buttons must reflect whatever the
            // regen actually IS doing right now, not just what happened
            // earlier in this same page view — settings.js's own running/
            // paused vars reset to false on every fresh load, so without
            // this a reload mid-run (or mid-pause) silently snapped the
            // Cleanup tab's buttons back to "nothing running" even while a
            // real run was still active (or sitting paused) server-side.
            // Read once here, at render time, the same persisted option
            // ajax_tick()/ajax_pause()/ajax_cancel() already own.
            $regen_status = (array) get_option(\DeployGuard\Admin\Ajax\ThumbnailRegenAjax::STATUS_OPTION, []);
            wp_localize_script('deployguard-settings', 'deployguard', [
                'ajax_url'  => admin_url('admin-ajax.php'),
                'admin_url' => admin_url(),
                'nonce'     => wp_create_nonce('deployguard_ajax'),
                'regen_status' => [
                    'running'          => !empty($regen_status['running']),
                    'paused'           => !empty($regen_status['paused']),
                    // Drives settings.js's own initFromPersistedStatus() restoring
                    // the completed-results box (with its own dismiss "x") on a
                    // fresh page load — see that function's own comment for why
                    // the detail once shown only in the (too-long) admin-bar
                    // message now lives here instead.
                    'completed_unseen' => !empty($regen_status['completed_unseen']),
                    'last_id'          => (int) ($regen_status['last_id'] ?? 0),
                    'checked'          => (int) ($regen_status['checked'] ?? 0),
                    'regenerated'      => (int) ($regen_status['regenerated'] ?? 0),
                    'errors'           => (int) ($regen_status['errors'] ?? 0),
                    'skipped'          => (int) ($regen_status['skipped'] ?? 0),
                    'unrepairable'     => (int) ($regen_status['unrepairable'] ?? 0),
                    'editor_incapable' => (int) ($regen_status['editor_incapable'] ?? 0),
                ],
            ]);
            return;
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
            'deployguard-strings',
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/strings.js',
            [],
            DEPLOYGUARD_VERSION,
            true
        );

        // Shared ajax()/error-handling helpers (see util.js's own docblock) —
        // enqueued for every screen here even though only export-wizard.js/
        // import-wizard.js read from it so far (packages.js/import-history.js
        // are a planned follow-up), since it's cheap and this avoids touching
        // this method again once those two are migrated too.
        wp_enqueue_script(
            'deployguard-util',
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/util.js',
            ['deployguard-strings'],
            DEPLOYGUARD_VERSION,
            true
        );

        wp_enqueue_script(
            'deployguard-' . $script,
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/' . $script . '.js',
            ['deployguard-strings', 'deployguard-util'],
            DEPLOYGUARD_VERSION,
            true
        );

        $deployguard_localize_data = [
            'ajax_url'  => admin_url('admin-ajax.php'),
            'admin_url' => admin_url(),
            'nonce'     => wp_create_nonce('deployguard_ajax'),
            // Defaults to 30 when never saved — matches templates/settings/
            // index.php's and AutoBackupRetention::sweep()'s own defaults.
            // 0 on free/wporg: nothing deletes automatic backups there (Pro
            // since 2026-11-14), so the Packages page shows no "deleted after
            // N days" note.
            'autoBackupRetentionDays' => (function (): int {
                if (!Tier::isPro()) {
                    return 0;
                }
                $settings = (array) get_option('deployguard_auto_backup', []);
                return isset($settings['retention_days']) ? (int) $settings['retention_days'] : 30;
            })(),
            'is_pro'    => Tier::isPro(),
            // Settings -> Advanced (Pro): "Skip this table" in the Export
            // Wizard, and the tables Full Backups currently leave out.
            'advanced_enabled' => \DeployGuard\Export\AdvancedOptions::enabled(),
            'advanced_excluded_tables' => (function (): array {
                if (!\DeployGuard\Export\AdvancedOptions::enabled() || !\DeployGuard\Export\AdvancedOptions::savedExcludes()) {
                    return [];
                }
                global $wpdb;
                return \DeployGuard\Export\AdvancedOptions::excludedFrom((new \DeployGuard\Export\SqlExporter())->getAllTables(), $wpdb->prefix);
            })(),
            // Current Verbose Logging state, for the quick-toggle checkboxes on the
            // Import History and Export Wizard screens (see SettingsAdmin::
            // ajaxToggleVerbose()) to reflect on page load without an extra round trip.
            'verbose_logging' => !empty(((array) get_option('deployguard_export', []))['verbose']),
            'domain_root' => (function () {
                $general  = (array) get_option('deployguard_general', []);
                $override = trim((string) ($general['domain_root_override'] ?? ''));
                return $override !== '' ? $override : \DeployGuard\Export\DomainRoot::detect();
            })(),
            // Import Wizard only, but cheap enough (a bare class_exists()) to
            // just compute for every screen this array is shared across —
            // drives the "Clear Divi Static CSS Cache" note/button on the
            // done screen (see DiviCacheAjax::isDiviActive()'s own docblock).
            'divi_active' => \DeployGuard\Admin\Ajax\DiviCacheAjax::isDiviActive(),
            // Import Wizard's Full Restore step only — whether the "create
            // or reset an admin account" checkbox should even be offered.
            // Pro-only (see ImportManager::createOrResetAdminAfterFullRestore()'s
            // own docblock) AND gated on the master Settings toggle
            // (deployguard_admin_account_reset, default enabled — see
            // templates/settings/index.php's own comment on why this toggle
            // only applies to THIS path, not the standalone installer's
            // equivalent feature).
            'admin_account_reset_available' => (function (): bool {
                if (!Tier::isPro()) {
                    return false;
                }
                $settings = (array) get_option('deployguard_admin_account_reset', []);
                return !isset($settings['enabled']) ? true : (bool) $settings['enabled'];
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

            // "What's changed since it was last exported" — drives the Export
            // Wizard's changes banner and its "Select these" auto-fill. See
            // DeployTracker's class docblock for what updates this and when.
            $deployguard_localize_data['deploy_changes'] = (new DeployTracker())->computeChanges();

            // Settings-group label/short_description/description, straight from
            // OptionsWhitelist::getGroups() — the single source of truth for this
            // text. The changes banner and the Tracking Deploy panel both read
            // from this instead of duplicating the copy by hand in strings.js,
            // so any group's Selective Deploy (PHP-rendered) and Tracking Deploy
            // (JS-rendered) tooltip text can never drift out of sync, and there's
            // exactly one place to edit it — including anything OptionsWhitelist
            // itself already computes conditionally (e.g. Theme Settings' Divi
            // sentence, only present when Divi is active).
            $deployguard_localize_data['option_groups_info'] = array_map(
                static fn(array $g): array => [
                    'label'             => $g['label'],
                    'short_description' => $g['short_description'] ?? '',
                    'description'       => $g['description'] ?? '',
                ],
                \DeployGuard\Options\OptionsWhitelist::getGroups()
            );
        }

        wp_localize_script('deployguard-' . $script, 'deployguard', $deployguard_localize_data);
    }
}
