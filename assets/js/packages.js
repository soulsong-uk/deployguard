/*
 * DeployGuard — Packages screen client logic.
 * Lists/deletes files in wp-content/deployguard-packages via PackageAjax
 * (list_packages/delete_packages) and links each row to the Import Wizard
 * for a one-click restore. No server-rendered data — templates/packages/list.php
 * is a static shell this script populates entirely via fetch().
 */
(function () {
    'use strict';

    function ajax(action, data, onSuccess, onError) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                var val = data[k];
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
                else { onError((resp.data && resp.data.message) || 'Unknown error'); }
            })
            .catch(function (e) { onError(e.message || 'Network error'); });
    }

    function showError(msg) {
        var el = document.getElementById('deployguard-pkg-error');
        document.getElementById('deployguard-pkg-error-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-pkg-notice').style.display = 'none';
    }

    function showNotice(msg) {
        var el = document.getElementById('deployguard-pkg-notice');
        document.getElementById('deployguard-pkg-notice-msg').textContent = msg;
        el.style.display = '';
        document.getElementById('deployguard-pkg-error').style.display = 'none';
    }

    function formatBytes(bytes) {
        if (bytes >= 1073741824) { return (bytes / 1073741824).toFixed(1) + ' GB'; }
        if (bytes >= 1048576)    { return (bytes / 1048576).toFixed(1) + ' MB'; }
        if (bytes >= 1024)       { return (bytes / 1024).toFixed(1) + ' KB'; }
        return bytes + ' B';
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

    var TYPE_LABELS = {
        plugin_backup: 'Plugin',
        theme_backup:  'Theme',
        full_backup:   'Full Backup',
        selective:     'Content',
        core_backup:   'WP Core',
    };

    function formatTypeBadge(pkg) {
        if (!pkg.mode) { return ''; }
        var label   = TYPE_LABELS[pkg.mode] || pkg.mode;
        var subs    = pkg.subjects || [];
        var tooltip = subs.length ? ' title="' + escHtml(subs.join(', ')) + '"' : '';
        var badge   = '<span class="deployguard-type-badge deployguard-type-' + escHtml(pkg.mode) + '"' + tooltip + '>' + escHtml(label) + '</span>';
        if (pkg.auto) {
            badge += '<span class="deployguard-type-badge deployguard-auto-badge" title="Created automatically before an update">Auto</span>';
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

    function appendGroupHeader(tbody, label, note) {
        var row = document.createElement('div');
        row.className = 'deployguard-list-group-header';
        row.innerHTML = escHtml(label)
            + (note ? '<span class="deployguard-pkg-group-note">' + escHtml(note) + '</span>' : '');
        tbody.appendChild(row);
    }

    function displayName(filename) {
        return filename.replace(/\.deployguard\.zip$/, '');
    }

    function installerFilename(filename) {
        return displayName(filename) + '-dg-installer.php';
    }

    function appendPackageRow(tbody, pkg, index) {
        var row = document.createElement('div');
        row.className = 'deployguard-list-row' + (index % 2 === 1 ? ' deployguard-row-alt' : '');
        row.dataset.filename = pkg.filename;

        var installerBtn = '';
        var copyBtn = '';
        if (pkg.mode && pkg.mode !== 'selective') {
            installerBtn = '<a href="' + escHtml(buildInstallerDownloadUrl(pkg.filename)) + '" class="button button-small" title="Standalone installer for restoring this package on a new server">'
                + '<span class="dashicons dashicons-admin-generic"></span> Installer</a>';
            copyBtn = '<button type="button" class="button button-small deployguard-copy-installer-name" data-installer-name="' + escHtml(installerFilename(pkg.filename)) + '" title="Copy installer filename to clipboard">'
                + '<span class="dashicons dashicons-clipboard"></span> Copy</button>';
        }

        var downloadsHtml = '<div class="deployguard-btn-col">'
            + '<a href="' + escHtml(buildDownloadUrl(pkg.filename)) + '" class="button button-small" download="' + escHtml(pkg.filename) + '">'
            + '<span class="dashicons dashicons-download"></span> Export</a>'
            + installerBtn
            + '</div>';

        var actionsHtml = '<div class="deployguard-btn-col">'
            + '<button type="button" class="button button-small deployguard-restore-one" data-filename="' + escHtml(pkg.filename) + '">'
            + '<span class="dashicons dashicons-backup"></span> Restore</button>'
            + copyBtn
            + '</div>';

        row.innerHTML = '<div class="deployguard-col deployguard-col-cb">'
            + '<input type="checkbox" class="deployguard-pkg-cb" value="' + escHtml(pkg.filename) + '" />'
            + '</div>'
            + '<div class="deployguard-col deployguard-col-name"><strong>' + escHtml(displayName(pkg.filename)) + '</strong></div>'
            + '<div class="deployguard-col deployguard-col-type" data-label="Type">' + formatTypeBadge(pkg) + '</div>'
            + '<div class="deployguard-col deployguard-col-size" data-label="Size">' + formatBytes(pkg.size) + '</div>'
            + '<div class="deployguard-col deployguard-col-created" data-label="Created">' + escHtml(formatDate(pkg.created)) + '</div>'
            + '<div class="deployguard-col deployguard-col-downloads" data-label="Downloads">' + downloadsHtml + '</div>'
            + '<div class="deployguard-col deployguard-col-actions" data-label="Actions">' + actionsHtml + '</div>';
        tbody.appendChild(row);
    }

    function renderRows(packages) {
        var tbody = document.getElementById('deployguard-packages-tbody');
        tbody.innerHTML = '';

        var autoPkgs   = packages.filter(function (pkg) { return !!pkg.auto; });
        var manualPkgs = packages.filter(function (pkg) { return !pkg.auto; });

        if (manualPkgs.length) {
            appendGroupHeader(tbody, 'Manual Exports & Backups', '');
            manualPkgs.forEach(function (pkg, i) { appendPackageRow(tbody, pkg, i); });
        }

        if (autoPkgs.length) {
            var retentionDays = (window.deployguard && deployguard.autoBackupRetentionDays) || 0;
            var note = retentionDays > 0
                ? 'Deleted automatically after ' + retentionDays + ' day' + (retentionDays === 1 ? '' : 's') + ' (the most recent for each item is always kept)'
                : '';
            appendGroupHeader(tbody, 'Automatic Backups', note);
            autoPkgs.forEach(function (pkg, i) { appendPackageRow(tbody, pkg, i); });
        }

        document.querySelectorAll('.deployguard-restore-one').forEach(function (btn) {
            btn.addEventListener('click', function () {
                window.location.href = deployguard.admin_url
                    + 'admin.php?page=deployguard-import'
                    + '&restore=' + encodeURIComponent(this.dataset.filename);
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
                        flash('Copied!');
                    }, function () {
                        flash('Failed');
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
                        flash('Copied!');
                    } catch (e) {
                        flash('Failed');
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
        var label = filenames.length === 1 ? '"' + filenames[0] + '"' : filenames.length + ' packages';
        if (!confirm('Delete ' + label + '? This cannot be undone.')) { return; }

        ajax('deployguard_delete_packages', { filenames: filenames }, function (data) {
            if (data.deleted && data.deleted.length) {
                removeRows(data.deleted);
                showNotice('Deleted: ' + data.deleted.join(', '));
            }
            if (data.errors && data.errors.length) {
                showError('Some files could not be deleted: ' + data.errors.join('; '));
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
        showError('Failed to load packages: ' + err);
    });

    // Select all / none
    document.getElementById('deployguard-cb-all').addEventListener('change', function () {
        document.querySelectorAll('.deployguard-pkg-cb').forEach(function (cb) {
            cb.checked = document.getElementById('deployguard-cb-all').checked;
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
