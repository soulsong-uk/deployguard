/*
 * DeployGuard — Safe Update.
 * Injects a confirmation modal onto WordPress's native Plugins
 * (plugins.php) and Updates (update-core.php) screens, intercepting their
 * own update links/forms to run a backup first (via ExportAjax) before
 * letting the native update proceed (the page's own submit/click once
 * confirmed — Safe Update has no update endpoint of its own). Assumption: this only works by scraping
 * markup WordPress itself renders on those two screens — there is no hook
 * for "before the user clicks Update" — so `deployguardAttached` tracks
 * whether expected anchor markup was actually found, and shows a warning
 * if neither page attached (see the forward-compatibility notes on
 * SafeUpdateAdmin/CompatibilityNotice for what could break this).
 */
/* global deployguard */
(function () {
    'use strict';

    var S = window.DeployGuardStrings.safeUpdate;

    // Gated on deployguard.debug (WP_DEBUG-sourced, see SafeUpdateAdmin::enqueueAssets())
    // — these are attach-diagnostics for this file's own DOM-scraping of
    // plugins.php/update-core.php, not something every admin should see logged
    // on every load of screens this plugin doesn't own.
    function dgDebugLog() {
        if (typeof deployguard !== 'undefined' && deployguard.debug) {
            console.log.apply(console, arguments);
        }
    }

    // ------------------------------------------------------------------ modal

    var overlay, titleEl, statusEl, bar, log, closeBtn;
    var pollTimer      = null;
    var onComplete     = null;
    var jobActive      = false;
    var keepModalOpen  = false;
    // Set once startBackup()'s init call returns a job_id, cleared on done/error —
    // lets onBackupError() ask the server to clean up a job that failed mid-tick
    // (e.g. a large multi-plugin backup hitting a gateway timeout) instead of
    // leaving its temp dir/partial .tmp.zip/state option sitting for 4 hours.
    var currentJobId   = null;
    // True while the running backup was started by an intercepted Update
    // button (automatic backups on): the plain Update button is hidden then,
    // so a failure must point at the Auto-backup settings instead.
    var currentIsAutoBackup = false;

    // Set true when a reliable, content-independent piece of expected WP admin
    // markup is found (not dependent on which plugins/themes happen to be
    // installed or have pending updates). If neither page sets this, WordPress's
    // admin markup has likely changed and our injected UI silently failed to
    // attach — see showAttachFailureNotice().
    var deployguardAttached   = false;

    window.addEventListener('beforeunload', function (e) {
        if (!jobActive) { return; }
        e.preventDefault();
        e.returnValue = S.beforeUnloadWarning;
    });

    function buildModal() {
        overlay = document.createElement('div');
        overlay.id = 'deployguard-su-overlay';
        overlay.innerHTML = [
            '<div id="deployguard-su-dialog">',
            '  <h2 id="deployguard-su-title">' + S.modalTitle + '</h2>',
            '  <div id="deployguard-su-status"></div>',
            '  <div id="deployguard-su-bar-wrap"><div id="deployguard-su-bar"></div></div>',
            '  <div id="deployguard-su-log"></div>',
            '  <div id="deployguard-su-footer">',
            '    <button id="deployguard-su-close" disabled>' + S.closeButton + '</button>',
            '  </div>',
            '</div>',
        ].join('');
        document.body.appendChild(overlay);

        titleEl  = document.getElementById('deployguard-su-title');
        statusEl = document.getElementById('deployguard-su-status');
        bar      = document.getElementById('deployguard-su-bar');
        log      = document.getElementById('deployguard-su-log');
        closeBtn = document.getElementById('deployguard-su-close');

        closeBtn.addEventListener('click', function () {
            overlay.classList.remove('deployguard-su-open');
            if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; }
        });
    }

    function openModal(title) {
        titleEl.textContent  = title;
        statusEl.textContent = S.preparing;
        bar.style.width      = '0';
        log.innerHTML        = '';
        closeBtn.disabled    = true;
        overlay.classList.add('deployguard-su-open');
    }

    function setProgress(pct) {
        bar.style.width = Math.min(100, Math.max(0, pct)) + '%';
    }

    function appendLog(msg, cls) {
        var p = document.createElement('p');
        if (cls) { p.className = cls; }
        p.textContent = msg;
        log.appendChild(p);
        log.scrollTop = log.scrollHeight;
    }

    // ------------------------------------------------------------------ AJAX

    // Same reasoning as export-wizard.js's classifyHttpError()/isTimeoutLikeStatus() —
    // a scan/build step on a large enough backup (e.g. Safe Update bundling a dozen-
    // plus plugins into ONE job) can genuinely exceed a host's own reverse-proxy/FPM
    // read timeout, which returns the PROXY's own HTML error page, never reaching
    // this plugin's PHP at all. Previously that HTML fell straight into a bare
    // r.json() call, which threw a raw "Unexpected token '<'" SyntaxError — the
    // actual reported bug behind this: a 17-plugin Safe Update backup failing at
    // the backup stage with an opaque JSON-parse error instead of a real message.
    function classifyHttpError(status, statusText) {
        if (status === 502 || status === 503 || status === 504 || (status >= 520 && status <= 527)) {
            return S.errorGatewayTimeout(status);
        }
        if (status === 401 || status === 403) {
            return S.errorAuthExpired;
        }
        if (status >= 500) {
            return S.errorServerError(status);
        }
        return S.errorHttpGeneric(status, statusText);
    }

    function post(action, data, callback) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        Object.keys(data).forEach(function (k) {
            var v = data[k];
            if (Array.isArray(v)) {
                v.forEach(function (item) { body.append(k + '[]', item); });
            } else {
                body.append(k, v);
            }
        });

        // Without this, a request the proxy silently holds open past its own limit
        // (never returning a response at all) produces no resolve, no reject, no
        // error — from the user's seat, indistinguishable from the modal just
        // hanging forever. Mirrors export-wizard.js's ajax() exactly.
        var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var timedOut   = false;
        var timer      = controller ? setTimeout(function () { timedOut = true; controller.abort(); }, 90000) : null;

        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body, signal: controller ? controller.signal : undefined })
            .then(function (r) {
                if (timer) { clearTimeout(timer); }
                // Read as text first regardless of status — a non-2xx response might
                // still be this plugin's own JSON error payload (a WP fatal wrapped by
                // wp_send_json_error with a non-200 status), or it might be a reverse
                // proxy's plain HTML error page with no JSON at all. Only the latter
                // falls back to a generic HTTP-status message instead of throwing.
                return r.text().then(function (text) {
                    var parsed = null;
                    try { parsed = JSON.parse(text); } catch (e) { /* not JSON — proxy/server error page */ }
                    if (parsed) { return parsed; }
                    if (!r.ok) { onBackupError(classifyHttpError(r.status, r.statusText)); return null; }
                    onBackupError(S.errorInvalidResponse);
                    return null;
                });
            })
            .then(function (resp) { if (resp !== null) { callback(resp); } })
            .catch(function (err) {
                if (timer) { clearTimeout(timer); }
                if (timedOut || (err && err.name === 'AbortError')) { onBackupError(S.errorTimedOut); return; }
                onBackupError(S.requestFailed(err.message));
            });
    }

    // ------------------------------------------------------------------ backup

    // Best-effort: the server's own tick() already cleans up on a caught PHP
    // exception, but a network-level failure (a reverse-proxy 502/503/504, or
    // a dropped/aborted connection) never reaches that catch at all — ask the
    // server to clean up this job's temp dir/partial .tmp.zip/state option
    // directly rather than leaving it for the hourly cleanup cron's 4h+ age
    // gate (a large multi-plugin backup's partial .tmp.zip can be sizeable).
    // Deliberately a raw fetch(), not post() — this must never itself trigger
    // another onBackupError() call (and so another cancelJob()) if the
    // cleanup request fails too. Response ignored either way; safe to call
    // even if the job already cleaned itself up.
    function cancelJob(jobId) {
        var body = new URLSearchParams();
        body.append('action', 'deployguard_export_cancel');
        body.append('nonce', deployguard.nonce);
        body.append('job_id', jobId);
        fetch(deployguard.ajax_url, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () {});
    }

    function onBackupError(msg) {
        jobActive = false;
        setProgress(100);
        statusEl.textContent = S.backupFailedStatus;
        appendLog(msg, 'deployguard-su-error');
        appendLog(currentIsAutoBackup ? S.noChangesMadeAutoBackupLog : S.noChangesMadeLog);
        closeBtn.disabled = false;
        if (currentJobId) {
            cancelJob(currentJobId);
            currentJobId = null;
        }
    }

    function onBackupDone() {
        jobActive    = false;
        currentJobId = null;
        setProgress(100);
        statusEl.textContent = S.backupCompleteStatus;
        appendLog(S.backupSavedLog, 'deployguard-su-success');
        if (keepModalOpen) {
            // Caller keeps driving the same open modal (e.g. reinstall's second phase).
            if (onComplete) { onComplete(); }
            return;
        }
        setTimeout(function () {
            overlay.classList.remove('deployguard-su-open');
            if (onComplete) { onComplete(); }
        }, 1200);
    }

    function poll(jobId) {
        post('deployguard_export_tick', { job_id: jobId }, function (resp) {
            if (!resp || !resp.success) {
                onBackupError((resp && resp.data && resp.data.message) || S.tickError);
                return;
            }
            var data = resp.data || {};
            setProgress(data.progress || 0);

            // Generic status (scan / manifest / zip phases) → update status line only.
            // Named per-item results (messages[]) → append one log line each.
            if (data.message) { statusEl.textContent = data.message; }
            if (Array.isArray(data.messages)) {
                data.messages.forEach(function (m) { if (m) { appendLog(m); } });
            }

            if (data.error) { onBackupError(data.error); return; }
            if (data.done) { onBackupDone(); return; }
            pollTimer = setTimeout(function () { poll(jobId); }, 1500);
        });
    }

    function startBackup(title, initParams, completeFn, keepOpen) {
        onComplete    = completeFn;
        keepModalOpen = !!keepOpen;
        currentIsAutoBackup = !!(initParams && initParams.auto_backup === '1');
        if (!keepOpen) {
            // Modal is already open when keepOpen is set (caller is mid-flow, e.g. reinstall) — don't reset the log.
            openModal(title);
        }
        statusEl.textContent = S.initialisingStatus;
        post('deployguard_export_init', initParams, function (resp) {
            if (!resp || !resp.success) {
                onBackupError((resp && resp.data && resp.data.message) || S.initFailed);
                return;
            }
            var jobId = resp.data && resp.data.job_id;
            if (!jobId) { onBackupError(S.noJobIdReturned); return; }
            jobActive    = true;
            currentJobId = jobId;
            statusEl.textContent = S.backingUpStatus;
            poll(jobId);
        });
    }

    // ------------------------------------------------------------------ helpers

    // Which tier gets what (2026-11-14):
    //   every tier  — Safe Update for one plugin (Plugins screen, per row) and
    //                 for one theme at a time (Dashboard → Updates, Themes).
    //   Pro only    — Dashboard → Updates' bulk "Safe Update Plugins" and
    //                 "Safe Update WordPress", several themes at once, and
    //                 Reinstall. That code sits in DG_PRO_ONLY blocks, so the
    //                 free/wporg builds don't contain it at all.
    //   free only   — locked "(Pro)" versions of the bulk-plugins and core
    //                 buttons (DG_UPSELL block: kept in the free build, removed
    //                 from wporg, which shows nothing in their place).
    // The server enforces the same limits (ExportAjax::ajax_init()).
    function makeSafeBtn(label, clickFn, locked) {
        var btn = document.createElement('button');
        btn.type        = 'button';
        btn.className   = 'button button-secondary deployguard-su-safe-btn' + (locked ? ' deployguard-su-locked' : '');
        btn.textContent = locked ? S.proSuffix(label) : label;
        btn.addEventListener('click', clickFn);
        return btn;
    }

    function makeBackupCheckbox() {
        var label = document.createElement('label');
        label.className = 'deployguard-backup-label';
        var chk = document.createElement('input');
        chk.type      = 'checkbox';
        chk.className = 'deployguard-backup-chk';
        chk.checked   = false;
        label.appendChild(chk);
        label.appendChild(document.createTextNode(S.safeBackupCheckboxLabel));
        return label;
    }

    // Safe Update's per-action "bundle the plugin's real files, or rely on a
    // WordPress.org re-download at restore time" toggle. Distinct from
    // makeBackupCheckbox() above, which is the theme table's own "back this up
    // at all, yes/no" switch — unchecked here does NOT mean "no backup": the
    // package still gets built, it just records the plugin's slug and exact
    // installed version instead of its files (ExportManager::applyPluginRepoAvailability()
    // resolves the WordPress.org download URL at export time, and
    // ImportManager::tickRestorePluginRepoDownload() re-downloads that exact
    // version on restore). Initial state comes from Settings → Features →
    // Safe Update Backup Method.
    function makeBundleCheckbox() {
        var label = document.createElement('label');
        label.className = 'deployguard-backup-label deployguard-bundle-label';
        label.title     = S.bundleFilesCheckboxTitle;
        var chk = document.createElement('input');
        chk.type      = 'checkbox';
        chk.className = 'deployguard-bundle-chk';
        chk.checked   = !!deployguard.safe_update_bundle_default;
        label.appendChild(chk);
        label.appendChild(document.createTextNode(S.bundleFilesCheckboxLabel));
        return label;
    }

    // Mirrors the '1'/'' POST-value convention this codebase already uses for
    // boolean POST fields (e.g. export-wizard.js's deployguardChecked(...) ? '1' : '').
    // An absent/null checkbox means "bundle" — which is what non-Pro tiers get
    // force-set to server-side anyway (see ExportAjax::jobFromPost()).
    function bundleFlag(chk) {
        return (!chk || chk.checked) ? '1' : '';
    }

    // Insert our button immediately after a native submit element.
    // Tries each comma-separated selector in order and uses the first match.
    function insertAfter(newNode, referenceNode) {
        referenceNode.parentNode.insertBefore(newNode, referenceNode.nextSibling);
    }

    // Pro: update types that automatic backups already cover (Settings >
    // Auto-backup) get a short note instead of Safe Update — the plain Update
    // button already makes the backup (AutoBackupHooks). Always false on free.
    function autoBackupCovers(type) {
        return !!(deployguard.auto_backup && deployguard.auto_backup[type]);
    }

    // The "Back up before updating" switch in each note (2026-12-01): starts
    // from Settings > Auto-backup, changes nothing saved, and lasts for this
    // page view only. Read at click time, so flipping it applies at once.
    var autoBackupSwitchedOff = {};
    function autoBackupActive(type) {
        return autoBackupCovers(type) && !autoBackupSwitchedOff[type];
    }

    // Switched off: tell the server to skip its silent automatic backup for
    // exactly these items (AutoBackupHooks::ajaxSkipAutoBackup()), then run
    // WordPress's own update. If the request fails, the update still runs and
    // the server simply backs up as usual.
    function skipBackupThenUpdate(type, slugs, run) {
        post('deployguard_skip_auto_backup', { type: type, slugs: slugs }, function () { run(); });
    }

    // "DeployGuard – …" so it isn't mistaken for a WordPress message. One
    // line that follows the setting and this page's override (2026-12-01):
    // "Automatic backups are on: … Change backup settings", with
    // "[ ] Override for this page" on the next line. Ticking Override switches backups off for updates started on
    // this page only (nothing is saved) and the text says so; unticking puts
    // the setting back. Where plugins are updated, the "on" text also says how
    // plugin files are kept (Settings > Auto-backup > "Bundle plugin files").
    // kind is 'plugins', 'themes' or 'core', the same keys as auto_backup.
    function makeAutoBackupNote(kind) {
        var note = document.createElement('p');
        note.className   = 'description deployguard-autobackup-note';
        note.style.clear = 'both'; // own line, not beside the Plugins screen's floated filter links

        var status = document.createElement('span');
        function showStatus() {
            var text = autoBackupSwitchedOff[kind] ? S.autoBackupOverriddenNote : S.autoBackupOnNote;
            if (!autoBackupSwitchedOff[kind] && kind === 'plugins') {
                text += ' ' + (deployguard.auto_backup_bundle ? S.autoBackupBundledStatus : S.autoBackupRepoStatus);
            }
            status.textContent = text + ' ';
        }
        showStatus();
        note.appendChild(status);

        if (deployguard.auto_backup_settings_url) {
            var a = document.createElement('a');
            a.href        = deployguard.auto_backup_settings_url;
            a.textContent = S.autoBackupChangeLink;
            note.appendChild(a);
        }

        // On its own line below the sentence (safe-update.css).
        var label = document.createElement('label');
        label.className = 'deployguard-autobackup-switch';
        label.title     = S.autoBackupSwitchHint;
        var cb = document.createElement('input');
        cb.type    = 'checkbox';
        cb.checked = !!autoBackupSwitchedOff[kind];
        cb.addEventListener('change', function () {
            autoBackupSwitchedOff[kind] = cb.checked;
            showStatus();
        });
        label.appendChild(cb);
        label.appendChild(document.createTextNode(' ' + S.autoBackupSwitchLabel));
        note.appendChild(label);

        return note;
    }

    // Sends WordPress's own form as a click on its Update button would.
    // form.submit() leaves out the clicked button's name/value, and
    // update-core.php only runs a core update or reinstall when
    // $_POST['upgrade'] (the button's name) is present: without it the
    // page comes back blank and nothing is installed, after the backup.
    // Plugins/themes don't check it, but get it too, exactly like a click.
    // form.submit() (not requestSubmit) on purpose: no submit event, so our
    // own submit interceptors don't run again.
    function submitLikeClick(form) {
        var btn = form.querySelector('input[type="submit"][name], button[type="submit"][name]');
        if (btn && !form.querySelector('input[type="hidden"][data-deployguard-submitter]')) {
            var hidden = document.createElement('input');
            hidden.type  = 'hidden';
            hidden.name  = btn.name;
            hidden.value = btn.value;
            hidden.setAttribute('data-deployguard-submitter', '1');
            form.appendChild(hidden);
        }
        form.submit();
    }

    // Puts the note just before a section's own submit control.
    function noteBeforeSubmit(form, selectors, kind) {
        if (!form) { return; }
        var submit = null;
        selectors.forEach(function (sel) { if (!submit) { submit = form.querySelector(sel); } });
        if (submit && submit.parentNode) { submit.parentNode.insertBefore(makeAutoBackupNote(kind), submit); }
    }

    function injectAfterSubmit(form, selectors, btnLabel, clickFn, extraNode, placeBefore, locked) {
        var submit = null;
        selectors.forEach(function (sel) {
            if (!submit) { submit = form.querySelector(sel); }
        });
        dgDebugLog('[DEPLOYGUARD] "' + btnLabel + '" — form:', form ? form.id : 'none', 'submit found:', submit);
        if (!submit) { return; }

        var btn  = makeSafeBtn(btnLabel, clickFn, locked);
        var wrap = document.createElement('span');
        wrap.className = 'deployguard-su-btn-wrap';
        wrap.appendChild(btn);
        // Only the update-core.php plugins section passes this (its bundle-files
        // checkbox); the themes/core call sites pass nothing and are unaffected.
        if (extraNode) { wrap.appendChild(extraNode); }

        // The plugins and themes sections lead with Safe Update, ahead of the native button.
        if (placeBefore) {
            wrap.classList.add('deployguard-su-btn-wrap--before');
            submit.parentNode.insertBefore(wrap, submit);
            return;
        }

        // If we matched the <p class="submit"> wrapper, put the button inside it.
        // If we matched the <input> directly, insert after it.
        if (submit.tagName === 'P') {
            submit.appendChild(wrap);
        } else {
            insertAfter(wrap, submit);
        }
    }

    // ------------------------------------------------------------------ update-core.php: plugins (Pro)


    // ------------------------------------------------------------------ update-core.php: themes

    function injectUpdateCoreThemes() {
        var form  = document.querySelector('form[action*="do-theme-upgrade"]') ||
                    document.getElementById('upgrade-themes');
        var table = document.getElementById('update-themes-table');
        if (!form) { return; }
        if (autoBackupCovers('themes')) {
            noteBeforeSubmit(form, ['input#upgrade-themes', 'input[name="upgrade"][value*="Theme"]', 'input[type="submit"]'], 'themes');
            return;
        }

        if (table) {
            table.querySelectorAll('tbody tr').forEach(function (row) {
                var cb = row.querySelector('input[type="checkbox"]');
                if (!cb || !cb.value) { return; }
                var cell = row.querySelector('.col-description') || row.querySelector('td:last-child');
                if (!cell) { return; }
                cell.appendChild(makeBackupCheckbox());
            });
        }

        injectAfterSubmit(form,
            ['input#upgrade-themes', 'input[name="upgrade"][value*="Theme"]', 'input[type="submit"]'],
            S.safeUpdateThemesButton,
            function () {
                var backupSlugs = [];
                var anySelected = false;
                if (table) {
                    table.querySelectorAll('tbody tr').forEach(function (row) {
                        var mainCb   = row.querySelector('input[type="checkbox"]');
                        var backupCb = row.querySelector('.deployguard-backup-chk');
                        if (!mainCb || !mainCb.checked || !mainCb.value) { return; }
                        anySelected = true;
                        if (backupCb && backupCb.checked) { backupSlugs.push(mainCb.value); }
                    });
                }
                if (!anySelected) { alert(S.selectThemeToUpdate); return; }
                // Nothing to back up, so this wouldn't be a safe update. Stops rather
                // than updating unprotected; the native button is there for that.
                if (!backupSlugs.length) { alert(S.noThemeTickedForBackup); return; }
                // Free/wporg back up one theme at a time (several is Pro). The
                // server refuses more than one too (ExportAjax::ajax_init()).
                if (!deployguard.is_pro && backupSlugs.length > 1) {
                    var oneThemeMsg = S.oneThemeAtATime;
                    alert(oneThemeMsg);
                    return;
                }
                var title = backupSlugs.length === 1
                    ? S.backingUpTheme(backupSlugs[0])
                    : S.backingUpThemesCount(backupSlugs.length);
                startBackup(title,
                    { su_dedup: '1', theme_backup: '1', theme_backup_slugs: backupSlugs, package_name: 'safe-update-themes' },
                    function () { submitLikeClick(form); }
                );
            },
            null,
            true
        );
    }

    // ------------------------------------------------------------------ update-core.php: core

    // The core update form, or null. Tier-neutral: also how update-core.php
    // proves its markup hasn't drifted (see init()), on every tier.
    function findCoreForm() {
        var form = document.querySelector('form[action*="do-core-upgrade"]') ||
                   document.querySelector('form[action*="do-core-reinstall"]');
        dgDebugLog('[DEPLOYGUARD] update-core core section — form:', form ? form.action : 'none',
            '| #upgrade el:', document.getElementById('upgrade'),
            '| any form[name=upgrade]:', document.querySelector('form[name="upgrade"]'));
        return form;
    }

    function detectUpdateCoreMarkup() {
        // Some hosts/security setups remove update_core entirely (while
        // leaving plugin/theme updates untouched), so WordPress never
        // renders the core form — a permanent, legitimate site configuration,
        // not evidence that our markup detection has drifted. Otherwise
        // WordPress always renders exactly one of the two core forms on this
        // screen, whether or not a core update is available — a reliable
        // signal this page's markup hasn't drifted.
        if (!deployguard.can_update_core || findCoreForm()) {
            deployguardAttached = true;
        }
    }



    // ------------------------------------------------------------------ plugins.php: per-row "Safe Update"

    // Every tier: one plugin per click.
    function injectPluginsPage() {
        // The list table's bulk-action form is baseline plugins.php markup,
        // present whatever is installed — the tier-neutral signal that this
        // page's markup hasn't drifted (Reinstall, which used to provide it,
        // is Pro-only and stripped from free/wporg).
        if (document.getElementById('bulk-action-form')) { deployguardAttached = true; }

        // Automatic backups cover plugin updates: one note above the list, no
        // per-row Safe Update link ("Update now" already backs up first).
        if (autoBackupCovers('plugins')) {
            var listForm = document.getElementById('bulk-action-form');
            if (listForm && listForm.parentNode) { listForm.parentNode.insertBefore(makeAutoBackupNote('plugins'), listForm); }
            return;
        }

        // Each plugin with an available update has a .plugin-update-tr row below it.
        // The row carries data-plugin="slug/file.php" and data-slug="slug".
        // Inside it is an <a class="update-link"> pointing to the single-plugin update URL.
        var rows = document.querySelectorAll('tr.plugin-update-tr[data-plugin]');
        dgDebugLog('[DEPLOYGUARD] plugins.php update rows:', rows.length);

        rows.forEach(function (row) {
            var pluginFile = row.dataset.plugin;
            var slug       = row.dataset.slug || pluginFile.split('/')[0];
            var updateLink = row.querySelector('a.update-link');
            if (!updateLink) { return; }

            // Per-row here (unlike update-core.php's single batch-wide control),
            // since each row's click builds its own single-slug ExportJob.
            var bundleLabel = deployguard.is_pro ? makeBundleCheckbox() : null;
            var bundleChk   = bundleLabel ? bundleLabel.querySelector('.deployguard-bundle-chk') : null;

            var link = document.createElement('a');
            link.href      = '#';
            link.className = 'deployguard-su-inline-link';
            link.textContent = S.safeUpdateActionLabel;
            link.addEventListener('click', function (e) {
                e.preventDefault();
                startBackup(
                    S.backingUpPlugin(slug),
                    // Pro: the user's own per-row choice, defaulted from Settings →
                    // Features → Safe Update Backup Method (see makeBundleCheckbox()).
                    // Free/wporg: no checkbox, so the files are always bundled
                    // (bundleFlag(null) === '1'). The closure captures bundleChk directly, so this
                    // stays correct even if WordPress re-renders this row's
                    // update-message <p> later: the checkbox lives outside that
                    // <p> as a sibling, exactly like `link` itself.
                    { su_dedup: '1', plugin_backup: '1', plugin_backup_slugs: [slug], package_name: 'safe-update-' + slug, include_plugin_files: bundleFlag(bundleChk) },
                    function () { updateLink.click(); }
                );
            });

            // Insert " | Safe Update" right after the "Update now" link
            updateLink.parentNode.insertBefore(document.createTextNode(' | '), updateLink.nextSibling);
            updateLink.parentNode.insertBefore(link, updateLink.nextSibling.nextSibling);
            if (bundleLabel) { insertAfter(bundleLabel, link); }
        });
    }

    // ------------------------------------------------------------------ plugins.php: reinstall from WordPress.org (Pro)


    // ------------------------------------------------------------------ boot


    function showAttachFailureNotice() {
        var container = document.getElementById('wpbody-content');
        if (!container) { return; }
        var div = document.createElement('div');
        div.className = 'notice notice-warning is-dismissible';
        div.innerHTML = S.attachFailureNotice;
        container.insertBefore(div, container.firstChild);
    }

    // update-core.php shows an upgrade-progress/results screen at these action
    // URLs (reached after Safe Update's own submit, or after a plain native
    // submit) — a different view from the selection page, with none of the
    // table/form markup we check for. Nothing to attach to and nothing to warn
    // about once we're here; the real update is already running or done.
    var UPGRADE_RESULT_ACTIONS = ['do-plugin-upgrade', 'do-theme-upgrade', 'do-core-upgrade', 'do-core-reinstall'];

    function isUpgradeResultPage() {
        return UPGRADE_RESULT_ACTIONS.some(function (action) {
            return window.location.search.indexOf('action=' + action) !== -1;
        });
    }

    function init() {
        var page = window.location.pathname;

        if (page.indexOf('update-core.php') !== -1 && isUpgradeResultPage()) {
            return;
        }

        buildModal();

        if (page.indexOf('plugins.php') !== -1) {
            if (deployguard.safe_update_enabled) {
                injectPluginsPage();
            } else {
                deployguardAttached = true; // disabled via Settings, not markup drift
            }
        } else if (page.indexOf('themes.php') !== -1) {
            // Appearance > Themes has no Safe Update of its own; with automatic
            // backups on for themes (Pro), its "Update now" links get the same
            // visible backup first. Nothing is scraped here, so nothing can drift.
            deployguardAttached = true;
        } else {
            // update-core.php
            detectUpdateCoreMarkup();
            if (deployguard.safe_update_enabled) {
                injectUpdateCoreThemes();
            } else {
                deployguardAttached = true;
            }
        }

        if (!deployguardAttached) {
            showAttachFailureNotice();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

}());
