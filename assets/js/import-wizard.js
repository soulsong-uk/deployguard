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

    // Shared with export-wizard.js — see util.js's own docblock. Aliased to
    // bare names so every existing call site below (ajax(...), showError(...),
    // etc.) keeps working unchanged. Note ajax() now has a client-side
    // AbortController timeout this file never had before — see util.js's own
    // docblock for why that gap was a real bug, not just missing duplication.
    var ajax                          = window.DeployGuardUtil.ajax;
    var showError                     = window.DeployGuardUtil.showError;
    var escHtml                       = window.DeployGuardUtil.escHtml;
    var formatBytes                   = window.DeployGuardUtil.formatBytes;
    var scrollToPanelTop              = window.DeployGuardUtil.scrollToPanelTop;
    var classifyHttpError             = window.DeployGuardUtil.classifyHttpError;
    var looksLikeServerOrTimeoutError = window.DeployGuardUtil.looksLikeServerOrTimeoutError;
    // Set from the swap/done response just before pollThumbnailRegen(0): true
    // when the server scoped regeneration to this import's own media files.
    var regenScoped                   = false;
    var regenScopedCount              = 0;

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
    var firstPollError  = ''; // the first error of that streak — see poll()'s onError
    var pendingDecision = false;
    // Which confirmations the Selective start button currently needs (set
    // when a package is analysed; see updateStartGate()).
    var gateRoles       = false;
    var gateCredentials = false;

    /**
     * The Selective "Start import" button is enabled only when every
     * confirmation that's showing is ticked: roles overwrite and/or settings
     * containing passwords or API keys.
     */
    function updateStartGate() {
        var btn = document.getElementById('deployguard-btn-start-import');
        if (!btn) { return; }
        btn.disabled = (gateRoles && !document.getElementById('deployguard-roles-confirm').checked)
            || (gateCredentials && !document.getElementById('deployguard-credentials-confirm').checked);
    }
    var restoreFilename = (new URLSearchParams(window.location.search)).get('restore') || '';
    var lastPreview      = [];   // most recent selective preview rows, for the done-screen summary
    var skippedStep2     = false; // true when a single-plugin/theme backup jumped straight to Step 3

    window.addEventListener('beforeunload', function (e) {
        if (!jobActive && !pendingDecision) { return; }
        e.preventDefault();
        e.returnValue = S.beforeUnloadWarning;
    });

    // "Go to Imports Page" is where a pending decision is made (the only place
    // after a Full Restore, whose Accept/Rollback are hidden here), so leaving
    // through it must not trigger the "leave without finishing?" warning
    // (found in manual test P4-H1, 2026-11-15). A running job still warns.
    var importsLink = document.getElementById('deployguard-link-import-history');
    if (importsLink) {
        importsLink.addEventListener('click', function () {
            if (!jobActive) { pendingDecision = false; }
        });
    }

    // classifyHttpError/looksLikeServerOrTimeoutError/ajax are now shared with
    // export-wizard.js — see the aliases above and util.js's own docblock. The
    // shared ajax() takes an {timeoutMs, retries} options object as its 5th
    // arg now, not a bare retriesLeft number — see the verbose-toggle listener
    // below for the one call site that used to pass one.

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

    // showError is now shared — see the alias above.

    // Only shown for errors that look like a server/gateway problem — a validation
    // message ("please select a file") doesn't need "try again later" advice. Import
    // has no per-mode levers to suggest (unlike Selective Deploy's post-type/file
    // checkboxes) since the package's content is already fixed once exported, so this
    // is deliberately shorter than export-wizard.js's buildErrorSuggestions().
    function buildErrorSuggestions(message) {
        if (!looksLikeServerOrTimeoutError(message)) { return []; }
        return [S.suggestionContactHost, S.suggestionRetry];
    }

    // Reported live: on a large database, Confirm Full Restore's swap AJAX
    // call had a big, silent delay with no visible feedback at all — the
    // button just sat disabled, indistinguishable from a genuinely hung
    // request. Same shape as export-wizard.js's showScanningIndicator()/
    // hideScanningIndicator() (a single blocking request with no tick loop
    // to report real progress from, so visible motion + a ticking elapsed
    // count is the only feedback available) — this is a direct port of that
    // pattern for the one other place this codebase has an equivalent
    // single-long-request call. Inserted right after the button — the last
    // thing in #deployguard-full-preview-wrap (templates/import/wizard.php),
    // so this is already effectively "at the bottom of the page" for this step.
    function showRestoringIndicator(btn) {
        if (!btn || !btn.parentNode) { return null; }
        var note = document.createElement('span');
        note.className = 'description deployguard-restoring-note';
        note.style.marginLeft = '8px';

        var spinner = document.createElement('span');
        spinner.className = 'deployguard-spinner';
        note.appendChild(spinner);

        var text = document.createElement('span');
        text.textContent = S.restoringInProgress;
        note.appendChild(text);

        btn.parentNode.insertBefore(note, btn.nextSibling);

        var startedAt = Date.now();
        var timer = setInterval(function () {
            var seconds = Math.round((Date.now() - startedAt) / 1000);
            text.textContent = S.restoringInProgress + S.restoringElapsedSuffix(seconds);
        }, 1000);

        return { note: note, timer: timer };
    }

    function hideRestoringIndicator(handle) {
        if (!handle) { return; }
        clearInterval(handle.timer);
        if (handle.note && handle.note.parentNode) { handle.note.parentNode.removeChild(handle.note); }
    }

    // "Show detailed log" toggle for THIS job only (see SettingsAdmin::
    // ajaxToggleVerbose()) — a temporary override stored in this job's own
    // ImportState, never the persisted Verbose Logging setting. Lives in the
    // persistent header (see wizard.php), so it's visible before a job exists
    // too (a fresh upload, or ?restore= from Packages) — in that case there's
    // no job yet to attach a temporary override to, so it's a no-op (reverted)
    // until jobId is set. Reverts the checkbox on any other failure too, so it
    // never shows a state that wasn't actually saved.
    var verboseToggle = document.getElementById('deployguard-verbose-toggle');
    if (verboseToggle) {
        verboseToggle.addEventListener('change', function () {
            var checkbox = this;
            var enabled  = checkbox.checked;
            if (!jobId) {
                checkbox.checked = !enabled;
                return;
            }
            // retries=2: this toggle is the one control still clickable while
            // an unrelated tick/init/swap request briefly holds the WordPress
            // .maintenance file open (see util.js ajax()'s own docblock) — a
            // cheap, idempotent boolean flip, so blind retry here is safe in
            // a way it isn't for the function's other (default, no-retry) callers.
            ajax('deployguard_toggle_verbose', { enabled: enabled ? '1' : '', job_id: jobId, job_type: 'import' }, function () {
                // no-op on success — checkbox already reflects the new state
            }, function (err) {
                checkbox.checked = !enabled;
                showError(S.verboseToggleFailedError(err));
            }, { retries: 2 });
        });
    }

    // scrollToPanelTop is now shared — see the alias above.

    function showStep(n) {
        document.querySelectorAll('.deployguard-step').forEach(function (el) { el.style.display = 'none'; });
        var el = document.getElementById('deployguard-step-' + n);
        if (el) { el.style.display = ''; }
        document.getElementById('deployguard-error-banner').style.display = 'none';
        scrollToPanelTop();
    }

    // Shows the package's file name at the top of the page (textContent, never innerHTML).
    function showImportFilename(name) {
        var el = document.getElementById('deployguard-import-filename');
        if (!el || !name) { return; }
        el.textContent = '';
        var strong = document.createElement('strong');
        strong.textContent = S.importFileLabel + ' ';
        el.appendChild(strong);
        el.appendChild(document.createTextNode(name));
        el.style.display = '';
    }

    // ---- Restore-from-package mode (arrived via ?restore= from packages page) ----
    if (restoreFilename) {
        showImportFilename(restoreFilename);
        packageName = restoreFilename;
        var note = document.getElementById('deployguard-restore-from-note');
        if (note) { note.textContent = S.restoringFromNote(restoreFilename); note.style.display = ''; }
        showStep(2);
        analysePackage();
    }

    // ---- Step 1: Upload ----
    document.getElementById('deployguard-file-input').addEventListener('change', function () {
        document.getElementById('deployguard-btn-upload').disabled = !this.files.length;
        // Full name of the chosen file (the browser's own box cuts long names short).
        var picked = document.getElementById('deployguard-selected-file');
        if (picked) {
            picked.textContent   = this.files.length ? S.selectedFileLabel(this.files[0].name) : '';
            picked.style.display = this.files.length ? '' : 'none';
        }
    });

    document.getElementById('deployguard-btn-upload').addEventListener('click', function () {
        var file = document.getElementById('deployguard-file-input').files[0];
        if (!file) { showError(S.pleaseSelectFile); return; }
        this.disabled = true;
        showImportFilename(file.name);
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
        }

        // WordPress/PHP/DeployGuard version checks now run for every mode (previously
        // full_backup only — see CompatibilityChecker's own docblock on why every mode
        // pushes real content between two WP installs and deserves the same version
        // comparison, not just a restore). The file/writability rows CompatibilityChecker
        // still only returns for full_backup, so this renders the same 3-row table for
        // every other mode and the fuller one for Full Backup — no mode-specific branching
        // needed here, data.compatibility already reflects the right rows for this mode.
        html += renderCompatibility(data.compatibility || []);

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
        gateRoles = hasRoles;

        // Settings risks (audit P2-H1/H2), from SettingsRiskScanner via the
        // analyse response. Selective packages only — a Full Restore puts a
        // whole site back on purpose. Filled with textContent, never HTML.
        var isSelectivePackage = !isFullBackup && !isPluginBackup && !isThemeBackup && !isCoreBackup && !isMediaBackup;
        var risks      = (isSelectivePackage && data.settings_risks) || {};
        var credNames  = Object.keys(risks.credentials || {});
        var siteFlags  = risks.site_flags || [];
        var fillList = function (id, items) {
            var ul = document.getElementById(id);
            ul.textContent = '';
            items.forEach(function (text) {
                var li = document.createElement('li');
                li.textContent = text;
                ul.appendChild(li);
            });
        };
        fillList('deployguard-credentials-list', credNames.map(function (name) {
            var fields = (risks.credentials[name] || []).filter(function (f) { return f !== '(value)'; });
            return fields.length ? name + ' (' + fields.join(', ') + ')' : name;
        }));
        fillList('deployguard-site-flags-list', siteFlags);
        document.getElementById('deployguard-credentials-confirm').checked = false;
        document.getElementById('deployguard-credentials-warning').style.display = credNames.length ? '' : 'none';
        document.getElementById('deployguard-site-flags-warning').style.display  = siteFlags.length ? '' : 'none';
        document.getElementById('deployguard-settings-risk-wrap').style.display  = (credNames.length || siteFlags.length) ? '' : 'none';
        gateCredentials = credNames.length > 0;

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
        updateStartGate();   // re-enabled once every shown confirmation is ticked

        // Plugin/theme files restore picker — for a selective package with plugins
        // included (hasPluginFiles = manifest.content.include_plugins). Themes have
        // no repo-download mechanism at all (confirmed via repo-wide search — see
        // PackageSummary.php's own comment on this), so theme_slugs alone is still
        // the full picture there; plugins do (content.plugins_from_repo — the same
        // "Include Plugin Files" unchecked mechanism plugin_backup/full_backup use,
        // see ExportManager::applyPluginRepoAvailability()), and previously only
        // content.plugin_slugs (bundled FILES) was ever shown here — a package with
        // e.g. 1 bundled plugin and 24 more fetched from WordPress.org at restore
        // time showed only that 1, silently leaving the other 24 with no picker
        // entry and no way to exclude them. Both lists now render into the same
        // checkbox group (renderPluginFileRestorePicker()) and are unioned so
        // Select All / the submit handler's filtering (below) covers both.
        var pluginRestoreWrap = document.getElementById('deployguard-plugin-files-restore-wrap');
        var themeRestoreWrap  = document.getElementById('deployguard-theme-files-restore-wrap');
        if (!isFileOnlyRestore) {
            var pluginFileSlugs = hasPluginFiles ? (m.content.plugin_slugs || []) : [];
            var pluginRepoEntries = hasPluginFiles ? (m.content.plugins_from_repo || {}) : {};
            var themeFileSlugs  = hasThemeFiles  ? (m.content.theme_slugs  || []) : [];
            var hasAnyPluginItem = pluginFileSlugs.length > 0 || Object.keys(pluginRepoEntries).length > 0;
            pluginRestoreWrap.style.display = hasAnyPluginItem ? '' : 'none';
            themeRestoreWrap.style.display  = themeFileSlugs.length  ? '' : 'none';
            // "installed -> package" versions beside each item (2026-11-15):
            // package versions from content.plugins/themes (bundled) and
            // plugins_from_repo (fetched from WordPress.org); installed ones
            // from ImportAjax::currentVersions() as 'plugin:<slug>'/'theme:<slug>'.
            // Packages made before then have no versions: names only.
            var fileVersions = { current: data.current_versions || {}, plugins: indexBySlug(m.content.plugins), themes: indexBySlug(m.content.themes) };
            renderPluginFileRestorePicker('deployguard-plugin-files-restore-list', 'deployguard-plugin-file-cb', 'deployguard-plugin-file-cb-all', pluginFileSlugs, pluginRepoEntries, fileVersions);
            renderSlugRestoreList('deployguard-theme-files-restore-list', 'deployguard-theme-file-cb', 'deployguard-theme-file-cb-all', themeFileSlugs, fileVersions);
            // Pro: "Back up the plugins and themes this import replaces" (absent
            // from the free build). Unticked each time a package is analysed;
            // "Bundle plugin files" only matters when plugins are carried.
            var backupWrap = document.getElementById('deployguard-backup-replaced-wrap');
            if (backupWrap) {
                var carriesFiles = hasAnyPluginItem || themeFileSlugs.length > 0;
                backupWrap.style.display = carriesFiles ? '' : 'none';
                document.getElementById('deployguard-backup-replaced').checked = false;
                document.getElementById('deployguard-backup-bundle').checked   = false;
                document.getElementById('deployguard-backup-bundle-row').style.display  = hasAnyPluginItem ? '' : 'none';
                document.getElementById('deployguard-backup-bundle-desc').style.display = hasAnyPluginItem ? '' : 'none';
            }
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
        // .deployguard-list (the same responsive flex component used by the
        // Export Wizard's Plugin/Theme Backup pickers, Packages, and Import
        // History — see admin.css) instead of a <table class="widefat">, plus
        // the deployguard-list-picker modifier for the same checkbox-name-
        // version row layout on mobile as those pickers. role="table"/"row"/
        // "columnheader"/"cell" preserve real table semantics for screen
        // readers despite the div-based markup.
        var html = '<div class="deployguard-list deployguard-list-picker" role="table" aria-label="' + escHtml(S.columnPlugin) + '">'
            + '<div class="deployguard-list-header" role="row">'
            + '<div class="deployguard-col" role="columnheader" style="flex:0 0 32px"><input type="checkbox" id="deployguard-plugin-cb-all" aria-label="' + escHtml(S.selectAll) + '" checked /></div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:2">' + escHtml(S.columnPlugin) + '</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnInstalledImport) + '</div>'
            + '</div>';
        plugins.forEach(function (p, i) {
            var current = (currentVersions && currentVersions[p.slug]) || '';
            var name    = p.name || p.slug;
            html += '<div class="deployguard-list-row' + (i % 2 === 1 ? ' deployguard-row-alt' : '') + '" role="row">'
                + '<div class="deployguard-col" role="cell" style="flex:0 0 32px;align-self:flex-start"><input type="checkbox" class="deployguard-plugin-cb" value="' + escHtml(p.slug) + '" aria-label="' + escHtml(name) + '" checked /></div>'
                + '<div class="deployguard-col" role="cell" style="flex:2" data-label="' + escHtml(S.columnPlugin) + '"><strong>' + escHtml(name) + '</strong><br><code style="font-size:11px">' + escHtml(p.slug) + '</code></div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnInstalledImport) + '">' + versionCompareCell(current, p.version) + '</div>'
                + '</div>';
        });
        html += '</div>';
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
    // [{slug, name, version}, ...] -> { lower-cased slug: entry }
    // '1' when a checkbox exists, is shown and ticked; '' otherwise (Pro-only
    // controls are absent from the free build).
    function checkedFlag(id) {
        var el = document.getElementById(id);
        if (!el || !el.checked) { return ''; }
        var wrap = document.getElementById('deployguard-backup-replaced-wrap');
        return (wrap && wrap.style.display === 'none') ? '' : '1';
    }

    function indexBySlug(list) {
        var out = {};
        (list || []).forEach(function (e) { if (e && e.slug) { out[String(e.slug).toLowerCase()] = e; } });
        return out;
    }

    // " 5.18.0 → 5.19.0" (or "not installed → x") after an item's name, or ''
    // when the package didn't record a version.
    function fileVersionNote(kind, slug, packageVersion, versions) {
        if (!versions || !packageVersion) { return ''; }
        var current = (versions.current && versions.current[kind + ':' + slug]) || '';
        return ' <span class="description">' + versionCompareCell(current, packageVersion) + '</span>';
    }

    function renderSlugRestoreList(containerId, cbClass, allCbId, slugs, versions) {
        var el = document.getElementById(containerId);
        if (!el) { return; }
        if (!slugs.length) {
            el.innerHTML = '';
            return;
        }
        var html = '<p style="margin:0 0 6px"><label><input type="checkbox" id="' + allCbId + '" checked /> <strong>' + S.selectAll + '</strong></label></p>'
            + '<div style="display:flex;flex-wrap:wrap;gap:4px 20px">';
        slugs.forEach(function (slug) {
            var info = versions && versions.themes ? versions.themes[String(slug).toLowerCase()] : null;
            html += '<label style="min-width:150px"><input type="checkbox" class="' + cbClass + '" value="' + escHtml(slug) + '" checked /> ' + escHtml((info && info.name) || slug)
                + fileVersionNote('theme', slug, info && info.version, versions) + '</label>';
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

    /**
     * Plugin-specific version of renderSlugRestoreList() above: unions bundled
     * plugin files (bare slugs, content.plugin_slugs) with plugins fetched from
     * WordPress.org instead (content.plugins_from_repo — a slug-keyed map of
     * {name, version}, only present at all when the source export had
     * "Include Plugin Files" unchecked). Both share one checkbox class/Select
     * All, so gatherCheckedSlugs() and the submit handler's filtering need no
     * changes to cover either kind. Themes have no repo-download equivalent —
     * renderSlugRestoreList() alone still covers theme_slugs.
     */
    function renderPluginFileRestorePicker(containerId, cbClass, allCbId, bundledSlugs, repoEntries, versions) {
        var el = document.getElementById(containerId);
        if (!el) { return; }
        var repoSlugs = Object.keys(repoEntries || {});
        if (!bundledSlugs.length && !repoSlugs.length) {
            el.innerHTML = '';
            return;
        }
        var html = '<p style="margin:0 0 6px"><label><input type="checkbox" id="' + allCbId + '" checked /> <strong>' + S.selectAll + '</strong></label></p>'
            + '<div style="display:flex;flex-wrap:wrap;gap:4px 20px">';
        bundledSlugs.forEach(function (slug) {
            var info = versions && versions.plugins ? versions.plugins[String(slug).toLowerCase()] : null;
            html += '<label style="min-width:150px"><input type="checkbox" class="' + cbClass + '" value="' + escHtml(slug) + '" checked /> '
                + escHtml((info && info.name) || slug) + fileVersionNote('plugin', slug, info && info.version, versions)
                + ' <span class="description">(' + escHtml(S.bundledBadge) + ')</span></label>';
        });
        repoSlugs.forEach(function (slug) {
            var name = (repoEntries[slug] && repoEntries[slug].name) || slug;
            html += '<label style="min-width:150px"><input type="checkbox" class="' + cbClass + '" value="' + escHtml(slug) + '" checked /> '
                + escHtml(name) + fileVersionNote('plugin', slug, repoEntries[slug] && repoEntries[slug].version, versions)
                + ' <span class="description">(' + escHtml(S.downloadBadge) + ')</span></label>';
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
        // Same .deployguard-list flex component as renderPluginRestoreList()
        // above, minus the checkbox column (informational only — see this
        // function's own docblock for why theme restores have no per-item
        // selection).
        var html = '<p>' + S.themesWillBeRestored + '</p>'
            + '<div class="deployguard-list deployguard-list-picker" role="table" aria-label="' + escHtml(S.columnTheme) + '">'
            + '<div class="deployguard-list-header" role="row">'
            + '<div class="deployguard-col" role="columnheader" style="flex:2">' + escHtml(S.columnTheme) + '</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnInstalledImport) + '</div>'
            + '</div>';
        themes.forEach(function (t, i) {
            var slug    = t.slug || t; // tolerate older packages: plain slug strings
            var name    = t.name || slug;
            var version = t.version || '';
            var current = (currentVersions && currentVersions[slug]) || '';
            html += '<div class="deployguard-list-row' + (i % 2 === 1 ? ' deployguard-row-alt' : '') + '" role="row">'
                + '<div class="deployguard-col" role="cell" style="flex:2" data-label="' + escHtml(S.columnTheme) + '"><strong>' + escHtml(name) + '</strong><br><code style="font-size:11px">' + escHtml(slug) + '</code></div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnInstalledImport) + '">' + versionCompareCell(current, version) + '</div>'
                + '</div>';
        });
        html += '</div>';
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
    document.getElementById('deployguard-roles-confirm').addEventListener('change', updateStartGate);
    // Same for settings that hold passwords/API keys (audit P2-H1) — also
    // required server-side (ImportAjax::ajax_init()).
    document.getElementById('deployguard-credentials-confirm').addEventListener('change', updateStartGate);

    // Conflict Strategy explainer — show only the description matching the
    // currently-selected option (see templates/import/wizard.php's
    // .deployguard-strategy-desc paragraphs).
    // Also keeps the one-line summary beside the dropdown in step (each
    // <option>'s data-summary; the full text is in the collapsible below it).
    document.getElementById('deployguard-conflict-strategy').addEventListener('change', function () {
        var selected = this.value;
        document.querySelectorAll('.deployguard-strategy-desc').forEach(function (el) {
            el.style.display = el.getAttribute('data-strategy') === selected ? '' : 'none';
        });
        var opt     = this.options[this.selectedIndex];
        var summary = document.getElementById('deployguard-strategy-summary');
        if (summary && opt) { summary.textContent = opt.getAttribute('data-summary') || ''; }
    });

    // Shared "start the import job & begin polling" tail for every Step-3
    // start button (Selective/Full/Plugin-restore/Backup-restore) — only the
    // opts payload and pre-ajax UI prep (disabling the button, filtering the
    // manifest, etc.) differ per call site.
    function startImportJob(opts) {
        ajax('deployguard_import_init', opts, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err) { showError(err); });
    }

    // ---- Step 3-theme / Step 3-core: Theme/Core backup restore ----
    // No per-item filtering (unlike plugin restore) — the manifest is submitted as-is.
    function startBackupRestore(btn) {
        btn.disabled = true;
        showStep(4);
        startImportJob({
            package_path: packagePath,
            package_name: packageName,
            manifest:     JSON.stringify(manifest)
        });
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
                var checkedPluginSlugs = gatherCheckedSlugs('deployguard-plugin-file-cb');
                filteredManifest.content.plugin_slugs = checkedPluginSlugs;
                // plugins_from_repo (plugins fetched from WordPress.org instead of
                // bundled — see renderPluginFileRestorePicker()'s own docblock)
                // previously had no filter applied here at all: afterSelectivePluginFiles()
                // reads manifest.content.plugins_from_repo directly, so every one of
                // these was downloaded regardless of this picker even existing for
                // them. Same fix already applied to plugin_backup's own restore above.
                if (filteredManifest.content.plugins_from_repo) {
                    var filteredFromRepo = {};
                    Object.keys(filteredManifest.content.plugins_from_repo).forEach(function (slug) {
                        if (checkedPluginSlugs.indexOf(slug) !== -1) {
                            filteredFromRepo[slug] = filteredManifest.content.plugins_from_repo[slug];
                        }
                    });
                    filteredManifest.content.plugins_from_repo = filteredFromRepo;
                }
            }
            if (document.getElementById('deployguard-theme-files-restore-wrap').style.display !== 'none') {
                filteredManifest.content.theme_slugs = gatherCheckedSlugs('deployguard-theme-file-cb');
            }
        }
        manifest = filteredManifest;

        startImportJob({
            package_path:      packagePath,
            package_name:      packageName,
            source_url:        sourceUrl,
            conflict_strategy: document.getElementById('deployguard-conflict-strategy').value,
            author_strategy:   document.getElementById('deployguard-author-strategy').value,
            full_restore:      '',
            settings_risk_ack: document.getElementById('deployguard-credentials-confirm').checked ? '1' : '',
            backup_replaced_files:      checkedFlag('deployguard-backup-replaced'),
            backup_bundle_plugin_files: checkedFlag('deployguard-backup-bundle'),
            manifest:          JSON.stringify(filteredManifest)
        });
    });

    // ---- Step 3-full: Full restore ----
    document.getElementById('deployguard-btn-start-restore').addEventListener('click', function () {
        this.disabled = true;
        showStep(4);

        startImportJob({
            package_path:  packagePath,
            package_name:  packageName,
            source_url:    sourceUrl,
            full_restore:  '1',
            manifest:      JSON.stringify(manifest)
        });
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
        // manifest.plugin_backup.plugins (filtered above) lists EVERY selected
        // plugin, whether or not its files are actually in the zip.
        // plugins_from_repo is a SEPARATE, slug-keyed map of just the ones
        // excluded from the zip and re-downloaded from WordPress.org instead
        // (ManifestBuilder::pluginRepoManifestFields()) — tickRestorePluginRepoDownload()
        // reads that map directly and, without this, ignores this picker
        // entirely: unchecking a repo-download plugin removed it from
        // `plugins` (inert for a plugin with no bundled files anyway) but
        // left it in `plugins_from_repo`, so every one of them was still
        // downloaded regardless of what was unchecked here.
        if (filteredManifest.plugin_backup && filteredManifest.plugin_backup.plugins_from_repo) {
            var filteredFromRepo = {};
            Object.keys(filteredManifest.plugin_backup.plugins_from_repo).forEach(function (slug) {
                if (checkedSlugs.indexOf(slug) !== -1) {
                    filteredFromRepo[slug] = filteredManifest.plugin_backup.plugins_from_repo[slug];
                }
            });
            filteredManifest.plugin_backup.plugins_from_repo = filteredFromRepo;
        }
        manifest = filteredManifest;

        showStep(4);

        startImportJob({
            package_path: packagePath,
            package_name: packageName,
            manifest:     JSON.stringify(filteredManifest)
        });
    });

    // ── Tick-driven spinner ──────────────────────────────────────────────────
    // Same design as the standalone installer's own progress spinner (see
    // resources/installer/assets/wizard.js's makeTicker() — this is a direct
    // port, adapted to this wizard's single progress bar instead of the
    // installer's two). Nudged one step per successful tick response, so it
    // only turns while the server keeps answering; if a tick goes overdue
    // (DEPLOYGUARD_STALL_MS with no response) it pauses mid-rotation and
    // turns amber, with a note counting up, so a genuinely stalled import
    // actually looks stalled instead of spinning forever regardless.
    var DEPLOYGUARD_STALL_MS = 10000;

    function makeTicker(spinId, noteId) {
        var spin = document.getElementById(spinId);
        var note = document.getElementById(noteId);
        var stallTimer = null, elapsedTimer = null, stalledAt = 0;

        function clearTimers() {
            if (stallTimer)   { clearTimeout(stallTimer);   stallTimer = null; }
            if (elapsedTimer) { clearInterval(elapsedTimer); elapsedTimer = null; }
        }
        function running() {
            if (!spin) { return; }
            spin.classList.add('deployguard-spin');
            spin.style.animationPlayState = 'running';
            spin.classList.remove('deployguard-stalled');
            if (note) { note.hidden = true; }
        }
        function showElapsed() {
            if (!note) { return; }
            var s = Math.round((Date.now() - stalledAt) / 1000) + Math.round(DEPLOYGUARD_STALL_MS / 1000);
            note.textContent = S.importStalledNote(s);
            note.hidden = false;
        }
        // Re-armed on every tick: while responses keep coming the spinner
        // just keeps turning; only a genuinely overdue tick freezes it.
        function arm() {
            clearTimers();
            stallTimer = setTimeout(function () {
                if (spin) { spin.style.animationPlayState = 'paused'; spin.classList.add('deployguard-stalled'); }
                stalledAt = Date.now();
                showElapsed();
                elapsedTimer = setInterval(showElapsed, 1000);
            }, DEPLOYGUARD_STALL_MS);
        }
        return {
            start: function () {
                if (spin) { spin.hidden = false; spin.classList.remove('deployguard-errored'); }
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
                if (spin) { spin.hidden = true; spin.classList.remove('deployguard-spin'); }
                if (note) { note.hidden = true; }
            },
            fail: function () {
                clearTimers();
                if (spin) {
                    spin.style.animationPlayState = 'paused';
                    spin.classList.remove('deployguard-stalled');
                    spin.classList.add('deployguard-errored');
                    spin.hidden = false;
                }
                if (note) { note.hidden = true; }
            }
        };
    }
    var importTicker = makeTicker('deployguard-tick-spinner', 'deployguard-stall-note');

    // ---- Polling ----
    function startPolling() {
        importTicker.start();
        schedulePoll();
    }

    function schedulePoll() {
        pollInterval = setTimeout(poll, 400);
    }

    function stopPolling() {
        if (pollInterval) { clearTimeout(pollInterval); pollInterval = null; }
        jobActive = false;
    }

    // Shared "done screen" tail for file-only restores (Plugin/Theme/Core/
    // Media Backup) — no database changes were made, so rollback/accept/
    // decision-note/import-history-link are all irrelevant and hidden. The
    // Selective/Full restore paths in poll()'s 'done' branch each have their
    // own distinct rollback/accept decision, so they're not part of this
    // shared shape.
    function showFileOnlyDoneScreen(title, text) {
        document.getElementById('deployguard-done-title').textContent = title;
        document.getElementById('deployguard-done-text').textContent  = text;
        document.getElementById('deployguard-btn-rollback').style.display = 'none';
        document.getElementById('deployguard-btn-accept').style.display   = 'none';
        document.getElementById('deployguard-done-decision-note').style.display = 'none';
        document.getElementById('deployguard-link-import-history').style.display = 'none';
    }

    function poll() {
        if (!jobId) { return; }
        ajax('deployguard_import_tick', { job_id: jobId }, function (data) {
            pollFailCount = 0; // a successful tick resets any prior retry backoff
            importTicker.tick();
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
                importTicker.stop();
                if (data.preview_mode === 'full_restore') {
                    renderFullRestorePreview(data);
                    renderWaitingBanner('deployguard-full-preview-wrap', S.waitingFullRestoreTitle, S.waitingFullRestoreText, data.site_blocked);
                    startRestoreKeepalive();
                    document.getElementById('deployguard-full-preview-wrap').style.display = '';
                } else {
                    renderWaitingBanner('deployguard-preview-wrap', S.waitingChoicesTitle, S.waitingChoicesText, data.site_blocked);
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
                importTicker.stop();
                // Every finished import can carry warnings (rows or files that
                // didn't make it — ImportManager::rowProblemWarnings()). The
                // plugin/theme/core/media branches below never rendered them;
                // branches that do call this again pass the same data.
                renderPostImportWarnings(data.warnings);
                // No longer relevant once the run has finished — nothing left to poll.
                var verboseToggleWrap = document.getElementById('deployguard-verbose-toggle-wrap');
                if (verboseToggleWrap) { verboseToggleWrap.style.display = 'none'; }
                if (isPluginBackup) {
                    var plugins = (manifest.plugin_backup && manifest.plugin_backup.plugins) || [];
                    plugins.forEach(function (p) {
                        updateProgress(100, S.restoredItem(p.name || p.slug));
                    });
                    updateProgress(100, plugins.length ? '' : S.pluginFilesRestored);
                    showFileOnlyDoneScreen(S.pluginFilesRestoredTitle, S.pluginFilesRestoredText);
                } else if (isThemeBackup) {
                    var themes = (manifest.theme_backup && manifest.theme_backup.themes) || [];
                    themes.forEach(function (slug) {
                        updateProgress(100, S.restoredTheme(slug));
                    });
                    showFileOnlyDoneScreen(S.themeFilesRestoredTitle, S.themeFilesRestoredText);
                } else if (isCoreBackup) {
                    var dirs = (manifest.core_backup && manifest.core_backup.dirs) || [];
                    dirs.forEach(function (d) {
                        updateProgress(100, S.restoredItem(d));
                    });
                    showFileOnlyDoneScreen(S.coreRestoredTitle, S.coreRestoredText);
                } else if (isMediaBackup) {
                    showFileOnlyDoneScreen(S.mediaFilesRestoredTitle, S.mediaFilesRestoredText);
                    // data.regen_thumbs (see ImportManager::tickBackupRestore()'s
                    // 'done' case — set when this package's "Include Generated
                    // Image Sizes" was unchecked, so restored files need their
                    // thumbnails rebuilt) is picked up by the SHARED check below,
                    // not here — reported live: this branch used to ALSO call
                    // pollThumbnailRegen(0) directly, so a media-only-originals
                    // import called it twice (once here, once from the shared
                    // check), logging "This backup was made without generated
                    // image sizes…" in the log twice for the same single run.
                } else if (data.auto_applied && data.content_applied) {
                    // Selective import with nothing to decide (no ID-collision
                    // choices): tickSwapPreview() applied it straight away instead
                    // of waiting on Confirm (2026-12-02, user request). Same done
                    // screen as the Confirm button's: Accept / Rollback.
                    lastPreview = data.preview || [];
                    pendingDecision = true;
                    renderImportSummary(manifest, lastPreview);
                    renderPostImportWarnings(data.warnings);
                    document.getElementById('deployguard-btn-rollback').style.display = '';
                    document.getElementById('deployguard-btn-accept').style.display   = '';
                    document.getElementById('deployguard-done-decision-note').style.display = '';
                    updateProgress(100, S.deployedLabel);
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
                        // Reported live: "an import with no pages, just settings and
                        // roles does not present an accept button - however, in
                        // imports there is the possibility to accept and rollback."
                        // A real pending decision genuinely exists here — swap()
                        // (called internally by tickSwapPreview() for this exact
                        // case) already ran the same TableSwapper::upsert()/
                        // ImportHistory::record() pending-backup mechanism every
                        // other import path uses, and ImportManager::accept() is
                        // fully generic (keyed on that same persisted state, not on
                        // how it got there) — so Accept works correctly here with
                        // no backend change needed. Rollback was already
                        // conditionally shown for this exact case; Accept, the
                        // decision note (which explains the 24h auto-accept and the
                        // Imports-page fallback), and pendingDecision (the
                        // "leave without finishing" warning) were not — all three
                        // now follow the same options_changed condition Rollback
                        // already used, instead of being unconditionally suppressed
                        // just below regardless of it.
                        pendingDecision = true;
                        document.getElementById('deployguard-done-text').textContent = S.settingsAppliedDirectlyText;
                        document.getElementById('deployguard-btn-rollback').style.display = '';
                        document.getElementById('deployguard-btn-accept').style.display   = '';
                        document.getElementById('deployguard-done-decision-note').style.display = '';
                    } else {
                        document.getElementById('deployguard-done-text').textContent  = S.nothingToReviewText;
                        document.getElementById('deployguard-btn-rollback').style.display = 'none';
                        document.getElementById('deployguard-btn-accept').style.display   = 'none';
                        document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    }
                } else {
                    renderImportSummary(manifest, lastPreview);
                    updateProgress(100, S.completeLabel);
                }
                document.getElementById('deployguard-done-wrap').style.display = '';
                maybeShowDiviCacheNote();
                scrollToPanelTop();
                // The single, canonical place this whole 'done' branch kicks off
                // a background regen — covers isMediaBackup and the auto-applied
                // path (tickSwapPreview() calling swap() internally when there's
                // nothing to preview) alike; a no-op for isPluginBackup/
                // isThemeBackup/isCoreBackup, which never set data.regen_thumbs at
                // all. The two explicit "Confirm" button handlers below cover the
                // interactive Preview -> Confirm & Apply path themselves (each with
                // their own single call, same reasoning), since that path never
                // reaches this generic polling branch.
                if (data.regen_thumbs) {
                    regenScoped = !!(data && data.regen_thumbs_scoped); regenScopedCount = (data && data.regen_thumbs_count) || 0;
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
            if (pollFailCount === 1) { firstPollError = err; }
            // A retry that finds the job gone means the server already ended it
            // (an error tick cancels and clears its state): retrying can't help,
            // and the first error is the one that says why. Before, its message
            // was replaced by "Import state not found or expired." (P5-H1 step 7).
            if (pollFailCount > 1 && /Import state not found or expired/.test(err)) {
                err           = firstPollError;
                pollFailCount = 6;
            }
            if (pollFailCount <= 5) {
                pollInterval = setTimeout(poll, Math.min(2000 * pollFailCount, 10000));
                return;
            }
            stopPolling();
            importTicker.fail();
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
        document.getElementById('deployguard-progress-pct').textContent = pct + '%';
        if (label) {
            var log = document.getElementById('deployguard-import-log');
            log.innerHTML += '<p>' + escHtml(label) + '</p>';
            log.scrollTop  = log.scrollHeight;
        }
    }

    // Big notice at the top of a screen that waits for the user (2026-12-02,
    // user request: an import left at Preview never finishes). Says whether
    // visitors are blocked meanwhile; ImportManager releases the restore lock
    // when it stops here, so normally they aren't and the notice says so.
    function renderWaitingBanner(wrapId, title, text, siteBlocked) {
        var wrap = document.getElementById(wrapId);
        if (!wrap) { return; }
        var banner = wrap.querySelector('.deployguard-waiting-banner');
        if (!banner) {
            banner = document.createElement('div');
            wrap.insertBefore(banner, wrap.firstChild);
        }
        banner.className = 'deployguard-waiting-banner' + (siteBlocked ? ' deployguard-waiting-banner--offline' : '');
        banner.innerHTML = '<p class="deployguard-waiting-banner-title">' + escHtml(title) + '</p>'
            + '<p>' + escHtml(text) + '</p>'
            + '<p><strong>' + escHtml(siteBlocked ? S.waitingSiteOffline : S.waitingSiteOnline) + '</strong></p>';
    }

    // While a Full Restore waits at Confirm, visitors stay on the maintenance
    // page (new wp-content, old database); the lock lasts 10 minutes, so the
    // open wizard renews it (ImportAjax::ajax_keepalive()). Stopped by
    // Confirm and Cancel; a closed tab lets it lapse on its own.
    var restoreKeepaliveTimer = null;
    function startRestoreKeepalive() {
        stopRestoreKeepalive();
        restoreKeepaliveTimer = setInterval(function () {
            ajax('deployguard_import_keepalive', { job_id: jobId }, function (d) {
                if (d && !d.site_blocked) { stopRestoreKeepalive(); }
            }, function () {});
        }, 120000);
    }
    function stopRestoreKeepalive() {
        if (restoreKeepaliveTimer) { clearInterval(restoreKeepaliveTimer); restoreKeepaliveTimer = null; }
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

        // .deployguard-list flex component instead of <table class="widefat">
        // — this row's third column is a real per-row decision (two radio
        // options), not just data, so it needs to reflow on mobile rather
        // than force a 3-column table to squeeze onto a phone screen. Each
        // radio pair also gets role="radiogroup"/aria-label so a screen
        // reader announces it as one decision with two named options rather
        // than two unrelated radios.
        var html = '<div class="notice notice-warning inline"><p>' + S.ambiguousIntro + '</p></div>';
        html += '<div class="deployguard-list" role="table" aria-label="' + escHtml(S.columnChoice) + '" style="margin-bottom:12px">'
            + '<div class="deployguard-list-header" role="row">'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnIncoming) + '</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnCurrentlyOnSite) + '</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnChoice) + '</div>'
            + '</div>';
        matches.forEach(function (m, i) {
            var name = 'deployguard-ambig-' + m.source_id;
            // Same creation date as the page at that ID here (ConflictResolver's
            // same_created): almost certainly the same page renamed, so "update in
            // place" is pre-selected. Otherwise it's most likely a different page
            // made separately on each site, and "create as new" stays the default.
            var sameCreated = !!m.same_created;
            html += '<div class="deployguard-list-row' + (i % 2 === 1 ? ' deployguard-row-alt' : '') + '" role="row">'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnIncoming) + '"><strong>' + escHtml(m.source_title || S.untitled) + '</strong><span class="description">' + escHtml(S.postTypeNote(m.type)) + '</span>'
                + '<br><span class="description">' + escHtml(sameCreated ? S.ambiguousLooksRenamed : S.ambiguousLooksDifferent) + '</span></div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnCurrentlyOnSite) + '">' + escHtml(m.live_title || S.untitled) + ' <span class="description">(ID ' + m.source_id
                + ', slug: ' + escHtml(m.live_slug || '') + escHtml(S.postTypeNote(m.live_post_type)) + ')' + escHtml(S.trashNote(m.live_post_status)) + '</span></div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnChoice) + '">'
                + '<div role="radiogroup" aria-label="' + escHtml(S.columnChoice) + ': ' + escHtml(m.source_title || S.untitled) + '">'
                + '<label><input type="radio" name="' + name + '" value="new"' + (sameCreated ? '' : ' checked') + '> ' + S.createAsNewPage + '</label><br>'
                + '<label><input type="radio" name="' + name + '" value="merge" class="deployguard-ambig-choice" data-source-id="' + m.source_id + '"' + (sameCreated ? ' checked' : '') + '> '
                + S.updateInPlace(escHtml(m.live_title || S.untitled)) + '</label>'
                + '</div>'
                + '</div>'
                + '</div>';
        });
        html += '</div>';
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

        // Same .deployguard-list flex conversion + radiogroup grouping as
        // renderAmbiguousMatches() above — see its comment for the reasoning.
        var html = '<div class="notice notice-warning inline"><p>' + S.ambiguousTermsIntro + '</p></div>';
        html += '<div class="deployguard-list" role="table" aria-label="' + escHtml(S.columnChoice) + '" style="margin-bottom:12px">'
            + '<div class="deployguard-list-header" role="row">'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnIncoming) + '</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnCurrentlyOnSite) + '</div>'
            + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.columnChoice) + '</div>'
            + '</div>';
        matches.forEach(function (m, i) {
            var key  = m.taxonomy + ':' + m.source_term_id;
            var name = 'deployguard-ambig-term-' + key.replace(/[^a-zA-Z0-9]/g, '-');
            var liveDisplay = escHtml(m.live_name || S.untitled) + ' ' + S.inTaxonomy(escHtml(m.live_taxonomy || ''));
            html += '<div class="deployguard-list-row' + (i % 2 === 1 ? ' deployguard-row-alt' : '') + '" role="row">'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnIncoming) + '"><strong>' + escHtml(m.source_name || S.untitled) + '</strong> <span class="description">' + S.inTaxonomy(escHtml(m.taxonomy)) + '</span></div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnCurrentlyOnSite) + '">' + liveDisplay + '</div>'
                + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.columnChoice) + '">'
                + '<div role="radiogroup" aria-label="' + escHtml(S.columnChoice) + ': ' + escHtml(m.source_name || S.untitled) + '">'
                + '<label><input type="radio" name="' + name + '" value="update" checked> ' + S.updateChoiceLabel + '</label><br>'
                + '<label><input type="radio" name="' + name + '" value="replace" class="deployguard-ambig-term-choice" data-term-key="' + escHtml(key) + '"> '
                + S.replaceChoiceLabel(liveDisplay) + '</label>'
                + '</div>'
                + '</div>'
                + '</div>';
        });
        html += '</div>';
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

    // formatBytes is now shared — see the alias above. It now has a GB tier
    // (>= comparisons) it didn't have here before — see util.js's own docblock.

    function renderFullRestorePreview(data) {
        var html = '<p>' + S.stagedTables(data.table_count || 0) + '</p>';
        if ((data.package_size || 0) > LARGE_PACKAGE_ADVISORY_BYTES) {
            html += '<p class="deployguard-notice deployguard-notice-info">'
                + S.largePackageAdvisory(formatBytes(data.package_size)) + '</p>';
        }
        document.getElementById('deployguard-full-preview-info').innerHTML = html;

        renderFullRestorePluginsChecklist(data.active_plugins || [], !!data.plugin_checklist_locked);

        // "Create or reset an admin account" — a static, page-load-time
        // capability flag (Pro + the Security tab's master toggle), not
        // per-response data, so it's read from the localized `deployguard`
        // object rather than `data` — see AdminMenu.php's own comment on
        // admin_account_reset_available.
        var adminAccountWrap = document.getElementById('deployguard-admin-account-wrap');
        if (adminAccountWrap) {
            adminAccountWrap.style.display = (typeof deployguard !== 'undefined' && deployguard.admin_account_reset_available) ? '' : 'none';
        }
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

    // Reveal the username/email/password fields only once the opt-in
    // checkbox itself is ticked — mirrors the checkbox-reveals-fields
    // pattern already used elsewhere in this wizard (e.g. the Conflict
    // Strategy control's own expandable detail).
    (function bindAdminAccountToggle() {
        var cb     = document.getElementById('deployguard-admin-account-cb');
        var fields = document.getElementById('deployguard-admin-account-fields');
        if (!cb || !fields) { return; }
        cb.addEventListener('change', function () {
            fields.style.display = cb.checked ? '' : 'none';
        });
    })();

    // Show/Hide button beside the admin-account password, so what was typed
    // can be checked before the restore replaces every account.
    (function bindPasswordReveal() {
        var btn   = document.querySelector('.deployguard-password-reveal');
        var input = document.getElementById('deployguard-admin-account-password');
        if (!btn || !input) { return; }
        btn.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.textContent = btn.getAttribute(show ? 'data-hide' : 'data-show');
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        });
    })();

    /**
     * null when the "create or reset an admin account" checkbox isn't
     * ticked (the common case — this whole feature is opt-in per restore).
     * Client-side checks here are a courtesy (immediate feedback before a
     * round trip) only — ImportManager::createOrResetAdminAfterFullRestore()
     * owns the real, authoritative validation and turns a failure into a
     * warning rather than silently dropping the step, so this deliberately
     * does NOT try to replicate that server-side logic exactly.
     */
    function gatherFullRestoreAdminAccount() {
        var cb = document.getElementById('deployguard-admin-account-cb');
        if (!cb || !cb.checked) { return null; }
        return {
            username: (document.getElementById('deployguard-admin-account-username') || {}).value || '',
            email:    (document.getElementById('deployguard-admin-account-email') || {}).value || '',
            password: (document.getElementById('deployguard-admin-account-password') || {}).value || ''
        };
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
        var html  = '';
        if (lines.length) {
            html += '<p class="deployguard-notice deployguard-notice-info">'
                + S.alreadyWrittenToDiskNote(lines.join(', ')) + '</p>';
        }
        // Settings are written during their own tick too (audit P5-H1) —
        // unlike files, Cancel puts them back.
        var settingsCount = (m && m.options_keys) ? m.options_keys.length : 0;
        if (settingsCount) {
            html += '<p class="deployguard-notice deployguard-notice-info">'
                + S.settingsAlreadyAppliedNote(settingsCount) + '</p>';
        }
        target.innerHTML = html;
    }

    function renderImportSummary(m, preview) {
        var lines = [];

        (preview || []).forEach(function (row) {
            var label = row.post_type === 'nav_menu' ? S.navMenusLabel : row.post_type;
            lines.push(escHtml(label) + ': ' + row.incoming + S.liveBeforeCount(row.live_current));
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

    // Shown on the done screen when Divi is active on this destination and
    // the completed import plausibly touched posts/options — never for a
    // file-only Plugin/Theme/Core/Media Backup restore, which touches
    // neither. See DiviCacheAjax's own docblock (src/Admin/Ajax/
    // DiviCacheAjax.php) for why detecting "did THIS import actually
    // include Divi content" precisely isn't feasible today (Divi's own
    // et_ post types are never recorded in the manifest's post_types list);
    // a modest overshow is the right trade-off for an always-safe, purely
    // optional action.
    //
    // Also never shown for a Full Restore specifically — reported live: a
    // Full Backup restore swaps wp_users/wp_usermeta wholesale, which can
    // invalidate the CURRENT session (a changed password hash destroys all
    // of that user's session tokens; even without that, the destination
    // admin's own account row is now literally the source's data). The
    // done screen is still showing in the same browser tab, still holding
    // the nonce/capability check that was valid when the PAGE loaded, but
    // any FURTHER AJAX call — including this button's own
    // deployguard_clear_divi_cache — can fail with an invalid security
    // token/insufficient permissions once that session is gone. Selective
    // Deploy never touches wp_users/wp_usermeta at all (confirmed
    // elsewhere in this codebase — SQL_FILES has no users/usermeta entry),
    // so it carries none of this risk and keeps showing the button — this
    // was in fact the original, more common use case the feature was
    // built for ("after importing divi posts", i.e. a selective content
    // push, not a disaster-recovery full restore).
    //
    // Called from every place that reveals #deployguard-done-wrap — the
    // generic poll() 'done' branch, and the two explicit Confirm-swap
    // button handlers below, which reach their own done screen without
    // ever going through poll()'s branch.
    function maybeShowDiviCacheNote() {
        if (typeof deployguard === 'undefined' || !deployguard.divi_active) { return; }
        if (isPluginBackup || isThemeBackup || isCoreBackup || isMediaBackup || isFullBackup) { return; }
        var wrap = document.getElementById('deployguard-divi-cache-wrap');
        if (wrap) { wrap.style.display = ''; }
    }

    (function bindDiviCacheButton() {
        var btn = document.getElementById('deployguard-divi-cache-btn');
        if (!btn) { return; }
        var statusEl = document.getElementById('deployguard-divi-cache-status');
        btn.addEventListener('click', function () {
            btn.disabled = true;
            if (statusEl) { statusEl.textContent = S.diviCacheClearing; }
            ajax('deployguard_clear_divi_cache', {}, function () {
                btn.disabled = false;
                if (statusEl) { statusEl.textContent = S.diviCacheCleared; }
            }, function (err) {
                btn.disabled = false;
                if (statusEl) { statusEl.textContent = S.diviCacheClearFailed(err); }
            });
        });
    })();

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
            maybeShowDiviCacheNote();
            updateProgress(100, S.deployedLabel);
            if (data && data.regen_thumbs) {
                regenScoped = !!(data && data.regen_thumbs_scoped); regenScopedCount = (data && data.regen_thumbs_count) || 0;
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
    // Same reasoning as settings.js's own upsertAdminBarNode() — the
    // PHP-rendered admin-bar node only appears on a fresh page load, and
    // this poll loop never triggers one, so the node has to be created/kept
    // in sync here directly. Mirrors ThumbnailRegenAjax::formatBarLabel()'s
    // exact phrasing — see that method's own docblock for why the wording
    // must stay in sync across every place that renders it.
    function upsertAdminBarNode(label) {
        var li = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
        if (li) {
            var labelEl = li.querySelector('.ab-label');
            if (labelEl) { labelEl.textContent = label; }
            return;
        }
        // top-secondary (the right-hand "Howdy" group), not root-default —
        // matches ThumbnailRegenAjax::maybeAddAdminBarNode()'s own explicit
        // 'parent' and settings.js's own identical fix, so this node lands
        // in the same spot regardless of which of the three places created
        // it (confirmed live: it used to visibly jump position on refresh).
        var parent = document.getElementById('wp-admin-bar-top-secondary');
        if (!parent || typeof deployguard === 'undefined' || !deployguard.admin_url) { return; }

        li = document.createElement('li');
        li.id = 'wp-admin-bar-deployguard-thumbnail-regen';
        var a = document.createElement('a');
        a.className = 'ab-item';
        a.href = deployguard.admin_url + 'admin.php?page=deployguard-settings&tab=cleanup';
        var icon = document.createElement('span');
        icon.className = 'ab-icon dashicons dashicons-format-image';
        icon.style.top = '2px';
        var labelSpan = document.createElement('span');
        labelSpan.className = 'ab-label';
        labelSpan.textContent = label;
        a.appendChild(icon);
        a.appendChild(labelSpan);
        li.appendChild(a);
        parent.appendChild(li);
    }

    /**
     * Reported live: "add some notification that the media regeneration
     * has completed - a clearable message in the admin bar would be best
     * if possible - right now, it just vanishes with no way to see the
     * result." The node used to simply be removed outright the moment a
     * run finished — this instead turns it into a completed summary with a
     * dismiss "×", mirroring exactly what ThumbnailRegenAjax::
     * maybeAddAdminBarNode()'s own 'completed_unseen' branch would render
     * on a fresh page load (see that method's own docblock — the wording
     * must stay in sync between PHP and every place this is duplicated in
     * JS, same convention as upsertAdminBarNode()/formatBarLabel() above).
     * The "×" itself is wired up by assets/js/regen-dismiss.js via event
     * delegation, not here — this function only has to build the right
     * markup, not know anything about how dismissal works.
     */
    function showCompletedAdminBarNode(label) {
        var li = document.getElementById('wp-admin-bar-deployguard-thumbnail-regen');
        if (!li) {
            var parent = document.getElementById('wp-admin-bar-top-secondary');
            if (!parent || typeof deployguard === 'undefined' || !deployguard.admin_url) { return; }
            li = document.createElement('li');
            li.id = 'wp-admin-bar-deployguard-thumbnail-regen';
            var newA = document.createElement('a');
            newA.className = 'ab-item';
            newA.href = deployguard.admin_url + 'admin.php?page=deployguard-settings&tab=cleanup';
            li.appendChild(newA);
            parent.appendChild(li);
        }
        var a = li.querySelector('a');
        if (!a) { return; }
        a.innerHTML = '';
        var icon = document.createElement('span');
        icon.className = 'ab-icon dashicons dashicons-yes-alt';
        icon.style.top = '2px';
        var labelSpan = document.createElement('span');
        labelSpan.className = 'ab-label';
        labelSpan.textContent = label;
        var dismiss = document.createElement('span');
        dismiss.className = 'deployguard-regen-dismiss';
        // A literal "×" TEXT character, not a dashicons glyph — reported
        // live as an empty box (the classic missing-glyph symptom when an
        // icon-font class doesn't resolve to a real codepoint in whatever
        // cascade context this node happens to render in). A literal
        // character has no font-loading/glyph-mapping dependency at all.
        // Styled inline, not via admin.css — that stylesheet is only
        // enqueued on DeployGuard's own screens, but this node can appear
        // on any wp-admin page (see ThumbnailRegenAjax::
        // maybeAddAdminBarNode()'s own matching comment).
        dismiss.textContent = '×';
        dismiss.style.cssText = 'display:inline-block;margin-left:8px;font-size:16px;line-height:32px;vertical-align:top;opacity:.65;cursor:pointer';
        dismiss.setAttribute('role', 'button');
        dismiss.setAttribute('tabindex', '0');
        dismiss.setAttribute('aria-label', 'Dismiss');
        a.appendChild(icon);
        a.appendChild(labelSpan);
        a.appendChild(dismiss);
    }

    function pollThumbnailRegen(lastId, totalChecked, totalRegenerated, totalErrors, totalSkipped, totalUnrepairable, totalEditorIncapable) {
        totalChecked = totalChecked || 0;
        totalRegenerated = totalRegenerated || 0;
        totalErrors = totalErrors || 0;
        totalSkipped = totalSkipped || 0;
        totalUnrepairable = totalUnrepairable || 0;
        totalEditorIncapable = totalEditorIncapable || 0;

        var statusEl = document.getElementById('deployguard-thumb-regen-status');
        // First call (lastId === 0) — tell the admin this is happening at
        // all, immediately, rather than leaving them looking at a completed
        // "Import Complete!" screen with no indication anything is still
        // running underneath it. Appended to the scrolling log ONCE (unlike
        // the per-tick progress below, which replaces statusEl's text in
        // place — a large media library can take many ticks, and one log
        // line per tick would flood the log the same way this codebase
        // already avoids elsewhere for exactly this reason).
        if (lastId === 0) {
            updateProgress(100, regenScoped ? S.regenThumbsStartedScoped(regenScopedCount) : S.regenThumbsStarted);
            if (statusEl) {
                statusEl.textContent = S.regenThumbsProgress(0, 0);
                statusEl.style.display = '';
            }
            upsertAdminBarNode('Regenerating images… (starting)');
        }

        var payload = { last_id: lastId };
        if (lastId === 0 && regenScoped) { payload.scope = 1; }

        ajax('deployguard_regen_thumbs_tick', payload, function (data) {
            totalChecked += data.checked || 0;
            totalRegenerated += data.regenerated || 0;
            totalErrors += (data.errors && data.errors.length) || 0;
            totalSkipped += data.skipped || 0;
            totalUnrepairable += data.unrepairable || 0;
            totalEditorIncapable += data.editor_incapable || 0;
            // A previous/concurrent pass being interrupted or superseded
            // (see ThumbnailRegenAjax::ajax_tick()'s $note) — worth its own
            // log line rather than silently folding into the ongoing
            // progress text above it.
            if (data.note) { updateProgress(100, data.note); }
            if (data.done) {
                if (statusEl) {
                    if (totalRegenerated > 0 || totalErrors > 0 || totalSkipped > 0 || totalEditorIncapable > 0) {
                        // Headline on its own line; each additional detail
                        // (errors, retried-within-the-run, PDFs this server
                        // can't preview) gets its own line below it too —
                        // folding "N could not be regenerated" into the same
                        // sentence as the headline made it easy to miss.
                        statusEl.textContent = 'Regenerated image sizes for ' + totalRegenerated + ' attachment(s).';
                        if (totalErrors > 0) {
                            var errLine = totalErrors + ' could not be regenerated';
                            // Distinguish "permanently can't be fixed" from "may be worth
                            // retrying" — retrying only ever helps the latter, and telling
                            // an admin to retry a missing-original file forever is misleading.
                            var retryable = totalErrors - totalUnrepairable;
                            if (totalUnrepairable > 0) {
                                errLine += ', ' + totalUnrepairable + ' permanently — the original file is missing from uploads';
                                if (retryable > 0) { errLine += '; see Settings → Cleanup to retry the rest'; }
                            } else {
                                errLine += ' — see Settings → Cleanup to retry';
                            }
                            errLine += '.';
                            var errP = document.createElement('div');
                            errP.textContent = errLine;
                            statusEl.appendChild(errP);
                        }
                        // With the resume-cursor fix (ThumbnailRegenAjax::ajax_tick()),
                        // "done" is never reported while real detected work is still
                        // outstanding — a nonzero totalSkipped here just means one or
                        // more ticks needed a retry within THIS run, not that another
                        // run is required, so this is informational only.
                        if (totalSkipped > 0) {
                            var noteP = document.createElement('div');
                            noteP.textContent = S.regenThumbsSkippedNote(totalSkipped);
                            statusEl.appendChild(noteP);
                        }
                        // PDFs this server's own image-editor stack can't
                        // preview at all. Deliberately vague about the exact
                        // cause — confirmed live this can be more than one
                        // thing on the same server at different times (an
                        // ImageMagick policy.xml disabling PDF reading, or a
                        // missing Ghostscript delegate once the policy is
                        // fixed) — naming one specific cause risks pointing
                        // an admin at something they've already fixed. Never
                        // counted as an error — nothing is wrong with the
                        // attachment.
                        if (totalEditorIncapable > 0) {
                            var editorP = document.createElement('div');
                            editorP.textContent = totalEditorIncapable + ' PDF(s) need a thumbnail but this server’s image-editor setup can’t generate one (commonly a security policy blocking PDF reading, or a missing PDF-rendering component such as Ghostscript).';
                            statusEl.appendChild(editorP);
                        }
                    } else {
                        statusEl.style.display = 'none';
                    }
                }
                // A fixed, short label — the full breakdown used to make
                // this admin-bar message too long; it now lives on the
                // Cleanup tab instead (see ThumbnailRegenAjax::
                // maybeAddAdminBarNode()'s own matching comment).
                showCompletedAdminBarNode('Regeneration Finished');
                return;
            }
            if (statusEl) { statusEl.textContent = S.regenThumbsProgress(totalChecked, totalRegenerated); }
            upsertAdminBarNode('Regenerating images… (' + data.total_checked + ' checked, ' + data.total_regenerated + ' fixed)');
            pollThumbnailRegen(data.last_id, totalChecked, totalRegenerated, totalErrors, totalSkipped, totalUnrepairable, totalEditorIncapable);
        }, function () {
            // Silent — this is a background self-heal; a network hiccup here
            // shouldn't surface as an error on an otherwise-successful restore.
            // The Settings page button covers finishing the job manually.
        });
    }

    // ---- Confirm full restore swap ----
    document.getElementById('deployguard-btn-confirm-restore').addEventListener('click', function () {
        stopRestoreKeepalive();
        if (!confirm(S.confirmFullRestore)) { return; }
        var btn = this;
        btn.disabled = true;
        var restoringNote = showRestoringIndicator(btn);
        var adminAccount = gatherFullRestoreAdminAccount();
        ajax('deployguard_import_swap', {
            job_id: jobId,
            plugins_to_disable: gatherFullRestorePluginsToDisable(),
            admin_account: adminAccount ? JSON.stringify(adminAccount) : ''
        }, function (data) {
            hideRestoringIndicator(restoringNote);
            pendingDecision = true;
            document.getElementById('deployguard-full-preview-wrap').style.display = 'none';
            document.getElementById('deployguard-done-wrap').style.display = '';
            // Reported live: Accept also fails here for the same reason the
            // Divi-cache button does (see maybeShowDiviCacheNote()'s own
            // comment) — a Full Restore swaps wp_users/wp_usermeta
            // wholesale, which can invalidate the CURRENT session, so any
            // further AJAX call from this same page view (Accept included)
            // can fail with an invalid security token. Rollback is hidden
            // too — not because it fails the same way (it would, for the
            // same reason), but because it's redundant at this stage
            // regardless: the decision note just below already points to
            // the Imports page, a fresh page load with its own valid
            // session/nonce, as the real way to Accept or Rollback a Full
            // Restore after this screen. The note itself and "Go to Imports
            // Page" stay visible — plain navigation, not an AJAX call, so
            // neither is affected by the same session risk.
            document.getElementById('deployguard-btn-accept').style.display   = 'none';
            document.getElementById('deployguard-btn-rollback').style.display = 'none';
            // The template's default text says "Accept to finalize now, or
            // Rollback…", which reads as if those buttons were here. On a Full
            // Restore they're hidden (above), so say where the choice is made.
            document.getElementById('deployguard-done-text').textContent = S.fullRestoreDoneText;
            maybeShowDiviCacheNote();
            updateProgress(100, S.restoreCompleteLabel);
            // Only real warning this path can produce today is a failed
            // admin-account create/reset (see ImportManager::swap()'s own
            // comment on why full_restore never reaches
            // checkMenuItemReferences()) — surfaced the same way the
            // selective path's post-import warnings already are.
            renderPostImportWarnings(data && data.warnings);
            if (data && data.regen_thumbs) {
                regenScoped = !!(data && data.regen_thumbs_scoped); regenScopedCount = (data && data.regen_thumbs_count) || 0;
                pollThumbnailRegen(0);
            }
        }, function (err) {
            // Re-enable so a failed swap (e.g. a slow restore that hit the
            // server's execution-time limit) doesn't leave this button
            // permanently stuck — the only way forward before this fix was
            // reloading the whole wizard from scratch.
            hideRestoringIndicator(restoringNote);
            btn.disabled = false;
            showError(err, buildErrorSuggestions(err));
        }, {
            // 330s — comfortably past TableSwapper's own ServerLimits::
            // raiseTimeLimit(300) (see its own docblock), so a genuinely
            // slow-but-working large-database swap isn't preempted by our
            // own client-side timeout before the server gets the chance to
            // finish (or before its own 300s limit, or an even shorter
            // reverse-proxy timeout, produces a real error we can surface
            // properly instead). Same reasoning as export-wizard.js's
            // doScan() 240000ms timeout for its own single-long-request call.
            timeoutMs: 330000
        });
    });

    // ---- Cancel import (pre-swap only). Staged tables are simply discarded,
    // but settings and files were already written during their own ticks: the
    // server puts the settings back (ImportManager::cancel()), files stay, and
    // the prompt says so. Shared by both
    // the selective and full-restore preview screens, since the action is
    // identical either way — unlike Confirm, which needs a different AJAX
    // payload per import type. ----
    document.querySelectorAll('.deployguard-btn-cancel-import').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var cm     = manifest || {};
            var isFull = cm.mode === 'full_backup';
            var hasSettings = !isFull && !!(cm.options_keys && cm.options_keys.length);
            var hasFiles    = isFull
                ? !(cm.full_backup && cm.full_backup.include_files === false)
                : fileSummaryLines(cm).length > 0;
            if (!confirm(S.confirmCancelImport(hasSettings, hasFiles))) { return; }
            btn.disabled = true;
            stopRestoreKeepalive();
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
        ajax('deployguard_import_rollback', {}, function (data) {
            pendingDecision = false;
            // TableSwapper::doRollbackSwap() sets this when one or more tables
            // had no backup to restore from (see its own docblock) — a real,
            // if rare, partial-rollback case that must not look identical to
            // a clean one.
            alert((data && data.warning) ? data.warning : S.rollbackCompleteAlert);
            location.reload();
        }, function (err) { showError(err); });
    });

    // escHtml is now shared — see the alias above.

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
