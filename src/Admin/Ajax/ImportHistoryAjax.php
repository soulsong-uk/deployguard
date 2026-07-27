<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

use DeployGuard\Import\ImportHistory;

/**
 * Single read-only endpoint backing the Imports history screen — hands
 * ImportHistory::all() straight to the client with no filtering/pagination.
 */
class ImportHistoryAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_list_imports', [$this, 'list_imports']);
    }

    public function list_imports(): void
    {
        $this->verifyNonce();

        wp_send_json_success(['imports' => ImportHistory::all()]);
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
