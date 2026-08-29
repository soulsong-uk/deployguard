(function () {
    'use strict';

    var btn = document.getElementById('deployguard-regen-thumbs-btn');
    if (!btn) { return; }

    var statusEl = document.getElementById('deployguard-regen-thumbs-status');
    var totalRegenerated = 0;
    var totalChecked = 0;
    var totalErrors = 0;
    var running = false;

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
                    return;
                }
                var data = resp.data;
                totalRegenerated += data.regenerated;
                totalChecked += data.checked;
                totalErrors += (data.errors || []).length;

                if (data.done) {
                    running = false;
                    btn.disabled = false;
                    var msg = 'Checked ' + totalChecked + ' attachment(s), regenerated ' + totalRegenerated + '.';
                    if (totalErrors > 0) { msg += ' ' + totalErrors + ' could not be regenerated.'; }
                    statusEl.textContent = msg;
                    return;
                }

                statusEl.textContent = 'Checking… (' + totalChecked + ' checked, ' + totalRegenerated + ' regenerated so far)';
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
        tick(0);
    });
})();
