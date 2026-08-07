/*
 * DeployGuard — Export Wizard client logic.
 * Drives the multi-step wizard (WIZARD_STEPS: Content → Navigation → Media
 * → Files → Settings → Review) against ExportAjax: scan → init → the tick
 * poll loop (poll()) that repeatedly calls ajax_tick until the package is
 * built, then offers the download link.
 *
 * groupShort (~line 343) maps each ticked option group to a short filename
 * fragment used when auto-naming the package (before the user manually
 * edits it — see nameManuallySet) — must stay in sync with the group slugs
 * OptionsWhitelist::getGroups() defines, since this list is hand-maintained
 * here rather than fetched from the server.
 */
(function () {
    'use strict';

    var jobId            = null;
    var pollInterval     = null;
    var jobActive        = false;
    var wizardMode       = false;
    var wizardStep       = 0;   // 0-indexed into WIZARD_STEPS
    var nameManuallySet  = false;
    // "Did the user forget to pick anything" validation only makes sense when
    // a real individual-selection picker exists (Pro) — on wporg the picker
    // markup itself is gone (see the theme-picker's DG_UPSELL block in
    // wizard.php), so gatherThemeSlugs()/gatherThemeBackupSlugs() always
    // return empty there even though the server force-substitutes "all
    // themes" regardless of what's submitted when not Pro (ExportAjax.php).
    // Free/wporg must skip these checks or a legitimate "back up everything"
    // request would be blocked client-side before it's ever sent.
    var deployguardIsPro = !!(window.deployguard && deployguard.is_pro);

    var WIZARD_STEPS = [
        { id: '1',      label: 'Content' },
        { id: '2',      label: 'Navigation' },
        { id: '3',      label: 'Media' },
        { id: '4',      label: 'Files' },
        { id: 'review', label: 'Review' },
    ];

    window.addEventListener('beforeunload', function (e) {
        if (!jobActive) { return; }
        e.preventDefault();
        e.returnValue = 'A backup is still running. Leaving now will interrupt it.';
    });

    // ---- AJAX ----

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

    // ---- Error banner ----

    function showError(msg) {
        document.getElementById('deployguard-error-message').textContent = msg;
        document.getElementById('deployguard-error-banner').style.display = '';
    }

    function hideError() {
        document.getElementById('deployguard-error-banner').style.display = 'none';
    }

    // ---- Mode helpers ----

    function getMode() {
        var el = document.querySelector('input[name="deployguard_mode"]:checked');
        return el ? el.value : 'selective';
    }

    function isFullBackup()   { return getMode() === 'full_backup'; }
    function isPluginBackup() { return getMode() === 'plugin_backup'; }
    function isThemeBackup()  { return getMode() === 'theme_backup'; }

    // ---- Panel layout (config → results → progress) ----

    function showResults() {
        document.querySelector('.deployguard-config-panel').style.display = 'none';
        document.getElementById('deployguard-results-panel').style.display = '';
        document.getElementById('deployguard-progress-panel').style.display = 'none';
        document.getElementById('deployguard-error-banner').style.display = 'none';
    }

    function showProgress() {
        document.querySelector('.deployguard-config-panel').style.display = 'none';
        document.getElementById('deployguard-results-panel').style.display = 'none';
        document.getElementById('deployguard-progress-panel').style.display = '';
    }

    function showConfig() {
        document.querySelector('.deployguard-config-panel').style.display = '';
        document.getElementById('deployguard-results-panel').style.display = 'none';
        document.getElementById('deployguard-progress-panel').style.display = 'none';
        setScanButtonsDisabled(false);
    }

    // ── Wizard mode ──────────────────────────────────────────────────

    function enterWizardMode() {
        wizardMode = true;
        document.getElementById('deployguard-app').classList.add('deployguard-wizard');
        document.getElementById('deployguard-btn-toggle-wizard').textContent = 'Single-page view';
        goToWizardStep(0);
    }

    function exitWizardMode() {
        wizardMode = false;
        document.getElementById('deployguard-app').classList.remove('deployguard-wizard');
        document.getElementById('deployguard-btn-toggle-wizard').textContent = 'Step-by-step wizard';
        // Show all step sections again for single-page view
        document.querySelectorAll('.deployguard-step-section').forEach(function (s) {
            s.classList.remove('deployguard-active');
        });
    }

    function goToWizardStep(idx) {
        wizardStep = Math.max(0, Math.min(idx, WIZARD_STEPS.length - 1));
        var step = WIZARD_STEPS[wizardStep];

        // Show only the active step section
        document.querySelectorAll('.deployguard-step-section').forEach(function (s) {
            s.classList.remove('deployguard-active');
        });
        var active = document.querySelector('.deployguard-step-section[data-step="' + step.id + '"]');
        if (active) { active.classList.add('deployguard-active'); }

        // Prev / Next / Scan button visibility
        var isFirst  = wizardStep === 0;
        var isReview = step.id === 'review';
        document.getElementById('deployguard-wizard-prev').style.display = isFirst  ? 'none' : '';
        document.getElementById('deployguard-wizard-next').style.display = isReview ? 'none' : '';
        document.getElementById('deployguard-wizard-scan').style.display = isReview ? ''     : 'none';

        // Render progress dots
        renderWizardDots();

        // Render summary when entering review step
        if (isReview) { renderWizardSummary(); }
    }

    function renderWizardDots() {
        var dotsEl = document.getElementById('deployguard-step-dots');
        var html = '';
        WIZARD_STEPS.forEach(function (step, i) {
            var cls = 'deployguard-dot';
            if (i < wizardStep)      { cls += ' deployguard-dot-done'; }
            else if (i === wizardStep) { cls += ' deployguard-dot-active'; }
            html += '<button type="button" class="' + cls + '" data-idx="' + i + '" title="' + escHtml(step.label) + '"></button>';
        });
        dotsEl.innerHTML = html;
        dotsEl.querySelectorAll('.deployguard-dot').forEach(function (dot) {
            dot.addEventListener('click', function () {
                goToWizardStep(parseInt(this.getAttribute('data-idx'), 10));
            });
        });
    }

    /**
     * "What will be exported" recap of the current Selective config-page
     * selections — built from live DOM state so it can never disagree with
     * gatherJob(). Shared by the wizard's Review step (renderWizardSummary())
     * and the results page (renderScanResults()), which prepends it there
     * instead of the (redundant, since the checkboxes are already visible)
     * config page.
     */
    function renderSelectiveSummary() {
        function row(label, value) {
            return '<tr>'
                + '<td style="width:130px;padding:7px 12px 7px 0;color:#787c82;vertical-align:top;white-space:nowrap">' + escHtml(label) + '</td>'
                + '<td style="padding:7px 0">' + value + '</td>'
                + '</tr>';
        }
        function yes(text) { return '<span style="color:#1d2327">&#10003; ' + escHtml(text) + '</span>'; }
        function no()      { return '<span style="color:#a7aaad"><em>Not included</em></span>'; }
        function none()    { return '<span style="color:#d63638"><em>None selected</em></span>'; }

        var html = '<table style="width:100%;border-collapse:collapse;border-top:1px solid #e8e8e8">';

        // Content
        var typeEls = Array.from(document.querySelectorAll('.deployguard-post-type:checked'));
        if (typeEls.length) {
            var typeNames = typeEls.map(function (el) {
                var lbl  = el.closest('label');
                var name = lbl ? lbl.textContent.trim() : el.value;
                // Pages narrowed via the Pro page picker: show which ones, same
                // approach the Theme Files summary uses (DOM presence, not the
                // is_pro flag, since Free also has the picker — pre-checked and
                // disabled — and wporg has none at all, see wizard.php's DG_UPSELL).
                if (el.value === 'page') {
                    var pagePicker = document.getElementById('deployguard-page-picker');
                    if (pagePicker) {
                        // De-duplicated by value — a page can appear as two separate DOM
                        // elements (once in the Recent tab, once in All Pages), which would
                        // otherwise double-count both the total and the selected names.
                        var seenAllPages = {};
                        var totalPageCount = 0;
                        document.querySelectorAll('.deployguard-page-id').forEach(function (p) {
                            if (!seenAllPages[p.value]) { seenAllPages[p.value] = true; totalPageCount++; }
                        });
                        var seenCheckedPages = {};
                        var pageNames = [];
                        document.querySelectorAll('.deployguard-page-id:checked').forEach(function (p) {
                            if (seenCheckedPages[p.value]) { return; }
                            seenCheckedPages[p.value] = true;
                            var tr     = p.closest('tr');
                            var strong = tr ? tr.querySelector('.deployguard-page-title') : null;
                            pageNames.push(strong ? strong.textContent.trim() : p.value);
                        });
                        if (pageNames.length && pageNames.length < totalPageCount) {
                            name = 'Pages (' + pageNames.join(', ') + ')';
                        }
                    }
                }
                return name;
            });
            html += row('Content', yes(typeNames.join(', ')));
        } else {
            html += row('Content', none());
        }

        // Navigation
        html += row('Navigation', document.getElementById('deployguard-include-menus').checked ? yes('Navigation menus') : no());

        // Media
        var mediaChecked = document.getElementById('deployguard-include-media').checked;
        if (mediaChecked) {
            var mediaMode = (document.querySelector('input[name="deployguard_media_mode"]:checked') || {}).value || 'all';
            html += row('Media', yes(mediaMode === 'all' ? 'All uploads' : 'Files for selected posts only'));
        } else {
            html += row('Media', no());
        }

        // Files
        var themesChecked  = document.getElementById('deployguard-include-themes').checked;
        var pluginsChecked = document.getElementById('deployguard-include-plugins').checked;
        var filesArr = [];
        if (themesChecked) {
            // wporg has no #deployguard-theme-picker at all (see its DG_UPSELL
            // block), so .deployguard-theme-slug never matches anything there —
            // that's "all themes will be included" (the server force-selects
            // all when not Pro), not "none selected". Free still has the picker
            // (all pre-checked) and Pro has a real one, so both keep listing
            // actual names via DOM presence, not the is_pro flag, which is
            // false for both Free and wporg and can't tell them apart here.
            if (document.getElementById('deployguard-theme-picker')) {
                var themeEls = Array.from(document.querySelectorAll('.deployguard-theme-slug:checked'));
                var themeNames = themeEls.map(function (el) {
                    var tr = el.closest('tr');
                    var strong = tr ? tr.querySelector('strong') : null;
                    return strong ? strong.textContent.trim() : el.value;
                });
                filesArr.push(themeNames.length ? 'Theme files (' + themeNames.join(', ') + ')' : 'Theme files (none selected)');
            } else {
                filesArr.push('Theme files (all themes)');
            }
        }
        if (pluginsChecked) { filesArr.push('Plugin files'); }
        html += row('Files', filesArr.length ? yes(filesArr.join(', ')) : no());

        // Settings
        var optEls = Array.from(document.querySelectorAll('.deployguard-option-group:checked'));
        if (optEls.length) {
            var groupNames = optEls.map(function (el) {
                var container = el.closest('tr') || el.closest('label');
                var strong = container ? container.querySelector('strong') : null;
                return strong ? strong.textContent.trim() : el.value;
            });
            html += row('Settings', yes(groupNames.join(', ')));
        } else {
            html += row('Settings', no());
        }

        // Excluded Extensions — reused from gatherExcludeExtensions() (also used at
        // submission time) so this can never disagree with what's actually sent.
        var excludedExts = gatherExcludeExtensions();
        html += row('Excluded Extensions', excludedExts.length
            ? yes(excludedExts.map(function (e) { return '.' + e; }).join(', '))
            : '<span style="color:#a7aaad"><em>None</em></span>');

        html += '</table>';

        return html;
    }

    function selectiveHasAnySelection() {
        return document.querySelectorAll('.deployguard-post-type:checked').length > 0
            || document.getElementById('deployguard-include-menus').checked
            || document.getElementById('deployguard-include-media').checked
            || document.querySelectorAll('.deployguard-option-group:checked').length > 0
            || document.getElementById('deployguard-include-themes').checked
            || document.getElementById('deployguard-include-plugins').checked;
    }

    function renderWizardSummary() {
        var html = renderSelectiveSummary();
        if (!selectiveHasAnySelection()) {
            html += '<div class="notice notice-warning inline" style="margin-top:12px">'
                  + '<p>Please go back and select at least one item to export.</p></div>';
        }
        document.getElementById('deployguard-wizard-summary').innerHTML = html;
    }

    // Wizard toggle button
    document.getElementById('deployguard-btn-toggle-wizard').addEventListener('click', function () {
        if (wizardMode) { exitWizardMode(); } else { enterWizardMode(); }
    });

    // Wizard Prev / Next
    document.getElementById('deployguard-wizard-prev').addEventListener('click', function () {
        goToWizardStep(wizardStep - 1);
    });
    document.getElementById('deployguard-wizard-next').addEventListener('click', function () {
        goToWizardStep(wizardStep + 1);
    });

    // Wizard Scan — delegates to the real scan button
    document.getElementById('deployguard-wizard-scan').addEventListener('click', function () {
        document.getElementById('deployguard-btn-scan').click();
    });

    // ── Back button (results → config) ───────────────────────────────

    document.getElementById('deployguard-btn-back-results').addEventListener('click', function () {
        showConfig();
        // In wizard mode, return to the review step
        if (wizardMode) { goToWizardStep(WIZARD_STEPS.length - 1); }
    });

    // ── Media mode show/hide ─────────────────────────────────────────

    document.getElementById('deployguard-include-media').addEventListener('change', function () {
        document.getElementById('deployguard-media-mode-wrap').style.display = this.checked ? '' : 'none';
        autoUpdatePackageName();
    });

    // ── Theme picker show/hide ────────────────────────────────────────

    document.getElementById('deployguard-include-themes').addEventListener('change', function () {
        // Null-checked: #deployguard-theme-picker doesn't exist at all in the
        // wporg build (its whole DG_UPSELL block is stripped), so this must
        // stay a no-op there rather than throw on a missing element.
        var picker = document.getElementById('deployguard-theme-picker');
        if (picker) { picker.style.display = this.checked ? '' : 'none'; }
    });

    // ── Page picker show/hide ─────────────────────────────────────────

    var deployguardPageTypeCheckbox = document.querySelector('.deployguard-post-type[value="page"]');
    if (deployguardPageTypeCheckbox) {
        deployguardPageTypeCheckbox.addEventListener('change', function () {
            // Null-checked: #deployguard-page-picker doesn't exist at all in the
            // wporg build (its whole DG_UPSELL block is stripped), so this must
            // stay a no-op there rather than throw on a missing element.
            var picker = document.getElementById('deployguard-page-picker');
            if (picker) { picker.style.display = this.checked ? '' : 'none'; }
        });
    }


    // ── Page picker: Recent / All Pages tabs (real ARIA tablist) ───────

    function activatePageTab(tab) {
        document.querySelectorAll('.deployguard-page-tab-btn').forEach(function (b) {
            var selected = b.getAttribute('data-tab') === tab;
            b.classList.toggle('nav-tab-active', selected);
            b.setAttribute('aria-selected', selected ? 'true' : 'false');
            b.setAttribute('tabindex', selected ? '0' : '-1');
        });
        var recent = document.getElementById('deployguard-page-tab-recent');
        var all    = document.getElementById('deployguard-page-tab-all');
        if (recent) { recent.style.display = (tab === 'recent') ? '' : 'none'; }
        if (all)    { all.style.display    = (tab === 'all')    ? '' : 'none'; }
    }

    document.querySelectorAll('.deployguard-page-tab-btn').forEach(function (btn) {
        btn.addEventListener('click', function () { activatePageTab(this.getAttribute('data-tab')); });
    });

    // WAI-ARIA tabs pattern: arrow/Home/End keys move focus AND activate
    // immediately ("automatic activation") — only 2 tabs today, so Left/Right/
    // Home/End all just toggle between them, but this stays correct if a third
    // view is ever added.
    var deployguardPageTablist = document.querySelector('.deployguard-page-tabs[role="tablist"]');
    if (deployguardPageTablist) {
        deployguardPageTablist.addEventListener('keydown', function (e) {
            var tabs = Array.from(deployguardPageTablist.querySelectorAll('.deployguard-page-tab-btn'));
            var currentIndex = tabs.indexOf(document.activeElement);
            if (currentIndex === -1) { return; }
            var nextIndex = null;
            if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
                nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
            } else if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
                nextIndex = (currentIndex + 1) % tabs.length;
            } else if (e.key === 'Home') {
                nextIndex = 0;
            } else if (e.key === 'End') {
                nextIndex = tabs.length - 1;
            } else {
                return;
            }
            e.preventDefault();
            tabs[nextIndex].focus();
            activatePageTab(tabs[nextIndex].getAttribute('data-tab'));
        });
    }

    // The same page can appear as two separate checkbox elements (once in Recent,
    // once in All Pages, whenever it's among the 10 most recently modified) — keep
    // them in sync so switching tabs never shows contradictory state for the same
    // page. Select all/none above already touch every matching element directly,
    // so only individual row clicks need this.
    document.querySelectorAll('.deployguard-page-id').forEach(function (cb) {
        cb.addEventListener('change', function () {
            var checked = this.checked;
            document.querySelectorAll('.deployguard-page-id[value="' + this.value + '"]').forEach(function (other) {
                other.checked = checked;
            });
            checkMenuPageCoverage();
        });
    });

    // ── Proactive "pages used in menus" prompt ─────────────────────────
    //
    // Menus are all-or-nothing (no per-menu picker — see ExportManager::scan()'s
    // advisory-warning scope, which this is a proactive Pages-specific companion
    // to, not a replacement for): whenever Navigation Menus is checked, does the
    // current Post Types/page selection cover every page any menu on this site
    // links to? If not, warn with exactly which pages and a one-click fix, rather
    // than only finding out at Scan time (or not at all, on Free/wporg, where the
    // Scan-time warning is the only signal since there's no per-page picker there).
    function checkMenuPageCoverage() {
        var target = document.getElementById('deployguard-menu-pages-warning');
        if (!target) { return; }

        var referenced = (window.deployguard && deployguard.menu_referenced_pages) || [];
        var includeMenus = document.getElementById('deployguard-include-menus').checked;
        if (!includeMenus || !referenced.length) { target.innerHTML = ''; return; }

        var pageTypeChecked = !!document.querySelector('.deployguard-post-type[value="page"]:checked');
        var picker = document.getElementById('deployguard-page-picker');

        var missing;
        if (!pageTypeChecked) {
            // Pages not selected at all — every referenced page is missing.
            missing = referenced;
        } else if (picker) {
            // Pro, with the individual page picker rendered — check exactly which
            // referenced pages aren't ticked (one checked element is enough even
            // though a page can appear in both the Recent and All Pages tabs).
            missing = referenced.filter(function (p) {
                return !document.querySelector('.deployguard-page-id[value="' + p.id + '"]:checked');
            });
        } else {
            // Free/wporg (or Pro with no pages at all) — ticking Pages already
            // includes every page, so there's nothing granular to be missing.
            missing = [];
        }

        if (!missing.length) { target.innerHTML = ''; return; }

        var shown = missing.slice(0, 10).map(function (p) { return escHtml(p.title || '(no title)'); });
        var names = shown.join(', ') + (missing.length > 10 ? ', +' + (missing.length - 10) + ' more' : '');

        var html = '<div class="notice notice-warning inline"><p>'
            + '<strong>Your navigation menu(s) link to ' + missing.length + ' page' + (missing.length === 1 ? '' : 's')
            + ' not currently selected for export:</strong> ' + names + '. '
            + 'If they\'re not included, these menu links may not resolve after import.'
            + ' <button type="button" id="deployguard-include-menu-pages" class="button button-small">Include these pages</button>'
            + '</p></div>';
        target.innerHTML = html;

        document.getElementById('deployguard-include-menu-pages').addEventListener('click', function () {
            var pageType = document.querySelector('.deployguard-post-type[value="page"]');
            var wasUnchecked = pageType && !pageType.checked;
            if (pageType && wasUnchecked) {
                pageType.checked = true;
                pageType.dispatchEvent(new Event('change'));
                // The page picker's checkboxes default to all-checked (users normally
                // narrow DOWN from "all" — see its own select-all/none convention), but
                // Pages wasn't selected at all until this click, so revealing that
                // all-checked default here would silently export every page on the site
                // instead of just what the menu(s) actually need. Start from nothing and
                // add only the referenced pages below.
                document.querySelectorAll('.deployguard-page-id').forEach(function (cb) { cb.checked = false; });
            }
            missing.forEach(function (p) {
                document.querySelectorAll('.deployguard-page-id[value="' + p.id + '"]').forEach(function (cb) {
                    cb.checked = true;
                });
            });
            checkMenuPageCoverage();
            autoUpdatePackageName();
        });
    }

    document.getElementById('deployguard-include-menus').addEventListener('change', checkMenuPageCoverage);
    document.querySelectorAll('.deployguard-post-type').forEach(function (el) {
        el.addEventListener('change', checkMenuPageCoverage);
    });
    // Re-queried directly (not via the deployguardSelectAllPages/deployguardSelectNonePages
    // vars declared above) since those are inside a DG_PRO_ONLY block the build script
    // strips entirely on Free/wporg — referencing them here would throw on those tiers.
    var deployguardSelectAllPagesBtn  = document.getElementById('deployguard-select-all-pages');
    var deployguardSelectNonePagesBtn = document.getElementById('deployguard-select-none-pages');
    if (deployguardSelectAllPagesBtn)  { deployguardSelectAllPagesBtn.addEventListener('click', checkMenuPageCoverage); }
    if (deployguardSelectNonePagesBtn) { deployguardSelectNonePagesBtn.addEventListener('click', checkMenuPageCoverage); }

    var deployguardPageFilter = document.getElementById('deployguard-page-filter');
    if (deployguardPageFilter) {
        deployguardPageFilter.addEventListener('input', function () {
            var q = this.value.trim().toLowerCase();
            // Scoped to the All Pages tab only — Recent's 10 rows don't need filtering.
            document.querySelectorAll('#deployguard-page-tab-all tbody tr').forEach(function (tr) {
                var title = tr.querySelector('.deployguard-page-title');
                var text  = title ? title.textContent.toLowerCase() : '';
                tr.style.display = (!q || text.indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }



    // ── Mode toggle (selective / full / plugin) ───────────────────────

    document.querySelectorAll('input[name="deployguard_mode"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            var mode   = getMode();
            var full   = (mode === 'full_backup');
            var plugin = (mode === 'plugin_backup');
            var theme  = (mode === 'theme_backup');
            var dedicated = full || plugin || theme;

            // Exit wizard mode when switching to a dedicated backup mode (no wizard for those)
            if (dedicated && wizardMode) { exitWizardMode(); }

            document.getElementById('deployguard-btn-toggle-wizard').style.display = dedicated ? 'none' : '';

            document.getElementById('deployguard-selective-opts').style.display   = !dedicated ? '' : 'none';
            document.getElementById('deployguard-full-opts').style.display        = full   ? '' : 'none';
            document.getElementById('deployguard-plugin-opts').style.display      = plugin ? '' : 'none';
            document.getElementById('deployguard-theme-backup-opts').style.display = theme  ? '' : 'none';

            if (full) { loadFolderGrid(); applyDatabaseOnlyVisibility(); }
        });
    });

    /**
     * Database Only hides every Full Backup option that only applies to file
     * export (Include Core / Exclude Folders / Exclude Extensions — see the
     * .deployguard-full-file-row rows in templates/export/wizard.php) and swaps
     * the warning notice to one that doesn't mention files. Purely a client-side
     * reflection — the actual file-export skip is server-side (ExportManager's
     * tickFullSqlTable(), gated on ExportJob::$database_only).
     */
    function applyDatabaseOnlyVisibility() {
        var dbOnly = document.getElementById('deployguard-database-only').checked;
        document.querySelectorAll('.deployguard-full-file-row').forEach(function (row) {
            row.style.display = dbOnly ? 'none' : '';
        });
        document.getElementById('deployguard-full-warning-files').style.display  = dbOnly ? 'none' : '';
        document.getElementById('deployguard-full-warning-db-only').style.display = dbOnly ? '' : 'none';
    }

    document.getElementById('deployguard-database-only').addEventListener('change', function () {
        applyDatabaseOnlyVisibility();
        saveFullBackupSettings();
    });

    // ── Auto package name ─────────────────────────────────────────────

    function generatePackageName() {
        var parts = [];

        var typeEls = Array.from(document.querySelectorAll('.deployguard-post-type:checked'));
        if (typeEls.length === 1 || typeEls.length === 2) {
            typeEls.forEach(function (el) {
                var lbl = el.closest('label');
                var txt = lbl ? lbl.textContent.trim().toLowerCase()
                                    .replace(/\s+/g, '-').replace(/[^a-z0-9-]/g, '')
                              : el.value;
                if (txt) { parts.push(txt); }
            });
        } else if (typeEls.length > 2) {
            parts.push('content');
        }

        if (document.getElementById('deployguard-include-menus').checked) { parts.push('menus'); }

        if (document.getElementById('deployguard-include-media').checked) {
            var mode = (document.querySelector('input[name="deployguard_media_mode"]:checked') || {}).value || 'all';
            parts.push(mode === 'all' ? 'all-media' : 'media');
        }

        var optEls = Array.from(document.querySelectorAll('.deployguard-option-group:checked'));
        if (optEls.length === 1) {
            var groupShort = {
                'wordpress_settings': 'wp-settings',
                'theme_plugins': 'theme-plugin-settings',
                'widgets_menus': 'widgets', 'divi': 'divi',
                'user_roles': 'roles', 'acf_config': 'scf-acf'
            };
            parts.push(groupShort[optEls[0].value] || 'settings');
        } else if (optEls.length > 1) {
            parts.push('settings');
        }

        if (document.getElementById('deployguard-include-themes').checked)  { parts.push('theme-files'); }
        if (document.getElementById('deployguard-include-plugins').checked) { parts.push('plugin-files'); }

        if (!parts.length) { return ''; }
        var base = parts.length === 2 ? parts[0] + '-and-' + parts[1] : parts.join('-');
        var domainRoot = (window.deployguard && deployguard.domain_root) || 'site';
        // Short 'dg-' prefix, not 'deployguard-' — the file extension already
        // identifies these as DeployGuard packages, so the filename doesn't need
        // to say it twice. Domain root right after 'dg-' matches Full Backup's
        // own auto-generated naming (dg-{domain}-full-backup-...), so Selective
        // Deploy packages from different sites stay distinguishable the same way.
        return 'dg-' + domainRoot + '-' + base;
    }

    function autoUpdatePackageName() {
        if (nameManuallySet) { return; }
        var name = generatePackageName();
        var input = document.getElementById('deployguard-package-name');
        var hint  = document.getElementById('deployguard-package-name-hint');
        if (name) {
            input.value = name;
            if (hint) { hint.style.display = ''; }
        } else {
            if (hint) { hint.style.display = 'none'; }
        }
    }

    document.getElementById('deployguard-package-name').addEventListener('input', function () {
        nameManuallySet = this.value.trim() !== '';
        var hint = document.getElementById('deployguard-package-name-hint');
        if (hint) { hint.style.display = 'none'; }
        if (!nameManuallySet) { autoUpdatePackageName(); }
    });

    document.querySelectorAll('.deployguard-post-type, #deployguard-include-menus, .deployguard-option-group, #deployguard-include-themes, #deployguard-include-plugins').forEach(function (el) {
        el.addEventListener('change', autoUpdatePackageName);
    });
    document.querySelectorAll('input[name="deployguard_media_mode"]').forEach(function (el) {
        el.addEventListener('change', autoUpdatePackageName);
    });

    // ── Remembered package name (Full Backup only) ─────────────────────
    // Pre-fill Full Backup's package-name field with whatever was last saved
    // (see ExportAjax::jobFromPost()'s save_name_default handling). Plugin
    // Backup/Theme Backup/Selective package names are always generated fresh
    // from the current selection instead — a remembered Selective value used
    // to also force nameManuallySet=true on load, which permanently disabled
    // the selection-driven auto-name (generatePackageName()) for the rest of
    // the session on any site that had ever completed one Selective export.
    (function () {
        var defaults = (window.deployguard && deployguard.package_name_defaults) || {};
        if (defaults.full_backup) { document.getElementById('deployguard-package-name-full').value = defaults.full_backup; }
    }());

    // ── Ext-filter helpers ────────────────────────────────────────────

    function gatherExcludeExtensions() {
        var exts = Array.from(document.querySelectorAll('.deployguard-exclude-ext:checked'))
            .map(function (el) { return el.value; });

        // Custom ext field — selective uses #deployguard-custom-ext, full uses #deployguard-custom-ext-full
        var customId = isFullBackup() ? 'deployguard-custom-ext-full' : 'deployguard-custom-ext';
        var customEl = document.getElementById(customId);
        if (customEl && customEl.value.trim()) {
            customEl.value.split(',').forEach(function (raw) {
                var ext = raw.trim().replace(/^\*?\./, '');
                if (ext) { exts.push(ext); }
            });
        }
        return exts;
    }

    function gatherOptionGroups() {
        return Array.from(document.querySelectorAll('.deployguard-option-group:checked'))
            .map(function (el) { return el.value; });
    }

    function gatherPluginSlugs() {
        return Array.from(document.querySelectorAll('.deployguard-plugin-slug:checked'))
            .map(function (el) { return el.value; });
    }

    function gatherThemeBackupSlugs() {
        return Array.from(document.querySelectorAll('.deployguard-theme-backup-slug:checked'))
            .map(function (el) { return el.value; });
    }

    function gatherThemeSlugs() {
        return Array.from(document.querySelectorAll('.deployguard-theme-slug:checked'))
            .map(function (el) { return el.value; });
    }

    function gatherPageIds() {
        // De-duplicated: a page checked in both the Recent and All Pages tabs is
        // two separate DOM elements sharing the same value (see the cross-tab
        // checkbox sync wiring above) — must count as one selection, not two.
        var seen = {};
        var ids  = [];
        Array.from(document.querySelectorAll('.deployguard-page-id:checked')).forEach(function (el) {
            if (!seen[el.value]) { seen[el.value] = true; ids.push(el.value); }
        });
        return ids;
    }

    // ── Exclude folders: grid picker + manual entries ─────────────────

    var LS_KEY_FULL = 'deployguard_full_backup_v2';

    function addFolderRow(value) {
        var list  = document.getElementById('deployguard-exclude-folders-list');
        var row   = document.createElement('div');
        row.className = 'deployguard-folder-row';
        row.style.cssText = 'display:flex;align-items:center;margin-bottom:4px;gap:4px';
        var input = document.createElement('input');
        input.type        = 'text';
        input.className   = 'regular-text deployguard-exclude-folder';
        input.placeholder = 'e.g. uploads/client-files';
        input.value       = value || '';
        var btn = document.createElement('button');
        btn.type        = 'button';
        btn.className   = 'button';
        btn.textContent = '×';
        btn.addEventListener('click', function () { row.remove(); saveFullBackupSettings(); });
        input.addEventListener('change', saveFullBackupSettings);
        row.appendChild(input);
        row.appendChild(btn);
        list.appendChild(row);
        return input;
    }

    document.getElementById('deployguard-add-folder').addEventListener('click', function () {
        addFolderRow('').focus();
    });

    // Pre-checked by default on a fresh (never-saved) wizard session — see
    // renderFolderGrid(). deployguard-tmp isn't in this list because it's never
    // listed at all (filtered server-side in ExportAjax::ajax_list_wp_dirs()).
    var DEFAULT_CHECKED_FOLDERS = ['deployguard-packages', 'deployguard-imports'];

    // WordPress's own core folders have their own dedicated on/off control
    // ("Include WordPress Core Files") rather than the generic exclude-folder
    // picker, so they're always hidden from the root section — regardless of
    // whether that checkbox is on or off — since showing them there too would
    // just be a second, overlapping control for the same thing. Any OTHER
    // root-level folder (e.g. a sibling subdomain's own WordPress install) is
    // always listed and always excludable, since the WordPress root is always
    // a scan target for Full Backup regardless of Include Core — see
    // ExportManager::resolveBackupDirs().
    var STANDARD_CORE_FOLDERS = ['wp-admin', 'wp-includes'];

    // Cached from the last ajax_list_wp_dirs response so renderFullBackupSummary()
    // can compute "what will be included" without a second round-trip.
    var lastFetchedDirs = [];

    function loadFolderGrid() {
        var contentGrid = document.getElementById('deployguard-folder-grid-content');
        var rootGrid     = document.getElementById('deployguard-folder-grid-root');
        var loading      = document.getElementById('deployguard-folder-loading');
        contentGrid.style.display = 'none';
        rootGrid.style.display    = 'none';
        contentGrid.innerHTML     = '';
        rootGrid.innerHTML        = '';
        loading.style.display = '';
        ajax('deployguard_list_wp_dirs', {},
            function (data) { loading.style.display = 'none'; renderFolderGrid(data.dirs || []); },
            function ()     { loading.textContent = 'Could not load folder list.'; }
        );
    }

    function renderFolderGrid(dirs) {
        lastFetchedDirs = dirs;
        var saved       = getSavedExcludedFolders();
        var hasSaved    = saved.length > 0;
        var contentGrid = document.getElementById('deployguard-folder-grid-content');
        var rootGrid    = document.getElementById('deployguard-folder-grid-root');
        var wpDirs      = dirs.filter(function (d) { return d.section === 'wp-content'; });
        var rootDirs    = dirs.filter(function (d) {
            if (d.section !== 'root') { return false; }
            if (STANDARD_CORE_FOLDERS.indexOf(d.path) !== -1) { return false; }
            return true;
        });

        // Respect any prior explicit choice once one exists; only apply the
        // deployguard-folder default on a completely fresh session.
        function isChecked(path) {
            return hasSaved ? saved.indexOf(path) !== -1 : DEFAULT_CHECKED_FOLDERS.indexOf(path) !== -1;
        }

        function section(label, list, hint) {
            if (!list.length) { return ''; }
            var s = '<p class="description" style="margin:0 0 5px"><strong>' + escHtml(label) + '</strong>'
                  + (hint ? ' <em>' + escHtml(hint) + '</em>' : '') + '</p>';
            s += '<div style="display:flex;flex-wrap:wrap;gap:4px 20px;margin-bottom:10px">';
            list.forEach(function (d) {
                var chk = isChecked(d.path) ? ' checked' : '';
                s += '<label style="min-width:150px"><input type="checkbox" class="deployguard-folder-checkbox" value="'
                   + escHtml(d.path) + '"' + chk + '> ' + escHtml(d.path) + '</label>';
            });
            return s + '</div>';
        }

        contentGrid.innerHTML = section('wp-content/', wpDirs);
        contentGrid.style.display = wpDirs.length ? '' : 'none';

        // Root-level folders (other than wp-admin/wp-includes, filtered above) are
        // always included in the backup by default and always excludable here,
        // regardless of Include Core.
        var rootHint = '(WordPress\'s own wp-admin/wp-includes are controlled by "Include WordPress Core Files" above, not listed here)';
        rootGrid.innerHTML = section('WordPress root/', rootDirs, rootHint);
        rootGrid.style.display = rootDirs.length ? '' : 'none';

        document.querySelectorAll('.deployguard-folder-checkbox').forEach(function (cb) {
            cb.addEventListener('change', saveFullBackupSettings);
        });

        // Persist a fresh session's implicit defaults so they survive a reload
        // even if the user never touches another exclude-folder checkbox.
        if (!hasSaved) { saveFullBackupSettings(); }
    }

    /**
     * "What will actually be backed up" recap for Full Backup mode, given the
     * current Include Core checkbox and folder-picker/custom-path state. Purely
     * a client-side reflection of already-available state (lastFetchedDirs,
     * gatherExcludeFolders(), gatherExcludeExtensions()) — the actual exclusion
     * enforcement lives server-side in ExportManager and is unaffected by this.
     * Called from renderScanResults() once scan results come back — returns an
     * HTML string rather than writing to a persistent div, since the config
     * page's own checkboxes already show all of this live.
     */
    function renderFullBackupSummary() {
        if (document.getElementById('deployguard-database-only').checked) {
            return '<table style="width:100%;border-collapse:collapse;border-top:1px solid #e8e8e8">'
                + '<tr>'
                + '<td style="width:170px;padding:6px 12px 6px 0;color:#787c82;vertical-align:top;white-space:nowrap">' + escHtml('Database') + '</td>'
                + '<td style="padding:6px 0"><span style="color:#1d2327">&#10003; All tables</span></td>'
                + '</tr>'
                + '<tr>'
                + '<td style="width:170px;padding:6px 12px 6px 0;color:#787c82;vertical-align:top;white-space:nowrap">' + escHtml('Files') + '</td>'
                + '<td style="padding:6px 0"><span style="color:#a7aaad"><em>Not included (Database Only)</em></span></td>'
                + '</tr>'
                + '</table>';
        }

        var includeCore = document.getElementById('deployguard-include-core').checked;
        var excluded     = gatherExcludeFolders();

        var wpContentIncluded = lastFetchedDirs.filter(function (d) {
            return d.section === 'wp-content' && excluded.indexOf(d.path) === -1;
        }).map(function (d) { return d.path; });

        var rootIncluded = lastFetchedDirs.filter(function (d) {
            return d.section === 'root' && STANDARD_CORE_FOLDERS.indexOf(d.path) === -1 && excluded.indexOf(d.path) === -1;
        }).map(function (d) { return d.path; });

        function row(label, value) {
            return '<tr>'
                + '<td style="width:170px;padding:6px 12px 6px 0;color:#787c82;vertical-align:top;white-space:nowrap">' + escHtml(label) + '</td>'
                + '<td style="padding:6px 0">' + value + '</td>'
                + '</tr>';
        }
        function yes(text) { return '<span style="color:#1d2327">&#10003; ' + escHtml(text) + '</span>'; }
        function noneFound() { return '<span style="color:#a7aaad"><em>None found</em></span>'; }

        var html = '<table style="width:100%;border-collapse:collapse;border-top:1px solid #e8e8e8">';
        html += row('Database', yes('All tables'));
        html += row('WordPress core files', includeCore
            ? yes('Included (wp-admin, wp-includes, index.php, wp-config.php, and the rest of the WordPress root)')
            : '<span style="color:#a7aaad"><em>Not included</em></span>');
        html += row('wp-content/', wpContentIncluded.length ? yes(wpContentIncluded.join(', ')) : noneFound());
        html += row('Other WordPress-root folders', rootIncluded.length ? yes(rootIncluded.join(', ')) : noneFound());
        if (excluded.length) {
            html += row('Excluded folders', '<span style="color:#d63638">' + escHtml(excluded.join(', ')) + '</span>');
        }
        var excludedExts = gatherExcludeExtensions();
        html += row('Excluded Extensions', excludedExts.length
            ? excludedExts.map(function (e) { return '.' + e; }).join(', ')
            : '<span style="color:#a7aaad"><em>None</em></span>');
        html += '</table>';

        return html;
    }

    function getSavedExcludedFolders() {
        var raw; try { raw = localStorage.getItem(LS_KEY_FULL); } catch (e) { return []; }
        if (!raw) { return []; }
        var s; try { s = JSON.parse(raw); } catch (e) { return []; }
        return Array.isArray(s.exclude_folders) ? s.exclude_folders : [];
    }

    function gatherExcludeFolders() {
        var checked = Array.from(document.querySelectorAll('.deployguard-folder-checkbox:checked'))
            .map(function (el) { return el.value; });
        var manual = Array.from(document.querySelectorAll('.deployguard-exclude-folder'))
            .map(function (el) { return el.value.trim().replace(/^\/+|\/+$/g, ''); })
            .filter(Boolean);
        var all = checked.concat(manual);
        return all.filter(function (v, i) { return all.indexOf(v) === i; });
    }

    function saveFullBackupSettings() {
        var manual = Array.from(document.querySelectorAll('.deployguard-exclude-folder'))
            .map(function (el) { return el.value.trim().replace(/^\/+|\/+$/g, ''); })
            .filter(Boolean);
        var s = {
            exclude_folders: gatherExcludeFolders(),
            manual_folders:  manual,
            include_core:    document.getElementById('deployguard-include-core').checked,
            database_only:   document.getElementById('deployguard-database-only').checked,
            package_name:    document.getElementById('deployguard-package-name-full').value.trim()
        };
        try { localStorage.setItem(LS_KEY_FULL, JSON.stringify(s)); } catch (e) {}
    }

    function loadFullBackupSettings() {
        var raw; try { raw = localStorage.getItem(LS_KEY_FULL); } catch (e) { return; }
        if (!raw) { return; }
        var s; try { s = JSON.parse(raw); } catch (e) { return; }
        if (Array.isArray(s.manual_folders)) {
            s.manual_folders.forEach(function (f) { if (f) { addFolderRow(f); } });
        }
        if (s.include_core) {
            document.getElementById('deployguard-include-core').checked = true;
        }
        if (s.database_only) {
            document.getElementById('deployguard-database-only').checked = true;
        }
        if (s.package_name) {
            document.getElementById('deployguard-package-name-full').value = s.package_name;
        }
        applyDatabaseOnlyVisibility();
    }

    // Note: no longer re-triggers loadFolderGrid() — the folder picker's contents
    // (both sections) no longer depend on this checkbox at all, so re-fetching on
    // every toggle would just be a wasted round-trip.
    document.getElementById('deployguard-include-core').addEventListener('change', function () {
        saveFullBackupSettings();
    });
    document.getElementById('deployguard-package-name-full').addEventListener('input', saveFullBackupSettings);

    loadFullBackupSettings();

    // ── gatherJob ─────────────────────────────────────────────────────

    function gatherJob() {
        var exts = gatherExcludeExtensions();

        if (isPluginBackup()) {
            return {
                plugin_backup:       '1',
                plugin_backup_slugs: gatherPluginSlugs(),
                package_name:        document.getElementById('deployguard-package-name-plugin').value.trim(),
                exclude_extensions:  exts
            };
        }

        if (isThemeBackup()) {
            return {
                theme_backup:       '1',
                theme_backup_slugs: gatherThemeBackupSlugs(),
                package_name:       document.getElementById('deployguard-package-name-theme').value.trim(),
                exclude_extensions: exts
            };
        }

        if (isFullBackup()) {
            return {
                full_backup:        '1',
                include_core:       document.getElementById('deployguard-include-core').checked ? '1' : '',
                database_only:      document.getElementById('deployguard-database-only').checked ? '1' : '',
                package_name:       document.getElementById('deployguard-package-name-full').value.trim(),
                save_name_default:  '1',
                exclude_extensions: exts,
                exclude_folders:    gatherExcludeFolders()
            };
        }

        var types        = Array.from(document.querySelectorAll('.deployguard-post-type:checked')).map(function (el) { return el.value; });
        var mediaChecked = document.getElementById('deployguard-include-media').checked;
        var mediaMode    = (document.querySelector('input[name="deployguard_media_mode"]:checked') || {}).value || 'all';

        return {
            post_types:         types,
            page_ids:           gatherPageIds(),
            include_menus:      document.getElementById('deployguard-include-menus').checked   ? '1' : '',
            include_media:      mediaChecked ? '1' : '',
            media_mode:         mediaMode,
            include_plugins:    document.getElementById('deployguard-include-plugins').checked ? '1' : '',
            include_themes:     document.getElementById('deployguard-include-themes').checked  ? '1' : '',
            theme_slugs:        gatherThemeSlugs(),
            package_name:       document.getElementById('deployguard-package-name').value.trim(),
            option_groups:      gatherOptionGroups(),
            exclude_extensions: exts
        };
    }

    // ── Scan (all three buttons share this flow) ──────────────────────

    function setScanButtonsDisabled(disabled) {
        document.querySelectorAll('.deployguard-scan-btn').forEach(function (b) { b.disabled = disabled; });
    }

    document.querySelectorAll('.deployguard-scan-btn').forEach(function (btn) {
        btn.addEventListener('click', doScan);
    });

    function doScan() {
        var job  = gatherJob();
        var mode = getMode();

        if (mode === 'selective' && !job.post_types.length && !job.include_menus && !job.include_media
                && !job.option_groups.length && !job.include_plugins && !job.include_themes) {
            showError('Please select at least one item to export.');
            return;
        }

        if (mode === 'selective' && job.include_media && job.media_mode === 'related'
                && !job.post_types.length && !job.include_menus && !job.option_groups.length) {
            showError('The "Files for selected posts only" mode requires at least one post type, Navigation Menus, or Settings group to be selected.');
            return;
        }

        if (deployguardIsPro && mode === 'selective' && job.include_themes && !job.theme_slugs.length) {
            showError('Please select at least one theme, or uncheck Theme Files.');
            return;
        }

        if (deployguardIsPro && mode === 'selective' && job.post_types.indexOf('page') !== -1 && !job.page_ids.length) {
            showError('Please select at least one page, or uncheck Pages.');
            return;
        }

        if (deployguardIsPro && mode === 'theme_backup' && !job.theme_backup_slugs.length) {
            showError('Please select at least one theme to back up.');
            return;
        }

        hideError();
        if (isFullBackup()) { saveFullBackupSettings(); }
        setScanButtonsDisabled(true);

        ajax('deployguard_export_scan', job, function (data) {
            renderScanResults(data);
            showResults();
        }, function (err) {
            setScanButtonsDisabled(false);
            showError(err);
        });
    }

    function renderScanResults(data) {
        var html = '';

        if (data.mode === 'plugin_backup') {
            html += renderPluginTable(data.plugins || []);
        } else if (data.mode === 'theme_backup' || data.mode === 'core_backup') {
            if (data.content_size) {
                html += '<p>Files: ~<strong>' + formatBytes(data.content_size) + '</strong></p>';
            }
        } else if (data.mode === 'full_backup') {
            html += '<h4>What will be exported</h4>' + renderFullBackupSummary();
            if (data.table_counts) {
                html += '<table class="widefat"><thead><tr><th>Table</th><th>Rows</th></tr></thead><tbody>';
                for (var t in data.table_counts) {
                    html += '<tr><td>' + escHtml(t) + '</td><td>' + data.table_counts[t] + '</td></tr>';
                }
                html += '</tbody></table>';
            } else {
                html += '<p><strong>' + data.table_count + ' tables</strong>, ' + data.total_rows + ' total rows.</p>';
            }
            if (data.content_size) {
                html += '<p>Files: ~<strong>' + formatBytes(data.content_size) + '</strong></p>';
            }
        } else {
            html += '<h4>What will be exported</h4>' + renderSelectiveSummary();
            html += '<table class="widefat"><thead><tr><th>Post Type</th><th>Count</th></tr></thead><tbody>';
            for (var type in data.post_counts) {
                html += '<tr><td>' + escHtml(type) + '</td><td>' + data.post_counts[type] + '</td></tr>';
            }
            html += '</tbody></table>';
            if (data.menu_count) {
                html += '<p>Navigation menus: <strong>' + data.menu_count + '</strong></p>';
            }
            if (data.safe_options && data.safe_options.length) {
                html += '<p>Settings to export: <strong>' + data.safe_options.length + '</strong></p>';
            }
            if (data.grouped_options) {
                for (var slug in data.grouped_options) {
                    if (Object.prototype.hasOwnProperty.call(data.grouped_options, slug)) {
                        var count = data.grouped_options[slug].length;
                        var lbl = document.querySelector('.deployguard-group-count[data-group="' + slug + '"]');
                        if (lbl) { lbl.textContent = ' (' + count + ' found)'; }
                    }
                }
            }
        }

        if (data.warnings && data.warnings.length) {
            html += '<div class="notice notice-warning"><ul>';
            data.warnings.forEach(function (w) { html += '<li>' + escHtml(w) + '</li>'; });
            html += '</ul></div>';
        }

        if (!data.can_proceed) {
            document.getElementById('deployguard-btn-build').disabled = true;
        }

        document.getElementById('deployguard-scan-results').innerHTML = html;

        if (data.mode === 'plugin_backup') { wirePluginTable(); }
    }

    function renderPluginTable(plugins) {
        var isPro = !!(window.deployguard && deployguard.is_pro);
        var html = '';
        if (isPro) {
        } else {
        }
        html += '<table class="widefat deployguard-plugin-table">';
        html += '<thead><tr><th>Backup?</th><th>Plugin</th><th>Current Version</th><th>Update Available</th><th>Size</th></tr></thead><tbody>';
        plugins.forEach(function (p) {
            var updateCell = p.has_update
                ? '<span style="color:#d63638">&#x26A0; ' + escHtml(p.version) + ' &rarr; ' + escHtml(p.new_version) + '</span>'
                : '<span style="color:#46b450">&#x2713; Up to date</span>';
            html += '<tr' + (p.has_update ? ' style="background:#fff8f0"' : '') + '>';
            html += '<td style="width:1%;text-align:center"><input type="checkbox" class="deployguard-plugin-slug" value="' + escHtml(p.slug) + '"' + (isPro ? '' : ' checked disabled') + ' /></td>';
            html += '<td><strong>' + escHtml(p.name) + '</strong><br><code style="font-size:11px">' + escHtml(p.slug) + '</code></td>';
            html += '<td>' + escHtml(p.version) + '</td>';
            html += '<td>' + updateCell + '</td>';
            html += '<td>' + formatBytes(p.dir_size) + '</td>';
            html += '</tr>';
        });
        html += '</tbody></table>';
        return html;
    }

    function wirePluginTable() {
    }

    // ── Build ─────────────────────────────────────────────────────────

    document.getElementById('deployguard-btn-build').addEventListener('click', function () {
        if (isPluginBackup()) {
            if (!gatherPluginSlugs().length) {
                showError('Please select at least one plugin to back up.');
                return;
            }
        }
        if (isThemeBackup() && deployguardIsPro) {
            if (!gatherThemeBackupSlugs().length) {
                showError('Please select at least one theme to back up.');
                return;
            }
        }
        this.disabled = true;
        showProgress();
        var job = gatherJob();
        ajax('deployguard_export_init', job, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err) {
            showError(err);
        });
    });

    // ── Polling ───────────────────────────────────────────────────────

    function startPolling() { schedulePoll(); }

    function schedulePoll() { pollInterval = setTimeout(poll, 400); }

    function stopPolling() {
        if (pollInterval) { clearTimeout(pollInterval); pollInterval = null; }
        jobActive = false;
    }

    function poll() {
        if (!jobId) { return; }
        ajax('deployguard_export_tick', { job_id: jobId }, function (data) {
            var msgs = Array.isArray(data.messages) ? data.messages : (data.message ? [data.message] : []);
            updateProgress(data.progress || 0);
            msgs.forEach(function (m) { if (m) { logLine(m); } });
            if (data.done) {
                stopPolling();
                updateProgress(100);
                logLine('Done!');
                showDownload(data.package_name, data.package_size);
            } else {
                schedulePoll();
            }
        }, function (err) {
            stopPolling();
            showError(err);
        });
    }

    function updateProgress(pct) {
        document.getElementById('deployguard-progress').value = pct;
        document.getElementById('deployguard-progress-label').textContent = pct + '%';
    }

    function logLine(msg) {
        var log = document.getElementById('deployguard-build-log');
        log.innerHTML += '<p>' + escHtml(msg) + '</p>';
        log.scrollTop = log.scrollHeight;
    }

    function showDownload(name, size) {
        var url = deployguard.admin_url + 'admin-post.php?action=deployguard_download_package'
            + '&job_id=' + encodeURIComponent(jobId)
            + '&nonce='  + encodeURIComponent(deployguard.nonce);
        var link = document.getElementById('deployguard-download-link');
        link.href        = url;
        link.download    = name;
        link.textContent = 'Download ' + name + ' (' + formatBytes(size) + ')';
        // The standalone installer restores Full/Plugin/Theme/Core Backup packages
        // (not Selective — that needs the Import Wizard inside wp-admin instead).
        if (isFullBackup() || isPluginBackup() || isThemeBackup()) {
            var installerLink = document.getElementById('deployguard-installer-link');
            installerLink.href = deployguard.admin_url + 'admin-post.php?action=deployguard_download_installer'
                + '&filename=' + encodeURIComponent(name)
                + '&plain=1'
                + '&nonce='    + encodeURIComponent(deployguard.nonce);
            installerLink.style.display = '';
        }
        document.getElementById('deployguard-download-wrap').style.display = '';
    }

    // ── Utilities ─────────────────────────────────────────────────────

    function escHtml(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function formatBytes(bytes) {
        if (bytes > 1048576) { return (bytes / 1048576).toFixed(1) + ' MB'; }
        if (bytes > 1024)    { return (bytes / 1024).toFixed(1) + ' KB'; }
        return bytes + ' B';
    }

})();
