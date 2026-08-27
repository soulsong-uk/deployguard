<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

use DeployGuard\Import\ImportHistory;

/**
 * Single read-only endpoint backing the Imports history screen — hands
 * ImportHistory::all() straight to the client with no filtering/pagination.
 *
 * Every action method calls $this->verifyNonce() as its first statement —
 * see ExportAjax's identical docblock note for why PHPCS's nonce/sanitization
 * sniffs are false positives here.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class ImportHistoryAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_list_imports', [$this, 'list_imports']);
        add_action('wp_ajax_deployguard_import_history_delete', [$this, 'ajax_delete']);
    }

    public function list_imports(): void
    {
        $this->verifyNonce();

        wp_send_json_success(['imports' => ImportHistory::all()]);
    }

    /**
     * Deletes the given history log entries — see ImportHistory::delete()'s
     * docblock for why a 'pending' entry is refused there regardless of what
     * gets posted here; ids are only lightly sanitized (id shape, not
     * existence) since delete() itself validates against real entries.
     */
    public function ajax_delete(): void
    {
        $this->verifyNonce();

        $ids = array_values(array_filter(array_map(
            static function ($raw): string {
                $raw = (string) $raw;
                return preg_match('/^[0-9]{14}$/', $raw) ? $raw : '';
            },
            (array) ($_POST['ids'] ?? [])
        )));

        ImportHistory::delete($ids);

        wp_send_json_success(['deleted' => $ids]);
    }

    private function verifyNonce(): void
    {
        if (!check_ajax_referer('deployguard_ajax', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid security token.'], 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }
    }
}
