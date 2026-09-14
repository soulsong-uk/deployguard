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
                    // Reported live: "add some notification that the media
                    // regeneration has completed - a clearable message in
                    // the admin bar would be best if possible - right now,
                    // it just vanishes with no way to see the result." This
                    // is in fact the most likely place that complaint came
                    // from — this script exists specifically for the case
                    // where the admin already navigated away from whatever
                    // page started the run, so it landing on 'done' here
                    // and just deleting the node used to make the result
                    // genuinely vanish with nobody watching. Same wording as
                    // ThumbnailRegenAjax::formatCompletedBarLabel() — kept
                    // in sync by hand, same established convention as
                    // formatBarLabel()'s own JS duplicates above. The "×"
                    // dismiss control is wired up by assets/js/
                    // regen-dismiss.js via event delegation, not here.
                    var node = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
                    var a = node ? node.querySelector('a') : null;
                    if (a) {
                        var regenerated = data.total_regenerated || 0;
                        var errors = data.total_errors || 0;
                        var unrepairable = data.total_unrepairable || 0;
                        var editorIncapable = data.total_editor_incapable || 0;
                        var label;
                        if (regenerated === 0 && errors === 0 && editorIncapable === 0) {
                            label = 'Image regeneration finished — nothing needed fixing.';
                        } else {
                            label = 'Image regeneration finished — ' + regenerated + ' regenerated';
                            if (errors > 0) {
                                label += ', ' + errors + ' could not be regenerated';
                                if (unrepairable > 0) { label += ' (' + unrepairable + ' permanently)'; }
                            }
                            if (editorIncapable > 0) {
                                label += ', ' + editorIncapable + ' PDF(s) need Ghostscript/a policy change';
                            }
                            label += '.';
                        }
                        a.innerHTML = '';
                        var icon = document.createElement('span');
                        icon.className = 'ab-icon dashicons dashicons-yes-alt';
                        icon.style.top = '2px';
                        var labelSpan = document.createElement('span');
                        labelSpan.className = 'ab-label';
                        labelSpan.textContent = label;
                        var dismiss = document.createElement('span');
                        dismiss.className = 'deployguard-regen-dismiss';
                        // A literal "×" TEXT character, not a dashicons
                        // glyph — reported live as an empty box (the
                        // classic missing-glyph symptom when an icon-font
                        // class doesn't resolve to a real codepoint in
                        // whatever cascade context this node happens to
                        // render in). A literal character has no
                        // font-loading/glyph-mapping dependency at all.
                        // Styled inline, not via admin.css — that
                        // stylesheet is only enqueued on DeployGuard's own
                        // screens, but this node can appear on any
                        // wp-admin page (see
                        // ThumbnailRegenAjax::maybeAddAdminBarNode()'s own
                        // matching comment).
                        dismiss.textContent = '×';
                        dismiss.style.cssText = 'display:inline-block;margin-left:8px;font-size:16px;line-height:32px;vertical-align:top;opacity:.65;cursor:pointer';
                        dismiss.setAttribute('role', 'button');
                        dismiss.setAttribute('tabindex', '0');
                        dismiss.setAttribute('aria-label', 'Dismiss');
                        a.appendChild(icon);
                        a.appendChild(labelSpan);
                        a.appendChild(dismiss);
                    }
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
