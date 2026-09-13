<?php

namespace DeployGuard\Notifications;

use DeployGuard\Security\PluginIntegrityScanner;

defined('ABSPATH') || exit;

/**
 * Hourly cron that runs PluginIntegrityScanner and emails an alert when it
 * finds a plugin-directory entry WordPress itself can't see — see that
 * class's own docblock for what that means and why it matters. Scanning
 * itself (a scandir() plus a get_plugins() diff) is cheap enough to run
 * every hour, unlike DailySummaryHooks' once-a-day digest pattern; this
 * class's own gating is about EMAIL frequency, not scan frequency, since
 * fast detection is the entire point of a hidden-malware check.
 *
 * Re-alerts once when the offending set actually changes (a new item
 * appears, or one disappears — worth knowing either way), and otherwise at
 * most once every 24h for the same unresolved set, rather than emailing
 * every single hour for a problem the admin hasn't acted on yet.
 */
class PluginIntegrityHooks
{
    const CRON_HOOK = 'deployguard_plugin_integrity_check';
    const OPTION    = 'deployguard_plugin_integrity';
    const REALERT_SECONDS = DAY_IN_SECONDS;

    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'maybeScan']);
    }

    public function maybeScan(): void
    {
        $settings = (array) get_option(self::OPTION, []);
        if (empty($settings['enabled'])) {
            return;
        }

        $offenders = PluginIntegrityScanner::scan();
        $this->maybeAlert($offenders, $settings);
    }

    /**
     * Split out from maybeScan() so the manual "Scan Now" button (Ajax) can
     * reuse the exact same alert-gating logic instead of a second, possibly-
     * diverging copy — see PluginIntegrityAjax::ajax_scan_now().
     *
     * @param array<int, array{slug:string, path:string, type:string}> $offenders
     */
    public function maybeAlert(array $offenders, array $settings): void
    {
        $slugs = array_map(static fn(array $o): string => $o['slug'], $offenders);
        sort($slugs);
        $hash = md5(implode('|', $slugs));

        if (empty($offenders)) {
            // Resolved (or never was a problem) — clear the fingerprint so a
            // FUTURE recurrence (even an identical one) always alerts again,
            // rather than staying silently suppressed forever because it
            // happens to match a hash from before it was fixed.
            if (($settings['last_alert_hash'] ?? '') !== '') {
                unset($settings['last_alert_hash'], $settings['last_alert_time']);
                update_option(self::OPTION, $settings, false);
            }
            return;
        }

        $same_as_last = ($settings['last_alert_hash'] ?? '') === $hash;
        $last_time    = (int) ($settings['last_alert_time'] ?? 0);
        if ($same_as_last && (time() - $last_time) < self::REALERT_SECONDS) {
            return;
        }

        if ($this->sendAlert($offenders)) {
            $settings['last_alert_hash'] = $hash;
            $settings['last_alert_time'] = time();
            update_option(self::OPTION, $settings, false);
        }
    }

    /**
     * @param array<int, array{slug:string, path:string, type:string}> $offenders
     */
    private function sendAlert(array $offenders): bool
    {
        $settings = (array) get_option(self::OPTION, []);
        $to = trim((string) ($settings['email'] ?? ''));
        if ($to === '' || !is_email($to)) {
            $to = (string) get_option('admin_email');
        }
        if (!is_email($to)) {
            return false;
        }

        $site = get_bloginfo('name') ?: get_site_url();
        // translators: %s is the site name (or URL, if no name is set).
        $subject = sprintf(__('[%s] DeployGuard: possible hidden plugin detected', 'deployguard'), $site);

        $body = '<p>' . esc_html(_n(
            'DeployGuard found an item in your plugins folder that WordPress itself does not recognize as a plugin — a common way malware hides itself from the Plugins screen.',
            'DeployGuard found items in your plugins folder that WordPress itself does not recognize as plugins — a common way malware hides itself from the Plugins screen.',
            count($offenders),
            'deployguard'
        )) . '</p><ul>';
        foreach ($offenders as $o) {
            $body .= '<li><code>' . esc_html('wp-content/plugins/' . $o['slug']) . '</code></li>';
        }
        $body .= '</ul>'
            . '<p>' . esc_html__('Review and quarantine these from DeployGuard\'s Security tab before they can be exploited.', 'deployguard') . '</p>'
            . '<p><a href="' . esc_url(admin_url('admin.php?page=deployguard-settings&tab=security')) . '">'
            . esc_html__('Open the Security tab', 'deployguard') . '</a></p>'
            . '<p>' . esc_html__('— DeployGuard', 'deployguard') . '</p>';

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
