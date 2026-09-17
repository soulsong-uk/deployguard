/*
 * DeployGuard — dismiss control for the "Regenerate Missing Image Sizes"
 * admin-bar node's completed state, AND for the Cleanup tab's own results
 * box (settings.js's showResults()) — both share the SAME
 * .deployguard-regen-dismiss class/persisted status, so one shared script
 * clears whichever of the two is actually present on the current page (the
 * admin-bar node can appear on any wp-admin page; the results box only on
 * the Cleanup tab). Only enqueued (see
 * ThumbnailRegenAjax::maybeEnqueueDismissScript()) for a manage_options
 * user with the admin bar showing — unconditionally, unlike regen-resume.js,
 * since the completed node (ThumbnailRegenAjax::maybeAddAdminBarNode()'s
 * own 'completed_unseen' branch) can appear on ANY wp-admin page at ANY
 * time, not just the one that happened to see the run finish.
 *
 * A single delegated click listener (rather than binding directly to the
 * "×" element) so this works identically whether the node — and its
 * dismiss control — was rendered server-side on this page load, or created/
 * updated client-side afterward by import-wizard.js/settings.js/
 * regen-resume.js's own showCompletedAdminBarNode()-equivalent code; none
 * of those scripts need to know this file exists at all.
 */
(function () {
    'use strict';

    if (typeof deployguardRegenDismiss === 'undefined') { return; }

    document.addEventListener('click', function (e) {
        var target = e.target.closest ? e.target.closest('.deployguard-regen-dismiss') : null;
        if (!target) { return; }
        e.preventDefault();
        e.stopPropagation();
        dismiss();
    });

    // Keyboard access — the dismiss control is a <span role="button"
    // tabindex="0">, not a real <button>, so Enter/Space need to be wired
    // by hand; a real <button> would have meant restructuring the WP
    // admin-bar node markup this shares with every other place it's built.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') { return; }
        var target = e.target.closest ? e.target.closest('.deployguard-regen-dismiss') : null;
        if (!target) { return; }
        e.preventDefault();
        dismiss();
    });

    function dismiss() {
        // Removed immediately, optimistically — no reason to make the admin
        // wait on a round trip just to stop seeing a notice they already
        // acknowledged by clicking it. Best-effort background call to
        // actually clear the persisted state; if it fails, the next page
        // load simply shows the same completed node again, no worse off
        // than not clicking dismiss at all.
        var li = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
        if (li && li.parentNode) { li.parentNode.removeChild(li); }

        // The Cleanup tab's own results box (settings.js's showResults()/
        // initFromPersistedStatus()) shares this exact dismiss control —
        // one click clears both, since they're driven by the same
        // persisted status this AJAX call clears server-side below. A
        // no-op when this page isn't the Cleanup tab (the element simply
        // doesn't exist there).
        var results = document.getElementById('deployguard-regen-thumbs-results');
        if (results) { results.style.display = 'none'; }

        var body = new URLSearchParams();
        body.append('action', 'deployguard_regen_thumbs_dismiss');
        body.append('nonce', deployguardRegenDismiss.nonce);
        fetch(deployguardRegenDismiss.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .catch(function () {});
    }
})();
