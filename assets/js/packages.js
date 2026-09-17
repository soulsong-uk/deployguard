/*
 * DeployGuard — Packages screen client logic.
 * Lists/deletes files in wp-content/deployguard-packages via PackageAjax
 * (list_packages/delete_packages) and links each row to the Import Wizard
 * for a one-click restore. No server-rendered data — templates/packages/list.php
 * is a static shell this script populates entirely via fetch().
 */
(function () {
    'use strict';

    var S = window.DeployGuardStrings.packages;

    // Shared ajax()/escHtml()/formatBytes() — see util.js's own docblock. This
    // screen's ajax() previously had none of the reverse-proxy-timeout or
    // hung-request protections export-wizard.js/import-wizard.js already had.
    var ajax        = window.DeployGuardUtil.ajax;
    var escHtml     = window.DeployGuardUtil.escHtml;
    var formatBytes = window.DeployGuardUtil.formatBytes;

    // el.focus() (both here and showNotice() below) brings the message into
    // view and moves screen-reader focus onto it directly — more reliable
    // than depending on role="alert"/aria-live alone to be announced from a
    // display:none -> visible change. See util.js's showError() for the
    // identical reasoning on the wizard screens' shared error banner.
    function showError(msg) {
        var el = document.getElementById('deployguard-pkg-error');
        document.getElementById('deployguard-pkg-error-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-pkg-notice').style.display = 'none';
        el.focus();
    }

    function showNotice(msg) {
        var el = document.getElementById('deployguard-pkg-notice');
        document.getElementById('deployguard-pkg-notice-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-pkg-error').style.display = 'none';
        el.focus();
    }

    // "View Contents" popup — same shell/open/close/Escape pattern as
    // Import History's own popup (see templates/imports/history.php +
    // import-history.js), duplicated with this page's own deployguard-pkg-*
    // IDs/classes rather than shared, matching this codebase's established
    // per-template convention for this exact popup pattern. Unlike Import
    // History's plain-text body, this one needs real structured markup
    // (multiple independently-expandable categories), so the body is filled
    // via renderSummaryBody() below, not a bare .textContent assignment.
    var popupOverlay = document.getElementById('deployguard-pkg-popup-overlay');
    var popupDialog  = popupOverlay.querySelector('.deployguard-pkg-popup-dialog');
    var popupTitle   = document.getElementById('deployguard-pkg-popup-title');
    var popupBody    = document.getElementById('deployguard-pkg-popup-body');
    var popupCloseBtn = document.getElementById('deployguard-pkg-popup-close');

    // The element that had focus right before the popup opened (always the
    // "View Contents" badge that triggered it) — restored on close so a
    // keyboard/screen-reader user lands back where they were, not at the
    // top of the document. role="dialog"/aria-modal="true" alone don't trap
    // Tab or move focus in most browsers — that's still this file's job.
    var lastFocusedBeforePopup = null;

    function focusableElements() {
        return Array.prototype.filter.call(
            popupDialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])'),
            function (el) { return el.offsetParent !== null; }
        );
    }

    function closePopup() {
        popupOverlay.classList.remove('deployguard-pkg-popup-open');
        if (lastFocusedBeforePopup) { lastFocusedBeforePopup.focus(); }
    }

    document.getElementById('deployguard-pkg-popup-close').addEventListener('click', closePopup);
    popupOverlay.addEventListener('click', function (e) {
        if (e.target === popupOverlay) { closePopup(); }
    });
    document.addEventListener('keydown', function (e) {
        if (!popupOverlay.classList.contains('deployguard-pkg-popup-open')) { return; }
        if (e.key === 'Escape') { closePopup(); return; }
        // Tab trap — keep keyboard focus cycling within the dialog while
        // it's open, instead of leaking into the (still-present, just
        // visually covered) page behind the overlay.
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

    // One toggle button + detail block per category present in the summary
    // (only categories relevant to that package's mode are ever present —
    // see PackageSummary::build()). Kept collapsed by default; each opens
    // independently, matching the "summary line, expand to detail" request.
    function renderCategory(key, cat) {
        var line = S.categorySummaryLine(key, cat);
        if (line === null) { return ''; }
        return '<div class="deployguard-pkg-summary-cat">'
            + '<button type="button" class="deployguard-pkg-cat-toggle" data-cat="' + escHtml(key) + '">'
            + '<span class="dashicons dashicons-arrow-right-alt2"></span> ' + escHtml(line)
            + '</button>'
            + '<div class="deployguard-pkg-cat-detail" id="deployguard-pkg-cat-' + escHtml(key) + '" style="display:none">'
            + renderCategoryDetail(key, cat)
            + '</div>'
            + '</div>';
    }

    function sourceBadge(source) {
        var cls  = source === 'download' ? 'deployguard-pkg-source-download' : 'deployguard-pkg-source-bundled';
        var text = source === 'download' ? S.downloadBadge : S.bundledBadge;
        return '<span class="deployguard-pkg-source-badge ' + cls + '">' + escHtml(text) + '</span>';
    }

    function renderIdList(ids) {
        if (!ids.length) { return ''; }
        return '<p><code>' + escHtml(ids.join(', ')) + '</code></p>';
    }

    function renderCategoryDetail(key, cat) {
        if (key === 'plugins' || key === 'themes') {
            var rows = cat.items.map(function (item) {
                return '<tr><td><strong>' + escHtml(item.name) + '</strong> <code>' + escHtml(item.slug) + '</code></td>'
                    + '<td>' + (item.version ? escHtml(item.version) : '') + '</td>'
                    + '<td>' + sourceBadge(item.source) + '</td></tr>';
            }).join('');
            return '<table>' + rows + '</table>';
        }
        if (key === 'posts') {
            var html = '';
            // Menus-only shape (see PackageSummary::postsCategory()'s own
            // docblock) — every post/term here is menu-related, so label
            // them as such instead of the generic post/term wording (which
            // reported live left a bare, unlabeled list of 104 IDs with no
            // indication they were menu items at all).
            if (cat.include_menus && !cat.post_types.length) {
                html += '<p>' + escHtml(S.menuCountLabel(cat.term_count)) + '</p>' + renderIdList(cat.term_ids);
                html += '<p>' + escHtml(S.menuItemCountLabel(cat.post_count)) + '</p>' + renderIdList(cat.post_ids);
                if (cat.menu_location_count) { html += '<p>' + escHtml(S.menuLocationCountLine(cat.menu_location_count)) + '</p>'; }
            } else {
                if (cat.post_types.length) { html += '<p>' + escHtml(S.postTypesLine(cat.post_types)) + '</p>'; }
                html += renderIdList(cat.post_ids);
                if (cat.term_count) { html += '<p>' + escHtml(S.termCountLine(cat.term_count)) + '</p>' + renderIdList(cat.term_ids); }
                // Mixed case: menus included alongside real post types — the
                // totals above already fold in menu items/nav_menu terms
                // (see PackageSummary::postsCategory()'s docblock on why
                // there's no per-ID type mapping to split them cleanly), so
                // just note it rather than re-framing the whole section.
                if (cat.include_menus) { html += '<p class="description">' + escHtml(S.menuMixedNote) + '</p>'; }
            }
            if (cat.attachment_count) { html += '<p>' + escHtml(S.attachmentCountLine(cat.attachment_count)) + '</p>' + renderIdList(cat.attachment_ids); }
            return html;
        }
        if (key === 'files') {
            var groupRows = Object.keys(cat.groups).sort().map(function (prefix) {
                return '<tr><td><code>' + escHtml(prefix) + '</code></td><td>' + cat.groups[prefix] + '</td></tr>';
            }).join('');
            return '<table>' + groupRows + '</table>';
        }
        if (key === 'settings' || key === 'database') {
            return renderIdList(cat.items);
        }
        if (key === 'media') {
            return '<p>' + escHtml(S.allMediaNote(cat.include_image_sizes)) + '</p>';
        }
        return '';
    }

    function wireCategoryToggles() {
        document.querySelectorAll('.deployguard-pkg-cat-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var detail = document.getElementById('deployguard-pkg-cat-' + btn.dataset.cat);
                var icon   = btn.querySelector('.dashicons');
                var open   = detail.style.display !== 'none';
                detail.style.display = open ? 'none' : '';
                if (icon) {
                    icon.className = 'dashicons ' + (open ? 'dashicons-arrow-right-alt2' : 'dashicons-arrow-down-alt2');
                }
            });
        });
    }

    function renderSummaryBody(summary) {
        var order = ['plugins', 'themes', 'posts', 'files', 'settings', 'database', 'media'];
        var html  = '';
        order.forEach(function (key) {
            if (summary[key]) { html += renderCategory(key, summary[key]); }
        });
        popupBody.innerHTML = html || escHtml(S.noContentsAvailable);
        wireCategoryToggles();
    }

    function viewPackageContents(filename) {
        lastFocusedBeforePopup = document.activeElement;
        popupTitle.textContent = filename;
        popupBody.innerHTML    = escHtml(S.loadingContents);
        popupOverlay.classList.add('deployguard-pkg-popup-open');
        // Close button, not the dialog/title — always present and stable
        // regardless of the async content swap below, so focus doesn't need
        // to be re-set once the real summary finishes loading.
        popupCloseBtn.focus();
        ajax('deployguard_package_summary', { filename: filename }, function (data) {
            renderSummaryBody(data.summary || {});
        }, function (err) {
            popupBody.textContent = err;
        });
    }

    function formatDate(ts) {
        var d = new Date(ts * 1000);
        var pad = function (n) { return n < 10 ? '0' + n : String(n); };
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
             + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    // The type badge doubles as the "View Contents" trigger (see
    // .deployguard-view-contents wiring in renderRows()) rather than a
    // separate Actions-column button — it's a <button>, not a <span>, styled
    // to still look like the plain badges elsewhere via the
    // button.deployguard-type-badge reset in this template's inline <style>.
    function formatTypeBadge(pkg) {
        if (!pkg.mode) { return ''; }
        var label   = S.typeLabels[pkg.mode] || pkg.mode;
        var subs    = pkg.subjects || [];
        var tooltip = subs.length ? (subs.join(', ') + ' — ' + S.viewContentsButtonText) : S.viewContentsButtonText;
        var badge   = '<button type="button" class="deployguard-type-badge deployguard-type-' + escHtml(pkg.mode) + ' deployguard-view-contents" data-filename="' + escHtml(pkg.filename) + '" title="' + escHtml(tooltip) + '">'
            + '<span class="dashicons dashicons-list-view"></span> ' + escHtml(label)
            + '</button>';
        if (pkg.auto) {
            badge += '<span class="deployguard-type-badge deployguard-auto-badge" title="' + escHtml(S.autoBadgeTitle) + '">' + escHtml(S.autoBadgeText) + '</span>';
        }
        return badge;
    }

    function buildDownloadUrl(filename) {
        return deployguard.admin_url + 'admin-post.php?action=deployguard_download_package'
            + '&filename=' + encodeURIComponent(filename)
            + '&nonce='    + encodeURIComponent(deployguard.nonce);
    }

    function buildInstallerDownloadUrl(filename) {
        return deployguard.admin_url + 'admin-post.php?action=deployguard_download_installer'
            + '&filename=' + encodeURIComponent(filename)
            + '&nonce='    + encodeURIComponent(deployguard.nonce);
    }

    function displayName(filename) {
        return filename.replace(/\.(dg|deployguard)\.zip$/, '');
    }

    function installerFilename(filename) {
        return displayName(filename) + '-dg-installer.php';
    }

    function appendPackageRow(tbody, pkg, index) {
        var row = document.createElement('div');
        row.className = 'deployguard-list-row' + (index % 2 === 1 ? ' deployguard-row-alt' : '');
        row.setAttribute('role', 'row');
        row.dataset.filename = pkg.filename;

        var installerBtn = '';
        var copyBtn = '';
        if (pkg.mode && pkg.mode !== 'selective') {
            installerBtn = '<a href="' + escHtml(buildInstallerDownloadUrl(pkg.filename)) + '" class="button button-small" title="' + escHtml(S.installerLinkTitle) + '">'
                + '<span class="dashicons dashicons-admin-generic"></span> ' + escHtml(S.installerLinkText) + '</a>';
            copyBtn = '<button type="button" class="button button-small deployguard-copy-installer-name" data-installer-name="' + escHtml(installerFilename(pkg.filename)) + '" title="' + escHtml(S.copyInstallerTitle) + '">'
                + '<span class="dashicons dashicons-clipboard"></span> ' + escHtml(S.copyButtonText) + '</button>';
        }

        var downloadsHtml = '<div class="deployguard-btn-col">'
            + '<a href="' + escHtml(buildDownloadUrl(pkg.filename)) + '" class="button button-small" download="' + escHtml(pkg.filename) + '">'
            + '<span class="dashicons dashicons-download"></span> ' + escHtml(S.exportButtonText) + '</a>'
            + installerBtn
            + '</div>';

        var actionsHtml = '<div class="deployguard-btn-col">'
            + '<button type="button" class="button button-small deployguard-restore-one" data-filename="' + escHtml(pkg.filename) + '">'
            + '<span class="dashicons dashicons-backup"></span> ' + escHtml(S.restoreButtonText) + '</button>'
            + copyBtn
            + '</div>';

        row.innerHTML = '<div class="deployguard-col deployguard-col-cb" role="cell">'
            + '<input type="checkbox" class="deployguard-pkg-cb" value="' + escHtml(pkg.filename) + '" aria-label="' + escHtml(S.selectPackageLabel(displayName(pkg.filename))) + '" />'
            + '</div>'
            + '<div class="deployguard-col deployguard-col-name" role="cell"><strong>' + escHtml(displayName(pkg.filename)) + '</strong></div>'
            + '<div class="deployguard-col deployguard-col-type" role="cell" data-label="' + escHtml(S.columnType) + '">' + formatTypeBadge(pkg) + '</div>'
            + '<div class="deployguard-col deployguard-col-size" role="cell" data-label="' + escHtml(S.columnSize) + '">' + formatBytes(pkg.size) + '</div>'
            + '<div class="deployguard-col deployguard-col-created" role="cell" data-label="' + escHtml(S.columnCreated) + '">' + escHtml(formatDate(pkg.created)) + '</div>'
            + '<div class="deployguard-col deployguard-col-downloads" role="cell" data-label="' + escHtml(S.columnDownloads) + '">' + downloadsHtml + '</div>'
            + '<div class="deployguard-col deployguard-col-actions" role="cell" data-label="' + escHtml(S.columnActions) + '">' + actionsHtml + '</div>';
        tbody.appendChild(row);
    }

    function renderRows(packages) {
        var manualTbody = document.getElementById('deployguard-packages-tbody-manual');
        var autoTbody   = document.getElementById('deployguard-packages-tbody-auto');
        manualTbody.innerHTML = '';
        autoTbody.innerHTML   = '';

        var autoPkgs   = packages.filter(function (pkg) { return !!pkg.auto; });
        var manualPkgs = packages.filter(function (pkg) { return !pkg.auto; });

        var manualCard = document.getElementById('deployguard-packages-manual-card');
        var autoCard   = document.getElementById('deployguard-packages-auto-card');

        manualCard.style.display = manualPkgs.length ? '' : 'none';
        if (manualPkgs.length) {
            manualPkgs.forEach(function (pkg, i) { appendPackageRow(manualTbody, pkg, i); });
        }

        autoCard.style.display = autoPkgs.length ? '' : 'none';
        if (autoPkgs.length) {
            var retentionDays = (window.deployguard && deployguard.autoBackupRetentionDays) || 0;
            var note = retentionDays > 0 ? S.autoRetentionNote(retentionDays) : '';
            document.getElementById('deployguard-auto-retention-note').textContent = note;
            autoPkgs.forEach(function (pkg, i) { appendPackageRow(autoTbody, pkg, i); });
        }

        document.querySelectorAll('.deployguard-restore-one').forEach(function (btn) {
            btn.addEventListener('click', function () {
                window.location.href = deployguard.admin_url
                    + 'admin.php?page=deployguard-import'
                    + '&restore=' + encodeURIComponent(this.dataset.filename);
            });
        });

        document.querySelectorAll('.deployguard-view-contents').forEach(function (btn) {
            btn.addEventListener('click', function () {
                viewPackageContents(this.dataset.filename);
            });
        });

        document.querySelectorAll('.deployguard-copy-installer-name').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var name = this.dataset.installerName;
                var self = this;
                var original = self.innerHTML;
                var flash = function (text) {
                    self.innerHTML = escHtml(text);
                    setTimeout(function () { self.innerHTML = original; }, 1500);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(name).then(function () {
                        flash(S.copiedFlash);
                    }, function () {
                        flash(S.copyFailedFlash);
                    });
                } else {
                    var ta = document.createElement('textarea');
                    ta.value = name;
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    document.body.appendChild(ta);
                    ta.select();
                    try {
                        document.execCommand('copy');
                        flash(S.copiedFlash);
                    } catch (e) {
                        flash(S.copyFailedFlash);
                    }
                    document.body.removeChild(ta);
                }
            });
        });
    }

    var currentPackages = [];

    function removeRows(filenames) {
        // Grouped rendering means a header row can be left orphaned above an
        // empty group after a delete — re-render from the known package list
        // rather than surgically removing individual <tr>s, so group headers
        // stay in sync with their contents.
        currentPackages = currentPackages.filter(function (pkg) {
            return filenames.indexOf(pkg.filename) === -1;
        });

        var empty = currentPackages.length === 0;
        document.getElementById('deployguard-pkg-wrap').style.display  = empty ? 'none' : '';
        document.getElementById('deployguard-pkg-empty').style.display = empty ? '' : 'none';
        if (!empty) { renderRows(currentPackages); }
    }

    function deletePackages(filenames) {
        if (!filenames.length) { return; }
        var label = filenames.length === 1 ? S.deleteLabelSingle(filenames[0]) : S.deleteLabelMultiple(filenames.length);
        if (!confirm(S.confirmDelete(label))) { return; }

        ajax('deployguard_delete_packages', { filenames: filenames }, function (data) {
            if (data.deleted && data.deleted.length) {
                removeRows(data.deleted);
                showNotice(S.deletedNotice(data.deleted.length));
            }
            if (data.errors && data.errors.length) {
                showError(S.deleteErrorsNotice(data.errors.join('; ')));
            }
        }, showError);
    }

    function getCheckedFilenames() {
        return Array.from(document.querySelectorAll('.deployguard-pkg-cb:checked'))
            .map(function (cb) { return cb.value; });
    }

    function applyBulkAction(select) {
        if (select.value === 'delete') {
            deletePackages(getCheckedFilenames());
        }
        select.value = '';
    }

    // Load packages on page ready
    ajax('deployguard_list_packages', {}, function (data) {
        document.getElementById('deployguard-pkg-loading').style.display = 'none';
        var packages = data.packages || [];
        currentPackages = packages;
        if (packages.length === 0) {
            document.getElementById('deployguard-pkg-empty').style.display = '';
        } else {
            renderRows(packages);
            document.getElementById('deployguard-pkg-wrap').style.display = '';
        }
    }, function (err) {
        document.getElementById('deployguard-pkg-loading').style.display = 'none';
        showError(S.loadFailedError(err));
    });

    // Select all / none — one global (spans both cards) plus one scoped to
    // each card's own rows, independent of each other and of one another.
    document.getElementById('deployguard-cb-all').addEventListener('change', function () {
        document.querySelectorAll('.deployguard-pkg-cb').forEach(function (cb) {
            cb.checked = document.getElementById('deployguard-cb-all').checked;
        });
    });

    document.getElementById('deployguard-cb-all-manual').addEventListener('change', function () {
        var checked = this.checked;
        document.querySelectorAll('#deployguard-packages-tbody-manual .deployguard-pkg-cb').forEach(function (cb) {
            cb.checked = checked;
        });
    });

    document.getElementById('deployguard-cb-all-auto').addEventListener('change', function () {
        var checked = this.checked;
        document.querySelectorAll('#deployguard-packages-tbody-auto .deployguard-pkg-cb').forEach(function (cb) {
            cb.checked = checked;
        });
    });

    // Bulk action buttons (top + bottom)
    document.getElementById('deployguard-bulk-apply').addEventListener('click', function () {
        applyBulkAction(document.getElementById('deployguard-bulk-action'));
    });

    document.querySelectorAll('.deployguard-bulk-apply-bottom').forEach(function (btn) {
        btn.addEventListener('click', function () {
            applyBulkAction(btn.previousElementSibling);
        });
    });
})();
