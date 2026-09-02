/*
 * DeployGuard — auto-resume for an interrupted "Regenerate Missing Image
 * Sizes" pass. Only enqueued (see ThumbnailRegenAjax::maybeEnqueueResumeScript())
 * when the persisted deployguard_thumbnail_regen_status option is still
 * 'running' — i.e. some earlier tick loop (the manual button on the Cleanup
 * tab, or the automatic post-restore poll in the Import Wizard) never
 * reached 'done', most likely because the page driving it was refreshed,
 * closed, or navigated away from. This script continues that same tick
 * loop from its persisted last_id, silently, on whatever wp-admin page
 * happens to load next — the admin bar node it updates in place is the only
 * user-visible sign it's running, by design (this is a best-effort
 * background recovery, not a new modal flow to build and maintain).
 */
(function () {
    'use strict';

    if (!window.deployguardRegenResume) { return; }
    var cfg = window.deployguardRegenResume;

    var labelEl = document.querySelector('#wp-admin-bar-deployguard-thumbnail-regen .ab-label');

    function showNote(message) {
        // A plain, non-dismissible notice prepended to the admin screen's
        // own content area — deliberately not wired into WordPress's real
        // dismiss-button JS (that needs its own nonce'd AJAX call this
        // one-off notice doesn't warrant); it simply doesn't reappear once
        // this pass reaches 'done' or the admin navigates to a fresh page.
        var target = document.querySelector('#wpbody-content .wrap') || document.getElementById('wpbody-content');
        if (!target) { return; }
        var div = document.createElement('div');
        div.className = 'notice notice-warning';
        var p = document.createElement('p');
        p.textContent = message;
        div.appendChild(p);
        target.insertBefore(div, target.firstChild);
    }

    function tick(lastId) {
        var body = new URLSearchParams();
        body.append('action', 'deployguard_regen_thumbs_tick');
        body.append('nonce', cfg.nonce);
        body.append('last_id', lastId);

        fetch(cfg.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (!resp || !resp.success) { return; }
                var data = resp.data;

                if (data.note && !cfg.noteShown) {
                    cfg.noteShown = true;
                    showNote(data.note);
                }

                if (data.done) {
                    var node = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
                    if (node && node.parentNode) { node.parentNode.removeChild(node); }
                    return;
                }

                if (labelEl) {
                    // Mirrors ThumbnailRegenAjax::formatBarLabel() exactly —
                    // see that method's own docblock for why the phrasing
                    // must stay in sync between PHP and here.
                    labelEl.textContent = 'Regenerating images… (' + data.total_checked + ' checked, ' + data.total_regenerated + ' fixed)';
                }

                tick(data.last_id);
            })
            .catch(function () {
                // Silent — best-effort background resume. The next wp-admin
                // page view (or the Cleanup tab's manual button) will try
                // again regardless of why this particular attempt failed.
            });
    }

    tick(cfg.last_id);
})();
