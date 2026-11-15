<?php

namespace DeployGuard\Admin;

defined('ABSPATH') || exit;

use DeployGuard\Admin\Ajax\AjaxGuard;
use DeployGuard\AutoUpdate\AutoUpdateHooks;
use DeployGuard\Export\DeployTracker;
use DeployGuard\Export\ExportState;
use DeployGuard\Filesystem\Fs;
use DeployGuard\Import\ImportState;

/**
 * Handles every settings form on the tabbed Settings screen (General,
 * Auto-backup, Features [incl. Reinstall's Safety Backup], Export/Misc,
 * Auto-update, Update Notifications) plus the Misc tab's Reset Settings
 * action, via admin-post.php — plain POST + redirect, no AJAX. Each handler
 * is a self-contained capability+nonce check, sanitize, update_option(),
 * redirect; assumes templates/settings/index.php is the only page that
 * submits these actions.
 *
 * One exception: ajaxToggleVerbose() IS a real AJAX handler (wp_ajax_), not a
 * form submit — the Export Wizard and Import Wizard progress panels both have
 * a "Show detailed log" checkbox (see export-wizard.js/import-wizard.js) so a
 * user can see granular per-item progress for the run currently on screen.
 * Unlike every other setting in this class, this is deliberately NOT the same
 * write saveExportSettings() does for the Misc tab's persisted Verbose
 * Logging checkbox — it writes a TEMPORARY 'verbose_override' into the
 * current job's own ExportState/ImportState row instead (identified by the
 * job_id/job_type the checkbox's own screen already knows), which
 * ExportManager::verboseExportLogging()/ImportManager::verboseImportLogging()
 * check first, ahead of the persisted option. It naturally disappears with
 * the job (same TTL as everything else in that state row) and never touches
 * deployguard_export['verbose'] — checking "Show detailed log" on one export
 * must not silently flip the Settings screen's own checkbox for every future
 * export. (Previously this DID write the persisted option directly, which was
 * the actual bug: a one-off "let me see details on this run" checkbox was
 * silently changing a permanent global setting.)
 *
 * Every handler's first statement is a combined capability+nonce check
 * (!current_user_can(...) || !check_admin_referer(...)) before touching
 * $_POST — PHPCS's nonce sniff appears not to fully trace verification
 * combined into an || condition with wp_die() as the short-circuit action,
 * hence NonceVerification.Missing despite every handler genuinely being
 * gated. Every string/array value read from $_POST is likewise already run
 * through a real sanitizer (sanitize_text_field()/sanitize_key()/
 * sanitize_email()/(int) casts/wp_kses_post() where HTML is intentionally
 * allowed); remaining raw reads are !empty($_POST[...]) boolean-existence
 * checks with no applicable sanitizer.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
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
        add_action('admin_post_deployguard_save_plugin_integrity', [$this, 'savePluginIntegrity']);
        add_action('admin_post_deployguard_save_admin_account_reset', [$this, 'saveAdminAccountReset']);
        add_action('admin_post_deployguard_save_installer_security', [$this, 'saveInstallerSecurity']);
        add_action('admin_post_deployguard_save_uninstall', [$this, 'saveUninstall']);
        add_action('admin_post_deployguard_save_deploy_tracking', [$this, 'saveDeployTracking']);
        add_action('admin_post_deployguard_reset_deploy_baseline', [$this, 'resetDeployBaseline']);
        add_action('admin_post_deployguard_reset_settings', [$this, 'resetSettings']);
        add_action('admin_post_deployguard_cleanup_leftovers', [$this, 'cleanupLeftovers']);
        add_action('admin_post_deployguard_enable_native_auto_update', [$this, 'enableNativeAutoUpdate']);
        add_action('wp_ajax_deployguard_toggle_verbose', [$this, 'ajaxToggleVerbose']);
    }

    /**
     * Quick-access "Show detailed log" toggle for the CURRENT job only — see
     * class docblock for why this must not touch the persisted
     * deployguard_export['verbose'] option. Reused as-is by both the Export
     * Wizard and Import Wizard progress panels (same action, job_type tells
     * it which State subclass owns this job_id).
     */
    public function ajaxToggleVerbose(): void
    {
        AjaxGuard::verify();

        $enabled  = !empty($_POST['enabled']);
        $job_id   = sanitize_text_field($_POST['job_id'] ?? '');
        $job_type = sanitize_key($_POST['job_type'] ?? '');

        if ($job_id === '' || !in_array($job_type, ['export', 'import'], true)) {
            wp_send_json_error(['message' => 'Missing job context for the detailed-log toggle.']);
        }

        $state = $job_type === 'export' ? ExportState::load($job_id) : ImportState::load($job_id);
        if ($state->get() === null) {
            wp_send_json_error(['message' => 'This job is no longer active.']);
        }

        $state->update(['verbose_override' => $enabled]);

        wp_send_json_success(['verbose' => $enabled]);
    }

    /**
     * Deletes every option the Settings tabs manage, restoring each to its
     * documented default — every reader already treats a missing option as
     * "use the default" (see the !isset(...) ? default : ... pattern used
     * throughout this class and templates/settings/index.php), so a plain
     * delete_option() is sufficient; nothing needs an explicit default value
     * written back.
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
            'deployguard_deploy_tracking',
            'deployguard_auto_update',
            'deployguard_update_notify',
            'deployguard_daily_summary',
            'deployguard_uninstall',
            'deployguard_admin_account_reset',
            'deployguard_installer_security',
            'deployguard_plugin_integrity',
        ] as $option) {
            delete_option($option);
        }

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'misc', 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * Scans ABSPATH itself, one level (non-recursive — mirrors the standalone
     * installer's own self-detection glob in ExportAjax::buildInstallerLoaderSource(),
     * which only ever looks beside dg-installer.php, not a broader crawl) for
     * leftover dg-installer.php/dg-installer/ and loose Full Backup packages.
     * An admin who never clicked the installer wizard's own "Delete Installer"
     * step otherwise leaves a live, unauthenticated-by-obscurity restore tool
     * and a full site backup (DB + files) sitting in the public webroot
     * indefinitely — this is a safety net for that, surfaced on the Misc tab.
     *
     * @return array<int,array{type:string,name:string,path:string,size:int}>
     */
    /**
     * Well-known WordPress core root-level PHP files — skipped outright by
     * looksLikeInstallerLoader()'s content-sniff pass below rather than ever
     * reading wp-config.php (or any other core file) just to confirm it's
     * not a renamed installer loader. None of these names would ever
     * legitimately BE a renamed loader either.
     */
    private const CORE_ROOT_PHP_FILES = [
        'index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php',
        'wp-config.php', 'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php',
        'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php',
        'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php',
    ];

    public static function detectLeftoverInstallerFiles(): array
    {
        $found = [];
        $seen  = [];

        // Installer loaders, found by content rather than name: downloads
        // are named <package>-dg-installer-<token>.php, but a loader may also
        // have been renamed (confirmed live: "dg-installer-mem.php"), and a
        // name-only match could list an unrelated file of the admin's.
        // ExportAjax::buildInstallerLoaderSource()'s
        // generated source is small and byte-identical on every download
        // regardless of what it's later renamed to, so a couple of stable,
        // distinctive strings from it reliably identify the file under any
        // name. Only the first few KB of each candidate are read (the
        // signature sits in the docblock at the very top) — see
        // looksLikeInstallerLoader()'s own docblock.
        foreach (glob(ABSPATH . '*.php') ?: [] as $file) {
            if (isset($seen[$file]) || in_array(basename($file), self::CORE_ROOT_PHP_FILES, true)) {
                continue;
            }
            if (self::looksLikeInstallerLoader($file)) {
                $found[] = ['type' => 'file', 'name' => basename($file), 'path' => $file, 'size' => (int) filesize($file)];
                $seen[$file] = true;
            }
        }

        // The loader extracts into dg-installer-<token>/; a hand-extracted
        // copy is plain dg-installer/ (or whatever the person renamed it to,
        // which must still start dg-installer- to run).
        foreach (glob(ABSPATH . 'dg-installer*', GLOB_ONLYDIR) ?: [] as $installer_dir) {
            if (!is_link($installer_dir) && is_file($installer_dir . '/bootstrap.php')) {
                $found[] = ['type' => 'dir', 'name' => basename($installer_dir) . '/', 'path' => $installer_dir, 'size' => self::dirSize($installer_dir)];
            }
        }

        foreach (array_merge(glob(ABSPATH . '*.dg.zip') ?: [], glob(ABSPATH . '*.deployguard.zip') ?: []) as $zip) {
            $found[] = ['type' => 'file', 'name' => basename($zip), 'path' => $zip, 'size' => (int) filesize($zip)];
        }

        return $found;
    }

    /**
     * True if $path's contents look like ExportAjax::buildInstallerLoaderSource()'s
     * generated output — i.e. a (possibly renamed) DeployGuard installer
     * loader, not some unrelated PHP file that happens to still be sitting
     * in the webroot. Checks two distinctive literal strings copied
     * verbatim from that generated source (its docblock title, and the
     * bootstrap path it redirects to) rather than just one, to keep the
     * false-positive risk on an admin's own files effectively zero.
     */
    private static function looksLikeInstallerLoader(string $path): bool
    {
        $head = @file_get_contents($path, false, null, 0, 8192);
        if ($head === false) {
            return false;
        }
        return strpos($head, 'DeployGuard — Installer Loader') !== false
            && strpos($head, 'dg-installer/bootstrap.php') !== false;
    }

    private static function dirSize(string $dir): int
    {
        $size = 0;
        $items = @scandir($dir);
        foreach (($items ?: []) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            $size += is_dir($path) ? self::dirSize($path) : (int) @filesize($path);
        }
        return $size;
    }

    /**
     * Deletes whichever items the admin checked from a FRESH re-scan (never
     * the raw POSTed value) — the checkbox value is only ever an index into
     * detectLeftoverInstallerFiles()'s own current result, so the path being
     * deleted always comes from this method's own filesystem scan, never from
     * unvalidated client input.
     */
    public function cleanupLeftovers(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_cleanup_leftovers_nonce')) {
            wp_die('Unauthorized');
        }

        $detected = self::detectLeftoverInstallerFiles();
        $selected = array_map('intval', (array) ($_POST['deployguard_cleanup_items'] ?? []));

        foreach ($selected as $i) {
            if (!isset($detected[$i])) {
                continue;
            }
            Fs::delete($detected[$i]['path'], $detected[$i]['type'] === 'dir');
        }

        // Redirects to the 'cleanup' tab even though it may no longer exist in
        // $deployguard_tabs if everything just got deleted (detectLeftoverInstallerFiles()
        // is re-run fresh on the next page load) — the template's own tab-validation
        // already falls back to 'general' in that case, so this is always safe.
        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'cleanup', 'updated' => '1'],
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

        wp_safe_redirect(add_query_arg(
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
            'bundle_plugin_files' => !empty($_POST['deployguard_ab_bundle_plugin_files']),
            'retention_days'   => max(0, absint($_POST['deployguard_ab_retention_days'] ?? 0)),
        ]);

        wp_safe_redirect(add_query_arg(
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
            // A plain checkbox now (was a radio pair) — matches the "Bundle
            // plugin files" checkbox it sets the default for, on the Plugins/
            // Updates screens (see tab-features.php). Unchecked means the key
            // is simply absent from $_POST, which !empty() already reads as
            // false correctly.
            'safe_update_bundle_files' => !empty($_POST['deployguard_feature_safe_update_bundle_files']),
            'reinstall'   => !empty($_POST['deployguard_feature_reinstall']),
        ]);

        // Safety Backup ("skip backup before reinstalling") lives on the
        // same Features form/save button now — a separate deployguard_reinstall
        // option since it's conceptually distinct data, just submitted together.
        update_option('deployguard_reinstall', [
            'skip_backup' => !empty($_POST['deployguard_reinstall_skip_backup']),
        ]);

        wp_safe_redirect(add_query_arg(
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

        wp_safe_redirect(add_query_arg(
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

        wp_safe_redirect(add_query_arg(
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

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'auto_update', 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * "On Uninstall" toggles — read by the standalone uninstall.php (which
     * can't depend on this class; it runs before the plugin's own autoloader
     * is available) via plain get_option() calls. Two independent settings,
     * split because their risk profiles differ:
     *   - remove_database_data: on by default. Deletes the plugin's own
     *     settings options (the same list SettingsAdmin::resetSettings()
     *     resets) — nothing here is content a user would ever want to keep
     *     around after actually removing the plugin.
     *   - remove_packages: off by default. deployguard-packages/-imports/-tmp
     *     under WP_CONTENT_DIR can hold real backup ZIP packages a user may
     *     still want even after removing the plugin, so deleting those is
     *     never automatic.
     */
    public function saveUninstall(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_uninstall_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_uninstall', [
            'remove_database_data' => !empty($_POST['deployguard_uninstall_remove_database_data']),
            'remove_packages'      => !empty($_POST['deployguard_uninstall_remove_packages']),
        ]);

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * Saves the Deploy Change Tracking on/off preference. Reads the OLD value
     * before overwriting so a genuine off→on transition can auto-seed the
     * baseline (DeployTracker::resetAll()) — matching the same "turning it on
     * resets the tracker to now" behavior the Settings page text promises.
     * A save that leaves it on, or turns it off, never touches the baseline.
     */
    public function saveDeployTracking(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_deploy_tracking_nonce')) {
            wp_die('Unauthorized');
        }

        $tracker      = new DeployTracker();
        $was_enabled  = $tracker->isEnabled();
        $now_enabled  = !empty($_POST['deployguard_deploy_tracking_enabled']);

        update_option('deployguard_deploy_tracking', ['enabled' => $now_enabled]);

        if (!$was_enabled && $now_enabled) {
            $tracker->resetAll();
        }

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'misc'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * The Features tab's manual "Reset Current Export Baseline" button —
     * always runs regardless of the on/off toggle above, since it's an
     * explicit, deliberate action (see DeployTracker::resetAll()'s
     * docblock: marks everything currently on the site as already
     * deployed, so nothing shows as changed until something changes
     * further).
     */
    public function resetDeployBaseline(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_reset_deploy_baseline_nonce')) {
            wp_die('Unauthorized');
        }

        (new DeployTracker())->resetAll();

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'features', 'updated' => '1'],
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

        // Preserve last_sent_date across saves — only enabled/hour come from
        // this form; last_sent_date is DailySummaryHooks::maybeSend()'s own
        // bookkeeping and must survive an admin just flipping the checkbox.
        $existing_summary = (array) get_option('deployguard_daily_summary', []);
        update_option('deployguard_daily_summary', [
            'enabled'                => !empty($_POST['deployguard_daily_summary_enabled']),
            'hour'                   => max(0, min(23, (int) ($_POST['deployguard_daily_summary_hour'] ?? 6))),
            'replace_default_emails' => !empty($_POST['deployguard_daily_summary_replace_default_emails']),
            'last_sent_date'         => $existing_summary['last_sent_date'] ?? '',
        ]);

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function savePluginIntegrity(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_plugin_integrity_nonce')) {
            wp_die('Unauthorized');
        }

        $email = sanitize_email($_POST['deployguard_plugin_integrity_email'] ?? '');

        // Preserve last_alert_hash/last_alert_time across saves — those are
        // PluginIntegrityHooks::maybeAlert()'s own bookkeeping, not something
        // this form has any field for; overwriting them here would let a
        // routine settings save silently re-trigger (or silently suppress) a
        // real alert.
        $existing = (array) get_option(\DeployGuard\Notifications\PluginIntegrityHooks::OPTION, []);
        update_option(\DeployGuard\Notifications\PluginIntegrityHooks::OPTION, [
            'enabled'          => !empty($_POST['deployguard_plugin_integrity_enabled']),
            'email'            => is_email($email) ? $email : '',
            'on_detect'        => ($_POST['deployguard_plugin_integrity_on_detect'] ?? '') === \DeployGuard\Notifications\PluginIntegrityHooks::ON_DETECT_QUARANTINE
                ? \DeployGuard\Notifications\PluginIntegrityHooks::ON_DETECT_QUARANTINE
                : \DeployGuard\Notifications\PluginIntegrityHooks::ON_DETECT_ALERT,
            'last_alert_hash'  => $existing['last_alert_hash'] ?? '',
            'last_alert_time'  => $existing['last_alert_time'] ?? 0,
        ]);

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * Master on/off switch for the "create/reset an admin account" Full
     * Backup restore feature — see templates/settings/index.php's own
     * comment on $admin_account_reset_enabled for why this only ever
     * matters to someone who deliberately disables it (the per-restore
     * checkbox is independently opt-in), and why it only gates the
     * in-admin Import Wizard path, not the standalone installer.
     */
    public function saveAdminAccountReset(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_admin_account_reset_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_admin_account_reset', [
            'enabled' => !empty($_POST['deployguard_admin_account_reset_enabled']),
        ]);

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => sanitize_key($_POST['tab'] ?? 'general'), 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * Settings → Security → "Require the database password to run the
     * installer". Read by ManifestBuilder when a package is exported and
     * baked into that package's installer, since the installer itself runs
     * where this site's settings can't be read.
     */
    public function saveInstallerSecurity(): void
    {
        if (!current_user_can('manage_options') || !check_admin_referer('deployguard_installer_security_nonce')) {
            wp_die('Unauthorized');
        }

        update_option('deployguard_installer_security', [
            'require_db_password' => !empty($_POST['deployguard_installer_require_db_password']),
        ], false);

        wp_safe_redirect(add_query_arg(
            ['page' => 'deployguard-settings', 'tab' => 'security', 'updated' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }
}
