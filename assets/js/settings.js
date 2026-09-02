(function () {
    'use strict';

    var btn = document.getElementById('deployguard-regen-thumbs-btn');
    if (!btn) { return; }

    var statusEl = document.getElementById('deployguard-regen-thumbs-status');
    var noteEl = document.getElementById('deployguard-regen-thumbs-note');
    var totalRegenerated = 0;
    var totalChecked = 0;
    var totalErrors = 0;
    var running = false;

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
        var parent = document.getElementById('wp-admin-bar-root-default');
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

    function tick(lastId) {
        var body = new URLSearchParams();
        body.append('action', 'deployguard_regen_thumbs_tick');
        body.append('nonce', deployguard.nonce);
        body.append('last_id', lastId);

        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (!resp || !resp.success) {
                    running = false;
                    btn.disabled = false;
                    statusEl.textContent = (resp && resp.data && resp.data.message) || 'Something went wrong.';
                    removeAdminBarNode();
                    return;
                }
                var data = resp.data;
                totalRegenerated += data.regenerated;
                totalChecked += data.checked;
                totalErrors += (data.errors || []).length;

                if (data.note && noteEl) {
                    noteEl.textContent = data.note;
                    noteEl.style.display = '';
                }

                if (data.done) {
                    running = false;
                    btn.disabled = false;
                    var msg = 'Checked ' + totalChecked + ' attachment(s), regenerated ' + totalRegenerated + '.';
                    if (totalErrors > 0) { msg += ' ' + totalErrors + ' could not be regenerated.'; }
                    statusEl.textContent = msg;
                    removeAdminBarNode();
                    return;
                }

                statusEl.textContent = 'Checking… (' + totalChecked + ' checked, ' + totalRegenerated + ' regenerated so far)';
                upsertAdminBarNode('Regenerating images… (' + data.total_checked + ' checked, ' + data.total_regenerated + ' fixed)');
                tick(data.last_id);
            })
            .catch(function (err) {
                running = false;
                btn.disabled = false;
                statusEl.textContent = 'Request failed: ' + err.message;
            });
    }

    btn.addEventListener('click', function () {
        if (running) { return; }
        running = true;
        totalRegenerated = 0;
        totalChecked = 0;
        totalErrors = 0;
        btn.disabled = true;
        statusEl.textContent = 'Starting…';
        if (noteEl) { noteEl.style.display = 'none'; }
        upsertAdminBarNode('Regenerating images… (starting)');
        tick(0);
    });
})();
