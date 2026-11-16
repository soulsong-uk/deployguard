<?php

namespace DeployGuard\Notifications;

use DeployGuard\Security\PluginIntegrityScanner;
use DeployGuard\Security\PluginQuarantine;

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
 *
 * Optional auto-quarantine (settings 'on_detect' => 'quarantine'): the hourly
 * cron moves every offender into PluginQuarantine itself and emails what it
 * moved instead of the scan report. Cron only — the manual "Scan Now" button
 * always stays report-and-decide (PluginIntegrityAjax calls maybeAlert()
 * directly), so a click on the Security tab never moves files by itself.
 */
class PluginIntegrityHooks
{
    const CRON_HOOK = 'deployguard_plugin_integrity_check';
    const OPTION    = 'deployguard_plugin_integrity';
    const REALERT_SECONDS = DAY_IN_SECONDS;
    const ON_DETECT_ALERT      = 'alert';
    const ON_DETECT_QUARANTINE = 'quarantine';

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
        if (($settings['on_detect'] ?? self::ON_DETECT_ALERT) === self::ON_DETECT_QUARANTINE) {
            $this->maybeQuarantine($offenders, $settings);
            return;
        }
        $this->maybeAlert($offenders, $settings);
    }

    /**
     * Auto-quarantine branch of maybeScan(). A successful quarantine is a
     * one-off event, so it always emails (no re-alert gating — the item is
     * gone, there's nothing left to nag about). An item that FAILED to move
     * is still live in wp-content/plugins/, so it's listed in the same email
     * as needing action, and while it stays stuck it falls back to
     * maybeAlert()'s change-or-24h gating (same last_alert_hash/time
     * bookkeeping, keyed on the failed set only) rather than emailing every
     * hour.
     *
     * @param array<int, array{slug:string, path:string, type:string}> $offenders
     */
    public function maybeQuarantine(array $offenders, array $settings): void
    {
        if (empty($offenders)) {
            $this->maybeAlert([], $settings); // clears the fingerprint, sends nothing
            return;
        }

        $quarantined = [];
        $failed      = [];
        foreach ($offenders as $o) {
            $error = null;
            $entry = PluginQuarantine::quarantine($o['slug'], $o['type'], $error);
            if ($entry !== null) {
                $quarantined[] = $entry;
            } else {
                $failed[] = $o + ['error' => (string) ($error ?? 'Could not quarantine that item.')];
            }
        }

        $failed_slugs = array_map(static fn(array $o): string => $o['slug'], $failed);
        sort($failed_slugs);
        $hash = md5(implode('|', $failed_slugs));

        $failed_gated = !empty($failed)
            && ($settings['last_alert_hash'] ?? '') === $hash
            && (time() - (int) ($settings['last_alert_time'] ?? 0)) < self::REALERT_SECONDS;
        if (empty($quarantined) && (empty($failed) || $failed_gated)) {
            return;
        }

        if (!$this->sendQuarantineNotice($quarantined, $failed)) {
            return;
        }

        if (empty($failed)) {
            unset($settings['last_alert_hash'], $settings['last_alert_time']);
        } else {
            $settings['last_alert_hash'] = $hash;
            $settings['last_alert_time'] = time();
        }
        update_option(self::OPTION, $settings, false);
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
        $to = $this->recipient();
        if ($to === '') {
            return false;
        }

        $site = get_bloginfo('name') ?: get_site_url();
        // translators: %s is the site name (or URL, if no name is set).
        $subject = sprintf(__('[%s] DeployGuard: possible hidden plugin detected', 'slnwp-deployguard'), $site);

        $body = '<p>' . esc_html(_n(
            'DeployGuard found an item in your plugins folder that WordPress itself does not recognize as a plugin — a common way malware hides itself from the Plugins screen.',
            'DeployGuard found items in your plugins folder that WordPress itself does not recognize as plugins — a common way malware hides itself from the Plugins screen.',
            count($offenders),
            'slnwp-deployguard'
        )) . '</p><ul>';
        foreach ($offenders as $o) {
            $body .= '<li><code>' . esc_html('wp-content/plugins/' . $o['slug']) . '</code></li>';
        }
        $body .= '</ul>'
            . '<p>' . esc_html__('Review and quarantine these from DeployGuard\'s Security tab before they can be exploited.', 'slnwp-deployguard') . '</p>'
            . '<p><a href="' . esc_url(admin_url('admin.php?page=deployguard-settings&tab=security')) . '">'
            . esc_html__('Open the Security tab', 'slnwp-deployguard') . '</a></p>'
            . '<p>' . esc_html__('— DeployGuard', 'slnwp-deployguard') . '</p>';

        return $this->sendHtmlMail($to, $subject, $body);
    }

    /**
     * @param array<int, array{id:string, original_slug:string, type:string, quarantine_path:string, quarantined_at:int}> $quarantined
     * @param array<int, array{slug:string, path:string, type:string, error:string}> $failed
     */
    private function sendQuarantineNotice(array $quarantined, array $failed): bool
    {
        $to = $this->recipient();
        if ($to === '') {
            return false;
        }

        $site = get_bloginfo('name') ?: get_site_url();
        if (!empty($quarantined)) {
            $subject = sprintf(
                // translators: 1: the site name (or URL, if no name is set). 2: number of items quarantined.
                _n('[%1$s] DeployGuard: %2$d hidden plugin item quarantined', '[%1$s] DeployGuard: %2$d hidden plugin items quarantined', count($quarantined), 'slnwp-deployguard'),
                $site,
                count($quarantined)
            );
        } else {
            // translators: %s is the site name (or URL, if no name is set).
            $subject = sprintf(__('[%s] DeployGuard: hidden plugin could not be quarantined', 'slnwp-deployguard'), $site);
        }

        $body = '';
        if (!empty($quarantined)) {
            $body .= '<p>' . esc_html(_n(
                'DeployGuard\'s hourly scan found an item in your plugins folder that WordPress itself does not recognize as a plugin — a common way malware hides itself from the Plugins screen — and automatically moved it into quarantine, where it can no longer run.',
                'DeployGuard\'s hourly scan found items in your plugins folder that WordPress itself does not recognize as plugins — a common way malware hides itself from the Plugins screen — and automatically moved them into quarantine, where they can no longer run.',
                count($quarantined),
                'slnwp-deployguard'
            )) . '</p><ul>';
            $format = get_option('date_format') . ' ' . get_option('time_format');
            foreach ($quarantined as $q) {
                $body .= '<li><code>' . esc_html('wp-content/plugins/' . $q['original_slug']) . '</code> — '
                    . esc_html(wp_date($format, (int) $q['quarantined_at'])) . '</li>';
            }
            $body .= '</ul>'
                . '<p>' . esc_html__('If one of these is a legitimate plugin (for example one with a damaged plugin header), restore it from the Quarantined Items list on DeployGuard\'s Security tab. Otherwise, permanently delete it there once you\'ve reviewed it.', 'slnwp-deployguard') . '</p>';
        }
        if (!empty($failed)) {
            $body .= '<p><strong>' . esc_html(_n(
                'This item could NOT be quarantined and is still in your plugins folder — action needed:',
                'These items could NOT be quarantined and are still in your plugins folder — action needed:',
                count($failed),
                'slnwp-deployguard'
            )) . '</strong></p><ul>';
            foreach ($failed as $f) {
                $body .= '<li><code>' . esc_html('wp-content/plugins/' . $f['slug']) . '</code> — ' . esc_html($f['error']) . '</li>';
            }
            $body .= '</ul>';
        }
        $body .= '<p><a href="' . esc_url(admin_url('admin.php?page=deployguard-settings&tab=security')) . '">'
            . esc_html__('Open the Security tab', 'slnwp-deployguard') . '</a></p>'
            . '<p>' . esc_html__('— DeployGuard', 'slnwp-deployguard') . '</p>';

        return $this->sendHtmlMail($to, $subject, $body);
    }

    /** Dedicated alert address if set and valid, else the site admin email; '' if neither is valid. */
    private function recipient(): string
    {
        $settings = (array) get_option(self::OPTION, []);
        $to = trim((string) ($settings['email'] ?? ''));
        if ($to === '' || !is_email($to)) {
            $to = (string) get_option('admin_email');
        }
        return is_email($to) ? $to : '';
    }

    private function sendHtmlMail(string $to, string $subject, string $body): bool
    {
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
