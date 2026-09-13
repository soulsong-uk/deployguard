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
        add_action('wp_ajax_deployguard_regen_thumbs_pause', [$this, 'ajax_pause']);
        add_action('wp_ajax_deployguard_regen_thumbs_cancel', [$this, 'ajax_cancel']);
        add_action('admin_bar_menu', [$this, 'maybeAddAdminBarNode'], 100);
        add_action('admin_enqueue_scripts', [$this, 'maybeEnqueueResumeScript']);
    }

    public function ajax_tick(): void
    {
        AjaxGuard::verify();

        $last_id     = isset($_POST['last_id']) ? (int) $_POST['last_id'] : 0;
        $regenerator = new ThumbnailRegenerator();

        $scan  = $regenerator->scanForMissing($last_id);
        $regen = ['regenerated' => 0, 'errors' => [], 'skipped' => 0, 'unreached_ids' => [], 'unrepairable' => 0];
        if (!empty($scan['missing_ids'])) {
            $regen = $regenerator->regenerateBatch($scan['missing_ids']);
        }

        // If regenerateBatch() ran out of its own time budget before reaching
        // every ID this scan detected as missing, its cursor (scan['last_id'])
        // has already moved past those unreached IDs — resuming from there
        // would skip them forever. Rewind to just before the earliest one
        // instead (scanForMissing() now walks newest-ID-first — see its own
        // docblock — so "just before" the earliest-processed-but-unreached
        // item means the HIGHEST id among the unreached tail, +1, not the
        // lowest -1), and force this tick to report "not done" even if the
        // scan itself reached the end of the library, so the run keeps
        // ticking until it genuinely catches up rather than stopping with
        // real work still outstanding. See ThumbnailRegenerator::
        // REGEN_MAX_SECONDS's own docblock for the live bug this fixes.
        $next_last_id = $scan['last_id'];
        $done         = $scan['done'];
        if (!empty($regen['unreached_ids'])) {
            $next_last_id = max($regen['unreached_ids']) + 1;
            $done         = false;
        }

        $existing   = (array) get_option(self::STATUS_OPTION, []);
        $note       = null;
        $was_paused = !empty($existing['paused']);

        // $last_id === 0 is the client's own "starting fresh" signal (every
        // caller — settings.js's manual button, import-wizard.js's automatic
        // post-restore poll, and regen-resume.js's auto-resume script — only
        // ever passes 0 on their own genuine first tick; WordPress post IDs
        // start at 1, so a real resume can never legitimately pass 0 again).
        if ($last_id === 0) {
            // A fresh start landing while the PREVIOUS status is still marked
            // running (and wasn't a deliberate pause — see settings.js's
            // Pause button and ajax_pause()) means that run never reached
            // 'done' — either it's a second trigger genuinely overlapping a
            // still-active one (e.g. an import's automatic regen starting
            // while the admin's manual button run is still ticking), or the
            // tab driving the old one died without ever reporting back.
            // Neither loses any real detection work (scanForMissing() is
            // idempotent — it just re-checks what's actually missing on
            // disk), but the admin should still be told their previous pass
            // was interrupted rather than have it silently vanish, which is
            // exactly what was happening before this.
            if (!empty($existing['running']) && !$was_paused) {
                $note = sprintf(
                    /* translators: %1$d is how many attachments the interrupted pass had checked, %2$d is how many it had regenerated. */
                    __('A previous image-regeneration pass was interrupted before finishing (%1$d checked, %2$d regenerated) — starting a new pass now.', 'deployguard'),
                    (int) ($existing['checked'] ?? 0),
                    (int) ($existing['regenerated'] ?? 0)
                );
            }
            $status = ['checked' => 0, 'regenerated' => 0, 'errors' => 0, 'skipped' => 0, 'unrepairable' => 0, 'editor_incapable' => 0, 'started_at' => time()];
        } else {
            $status = array_merge(['checked' => 0, 'regenerated' => 0, 'errors' => 0, 'skipped' => 0, 'unrepairable' => 0, 'editor_incapable' => 0, 'started_at' => time()], $existing);
            // Resuming from a heartbeat gap longer than any single tick could
            // realistically take means whatever was driving this loop went
            // away and something else (typically regen-resume.js, on a later
            // page view) picked it back up — flag the recovery instead of
            // continuing as if nothing happened, same reasoning as the
            // fresh-start case above. Not for a deliberate pause/resume
            // (settings.js's Resume button also sends a non-zero last_id) —
            // the admin already knows exactly why this paused, no need to
            // tell them it looks "interrupted".
            if (!empty($existing['running']) && !$was_paused && ($existing['updated_at'] ?? 0) < (time() - self::STALE_SECONDS)) {
                $note = sprintf(
                    /* translators: %1$d is how many attachments had been checked before the interruption, %2$d is how many had been regenerated. */
                    __('Resumed an image-regeneration pass that was interrupted (the page driving it was likely closed or reloaded) — %1$d checked, %2$d regenerated so far were kept.', 'deployguard'),
                    (int) ($existing['checked'] ?? 0),
                    (int) ($existing['regenerated'] ?? 0)
                );
            }
        }

        $status['checked']          += $scan['checked'];
        $status['regenerated']      += $regen['regenerated'];
        $status['errors']           += count($regen['errors']);
        $status['skipped']          += $regen['skipped'] ?? 0;
        $status['unrepairable']     += $regen['unrepairable'] ?? 0;
        $status['editor_incapable'] += $scan['editor_incapable'] ?? 0;
        $status['running']           = !$done;
        // Any real tick — a normal continuation or a deliberate Resume —
        // means this run is actively moving again, so always clear a prior
        // pause here rather than requiring a separate "resume" signal; only
        // ajax_pause() ever sets this true.
        $status['paused']        = false;
        $status['last_id']       = $next_last_id;
        $status['updated_at']    = time();
        update_option(self::STATUS_OPTION, $status, false);

        $response = [
            'done'        => $done,
            'last_id'     => $next_last_id,
            'checked'     => $scan['checked'],
            'regenerated' => $regen['regenerated'],
            'errors'      => $regen['errors'],
            // IDs this tick's regenerateBatch() detected as missing but never
            // reached before its own time budget ran out. 'last_id' above has
            // already been rewound to before the earliest of these (see the
            // top of this method), so a real "done: true" response never
            // leaves any of them permanently unprocessed — this is now purely
            // informational (how much a run had to retry within itself), not
            // a sign more work remains.
            'skipped'     => $regen['skipped'] ?? 0,
            // Attachments whose original file is itself missing — a subset of
            // 'errors' that will fail identically on every future run, unlike
            // any other error here which might just need another pass. Lets
            // the client tell an admin "N of these can never be fixed" apart
            // from "N might be worth retrying".
            'unrepairable' => $regen['unrepairable'] ?? 0,
            // Attachments (currently only ever PDFs — the one non-image type
            // WordPress core knows how to preview at all) this server's own
            // image-editor stack genuinely can't generate a preview for —
            // e.g. ImageMagick's policy.xml disabling PDF reading even
            // though its PDF delegate is compiled in. Distinct from
            // 'unrepairable': nothing is actually broken about the
            // attachment itself, so this is never counted as an error —
            // just worth telling the admin about instead of leaving it
            // silently invisible.
            'editor_incapable' => $scan['editor_incapable'] ?? 0,
            // Cumulative totals for the WHOLE run (not just this tick) — lets
            // regen-resume.js show an accurate admin-bar count from its very
            // first tick without needing to already know the running total.
            // settings.js/import-wizard.js keep tracking their own client-side
            // totals as before; these are additive, not a behavior change.
            'total_checked'          => $status['checked'],
            'total_regenerated'      => $status['regenerated'],
            'total_skipped'          => $status['skipped'],
            'total_unrepairable'     => $status['unrepairable'],
            'total_editor_incapable' => $status['editor_incapable'],
        ];
        if ($note !== null) {
            $response['note'] = $note;
        }

        wp_send_json_success($response);
    }

    /**
     * Settings/Cleanup tab's Pause button. Deliberately lightweight — no
     * scanning or regeneration work here, just a flag flip: sets 'paused'
     * on the persisted status so maybeEnqueueResumeScript() won't silently
     * pick this run back up elsewhere while the admin thinks it's paused
     * (the client itself is what actually stops the tick loop — see
     * settings.js — this call only has to stop the OTHER, background driver
     * from disagreeing with that). A no-op (still a success response) if
     * nothing is actually running, e.g. a stale double-click.
     */
    public function ajax_pause(): void
    {
        AjaxGuard::verify();

        $status = (array) get_option(self::STATUS_OPTION, []);
        if (empty($status['running'])) {
            wp_send_json_success(['paused' => false]);
            return;
        }

        $status['paused']     = true;
        $status['updated_at'] = time();
        update_option(self::STATUS_OPTION, $status, false);

        wp_send_json_success([
            'paused'            => true,
            'total_checked'     => (int) ($status['checked'] ?? 0),
            'total_regenerated' => (int) ($status['regenerated'] ?? 0),
        ]);
    }

    /**
     * Settings/Cleanup tab's Cancel button. Deletes the persisted status
     * outright rather than just marking it stopped — leaves nothing for
     * maybeEnqueueResumeScript()/maybeAddAdminBarNode() to find, so the
     * admin-bar node and the auto-resume script both disappear immediately
     * on the next check, and the NEXT "Regenerate Missing Image Sizes"
     * click starts genuinely fresh with no leftover counters. Progress
     * already made (attachments already regenerated by earlier ticks) is
     * real, on-disk work and is never undone — cancelling only stops
     * further work, exactly like closing the browser tab already did before
     * pause/cancel existed, just deliberate and immediate instead of
     * accidental and delayed.
     */
    public function ajax_cancel(): void
    {
        AjaxGuard::verify();
        delete_option(self::STATUS_OPTION);
        wp_send_json_success(['cancelled' => true]);
    }

    /**
     * Cross-page admin-bar indicator for a regen still running in the
     * background — the manual button and the import-wizard's own live
     * progress text already cover the "I'm looking at the page that started
     * it" case; this is for the admin who navigated away (or never saw the
     * wizard at all, e.g. a standalone-installer-triggered restore) while
     * it's still going. wp-admin only (see maybeEnqueueResumeScript()'s own
     * docblock for why this isn't extended to the front-end too).
     *
     * Explicitly parented to WordPress core's own 'top-secondary' node
     * (the right-hand group holding "Howdy, user") rather than left as a
     * bare top-level node. Confirmed live: without an explicit parent, this
     * node's position among the OTHER top-level nodes depended on exactly
     * when its admin_bar_menu callback happened to run relative to every
     * other plugin's own callbacks — different on a PHP page render (this
     * method) than when the SAME node is instead created client-side by
     * upsertAdminBarNode() (settings.js/import-wizard.js, appending to
     * whatever's already in #wp-admin-bar-root-default at that exact
     * moment), so the node visibly jumped to a different spot on refresh.
     * 'top-secondary' predictably has very few other children (core's own
     * "Howdy" menu, rarely anything else), so both code paths now land in
     * the same place — see upsertAdminBarNode()'s own matching change.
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

        $checked     = (int) ($status['checked'] ?? 0);
        $regenerated = (int) ($status['regenerated'] ?? 0);
        $label       = !empty($status['paused'])
            ? sprintf(
                /* translators: %1$d is the number of attachments checked so far, %2$d is the number regenerated so far. */
                __('Image regeneration paused (%1$d checked, %2$d fixed)', 'deployguard'),
                $checked,
                $regenerated
            )
            : $this->formatBarLabel($checked, $regenerated);

        $wp_admin_bar->add_node([
            'id'     => 'deployguard-thumbnail-regen',
            'parent' => 'top-secondary',
            'title'  => '<span class="ab-icon dashicons dashicons-format-image" style="top:2px"></span><span class="ab-label">'
                . esc_html($label)
                . '</span>',
            'href'   => admin_url('admin.php?page=deployguard-settings&tab=cleanup'),
            'meta'   => [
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
     * Previously fired unconditionally whenever the status was 'running',
     * with no check for whether something else was already actively
     * ticking it — e.g. the Settings/Cleanup tab's own loop still running
     * in one tab while the admin browsed to another wp-admin page in a
     * second tab, or the Import Wizard's own pollThumbnailRegen() about to
     * auto-start a fresh pass at the exact moment a prior abandoned run's
     * status was still 'running'. This was dismissed as "cosmetic,
     * self-correcting" — it isn't: two independent drivers walking
     * scanForMissing() from the same cursor scan the same attachments
     * twice with no extra benefit, and confirmed live on a real site, this
     * roughly HALVED effective throughput (a run's 'checked' total came
     * back over 2x the site's actual attachment count). Combined with
     * regenerateBatch()'s own budget already being tight (see
     * ThumbnailRegenerator::REGEN_MAX_SECONDS), that doubling was a real
     * contributor to a regen run never converging.
     *
     * Now gated on the same heartbeat ($status['updated_at']) ajax_tick()
     * already writes every tick and already uses to detect an ABANDONED
     * run (STALE_SECONDS) — reused here for the opposite question, "is it
     * still alive": a fresh heartbeat means some other driver is
     * demonstrably still ticking this run right now, so this page load
     * shouldn't start a second one. This is a best-effort heuristic, not a
     * real mutex (wp_options isn't atomic) — it closes the common case
     * (another tab/page already actively driving the same run) without
     * the complexity of real mutual exclusion, which scanForMissing()'s
     * idempotent detection makes unnecessary for correctness anyway.
     *
     * Also skipped outright while 'paused' — set by the Cleanup tab's Pause
     * button (ajax_pause()) — since that's a deliberate stop, not an
     * abandoned one; auto-resuming it on some other page load the admin
     * didn't ask for would defeat the point of pausing at all.
     */
    public function maybeEnqueueResumeScript(): void
    {
        if (!current_user_can('manage_options') || !is_admin_bar_showing()) {
            return;
        }

        $status = (array) get_option(self::STATUS_OPTION, []);
        if (empty($status['running']) || !empty($status['paused'])) {
            return;
        }
        if (($status['updated_at'] ?? 0) >= (time() - self::STALE_SECONDS)) {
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
