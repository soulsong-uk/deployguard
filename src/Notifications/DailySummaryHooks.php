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
 * only reads deployguard_daily_summary (its own enabled/hour/last_sent_date)
 * and the accumulated log.
 */
class DailySummaryHooks
{
    const CRON_HOOK = 'deployguard_daily_summary_check';

    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'maybeSend']);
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
            $this->sendDigest($entries);
            delete_option(DailySummaryLog::OPTION);
        }
        // A quiet day (no entries) deliberately sends nothing — but still
        // records last_sent_date below, so this doesn't re-check (and
        // silently do nothing) every hour for the rest of the day.

        $settings['last_sent_date'] = $today;
        update_option('deployguard_daily_summary', $settings, false);
    }

    /**
     * @param array $entries DailySummaryLog entries: {time, type, line, backups}
     */
    private function sendDigest(array $entries): void
    {
        $to = UpdateNotificationHooks::resolveNotifyEmail();
        if ($to === '') {
            return;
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
                $html .= '<li>' . esc_html($item['line'] ?? '');
                if (!empty($item['backups'])) {
                    $html .= '<ul><li>' . implode('</li><li>', array_map('esc_html', $item['backups'])) . '</li></ul>';
                }
                $html .= '</li>';
            }
            return $html . '</ul>';
        };

        $body = '<p>' . esc_html__('Updates completed today:', 'deployguard') . '</p>'
              . $section(array_merge($groups['plugin'], $groups['theme']))
              . $section($groups['core']);

        $site = get_bloginfo('name') ?: get_site_url();
        // translators: %s is the site name (or URL, if no name is set).
        $subject = sprintf(__('[%s] Daily Update Summary', 'deployguard'), $site);
        $body   .= '<p><a href="' . esc_url(get_site_url()) . '">' . esc_html(get_site_url()) . '</a></p>'
                 . '<p>' . esc_html__('— DeployGuard', 'deployguard') . '</p>';

        add_filter('wp_mail_content_type', [$this, 'htmlMailContentType']);
        wp_mail($to, $subject, $body);
        remove_filter('wp_mail_content_type', [$this, 'htmlMailContentType']);
    }

    public function htmlMailContentType(): string
    {
        return 'text/html';
    }
}
