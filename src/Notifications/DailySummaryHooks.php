<?php

namespace DeployGuard\Notifications;

defined('ABSPATH') || exit;

/**
 * Hourly cron backstop that sends one "Daily Summary" digest email per day —
 * mirrors ImportCleanupHooks' exact shape (a CRON_HOOK constant, register()
 * hooking it, one public method doing the work) since an hourly check-and-see
 * is this codebase's established way to get an approximately-fixed-time daily
 * action without relying on WordPress's own imprecise native 'daily' cron
 * schedule (which fires roughly every 24h from whenever it was first
 * scheduled, with no control over which hour that lands on).
 *
 * Entirely independent of UpdateNotificationHooks' instant per-event email
 * settings (notify_core/notify_plugins_themes/scope) — see
 * DailySummaryLog::append()'s call site in UpdateNotificationHooks::maybeNotify(),
 * which logs every completed update regardless of those settings. This class
 * only reads deployguard_daily_summary (its own enabled/hour/last_sent_date/
 * replace_default_emails) and the accumulated log.
 *
 * deployguard_daily_summary['replace_default_emails'] optionally suppresses
 * WordPress's own native per-update auto_*_update_send_email — mirroring
 * UpdateNotificationHooks' identical suppression of the same three filters
 * for its instant-email settings, but gated on DailySummaryLog::wasAppended()
 * instead of "our own email was sent this request" (this class doesn't send
 * per-event at all — it only ever sends once a day). Both classes' filter
 * callbacks can coexist safely on the same hooks: each one only turns a
 * truthy $send into false, and passes an already-false $send straight
 * through, so it doesn't matter which one runs first.
 */
class DailySummaryHooks
{
    const CRON_HOOK = 'deployguard_daily_summary_check';

    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'maybeSend']);

        add_filter('auto_core_update_send_email', [$this, 'maybeSuppressCoreEmail']);
        add_filter('auto_plugin_update_send_email', [$this, 'maybeSuppressPluginsThemesEmail']);
        add_filter('auto_theme_update_send_email', [$this, 'maybeSuppressPluginsThemesEmail']);
    }

    /**
     * @param mixed $send
     * @return mixed
     */
    public function maybeSuppressCoreEmail($send)
    {
        if (!$send || !$this->replaceDefaultEmailsEnabled()) {
            return $send;
        }
        return DailySummaryLog::wasAppended('core') ? false : $send;
    }

    /**
     * @param mixed $send
     * @return mixed
     */
    public function maybeSuppressPluginsThemesEmail($send)
    {
        if (!$send || !$this->replaceDefaultEmailsEnabled()) {
            return $send;
        }
        // auto_plugin_update_send_email and auto_theme_update_send_email are
        // two separate filters/hooks, each fired only for its own type — so
        // this checks BOTH log types rather than picking one, and each
        // filter callback only ever suppresses its own corresponding native
        // email regardless of which type actually matched.
        return (DailySummaryLog::wasAppended('plugin') || DailySummaryLog::wasAppended('theme')) ? false : $send;
    }

    private function replaceDefaultEmailsEnabled(): bool
    {
        $settings = (array) get_option('deployguard_daily_summary', []);
        return !empty($settings['enabled']) && !empty($settings['replace_default_emails']);
    }

    public function maybeSend(): void
    {
        $settings = (array) get_option('deployguard_daily_summary', []);
        if (empty($settings['enabled'])) {
            return;
        }

        // Site timezone (not UTC) — "send around 6am" is a wall-clock concept
        // from the admin's point of view, not a UTC-offset one.
        $today = current_time('Y-m-d');
        if (($settings['last_sent_date'] ?? '') === $today) {
            return; // already handled today, whether or not anything was sent
        }

        $hour = max(0, min(23, (int) ($settings['hour'] ?? 6)));
        if ((int) current_time('G') < $hour) {
            return; // not yet the configured hour
        }

        $entries = (array) get_option(DailySummaryLog::OPTION, []);
        if (!empty($entries)) {
            if (!$this->sendDigest($entries)) {
                // Deliberately do NOT stamp last_sent_date below — an empty
                // resolved recipient or a failed wp_mail() previously still
                // deleted the log unconditionally, silently losing the day's
                // whole digest. Leaving last_sent_date untouched means the
                // next hourly cron tick (still same day, since we're already
                // past the configured hour) retries automatically instead of
                // waiting until tomorrow — an admin who fixes a broken mail
                // setup mid-day gets today's digest on the very next check
                // rather than losing it entirely.
                return;
            }
            delete_option(DailySummaryLog::OPTION);
        }
        // A quiet day (no entries) deliberately sends nothing — but still
        // records last_sent_date below, so this doesn't re-check (and
        // silently do nothing) every hour for the rest of the day.

        $settings['last_sent_date'] = $today;
        update_option('deployguard_daily_summary', $settings, false);
    }

    /**
     * @param  array $entries DailySummaryLog entries: {time, type, line, backups}
     * @return bool  Whether the digest was actually sent — false on an empty
     *               resolved recipient or a failed wp_mail() call. The caller
     *               (maybeSend()) uses this to decide whether it's safe to
     *               clear the log/stamp last_sent_date.
     */
    private function sendDigest(array $entries): bool
    {
        $to = UpdateNotificationHooks::resolveNotifyEmail();
        if ($to === '') {
            return false;
        }

        $groups = [
            'plugin' => [],
            'theme'  => [],
            'core'   => [],
        ];
        foreach ($entries as $entry) {
            $type = $entry['type'] ?? '';
            if (isset($groups[$type])) {
                $groups[$type][] = $entry;
            }
        }

        $section = function (array $items): string {
            if (empty($items)) {
                return '';
            }
            $html = '<ul>';
            foreach ($items as $item) {
                $html .= '<li><strong>' . esc_html($item['line'] ?? '') . '</strong>';
                if (!empty($item['backups'])) {
                    $html .= '<ul><li>' . implode('</li><li>', array_map('esc_html', $item['backups'])) . '</li></ul>';
                }
                $html .= '</li>';
            }
            return $html . '</ul>';
        };

        $body = '<p>' . esc_html__('Updates completed today:', 'slnwp-deployguard') . '</p>'
              . $section(array_merge($groups['plugin'], $groups['theme']))
              . $section($groups['core']);

        $site = get_bloginfo('name') ?: get_site_url();
        // translators: %s is the site name (or URL, if no name is set).
        $subject = sprintf(__('[%s] Daily Update Summary', 'slnwp-deployguard'), $site);
        $body   .= '<p><a href="' . esc_url(get_site_url()) . '">' . esc_html(get_site_url()) . '</a></p>'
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
}
