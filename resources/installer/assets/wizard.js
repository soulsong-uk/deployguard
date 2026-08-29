(function () {
'use strict';

// INSTALLER_SECRET is a global defined by an inline <script> in Wizard.php,
// loaded just before this file.
var token       = '';
var zipPath     = '';
var destUrl     = '';
var db          = {};
var currentMode = 'full_backup';
var zipModes    = {};

var BACKUP_MODE_LABELS = {
    plugin_backup: 'plugin',
    theme_backup:  'theme',
    core_backup:   'WordPress core',
    media_backup:  'media'
};

function updateModeUI(mode) {
    currentMode = mode;
    var isBackupMode = Object.prototype.hasOwnProperty.call(BACKUP_MODE_LABELS, mode);

    document.getElementById('db-box').style.display   = (mode === 'full_backup') ? '' : 'none';
    document.getElementById('dest-box').style.display = (mode === 'full_backup') ? '' : 'none';

    var modeNotice   = document.getElementById('s1-mode-notice');
    var unsupNotice  = document.getElementById('s1-unsupported-notice');
    var preflightBtn = document.getElementById('btn-preflight');

    if (isBackupMode) {
        document.getElementById('s1-mode-notice-msg').textContent =
            'This package contains ' + BACKUP_MODE_LABELS[mode] + ' files only. It will be extracted directly into your existing WordPress installation - no database changes will be made.';
        modeNotice.style.display  = '';
        unsupNotice.style.display = 'none';
        preflightBtn.disabled     = false;
    } else if (mode === 'full_backup') {
        modeNotice.style.display  = 'none';
        unsupNotice.style.display = 'none';
        preflightBtn.disabled     = false;
    } else {
        modeNotice.style.display = 'none';
        document.getElementById('s1-unsupported-notice-msg').textContent =
            (mode === 'selective')
                ? 'Selective packages must be restored via the Import Wizard inside wp-admin (Selective Deploy -> Import) - this installer only supports Full Backup, Plugin Backup, Theme Backup, Core Backup, and Media Files packages.'
                : 'This package type is not supported by this installer.';
        unsupNotice.style.display = '';
        preflightBtn.disabled     = true;
    }
}

function showStep(n) {
    document.querySelectorAll('.step').forEach(function (s) { s.classList.remove('active'); });
    document.getElementById('step-' + n).classList.add('active');
}

function showErr(msg, elId) {
    var el = document.getElementById(elId || 'global-err');
    el.querySelector('p').textContent = msg;
    el.style.display = '';
}

function esc(str) {
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function fmtBytes(b) {
    if (b >= 1073741824) return (b/1073741824).toFixed(1)+' GB';
    if (b >= 1048576)    return (b/1048576).toFixed(1)+' MB';
    if (b >= 1024)       return (b/1024).toFixed(1)+' KB';
    return b+' B';
}

function appendLog(id, msg) {
    var el = document.getElementById(id);
    el.textContent += msg + '\n';
    el.scrollTop = el.scrollHeight;
}

function ajax(action, data, onOk, onErr) {
    var fd = new FormData();
    fd.append('installer_action', action);
    fd.append('secret', INSTALLER_SECRET);
    if (token) { fd.append('token', token); }
    for (var k in data) {
        if (Object.prototype.hasOwnProperty.call(data, k)) { fd.append(k, data[k]); }
    }
    fetch(location.pathname, { method: 'POST', body: fd })
        .then(function (r) { return r.json(); })
        .then(function (resp) {
            if (resp.success) { onOk(resp.data); }
            else { (onErr || function (m) { showErr(m); })(resp.message || 'Unknown error'); }
        })
        .catch(function (e) { (onErr || function (m) { showErr(m); })(e.message || 'Network error'); });
}

// ── Step 1: scan ─────────────────────────────────────────────────────────────
ajax('scan', {}, function (d) {
    document.getElementById('s1-loading').style.display = 'none';
    document.getElementById('s1-content').style.display = '';
    destUrl = d.dest_url;
    document.getElementById('dest-url').value = d.dest_url;

    var sel = document.getElementById('zip-select');
    d.zips.forEach(function (z) {
        var o = document.createElement('option');
        o.value = z.path;
        o.textContent = z.name + '  (' + fmtBytes(z.size) + ')';
        sel.appendChild(o);
        zipModes[z.path] = z.mode || 'unknown';
    });
    zipPath = sel.value;
    if (zipPath) { updateModeUI(zipModes[zipPath] || 'unknown'); }
    sel.addEventListener('change', function () {
        zipPath = this.value;
        updateModeUI(zipModes[zipPath] || 'unknown');
    });

    if (d.wp_config_exists) {
        document.getElementById('cfg-note').style.display = '';
    }
    if (d.db_from_config && d.db_from_config.DB_NAME) {
        var c = d.db_from_config;
        document.getElementById('db-host').value   = c.DB_HOST   || 'localhost';
        document.getElementById('db-name').value   = c.DB_NAME   || '';
        document.getElementById('db-user').value   = c.DB_USER   || '';
        document.getElementById('db-pass').value   = c.DB_PASSWORD || '';
        document.getElementById('db-prefix').value = c.TABLE_PREFIX || 'wp_';
        // These are re-read from the live wp-config.php server-side regardless
        // of what's submitted (see cfg-note above) — disable rather than let
        // the user edit values that would silently be discarded on import.
        ['db-host', 'db-name', 'db-user', 'db-pass', 'db-prefix'].forEach(function (id) {
            document.getElementById(id).disabled = true;
        });
    }
}, function (msg) {
    document.getElementById('s1-loading').style.display = 'none';
    showErr(msg, 's1-err');
});

document.getElementById('btn-preflight').addEventListener('click', function () {
    var self = this; self.disabled = true;
    zipPath = document.getElementById('zip-select').value;
    destUrl = document.getElementById('dest-url').value;
    db = {
        host:   document.getElementById('db-host').value,
        user:   document.getElementById('db-user').value,
        pass:   document.getElementById('db-pass').value,
        name:   document.getElementById('db-name').value,
        prefix: document.getElementById('db-prefix').value
    };
    ajax('preflight', {
        zip_path: zipPath,
        db_host:  db.host, db_user: db.user, db_pass: db.pass, db_name: db.name
    }, function (d) {
        self.disabled = false;
        currentMode = d.mode || currentMode;
        renderChecks(d.checks);
        if (Object.prototype.hasOwnProperty.call(BACKUP_MODE_LABELS, currentMode)) {
            // Files-only package — no URL rewriting happens, nothing to map.
            document.getElementById('url-map-box').style.display = 'none';
        } else {
            // Auto-match protocol: if source is https but auto-detected dest is http, upgrade dest
            var sourceUrl = d.source_url || '';
            if (/^https:\/\//i.test(sourceUrl) && /^http:\/\//i.test(destUrl)) {
                destUrl = 'https://' + destUrl.replace(/^https?:\/\//i, '');
            }
            document.getElementById('s2-source-url').value = sourceUrl || '(not detected)';
            document.getElementById('s2-dest-url').value   = destUrl;
            document.getElementById('url-map-box').style.display = '';
        }

        var activePlugins = d.active_plugins || [];
        var pluginsList = document.getElementById('plugins-list');
        pluginsList.innerHTML = '';
        if (activePlugins.length) {
        }
        else {
            document.getElementById('plugins-box').style.display = 'none';
        }

        if (currentMode === 'full_backup') {
            document.getElementById('destructive-box').style.display = '';
            document.getElementById('destructive-import-advisory').style.display = d.wp_content_exists ? '' : 'none';
        } else {
            document.getElementById('destructive-box').style.display = 'none';
        }

        showStep(2);
        if (d.all_ok) {
            document.getElementById('btn-begin').disabled = false;
        } else {
            showErr('Some checks failed. Fix the issues listed above before proceeding.', 's2-err');
        }
    }, function (msg) { self.disabled = false; showErr(msg, 's1-err'); });
});

function renderChecks(checks) {
    var tbody = document.getElementById('checks-tbody');
    tbody.innerHTML = '';
    checks.forEach(function (c) {
        var tr = document.createElement('tr');
        tr.innerHTML = '<td><span class="' + (c.ok ? 'ok' : 'fail') + '">' + (c.ok ? '&#10003;' : '&#10007;') + '</span></td>'
            + '<td><strong>' + esc(c.name) + '</strong></td>'
            + '<td class="chk-note">' + esc(c.note || '') + '</td>';
        tbody.appendChild(tr);
    });
}

document.getElementById('btn-back').addEventListener('click', function () { showStep(1); });
document.getElementById('s2-dest-url').addEventListener('input', function () { destUrl = this.value.trim(); });

// ── Step 2 → 3: begin ────────────────────────────────────────────────────────
document.getElementById('btn-begin').addEventListener('click', function () {
    var self = this; self.disabled = true;
    destUrl = document.getElementById('s2-dest-url').value.trim() || destUrl;
    var pluginsToDisable = Array.from(document.querySelectorAll('.plugin-disable-cb:checked')).map(function (cb) { return cb.value; });
    var destructiveImport = document.getElementById('destructive-import-cb').checked;
    ajax('start', {
        zip_path: zipPath, dest_url: destUrl,
        db_host: db.host, db_user: db.user, db_pass: db.pass,
        db_name: db.name, db_prefix: db.prefix,
        plugins_to_disable: JSON.stringify(pluginsToDisable),
        destructive_import: destructiveImport ? '1' : ''
    }, function (d) {
        token = d.token;
        showStep(3);
        pollFiles();
    }, function (msg) {
        self.disabled = false;
        showErr(msg, 's2-err');
        document.getElementById('s2-err').style.display = '';
    });
});

// ── Completion (shared by both the files-only and full-backup flows) ─────────
function showComplete(adminUrlBase, nginxConfig, message) {
    document.getElementById('step5-message').textContent = message;
    var adminBase = (adminUrlBase || destUrl).replace(/\/$/, '');
    document.getElementById('link-admin').href = adminBase + '/wp-admin/';
    if (nginxConfig) {
        document.getElementById('nginx-config-snippet').textContent = nginxConfig;
        document.getElementById('nginx-notice').style.display = '';
    }
    showStep(5);
}

// ── Step 3: file extraction ───────────────────────────────────────────────────
function pollFiles() {
    ajax('tick_files', {}, function (d) {
        var prog = document.getElementById('prog-files');
        prog.value = d.progress;
        document.getElementById('prog-files-lbl').textContent = d.message + ' (' + d.progress + '%)';
        appendLog('log-files', d.message);
        if (d.done) {
            if (Object.prototype.hasOwnProperty.call(BACKUP_MODE_LABELS, currentMode)) {
                // Files-only package — no SQL phase at all, go straight to completion.
                showComplete(destUrl, '', 'Files restored successfully into your existing WordPress installation.');
            } else {
                // Normalize SQL progress from 66–100 → 0–100
                document.getElementById('prog-sql').value = 0;
                showStep(4);
                pollSql();
            }
        } else {
            setTimeout(pollFiles, 400);
        }
    }, function (msg) { showErr('File extraction failed: ' + msg); });
}

// ── Step 4: SQL import ────────────────────────────────────────────────────────
function pollSql() {
    ajax('tick_sql', {}, function (d) {
        // Server returns 66–100; normalize to 0–100 for the step-4 bar
        var pct = Math.round(Math.max(0, d.progress - 66) / 34 * 100);
        document.getElementById('prog-sql').value = pct;
        document.getElementById('prog-sql-lbl').textContent = d.message + ' (' + pct + '%)';
        appendLog('log-sql', d.message);
        if (d.done) {
            showComplete(d.site_url, d.nginx_config, 'Your site has been restored successfully.');
        } else {
            setTimeout(pollSql, 400);
        }
    }, function (msg) { showErr('Database import failed: ' + msg); });
}

// ── Step 5: cleanup ───────────────────────────────────────────────────────────
document.getElementById('btn-cleanup').addEventListener('click', function () {
    var self = this; self.disabled = true;
    ajax('cleanup', {}, function (d) {
        self.textContent = 'Deleted.';
        if (d.redirect) { setTimeout(function () { location.href = d.redirect; }, 1200); }
    }, function (msg) { self.disabled = false; showErr('Could not delete installer: ' + msg); });
});

})();
