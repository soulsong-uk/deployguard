<?php

namespace DeployGuard\Admin\Ajax;

use DeployGuard\Notifications\PluginIntegrityHooks;
use DeployGuard\Security\PluginIntegrityScanner;
use DeployGuard\Security\PluginQuarantine;

defined('ABSPATH') || exit;

/**
 * AJAX surface for the Settings screen's Security tab: an on-demand scan
 * (mirroring PluginIntegrityHooks' own cron-driven one), and the
 * quarantine/restore/permanently-delete actions PluginQuarantine provides.
 *
 * quarantine()/restore()/deletePermanently() never trust a client-supplied
 * slug on its own — quarantine() re-runs a fresh scan and only proceeds if
 * the requested slug is genuinely present in that scan's own result, the
 * same defence-in-depth reasoning ExportAjax already applies to
 * options_keys/media_ids (never act on an ID the client names unless a
 * fresh, independent server-side check agrees it's a legitimate target).
 * restore()/deletePermanently() act on an internal quarantine ID, not a raw
 * path, for the same reason — see PluginQuarantine::list().
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class PluginIntegrityAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_scan_plugin_integrity',      [$this, 'ajax_scan']);
        add_action('wp_ajax_deployguard_quarantine_plugin',          [$this, 'ajax_quarantine']);
        add_action('wp_ajax_deployguard_restore_quarantined_plugin', [$this, 'ajax_restore']);
        add_action('wp_ajax_deployguard_delete_quarantined_plugin',  [$this, 'ajax_delete']);
        add_action('wp_ajax_deployguard_list_quarantined_plugins',   [$this, 'ajax_list_quarantined']);
    }

    /**
     * Manual "Scan Now" — runs the identical scan the hourly cron does, and
     * reuses PluginIntegrityHooks' own alert-gating logic so a manual scan
     * that finds something new still emails exactly once, rather than
     * either double-alerting or (if this used no gating at all) spamming on
     * every repeated click.
     */
    public function ajax_scan(): void
    {
        AjaxGuard::verify();

        $offenders = PluginIntegrityScanner::scan();

        $settings = (array) get_option(PluginIntegrityHooks::OPTION, []);
        (new PluginIntegrityHooks())->maybeAlert($offenders, $settings);

        wp_send_json_success(['offenders' => $offenders]);
    }

    public function ajax_quarantine(): void
    {
        AjaxGuard::verify('delete_plugins');

        $slug = sanitize_text_field((string) ($_POST['slug'] ?? ''));
        if ($slug === '') {
            wp_send_json_error(['message' => 'Missing slug.'], 400);
        }

        // Re-derive the type from a FRESH scan rather than trusting the
        // client's own claim of 'directory' vs 'file' — the slug's presence
        // here is also what proves it's a genuine current offender, not
        // just a plausible-looking plugin folder name.
        $match = null;
        foreach (PluginIntegrityScanner::scan() as $offender) {
            if ($offender['slug'] === $slug) {
                $match = $offender;
                break;
            }
        }
        if ($match === null) {
            wp_send_json_error(['message' => 'That item is no longer flagged by a fresh scan.'], 404);
        }

        $error = null;
        $entry = PluginQuarantine::quarantine($match['slug'], $match['type'], $error);
        if ($entry === null) {
            wp_send_json_error(['message' => $error ?? 'Could not quarantine that item.'], 500);
        }

        wp_send_json_success(['entry' => $entry]);
    }

    public function ajax_restore(): void
    {
        AjaxGuard::verify('delete_plugins');

        $id = sanitize_text_field((string) ($_POST['id'] ?? ''));
        if ($id === '') {
            wp_send_json_error(['message' => 'Missing id.'], 400);
        }

        $error = null;
        if (!PluginQuarantine::restore($id, $error)) {
            wp_send_json_error(['message' => $error ?? 'Could not restore that item.'], 400);
        }

        wp_send_json_success();
    }

    public function ajax_delete(): void
    {
        AjaxGuard::verify('delete_plugins');

        $id = sanitize_text_field((string) ($_POST['id'] ?? ''));
        if ($id === '' || !PluginQuarantine::permanentlyDelete($id)) {
            wp_send_json_error(['message' => 'Could not delete that item.'], 400);
        }

        wp_send_json_success();
    }

    public function ajax_list_quarantined(): void
    {
        AjaxGuard::verify();

        wp_send_json_success(['items' => array_values(PluginQuarantine::list())]);
    }
}
