/*
 * DeployGuard — Imports history screen client logic.
 * Lists past import backup points (ImportHistoryAjax) and, for the one
 * 'pending' entry if any, offers Accept/Rollback (ImportAjax's
 * accept/rollback endpoints) — mirrors the same actions available inline
 * on the Import Wizard's final step, for when the user navigates away
 * before resolving a pending import.
 */
(function () {
    'use strict';

    var S = window.DeployGuardStrings.importHistory;

    function ajax(action, data, onSuccess, onError) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                var val = data[k];
                // Matches packages.js's/import-wizard.js's ajax() convention —
                // FormData.append() would otherwise coerce an array to a single
                // comma-joined string (Array#toString), which PHP's $_POST
                // would then see as one scalar, not a real array.
                if (Array.isArray(val)) {
                    val.forEach(function (v) { body.append(k + '[]', v); });
                } else {
                    body.append(k, val);
                }
            }
        }
        fetch(deployguard.ajax_url, { method: 'POST', body: body })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (resp.success) { onSuccess(resp.data); }
                else { onError((resp.data && resp.data.message) || S.errorUnknown); }
            })
            .catch(function (e) { onError(e.message || S.errorNetwork); });
    }

    function showError(msg) {
        var el = document.getElementById('deployguard-imp-error');
        document.getElementById('deployguard-imp-error-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-imp-notice').style.display = 'none';
    }

    function showNotice(msg) {
        var el = document.getElementById('deployguard-imp-notice');
        document.getElementById('deployguard-imp-notice-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-imp-error').style.display = 'none';
    }

    // Table/plugin/theme-list popup (see templates/imports/history.php for the markup) —
    // replaced the old inline expand-in-place toggle so the Summary column no longer
    // needs to grow to fit an expanding list, freeing that space for the Created
    // column's package filenames instead (see admin.css's column-width docblock).
    var popupOverlay = document.getElementById('deployguard-imp-popup-overlay');
    var popupTitle   = document.getElementById('deployguard-imp-popup-title');
    var popupBody    = document.getElementById('deployguard-imp-popup-body');

    function openPopup(title, body) {
        popupTitle.textContent = title;
        popupBody.textContent = body;
        popupOverlay.classList.add('deployguard-imp-popup-open');
    }

    function closePopup() {
        popupOverlay.classList.remove('deployguard-imp-popup-open');
    }

    document.getElementById('deployguard-imp-popup-close').addEventListener('click', closePopup);
    popupOverlay.addEventListener('click', function (e) {
        if (e.target === popupOverlay) { closePopup(); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && popupOverlay.classList.contains('deployguard-imp-popup-open')) { closePopup(); }
    });

    function formatDate(ts) {
        var d = new Date(ts * 1000);
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
             + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    function escHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function formatStatusBadge(status) {
        var label = S.statusLabels[status] || status;
        return '<span class="deployguard-imp-status deployguard-imp-status-' + escHtml(status) + '">' + escHtml(label) + '</span>';
    }

    // swap/upsert are TableSwapper's own rollback-mechanism labels (see
    // ImportHistory's class docblock), not package types — aliased here to the
    // same canonical class packages.js's pkg.mode already uses directly
    // (full_backup/selective), so the shared admin.css color rules
    // (.deployguard-type-{type}) apply identically on both screens without
    // needing a second, duplicated set of rules for swap/upsert specifically.
    var TYPE_CLASS = {
        swap:   'full_backup',
        upsert: 'selective',
    };

    // Mirrors packages.js's formatTypeBadge() — same class-naming convention
    // (deployguard-type-badge / deployguard-type-{type}) for visual consistency
    // with the Packages screen's own Type column, including the same
    // background color coding (see admin.css).
    function formatTypeBadge(mode) {
        var label = S.typeLabels[mode] || mode;
        var cls   = TYPE_CLASS[mode] || mode;
        return '<span class="deployguard-type-badge deployguard-type-' + escHtml(cls) + '">' + escHtml(label) + '</span>';
    }

    // One-line "what was imported" recap for the Summary column. Table-based
    // restores (Full Backup/Content) summarize by count; file-only restores
    // (Plugin/Theme) summarize by count of subjects; Core is short enough
    // (wp-admin, wp-includes) to just show directly with nothing to expand.
    function summaryText(imp) {
        if (imp.mode === 'plugin_backup' || imp.mode === 'theme_backup') {
            var n     = (imp.subjects || []).length;
            var noun  = imp.mode === 'plugin_backup'
                ? (n === 1 ? S.pluginSingular : S.pluginPlural)
                : (n === 1 ? S.themeSingular : S.themePlural);
            return n + ' ' + noun;
        }
        if (imp.mode === 'core_backup') {
            return (imp.subjects || []).join(', ') || S.noDetails;
        }
        var count = (imp.tables || []).length;
        return count + ' ' + (count === 1 ? S.tableSingular : S.tablePlural);
    }

    // The full detail shown in the popup opened from the Summary column — the full
    // table list (Full Backup/Content) or full plugin/theme name list. Core
    // Backup returns '' (nothing to show beyond the summary itself: it already
    // displays the full, short directory list) so no popup trigger is rendered for
    // it at all.
    function detailsText(imp) {
        if (imp.mode === 'plugin_backup' || imp.mode === 'theme_backup') {
            return (imp.subjects || []).join(', ');
        }
        if (imp.mode === 'core_backup') {
            return '';
        }
        return (imp.tables || []).join(', ');
    }

    function loadImports() {
        ajax('deployguard_list_imports', {}, function (data) {
            document.getElementById('deployguard-imp-loading').style.display = 'none';
            var imports = data.imports || [];
            if (imports.length === 0) {
                document.getElementById('deployguard-imp-empty').style.display = '';
                document.getElementById('deployguard-imports-card').style.display = 'none';
            } else {
                renderRows(imports);
                document.getElementById('deployguard-imp-empty').style.display = 'none';
                document.getElementById('deployguard-imports-card').style.display = '';
            }
        }, function (err) {
            document.getElementById('deployguard-imp-loading').style.display = 'none';
            showError(S.loadFailedError(err));
        });
    }

    function renderRows(imports) {
        var tbody = document.getElementById('deployguard-imports-tbody');
        tbody.innerHTML = '';
        imports.forEach(function (imp, i) {
            var row = document.createElement('div');
            row.className = 'deployguard-list-row' + (i % 2 === 1 ? ' deployguard-row-alt' : '');

            var summary = summaryText(imp);
            var details = detailsText(imp);
            var summaryHtml = details
                ? '<button type="button" class="deployguard-imp-summary-toggle" data-imp-index="' + i + '">' + escHtml(summary) + ' <span class="dashicons dashicons-external" style="font-size:14px;vertical-align:middle"></span></button>'
                : escHtml(summary);

            var actionsHtml;
            if (imp.status === 'pending') {
                actionsHtml = '<div class="deployguard-btn-row">'
                    + '<button type="button" class="button button-small button-primary deployguard-imp-accept">' + escHtml(S.acceptButtonText) + '</button>'
                    + '<button type="button" class="button button-small deployguard-imp-rollback">' + escHtml(S.rollbackButtonText) + '</button>'
                    + '</div>';
            } else {
                var when = imp.resolved_at ? formatDate(imp.resolved_at) : '';
                actionsHtml = '<span class="description">' + escHtml(imp.reason || '') + (when ? ' (' + escHtml(when) + ')' : '') + '</span>';
            }

            var createdCell = imp.package_name
                ? '<strong>' + escHtml(imp.package_name) + '</strong><br><span class="description">' + escHtml(formatDate(imp.timestamp)) + '</span>'
                : escHtml(formatDate(imp.timestamp));

            // Only resolved (non-pending) entries are deletable — a pending
            // row gets an empty cell instead of a checkbox, mirroring
            // ImportHistory::delete()'s own server-side refusal to ever
            // remove a pending entry.
            var cbCell = imp.status !== 'pending'
                ? '<input type="checkbox" class="deployguard-imp-cb" value="' + escHtml(imp.id) + '" />'
                : '';

            row.innerHTML = '<div class="deployguard-col deployguard-col-cb">' + cbCell + '</div>'
                + '<div class="deployguard-col deployguard-col-created" data-label="' + escHtml(S.columnCreated) + '">' + createdCell + '</div>'
                + '<div class="deployguard-col deployguard-col-type" data-label="' + escHtml(S.columnType) + '">' + formatTypeBadge(imp.mode) + '</div>'
                + '<div class="deployguard-col deployguard-col-summary" data-label="' + escHtml(S.columnSummary) + '">' + summaryHtml + '</div>'
                + '<div class="deployguard-col deployguard-col-status" data-label="' + escHtml(S.columnStatus) + '">' + formatStatusBadge(imp.status) + '</div>'
                + '<div class="deployguard-col deployguard-col-resolution" data-label="' + escHtml(S.columnResolution) + '">' + actionsHtml + '</div>';
            tbody.appendChild(row);
        });

        tbody.querySelectorAll('.deployguard-imp-summary-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var imp = imports[parseInt(btn.getAttribute('data-imp-index'), 10)];
                if (!imp) { return; }
                openPopup(summaryText(imp), detailsText(imp));
            });
        });

        tbody.querySelectorAll('.deployguard-imp-accept').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!confirm(S.confirmAccept)) { return; }
                btn.disabled = true;
                ajax('deployguard_import_accept', {}, function () {
                    showNotice(S.acceptedNotice);
                    loadImports();
                }, function (err) {
                    btn.disabled = false;
                    showError(err);
                });
            });
        });

        tbody.querySelectorAll('.deployguard-imp-rollback').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!confirm(S.confirmRollback)) { return; }
                btn.disabled = true;
                // Matches import-wizard.js's own inline Rollback button: an alert()
                // (not just a quiet inline banner) plus a full page reload, so it's
                // unmistakable the rollback happened and every row on the page
                // (status badges, other pending entries) reflects the real post-
                // rollback state rather than relying on this one AJAX re-fetch.
                ajax('deployguard_import_rollback', {}, function () {
                    alert(S.rollbackCompleteAlert);
                    location.reload();
                }, function (err) {
                    btn.disabled = false;
                    showError(err);
                });
            });
        });
    }

    function getCheckedIds() {
        return Array.from(document.querySelectorAll('.deployguard-imp-cb:checked'))
            .map(function (cb) { return cb.value; });
    }

    // Select-all only ever matches resolved-row checkboxes (pending rows
    // render no checkbox at all — see renderRows()), so it naturally can
    // never select a pending entry.
    document.getElementById('deployguard-imp-cb-all').addEventListener('change', function () {
        var checked = this.checked;
        document.querySelectorAll('.deployguard-imp-cb').forEach(function (cb) {
            cb.checked = checked;
        });
    });

    document.getElementById('deployguard-imp-delete-selected').addEventListener('click', function () {
        var ids = getCheckedIds();
        if (!ids.length) {
            showError(S.noneSelectedError);
            return;
        }
        if (!confirm(S.confirmDeleteHistory(ids.length))) { return; }

        var btn = this;
        btn.disabled = true;
        ajax('deployguard_import_history_delete', { ids: ids }, function () {
            btn.disabled = false;
            showNotice(S.deletedHistoryNotice);
            loadImports();
        }, function (err) {
            btn.disabled = false;
            showError(err);
        });
    });

    loadImports();
})();
