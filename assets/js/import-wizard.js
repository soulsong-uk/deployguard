/*
 * DeployGuard — Import Wizard client logic.
 * Drives the whole import flow against ImportAjax: upload → analyse
 * (read manifest + compatibility checks) → init → the tick poll loop
 * (poll()) that repeatedly calls ajax_tick until done → swap (apply) →
 * accept | rollback, matching the step markup in templates/import/wizard.php.
 *
 * Two independent reasons to warn on navigation, tracked separately:
 *   jobActive       — a tick loop or swap/rollback network call is in flight
 *                     right now (interrupting it mid-request is the risk).
 *   pendingDecision — the import has been applied but not yet accepted or
 *                     rolled back (leaving now means an unresolved backup
 *                     sits there, auto-accepted only after 24h).
 * Both gate the same beforeunload handler; either alone is enough to warn.
 */
(function () {
    'use strict';

    var S = window.DeployGuardStrings.importWizard;

    var packagePath     = null;
    var packageName     = '';   // filename only — set when restoring from packages page
    var manifest        = null;
    var isFullBackup    = false;
    var isPluginBackup  = false;
    var isThemeBackup   = false;
    var isCoreBackup    = false;
    var isMediaBackup   = false;
    var sourceUrl       = '';
    var jobId           = null;
    var pollInterval    = null;
    var jobActive       = false;
    var pollFailCount   = 0; // consecutive failed ticks — see poll()'s onError
    var pendingDecision = false;
    var restoreFilename = (new URLSearchParams(window.location.search)).get('restore') || '';
    var lastPreview      = [];   // most recent selective preview rows, for the done-screen summary
    var skippedStep2     = false; // true when a single-plugin/theme backup jumped straight to Step 3

    window.addEventListener('beforeunload', function (e) {
        if (!jobActive && !pendingDecision) { return; }
        e.preventDefault();
        e.returnValue = S.beforeUnloadWarning;
    });

    // Classifies a non-JSON HTTP response for display once retries (if any) are
    // exhausted — a long-running tick on a large site can genuinely exceed a host's
    // reverse-proxy execution time limit, returning the PROXY's own HTML error page
    // (502/503/504), never reaching this plugin's PHP at all. Previously this fell
    // through to a raw JSON-parse-exception message.
    function classifyHttpError(status, statusText) {
        if (status === 502 || status === 503 || status === 504) {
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

    function looksLikeServerOrTimeoutError(message) {
        if (!message) { return false; }
        return /\b(50[0-9]|gateway|time[-\s]?out|timed out)\b/i.test(message);
    }

    function ajax(action, data, onSuccess, onError, retriesLeft) {
        // Opt-in only (default 0) — safe to retry blindly only for cheap,
        // idempotent, side-effect-free calls (see the verbose-toggle listener
        // below, the one caller that passes a nonzero value). Every other
        // call through this shared helper — swap(), init(), rollback(),
        // accept(), tick — performs a real, sometimes slow, non-idempotent
        // server-side operation; silently re-firing one of those (e.g.
        // swap()'s RENAME TABLE sequence) after a timeout/non-JSON response
        // is not safe, and previously left "Confirm Full Restore" looking
        // permanently stuck on a large/slow restore (its own onError never
        // re-enables the button).
        if (typeof retriesLeft !== 'number') { retriesLeft = 0; }
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                var val = data[k];
                // Matches export-wizard.js's ajax() convention — FormData.append() would
                // otherwise coerce an array to a single comma-joined string (Array#toString),
                // which PHP's $_POST would then see as one scalar, not a real array.
                if (Array.isArray(val)) {
                    val.forEach(function (v) { body.append(k + '[]', v); });
                } else {
                    body.append(k, val);
                }
            }
        }
        fetch(deployguard.ajax_url, { method: 'POST', body: body })
            .then(function (r) {
                var status = r.status, statusText = r.statusText, ok = r.ok;
                return r.text().then(function (text) {
                    var parsed = null;
                    try { parsed = JSON.parse(text); } catch (e) { /* not JSON — see below */ }
                    return { status: status, statusText: statusText, ok: ok, parsed: parsed };
                });
            })
            .then(function (result) {
                if (result.parsed && typeof result.parsed.success !== 'undefined') {
                    if (result.parsed.success) { onSuccess(result.parsed.data); }
                    else { onError((result.parsed.data && result.parsed.data.message) || S.errorUnknown); }
                    return;
                }
                // A non-JSON response here is almost always WordPress core's own
                // .maintenance-file gate (see MaintenanceMode.php) transiently
                // intercepting THIS request — every tick/init/swap request briefly
                // writes that file for its own duration, and it blocks ANY
                // concurrent admin-ajax.php call (not just DeployGuard's), before
                // any plugin code runs, with no way to exempt one action from it.
                // The "Show Detailed Log" toggle is the one control still clickable
                // while ticks are polling, so it's the one most likely to land in
                // that window and get core's "Briefly unavailable for scheduled
                // maintenance" page back instead of JSON (a 503, same status a real
                // reverse-proxy/server problem can also return — indistinguishable by
                // status code alone). That window is bracketed to a single request and
                // normally clears well under a second, so retry silently rather than
                // surface a confusing error for something that was never a real
                // failure — but once retries are exhausted (or none were configured,
                // the common case for tick/init/swap), classify by HTTP status instead
                // of showing a raw JSON-parse-exception message.
                if (retriesLeft > 0) {
                    setTimeout(function () {
                        ajax(action, data, onSuccess, onError, retriesLeft - 1);
                    }, 400);
                    return;
                }
                onError(result.ok ? S.errorInvalidResponse : classifyHttpError(result.status, result.statusText));
            })
            .catch(function (e) { onError((e && e.message) || S.errorNetwork); });
    }

    function ajaxFile(action, file, onSuccess, onError) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        body.append('package_file', file);
        fetch(deployguard.ajax_url, { method: 'POST', body: body })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error(S.uploadHttpError(r.status));
                }
                return r.json();
            })
            .then(function (resp) {
                if (resp.success) { onSuccess(resp.data); }
                else { onError((resp.data && resp.data.message) || S.errorUnknown); }
            })
            .catch(function (e) { onError(e.message || S.errorNetwork); });
    }

    function showError(msg, suggestions) {
        document.getElementById('deployguard-error-message').textContent = msg;
        var list = document.getElementById('deployguard-error-suggestions');
        if (list) {
            list.innerHTML = '';
            if (suggestions && suggestions.length) {
                suggestions.forEach(function (s) {
                    var li = document.createElement('li');
                    li.textContent = s;
                    list.appendChild(li);
                });
                list.style.display = '';
            } else {
                list.style.display = 'none';
            }
        }
        document.getElementById('deployguard-error-banner').style.display = '';
        scrollToPanelTop();
    }

    // Only shown for errors that look like a server/gateway problem — a validation
    // message ("please select a file") doesn't need "try again later" advice. Import
    // has no per-mode levers to suggest (unlike Selective Deploy's post-type/file
    // checkboxes) since the package's content is already fixed once exported, so this
    // is deliberately shorter than export-wizard.js's buildErrorSuggestions().
    function buildErrorSuggestions(message) {
        if (!looksLikeServerOrTimeoutError(message)) { return []; }
        return [S.suggestionContactHost, S.suggestionRetry];
    }

    // Quick-access Verbose Logging toggle (see SettingsAdmin::ajaxToggleVerbose())
    // — writes the same option the Settings screen's Misc tab does, live: every
    // export/import tick already re-reads it fresh, so this takes effect
    // immediately for anything currently running, on any page — including this
    // wizard's own Step 4 progress log while it's actively polling. Lives in the
    // persistent header (see wizard.php), not any one step, so it's visible
    // regardless of entry point (a fresh upload, or ?restore= from Packages,
    // which skips straight to Step 2). Reverts the checkbox on failure so it
    // never shows a state that wasn't actually saved.
    var verboseToggle = document.getElementById('deployguard-verbose-toggle');
    if (verboseToggle) {
        verboseToggle.addEventListener('change', function () {
            var checkbox = this;
            var enabled  = checkbox.checked;
            // retriesLeft=2: this toggle is the one control still clickable
            // while an unrelated tick/init/swap request briefly holds the
            // WordPress .maintenance file open (see ajax()'s docblock) — a
            // cheap, idempotent boolean flip, so blind retry here is safe in
            // a way it isn't for the function's other (default, no-retry) callers.
            ajax('deployguard_toggle_verbose', { enabled: enabled ? '1' : '' }, function () {
                // no-op on success — checkbox already reflects the new state
            }, function (err) {
                checkbox.checked = !enabled;
                showError(S.verboseToggleFailedError(err));
            }, 2);
        });
    }

    // Switching steps (or revealing the Preview/Done sub-panels within Step 3 — see
    // poll()) replaces the visible content further up the page than wherever the user
    // had scrolled to while reviewing options/progress — without resetting scroll, the
    // newly-shown content can render entirely below the fold, making the page look
    // blank until the user manually scrolls up. Same fix as export-wizard.js's
    // scrollToPanelTop().
    function scrollToPanelTop() {
        window.scrollTo({ top: 0, behavior: 'instant' });
    }

    function showStep(n) {
        document.querySelectorAll('.deployguard-step').forEach(function (el) { el.style.display = 'none'; });
        var el = document.getElementById('deployguard-step-' + n);
        if (el) { el.style.display = ''; }
        document.getElementById('deployguard-error-banner').style.display = 'none';
        scrollToPanelTop();
    }

    // ---- Restore-from-package mode (arrived via ?restore= from packages page) ----
    if (restoreFilename) {
        packageName = restoreFilename;
        var note = document.getElementById('deployguard-restore-from-note');
        if (note) { note.textContent = S.restoringFromNote(restoreFilename); note.style.display = ''; }
        showStep(2);
        analysePackage();
    }

    // ---- Step 1: Upload ----
    document.getElementById('deployguard-file-input').addEventListener('change', function () {
        document.getElementById('deployguard-btn-upload').disabled = !this.files.length;
    });

    document.getElementById('deployguard-btn-upload').addEventListener('click', function () {
        var file = document.getElementById('deployguard-file-input').files[0];
        if (!file) { showError(S.pleaseSelectFile); return; }
        this.disabled = true;
        document.getElementById('deployguard-upload-progress').style.display = '';
        ajaxFile('deployguard_import_upload', file, function (data) {
            packagePath = data.package_path;
            analysePackage();
        }, function (err) {
            document.getElementById('deployguard-btn-upload').disabled = false;
            document.getElementById('deployguard-upload-progress').style.display = 'none';
            showError(err);
        });
    });

    function analysePackage() {
        var params = packageName ? { package_name: packageName } : { package_path: packagePath };
        ajax('deployguard_import_analyse', params, function (data) {
            manifest       = data.manifest;
            isFullBackup   = (manifest && manifest.mode === 'full_backup');
            isPluginBackup = (manifest && manifest.mode === 'plugin_backup');
            isThemeBackup  = (manifest && manifest.mode === 'theme_backup');
            isCoreBackup   = (manifest && manifest.mode === 'core_backup');
            isMediaBackup  = (manifest && manifest.mode === 'media_backup');
            renderAnalysis(data);

            // A backup containing exactly one plugin or theme has nothing to
            // "configure" — skip the Review & Configure step and go straight
            // to the restore list instead of making the user click through
            // an empty middle step.
            var pluginCount = isPluginBackup ? ((manifest.plugin_backup && manifest.plugin_backup.plugins) || []).length : 0;
            var themeCount  = isThemeBackup  ? ((manifest.theme_backup  && manifest.theme_backup.themes)  || []).length : 0;

            if (isPluginBackup && pluginCount === 1) {
                skippedStep2 = true;
                showStep('3-plugin');
            } else if (isThemeBackup && themeCount === 1) {
                skippedStep2 = true;
                showStep('3-theme');
            } else {
                skippedStep2 = false;
                showStep(2);
            }
        }, function (err) { showError(err); });
    }

    function renderAnalysis(data) {
        var m    = data.manifest;
        var mode = m.mode || 'selective';
        var html = '<table class="widefat"><tbody>';
        html += '<tr><th>' + S.labelSourceSite + '</th><td>' + escHtml(data.source_url) + '</td></tr>';
        html += '<tr><th>' + S.labelWpVersion + '</th><td>' + escHtml(m.source.wp_version) + '</td></tr>';

        var modeLabel = isPluginBackup ? S.modeLabels.plugin
                       : isThemeBackup  ? S.modeLabels.theme
                       : isCoreBackup   ? S.modeLabels.core
                       : isMediaBackup  ? S.modeLabels.media
                       : isFullBackup   ? S.modeLabels.full
                       : S.modeLabels.selective;
        html += '<tr><th>' + S.labelPackageMode + '</th><td><strong>' + modeLabel + '</strong></td></tr>';

        if (isPluginBackup) {
            var pb      = m.plugin_backup || {};
            var plugins = pb.plugins || [];
            html += '<tr><th>' + S.labelPlugins + '</th><td>';
            if (plugins.length) {
                html += '<ul style="margin:0;padding-left:1.5em">';
                plugins.forEach(function (p) {
                    html += '<li>' + escHtml(p.name) + ' <code>' + escHtml(p.version) + '</code></li>';
                });
                html += '</ul>';
            } else {
                html += S.noPluginsRecorded;
            }
            html += '</td></tr>';
        } else if (isThemeBackup) {
            var tb     = m.theme_backup || {};
            var themes = tb.themes || [];
            html += '<tr><th>' + S.labelThemes + '</th><td>';
            if (themes.length) {
                html += escHtml(themes.map(function (t) { return t.name || t.slug || t; }).join(', '));
            } else {
                html += S.noThemesRecorded;
            }
            html += '</td></tr>';
        } else if (isCoreBackup) {
            var cbDirs = (m.core_backup && m.core_backup.dirs) || ['wp-admin', 'wp-includes'];
            html += '<tr><th>' + S.labelDirectories + '</th><td>' + escHtml(cbDirs.join(', ')) + '</td></tr>';
        } else if (isMediaBackup) {
            var mb = m.media_backup || {};
            html += '<tr><th>' + S.labelFiles + '</th><td>' + S.mediaBackupFilesRow(!!mb.include_image_sizes) + '</td></tr>';
        } else if (isFullBackup) {
            var tables = (m.full_backup && m.full_backup.tables) ? m.full_backup.tables : [];
            html += '<tr><th>' + S.labelTables + '</th><td>' + S.tablesCount(tables.length) + '</td></tr>';
            html += '<tr><th>' + S.labelFiles + '</th><td>' + S.filesRow(m.full_backup.include_core) + '</td></tr>';
        } else {
            var hasPostContent = !!((m.content.post_types || []).length);
            var hasMenus       = !!m.content.include_menus;
            var hasMedia       = !!m.content.include_media;
            var hasOptions     = !!(m.options_keys && m.options_keys.length);
            var hasPluginFiles = !!m.content.include_plugins;
            var hasThemeFiles  = !!m.content.include_themes;

            if (hasPostContent) {
                html += '<tr><th>' + S.labelPostTypes + '</th><td>' + escHtml((m.content.post_types || []).join(', ')) + '</td></tr>';
                html += '<tr><th>' + S.labelPosts + '</th><td>' + (m.content.post_ids || []).length + '</td></tr>';
            }
            if (hasMenus) {
                html += '<tr><th>' + S.labelMenus + '</th><td>' + S.yes + '</td></tr>';
            }
            if (hasMedia) {
                html += '<tr><th>' + S.labelMediaFiles + '</th><td>' + S.yes + '</td></tr>';
            }
            if (hasOptions) {
                html += '<tr><th>' + S.labelSettings + '</th><td>' + S.settingsCount(m.options_keys.length) + '</td></tr>';
            }
            if (hasPluginFiles) {
                html += '<tr><th>' + S.labelPluginFiles + '</th><td>' + S.yes + '</td></tr>';
            }
            if (hasThemeFiles) {
                var themeSlugs = m.content.theme_slugs || [];
                html += '<tr><th>' + S.labelThemeFiles + '</th><td>' + (themeSlugs.length ? escHtml(themeSlugs.join(', ')) : S.yes) + '</td></tr>';
            }
            if (!hasPostContent && !hasMenus && !hasMedia && !hasOptions && !hasPluginFiles && !hasThemeFiles) {
                html += '<tr><th>' + S.labelContent + '</th><td>' + S.noContentSelected + '</td></tr>';
            }
        }
        html += '</tbody></table>';

        if (!isPluginBackup && !isThemeBackup && !isCoreBackup && !isMediaBackup && data.url_mismatch) {
            html += '<div class="notice notice-warning"><p>' + S.urlMismatchNotice(escHtml(data.source_url), escHtml(data.destination_url)) + '</p></div>';
        }

        if (!isFullBackup && !isPluginBackup && !isThemeBackup && !isCoreBackup && !isMediaBackup && data.conflicts && data.conflicts.length) {
            html += '<div class="notice notice-info"><p><strong>' + S.potentialConflictsHeading + '</strong></p><ul>';
            data.conflicts.forEach(function (c) { html += '<li>' + escHtml(c.description) + '</li>'; });
            html += '</ul></div>';
        }

        if (isFullBackup) {
            html += '<div class="notice notice-error"><p>' + S.fullBackupNotice + '</p></div>';
            html += renderCompatibility(data.compatibility || []);
        }

        if (isPluginBackup) {
            html += '<div class="notice notice-info"><p>' + S.pluginBackupNotice + '</p></div>';
            // Populate the plugin restore list for step 3-plugin
            renderPluginRestoreList(m.plugin_backup || {}, data.current_versions || {});
        }

        if (isThemeBackup) {
            html += '<div class="notice notice-info"><p>' + S.themeBackupNotice + '</p></div>';
            renderThemeRestoreInfo(m.theme_backup || {}, data.current_versions || {});
        }

        if (isCoreBackup) {
            html += '<div class="notice notice-info"><p>' + S.coreBackupNotice + '</p></div>';
            renderCoreRestoreInfo(m.core_backup || {});
        }

        if (isMediaBackup) {
            html += '<div class="notice notice-info"><p>' + S.mediaBackupNotice + '</p></div>';
        }

        document.getElementById('deployguard-analysis-results').innerHTML = html;

        var hasRoles  = false;
        var rolesWrap = document.getElementById('deployguard-roles-warning-wrap');

        if (!isFullBackup && !isPluginBackup && !isThemeBackup && !isCoreBackup && !isMediaBackup) {
            var rolesKey = ((m.source && m.source.db_prefix) || 'wp_') + 'user_roles';
            hasRoles     = !!(m.options_keys && m.options_keys.indexOf(rolesKey) !== -1);
        }

        var rolesConfirm = document.getElementById('deployguard-roles-confirm');
        rolesConfirm.checked = false;
        rolesWrap.style.display = hasRoles ? '' : 'none';

        // Block Next button if any compatibility check is a hard error
        if (isFullBackup) {
            var hasErrors = (data.compatibility || []).some(function (c) { return c.status === 'error'; });
            var btn = document.getElementById('deployguard-btn-options');
            btn.disabled = hasErrors;
            if (hasErrors) {
                var banner = document.createElement('div');
                banner.className = 'notice notice-error';
                banner.innerHTML = '<p>' + S.restoreBlockedNotice + '</p>';
                document.getElementById('deployguard-analysis-results').appendChild(banner);
            }
        }

        sourceUrl = data.source_url;

        // Show/hide the correct action button and options form for this package mode
        var isFileOnlyRestore = isFullBackup || isPluginBackup || isThemeBackup || isCoreBackup || isMediaBackup;
        var optionsWrap  = document.getElementById('deployguard-import-options-wrap');
        var btnStart     = document.getElementById('deployguard-btn-start-import');
        var btnConfigure = document.getElementById('deployguard-btn-options');
        // Conflict Strategy and Author Mapping only ever affect wp_posts rows (see
        // ConflictResolver::resolve()/SqlImporter's table-name dispatch) — menus/terms are
        // always slug-matched regardless of this setting, and options/files don't go through
        // conflict resolution at all. So with no post content in the package (hasPostContent,
        // computed above in the selective branch — undefined/falsy for the dedicated backup
        // modes, which are already covered by isFileOnlyRestore), there's nothing for these
        // controls to do — hide the whole section rather than show inert dropdowns.
        var hideOptionsWrap = isFileOnlyRestore || !hasPostContent;
        optionsWrap.style.display  = hideOptionsWrap ? 'none' : '';
        btnStart.style.display     = isFileOnlyRestore ? 'none' : '';
        btnStart.disabled          = hasRoles;   // re-enabled by the roles-confirm checkbox below

        // Plugin/theme files restore picker — only meaningful for a selective package
        // that actually bundled plugin/theme files (manifest.content.plugin_slugs/
        // theme_slugs, populated by ExportManager from what was actually zipped).
        var pluginRestoreWrap = document.getElementById('deployguard-plugin-files-restore-wrap');
        var themeRestoreWrap  = document.getElementById('deployguard-theme-files-restore-wrap');
        if (!isFileOnlyRestore) {
            var pluginFileSlugs = hasPluginFiles ? (m.content.plugin_slugs || []) : [];
            var themeFileSlugs  = hasThemeFiles  ? (m.content.theme_slugs  || []) : [];
            pluginRestoreWrap.style.display = pluginFileSlugs.length ? '' : 'none';
            themeRestoreWrap.style.display  = themeFileSlugs.length  ? '' : 'none';
            renderSlugRestoreList('deployguard-plugin-files-restore-list', 'deployguard-plugin-file-cb', 'deployguard-plugin-file-cb-all', pluginFileSlugs);
            renderSlugRestoreList('deployguard-theme-files-restore-list', 'deployguard-theme-file-cb', 'deployguard-theme-file-cb-all', themeFileSlugs);
        }
        btnConfigure.style.display = isFileOnlyRestore ? ''     : 'none';
    }

    function renderCompatibility(checks) {
        if (!checks || !checks.length) { return ''; }
        var icons = { ok: '&#x2705;', warn: '&#x26A0;&#xFE0F;', error: '&#x274C;', info: '&#x2139;&#xFE0F;' };
        var html = '<h3 style="margin-top:16px">' + S.restoreCompatibilityHeading + '</h3>';
        html += '<table class="widefat" style="margin-bottom:12px"><tbody>';
        checks.forEach(function (c) {
            var icon = icons[c.status] || icons.info;
            html += '<tr><th style="width:220px">' + escHtml(c.label) + '</th>'
                  + '<td>' + icon + ' ' + escHtml(c.detail) + '</td></tr>';
        });
        html += '</tbody></table>';
        return html;
    }

    function renderPluginRestoreList(pb, currentVersions) {
        var plugins = pb.plugins || [];
        var el      = document.getElementById('deployguard-plugin-restore-list');
        if (!plugins.length) {
            el.innerHTML = '<p>' + S.noPluginInfo + '</p>';
            return;
        }
        var html = '<table class="widefat"><thead><tr>'
            + '<th style="width:2em"><input type="checkbox" id="deployguard-plugin-cb-all" checked /></th>'
            + '<th>' + S.columnPlugin + '</th><th style="width:14em">' + S.columnInstalledImport + '</th>'
            + '</tr></thead><tbody>';
        plugins.forEach(function (p) {
            var current = (currentVersions && currentVersions[p.slug]) || '';
            html += '<tr>'
                + '<td><input type="checkbox" class="deployguard-plugin-cb" value="' + escHtml(p.slug) + '" checked /></td>'
                + '<td><strong>' + escHtml(p.name || p.slug) + '</strong> <code>' + escHtml(p.slug) + '</code></td>'
                + '<td>' + versionCompareCell(current, p.version) + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;

        var allCb  = document.getElementById('deployguard-plugin-cb-all');
        var startBtn = document.getElementById('deployguard-btn-start-plugin-restore');

        function syncSelectAll() {
            var boxes = el.querySelectorAll('.deployguard-plugin-cb');
            var all   = Array.prototype.every.call(boxes, function (b) { return b.checked; });
            allCb.checked       = all;
            allCb.indeterminate = !all && Array.prototype.some.call(boxes, function (b) { return b.checked; });
            startBtn.disabled   = !Array.prototype.some.call(boxes, function (b) { return b.checked; });
        }

        allCb.addEventListener('change', function () {
            el.querySelectorAll('.deployguard-plugin-cb').forEach(function (b) { b.checked = allCb.checked; });
            startBtn.disabled = !allCb.checked;
        });

        el.querySelectorAll('.deployguard-plugin-cb').forEach(function (b) {
            b.addEventListener('change', syncSelectAll);
        });
    }

    /**
     * Generic restore picker for Selective Deploy's bundled plugin/theme files —
     * unlike renderPluginRestoreList() above (Plugin Backup mode's richer
     * {slug,name,version} objects), manifest.content.plugin_slugs/theme_slugs are
     * bare slug arrays, so one shared renderer covers both.
     */
    function renderSlugRestoreList(containerId, cbClass, allCbId, slugs) {
        var el = document.getElementById(containerId);
        if (!el) { return; }
        if (!slugs.length) {
            el.innerHTML = '';
            return;
        }
        var html = '<p style="margin:0 0 6px"><label><input type="checkbox" id="' + allCbId + '" checked /> <strong>' + S.selectAll + '</strong></label></p>'
            + '<div style="display:flex;flex-wrap:wrap;gap:4px 20px">';
        slugs.forEach(function (slug) {
            html += '<label style="min-width:150px"><input type="checkbox" class="' + cbClass + '" value="' + escHtml(slug) + '" checked /> ' + escHtml(slug) + '</label>';
        });
        html += '</div>';
        el.innerHTML = html;

        var allCb = document.getElementById(allCbId);
        function syncSelectAll() {
            var boxes = el.querySelectorAll('.' + cbClass);
            var all   = Array.prototype.every.call(boxes, function (b) { return b.checked; });
            allCb.checked       = all;
            allCb.indeterminate = !all && Array.prototype.some.call(boxes, function (b) { return b.checked; });
        }
        allCb.addEventListener('change', function () {
            el.querySelectorAll('.' + cbClass).forEach(function (b) { b.checked = allCb.checked; });
        });
        el.querySelectorAll('.' + cbClass).forEach(function (b) {
            b.addEventListener('change', syncSelectAll);
        });
    }

    function gatherCheckedSlugs(cbClass) {
        return Array.from(document.querySelectorAll('.' + cbClass + ':checked')).map(function (el) { return el.value; });
    }

    // Theme/core backups always restore everything bundled in the package —
    // unlike plugin_backup, the backend has no per-item selection for these
    // modes (tickRestoreBackupScan() only filters by slug when mode is
    // plugin_backup) — so these are informational lists, not checklists.
    function renderThemeRestoreInfo(tb, currentVersions) {
        var themes = tb.themes || [];
        var el     = document.getElementById('deployguard-theme-restore-list');
        if (!themes.length) {
            el.innerHTML = '<p>' + S.noThemeInfo + '</p>';
            return;
        }
        var html = '<p>' + S.themesWillBeRestored + '</p>'
            + '<table class="widefat"><thead><tr><th>' + S.columnTheme + '</th><th style="width:14em">' + S.columnInstalledImport + '</th></tr></thead><tbody>';
        themes.forEach(function (t) {
            var slug    = t.slug || t; // tolerate older packages: plain slug strings
            var name    = t.name || slug;
            var version = t.version || '';
            var current = (currentVersions && currentVersions[slug]) || '';
            html += '<tr><td><strong>' + escHtml(name) + '</strong> <code>' + escHtml(slug) + '</code></td>'
                  + '<td>' + versionCompareCell(current, version) + '</td></tr>';
        });
        html += '</tbody></table>';
        el.innerHTML = html;
    }

    function renderCoreRestoreInfo(cb) {
        var dirs = cb.dirs || ['wp-admin', 'wp-includes'];
        document.getElementById('deployguard-core-restore-info').innerHTML =
            '<p>' + S.directoriesWillBeRestored(escHtml(dirs.join('</code>, <code>'))) + '</p>';
    }

    function goToStep1() {
        if (restoreFilename) {
            window.location.href = deployguard.admin_url + 'admin.php?page=deployguard-packages';
        } else {
            document.getElementById('deployguard-upload-progress').style.display = 'none';
            var fileInput = document.getElementById('deployguard-file-input');
            document.getElementById('deployguard-btn-upload').disabled = !fileInput.files.length;
            showStep(1);
        }
    }

    document.getElementById('deployguard-btn-back-1').addEventListener('click', goToStep1);

    document.getElementById('deployguard-btn-options').addEventListener('click', function () {
        if (isPluginBackup) {
            showStep('3-plugin');
        } else if (isThemeBackup) {
            showStep('3-theme');
        } else if (isCoreBackup) {
            showStep('3-core');
        } else if (isMediaBackup) {
            showStep('3-media');
        } else if (isFullBackup) {
            showStep('3-full');
        }
    });

    document.getElementById('deployguard-btn-back-2-full').addEventListener('click', function () { showStep(2); });
    document.getElementById('deployguard-btn-back-2-plugin').addEventListener('click', function () { skippedStep2 ? goToStep1() : showStep(2); });
    document.getElementById('deployguard-btn-back-2-theme').addEventListener('click', function () { skippedStep2 ? goToStep1() : showStep(2); });
    document.getElementById('deployguard-btn-back-2-core').addEventListener('click', function () { showStep(2); });
    document.getElementById('deployguard-btn-back-2-media').addEventListener('click', function () { showStep(2); });

    // Full restore confirm checkbox gates the start button
    document.getElementById('deployguard-full-restore-confirm').addEventListener('change', function () {
        document.getElementById('deployguard-btn-start-restore').disabled = !this.checked;
    });

    // Roles confirm checkbox gates the selective-import start button when the
    // package contains role/capability data (options apply immediately, before
    // any preview/confirm step, unlike posts/terms).
    document.getElementById('deployguard-roles-confirm').addEventListener('change', function () {
        document.getElementById('deployguard-btn-start-import').disabled = !this.checked;
    });

    // Conflict Strategy explainer — show only the description matching the
    // currently-selected option (see templates/import/wizard.php's
    // .deployguard-strategy-desc paragraphs).
    document.getElementById('deployguard-conflict-strategy').addEventListener('change', function () {
        var selected = this.value;
        document.querySelectorAll('.deployguard-strategy-desc').forEach(function (el) {
            el.style.display = el.getAttribute('data-strategy') === selected ? '' : 'none';
        });
    });

    // ---- Step 3-theme / Step 3-core: Theme/Core backup restore ----
    // No per-item filtering (unlike plugin restore) — the manifest is submitted as-is.
    function startBackupRestore(btn) {
        btn.disabled = true;
        showStep(4);
        var opts = {
            package_path: packagePath,
            package_name: packageName,
            manifest:     JSON.stringify(manifest)
        };
        ajax('deployguard_import_init', opts, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err) { showError(err); });
    }

    document.getElementById('deployguard-btn-start-theme-restore').addEventListener('click', function () {
        startBackupRestore(this);
    });

    document.getElementById('deployguard-btn-start-core-restore').addEventListener('click', function () {
        startBackupRestore(this);
    });

    document.getElementById('deployguard-btn-start-media-restore').addEventListener('click', function () {
        startBackupRestore(this);
    });

    // ---- Step 3: Selective import ----
    document.getElementById('deployguard-btn-start-import').addEventListener('click', function () {
        this.disabled = true;
        showStep(4);

        // Narrow manifest.content.plugin_slugs/theme_slugs to whatever's still checked
        // in the restore pickers (same client-side-filter approach the Plugin Backup
        // restore uses above) — an empty list means "restore none of these," not
        // "no filter," so ImportManager must not fall back to extracting everything.
        var filteredManifest = JSON.parse(JSON.stringify(manifest));
        if (filteredManifest.content) {
            if (document.getElementById('deployguard-plugin-files-restore-wrap').style.display !== 'none') {
                filteredManifest.content.plugin_slugs = gatherCheckedSlugs('deployguard-plugin-file-cb');
            }
            if (document.getElementById('deployguard-theme-files-restore-wrap').style.display !== 'none') {
                filteredManifest.content.theme_slugs = gatherCheckedSlugs('deployguard-theme-file-cb');
            }
        }
        manifest = filteredManifest;

        var opts = {
            package_path:      packagePath,
            package_name:      packageName,
            source_url:        sourceUrl,
            conflict_strategy: document.getElementById('deployguard-conflict-strategy').value,
            author_strategy:   document.getElementById('deployguard-author-strategy').value,
            full_restore:      '',
            manifest:          JSON.stringify(filteredManifest)
        };

        ajax('deployguard_import_init', opts, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err) { showError(err); });
    });

    // ---- Step 3-full: Full restore ----
    document.getElementById('deployguard-btn-start-restore').addEventListener('click', function () {
        this.disabled = true;
        showStep(4);

        var opts = {
            package_path:  packagePath,
            package_name:  packageName,
            source_url:    sourceUrl,
            full_restore:  '1',
            manifest:      JSON.stringify(manifest)
        };

        ajax('deployguard_import_init', opts, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err) { showError(err); });
    });

    // ---- Step 3-plugin: Plugin backup restore ----
    document.getElementById('deployguard-btn-start-plugin-restore').addEventListener('click', function () {
        this.disabled = true;

        var checkedSlugs = Array.prototype.map.call(
            document.querySelectorAll('#deployguard-plugin-restore-list .deployguard-plugin-cb:checked'),
            function (b) { return b.value; }
        );

        var filteredManifest = JSON.parse(JSON.stringify(manifest));
        if (filteredManifest.plugin_backup && filteredManifest.plugin_backup.plugins) {
            filteredManifest.plugin_backup.plugins = filteredManifest.plugin_backup.plugins.filter(function (p) {
                return checkedSlugs.indexOf(p.slug) !== -1;
            });
        }
        manifest = filteredManifest;

        showStep(4);

        var opts = {
            package_path: packagePath,
            package_name: packageName,
            manifest:     JSON.stringify(filteredManifest)
        };

        ajax('deployguard_import_init', opts, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err) { showError(err); });
    });

    // ---- Polling ----
    function startPolling() {
        schedulePoll();
    }

    function schedulePoll() {
        pollInterval = setTimeout(poll, 400);
    }

    function stopPolling() {
        if (pollInterval) { clearTimeout(pollInterval); pollInterval = null; }
        jobActive = false;
    }

    function poll() {
        if (!jobId) { return; }
        ajax('deployguard_import_tick', { job_id: jobId }, function (data) {
            pollFailCount = 0; // a successful tick resets any prior retry backoff
            if (data.new_posts && data.new_posts.length) {
                console.log('[DEPLOYGUARD] new_posts seen by ConflictResolver:', data.new_posts);
            }
            var isBackupRestore = isPluginBackup || isThemeBackup || isCoreBackup || isMediaBackup;
            // Exception to the "no intermediate log lines" rule below: each of
            // these ticks is one real, potentially slow WordPress.org download
            // (Plugin Backup's own opt-in "Include Plugin Files" override,
            // confirmed-fetchable plugins not included in the ZIP) — unlike
            // the fast, numerous file-copy ticks the suppression exists for,
            // silence here reads as a stalled/broken import while it's
            // actually just downloading, which is the whole reason this
            // needs to be visible.
            var isPluginRepoDownload = data.tick === 'restore_plugin_repo_download';

            // For backup restores: only move the bar, no intermediate log lines
            // (except the repo-download exception above). For everything else:
            // log every message as before, with the server-side elapsed time
            // appended so a slow step is visible without server access.
            var tickLabel = data.message || '';
            if (tickLabel && typeof data.elapsed_ms === 'number') {
                tickLabel += ' (' + data.elapsed_ms + 'ms)';
            }
            updateProgress(data.progress || 0, (isBackupRestore && !isPluginRepoDownload) ? '' : tickLabel);

            if (data.tick === 'preview') {
                stopPolling();
                if (data.preview_mode === 'full_restore') {
                    renderFullRestorePreview(data);
                    document.getElementById('deployguard-full-preview-wrap').style.display = '';
                } else {
                    lastPreview = data.preview || [];
                    renderPreview(lastPreview);
                    renderFilesSummary(manifest);
                    renderAmbiguousMatches(data.ambiguous_matches || []);
                    renderAmbiguousTermMatches(data.ambiguous_term_matches || []);
                    document.getElementById('deployguard-preview-wrap').style.display = '';
                }
                scrollToPanelTop();
            } else if (data.done) {
                stopPolling();
                // No longer relevant once the run has finished — nothing left to poll.
                var verboseToggleWrap = document.getElementById('deployguard-verbose-toggle-wrap');
                if (verboseToggleWrap) { verboseToggleWrap.style.display = 'none'; }
                if (isPluginBackup) {
                    var plugins = (manifest.plugin_backup && manifest.plugin_backup.plugins) || [];
                    plugins.forEach(function (p) {
                        updateProgress(100, S.restoredItem(p.name || p.slug));
                    });
                    updateProgress(100, plugins.length ? '' : S.pluginFilesRestored);
                    document.getElementById('deployguard-done-title').textContent = S.pluginFilesRestoredTitle;
                    document.getElementById('deployguard-done-text').textContent  = S.pluginFilesRestoredText;
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
                } else if (isThemeBackup) {
                    var themes = (manifest.theme_backup && manifest.theme_backup.themes) || [];
                    themes.forEach(function (slug) {
                        updateProgress(100, S.restoredTheme(slug));
                    });
                    document.getElementById('deployguard-done-title').textContent = S.themeFilesRestoredTitle;
                    document.getElementById('deployguard-done-text').textContent  = S.themeFilesRestoredText;
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
                } else if (isCoreBackup) {
                    var dirs = (manifest.core_backup && manifest.core_backup.dirs) || [];
                    dirs.forEach(function (d) {
                        updateProgress(100, S.restoredItem(d));
                    });
                    document.getElementById('deployguard-done-title').textContent = S.coreRestoredTitle;
                    document.getElementById('deployguard-done-text').textContent  = S.coreRestoredText;
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
                } else if (isMediaBackup) {
                    document.getElementById('deployguard-done-title').textContent = S.mediaFilesRestoredTitle;
                    document.getElementById('deployguard-done-text').textContent  = S.mediaFilesRestoredText;
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
                    // See ImportManager::tickBackupRestore()'s 'done' case — set
                    // when this package's "Include Generated Image Sizes" was
                    // unchecked, so restored files need their thumbnails rebuilt.
                    if (data.regen_thumbs) { pollThumbnailRegen(0); }
                } else if (data.auto_applied) {
                    // Selective import with nothing staged in tmp tables (a files/settings-
                    // only package, or post types/menus both deselected) — tickSwapPreview()
                    // applied it immediately rather than pausing on an empty preview screen.
                    // "Nothing to review" isn't the same as "nothing changed" though: a
                    // Theme & Plugin Settings import writes straight to wp_options via
                    // direct_upsert, bypassing tmp tables/preview entirely but still making
                    // real changes — data.options_changed (from a real, working options
                    // snapshot taken before the import) tells us which case this actually is.
                    renderImportSummary(manifest, []);
                    renderPostImportWarnings(data.warnings);
                    document.getElementById('deployguard-done-title').textContent = S.importCompleteTitle;
                    if (data.options_changed) {
                        document.getElementById('deployguard-done-text').textContent = S.settingsAppliedDirectlyText;
                        document.getElementById('deployguard-btn-rollback').style.display = '';
                    } else {
                        document.getElementById('deployguard-done-text').textContent  = S.nothingToReviewText;
                        document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    }
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                } else {
                    renderImportSummary(manifest, lastPreview);
                    updateProgress(100, S.completeLabel);
                }
                document.getElementById('deployguard-done-wrap').style.display = '';
                scrollToPanelTop();
                // Covers the auto-applied path (tickSwapPreview() calling
                // swap() internally when there's nothing to preview) — the
                // two explicit "Confirm" button handlers below cover the
                // interactive Preview -> Confirm & Apply path themselves,
                // since that one never reaches this generic polling branch.
                if (data.regen_thumbs) {
                    pollThumbnailRegen(0);
                }
            } else {
                schedulePoll();
            }
        }, function (err) {
            // A long-running step (options.sql can take ~174 ticks on a large site) means
            // a single transient network blip or momentary server hiccup shouldn't
            // permanently freeze the wizard at whatever progress it last reached — retry
            // a few times with backoff before actually giving up and surfacing an error.
            pollFailCount++;
            if (pollFailCount <= 5) {
                pollInterval = setTimeout(poll, Math.min(2000 * pollFailCount, 10000));
                return;
            }
            stopPolling();
            showError(err, buildErrorSuggestions(err));
            // Best-effort, only once retries are actually exhausted (not on every
            // transient blip above): the server's own tick() already cleans up on a
            // caught PHP exception UNLESS a real pending accept/rollback decision
            // already exists (see ImportManager::tick()'s catch block), but a
            // network-level failure (a reverse-proxy 502/503/504, or a dropped
            // connection) never reaches that catch at all. ajax_cancel() is the same
            // safety-gated cleanup the explicit Cancel button already uses, so it's
            // safe to fire here too — it won't touch a real pending decision either.
            if (jobId) {
                ajax('deployguard_import_cancel', { job_id: jobId }, function () {}, function () {});
            }
        });
    }

    function updateProgress(pct, label) {
        document.getElementById('deployguard-progress').value = pct;
        document.getElementById('deployguard-progress-label').textContent = pct + '%';
        if (label) {
            var log = document.getElementById('deployguard-import-log');
            log.innerHTML += '<p>' + escHtml(label) + '</p>';
            log.scrollTop  = log.scrollHeight;
        }
    }

    function renderPreview(preview) {
        var html = '<table class="widefat"><thead><tr><th>Post Type</th><th>Incoming</th><th>Current (live)</th></tr></thead><tbody>';
        preview.forEach(function (row) {
            var label = row.post_type === 'nav_menu' ? S.navMenusLabel : row.post_type;
            html += '<tr><td>' + escHtml(label) + '</td><td>' + row.incoming + '</td><td>' + row.live_current + '</td></tr>';
        });
        html += '</tbody></table>';
        document.getElementById('deployguard-preview-table').innerHTML = html;
    }

    /**
     * Ambiguous ID-collision rows — see ImportManager::checkMenuItemReferences()'s sibling
     * applyAmbiguousMatchDecisions() and ConflictResolver::overwriteBySlug()'s id_collision
     * case. Each row is a source post whose ID already exists on the destination under a
     * DIFFERENT slug (typically: an existing page was copied and reworked into new content,
     * keeping the original ID) — ambiguous because DeployGuard can't safely guess whether
     * that's really the same page renamed, or two genuinely unrelated pieces of content.
     * "Create as new page" is pre-selected (the safe default, matching what happens if the
     * user does nothing) — "Update in place" is an explicit, deliberate opt-in per row.
     */
    function renderAmbiguousMatches(matches) {
        var target = document.getElementById('deployguard-ambiguous-matches');
        if (!target) { return; }
        if (!matches || !matches.length) { target.innerHTML = ''; return; }

        var html = '<div class="notice notice-warning inline"><p>' + S.ambiguousIntro + '</p></div>';
        html += '<table class="widefat" style="margin-bottom:12px"><thead><tr>'
            + '<th>' + S.columnIncoming + '</th><th>' + S.columnCurrentlyOnSite + '</th><th>' + S.columnChoice + '</th></tr></thead><tbody>';
        matches.forEach(function (m) {
            var name = 'deployguard-ambig-' + m.source_id;
            html += '<tr>'
                + '<td><strong>' + escHtml(m.source_title || S.untitled) + '</strong></td>'
                + '<td>' + escHtml(m.live_title || S.untitled) + ' <span class="description">(ID ' + m.source_id
                + ', slug: ' + escHtml(m.live_slug || '') + ')</span></td>'
                + '<td>'
                + '<label><input type="radio" name="' + name + '" value="new" checked> ' + S.createAsNewPage + '</label><br>'
                + '<label><input type="radio" name="' + name + '" value="merge" class="deployguard-ambig-choice" data-source-id="' + m.source_id + '"> '
                + S.updateInPlace(escHtml(m.live_title || S.untitled)) + '</label>'
                + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        target.innerHTML = html;
    }

    // Every source_id whose radio group is currently set to "merge" (update in place) —
    // sent alongside Confirm & Apply so ImportManager can reverse just those rows' default
    // "treat as new" outcome. Empty when nothing was ambiguous, or nothing was opted in.
    function gatherMergeSourceIds() {
        return Array.from(document.querySelectorAll('.deployguard-ambig-choice:checked'))
            .map(function (el) { return el.getAttribute('data-source-id'); });
    }

    /**
     * Term-side sibling of renderAmbiguousMatches() — see ConflictResolver::
     * resolveTerm()/resolveTermTaxonomy()'s collision branches and
     * ImportManager::applyAmbiguousTermMatchDecisions(). Each row is a source term
     * (category, tag, nav_menu term, or any other taxonomy) whose id collided with
     * an unrelated live term. "Update" (a fresh, guaranteed-free id — nothing on
     * the destination touched) is pre-selected, matching the safe default that
     * already applies if the user does nothing; "Replace" is an explicit opt-in
     * that overwrites the destination's colliding term. Separate container/
     * function from the posts version — the row shape (name/slug/taxonomy vs
     * title/slug) and the collateral-damage warning differ.
     */
    function renderAmbiguousTermMatches(matches) {
        var target = document.getElementById('deployguard-ambiguous-term-matches');
        if (!target) { return; }
        if (!matches || !matches.length) { target.innerHTML = ''; return; }

        var html = '<div class="notice notice-warning inline"><p>' + S.ambiguousTermsIntro + '</p></div>';
        html += '<table class="widefat" style="margin-bottom:12px"><thead><tr>'
            + '<th>' + S.columnIncoming + '</th><th>' + S.columnCurrentlyOnSite + '</th><th>' + S.columnChoice + '</th></tr></thead><tbody>';
        matches.forEach(function (m) {
            var key  = m.taxonomy + ':' + m.source_term_id;
            var name = 'deployguard-ambig-term-' + key.replace(/[^a-zA-Z0-9]/g, '-');
            var liveDisplay = escHtml(m.live_name || S.untitled) + ' ' + S.inTaxonomy(escHtml(m.live_taxonomy || ''));
            html += '<tr>'
                + '<td><strong>' + escHtml(m.source_name || S.untitled) + '</strong> <span class="description">' + S.inTaxonomy(escHtml(m.taxonomy)) + '</span></td>'
                + '<td>' + liveDisplay + '</td>'
                + '<td>'
                + '<label><input type="radio" name="' + name + '" value="update" checked> ' + S.updateChoiceLabel + '</label><br>'
                + '<label><input type="radio" name="' + name + '" value="replace" class="deployguard-ambig-term-choice" data-term-key="' + escHtml(key) + '"> '
                + S.replaceChoiceLabel(liveDisplay) + '</label>'
                + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        target.innerHTML = html;
    }

    // Term-side sibling of gatherMergeSourceIds() — "{taxonomy}:{source_term_id}"
    // keys currently set to "Replace", sent alongside Confirm & Apply.
    function gatherMergeTermKeys() {
        return Array.from(document.querySelectorAll('.deployguard-ambig-term-choice:checked'))
            .map(function (el) { return el.getAttribute('data-term-key'); });
    }

    // Conservative, code-only threshold (not a user setting) for the advisory note
    // below — above this, a synchronous in-admin restore is more likely to run into
    // a host's execution time limit than a typical site's package.
    var LARGE_PACKAGE_ADVISORY_BYTES = 150 * 1024 * 1024;

    function formatBytes(bytes) {
        if (bytes > 1048576) { return (bytes / 1048576).toFixed(1) + ' MB'; }
        if (bytes > 1024)    { return (bytes / 1024).toFixed(1) + ' KB'; }
        return bytes + ' B';
    }

    function renderFullRestorePreview(data) {
        var html = '<p>' + S.stagedTables(data.table_count || 0) + '</p>';
        if ((data.package_size || 0) > LARGE_PACKAGE_ADVISORY_BYTES) {
            html += '<p class="deployguard-notice deployguard-notice-info">'
                + S.largePackageAdvisory(formatBytes(data.package_size)) + '</p>';
        }
        document.getElementById('deployguard-full-preview-info').innerHTML = html;

        renderFullRestorePluginsChecklist(data.active_plugins || [], !!data.plugin_checklist_locked);
    }

    /**
     * "Disable after restore" checklist on the Full Restore preview screen —
     * mirrors the standalone installer's identical Preflight-step feature
     * (resources/installer/assets/wizard.js). data.active_plugins/
     * plugin_checklist_locked come from ImportManager::tickRestoreSwapPreview().
     */
    function renderFullRestorePluginsChecklist(activePlugins, locked) {
        var wrap = document.getElementById('deployguard-full-restore-plugins-wrap');
        var list = document.getElementById('deployguard-full-restore-plugins-list');
        if (!wrap || !list) { return; }

        list.innerHTML = '';

        if (activePlugins.length) {
            activePlugins.forEach(function (p) {
                var label = document.createElement('label');
                label.style.display = 'block';
                var cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.className = 'deployguard-full-restore-plugin-cb';
                cb.value = p.file;
                label.appendChild(cb);
                label.appendChild(document.createTextNode(' ' + (p.name || p.file)));
                list.appendChild(label);
            });
            wrap.style.display = '';
        } else if (locked) {
            list.innerHTML = '<p class="description" style="margin:0">' + escHtml(S.fullRestorePluginsLockedNotice) + '</p>';
            wrap.style.display = '';
        } else {
            wrap.style.display = 'none';
        }
    }

    function gatherFullRestorePluginsToDisable() {
        return Array.prototype.map.call(
            document.querySelectorAll('.deployguard-full-restore-plugin-cb:checked'),
            function (cb) { return cb.value; }
        );
    }

    /**
     * "What was imported" recap on the done screen for a Selective Deploy import —
     * covers both table data (post types/menus, from the preview rows already shown
     * before confirm) and files (media/plugin/theme), since a package can contain
     * either or both and neither was necessarily shown together anywhere else.
     */
    function fileSummaryLines(m) {
        var c     = (m && m.content) || {};
        var lines = [];
        if (c.include_media)  { lines.push(S.mediaFilesLine); }
        if (c.include_plugins && (c.plugin_slugs || []).length) {
            lines.push(S.pluginFilesLine(escHtml(c.plugin_slugs.join(', '))));
        }
        if (c.include_themes && (c.theme_slugs || []).length) {
            lines.push(S.themeFilesLine(escHtml(c.theme_slugs.join(', '))));
        }
        return lines;
    }

    /**
     * Note shown on the Preview Changes screen for whatever files (plugin/theme/
     * media) were part of this import — unlike posts/menus, files extract
     * immediately during their own ticks, before this preview step is ever
     * reached, so they're not part of the "staged, pending confirm" table below
     * and would otherwise go unmentioned here entirely.
     */
    function renderFilesSummary(m) {
        var target = document.getElementById('deployguard-preview-files-note');
        if (!target) { return; }
        var lines = fileSummaryLines(m);
        if (!lines.length) { target.innerHTML = ''; return; }

        var html = '<p class="deployguard-notice deployguard-notice-info">'
            + S.alreadyWrittenToDiskNote(lines.join(', ')) + '</p>';
        target.innerHTML = html;
    }

    function renderImportSummary(m, preview) {
        var lines = [];

        (preview || []).forEach(function (row) {
            var label = row.post_type === 'nav_menu' ? S.navMenusLabel : row.post_type;
            lines.push(escHtml(label) + ': ' + row.incoming);
        });
        lines = lines.concat(fileSummaryLines(m));
        if (m && m.options_keys && m.options_keys.length) {
            lines.push(S.settingsLine(m.options_keys.length));
        }

        var target = document.getElementById('deployguard-done-summary');
        if (!target) { return; }
        if (!lines.length) { target.innerHTML = ''; return; }

        var html = '<p><strong>' + S.importedHeading + '</strong></p><ul style="margin:0 0 12px 1.2em">';
        lines.forEach(function (l) { html += '<li>' + l + '</li>'; });
        html += '</ul>';
        target.innerHTML = html;
    }

    // Post-import sanity-check warnings (currently: nav menu items pointing at content
    // that doesn't exist on the destination — see ImportManager::checkMenuItemReferences()).
    // Reuses the exact notice-warning shape the export side's scan warnings already use.
    function renderPostImportWarnings(warnings) {
        var target = document.getElementById('deployguard-done-warnings');
        if (!target) { return; }
        if (!warnings || !warnings.length) { target.innerHTML = ''; return; }
        var html = '<div class="notice notice-warning inline"><ul style="margin:0.5em 0">';
        warnings.forEach(function (w) { html += '<li>' + escHtml(w) + '</li>'; });
        html += '</ul></div>';
        target.innerHTML = html;
    }

    // ---- Confirm selective swap ----
    document.getElementById('deployguard-btn-confirm-swap').addEventListener('click', function () {
        this.disabled = true;
        ajax('deployguard_import_swap', { job_id: jobId, merge_source_ids: gatherMergeSourceIds(), merge_term_keys: gatherMergeTermKeys() }, function (data) {
            console.log('[DEPLOYGUARD] swap diagnostic:', data.diagnostic);
            pendingDecision = true;
            document.getElementById('deployguard-preview-wrap').style.display = 'none';
            renderImportSummary(manifest, lastPreview);
            renderPostImportWarnings(data.warnings);
            document.getElementById('deployguard-done-wrap').style.display = '';
            updateProgress(100, S.deployedLabel);
            if (data && data.regen_thumbs) {
                pollThumbnailRegen(0);
            }
        }, function (err) { showError(err); });
    });

    // Polls the same deployguard_regen_thumbs_tick action the Settings
    // page's manual "Regenerate Missing Image Sizes" button uses — run here,
    // AFTER swap() has already returned successfully, never before: live
    // tables only become real once $swapper->swap() completes, so checking
    // for missing image sizes any earlier would read the pre-restore
    // database and could silently miss every attachment the restore just
    // added (a real bug caught during this feature's own review). Errors
    // here are logged but never block the wizard from reaching "done" —
    // this is a self-heal, not a required step; the Settings page button
    // remains available as a fallback if it doesn't finish.
    function pollThumbnailRegen(lastId, totalRegenerated, totalErrors) {
        totalRegenerated = totalRegenerated || 0;
        totalErrors = totalErrors || 0;
        ajax('deployguard_regen_thumbs_tick', { last_id: lastId }, function (data) {
            totalRegenerated += data.regenerated || 0;
            totalErrors += (data.errors && data.errors.length) || 0;
            if (data.done) {
                if (totalRegenerated > 0 || totalErrors > 0) {
                    var msg = 'Regenerated image sizes for ' + totalRegenerated + ' attachment(s)';
                    if (totalErrors > 0) {
                        msg += ' (' + totalErrors + ' could not be regenerated — see Settings to retry)';
                    }
                    updateProgress(100, msg);
                }
                return;
            }
            pollThumbnailRegen(data.last_id, totalRegenerated, totalErrors);
        }, function () {
            // Silent — this is a background self-heal; a network hiccup here
            // shouldn't surface as an error on an otherwise-successful restore.
            // The Settings page button covers finishing the job manually.
        });
    }

    // ---- Confirm full restore swap ----
    document.getElementById('deployguard-btn-confirm-restore').addEventListener('click', function () {
        if (!confirm(S.confirmFullRestore)) { return; }
        var btn = this;
        btn.disabled = true;
        ajax('deployguard_import_swap', { job_id: jobId, plugins_to_disable: gatherFullRestorePluginsToDisable() }, function (data) {
            pendingDecision = true;
            document.getElementById('deployguard-full-preview-wrap').style.display = 'none';
            document.getElementById('deployguard-done-wrap').style.display = '';
            updateProgress(100, S.restoreCompleteLabel);
            if (data && data.regen_thumbs) {
                pollThumbnailRegen(0);
            }
        }, function (err) {
            // Re-enable so a failed swap (e.g. a slow restore that hit the
            // server's execution-time limit) doesn't leave this button
            // permanently stuck — the only way forward before this fix was
            // reloading the whole wizard from scratch.
            btn.disabled = false;
            showError(err);
        });
    });

    // ---- Cancel import (pre-swap only — nothing live has been touched yet at
    // this point, so this is a plain discard, not a rollback). Shared by both
    // the selective and full-restore preview screens, since the action is
    // identical either way — unlike Confirm, which needs a different AJAX
    // payload per import type. ----
    document.querySelectorAll('.deployguard-btn-cancel-import').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!confirm(S.confirmCancelImport)) { return; }
            btn.disabled = true;
            ajax('deployguard_import_cancel', { job_id: jobId }, function () {
                window.location.href = deployguard.admin_url + 'admin.php?page=deployguard-import';
            }, function (err) {
                btn.disabled = false;
                showError(S.cancelImportFailedError(err));
            });
        });
    });

    // ---- Accept ----
    document.getElementById('deployguard-btn-accept').addEventListener('click', function () {
        if (!confirm(S.confirmAccept)) { return; }
        this.disabled = true;
        ajax('deployguard_import_accept', {}, function () {
            pendingDecision = false;
            alert(S.acceptedAlert);
            location.reload();
        }, function (err) { showError(err); });
    });

    // ---- Rollback ----
    document.getElementById('deployguard-btn-rollback').addEventListener('click', function () {
        if (!confirm(S.confirmRollback)) { return; }
        this.disabled = true;
        ajax('deployguard_import_rollback', {}, function () {
            pendingDecision = false;
            alert(S.rollbackCompleteAlert);
            location.reload();
        }, function (err) { showError(err); });
    });

    function escHtml(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    // "not currently installed" and "different version" are both worth
    // flagging with the current -> import arrow; an identical version is a
    // no-op restore, so just show it once rather than "1.2.3 -> 1.2.3".
    function versionCompareCell(current, importVersion) {
        importVersion = importVersion || '';
        if (current === '') {
            return S.notInstalledArrow(escHtml(importVersion));
        }
        if (current === importVersion) {
            return escHtml(importVersion);
        }
        return S.versionArrow(escHtml(current), escHtml(importVersion));
    }
})();
