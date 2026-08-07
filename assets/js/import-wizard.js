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

    var packagePath     = null;
    var packageName     = '';   // filename only — set when restoring from packages page
    var manifest        = null;
    var isFullBackup    = false;
    var isPluginBackup  = false;
    var isThemeBackup   = false;
    var isCoreBackup    = false;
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
        e.returnValue = 'A restore is running or an import decision is pending. Leaving now may interrupt it or leave changes unresolved.';
    });

    function ajax(action, data, onSuccess, onError) {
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
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (resp.success) { onSuccess(resp.data); }
                else { onError((resp.data && resp.data.message) || 'Unknown error'); }
            })
            .catch(function (e) { onError(e.message || 'Network error'); });
    }

    function ajaxFile(action, file, onSuccess, onError) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        body.append('package_file', file);
        fetch(deployguard.ajax_url, { method: 'POST', body: body })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('Server returned HTTP ' + r.status + '. The file may exceed your server\'s upload size limit (check PHP upload_max_filesize / post_max_size).');
                }
                return r.json();
            })
            .then(function (resp) {
                if (resp.success) { onSuccess(resp.data); }
                else { onError((resp.data && resp.data.message) || 'Unknown error'); }
            })
            .catch(function (e) { onError(e.message || 'Network error'); });
    }

    function showError(msg) {
        document.getElementById('deployguard-error-message').textContent = msg;
        document.getElementById('deployguard-error-banner').style.display = '';
    }

    function showStep(n) {
        document.querySelectorAll('.deployguard-step').forEach(function (el) { el.style.display = 'none'; });
        var el = document.getElementById('deployguard-step-' + n);
        if (el) { el.style.display = ''; }
        document.getElementById('deployguard-error-banner').style.display = 'none';
    }

    // ---- Restore-from-package mode (arrived via ?restore= from packages page) ----
    if (restoreFilename) {
        packageName = restoreFilename;
        var note = document.getElementById('deployguard-restore-from-note');
        if (note) { note.textContent = 'Restoring from: ' + restoreFilename; note.style.display = ''; }
        showStep(2);
        analysePackage();
    }

    // ---- Step 1: Upload ----
    document.getElementById('deployguard-file-input').addEventListener('change', function () {
        document.getElementById('deployguard-btn-upload').disabled = !this.files.length;
    });

    document.getElementById('deployguard-btn-upload').addEventListener('click', function () {
        var file = document.getElementById('deployguard-file-input').files[0];
        if (!file) { showError('Please select a file.'); return; }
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
        html += '<tr><th>Source Site</th><td>' + escHtml(data.source_url) + '</td></tr>';
        html += '<tr><th>WP Version</th><td>' + escHtml(m.source.wp_version) + '</td></tr>';

        var modeLabel = isPluginBackup ? 'Plugin Backup'
                       : isThemeBackup  ? 'Theme Backup'
                       : isCoreBackup   ? 'Core Backup'
                       : isFullBackup   ? 'Full Backup'
                       : 'Selective Deploy';
        html += '<tr><th>Package Mode</th><td><strong>' + modeLabel + '</strong></td></tr>';

        if (isPluginBackup) {
            var pb      = m.plugin_backup || {};
            var plugins = pb.plugins || [];
            html += '<tr><th>Plugins</th><td>';
            if (plugins.length) {
                html += '<ul style="margin:0;padding-left:1.5em">';
                plugins.forEach(function (p) {
                    html += '<li>' + escHtml(p.name) + ' <code>' + escHtml(p.version) + '</code></li>';
                });
                html += '</ul>';
            } else {
                html += 'No plugins recorded.';
            }
            html += '</td></tr>';
        } else if (isThemeBackup) {
            var tb     = m.theme_backup || {};
            var themes = tb.themes || [];
            html += '<tr><th>Themes</th><td>';
            if (themes.length) {
                html += escHtml(themes.map(function (t) { return t.name || t.slug || t; }).join(', '));
            } else {
                html += 'No themes recorded.';
            }
            html += '</td></tr>';
        } else if (isCoreBackup) {
            var cbDirs = (m.core_backup && m.core_backup.dirs) || ['wp-admin', 'wp-includes'];
            html += '<tr><th>Directories</th><td>' + escHtml(cbDirs.join(', ')) + '</td></tr>';
        } else if (isFullBackup) {
            var tables = (m.full_backup && m.full_backup.tables) ? m.full_backup.tables : [];
            html += '<tr><th>Tables</th><td>' + tables.length + ' database tables</td></tr>';
            html += '<tr><th>Files</th><td>wp-content directory' + (m.full_backup.include_core ? ' + WordPress core' : '') + '</td></tr>';
        } else {
            var hasPostContent = !!((m.content.post_types || []).length);
            var hasMenus       = !!m.content.include_menus;
            var hasMedia       = !!m.content.include_media;
            var hasOptions     = !!(m.options_keys && m.options_keys.length);
            var hasPluginFiles = !!m.content.include_plugins;
            var hasThemeFiles  = !!m.content.include_themes;

            if (hasPostContent) {
                html += '<tr><th>Post Types</th><td>' + escHtml((m.content.post_types || []).join(', ')) + '</td></tr>';
                html += '<tr><th>Posts</th><td>' + (m.content.post_ids || []).length + '</td></tr>';
            }
            if (hasMenus) {
                html += '<tr><th>Menus</th><td>Yes</td></tr>';
            }
            if (hasMedia) {
                html += '<tr><th>Media Files</th><td>Yes</td></tr>';
            }
            if (hasOptions) {
                html += '<tr><th>Settings</th><td>' + m.options_keys.length + ' option(s)</td></tr>';
            }
            if (hasPluginFiles) {
                html += '<tr><th>Plugin Files</th><td>Yes</td></tr>';
            }
            if (hasThemeFiles) {
                var themeSlugs = m.content.theme_slugs || [];
                html += '<tr><th>Theme Files</th><td>' + (themeSlugs.length ? escHtml(themeSlugs.join(', ')) : 'Yes') + '</td></tr>';
            }
            if (!hasPostContent && !hasMenus && !hasMedia && !hasOptions && !hasPluginFiles && !hasThemeFiles) {
                html += '<tr><th>Content</th><td>No content selected.</td></tr>';
            }
        }
        html += '</tbody></table>';

        if (!isPluginBackup && !isThemeBackup && !isCoreBackup && data.url_mismatch) {
            html += '<div class="notice notice-warning"><p><strong>URL mismatch detected.</strong> Source: <code>' + escHtml(data.source_url) + '</code> → Destination: <code>' + escHtml(data.destination_url) + '</code>. URLs will be replaced automatically.</p></div>';
        }

        if (!isFullBackup && !isPluginBackup && !isThemeBackup && !isCoreBackup && data.conflicts && data.conflicts.length) {
            html += '<div class="notice notice-info"><p><strong>Potential conflicts:</strong></p><ul>';
            data.conflicts.forEach(function (c) { html += '<li>' + escHtml(c.description) + '</li>'; });
            html += '</ul></div>';
        }

        if (isFullBackup) {
            html += '<div class="notice notice-error"><p><strong>Full backup detected.</strong> Restoring this package will replace ALL site content including users and orders.</p></div>';
            html += renderCompatibility(data.compatibility || []);
        }

        if (isPluginBackup) {
            html += '<div class="notice notice-info"><p><strong>Plugin backup detected.</strong> Only the backed-up plugin directories will be overwritten. No database changes will be made.</p></div>';
            // Populate the plugin restore list for step 3-plugin
            renderPluginRestoreList(m.plugin_backup || {}, data.current_versions || {});
        }

        if (isThemeBackup) {
            html += '<div class="notice notice-info"><p><strong>Theme backup detected.</strong> Only the backed-up theme directories will be overwritten. No database changes will be made.</p></div>';
            renderThemeRestoreInfo(m.theme_backup || {}, data.current_versions || {});
        }

        if (isCoreBackup) {
            html += '<div class="notice notice-info"><p><strong>Core backup detected.</strong> Only wp-admin and wp-includes will be overwritten. No database changes will be made.</p></div>';
            renderCoreRestoreInfo(m.core_backup || {});
        }

        document.getElementById('deployguard-analysis-results').innerHTML = html;

        var hasRoles  = false;
        var rolesWrap = document.getElementById('deployguard-roles-warning-wrap');

        if (!isFullBackup && !isPluginBackup && !isThemeBackup && !isCoreBackup) {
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
                banner.innerHTML = '<p><strong>Restore blocked.</strong> Fix the errors listed in the compatibility table before proceeding.</p>';
                document.getElementById('deployguard-analysis-results').appendChild(banner);
            }
        }

        sourceUrl = data.source_url;

        // Show/hide the correct action button and options form for this package mode
        var isFileOnlyRestore = isFullBackup || isPluginBackup || isThemeBackup || isCoreBackup;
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
        var html = '<h3 style="margin-top:16px">Restore Compatibility</h3>';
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
            el.innerHTML = '<p>No plugin information found in this package.</p>';
            return;
        }
        var html = '<table class="widefat"><thead><tr>'
            + '<th style="width:2em"><input type="checkbox" id="deployguard-plugin-cb-all" checked /></th>'
            + '<th>Plugin</th><th style="width:14em">Installed &rarr; Import</th>'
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
        var html = '<p style="margin:0 0 6px"><label><input type="checkbox" id="' + allCbId + '" checked /> <strong>Select all</strong></label></p>'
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
            el.innerHTML = '<p>No theme information found in this package.</p>';
            return;
        }
        var html = '<p>The following themes will be restored:</p>'
            + '<table class="widefat"><thead><tr><th>Theme</th><th style="width:14em">Installed &rarr; Import</th></tr></thead><tbody>';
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
            '<p>The following directories will be restored: <code>' + escHtml(dirs.join('</code>, <code>')) + '</code></p>';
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
        } else if (isFullBackup) {
            showStep('3-full');
        }
    });

    document.getElementById('deployguard-btn-back-2-full').addEventListener('click', function () { showStep(2); });
    document.getElementById('deployguard-btn-back-2-plugin').addEventListener('click', function () { skippedStep2 ? goToStep1() : showStep(2); });
    document.getElementById('deployguard-btn-back-2-theme').addEventListener('click', function () { skippedStep2 ? goToStep1() : showStep(2); });
    document.getElementById('deployguard-btn-back-2-core').addEventListener('click', function () { showStep(2); });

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
            var isBackupRestore = isPluginBackup || isThemeBackup || isCoreBackup;

            // For backup restores: only move the bar, no intermediate log lines.
            // For everything else: log every message as before, with the server-side
            // elapsed time appended so a slow step is visible without server access.
            var tickLabel = data.message || '';
            if (tickLabel && typeof data.elapsed_ms === 'number') {
                tickLabel += ' (' + data.elapsed_ms + 'ms)';
            }
            updateProgress(data.progress || 0, isBackupRestore ? '' : tickLabel);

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
                    document.getElementById('deployguard-preview-wrap').style.display = '';
                }
            } else if (data.done) {
                stopPolling();
                if (isPluginBackup) {
                    var plugins = (manifest.plugin_backup && manifest.plugin_backup.plugins) || [];
                    plugins.forEach(function (p) {
                        updateProgress(100, 'Restored: ' + (p.name || p.slug));
                    });
                    updateProgress(100, plugins.length ? '' : 'Plugin files restored.');
                    document.getElementById('deployguard-done-title').textContent = 'Plugin Files Restored!';
                    document.getElementById('deployguard-done-text').textContent  = 'Plugin files have been restored. No database changes were made — rollback is not applicable.';
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
                } else if (isThemeBackup) {
                    var themes = (manifest.theme_backup && manifest.theme_backup.themes) || [];
                    themes.forEach(function (slug) {
                        updateProgress(100, 'Restored theme: ' + slug);
                    });
                    document.getElementById('deployguard-done-title').textContent = 'Theme Files Restored!';
                    document.getElementById('deployguard-done-text').textContent  = 'Theme files have been restored. No database changes were made.';
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
                } else if (isCoreBackup) {
                    var dirs = (manifest.core_backup && manifest.core_backup.dirs) || [];
                    dirs.forEach(function (d) {
                        updateProgress(100, 'Restored: ' + d);
                    });
                    document.getElementById('deployguard-done-title').textContent = 'WordPress Core Restored!';
                    document.getElementById('deployguard-done-text').textContent  = 'Core files have been restored. No database changes were made.';
                    document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                    document.getElementById('deployguard-link-import-history').style.display = 'none';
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
                    document.getElementById('deployguard-done-title').textContent = 'Import Complete!';
                    if (data.options_changed) {
                        document.getElementById('deployguard-done-text').textContent = 'Settings were applied directly to the database — there was no other content to preview first. Rollback can still undo just this settings change.';
                        document.getElementById('deployguard-btn-rollback').style.display = '';
                    } else {
                        document.getElementById('deployguard-done-text').textContent  = 'No content required a database change, so nothing needed review — rollback is not applicable.';
                        document.getElementById('deployguard-btn-rollback').style.display = 'none';
                    }
                    document.getElementById('deployguard-btn-accept').style.display   = 'none';
                    document.getElementById('deployguard-done-decision-note').style.display = 'none';
                } else {
                    renderImportSummary(manifest, lastPreview);
                    updateProgress(100, 'Complete');
                }
                document.getElementById('deployguard-done-wrap').style.display = '';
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
            showError(err);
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
            var label = row.post_type === 'nav_menu' ? 'Navigation Menus' : row.post_type;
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

        var html = '<div class="notice notice-warning inline"><p><strong>Some imported pages share an ID with different existing pages</strong> — '
            + 'this usually means a page was copied and reworked into new content. Choose how to handle each one:</p></div>';
        html += '<table class="widefat" style="margin-bottom:12px"><thead><tr>'
            + '<th>Incoming</th><th>Currently on this site</th><th>Choice</th></tr></thead><tbody>';
        matches.forEach(function (m) {
            var name = 'deployguard-ambig-' + m.source_id;
            html += '<tr>'
                + '<td><strong>' + escHtml(m.source_title || '(untitled)') + '</strong></td>'
                + '<td>' + escHtml(m.live_title || '(untitled)') + ' <span class="description">(ID ' + m.source_id
                + ', slug: ' + escHtml(m.live_slug || '') + ')</span></td>'
                + '<td>'
                + '<label><input type="radio" name="' + name + '" value="new" checked> Create as new page</label><br>'
                + '<label><input type="radio" name="' + name + '" value="merge" class="deployguard-ambig-choice" data-source-id="' + m.source_id + '"> '
                + 'Update "' + escHtml(m.live_title || '(untitled)') + '" in place</label>'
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

    function renderFullRestorePreview(data) {
        var html = '<p>Staged: <strong>' + (data.table_count || 0) + ' tables</strong> ready to replace live data.</p>';
        document.getElementById('deployguard-full-preview-info').innerHTML = html;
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
        if (c.include_media)  { lines.push('Media files'); }
        if (c.include_plugins && (c.plugin_slugs || []).length) {
            lines.push('Plugin files: ' + escHtml(c.plugin_slugs.join(', ')));
        }
        if (c.include_themes && (c.theme_slugs || []).length) {
            lines.push('Theme files: ' + escHtml(c.theme_slugs.join(', ')));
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
            + '<strong>Already written to disk this import:</strong> ' + lines.join(', ')
            + ' — these are not affected by Confirm &amp; Apply below.</p>';
        target.innerHTML = html;
    }

    function renderImportSummary(m, preview) {
        var lines = [];

        (preview || []).forEach(function (row) {
            var label = row.post_type === 'nav_menu' ? 'Navigation Menus' : row.post_type;
            lines.push(escHtml(label) + ': ' + row.incoming);
        });
        lines = lines.concat(fileSummaryLines(m));
        if (m && m.options_keys && m.options_keys.length) {
            lines.push('Settings: ' + m.options_keys.length + ' option(s)');
        }

        var target = document.getElementById('deployguard-done-summary');
        if (!target) { return; }
        if (!lines.length) { target.innerHTML = ''; return; }

        var html = '<p><strong>Imported:</strong></p><ul style="margin:0 0 12px 1.2em">';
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
        ajax('deployguard_import_swap', { job_id: jobId, merge_source_ids: gatherMergeSourceIds() }, function (data) {
            console.log('[DEPLOYGUARD] swap diagnostic:', data.diagnostic);
            pendingDecision = true;
            document.getElementById('deployguard-preview-wrap').style.display = 'none';
            renderImportSummary(manifest, lastPreview);
            renderPostImportWarnings(data.warnings);
            document.getElementById('deployguard-done-wrap').style.display = '';
            updateProgress(100, 'Deployed!');
        }, function (err) { showError(err); });
    });

    // ---- Confirm full restore swap ----
    document.getElementById('deployguard-btn-confirm-restore').addEventListener('click', function () {
        if (!confirm('Are you absolutely sure? This will replace ALL database tables and files on the live site.')) { return; }
        this.disabled = true;
        ajax('deployguard_import_swap', { job_id: jobId }, function () {
            pendingDecision = true;
            document.getElementById('deployguard-full-preview-wrap').style.display = 'none';
            document.getElementById('deployguard-done-wrap').style.display = '';
            updateProgress(100, 'Restore complete!');
        }, function (err) { showError(err); });
    });

    // ---- Accept ----
    document.getElementById('deployguard-btn-accept').addEventListener('click', function () {
        if (!confirm('Accept this import? This finalizes it and removes the rollback backup.')) { return; }
        this.disabled = true;
        ajax('deployguard_import_accept', {}, function () {
            pendingDecision = false;
            alert('Import accepted. The rollback backup has been removed.');
            location.reload();
        }, function (err) { showError(err); });
    });

    // ---- Rollback ----
    document.getElementById('deployguard-btn-rollback').addEventListener('click', function () {
        if (!confirm('Are you sure you want to rollback? This reverts the database changes from this import. Files already written to disk (media, plugin, or theme files, if any) are not affected and will remain as imported.')) { return; }
        this.disabled = true;
        ajax('deployguard_import_rollback', {}, function () {
            pendingDecision = false;
            alert('Rollback complete. The database changes from this import have been reverted. Files already written to disk, if any, are not affected.');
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
            return 'not installed &rarr; ' + escHtml(importVersion);
        }
        if (current === importVersion) {
            return escHtml(importVersion);
        }
        return escHtml(current) + ' &rarr; ' + escHtml(importVersion);
    }
})();
