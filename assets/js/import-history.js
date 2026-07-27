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

    function ajax(action, data, onSuccess, onError) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                body.append(k, data[k]);
            }
        }
        fetch(deployguard.ajax_url, { method: 'POST', body: body })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (resp.success) { onSuccess(resp.data); }
                else { onError((resp.data && resp.data.message) || 'Unknown error'); }
            })
            .catch(function (e) { onError(e.message || 'Network error'); });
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

    var MODE_LABELS = {
        swap:   'Full Restore',
        upsert: 'Selective',
    };

    var STATUS_LABELS = {
        pending:     'Pending',
        accepted:    'Accepted',
        rolled_back: 'Rolled Back',
        expired:     'Auto-accepted',
        superseded:  'Superseded',
    };

    function formatStatusBadge(status) {
        var label = STATUS_LABELS[status] || status;
        return '<span class="deployguard-imp-status deployguard-imp-status-' + escHtml(status) + '">' + escHtml(label) + '</span>';
    }

    function loadImports() {
        ajax('deployguard_list_imports', {}, function (data) {
            document.getElementById('deployguard-imp-loading').style.display = 'none';
            var imports = data.imports || [];
            if (imports.length === 0) {
                document.getElementById('deployguard-imp-empty').style.display = '';
                document.getElementById('deployguard-imports-table').style.display = 'none';
            } else {
                renderRows(imports);
                document.getElementById('deployguard-imp-empty').style.display = 'none';
                document.getElementById('deployguard-imports-table').style.display = '';
            }
        }, function (err) {
            document.getElementById('deployguard-imp-loading').style.display = 'none';
            showError('Failed to load imports: ' + err);
        });
    }

    function renderRows(imports) {
        var tbody = document.getElementById('deployguard-imports-tbody');
        tbody.innerHTML = '';
        imports.forEach(function (imp, i) {
            var row = document.createElement('div');
            row.className = 'deployguard-list-row' + (i % 2 === 1 ? ' deployguard-row-alt' : '');
            var tables = (imp.tables || []).join(', ');

            var actionsHtml;
            if (imp.status === 'pending') {
                actionsHtml = '<div class="deployguard-btn-row">'
                    + '<button type="button" class="button button-small button-primary deployguard-imp-accept">Accept</button>'
                    + '<button type="button" class="button button-small deployguard-imp-rollback">Rollback</button>'
                    + '</div>';
            } else {
                var when = imp.resolved_at ? formatDate(imp.resolved_at) : '';
                actionsHtml = '<span class="description">' + escHtml(imp.reason || '') + (when ? ' (' + escHtml(when) + ')' : '') + '</span>';
            }

            row.innerHTML = '<div class="deployguard-col deployguard-col-created" data-label="Created">' + escHtml(formatDate(imp.timestamp)) + '</div>'
                + '<div class="deployguard-col deployguard-col-mode" data-label="Mode">' + escHtml(MODE_LABELS[imp.mode] || imp.mode) + '</div>'
                + '<div class="deployguard-col deployguard-col-tables" data-label="Tables">' + escHtml(tables) + '</div>'
                + '<div class="deployguard-col deployguard-col-status" data-label="Status">' + formatStatusBadge(imp.status) + '</div>'
                + '<div class="deployguard-col deployguard-col-resolution" data-label="Actions / Resolution">' + actionsHtml + '</div>';
            tbody.appendChild(row);
        });

        tbody.querySelectorAll('.deployguard-imp-accept').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!confirm('Accept this import? This finalizes it and removes the rollback backup.')) { return; }
                btn.disabled = true;
                ajax('deployguard_import_accept', {}, function () {
                    showNotice('Import accepted.');
                    loadImports();
                }, function (err) {
                    btn.disabled = false;
                    showError(err);
                });
            });
        });

        tbody.querySelectorAll('.deployguard-imp-rollback').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!confirm('Are you sure you want to rollback? This reverts the database changes from this import. Files already written to disk (media, plugin, or theme files, if any) are not affected and will remain as imported.')) { return; }
                btn.disabled = true;
                ajax('deployguard_import_rollback', {}, function () {
                    showNotice('Rollback complete. The database changes from this import have been reverted. Files already written to disk, if any, are not affected.');
                    loadImports();
                }, function (err) {
                    btn.disabled = false;
                    showError(err);
                });
            });
        });
    }

    loadImports();
})();
