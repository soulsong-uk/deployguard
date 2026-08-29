<?php

namespace DeployGuard\Admin\Ajax;

use DeployGuard\Media\ThumbnailRegenerator;

defined('ABSPATH') || exit;

/**
 * Manual "Regenerate Missing Image Sizes" action on the Settings page —
 * the same detect-then-regenerate logic ImportManager's automatic post-
 * restore tick and the standalone installer's WP-Cron pass both use
 * (ThumbnailRegenerator), exposed as an on-demand fallback for when either
 * automatic path didn't complete, or for a site with broken images for any
 * unrelated reason. One AJAX call per tick, mirroring this plugin's other
 * tick-loop actions — the client polls until 'done' comes back true.
 */
class ThumbnailRegenAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_regen_thumbs_tick', [$this, 'ajax_tick']);
    }

    public function ajax_tick(): void
    {
        if (!check_ajax_referer('deployguard_ajax', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid security token.'], 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }

        $last_id     = isset($_POST['last_id']) ? (int) $_POST['last_id'] : 0;
        $regenerator = new ThumbnailRegenerator();

        $scan = $regenerator->scanForMissing($last_id);
        $regen = ['regenerated' => 0, 'errors' => []];
        if (!empty($scan['missing_ids'])) {
            $regen = $regenerator->regenerateBatch($scan['missing_ids']);
        }

        wp_send_json_success([
            'done'        => $scan['done'],
            'last_id'     => $scan['last_id'],
            'checked'     => $scan['checked'],
            'regenerated' => $regen['regenerated'],
            'errors'      => $regen['errors'],
        ]);
    }
}
