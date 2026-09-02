<?php

namespace DeployGuard\Admin\Ajax;

use DeployGuard\Media\ThumbnailRegenerator;

defined('ABSPATH') || exit;

/**
 * Manual "Regenerate Missing Image Sizes" action on the Settings screen's
 * Cleanup tab — the same detect-then-regenerate logic ImportManager's
 * automatic post-restore tick and the standalone installer's WP-Cron pass
 * both use (ThumbnailRegenerator), exposed as an on-demand fallback for when
 * either automatic path didn't complete, or for a site with broken images
 * for any unrelated reason. One AJAX call per tick, mirroring this plugin's
 * other tick-loop actions — the client polls until 'done' comes back true.
 *
 * Also owns the small persisted "is a regen currently running" status
 * (deployguard_thumbnail_regen_status) and everything built on it: the
 * admin-bar node, and the auto-resume script that makes the admin bar the
 * actual recovery mechanism for a tick loop whose driving page went away —
 * see maybeEnqueueResumeScript()'s own docblock for why this is necessary
 * at all (this whole feature is 100% client-poll-driven; nothing server-
 * side keeps a regen moving on its own).
 */
class ThumbnailRegenAjax
{
    const STATUS_OPTION = 'deployguard_thumbnail_regen_status';

    // How long a tick can plausibly take (ThumbnailRegenerator::SCAN_MAX_SECONDS
    // + ::REGEN_MAX_SECONDS, plus real network/PHP-bootstrap overhead) before a
    // status still marked 'running' with no newer heartbeat is treated as
    // abandoned rather than merely slow — i.e. the browser tab/page that was
    // driving it is gone (closed, refreshed, navigated away, or the tab was
    // discarded — see this project's own notes on that failure mode for
    // export/import jobs; this feature has the identical architecture and
    // therefore the identical risk).
    const STALE_SECONDS = 45;

    public function register(): void
    {
        add_action('wp_ajax_deployguard_regen_thumbs_tick', [$this, 'ajax_tick']);
        add_action('admin_bar_menu', [$this, 'maybeAddAdminBarNode'], 100);
        add_action('admin_enqueue_scripts', [$this, 'maybeEnqueueResumeScript']);
    }

    public function ajax_tick(): void
    {
        AjaxGuard::verify();

        $last_id     = isset($_POST['last_id']) ? (int) $_POST['last_id'] : 0;
        $regenerator = new ThumbnailRegenerator();

        $scan = $regenerator->scanForMissing($last_id);
        $regen = ['regenerated' => 0, 'errors' => []];
        if (!empty($scan['missing_ids'])) {
            $regen = $regenerator->regenerateBatch($scan['missing_ids']);
        }

        $existing = (array) get_option(self::STATUS_OPTION, []);
        $note     = null;

        // $last_id === 0 is the client's own "starting fresh" signal (every
        // caller — settings.js's manual button, import-wizard.js's automatic
        // post-restore poll, and regen-resume.js's auto-resume script — only
        // ever passes 0 on their own genuine first tick; WordPress post IDs
        // start at 1, so a real resume can never legitimately pass 0 again).
        if ($last_id === 0) {
            // A fresh start landing while the PREVIOUS status is still marked
            // running means that run never reached 'done' — either it's a
            // second trigger genuinely overlapping a still-active one (e.g.
            // an import's automatic regen starting while the admin's manual
            // button run is still ticking), or the tab driving the old one
            // died without ever reporting back. Neither loses any real
            // detection work (scanForMissing() is idempotent — it just
            // re-checks what's actually missing on disk), but the admin
            // should still be told their previous pass was interrupted
            // rather than have it silently vanish, which is exactly what
            // was happening before this.
            if (!empty($existing['running'])) {
                $note = sprintf(
                    /* translators: %1$d is how many attachments the interrupted pass had checked, %2$d is how many it had regenerated. */
                    __('A previous image-regeneration pass was interrupted before finishing (%1$d checked, %2$d regenerated) — starting a new pass now.', 'deployguard'),
                    (int) ($existing['checked'] ?? 0),
                    (int) ($existing['regenerated'] ?? 0)
                );
            }
            $status = ['checked' => 0, 'regenerated' => 0, 'errors' => 0, 'started_at' => time()];
        } else {
            $status = array_merge(['checked' => 0, 'regenerated' => 0, 'errors' => 0, 'started_at' => time()], $existing);
            // Resuming from a heartbeat gap longer than any single tick could
            // realistically take means whatever was driving this loop went
            // away and something else (typically regen-resume.js, on a later
            // page view) picked it back up — flag the recovery instead of
            // continuing as if nothing happened, same reasoning as the
            // fresh-start case above.
            if (!empty($existing['running']) && ($existing['updated_at'] ?? 0) < (time() - self::STALE_SECONDS)) {
                $note = sprintf(
                    /* translators: %1$d is how many attachments had been checked before the interruption, %2$d is how many had been regenerated. */
                    __('Resumed an image-regeneration pass that was interrupted (the page driving it was likely closed or reloaded) — %1$d checked, %2$d regenerated so far were kept.', 'deployguard'),
                    (int) ($existing['checked'] ?? 0),
                    (int) ($existing['regenerated'] ?? 0)
                );
            }
        }

        $status['checked']     += $scan['checked'];
        $status['regenerated'] += $regen['regenerated'];
        $status['errors']      += count($regen['errors']);
        $status['running']      = !$scan['done'];
        $status['last_id']      = $scan['last_id'];
        $status['updated_at']   = time();
        update_option(self::STATUS_OPTION, $status, false);

        $response = [
            'done'        => $scan['done'],
            'last_id'     => $scan['last_id'],
            'checked'     => $scan['checked'],
            'regenerated' => $regen['regenerated'],
            'errors'      => $regen['errors'],
            // Cumulative totals for the WHOLE run (not just this tick) — lets
            // regen-resume.js show an accurate admin-bar count from its very
            // first tick without needing to already know the running total.
            // settings.js/import-wizard.js keep tracking their own client-side
            // totals as before; these are additive, not a behavior change.
            'total_checked'     => $status['checked'],
            'total_regenerated' => $status['regenerated'],
        ];
        if ($note !== null) {
            $response['note'] = $note;
        }

        wp_send_json_success($response);
    }

    /**
     * Cross-page admin-bar indicator for a regen still running in the
     * background — the manual button and the import-wizard's own live
     * progress text already cover the "I'm looking at the page that started
     * it" case; this is for the admin who navigated away (or never saw the
     * wizard at all, e.g. a standalone-installer-triggered restore) while
     * it's still going. wp-admin only (see maybeEnqueueResumeScript()'s own
     * docblock for why this isn't extended to the front-end too).
     */
    public function maybeAddAdminBarNode(\WP_Admin_Bar $wp_admin_bar): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $status = (array) get_option(self::STATUS_OPTION, []);
        if (empty($status['running'])) {
            return;
        }

        $wp_admin_bar->add_node([
            'id'    => 'deployguard-thumbnail-regen',
            'title' => '<span class="ab-icon dashicons dashicons-format-image" style="top:2px"></span><span class="ab-label">'
                . esc_html($this->formatBarLabel((int) ($status['checked'] ?? 0), (int) ($status['regenerated'] ?? 0)))
                . '</span>',
            'href'  => admin_url('admin.php?page=deployguard-settings&tab=cleanup'),
            'meta'  => [
                'title' => esc_attr__('DeployGuard is regenerating missing image sizes in the background — click to view on the Cleanup tab.', 'deployguard'),
            ],
        ]);
    }

    /**
     * Shared with regen-resume.js (which duplicates this exact phrasing in
     * JS, since it updates the admin-bar node's text client-side without a
     * full page reload) — kept as one method so the PHP-rendered initial
     * state and the JS-updated live state can never drift apart in wording.
     */
    private function formatBarLabel(int $checked, int $regenerated): string
    {
        return sprintf(
            /* translators: %1$d is the number of attachments checked so far, %2$d is the number regenerated so far. */
            __('Regenerating images… (%1$d checked, %2$d fixed)', 'deployguard'),
            $checked,
            $regenerated
        );
    }

    /**
     * This whole feature is 100% client-poll-driven — nothing server-side
     * (no WP-Cron event, no background process) keeps a regen moving on its
     * own; every tick only happens because SOME open browser tab is calling
     * deployguard_regen_thumbs_tick. Refresh or close that one tab before it
     * reaches 'done' (confirmed via a real report: refreshing the Settings
     * page mid-manual-regenerate) and the status option is permanently left
     * at running=true with nothing left to ever finish it or say otherwise —
     * the exact same architecture gap already documented for export/import
     * jobs, just for this feature instead.
     *
     * Rather than building real server-side continuation (WP-Cron polling
     * has its own reliability problems on many hosts — see this plugin's own
     * auto-backup retry handling for why it's not blindly trusted), this
     * makes the admin bar itself the recovery path: enqueued on every
     * wp-admin page (not gated to Settings) whenever the status is
     * 'running', it silently resumes ticking from the persisted last_id, so
     * simply loading ANY wp-admin page while a regen is stuck picks it back
     * up. wp-admin only, not the front-end too — the front-end's admin-bar
     * rendering context doesn't already have an ajax_url/nonce localized
     * anywhere convenient, and the practical case this exists for (an admin
     * refreshing the Settings/Cleanup page, or just clicking around
     * wp-admin) is already fully covered without it.
     *
     * Known, accepted overlap: this fires unconditionally whenever the
     * status is 'running', including on the Import Wizard page at the exact
     * moment ITS OWN pollThumbnailRegen() is about to auto-start a fresh
     * pass (import-wizard.js) — if a PRIOR abandoned run's status was still
     * 'running' when that page loaded, both this script and the wizard's own
     * driver could tick concurrently for a moment. Not guarded against with
     * a lock: scanForMissing()'s detection is idempotent (worst case is
     * some redundant re-checking, not corruption), and the cumulative
     * counters in a shared option being briefly imprecise under two
     * concurrent writers is a cosmetic, self-correcting glitch, not worth
     * the real complexity a mutual-exclusion mechanism would add here.
     */
    public function maybeEnqueueResumeScript(): void
    {
        if (!current_user_can('manage_options') || !is_admin_bar_showing()) {
            return;
        }

        $status = (array) get_option(self::STATUS_OPTION, []);
        if (empty($status['running'])) {
            return;
        }

        wp_enqueue_script(
            'deployguard-regen-resume',
            DEPLOYGUARD_PLUGIN_URL . 'assets/js/regen-resume.js',
            [],
            DEPLOYGUARD_VERSION,
            true
        );
        wp_localize_script('deployguard-regen-resume', 'deployguardRegenResume', [
            'ajax_url'    => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce('deployguard_ajax'),
            'last_id'     => (int) ($status['last_id'] ?? 0),
            'label'       => $this->formatBarLabel((int) ($status['checked'] ?? 0), (int) ($status['regenerated'] ?? 0)),
        ]);
    }
}
