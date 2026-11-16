<?php

namespace DeployGuard\Notifications;

defined('ABSPATH') || exit;

use DeployGuard\AutoBackup\AutoBackupHooks;

/**
 * Emails the site admin (or a configured address) a summary whenever WordPress
 * finishes updating a plugin, theme, or core — whether triggered manually from
 * wp-admin, via Safe Update, or by WordPress's own background auto-updater.
 * The deployguard_update_notify['scope'] setting narrows this to only the latter
 * ('auto_only') — see isAutomaticUpdate().
 *
 * Core notifications default OFF: WordPress already emails the admin natively
 * for background core updates (WP_Automatic_Updater::send_email(), since 3.7),
 * so this only adds value for a site that's disabled or never receives that
 * native email. Plugins & Themes has no such native equivalent and defaults on.
 *
 * When notify_core/notify_plugins_themes IS enabled AND this class's own
 * replacement email has actually been sent this request, this also suppresses
 * WordPress's own native auto-update email for that same type
 * (auto_core_update_send_email / auto_plugin_update_send_email /
 * auto_theme_update_send_email — see maybeSuppressCoreEmail()/
 * maybeSuppressPluginsThemesEmail(), and $sent_plugins_themes_email/
 * $sent_core_email's own docblock) to avoid sending two emails for the same
 * event. Suppression is NOT unconditional on the setting alone — several
 * legitimate bail-out paths in maybeNotify() (an unrecognized hook_extra
 * payload shape, isAutomaticUpdate() failing closed) mean our own email can
 * genuinely not fire for a real update; native's email is the fallback in
 * that case, never silenced alongside ours. Trade-off, surfaced as a warning
 * on the settings page: our own email doesn't distinguish success from
 * failure per item (see below), while WP's native core email specifically
 * calls out failures — suppressing it loses that detail.
 *
 * Hooks upgrader_process_complete for the actual notification, since that's
 * the point at which we know what happened — but ALSO hooks the same
 * upgrader_pre_install/upgrader_pre_download points AutoBackupHooks uses,
 * purely to snapshot each item's pre-update version, so the email can show
 * "1.2.0 → 1.3.0" rather than just the new version. This can't be done from
 * upgrader_process_complete alone: by then the old version is gone from disk,
 * and worse, get_plugins()/wp_get_theme() are themselves cached (wp_cache
 * group 'plugins', and WP_Theme's own 'themes' cache) — if anything earlier
 * in the same request already called them (e.g. AutoUpdateHooks's pre-update
 * version check, hooked to WordPress's per-item plugin/theme auto-update filters, which fire
 * before the file swap), a naive post-update read here would silently return
 * that stale pre-update data instead of the new version. Both caches are
 * force-cleared before the post-update read to guard against exactly that.
 *
 * Deliberately does not attempt to distinguish success from failure per item
 * within a bulk batch — WP_Upgrader's per-item result data isn't reliably
 * exposed through this hook without relying on Skin internals that are even
 * less stable than the hook_extra shape itself. This reports "an update ran"
 * rather than guaranteeing every listed item fully succeeded — a reasonable
 * trade-off for a notification feature (unlike AutoBackupHooks, nothing here
 * blocks or depends on this being perfectly accurate).
 *
 * Also lists the filename(s) of any Auto-backup package(s) created for this
 * same update run (see captureBackupFile()) — this is the one piece of
 * information neither WordPress's native email nor a bare "updated" message
 * provides, telling the admin exactly where their safety net is.
 *
 * Every completed update is ALSO logged to DailySummaryLog (see
 * maybeNotify()), independent of notify_core/notify_plugins_themes/scope —
 * DailySummaryHooks' own daily digest is a separate opt-in channel that keeps
 * working even when the instant per-event settings above are configured to
 * suppress everything.
 *
 * The one error_log() call (an unrecognized upgrader_process_complete
 * payload shape) is deliberately NOT WP_DEBUG-gated, unlike this codebase's
 * usual convention — it marks the one bail-out path in maybeNotify() that
 * can leave BOTH this plugin's own email and WordPress's native one silent
 * for the same real update (see $sent_plugins_themes_email's own docblock),
 * so it needs to leave a trace even on a production site with WP_DEBUG off.
 */
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log
class UpdateNotificationHooks
{
    /** @var array<string,string> plugin file => pre-update version */
    private array $old_plugin_versions = [];

    /** @var array<string,string> theme slug => pre-update version */
    private array $old_theme_versions = [];

    private ?string $old_core_version = null;

    /** @var string[] backup package filenames created during this request */
    private array $backup_files = [];

    /**
     * Whether OUR OWN replacement notification was actually SENT (not just
     * attempted — sendEmail() itself can still bail on an unresolvable
     * recipient or a failed wp_mail()) for a plugin/theme or core update
     * this request. maybeSuppressPluginsThemesEmail()/maybeSuppressCoreEmail()
     * only suppress WordPress's native auto-update email once the
     * corresponding flag here is true — maybeNotify() has several legitimate
     * bail-out paths of its own (an unrecognized hook_extra payload shape,
     * isAutomaticUpdate() failing closed if WP's undocumented internals
     * change) that would otherwise leave BOTH emails silent for the same
     * real update: WP's native one suppressed on the strength of a setting
     * alone, ours never actually sent. WP's own auto_*_update_send_email
     * filters reliably fire once per type, AFTER every item of that type has
     * already run through upgrader_process_complete (WP_Automatic_Updater::run()
     * processes all items first, then calls send_email() once at the very
     * end) — so by the time these filters run, this request's own send
     * attempts for that type are already fully resolved.
     */
    private bool $sent_plugins_themes_email = false;
    private bool $sent_core_email           = false;

    public function register(): void
    {
        add_filter('upgrader_pre_install',  [$this, 'capturePreInstallVersion'],      20, 2);
        add_filter('upgrader_pre_download', [$this, 'capturePreDownloadCoreVersion'], 20, 4);
        add_action('upgrader_process_complete', [$this, 'maybeNotify'], 10, 2);

        // When our own email is configured to cover a given update type, suppress
        // WordPress's native auto-update email for that same type to avoid sending
        // two emails for the same event. These filters only ever fire for WP's own
        // silent/background auto-updater, so no 'scope' check is needed here — unlike
        // our email, WP's native one has no manual-update path to conflict with.
        add_filter('auto_core_update_send_email', [$this, 'maybeSuppressCoreEmail']);
        add_filter('auto_plugin_update_send_email', [$this, 'maybeSuppressPluginsThemesEmail']);
        add_filter('auto_theme_update_send_email', [$this, 'maybeSuppressPluginsThemesEmail']);

        add_action('deployguard_backup_created', [$this, 'captureBackupFile'], 10, 1);
    }

    /**
     * Fired by ExportManager::createSyncBackup() (via AutoBackupHooks) the
     * moment a backup package is written — strictly before upgrader_process_complete,
     * so by the time maybeNotify() runs, every backup created during this
     * update has already been recorded here.
     */
    public function captureBackupFile(string $zip_name): void
    {
        $this->backup_files[] = $zip_name;
    }

    /**
     * @param mixed $send
     * @return mixed
     */
    public function maybeSuppressCoreEmail($send)
    {
        if (!$send) {
            return $send;
        }
        $settings = (array) get_option('deployguard_update_notify', []);
        if (!($settings['notify_core'] ?? false)) {
            return $send;
        }
        // Only suppress once OUR OWN replacement is genuinely guaranteed to
        // have been sent this request — see $sent_core_email's own docblock.
        return $this->sent_core_email ? false : $send;
    }

    /**
     * @param mixed $send
     * @return mixed
     */
    public function maybeSuppressPluginsThemesEmail($send)
    {
        if (!$send) {
            return $send;
        }
        $settings = (array) get_option('deployguard_update_notify', []);
        if (!($settings['notify_plugins_themes'] ?? true)) {
            return $send;
        }
        // Only suppress once OUR OWN replacement is genuinely guaranteed to
        // have been sent this request — see $sent_plugins_themes_email's own docblock.
        return $this->sent_plugins_themes_email ? false : $send;
    }

    /**
     * Snapshots a plugin/theme's pre-update version just before it's installed.
     * Priority 20 (after AutoBackupHooks' priority 1) purely so this reads as
     * "runs after the backup logic" — this never modifies $return, so the
     * actual order doesn't affect correctness either way.
     *
     * The type comes from AutoBackupHooks::classify(), not $hook_extra['type']:
     * every manual update ("Update now", bulk, update-core.php) sends only
     * 'plugin'/'theme' with no type, so reading the key directly left the old
     * version out of the email for all of them (audit P4-L1).
     *
     * @param mixed $return
     * @param array $hook_extra
     * @return mixed $return, unchanged — this only observes.
     */
    public function capturePreInstallVersion($return, array $hook_extra)
    {
        $type = AutoBackupHooks::classify($hook_extra)['type'];

        if ($type === 'plugin') {
            $file = $hook_extra['plugin'] ?? '';
            if ($file !== '' && !isset($this->old_plugin_versions[$file])) {
                if (!function_exists('get_plugins')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                $all = get_plugins();
                $this->old_plugin_versions[$file] = $all[$file]['Version'] ?? '';
            }
        } elseif ($type === 'theme') {
            $slug = $hook_extra['theme'] ?? '';
            if ($slug !== '' && !isset($this->old_theme_versions[$slug])) {
                $theme = wp_get_theme($slug);
                $this->old_theme_versions[$slug] = $theme->exists() ? $theme->get('Version') : '';
            }
        }

        return $return;
    }

    /**
     * Snapshots the pre-update core version. Core has no per-item
     * upgrader_pre_install (Core_Upgrader bypasses install_package — see
     * AutoBackupHooks::maybeBackupCore()'s docblock), so this mirrors that
     * class's choice of upgrader_pre_download instead. Core_Upgrader sends no
     * hook_extra at all, so — like maybeBackupCore() — the core update is
     * recognised by the upgrader object (audit P4-L1).
     *
     * @param mixed  $reply
     * @param string $package
     * @param mixed  $upgrader
     * @param array  $hook_extra
     * @return mixed $reply, unchanged — this only observes.
     */
    public function capturePreDownloadCoreVersion($reply, $package, $upgrader, array $hook_extra)
    {
        $is_core = (class_exists('\Core_Upgrader', false) && $upgrader instanceof \Core_Upgrader)
            || ($hook_extra['type'] ?? '') === 'core';
        if ($is_core && $this->old_core_version === null) {
            $this->old_core_version = (string) get_bloginfo('version');
        }
        return $reply;
    }

    /**
     * @param mixed $upgrader   WP_Upgrader instance — ->skin identifies the trigger
     *                          (Automatic_Upgrader_Skin for WordPress's own background
     *                          auto-updater; anything else — Plugin_Upgrader_Skin,
     *                          Bulk_*_Upgrader_Skin, or this plugin's own
     *                          WP_Ajax_Upgrader_Skin-based Safe Update — is a deliberate,
     *                          human-triggered update).
     * @param array $hook_extra Upgrader context: action, type, plugin(s)/theme(s).
     */
    public function maybeNotify($upgrader, array $hook_extra): void
    {
        // Snapshot-and-clear immediately, before EVERY early return below —
        // including the action!=='update' one right after. WordPress's
        // background auto-updater processes multiple plugins/themes
        // sequentially within ONE PHP request — each item runs its own
        // upgrader_pre_install (which fires deployguard_backup_created ->
        // captureBackupFile()) followed by its own upgrader_process_complete.
        // $this->backup_files is a single instance property shared across all
        // of them; without resetting it here, it keeps accumulating across
        // every item in the run, so the LAST item's email would list every
        // earlier item's backup too. Cleared unconditionally — even when this
        // item's own notification ends up suppressed below, or this call is
        // for a non-'update' action entirely (e.g. a Reinstall's 'install'
        // action) — so a later, unrelated update's email in the same request
        // can never be contaminated by this one's leftover filenames. Not
        // reachable today (no code path runs both a non-'update' action and a
        // real 'update' action in one request), but a latent trap otherwise.
        $backup_files        = $this->backup_files;
        $this->backup_files  = [];

        if (($hook_extra['action'] ?? '') !== 'update') {
            return;
        }

        // Lines are resolved BEFORE any settings gate below — Daily Summary
        // (DailySummaryLog::append()) needs every completed update regardless
        // of the instant-email settings, since it's designed to keep working
        // even when those are configured to suppress instant emails entirely.
        $type  = $hook_extra['type'] ?? '';
        $lines = [];

        if ($type === 'plugin' || $type === 'theme') {
            $lines = $type === 'plugin' ? $this->pluginLines($hook_extra) : $this->themeLines($hook_extra);
        } elseif ($type === 'core') {
            $lines[] = $this->coreLine();
        }

        if (empty($lines)) {
            // Deliberately NOT WP_DEBUG-gated, unlike this class's other
            // diagnostic logging — this specific bail-out is exactly the
            // scenario that can leave BOTH our own email AND WordPress's
            // native one silent for a real update (see $sent_plugins_themes_email's
            // own docblock): if this ever fires on a real WP release without
            // WP_DEBUG enabled (the vast majority of production sites), it
            // needs to leave a trace, or the break goes completely unnoticed.
            if (in_array($type, ['plugin', 'theme'], true)) {
                error_log('[DeployGuard] upgrader_process_complete: type=' . $type . ' but no items resolved from hook_extra — payload shape may have changed: ' . wp_json_encode($hook_extra));
            }
            return;
        }

        // No-op internally if Daily Summary is disabled (DailySummaryLog::isEnabled()).
        DailySummaryLog::append($type, $lines, $backup_files);

        $settings = (array) get_option('deployguard_update_notify', []);

        $scope = $settings['scope'] ?? 'auto_only';
        if ($scope === 'auto_only' && !$this->isAutomaticUpdate($upgrader)) {
            return;
        }

        if ($type === 'plugin' || $type === 'theme') {
            if (!($settings['notify_plugins_themes'] ?? true)) {
                return;
            }
        } elseif ($type === 'core') {
            if (!($settings['notify_core'] ?? false)) {
                return;
            }
        }

        if ($this->sendEmail($lines, $settings, $backup_files)) {
            if ($type === 'plugin' || $type === 'theme') {
                $this->sent_plugins_themes_email = true;
            } elseif ($type === 'core') {
                $this->sent_core_email = true;
            }
        }
    }

    /**
     * True only for WordPress's own silent/background auto-updater
     * (WP_Automatic_Updater::update(), typically WP-Cron), which always
     * instantiates its upgraders with an Automatic_Upgrader_Skin — an internal,
     * undocumented core class (see CLAUDE.md forward-compatibility watch list),
     * so this fails closed (treated as NOT automatic) if it's ever missing or
     * the upgrader has no ->skin, rather than risk over-firing "auto only"
     * notifications for what might actually be a manual update.
     *
     * WP_Ajax_Upgrader_Skin must be ruled out explicitly: core declares it as a
     * SUBCLASS of Automatic_Upgrader_Skin, and it's what the Plugins screen's
     * "Update now" link and Safe Update use, so a bare instanceof counts those
     * manual updates as automatic.
     */
    private function isAutomaticUpdate($upgrader): bool
    {
        if (!class_exists('Automatic_Upgrader_Skin') || !isset($upgrader->skin)) {
            return false;
        }
        return $upgrader->skin instanceof \Automatic_Upgrader_Skin
            && !($upgrader->skin instanceof \WP_Ajax_Upgrader_Skin);
    }

    private function pluginLines(array $hook_extra): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        // get_plugins() caches its scan in wp_cache group 'plugins' — force a fresh
        // read, since anything earlier in this request (e.g. AutoUpdateHooks's
        // pre-update version check) may have already cached the pre-update data.
        wp_cache_delete('plugins', 'plugins');
        $all = get_plugins();

        $files = (!empty($hook_extra['plugins']) && is_array($hook_extra['plugins']))
            ? $hook_extra['plugins']
            : array_filter([$hook_extra['plugin'] ?? '']);

        $lines = [];
        foreach ($files as $file) {
            $name = $all[$file]['Name']    ?? $file;
            $new  = $all[$file]['Version'] ?? '';
            $old  = $this->old_plugin_versions[$file] ?? '';
            // translators: %1$s is the plugin name, %2$s is the version-change suffix (e.g. "(1.2.0 → 1.3.0)"), see versionSuffix().
            $lines[] = trim(sprintf(__('Plugin: %1$s %2$s', 'slnwp-deployguard'), $name, $this->versionSuffix($old, $new)));
        }
        return $lines;
    }

    private function themeLines(array $hook_extra): array
    {
        $slugs = (!empty($hook_extra['themes']) && is_array($hook_extra['themes']))
            ? $hook_extra['themes']
            : array_filter([$hook_extra['theme'] ?? '']);

        // WP_Theme caches header data too (its own 'themes' cache group) — force a
        // fresh read for the same reason as get_plugins() above. Cheap relative to
        // the update that just ran; $clear_update_cache=false since we're not
        // trying to touch WP's own update-checking transient here.
        if (!empty($slugs)) {
            wp_clean_themes_cache(false);
        }

        $lines = [];
        foreach ($slugs as $slug) {
            $theme = wp_get_theme($slug);
            $name  = $theme->exists() ? $theme->get('Name') : $slug;
            $new   = $theme->exists() ? $theme->get('Version') : '';
            $old   = $this->old_theme_versions[$slug] ?? '';
            // translators: %1$s is the theme name, %2$s is the version-change suffix (e.g. "(1.2.0 → 1.3.0)"), see versionSuffix().
            $lines[] = trim(sprintf(__('Theme: %1$s %2$s', 'slnwp-deployguard'), $name, $this->versionSuffix($old, $new)));
        }
        return $lines;
    }

    private function coreLine(): string
    {
        $new = $this->installedCoreVersion();
        $old = $this->old_core_version ?? '';
        // translators: %s is the version-change suffix (e.g. "(1.2.0 → 1.3.0)"), see versionSuffix().
        return trim(sprintf(__('WordPress Core %s', 'slnwp-deployguard'), $this->versionSuffix($old, $new)));
    }

    /**
     * The WordPress version now on disk. update_core() never updates the
     * global $wp_version, so get_bloginfo('version') still returns the OLD
     * version for the rest of the request that ran the update — the email
     * said "(now <old version>)". Reads version.php the way Core_Upgrader
     * itself does; falls back to get_bloginfo() if it can't.
     */
    private function installedCoreVersion(): string
    {
        $file = defined('WPINC') ? ABSPATH . WPINC . '/version.php' : '';
        if ($file !== '' && is_readable($file)) {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be restricted by opcache.restrict_api; a stale read only falls back to the old text.
            }
            $wp_version = '';
            require $file; // sets $wp_version locally
            if (is_string($wp_version) && $wp_version !== '') {
                return $wp_version;
            }
        }
        return (string) get_bloginfo('version');
    }

    /**
     * "(1.2.0 → 1.3.0)" when both the pre-update version is known and differs
     * from the current one, "(now 1.3.0)" when only the new version is known
     * (or they're unexpectedly identical), or "" if even that isn't available.
     */
    private function versionSuffix(string $old, string $new): string
    {
        if ($old !== '' && $new !== '' && $old !== $new) {
            // translators: %1$s is the version before the update, %2$s is the version after.
            return sprintf(__('(%1$s → %2$s)', 'slnwp-deployguard'), $old, $new);
        }
        if ($new !== '') {
            // translators: %s is the version now installed.
            return sprintf(__('(now %s)', 'slnwp-deployguard'), $new);
        }
        return '';
    }

    /**
     * Sent as HTML (see htmlMailContentType()) since the custom heading setting
     * allows arbitrary HTML — mixing that with a plain-text body would render
     * literal tags in most mail clients, so the whole email is built as HTML
     * for consistency. $lines/backup filenames are still plain strings, escaped
     * here; only the admin-supplied heading is trusted as-is (already sanitized
     * with wp_kses_post() on save — see SettingsAdmin::saveUpdateNotify()).
     *
     * @param string[] $backup_files Only the backup(s) created for THIS item
     *                               (see maybeNotify()'s snapshot-and-clear) —
     *                               never read from $this->backup_files
     *                               directly, to avoid re-introducing the
     *                               cross-item accumulation bug this replaced.
     * @return bool Whether the email was actually sent — false on an
     *              unresolvable recipient or a failed wp_mail() call. The
     *              caller (maybeNotify()) uses this to decide whether
     *              suppressing WordPress's native auto-update email is
     *              actually safe (see $sent_plugins_themes_email's own docblock).
     */
    private function sendEmail(array $lines, array $settings, array $backup_files): bool
    {
        $to = self::resolveNotifyEmail();
        if ($to === '') {
            return false;
        }

        $custom  = trim((string) ($settings['heading_text'] ?? ''));
        $heading = $custom !== '' ? $custom : '<p>' . esc_html__('The following were updated:', 'slnwp-deployguard') . '</p>';

        $items_html = '<ul><li>' . implode('</li><li>', array_map('esc_html', $lines)) . '</li></ul>';

        $backup_html = '';
        if (!empty($backup_files)) {
            $backup_html = '<p>' . esc_html__('Backup package(s) created for this update:', 'slnwp-deployguard') . '</p>'
                . '<ul><li>' . implode('</li><li>', array_map('esc_html', $backup_files)) . '</li></ul>';
        }

        $site    = get_bloginfo('name') ?: get_site_url();
        // translators: %s is the site name (or URL, if no name is set).
        $subject = sprintf(__('[%s] Updates completed', 'slnwp-deployguard'), $site);
        $body    = $heading . $items_html . $backup_html
                 . '<p><a href="' . esc_url(get_site_url()) . '">' . esc_html(get_site_url()) . '</a></p>'
                 . '<p>' . esc_html__('— DeployGuard', 'slnwp-deployguard') . '</p>';

        add_filter('wp_mail_content_type', [$this, 'htmlMailContentType']);
        $sent = wp_mail($to, $subject, $body);
        remove_filter('wp_mail_content_type', [$this, 'htmlMailContentType']);

        return $sent;
    }

    public function htmlMailContentType(): string
    {
        return 'text/html';
    }

    /**
     * The destination address for both the instant per-update email
     * (sendEmail()) and DailySummaryHooks' digest — a single shared source of
     * truth so the two channels can never disagree about where notifications
     * go. Falls back to admin_email when deployguard_update_notify['email']
     * is blank or invalid; returns '' only if even admin_email isn't a valid
     * address (callers treat that as "don't send").
     */
    public static function resolveNotifyEmail(): string
    {
        $settings = (array) get_option('deployguard_update_notify', []);
        $to = trim((string) ($settings['email'] ?? ''));
        if ($to === '' || !is_email($to)) {
            $to = (string) get_option('admin_email');
        }
        return is_email($to) ? $to : '';
    }
}
