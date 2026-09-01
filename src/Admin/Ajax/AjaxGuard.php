<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

/**
 * Single nonce+capability gate for every `deployguard_ajax`-nonced endpoint —
 * previously a private verifyNonce() copy-pasted across 6 AJAX handler
 * classes plus inline duplicates in ThumbnailRegenAjax and SettingsAdmin,
 * meaning a future change to the auth invariant (a capability change, a
 * nonce-lifetime tweak) had 10 places to miss one.
 *
 * Two entry points, matching the two response shapes real call sites need:
 *   verify()       — JSON endpoints (wp_send_json_error(), the normal case).
 *   verifyOrDie()  — GET-triggered file-stream endpoints (ExportAjax's
 *                    download_package()/download_installer()), which can't
 *                    send a JSON payload since they're about to stream a
 *                    binary file; these wp_die() with a real HTTP response
 *                    code instead.
 *
 * Both are `void`, matching every original verifyNonce()'s signature and
 * calling convention exactly: on failure, wp_send_json_error()/wp_die() halt
 * execution themselves (WordPress's own wp_die() exits in a real AJAX/HTTP
 * request), so call sites never need to check a return value — they just
 * call this as a bare statement and continue, trusting a failure to have
 * already stopped the request.
 *
 * $extra_caps are ADDITIONAL capabilities required on top of the baseline
 * 'manage_options' every endpoint already needs — e.g. ReinstallAjax needs
 * 'install_plugins' too (reinstalling requires the ability to fetch/write
 * plugin files, which manage_options alone doesn't imply).
 */
class AjaxGuard
{
    private const BASE_CAP = 'manage_options';

    public static function verify(string ...$extra_caps): void
    {
        if (!check_ajax_referer('deployguard_ajax', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid security token.'], 403);
        }
        foreach (array_merge([self::BASE_CAP], $extra_caps) as $cap) {
            if (!current_user_can($cap)) {
                wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
            }
        }
    }

    public static function verifyOrDie(string ...$extra_caps): void
    {
        if (!check_ajax_referer('deployguard_ajax', 'nonce', false)) {
            wp_die('Invalid security token.', 'Error', ['response' => 403]);
        }
        foreach (array_merge([self::BASE_CAP], $extra_caps) as $cap) {
            if (!current_user_can($cap)) {
                wp_die('Insufficient permissions.', 'Error', ['response' => 403]);
            }
        }
    }
}
