<?php

namespace DeployGuard\AutoBackup;

defined('ABSPATH') || exit;

use DeployGuard\Admin\Ajax\AjaxGuard;
use DeployGuard\Export\ExportJob;
use DeployGuard\Export\ExportManager;

/**
 * Hooks into the WordPress upgrader pipeline to create a backup package before
 * any plugin, theme, or core update — whether triggered by auto-update or manually.
 *
 * Plugin/theme backups fire on upgrader_pre_install, which runs synchronously
 * inside the upgrade process (including WP Cron auto-update context).
 *
 * Core backups fire on upgrader_pre_download instead: Core_Upgrader::upgrade()
 * calls update_core() directly and bypasses install_package(), so
 * upgrader_pre_install never fires for core. upgrader_pre_download fires inside
 * WP_Upgrader::download_package() which Core_Upgrader does call — with no
 * hook_extra, so the core update is recognised by the upgrader object.
 *
 * WordPress's hook_extra shape differs by update path — see classify().
 *
 * Replacing a plugin/theme by uploading a zip ("Replace current with
 * uploaded") is an INSTALL to WordPress (action 'install'), so
 * upgrader_pre_install skips it, and at that point the zip's folder name
 * isn't known yet. maybeBackupBeforeUploadReplace() covers it on
 * upgrader_source_selection instead: the zip is unpacked, the old folder
 * not yet deleted (see WP_Upgrader::install_package()).
 *
 * Dedup: if the Safe Update button already kicked off a manual backup for this
 * exact item, a transient keyed by slug is set and this hook skips to avoid a
 * double backup. The transient is consumed (deleted) on first match so it cannot
 * suppress a subsequent unrelated auto-update for the same slug.
 *
 * Default settings (mirrors the UI defaults in templates/settings/index.php):
 *   plugins=true, themes=true, core=false, block_on_failure=true,
 *   bundle_plugin_files=true
 * (block_on_failure defaults ON since 2026-11-15: with automatic backups on,
 * Safe Update is hidden for that type, and a failed backup should still stop
 * the update. A value saved before then is kept.)
 *
 * The one error_log() call (hook_extra missing expected type/action keys) is
 * genuine forward-compatibility-break logging — see this project's own
 * CLAUDE.md forward-compatibility watch list on WP's internal Upgrader
 * classes — needs to survive regardless of WP_DEBUG so a future WP release
 * changing this payload shape is actually diagnosable, not routine chatter.
 */
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log
class AutoBackupHooks
{
    public function register(): void
    {
        add_filter('upgrader_pre_install',  [$this, 'maybeBackupPluginTheme'], 1, 2);
        add_filter('upgrader_pre_download', [$this, 'maybeBackupCore'],        1, 4);
        // Late, so WordPress's own package check (Plugin_Upgrader::
        // check_package(), same filter) has already rejected a bad zip.
        add_filter('upgrader_source_selection', [$this, 'maybeBackupBeforeUploadReplace'], 99, 4);
        add_action('wp_ajax_deployguard_skip_auto_backup', [$this, 'ajaxSkipAutoBackup']);
        // The "This plugin/theme is already installed" screen after an upload:
        // the same automatic-backups note as the Plugins/Updates screens.
        add_filter('install_plugin_overwrite_comparison', [$this, 'uploadReplaceNotePlugins'], 10, 1);
        add_filter('install_theme_overwrite_comparison', [$this, 'uploadReplaceNoteThemes'], 10, 1);
        add_action('admin_enqueue_scripts', [$this, 'enqueueUploadReplaceAssets']);
    }

    /** Query flag the note's Override tickbox adds to WordPress's Replace link. */
    public const UPLOAD_SKIP_PARAM = 'deployguard_skip_backup';

    /** @param string $table WordPress's Current/Uploaded comparison table. */
    public function uploadReplaceNotePlugins($table)
    {
        return (string) $table . $this->uploadReplaceNote('plugins');
    }

    /** @param string $table WordPress's Current/Uploaded comparison table. */
    public function uploadReplaceNoteThemes($table)
    {
        return (string) $table . $this->uploadReplaceNote('themes');
    }

    /**
     * The automatic-backups note under the comparison table on the
     * "already installed" screen of a plugin/theme zip upload (user request
     * 2026-12-01): says the replace is backed up first
     * (maybeBackupBeforeUploadReplace()), and offers "Override for this
     * update", which upload-replace-note.js turns into a flag on WordPress's
     * own "Replace current with uploaded" link. Same wording and look as
     * safe-update.js's makeAutoBackupNote(). Nothing when automatic backups
     * are off for that type.
     */
    private function uploadReplaceNote(string $type): string
    {
        $settings = (array) get_option('deployguard_auto_backup', []);
        if (!($settings[$type] ?? true)) {
            return '';
        }
        $on = __('DeployGuard – Automatic backups are on: this update is backed up before it runs.', 'slnwp-deployguard');
        if ($type === 'plugins') {
            $on .= ' ' . (($settings['bundle_plugin_files'] ?? true)
                ? __('Bundle plugin files is ON.', 'slnwp-deployguard')
                : __('Bundle plugin files is OFF.', 'slnwp-deployguard'));
        }
        $off = __('DeployGuard – Automatic backups are off for this update: it runs without a backup.', 'slnwp-deployguard');

        return '<p class="description deployguard-autobackup-note deployguard-upload-replace-note"'
            . ' data-on="' . esc_attr($on) . '" data-off="' . esc_attr($off) . '">'
            . '<span class="deployguard-autobackup-status">' . esc_html($on) . ' </span>'
            . '<a href="' . esc_url(admin_url('admin.php?page=deployguard-settings&tab=auto_backup')) . '">'
            . esc_html__('Change backup settings', 'slnwp-deployguard') . '</a>'
            . '<label class="deployguard-autobackup-switch" title="' . esc_attr__('Skips the backup for this update only. Your settings don\'t change.', 'slnwp-deployguard') . '">'
            . '<input type="checkbox" class="deployguard-upload-replace-override"> '
            . esc_html__('Override for this update', 'slnwp-deployguard') . '</label>'
            . '</p>';
    }

    /** Loads the note's script and styles on update.php's upload screens only. */
    public function enqueueUploadReplaceAssets($hook): void
    {
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which screen gets the script; nothing is changed
        if ($hook !== 'update.php' || ($action !== 'upload-plugin' && $action !== 'upload-theme')) {
            return;
        }
        wp_enqueue_style('deployguard-safe-update', DEPLOYGUARD_PLUGIN_URL . 'assets/css/safe-update.css', [], DEPLOYGUARD_VERSION);
        wp_enqueue_script('deployguard-upload-replace-note', DEPLOYGUARD_PLUGIN_URL . 'assets/js/upload-replace-note.js', [], DEPLOYGUARD_VERSION, true);
        wp_localize_script('deployguard-upload-replace-note', 'deployguardUploadReplace', ['param' => self::UPLOAD_SKIP_PARAM]);
    }

    /** Update capability each type's skip request needs. */
    private const SKIP_CAPS = ['plugins' => 'update_plugins', 'themes' => 'update_themes', 'core' => 'update_core'];

    /**
     * "Back up before updating" switched off in the automatic-backups note on
     * the Plugins, Themes or Updates screen (user request 2026-12-01): the
     * switch starts from Settings > Auto-backup and changes nothing saved; off
     * means the update the user is about to start runs with no backup.
     * safe-update.js calls this just before letting WordPress's own update
     * run, and it sets the same one-time skip flag a Safe Update backup sets
     * (deployguard_su_dedup_*, 900s, consumed by maybeBackupPluginTheme()/
     * maybeBackupCore() on first match), so the silent server-side backup
     * is skipped too.
     */
    public function ajaxSkipAutoBackup(): void
    {
        AjaxGuard::verify();
        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
        if (!isset(self::SKIP_CAPS[$type])) {
            wp_send_json_error(['message' => __('Unknown update type.', 'slnwp-deployguard')], 400);
        }
        if (!current_user_can(self::SKIP_CAPS[$type])) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'slnwp-deployguard')], 403);
        }

        if ($type === 'core') {
            set_transient('deployguard_su_dedup_core', 1, 900);
            wp_send_json_success(['skipped' => 1]);
        }

        // Folder names only (plugin folders keep their case, e.g. eventON);
        // the key is lowercased like ExportAjax's.
        $raw   = isset($_POST['slugs']) ? (array) wp_unslash($_POST['slugs']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each entry is whitelist-checked below
        $count = 0;
        foreach ($raw as $slug) {
            $slug = is_string($slug) ? $slug : '';
            if ($slug === '' || $slug === '.' || $slug === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
                continue;
            }
            $prefix = $type === 'plugins' ? 'deployguard_su_dedup_plugin_' : 'deployguard_su_dedup_theme_';
            set_transient($prefix . strtolower($slug), 1, 900);
            $count++;
        }
        wp_send_json_success(['skipped' => $count]);
    }

    /**
     * Backs up the installed copy before "Replace current with uploaded"
     * (Plugins/Themes → Add New → Upload, then choosing to replace) deletes
     * it (upgrader_source_selection; user request 2026-12-01).
     *
     * Acts only when the upgrader's skin carries the replace choice: the
     * Plugin_Installer_Skin/Theme_Installer_Skin that wp-admin/update.php
     * builds with 'overwrite' = update-/downgrade-plugin|theme. Every other
     * install is left alone: a first upload of an existing folder (WordPress
     * stops with "Destination folder already exists" and offers the replace
     * screen), fresh installs, and DeployGuard's own Reinstall and restore
     * downloads (WP_Ajax_Upgrader_Skin has no 'overwrite'; Reinstall skips the
     * backup by its own setting).
     *
     * @param string|\WP_Error $source        Unpacked package folder.
     * @param string           $remote_source Working folder (unused).
     * @param object           $upgrader      WP_Upgrader instance.
     * @param array            $hook_extra    Upgrader context.
     * @return string|\WP_Error $source, or WP_Error to stop the replace when the backup failed and blocking is on.
     */
    public function maybeBackupBeforeUploadReplace($source, $remote_source = '', $upgrader = null, $hook_extra = [])
    {
        if (is_wp_error($source) || !is_string($source) || !is_array($hook_extra)) {
            return $source;
        }
        if (($hook_extra['action'] ?? '') !== 'install') {
            return $source;
        }
        $type = (string) ($hook_extra['type'] ?? '');
        if ($type !== 'plugin' && $type !== 'theme') {
            return $source;
        }
        $skin = (is_object($upgrader) && isset($upgrader->skin) && is_object($upgrader->skin)) ? $upgrader->skin : null;
        if ($skin === null || !property_exists($skin, 'overwrite') || empty($skin->overwrite)) {
            return $source;
        }

        $slug = basename(rtrim(str_replace('\\', '/', $source), '/'));
        if ($slug === '' || $slug === '.' || $slug === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
            return $source;
        }

        // "Override for this update" ticked in the note (uploadReplaceNote()).
        // The flag only rides on WordPress's own Replace link, whose request
        // update.php has already checked with check_admin_referer('plugin-upload'/
        // 'theme-upload') before this runs.
        if (!empty($_GET[self::UPLOAD_SKIP_PARAM])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked by wp-admin/update.php before the upgrader runs
            return $source;
        }

        $settings = (array) get_option('deployguard_auto_backup', []);

        if ($type === 'plugin') {
            if (!($settings['plugins'] ?? true) || !is_dir(WP_PLUGIN_DIR . '/' . $slug)) {
                return $source;
            }
            $job = $this->pluginBackupJob($slug, $settings);
        } else {
            if (!($settings['themes'] ?? true) || !is_dir(get_theme_root($slug) . '/' . $slug)) {
                return $source;
            }
            $job = new ExportJob();
            $job->theme_backup       = true;
            $job->theme_backup_slugs = [$slug];
        }

        return $this->runBackup($job, $settings, $source);
    }

    /**
     * Handles plugin and theme backups (upgrader_pre_install).
     *
     * @param mixed $return    Existing return value (pass-through unless we abort).
     * @param array $hook_extra Upgrader context: type, action, plugin/theme slug.
     * @return mixed
     */
    public function maybeBackupPluginTheme($return, array $hook_extra)
    {
        if (is_wp_error($return)) {
            return $return;
        }

        $this->logIfShapeDrifted($hook_extra);

        // Only act on updates, not fresh installs. See classify() for why
        // type/action can't simply be read from $hook_extra.
        ['type' => $type, 'action' => $action] = self::classify($hook_extra);
        if ($action !== 'update') {
            return $return;
        }

        $settings = (array) get_option('deployguard_auto_backup', []);

        // Explicitly ignore core here — it is handled by maybeBackupCore via
        // upgrader_pre_download. (Core_Upgrader bypasses install_package, so this
        // filter would never fire for core anyway; the guard is defensive.)
        if ($type === 'core') {
            return $return;
        }

        if ($type === 'plugin') {
            // Default: plugins enabled
            if (!($settings['plugins'] ?? true)) {
                return $return;
            }
            $plugin_file = $hook_extra['plugin'] ?? '';
            if (!$plugin_file) {
                return $return;
            }
            // A single-file plugin (wp-content/plugins/hello.php, no folder of
            // its own) can't be backed up: plugin backups and both restore
            // paths work on a plugin FOLDER. Attempting it always "failed",
            // and with "Block update if backup fails" on that made such a
            // plugin impossible to update at all (audit P4-L3). Skipped, not
            // failed — the update goes ahead without a backup.
            if (dirname($plugin_file) === '.') {
                error_log('[DeployGuard] No automatic backup for ' . $plugin_file . ': single-file plugins (no folder of their own) are not backed up. The update was allowed to continue.');
                return $return;
            }
            $slug        = dirname($plugin_file) === '.' ? basename($plugin_file, '.php') : dirname($plugin_file);
            // Lowercase the key only: ExportAjax sets it via sanitize_key() (which
            // lowercases), while $slug here preserves the real dir case (e.g. eventON).
            $transient   = 'deployguard_su_dedup_plugin_' . strtolower($slug);
            if (get_transient($transient)) {
                delete_transient($transient);
                return $return;
            }
            $job = $this->pluginBackupJob($slug, $settings);

        } elseif ($type === 'theme') {
            // Default: themes enabled
            if (!($settings['themes'] ?? true)) {
                return $return;
            }
            $theme_slug = $hook_extra['theme'] ?? '';
            if (!$theme_slug) {
                return $return;
            }
            $transient = 'deployguard_su_dedup_theme_' . strtolower($theme_slug);
            if (get_transient($transient)) {
                delete_transient($transient);
                return $return;
            }
            $job = new ExportJob();
            $job->theme_backup       = true;
            $job->theme_backup_slugs = [$theme_slug];

        } else {
            return $return;
        }

        return $this->runBackup($job, $settings, $return);
    }

    /**
     * Handles core backups (upgrader_pre_download).
     *
     * Signature: apply_filters('upgrader_pre_download', $reply, $package, $upgrader, $hook_extra)
     * We must return $reply unchanged on success (returning non-false would short-circuit
     * the download). Only return WP_Error when block_on_failure is set.
     *
     * @param mixed  $reply      Current filter value (false = proceed normally).
     * @param string $package    Package URL (not used here).
     * @param object $upgrader   WP_Upgrader instance.
     * @param array  $hook_extra Upgrader context.
     * @return mixed
     */
    public function maybeBackupCore($reply, $package, $upgrader, array $hook_extra)
    {
        if (is_wp_error($reply)) {
            return $reply;
        }

        // Core_Upgrader::upgrade() calls download_package() with NO hook_extra
        // at all (confirmed in WP 7.1.4 core), so the core update is
        // recognised by the upgrader object itself. hook_extra type 'core' is
        // still accepted in case a future WordPress starts sending it.
        $is_core = (class_exists('\Core_Upgrader', false) && $upgrader instanceof \Core_Upgrader)
            || (($hook_extra['type'] ?? '') === 'core' && ($hook_extra['action'] ?? 'update') === 'update');
        if (!$is_core) {
            return $reply;
        }

        // Core_Upgrader tries its packages in turn (partial, no-content,
        // full), and this filter fires before each download attempt — back up
        // once per request, not once per attempt.
        if (self::$core_backed_up) {
            return $reply;
        }

        $settings = (array) get_option('deployguard_auto_backup', []);

        // Default: core disabled
        if (!($settings['core'] ?? false)) {
            return $reply;
        }
        self::$core_backed_up = true;

        $transient = 'deployguard_su_dedup_core';
        if (get_transient($transient)) {
            delete_transient($transient);
            return $reply;
        }

        $job             = new ExportJob();
        $job->core_backup = true;

        $success = (new ExportManager())->createSyncBackup($job);

        if (!$success && ($settings['block_on_failure'] ?? true)) {
            return new \WP_Error(
                'deployguard_backup_failed',
                __('Auto-backup failed. Update aborted (configured in DeployGuard → Settings). Untick "Block the update if the backup fails" to allow updates without a backup.', 'slnwp-deployguard')
            );
        }

        return $reply;
    }

    // -------------------------------------------------------------------------
    // Shared helpers
    // -------------------------------------------------------------------------

    /**
     * WP_DEBUG-only trace for when the upgrader hook payload is missing keys
     * this class relies on ('type', 'action'), so a future WordPress core
     * change to this shape leaves a trace instead of silently skipping the
     * backup. Deliberately does NOT log on ordinary value mismatches (e.g.
     * action=install, type=translation) — those are expected, common, and
     * already handled correctly by the normal flow; only a missing key
     * indicates the hook_extra shape itself has actually changed.
     */
    private function logIfShapeDrifted(array $hook_extra): void
    {
        if (!(defined('WP_DEBUG') && WP_DEBUG)) {
            return;
        }
        if (self::classify($hook_extra)['type'] === '' && !empty($hook_extra)) {
            error_log('[DeployGuard] upgrader hook_extra in an unrecognised shape — payload may have changed: ' . wp_json_encode($hook_extra));
        }
    }

    /**
     * A plugin backup job for one plugin folder, honouring Settings >
     * Auto-backup > "Bundle plugin files" (2026-11-15). On (the default, also
     * when never saved): a same-request copy of the files that never depends
     * on WordPress.org being reachable later during a restore. Off: a plugin
     * still on WordPress.org at its installed version is recorded for a
     * reinstall instead (smaller backups); any other plugin is still copied.
     * ExportJob's own default is false, so this is always set explicitly.
     */
    private function pluginBackupJob(string $slug, array $settings): ExportJob
    {
        $job = new ExportJob();
        $job->plugin_backup        = true;
        $job->plugin_backup_slugs  = [$slug];
        $job->include_plugin_files = (bool) ($settings['bundle_plugin_files'] ?? true);
        if (!$job->include_plugin_files) {
            (new ExportManager())->recordPluginsForRepoReinstall($job);
        }
        return $job;
    }

    /** Set once a core backup has run in this request (see maybeBackupCore()). */
    private static bool $core_backed_up = false;

    /**
     * Works out what an upgrader_pre_install call is for: ['type' =>
     * 'plugin'|'theme'|'', 'action' => 'update'|'install'|''].
     *
     * WordPress only sends type/action from Plugin_Upgrader/Theme_Upgrader::
     * upgrade(), which background auto-updates use. bulk_upgrade() — used by
     * every MANUAL update (the "Update now" links, bulk updates on the
     * Plugins/Themes screens, update-core.php) — sends just 'plugin' or
     * 'theme' (plus 'temp_backup' since WP 6.3). Reading only type/action
     * meant no manual update was ever backed up (audit H2, confirmed against
     * WP 7.1.4 core). Installs always send action 'install', so a missing
     * action with a plugin/theme key means an update — but only counted as one
     * when that plugin/theme really is installed already.
     *
     * @return array{type:string, action:string}
     */
    public static function classify(array $hook_extra): array
    {
        $type   = (string) ($hook_extra['type'] ?? '');
        $action = (string) ($hook_extra['action'] ?? '');

        if ($type === '') {
            if (!empty($hook_extra['plugin'])) {
                $type = 'plugin';
            } elseif (!empty($hook_extra['theme'])) {
                $type = 'theme';
            }
        }

        if ($action === '' && $type !== '') {
            if ($type === 'plugin' && !empty($hook_extra['plugin'])) {
                $installed = file_exists(WP_PLUGIN_DIR . '/' . $hook_extra['plugin']);
            } elseif ($type === 'theme' && !empty($hook_extra['theme'])) {
                $installed = is_dir(get_theme_root((string) $hook_extra['theme']) . '/' . $hook_extra['theme']);
            } else {
                $installed = false;
            }
            $action = $installed ? 'update' : '';
        }

        return ['type' => $type, 'action' => $action];
    }

    /**
     * Run a synchronous backup and return $return (or WP_Error if configured to block).
     *
     * @param ExportJob $job      The backup job to run.
     * @param array     $settings Saved auto-backup settings.
     * @param mixed     $return   The filter's current pass-through value.
     * @return mixed
     */
    private function runBackup(ExportJob $job, array $settings, $return)
    {
        $success = (new ExportManager())->createSyncBackup($job);

        if (!$success && ($settings['block_on_failure'] ?? true)) {
            return new \WP_Error(
                'deployguard_backup_failed',
                __('Auto-backup failed. Update aborted (configured in DeployGuard → Settings). Untick "Block the update if the backup fails" to allow updates without a backup.', 'slnwp-deployguard')
            );
        }

        return $return;
    }
}
