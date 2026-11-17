<?php

namespace DeployGuard\AutoBackup;

defined('ABSPATH') || exit;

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
            $job = new ExportJob();
            $job->plugin_backup       = true;
            $job->plugin_backup_slugs = [$slug];
            // Settings > Auto-backup > "Bundle plugin files" (2026-11-15).
            // On (the default, also when never saved): a same-request copy of
            // the files that never depends on WordPress.org being reachable
            // later during a restore. Off: a plugin still on WordPress.org at
            // its installed version is recorded for a reinstall instead
            // (smaller backups); any other plugin is still copied. ExportJob's
            // own default is false, so this is always set explicitly.
            $job->include_plugin_files = (bool) ($settings['bundle_plugin_files'] ?? true);
            if (!$job->include_plugin_files) {
                (new ExportManager())->recordPluginsForRepoReinstall($job);
            }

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
