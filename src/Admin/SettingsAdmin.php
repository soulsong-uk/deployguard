<?php

namespace DeployGuard\Admin;

defined('ABSPATH') || exit;

use DeployGuard\AutoUpdate\AutoUpdateHooks;

/**
 * Handles every settings form on the tabbed Settings screen (General,
 * Auto-backup, Features [incl. Reinstall's Safety Backup], Export/Misc,
 * Auto-update, Update Notifications) plus the Misc tab's Reset Settings
 * action, via admin-post.php — plain POST + redirect, no AJAX. Each handler
 * is a self-contained capability+nonce check, sanitize, update_option(),
 * redirect; assumes templates/settings/index.php is the only page that
 * submits these actions.
 */
class SettingsAdmin
{
    public function register(): void
    {
        add_action('admin_post_deployguard_save_general', [$this, 'saveGeneral']);
        add_action('admin_post_deployguard_save_auto_backup', [$this, 'saveAutoBackup']);
        add_action('admin_post_deployguard_save_features', [$this, 'saveFeatures']);
        add_action('admin_post_deployguard_save_export_settings', [$this, 'saveExportSettings']);
        add_action('admin_post_deployguard_save_auto_update', [$this, 'saveAutoUpdate']);
        add_action('admin_post_deployguard_save_update_notify', [$this, 'saveUpdateNotify']);
        add_action('admin_post_deployguard_save_uninstall', [$this, 'saveUninstall']);
        add_action('admin_post_deployguard_reset_settings', [$this, 'resetSettings']);
        add_action('admin_post_deployguard_enable_native_auto_update', [$this, 'enableNativeAutoUpdate']);
    }

    /**
     * Deletes every option the Settings tabs manage, restoring each to its
     * documented default — every reader already treats a missing option as
     * "use the default" (see the !isset(...) ? default : ... pattern used
     * throughout this class and templates/settings/index.php), so a plain
     * delete_option() is sufficient; nothing needs an explicit default value
     * written back. Deliberately does NOT touch deployguard_package_name_defaults
     * — that's remembered Export Wizard preferences, not a Settings-tab value.
     */
    public function resetSettings(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_reset_settings_nonce')) {
            wp_die('Unauthorized');
        }

        foreach ([
            'deployguard_general',
            'deployguard_auto_backup',
            'deployguard_features',
            'deployguard_reinstall',
            'deployguard_export',
            'deployguard_auto_update',
            'deployguard_update_notify',
            'deployguard_uninstall',
        ] as $option) {
            delete_option($option);
        }

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'misc', 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function saveGeneral(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_general_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_general', [
            'domain_root_override' => sanitize_title($_POST['deployguard_domain_root'] ?? ''),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function saveAutoBackup(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_auto_backup_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_auto_backup', [
            'plugins'          => !empty($_POST['deployguard_ab_plugins']),
            'themes'           => !empty($_POST['deployguard_ab_themes']),
            'core'             => !empty($_POST['deployguard_ab_core']),
            'block_on_failure' => !empty($_POST['deployguard_ab_block_on_failure']),
            'retention_days'   => max(0, absint($_POST['deployguard_ab_retention_days'] ?? 0)),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function saveFeatures(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_features_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_features', [
            'safe_update' => !empty($_POST['deployguard_feature_safe_update']),
            'reinstall'   => !empty($_POST['deployguard_feature_reinstall']),
        ]);

        // Safety Backup ("skip backup before reinstalling") lives on the
        // same Features form/save button now — a separate deployguard_reinstall
        // option since it's conceptually distinct data, just submitted together.
        update_option('deployguard_reinstall', [
            'skip_backup' => !empty($_POST['deployguard_reinstall_skip_backup']),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function saveExportSettings(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_export_settings_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_export', [
            'verbose' => !empty($_POST['deployguard_export_verbose']),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function saveAutoUpdate(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_auto_update_settings_nonce')) {
            wp_die('Unauthorized');
        }

        $sanitize = static function (string $key): string {
            $value = sanitize_key($_POST[$key] ?? '');
            return in_array($value, AutoUpdateHooks::POLICIES, true) ? $value : AutoUpdateHooks::DEFAULT_POLICY;
        };

        update_option('deployguard_auto_update', [
            'core'    => $sanitize('deployguard_au_core'),
            'plugins' => $sanitize('deployguard_au_plugins'),
            'themes'  => $sanitize('deployguard_au_themes'),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * Turns on WordPress's own native per-item auto-update toggle — the thing
     * DeployGuard's own policy dropdowns can restrict but never themselves
     * switch on (see AutoUpdateHooks's class docblock). One shared handler for
     * all four "not actually on" notices on the Automatic Updates tab, since
     * they're one operation family, not four independent settings forms.
     */
    public function enableNativeAutoUpdate(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_enable_native_auto_update_nonce')) {
            wp_die('Unauthorized');
        }

        switch (sanitize_key($_POST['target'] ?? '')) {
            case 'core':
                $auto_update = (array) get_option('deployguard_auto_update', []);
                if (($auto_update['core'] ?? 'default') === 'none') {
                    $auto_update['core'] = 'minor';
                    update_option('deployguard_auto_update', $auto_update);
                }
                break;

            case 'plugins':
                if (!function_exists('get_plugins')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                update_site_option('auto_update_plugins', array_keys(get_plugins()));
                break;

            case 'theme_current':
                $stylesheet = get_stylesheet();
                $list = (array) get_site_option('auto_update_themes', []);
                if (!in_array($stylesheet, $list, true)) {
                    $list[] = $stylesheet;
                    update_site_option('auto_update_themes', array_values(array_unique($list)));
                }
                break;

            case 'themes_all':
                update_site_option('auto_update_themes', array_keys(wp_get_themes()));
                break;
        }

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'auto_update', 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * "Remove all data on uninstall" toggle — read by the standalone
     * uninstall.php (which can't depend on this class; it runs before the
     * plugin's own autoloader is available) via a plain get_option() call.
     * Off by default: deployguard-packages/-imports/-tmp under WP_CONTENT_DIR
     * can hold real backup packages a user may still want even after removing
     * the plugin, so deleting them on uninstall is never automatic.
     */
    public function saveUninstall(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_uninstall_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_uninstall', [
            'remove_all_data' => !empty($_POST['deployguard_uninstall_remove_all_data']),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function saveUpdateNotify(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_update_notify_nonce')) {
            wp_die('Unauthorized');
        }

        $email = sanitize_email($_POST['deployguard_notify_email'] ?? '');
        $scope = sanitize_key($_POST['deployguard_notify_scope'] ?? '');

        update_option('deployguard_update_notify', [
            'notify_core'           => !empty($_POST['deployguard_notify_core']),
            'notify_plugins_themes' => !empty($_POST['deployguard_notify_plugins_themes']),
            'email'                 => is_email($email) ? $email : '',
            'scope'                 => $scope === 'all' ? 'all' : 'auto_only',
            // wp_kses_post(), not sanitize_text_field() — HTML is intentionally
            // allowed here (only manage_options users can set it).
            'heading_text'          => wp_kses_post($_POST['deployguard_notify_heading_text'] ?? ''),
        ]);

        wp_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }
}
