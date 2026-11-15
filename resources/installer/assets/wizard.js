(function () {
'use strict';

// INSTALLER_SECRET and INSTALLER_NEEDS_DB_PASSWORD are globals defined by an
// inline <script> in Wizard.php, loaded just before this file. In
// database-password mode the secret is empty and every request carries the
// password typed into step 0 instead (State::verifyAccess()).
var sitePassword = '';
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

// ── Log buffering + detail toggle ────────────────────────────────────────────
// Every tick message is kept with its kind ('milestone' | 'detail'). With the
// "Show detailed log" box unticked (default), each unbroken run of 'detail'
// lines collapses to a single line — the most recent one, plus a step count —
// so the log stays a readable list of what actually happened while still
// showing what's happening right now. Ticking the box replays everything.
var logs = {
    'log-files': { entries: [], el: null },
    'log-sql':   { entries: [], el: null }
};
var showDetail = false;
try { showDetail = localStorage.getItem('dg_installer_log_detail') === '1'; } catch (e) {}

function renderLog(paneId) {
    var pane = logs[paneId];
    if (!pane) { return; }
    if (!pane.el) { pane.el = document.getElementById(paneId); }
    if (!pane.el) { return; }
    var arr = pane.entries, out = [], i = 0;
    while (i < arr.length) {
        if (arr[i].kind === 'detail' && !showDetail) {
            var j = i;
            while (j < arr.length && arr[j].kind === 'detail') { j++; }
            var run = arr.slice(i, j);
            var last = run[run.length - 1].text;
            out.push(run.length > 1 ? last + '  (' + run.length + ' steps)' : last);
            i = j;
        } else {
            out.push(arr[i].text);
            i++;
        }
    }
    pane.el.textContent = out.join('\n');
    pane.el.scrollTop = pane.el.scrollHeight;
}

function logTick(paneId, msg, kind) {
    if (!msg || !logs[paneId]) { return; }
    logs[paneId].entries.push({ text: msg, kind: kind === 'detail' ? 'detail' : 'milestone' });
    renderLog(paneId);
}

function bindDetailToggle(id) {
    var cb = document.getElementById(id);
    if (!cb) { return; }
    cb.checked = showDetail;
    cb.addEventListener('change', function () {
        showDetail = cb.checked;
        try { localStorage.setItem('dg_installer_log_detail', showDetail ? '1' : '0'); } catch (e) {}
        ['log-detail-files', 'log-detail-sql'].forEach(function (other) {
            var o = document.getElementById(other);
            if (o) { o.checked = showDetail; }
        });
        renderLog('log-files');
        renderLog('log-sql');
    });
}
bindDetailToggle('log-detail-files');
bindDetailToggle('log-detail-sql');

// ── Tick-driven spinner ──────────────────────────────────────────────────────
// tick() nudges the spinner one step per tick response, so it turns only while
// the server keeps answering. If a tick is overdue (STALL_MS with no response)
// the spinner goes amber and a note counts up, so a stalled restore looks
// stalled — pauses mid-rotation and goes amber — instead of spinning forever.
var STALL_MS = 10000;

function makeTicker(spinId, noteId) {
    var spin = document.getElementById(spinId);
    var note = document.getElementById(noteId);
    var stallTimer = null, elapsedTimer = null, stalledAt = 0;

    function clearTimers() {
        if (stallTimer)  { clearTimeout(stallTimer);   stallTimer = null; }
        if (elapsedTimer) { clearInterval(elapsedTimer); elapsedTimer = null; }
    }
    function running() {
        if (!spin) { return; }
        spin.classList.add('spin');
        spin.style.animationPlayState = 'running';
        spin.classList.remove('stalled');
        if (note) { note.hidden = true; }
    }
    function showElapsed() {
        if (!note) { return; }
        var s = Math.round((Date.now() - stalledAt) / 1000) + Math.round(STALL_MS / 1000);
        note.textContent = 'No response from the server for ' + s + 's — the restore may still be working on a large step, or it may have stopped.';
        note.hidden = false;
    }
    // Re-armed on every tick: while responses keep coming the spinner just
    // keeps turning; only a genuinely overdue tick freezes it.
    function arm() {
        clearTimers();
        stallTimer = setTimeout(function () {
            if (spin) { spin.style.animationPlayState = 'paused'; spin.classList.add('stalled'); }
            stalledAt = Date.now();
            showElapsed();
            elapsedTimer = setInterval(showElapsed, 1000);
        }, STALL_MS);
    }
    return {
        start: function () {
            if (spin) { spin.hidden = false; spin.classList.remove('errored'); }
            if (note) { note.hidden = true; note.textContent = ''; }
            running();
            arm();
        },
        tick: function () {
            running();
            arm();
        },
        stop: function () {
            clearTimers();
            if (spin) { spin.hidden = true; spin.classList.remove('spin'); }
            if (note) { note.hidden = true; }
        },
        fail: function () {
            clearTimers();
            if (spin) {
                spin.style.animationPlayState = 'paused';
                spin.classList.remove('stalled');
                spin.classList.add('errored');
            }
            if (note) { note.hidden = true; }
        }
    };
}
var filesTicker = makeTicker('spin-files', 'stall-files');
var sqlTicker   = makeTicker('spin-sql', 'stall-sql');

function ajax(action, data, onOk, onErr) {
    var fd = new FormData();
    fd.append('installer_action', action);
    if (INSTALLER_NEEDS_DB_PASSWORD) {
        fd.append('site_db_password', sitePassword);
    } else {
        fd.append('secret', INSTALLER_SECRET);
    }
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
// Runs straight away, or after step 0's password is accepted in
// database-password mode. onGateFail lets step 0 show a wrong password and
// let the person try again rather than dead-ending on step 1.
function runScan(onGateFail) {
ajax('scan', {}, function (d) {
    showStep(1);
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
    // File name of the selected package, shown at the top of every step.
    function showPkgName() {
        var el = document.getElementById('pkg-name');
        var opt = sel.options[sel.selectedIndex];
        if (!el || !opt) { return; }
        var full = opt.textContent || '';
        el.textContent = '';
        var b = document.createElement('strong');
        b.textContent = 'Import file: ';
        el.appendChild(b);
        el.appendChild(document.createTextNode(full.replace(/\s+\([^()]*\)\s*$/, '')));
        el.style.display = '';
    }
    zipPath = sel.value;
    if (zipPath) { updateModeUI(zipModes[zipPath] || 'unknown'); showPkgName(); }
    sel.addEventListener('change', function () {
        zipPath = this.value;
        updateModeUI(zipModes[zipPath] || 'unknown');
        showPkgName();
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
    if (onGateFail) { onGateFail(msg); return; }
    document.getElementById('s1-loading').style.display = 'none';
    showErr(msg, 's1-err');
});
}

if (INSTALLER_NEEDS_DB_PASSWORD) {
    document.getElementById('db-gate-form').addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = document.getElementById('btn-db-gate');
        var err = document.getElementById('db-gate-err');
        sitePassword = document.getElementById('db-gate-password').value;
        err.style.display = 'none';
        btn.disabled = true;
        runScan(function (msg) {
            btn.disabled = false;
            err.querySelector('p').textContent = msg;
            err.style.display = '';
        });
    });
} else {
    runScan(null);
}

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
        destructive_import: destructiveImport ? '1' : '',
        admin_username: adminUsername, admin_email: adminEmail, admin_password: adminPassword
    }, function (d) {
        token = d.token;
        showStep(3);
        filesTicker.start();
        pollFiles();
    }, function (msg) {
        self.disabled = false;
        showErr(msg, 's2-err');
        document.getElementById('s2-err').style.display = '';
    });
});

// ── Completion (shared by both the files-only and full-backup flows) ─────────
function showComplete(adminUrlBase, nginxConfig, message, warnings) {
    // Rows/files the restore couldn't put back (State::problemWarnings()) —
    // shown instead of a plain "success" (audit P2-M1).
    warnings = warnings || [];
    var list = document.getElementById('step5-warnings-list');
    list.textContent = '';
    warnings.forEach(function (w) {
        var li = document.createElement('li');
        li.textContent = w;
        list.appendChild(li);
    });
    document.getElementById('step5-warnings').style.display = warnings.length ? '' : 'none';
    document.getElementById('step5-message').textContent = warnings.length
        ? 'The restore finished, but some items could not be restored — see below.'
        : message;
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
        filesTicker.tick();
        var prog = document.getElementById('prog-files');
        prog.value = d.progress;
        document.getElementById('prog-files-lbl').textContent = d.message + ' (' + d.progress + '%)';
        logTick('log-files', d.message, d.kind);
        if (d.done) {
            filesTicker.stop();
            if (Object.prototype.hasOwnProperty.call(BACKUP_MODE_LABELS, currentMode)) {
                // Files-only package — no SQL phase at all, go straight to completion.
                showComplete(destUrl, '', 'Files restored successfully into your existing WordPress installation.', d.warnings);
            } else {
                // Normalize SQL progress from 66–100 → 0–100
                document.getElementById('prog-sql').value = 0;
                showStep(4);
                sqlTicker.start();
                pollSql();
            }
        } else {
            setTimeout(pollFiles, 400);
        }
    }, function (msg) { filesTicker.fail(); showErr('File extraction failed: ' + msg); });
}

// ── Step 4: SQL import ────────────────────────────────────────────────────────
function pollSql() {
    ajax('tick_sql', {}, function (d) {
        sqlTicker.tick();
        // Server returns 66–100; normalize to 0–100 for the step-4 bar
        var pct = Math.round(Math.max(0, d.progress - 66) / 34 * 100);
        document.getElementById('prog-sql').value = pct;
        document.getElementById('prog-sql-lbl').textContent = d.message + ' (' + pct + '%)';
        logTick('log-sql', d.message, d.kind);
        if (d.done) {
            sqlTicker.stop();
            showComplete(d.site_url, d.nginx_config, 'Your site has been restored successfully.', d.warnings);
        } else {
            setTimeout(pollSql, 400);
        }
    }, function (msg) { sqlTicker.fail(); showErr('Database import failed: ' + msg); });
}

// ── Dark mode toggle ─────────────────────────────────────────────────────────
// No stored choice = follow the OS/browser (the CSS media query does that on
// its own). Clicking forces the opposite of whatever's currently showing and
// remembers it; an early inline script in Wizard.php re-applies it before
// first paint on the next load.
(function () {
    var root = document.documentElement;
    var btn  = document.getElementById('theme-toggle');
    if (!btn) { return; }
    var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function isDarkNow() {
        var forced = root.getAttribute('data-theme');
        if (forced === 'dark')  { return true; }
        if (forced === 'light') { return false; }
        return !!(mq && mq.matches);
    }
    var SUN  = String.fromCharCode(0x2600); // relabel avoids a non-ASCII literal in this file
    var MOON = String.fromCharCode(0x263E);
    function sync() {
        btn.textContent = isDarkNow() ? (SUN + ' Light mode') : (MOON + ' Dark mode');
    }
    btn.addEventListener('click', function () {
        var next = isDarkNow() ? 'light' : 'dark';
        root.setAttribute('data-theme', next);
        try { localStorage.setItem('dg_installer_theme', next); } catch (e) {}
        sync();
    });
    if (mq) {
        try { mq.addEventListener('change', sync); }
        catch (e) { if (mq.addListener) { mq.addListener(sync); } }
    }
    sync();
})();

// ── Step 5: cleanup ───────────────────────────────────────────────────────────
document.getElementById('btn-cleanup').addEventListener('click', function () {
    var self = this; self.disabled = true;
    ajax('cleanup', {}, function (d) {
        self.textContent = 'Deleted.';
        if (d.redirect) { setTimeout(function () { location.href = d.redirect; }, 1200); }
    }, function (msg) { self.disabled = false; showErr('Could not delete installer: ' + msg); });
});

})();
