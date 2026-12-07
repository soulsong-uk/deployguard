(function () {
    'use strict';

    var btn = document.getElementById('deployguard-regen-thumbs-btn');
    if (!btn) { return; }

    var pauseBtn = document.getElementById('deployguard-regen-thumbs-pause-btn');
    var resumeBtn = document.getElementById('deployguard-regen-thumbs-resume-btn');
    var cancelBtn = document.getElementById('deployguard-regen-thumbs-cancel-btn');
    var statusEl = document.getElementById('deployguard-regen-thumbs-status');
    var noteEl = document.getElementById('deployguard-regen-thumbs-note');
    var resultsEl = document.getElementById('deployguard-regen-thumbs-results');
    var resultsTextEl = document.getElementById('deployguard-regen-thumbs-results-text');
    var totalRegenerated = 0;
    var totalChecked = 0;
    var totalErrors = 0;
    var totalSkipped = 0;
    var totalUnrepairable = 0;
    var totalEditorIncapable = 0;
    var running = false;
    // paused: the loop stops calling itself but keeps everything it's
    // learned so far (currentLastId, totals) so Resume can pick up exactly
    // where it left off. stopped: set by Cancel — an in-flight tick's
    // response, whenever it lands, becomes a no-op instead of scheduling
    // another (there's no way to actually abort a fetch() already sent, so
    // this is how "stop right away" is approximated without one).
    var paused = false;
    var stopped = false;
    var currentLastId = 0;
    // True once initFromPersistedStatus() (below) restores an in-progress
    // or paused run after a page load, rather than this page having started
    // it itself. From that point on, this page's own running/paused status
    // line stops showing numbers — they're a LOCAL tally (totalChecked +=
    // data.checked per tick this page itself sees), not the server's own
    // authoritative running total the admin bar already shows
    // (data.total_checked/total_regenerated) — and the two can genuinely
    // disagree once more than one page/script has been ticking the same
    // run (regen-resume.js elsewhere, another tab, or just the gap between
    // this page's one-time snapshot and its first tick). Confirmed live:
    // the Cleanup tab's own numbers and the admin bar's drifted apart after
    // a reload. Simpler and more honest to defer entirely to the admin
    // bar's live count once that risk exists, rather than try to keep two
    // independently-tallied numbers in sync. A pass started fresh from
    // THIS page load never sets this — it's the only driver from the
    // start, so its own tally is accurate and still shown live as before.
    var resumedAfterReload = false;

    // Toggles the four buttons for the loop's three real states — 'idle'
    // (nothing running), 'running' (Pause + Cancel), 'paused' (Resume +
    // Cancel). The main button is greyed out (disabled), not hidden, once
    // a pass starts — hiding it removed it from the layout entirely, which
    // shifted Pause/Resume/Cancel left to fill the gap every time the
    // state changed; staying in place but disabled keeps every other
    // button's position stable. It stays clickable-looking but inert
    // (disabled buttons don't fire click events at all, so the "if
    // (running) return;" guard in its own handler is now just a defensive
    // backstop, not the primary guard).
    function setUiState(state) {
        btn.disabled = state !== 'idle';
        pauseBtn.hidden = state !== 'running';
        resumeBtn.hidden = state !== 'paused';
        cancelBtn.hidden = state === 'idle';
    }

    // The PHP-rendered admin-bar node (ThumbnailRegenAjax::maybeAddAdminBarNode())
    // only appears on a FRESH page load — clicking this button never
    // navigates anywhere, so the #wpadminbar already sitting in the DOM was
    // rendered before the regen even started and never gets told about it.
    // Create/update it here directly instead of waiting for a reload —
    // mirrors ThumbnailRegenAjax::formatBarLabel()'s exact phrasing and
    // regen-resume.js's own update logic (see that file's own comment for
    // why the wording must stay in sync across all three places).
    function upsertAdminBarNode(label) {
        var li = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
        if (li) {
            var labelEl = li.querySelector('.ab-label');
            if (labelEl) { labelEl.textContent = label; }
            return;
        }
        // top-secondary (the right-hand "Howdy" group), not root-default —
        // matches ThumbnailRegenAjax::maybeAddAdminBarNode()'s own explicit
        // 'parent' now, so the node lands in the same spot whether it was
        // rendered by PHP on page load or created here client-side; before
        // this fix the two paths disagreed and the node visibly jumped
        // position on refresh (confirmed live).
        var parent = document.getElementById('wp-admin-bar-top-secondary');
        if (!parent || typeof deployguard === 'undefined' || !deployguard.admin_url) { return; }

        li = document.createElement('li');
        li.id = 'wp-admin-bar-deployguard-thumbnail-regen';
        var a = document.createElement('a');
        a.className = 'ab-item';
        a.href = deployguard.admin_url + 'admin.php?page=deployguard-settings&tab=cleanup';
        var icon = document.createElement('span');
        icon.className = 'ab-icon dashicons dashicons-format-image';
        icon.style.top = '2px';
        var labelSpan = document.createElement('span');
        labelSpan.className = 'ab-label';
        labelSpan.textContent = label;
        a.appendChild(icon);
        a.appendChild(labelSpan);
        li.appendChild(a);
        parent.appendChild(li);
    }

    function removeAdminBarNode() {
        var li = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
        if (li && li.parentNode) { li.parentNode.removeChild(li); }
    }

    /**
     * Reported live: "add some notification that the media regeneration
     * has completed - a clearable message in the admin bar would be best
     * if possible - right now, it just vanishes with no way to see the
     * result." Used only for a genuinely successful 'done' below — Cancel
     * and a failed tick response still call removeAdminBarNode() above
     * outright (nothing worth showing a completed summary for in either
     * case). Turns the node into a completed summary with a dismiss "×"
     * instead of deleting it, mirroring exactly what ThumbnailRegenAjax::
     * maybeAddAdminBarNode()'s own 'completed_unseen' branch would render
     * on a fresh page load — the wording must stay in sync between PHP and
     * every place this is duplicated in JS (import-wizard.js/regen-
     * resume.js too), same established convention as upsertAdminBarNode()/
     * formatBarLabel() above. The "×" itself is wired up by assets/js/
     * regen-dismiss.js via event delegation, not here.
     */
    function showCompletedAdminBarNode(label) {
        var li = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
        if (!li) {
            var parent = document.getElementById('wp-admin-bar-top-secondary');
            if (!parent || typeof deployguard === 'undefined' || !deployguard.admin_url) { return; }
            li = document.createElement('li');
            li.id = 'wp-admin-bar-deployguard-thumbnail-regen';
            var newA = document.createElement('a');
            newA.className = 'ab-item';
            newA.href = deployguard.admin_url + 'admin.php?page=deployguard-settings&tab=cleanup';
            li.appendChild(newA);
            parent.appendChild(li);
        }
        var a = li.querySelector('a');
        if (!a) { return; }
        a.innerHTML = '';
        var icon = document.createElement('span');
        icon.className = 'ab-icon dashicons dashicons-yes-alt';
        icon.style.top = '2px';
        var labelSpan = document.createElement('span');
        labelSpan.className = 'ab-label';
        labelSpan.textContent = label;
        var dismiss = document.createElement('span');
        dismiss.className = 'deployguard-regen-dismiss';
        // A literal "×" TEXT character, not a dashicons glyph — reported
        // live as an empty box (the classic missing-glyph symptom when an
        // icon-font class doesn't resolve to a real codepoint in whatever
        // cascade context this node happens to render in). A literal
        // character has no font-loading/glyph-mapping dependency at all.
        // Styled inline, not via admin.css — that stylesheet is only
        // enqueued on DeployGuard's own screens, but this node can appear
        // on any wp-admin page (see ThumbnailRegenAjax::
        // maybeAddAdminBarNode()'s own matching comment).
        dismiss.textContent = '×';
        dismiss.style.cssText = 'display:inline-block;margin-left:8px;font-size:16px;line-height:32px;vertical-align:top;opacity:.65;cursor:pointer';
        dismiss.setAttribute('role', 'button');
        dismiss.setAttribute('tabindex', '0');
        dismiss.setAttribute('aria-label', 'Dismiss');
        a.appendChild(icon);
        a.appendChild(labelSpan);
        a.appendChild(dismiss);
    }

    // Reported live: the admin-bar's completed message ("Image regeneration
    // finished — N regenerated, N could not be regenerated (N permanently),
    // N PDF(s) need Ghostscript/a policy change.") was too long. The bar now
    // shows a fixed "Regeneration Finished" label (see the 'done' branch of
    // tick() below and ThumbnailRegenAjax::maybeAddAdminBarNode()'s own
    // matching change) — this exact breakdown moved here instead, into its
    // own dismissible box, driven by finalMessageLines() (already existed,
    // previously only ever shown transiently in statusEl while this same
    // page happened to be the one driving the run to completion).
    function showResults(lines) {
        if (!resultsEl || !resultsTextEl) { return; }
        resultsTextEl.textContent = '';
        lines.forEach(function (line, i) {
            if (i > 0) { resultsTextEl.appendChild(document.createElement('br')); }
            resultsTextEl.appendChild(document.createTextNode(line));
        });
        resultsEl.style.display = '';
    }

    // Called both by the results box's own dismiss "×" (via
    // assets/js/regen-dismiss.js's shared delegated handler — see the
    // template's own comment on why that one script covers both the
    // admin-bar node's "×" and this one) and by the "Regenerate Missing
    // Image Sizes" button's click handler, so a stale prior run's results
    // never linger once a new pass actually starts ("Auto clear it if there
    // is another Regenerate run").
    function hideResults() {
        if (!resultsEl || !resultsTextEl) { return; }
        resultsEl.style.display = 'none';
        resultsTextEl.textContent = '';
    }

    // Renders as one line per array entry (real <br> line breaks, not just
    // spaces) — each of these is its own distinct piece of information
    // (the headline count, then separately whatever went wrong and why),
    // and running them together into one paragraph made the "N could not
    // be regenerated" detail easy to miss at the end of a long sentence.
    function finalMessageLines() {
        var lines = ['Checked ' + totalChecked + ' attachment(s), regenerated ' + totalRegenerated + '.'];
        if (totalErrors > 0) {
            // Distinguish "the original file is gone, this can never be
            // fixed" from any other, potentially transient, failure — a
            // permanently unrepairable count is not something running the
            // regenerator again will ever change.
            var retryable = totalErrors - totalUnrepairable;
            if (totalUnrepairable > 0) {
                var line = totalUnrepairable + ' could not be regenerated — the original file is missing from uploads.';
                if (retryable > 0) { line += ' ' + retryable + ' other attachment(s) also failed.'; }
                lines.push(line);
            } else {
                lines.push(totalErrors + ' could not be regenerated.');
            }
        }
        // A nonzero totalSkipped here is informational only — the resume-
        // cursor fix in ThumbnailRegenAjax::ajax_tick() means this run
        // already retried and resolved anything it detected before
        // reporting done, so this is no longer a sign more work is needed.
        if (totalSkipped > 0) { lines.push(totalSkipped + ' attachment(s) needed more than one attempt within a server time limit.'); }
        // PDFs this server's own image-editor stack can't preview at all.
        // Deliberately vague about the exact cause here — confirmed live
        // this can be more than one thing even on the same server at
        // different times: ImageMagick's policy.xml disabling PDF reading
        // even with its PDF delegate compiled in, OR (a materially
        // different problem, seen after fixing the policy) ImageMagick
        // having no Ghostscript delegate installed at all, so it can't
        // rasterize a PDF regardless of what the policy allows. Naming one
        // specific cause here risks pointing an admin at something they've
        // already fixed. Never counted as an error — nothing is actually
        // wrong with the attachment — but worth naming instead of leaving
        // silently invisible like audio/video legitimately are.
        if (totalEditorIncapable > 0) {
            lines.push(
                totalEditorIncapable + ' PDF(s) need a thumbnail but this server’s image-editor setup can’t generate one '
                + '(commonly a security policy blocking PDF reading, or a missing PDF-rendering component such as Ghostscript).'
            );
        }
        return lines;
    }

    // Real line breaks (<br>), not just spaces — see finalMessageLines().
    // Built from plain text nodes rather than innerHTML so nothing here
    // ever depends on the individual lines being free of HTML-special
    // characters.
    function setStatusLines(lines) {
        statusEl.textContent = '';
        lines.forEach(function (line, i) {
            if (i > 0) { statusEl.appendChild(document.createElement('br')); }
            statusEl.appendChild(document.createTextNode(line));
        });
    }

    // Live per-tick progress text — real numbers only when this page has
    // been the sole driver since it loaded. After a reload restores an
    // in-progress run (resumedAfterReload — see its own comment above),
    // this page's own tally can no longer be trusted as complete, so it
    // points at the admin bar's own live count instead of guessing at a
    // number that might already disagree with it. Buttons keep working
    // either way — only the numbers shown here change.
    function renderProgressLine(isPaused) {
        if (resumedAfterReload) {
            statusEl.textContent = isPaused
                ? 'A regeneration pass is currently paused — see the indicator in the admin toolbar for the live count, or use the buttons below to resume or cancel.'
                : 'A regeneration pass is currently running in the background — see the indicator in the admin toolbar above for live progress.';
            return;
        }
        statusEl.textContent = isPaused
            ? 'Paused — ' + totalChecked + ' checked, ' + totalRegenerated + ' regenerated so far.'
            : 'Checking… (' + totalChecked + ' checked, ' + totalRegenerated + ' regenerated so far)';
    }

    function tick(lastId) {
        if (stopped) { return; }
        currentLastId = lastId;

        var body = new URLSearchParams();
        body.append('action', 'deployguard_regen_thumbs_tick');
        body.append('nonce', deployguard.nonce);
        body.append('last_id', lastId);

        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (stopped) { return; } // Cancel landed while this tick was in flight

                if (!resp || !resp.success) {
                    running = false;
                    setUiState('idle');
                    statusEl.textContent = (resp && resp.data && resp.data.message) || 'Something went wrong.';
                    removeAdminBarNode();
                    return;
                }
                var data = resp.data;
                totalRegenerated += data.regenerated;
                totalChecked += data.checked;
                totalErrors += (data.errors || []).length;
                totalSkipped += data.skipped || 0;
                totalUnrepairable += data.unrepairable || 0;
                totalEditorIncapable += data.editor_incapable || 0;
                currentLastId = data.last_id;

                if (data.note && noteEl) {
                    noteEl.textContent = data.note;
                    noteEl.style.display = '';
                }

                if (data.done) {
                    running = false;
                    setUiState('idle');
                    // Live progress text is no longer needed once finished —
                    // the actual breakdown now lives in the results box
                    // below (see showResults()'s own comment on why).
                    statusEl.textContent = '';
                    showResults(finalMessageLines());
                    showCompletedAdminBarNode('Regeneration Finished');
                    return;
                }

                // Checked here, not before the request went out, so a Pause
                // click mid-tick still lets the in-flight request land and
                // count normally — it just stops the loop calling itself
                // again, rather than trying to abort a request already sent.
                if (paused) {
                    running = false;
                    setUiState('paused');
                    renderProgressLine(true);
                    upsertAdminBarNode('Image regeneration paused (' + data.total_checked + ' checked, ' + data.total_regenerated + ' fixed)');
                    return;
                }

                renderProgressLine(false);
                upsertAdminBarNode('Regenerating images… (' + data.total_checked + ' checked, ' + data.total_regenerated + ' fixed)');
                tick(data.last_id);
            })
            .catch(function (err) {
                if (stopped) { return; }
                running = false;
                setUiState('idle');
                statusEl.textContent = 'Request failed: ' + err.message;
            });
    }

    btn.addEventListener('click', function () {
        if (running) { return; }
        running = true;
        paused = false;
        stopped = false;
        resumedAfterReload = false; // a genuinely fresh start — this page is the sole driver from the very beginning, so its own tally is trustworthy
        totalRegenerated = 0;
        totalChecked = 0;
        totalErrors = 0;
        totalSkipped = 0;
        totalUnrepairable = 0;
        totalEditorIncapable = 0;
        setUiState('running');
        statusEl.textContent = 'Starting…';
        if (noteEl) { noteEl.style.display = 'none'; }
        hideResults(); // a previous run's results, if any, are stale the moment a new pass starts
        upsertAdminBarNode('Regenerating images… (starting)');
        tick(0);
    });

    pauseBtn.addEventListener('click', function () {
        if (!running) { return; }
        paused = true;
        // Reflect "paused" immediately rather than waiting for whichever
        // tick is currently in flight to land (that could be several
        // seconds away) — the buttons looking unresponsive right after
        // clicking Pause is the same "not state-dependent enough" problem
        // as not surviving a page reload. running=false here too, not just
        // in tick()'s own eventual paused-branch, so Resume's own "if
        // (running) return;" guard doesn't block a click made before that
        // in-flight tick has landed. Safe either way: tick()'s success
        // handler checks `paused` before ever scheduling another tick, so
        // this can't race into a second concurrent loop.
        running = false;
        setUiState('paused');
        statusEl.textContent = 'Pausing…';
        // Tells the server too, so regen-resume.js doesn't silently pick this
        // run back up elsewhere while it's showing as paused here — the flag
        // above is what actually stops THIS tab's own loop; see
        // ThumbnailRegenAjax::ajax_pause()'s own docblock.
        var body = new URLSearchParams();
        body.append('action', 'deployguard_regen_thumbs_pause');
        body.append('nonce', deployguard.nonce);
        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {
            /* the client-side pause flag above already takes effect regardless */
        });
    });

    resumeBtn.addEventListener('click', function () {
        if (running) { return; }
        paused = false;
        stopped = false;
        running = true;
        setUiState('running');
        statusEl.textContent = 'Resuming…';
        upsertAdminBarNode('Regenerating images… (' + totalChecked + ' checked, ' + totalRegenerated + ' fixed)');
        tick(currentLastId);
    });

    cancelBtn.addEventListener('click', function () {
        if (!confirm('Stop the current image-regeneration pass? Attachments already regenerated (' + totalRegenerated + ' so far) are kept — only the rest are left unchecked for now. You can start a new pass any time.')) {
            return;
        }
        stopped = true;
        paused = false;
        running = false;
        setUiState('idle');
        setStatusLines(['Cancelled.'].concat(finalMessageLines()));
        removeAdminBarNode();

        var body = new URLSearchParams();
        body.append('action', 'deployguard_regen_thumbs_cancel');
        body.append('nonce', deployguard.nonce);
        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {
            // Nothing more to do client-side either way — the UI is already
            // back to idle above; worst case the server-side status option
            // lingers until the next fresh start overwrites it.
        });
    });

    // Buttons must reflect whatever the regen is ACTUALLY doing right now,
    // not just what happened earlier in this same page view — every var
    // above defaults to "nothing running", which was correct only for the
    // very first load ever. Reloading the Cleanup tab mid-run (or while
    // paused) previously snapped the buttons straight back to just
    // "Regenerate Missing Image Sizes" even though a real run was still
    // active or sitting paused server-side — confirmed live. deployguard.
    // regen_status is the same persisted option ajax_tick()/ajax_pause()/
    // ajax_cancel() own, read once at page-render time (see AdminMenu.php).
    (function initFromPersistedStatus() {
        var s = (typeof deployguard !== 'undefined') ? deployguard.regen_status : null;
        if (!s) { return; }

        if (!s.running) {
            // Not running, but a completed run's results haven't been
            // dismissed yet — restore the SAME results box a same-page
            // completion would have shown (see tick()'s own 'done' branch),
            // so this detail is genuinely available on the Cleanup tab
            // regardless of which script (this page, regen-resume.js, or
            // the Import Wizard's own post-restore poll) happened to be the
            // one to see the run finish.
            if (s.completed_unseen) {
                totalChecked = s.checked;
                totalRegenerated = s.regenerated;
                totalErrors = s.errors;
                totalSkipped = s.skipped;
                totalUnrepairable = s.unrepairable;
                totalEditorIncapable = s.editor_incapable;
                showResults(finalMessageLines());
            }
            return;
        }

        // A page load found a run already in progress — from here on this
        // page's own tally can no longer be trusted as the complete picture
        // (see resumedAfterReload's own comment above), so its status line
        // defers to the admin bar instead of showing numbers that might
        // already disagree with it.
        resumedAfterReload = true;

        totalChecked = s.checked;
        totalRegenerated = s.regenerated;
        totalErrors = s.errors;
        totalSkipped = s.skipped;
        totalUnrepairable = s.unrepairable;
        totalEditorIncapable = s.editor_incapable;
        currentLastId = s.last_id;

        if (s.paused) {
            paused = true;
            running = false;
            setUiState('paused');
            renderProgressLine(true);
            return;
        }

        // Genuinely still running (started here earlier, from another tab,
        // or picked up by regen-resume.js) — resume driving it from THIS
        // page too rather than leaving the admin looking at stale "nothing
        // running" buttons with no way to Pause/Cancel what's actually
        // happening. scanForMissing() is idempotent, so at worst this
        // briefly overlaps with another driver for one tick until its own
        // heartbeat update makes maybeEnqueueResumeScript() stand down —
        // the same tolerance already accepted for that gate.
        running = true;
        paused = false;
        setUiState('running');
        renderProgressLine(false);
        upsertAdminBarNode('Regenerating images… (' + totalChecked + ' checked, ' + totalRegenerated + ' fixed)');
        tick(currentLastId);
    })();
})();

// Security tab — hidden-plugin scan/quarantine. Independent IIFE (not folded
// into the one above) since that one's early-return guard is specific to the
// Cleanup tab's regen button; this one guards on its own tab's elements
// instead, so the two stay silent no-ops on every tab but their own.
(function () {
    'use strict';

    var scanBtn = document.getElementById('deployguard-security-scan-btn');
    var offendersTarget = document.getElementById('deployguard-security-offenders');
    var quarantineTarget = document.getElementById('deployguard-security-quarantine-list');
    if (!scanBtn && !quarantineTarget) { return; }

    function escHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function ajax(action, data, onSuccess, onError) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) { body.append(k, data[k]); }
        }
        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (resp && resp.success) { onSuccess(resp.data || {}); return; }
                onError((resp && resp.data && resp.data.message) || 'Something went wrong.');
            })
            .catch(function (err) { onError(err.message); });
    }

    function renderOffenders(offenders) {
        if (!offendersTarget) { return; }
        if (!offenders.length) {
            offendersTarget.innerHTML = '<p class="description">No mismatched items found.</p>';
            return;
        }
        var html = '<div class="deployguard-list" role="table" aria-label="Flagged items">'
            + '<div class="deployguard-list-header" role="row">'
            + '<div class="deployguard-col" role="columnheader" style="flex:2">Path</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:0 0 140px"></div>'
            + '</div>';
        offenders.forEach(function (o) {
            html += '<div class="deployguard-list-row" role="row">'
                + '<div class="deployguard-col" role="cell" style="flex:2" data-label="Path"><code>wp-content/plugins/' + escHtml(o.slug) + '</code></div>'
                + '<div class="deployguard-col" role="cell" style="flex:0 0 140px" data-label="Action">'
                + '<button type="button" class="button button-small deployguard-security-quarantine-btn" data-slug="' + escHtml(o.slug) + '">Quarantine</button>'
                + '</div></div>';
        });
        offendersTarget.innerHTML = html + '</div>';
    }

    function renderQuarantineList(items) {
        if (!quarantineTarget) { return; }
        if (!items.length) {
            quarantineTarget.innerHTML = '<p class="description">Nothing is currently quarantined.</p>';
            return;
        }
        var html = '<div class="deployguard-list" role="table" aria-label="Quarantined items">'
            + '<div class="deployguard-list-header" role="row">'
            + '<div class="deployguard-col" role="columnheader" style="flex:2">Item</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">Quarantined</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:0 0 240px"></div>'
            + '</div>';
        items.forEach(function (item) {
            var when = new Date(item.quarantined_at * 1000).toLocaleString();
            html += '<div class="deployguard-list-row" role="row">'
                + '<div class="deployguard-col" role="cell" style="flex:2" data-label="Item"><code>' + escHtml(item.original_slug) + '</code></div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="Quarantined">' + escHtml(when) + '</div>'
                + '<div class="deployguard-col" role="cell" style="flex:0 0 240px" data-label="Actions">'
                + '<button type="button" class="button button-small deployguard-security-restore-btn" data-id="' + escHtml(item.id) + '">Restore</button> '
                + '<button type="button" class="button button-small deployguard-security-delete-btn" data-id="' + escHtml(item.id) + '">Delete Permanently</button>'
                + '</div></div>';
        });
        quarantineTarget.innerHTML = html + '</div>';
    }

    function loadQuarantineList() {
        if (!quarantineTarget) { return; }
        ajax('deployguard_list_quarantined_plugins', {}, function (data) {
            renderQuarantineList(data.items || []);
        }, function (err) {
            quarantineTarget.innerHTML = '<p class="description">Could not load: ' + escHtml(err) + '</p>';
        });
    }

    if (scanBtn) {
        var statusEl = document.getElementById('deployguard-security-scan-status');
        scanBtn.addEventListener('click', function () {
            scanBtn.disabled = true;
            if (statusEl) { statusEl.textContent = 'Scanning…'; }
            ajax('deployguard_scan_plugin_integrity', {}, function (data) {
                scanBtn.disabled = false;
                var offenders = data.offenders || [];
                if (statusEl) {
                    statusEl.textContent = offenders.length
                        ? offenders.length + ' item(s) found.'
                        : 'No mismatched items found.';
                }
                renderOffenders(offenders);
            }, function (err) {
                scanBtn.disabled = false;
                if (statusEl) { statusEl.textContent = 'Scan failed: ' + err; }
            });
        });
    }

    // Delegated (not per-row) since offender/quarantine rows are re-rendered
    // wholesale after every action, which would otherwise mean re-binding a
    // fresh listener on every render.
    document.addEventListener('click', function (e) {
        var qBtn = e.target.closest('.deployguard-security-quarantine-btn');
        if (qBtn) {
            var slug = qBtn.getAttribute('data-slug');
            if (!window.confirm('Quarantine wp-content/plugins/' + slug + '? It will be moved to a protected, non-executable location and can be restored later if this turns out to be a false positive.')) { return; }
            qBtn.disabled = true;
            ajax('deployguard_quarantine_plugin', { slug: slug }, function () {
                var row = qBtn.closest('.deployguard-list-row');
                if (row && row.parentNode) { row.parentNode.removeChild(row); }
                loadQuarantineList();
            }, function (err) {
                qBtn.disabled = false;
                window.alert('Could not quarantine: ' + err);
            });
            return;
        }

        var rBtn = e.target.closest('.deployguard-security-restore-btn');
        if (rBtn) {
            rBtn.disabled = true;
            ajax('deployguard_restore_quarantined_plugin', { id: rBtn.getAttribute('data-id') }, function () {
                loadQuarantineList();
            }, function (err) {
                rBtn.disabled = false;
                window.alert('Could not restore: ' + err);
            });
            return;
        }

        var dBtn = e.target.closest('.deployguard-security-delete-btn');
        if (dBtn) {
            if (!window.confirm('Permanently delete this item? This cannot be undone.')) { return; }
            dBtn.disabled = true;
            ajax('deployguard_delete_quarantined_plugin', { id: dBtn.getAttribute('data-id') }, function () {
                loadQuarantineList();
            }, function (err) {
                dBtn.disabled = false;
                window.alert('Could not delete: ' + err);
            });
        }
    });

    loadQuarantineList();
})();

// Settings → Automatic Updates: show only the explanation for the option
// currently selected in each dropdown (templates/settings/tab-auto-update.php,
// $deployguard_au_option_help). Its own block: the code above returns early
// on every tab except Cleanup.
(function () {
    'use strict';
    var selects = document.querySelectorAll('select[data-deployguard-option-help]');
    Array.prototype.forEach.call(selects, function (select) {
        var box = document.getElementById(select.getAttribute('data-deployguard-option-help'));
        if (!box) { return; }
        function show() {
            Array.prototype.forEach.call(box.querySelectorAll('[data-option]'), function (p) {
                p.hidden = p.getAttribute('data-option') !== select.value;
            });
        }
        select.addEventListener('change', show);
        show();
    });

    // Settings -> Advanced: the table boxes are greyed out until "Use the
    // table choices below" is ticked. Core tables are always greyed out.
    (function () {
        var toggle = document.getElementById('deployguard-advanced-enabled');
        var list   = document.getElementById('deployguard-advanced-tables');
        if (!toggle || !list) { return; }
        function sync() {
            list.classList.toggle('deployguard-advanced-tables-off', !toggle.checked);
            Array.prototype.forEach.call(list.querySelectorAll('input.deployguard-advanced-table'), function (box) {
                box.disabled = !toggle.checked;
            });
        }
        toggle.addEventListener('change', sync);
        sync();
    })();
})();
