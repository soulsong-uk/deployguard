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
 * WP_Upgrader::download_package() which Core_Upgrader does call.
 *
 * Dedup: if the Safe Update button already kicked off a manual backup for this
 * exact item, a transient keyed by slug is set and this hook skips to avoid a
 * double backup. The transient is consumed (deleted) on first match so it cannot
 * suppress a subsequent unrelated auto-update for the same slug.
 *
 * Default settings (mirrors the UI defaults in templates/settings/index.php):
 *   plugins=true, themes=true, core=false, block_on_failure=false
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

        // Only act on updates, not fresh installs
        if (($hook_extra['action'] ?? '') !== 'update') {
            return $return;
        }

        $settings = (array) get_option('deployguard_auto_backup', []);
        $type     = $hook_extra['type'] ?? '';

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
            // A same-request safety copy before WordPress overwrites this
            // plugin's files must never depend on WordPress.org being
            // reachable later during a restore — see ExportJob's own
            // docblock. Explicit here since ExportJob's own default is
            // false (the wizard's own opt-in shrink-the-package behavior),
            // which is wrong for this automatic, safety-first flow.
            $job->include_plugin_files = true;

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

        $this->logIfShapeDrifted($hook_extra);

        if (($hook_extra['type'] ?? '') !== 'core') {
            return $reply;
        }

        if (($hook_extra['action'] ?? '') !== 'update') {
            return $reply;
        }

        $settings = (array) get_option('deployguard_auto_backup', []);

        // Default: core disabled
        if (!($settings['core'] ?? false)) {
            return $reply;
        }

        $transient = 'deployguard_su_dedup_core';
        if (get_transient($transient)) {
            delete_transient($transient);
            return $reply;
        }

        $job             = new ExportJob();
        $job->core_backup = true;

        $success = (new ExportManager())->createSyncBackup($job);

        if (!$success && !empty($settings['block_on_failure'])) {
            return new \WP_Error(
                'deployguard_backup_failed',
                __('Auto-backup failed. Update aborted (configured in DeployGuard → Settings). Uncheck "Block update if backup fails" to allow updates without a backup.', 'deployguard')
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
        if (!array_key_exists('type', $hook_extra) || !array_key_exists('action', $hook_extra)) {
            error_log('[DeployGuard] upgrader hook_extra missing expected keys — payload shape may have changed: ' . wp_json_encode($hook_extra));
        }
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

        if (!$success && !empty($settings['block_on_failure'])) {
            return new \WP_Error(
                'deployguard_backup_failed',
                __('Auto-backup failed. Update aborted (configured in DeployGuard → Settings). Uncheck "Block update if backup fails" to allow updates without a backup.', 'deployguard')
            );
        }

        return $return;
    }
}
