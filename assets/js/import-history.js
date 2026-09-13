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

    // Shared ajax()/escHtml() — see util.js's own docblock. This screen's
    // ajax() previously had none of the reverse-proxy-timeout or hung-request
    // protections export-wizard.js/import-wizard.js already had.
    var ajax    = window.DeployGuardUtil.ajax;
    var escHtml = window.DeployGuardUtil.escHtml;

    // el.focus() (both here and showNotice() below) — see packages.js's
    // identical showError()/showNotice() for the reasoning.
    function showError(msg) {
        var el = document.getElementById('deployguard-imp-error');
        document.getElementById('deployguard-imp-error-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-imp-notice').style.display = 'none';
        el.focus();
    }

    function showNotice(msg) {
        var el = document.getElementById('deployguard-imp-notice');
        document.getElementById('deployguard-imp-notice-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-imp-error').style.display = 'none';
        el.focus();
    }

    // Table/plugin/theme-list popup (see templates/imports/history.php for the markup) —
    // replaced the old inline expand-in-place toggle so the Summary column no longer
    // needs to grow to fit an expanding list, freeing that space for the Created
    // column's package filenames instead (see admin.css's column-width docblock).
    var popupOverlay  = document.getElementById('deployguard-imp-popup-overlay');
    var popupDialog   = popupOverlay.querySelector('.deployguard-imp-popup-dialog');
    var popupTitle    = document.getElementById('deployguard-imp-popup-title');
    var popupBody     = document.getElementById('deployguard-imp-popup-body');
    var popupCloseBtn = document.getElementById('deployguard-imp-popup-close');

    // Same focus-management reasoning as packages.js's identical popup —
    // role="dialog"/aria-modal="true" alone don't trap Tab or move focus in
    // most browsers, so this file still does it explicitly.
    var lastFocusedBeforePopup = null;

    function focusableElements() {
        return Array.prototype.filter.call(
            popupDialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])'),
            function (el) { return el.offsetParent !== null; }
        );
    }

    function openPopup(title, body) {
        lastFocusedBeforePopup = document.activeElement;
        popupTitle.textContent = title;
        popupBody.textContent = body;
        popupOverlay.classList.add('deployguard-imp-popup-open');
        popupCloseBtn.focus();
    }

    function closePopup() {
        popupOverlay.classList.remove('deployguard-imp-popup-open');
        if (lastFocusedBeforePopup) { lastFocusedBeforePopup.focus(); }
    }

    document.getElementById('deployguard-imp-popup-close').addEventListener('click', closePopup);
    popupOverlay.addEventListener('click', function (e) {
        if (e.target === popupOverlay) { closePopup(); }
    });
    document.addEventListener('keydown', function (e) {
        if (!popupOverlay.classList.contains('deployguard-imp-popup-open')) { return; }
        if (e.key === 'Escape') { closePopup(); return; }
        if (e.key === 'Tab') {
            var focusable = focusableElements();
            if (!focusable.length) { return; }
            var first = focusable[0];
            var last  = focusable[focusable.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    function formatDate(ts) {
        var d = new Date(ts * 1000);
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
             + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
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
            row.setAttribute('role', 'row');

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
                ? '<input type="checkbox" class="deployguard-imp-cb" value="' + escHtml(imp.id) + '" aria-label="' + escHtml(S.selectImportLabel(S.typeLabels[imp.mode] || imp.mode, formatDate(imp.timestamp))) + '" />'
                : '';

            row.innerHTML = '<div class="deployguard-col deployguard-col-cb" role="cell">' + cbCell + '</div>'
                + '<div class="deployguard-col deployguard-col-created" role="cell" data-label="' + escHtml(S.columnCreated) + '">' + createdCell + '</div>'
                + '<div class="deployguard-col deployguard-col-type" role="cell" data-label="' + escHtml(S.columnType) + '">' + formatTypeBadge(imp.mode) + '</div>'
                + '<div class="deployguard-col deployguard-col-summary" role="cell" data-label="' + escHtml(S.columnSummary) + '">' + summaryHtml + '</div>'
                + '<div class="deployguard-col deployguard-col-status" role="cell" data-label="' + escHtml(S.columnStatus) + '">' + formatStatusBadge(imp.status) + '</div>'
                + '<div class="deployguard-col deployguard-col-resolution" role="cell" data-label="' + escHtml(S.columnResolution) + '">' + actionsHtml + '</div>';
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
                ajax('deployguard_import_rollback', {}, function (data) {
                    // TableSwapper::doRollbackSwap() sets this when one or more
                    // tables had no backup to restore from (see its own docblock) —
                    // a real, if rare, partial-rollback case that must not look
                    // identical to a clean one.
                    alert((data && data.warning) ? data.warning : S.rollbackCompleteAlert);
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
