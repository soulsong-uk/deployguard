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

    var S = window.DeployGuardStrings.exportWizard;

    // Shared with import-wizard.js — see util.js's own docblock. Aliased to
    // bare names so every existing call site below (ajax(...), showError(...),
    // etc.) keeps working unchanged.
    var ajax                          = window.DeployGuardUtil.ajax;
    var showError                     = window.DeployGuardUtil.showError;
    var escHtml                       = window.DeployGuardUtil.escHtml;
    var formatBytes                   = window.DeployGuardUtil.formatBytes;
    var scrollToPanelTop              = window.DeployGuardUtil.scrollToPanelTop;
    var classifyHttpError             = window.DeployGuardUtil.classifyHttpError;
    var isTimeoutLikeStatus           = window.DeployGuardUtil.isTimeoutLikeStatus;
    var looksLikeServerOrTimeoutError = window.DeployGuardUtil.looksLikeServerOrTimeoutError;

    // Shared by every "select all / select none" checkbox-group toggle below
    // (pages, themes, theme backup, plugin files, plugin backup) — each call
    // site stays inside its own existing DG_PRO_ONLY marker pair since that's
    // what determines whether that particular picker exists on this build;
    // this definition itself is plain shared logic, not Pro-gated.
    function wireSelectAllNone(allBtnId, noneBtnId, checkboxSelector) {
        var allBtn  = document.getElementById(allBtnId);
        var noneBtn = document.getElementById(noneBtnId);
        if (allBtn) {
            allBtn.addEventListener('click', function () {
                document.querySelectorAll(checkboxSelector).forEach(function (cb) { cb.checked = true; });
            });
        }
        if (noneBtn) {
            noneBtn.addEventListener('click', function () {
                document.querySelectorAll(checkboxSelector).forEach(function (cb) { cb.checked = false; });
            });
        }
    }

    var jobId            = null;
    var pollInterval     = null;
    var jobActive        = false;
    // Consecutive timeout-like poll() failures (502/503/504, or a client-side
    // request timeout) retried so far for the CURRENT tick — reset to 0 on
    // every successful poll. A large chunked build can run for thousands of
    // ticks; without this, one transient reverse-proxy blip (most likely
    // during the slowest/heaviest part of a run, e.g. a big media library)
    // aborted the entire multi-hour build outright. Retrying the SAME tick is
    // safe: the server only persists its offset/cursor AFTER committing that
    // tick's work (see ExportManager's tick handlers), so a retried tick can
    // at worst redo already-committed work, never skip or duplicate output.
    var pollRetryCount   = 0;
    var POLL_MAX_RETRIES = 4;
    // Stall watchdog — catches the case a network-level timeout can't: a tick
    // that keeps returning a normal HTTP 200 with valid JSON, but whose
    // progress/cursor has stopped advancing server-side (e.g. a bug in a
    // chunked loop). pollRetryCount above only fires on isTimeoutLike
    // failures (502/503/504, client AbortController) — a "successful"
    // response that never changes resets it every time and would otherwise
    // poll at a fixed 400ms interval forever with no error ever shown.
    // There's nothing to derive a fixed threshold FROM (no code anywhere
    // reads max_execution_time, and the export tick response carries no
    // timing data), so the threshold is instead adaptive: a multiple of this
    // job's OWN observed round-trip time, with a floor/ceiling — a naturally
    // slow host or a naturally slow tick type gets a proportionally longer
    // allowance automatically rather than tripping one global guess.
    var tickDurations         = [];     // rolling window of this job's own round-trip times (ms)
    var TICK_DURATION_WINDOW  = 10;     // keep only the most recent N samples
    var STALL_MULTIPLIER      = 8;      // stall threshold = 8x this job's own average tick duration
    var STALL_FLOOR_MS        = 90000;  // never call it stalled sooner than 90s of zero visible change
    var STALL_CEILING_MS      = 600000; // never make the threshold longer than 10 minutes
    var lastProgressFingerprint = null; // last tick's [progress, tick, next_tick, message(s)] snapshot
    var lastProgressChangeAt    = null; // Date.now() the fingerprint last actually changed
    var tickRequestSentAt       = null; // Date.now() the in-flight tick request was sent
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

    // "Include Plugin Files"/"Include Generated Image Sizes" are Pro-only
    // features wrapped in the same paired wporg-strip markers used elsewhere
    // in this file (see build-strip-pro.ps1) in every template that has
    // them — wporg's build strips those blocks (and the elements inside
    // them) entirely, unlike the Free build, which keeps them as a visible-
    // but-disabled upsell. Every read/write against one of those elements
    // must go through these two helpers rather than a bare
    // document.getElementById(id).checked, or the wporg build throws
    // "Cannot read property 'checked' of null" the moment this file runs.
    // Defaults to true (not false) when the element is missing — these
    // fields default to "include everything, no shrinking" (the safe,
    // Pro-gated-off behavior), which is also what ExportAjax::jobFromPost()
    // forces server-side on non-Pro regardless of what's submitted, so a
    // missing checkbox must read the same way a checked one would.
    function deployguardChecked(id) {
        var el = document.getElementById(id);
        return el ? el.checked : true;
    }
    function deployguardOnChange(id, handler) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('change', handler); }
    }
    function deployguardSetChecked(id, value) {
        var el = document.getElementById(id);
        if (el) { el.checked = value; }
    }

    var WIZARD_STEPS = [
        { id: '1',      label: S.wizardStepLabels.content },
        { id: '2',      label: S.wizardStepLabels.navigation },
        { id: '3',      label: S.wizardStepLabels.files },
        { id: 'review', label: S.wizardStepLabels.review },
    ];

    window.addEventListener('beforeunload', function (e) {
        if (!jobActive) { return; }
        e.preventDefault();
        e.returnValue = S.beforeUnloadWarning;
    });

    // ---- AJAX ----
    // classifyHttpError/isTimeoutLikeStatus/ajax/showError are now shared with
    // import-wizard.js — see the aliases at the top of this file and util.js's
    // own docblock.

    // ---- Error banner ----

    function hideError() {
        document.getElementById('deployguard-error-banner').style.display = 'none';
    }

    // A scan/build/tick step that couldn't complete gets mode-specific, actionable
    // suggestions alongside the raw error — e.g. the reported case (Full Backup's scan
    // hitting a server-side 504) should point at "Database Only" / Exclude Folders
    // rather than just showing a bare error with no next step. Only shown for errors
    // that look like a server/gateway problem — a validation message ("select at least
    // one item") doesn't need "try again later" advice.
    // looksLikeServerOrTimeoutError is now shared — see the alias at the top of
    // this file.

    function buildErrorSuggestions(mode, message, isTimeoutLike) {
        if (!isTimeoutLike && !looksLikeServerOrTimeoutError(message)) { return []; }
        var suggestions;
        if (mode === 'full_backup') {
            // File-listing/archiving is now always batched server-side
            // (there's no "Chunked Build" checkbox left to suggest enabling),
            // so a timeout here just gets the same two suggestions as any
            // other full-backup phase.
            suggestions = [S.suggestionDatabaseOnly, S.suggestionExcludeFolders];
        } else if (mode === 'plugin_backup' || mode === 'theme_backup' || mode === 'media_backup') {
            suggestions = [S.suggestionFewerBackupItems];
        } else {
            // Selective Deploy and Tracking Deploy share the same options.
            suggestions = [S.suggestionFewerPostTypes, S.suggestionUncheckFiles];
        }
        return suggestions.concat([S.suggestionContactHost, S.suggestionRetry]);
    }

    // ---- Mode helpers ----

    function getMode() {
        var el = document.querySelector('input[name="deployguard_mode"]:checked');
        return el ? el.value : 'selective';
    }

    function isFullBackup()      { return getMode() === 'full_backup'; }
    function isPluginBackup()    { return getMode() === 'plugin_backup'; }
    function isThemeBackup()     { return getMode() === 'theme_backup'; }
    function isMediaBackup()     { return getMode() === 'media_backup'; }
    function isTrackingDeploy()  { return getMode() === 'tracking'; }

    // ---- Panel layout (config → results → progress) ----

    // scrollToPanelTop is now shared — see the alias at the top of this file.
    // Every panel swap goes through one of the three functions below, so
    // resetting scroll there covers Scan, Build, and Back consistently.

    function showResults() {
        document.querySelector('.deployguard-config-panel').style.display = 'none';
        document.getElementById('deployguard-results-panel').style.display = '';
        document.getElementById('deployguard-progress-panel').style.display = 'none';
        document.getElementById('deployguard-error-banner').style.display = 'none';
        scrollToPanelTop();
    }

    function showProgress() {
        document.querySelector('.deployguard-config-panel').style.display = 'none';
        document.getElementById('deployguard-results-panel').style.display = 'none';
        document.getElementById('deployguard-progress-panel').style.display = '';
        setBuildSpinnerVisible(true);
        scrollToPanelTop();
    }

    // Rotating spinner next to the progress percentage — see the template's
    // own comment on why it exists (some phases hold at a flat progress%
    // for a while and would otherwise look frozen). Shown for the whole
    // duration a build/restore might still be running; hidden the moment
    // that stops being true (done, a real error, or a suspected stall).
    function setBuildSpinnerVisible(visible) {
        var spinner = document.getElementById('deployguard-build-spinner');
        if (spinner) { spinner.style.display = visible ? '' : 'none'; }
    }

    function showConfig() {
        document.querySelector('.deployguard-config-panel').style.display = '';
        document.getElementById('deployguard-results-panel').style.display = 'none';
        document.getElementById('deployguard-progress-panel').style.display = 'none';
        setScanButtonsDisabled(false);
        setModeRadiosDisabled(false);
        scrollToPanelTop();
    }

    // ── Wizard mode ──────────────────────────────────────────────────

    function enterWizardMode() {
        wizardMode = true;
        document.getElementById('deployguard-app').classList.add('deployguard-wizard');
        document.getElementById('deployguard-btn-toggle-wizard').textContent = S.singlePageViewButton;
        goToWizardStep(wizardStep);
    }

    function exitWizardMode() {
        wizardMode = false;
        document.getElementById('deployguard-app').classList.remove('deployguard-wizard');
        document.getElementById('deployguard-btn-toggle-wizard').textContent = S.stepByStepWizardButton;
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
        function no()      { return '<span style="color:#a7aaad"><em>' + S.notIncluded + '</em></span>'; }
        function none()    { return '<span style="color:#d63638"><em>' + S.noneSelected + '</em></span>'; }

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
                            name = S.pagesWithNames(pageNames.join(', '));
                        }
                    }
                }
                return name;
            });
            html += row(S.labelContent, yes(typeNames.join(', ')));
        } else {
            html += row(S.labelContent, none());
        }

        // Navigation
        html += row(S.labelNavigation, document.getElementById('deployguard-include-menus').checked ? yes(S.navigationMenusValue) : no());

        // Media — "related" is the only mode Selective Deploy supports now
        // (a whole-library export is the dedicated Media Files export type).
        var mediaChecked = document.getElementById('deployguard-include-media').checked;
        html += row(S.labelMedia, mediaChecked ? yes(S.filesForSelectedPostsOnly) : no());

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
                    var row = el.closest('.deployguard-list-row');
                    var strong = row ? row.querySelector('strong') : null;
                    return strong ? strong.textContent.trim() : el.value;
                });
                filesArr.push(themeNames.length ? S.themeFilesWithNames(themeNames.join(', ')) : S.themeFilesNoneSelected);
            } else {
                filesArr.push(S.themeFilesAllThemes);
            }
        }
        if (pluginsChecked) {
            // Mirrors the theme block above — wporg has no #deployguard-plugin-file-picker
            // at all (see its DG_UPSELL block), so "all plugins" is the correct
            // reading of an absent picker there, same reasoning as themes.
            if (document.getElementById('deployguard-plugin-file-picker')) {
                var pluginEls = Array.from(document.querySelectorAll('.deployguard-plugin-file-slug:checked'));
                var pluginNames = pluginEls.map(function (el) {
                    var row2 = el.closest('.deployguard-list-row');
                    var strong2 = row2 ? row2.querySelector('strong') : null;
                    return strong2 ? strong2.textContent.trim() : el.value;
                });
                filesArr.push(pluginNames.length ? S.pluginFilesWithNames(pluginNames.join(', ')) : S.pluginFilesNoneSelected);
            } else {
                filesArr.push(S.pluginFilesAllPlugins);
            }
        }
        html += row(S.labelFiles, filesArr.length ? yes(filesArr.join(', ')) : no());

        // Settings
        var optEls = Array.from(document.querySelectorAll('.deployguard-option-group:checked'));
        if (optEls.length) {
            var groupNames = optEls.map(function (el) {
                var container = el.closest('tr') || el.closest('label');
                var strong = container ? container.querySelector('strong') : null;
                return strong ? strong.textContent.trim() : el.value;
            });
            html += row(S.labelSettings, yes(groupNames.join(', ')));
        } else {
            html += row(S.labelSettings, no());
        }

        // Excluded Extensions — reused from gatherExcludeExtensions() (also used at
        // submission time) so this can never disagree with what's actually sent.
        var excludedExts = gatherExcludeExtensions();
        html += row(S.labelExcludedExtensions, excludedExts.length
            ? yes(excludedExts.map(function (e) { return '.' + e; }).join(', '))
            : '<span style="color:#a7aaad"><em>' + S.none + '</em></span>');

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
                  + '<p>' + S.selectAtLeastOneToExport + '</p></div>';
        }
        document.getElementById('deployguard-wizard-summary').innerHTML = html;
    }

    // Wizard toggle button
    document.getElementById('deployguard-btn-toggle-wizard').addEventListener('click', function () {
        if (wizardMode) { exitWizardMode(); } else { enterWizardMode(); }
    });

    // "Show detailed log" toggle for THIS job only (see SettingsAdmin::
    // ajaxToggleVerbose()) — a temporary override stored in this job's own
    // ExportState, never the persisted Verbose Logging setting. Only
    // meaningful while a job is actually running (the checkbox itself only
    // exists in the Progress panel), so it's a no-op if jobId isn't set yet.
    // Reverts the checkbox on failure so it never shows a state that wasn't
    // actually saved.
    var verboseToggle = document.getElementById('deployguard-verbose-toggle');
    if (verboseToggle) {
        verboseToggle.addEventListener('change', function () {
            var checkbox = this;
            var enabled  = checkbox.checked;
            if (!jobId) {
                checkbox.checked = !enabled;
                return;
            }
            ajax('deployguard_toggle_verbose', { enabled: enabled ? '1' : '', job_id: jobId, job_type: 'export' }, function () {
                // no-op on success — checkbox already reflects the new state
            }, function (err) {
                checkbox.checked = !enabled;
                showError(S.verboseToggleFailedError(err));
            });
        });
    }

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

    // ── Start another export (progress panel, after a completed build) ─
    // A full reload rather than showConfig() — there's no in-page state
    // sync back from a completed job (jobId/jobActive/verbose-log-hidden
    // etc.), and a completed export may have advanced the Tracking Deploy
    // baseline (see DeployTracker::updateAfterExport()), so the config
    // panel needs a fresh server render to reflect that, not the stale
    // deployguard.deploy_changes this page loaded with.
    var startAnotherBtn = document.getElementById('deployguard-btn-start-another');
    if (startAnotherBtn) {
        startAnotherBtn.addEventListener('click', function () {
            window.location.reload();
        });
    }

    // ── Media mode show/hide ─────────────────────────────────────────

    document.getElementById('deployguard-include-media').addEventListener('change', function () {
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

    // ── Plugin Files picker show/hide ───────────────────────────────────

    document.getElementById('deployguard-include-plugins').addEventListener('change', function () {
        // Null-checked: #deployguard-plugin-file-picker doesn't exist at all in
        // the wporg build (its whole DG_UPSELL block is stripped), same as the
        // theme picker above.
        var picker = document.getElementById('deployguard-plugin-file-picker');
        if (picker) { picker.style.display = this.checked ? '' : 'none'; }
        // "Include Plugin Files" (WordPress.org fetch-instead-of-bundle) only
        // makes sense when plugins are actually part of this export at all.
        // Null-checked: this whole wrap doesn't exist at all in the wporg
        // build (its own DG_UPSELL block is stripped), same as the picker above.
        var repoWrap = document.getElementById('deployguard-selective-plugin-repo-wrap');
        if (repoWrap) { repoWrap.style.display = this.checked ? '' : 'none'; }
    });

    // ── Page picker show/hide ─────────────────────────────────────────
    //
    // The picker itself stays collapsed by default even once Pages is ticked —
    // it only opens via the "Select specific pages…" toggle button next to the
    // checkbox, rather than unconditionally dropping a big table into the step
    // the moment Pages is checked. The toggle button itself is only shown while
    // Pages is checked (picking specific pages makes no sense otherwise), and
    // unchecking Pages collapses the picker back down.

    var deployguardPageTypeCheckbox = document.querySelector('.deployguard-post-type[value="page"]');
    var deployguardTogglePagePicker = document.getElementById('deployguard-toggle-page-picker');

    function deployguardSetPagePickerOpen(open) {
        // Null-checked: neither element exists at all in the wporg build (their
        // whole DG_UPSELL blocks are stripped), so this must stay a no-op there
        // rather than throw on a missing element.
        var picker = document.getElementById('deployguard-page-picker');
        if (picker) { picker.style.display = open ? '' : 'none'; }
        if (deployguardTogglePagePicker) {
            deployguardTogglePagePicker.textContent = open ? S.hideSpecificPages : S.selectSpecificPages;
        }
    }

    if (deployguardPageTypeCheckbox) {
        deployguardPageTypeCheckbox.addEventListener('change', function () {
            if (deployguardTogglePagePicker) { deployguardTogglePagePicker.style.display = this.checked ? '' : 'none'; }
            if (!this.checked) { deployguardSetPagePickerOpen(false); }
        });
    }

    if (deployguardTogglePagePicker) {
        deployguardTogglePagePicker.addEventListener('click', function () {
            var picker = document.getElementById('deployguard-page-picker');
            var isOpen = !!picker && picker.style.display !== 'none';
            deployguardSetPagePickerOpen(!isOpen);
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
            // Force the picker open (it stays collapsed by default even once Pages is
            // checked) so the user can actually see which pages this button just ticked,
            // rather than the change happening invisibly behind a collapsed toggle.
            deployguardSetPagePickerOpen(true);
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

    // ── Changes banner ("what's changed since last deploy") ────────────
    // See DeployTracker (PHP) for what computes window.deployguard.deploy_changes
    // and what advances it (a successful Selective Deploy export, automatically —
    // no separate confirmation step). This section only reads that data and
    // offers a one-click auto-fill; it never writes to the tracker itself.

    // Settings-group label/short_description/description text is read from
    // window.deployguard.option_groups_info, localized directly from
    // OptionsWhitelist::getGroups() (see AdminMenu.php) — not duplicated by
    // hand in this file, so it can never drift out of sync with what
    // Selective Deploy's PHP-rendered Step 4/5 tooltips show.

    // Populated only by applyChangesSelection() ("Select these"), Pro only —
    // read by gatherJob() above. Reset on every re-render so a stale selection
    // from a previous banner state can never linger into a later export.
    var deployguardNarrowPostIds     = {};
    var deployguardNarrowOptionNames = [];

    function deployguardWireUndoTracking() {
        var btn = document.getElementById('deployguard-undo-tracking');
        if (!btn) { return; }
        btn.addEventListener('click', function () {
            if (!window.confirm(S.undoTrackingConfirm)) { return; }
            ajax('deployguard_undo_deploy_tracking', {}, function (data) {
                deployguard.deploy_changes = data.changes;
                renderChangesBanner();
                // Both surfaces read the same deploy_changes object (see the
                // top of this section) — without also re-rendering the
                // Tracking Deploy panel here, an undo left it desynced from
                // the banner until a full page reload.
                renderTrackingDeployPanel();
            }, function (err) {
                window.alert(S.undoTrackingFailedError + ' ' + err);
            });
        });
    }

    // Which settings-group checkbox actually bundles a given hidden post type
    // into a real export — must stay in sync with DeployTracker::
    // autoBundledPostTypes() (PHP). Returns null for anything not auto-bundled
    // (i.e. a genuine Post Types picker checkbox exists for it instead).
    function deployguardAutoBundleGroupForType(type) {
        if (type.indexOf('et_') === 0) { return 'divi'; }
        if (type === 'wp_global_styles') { return 'theme_settings'; }
        if (type.indexOf('acf-') === 0) { return 'acf_config'; }
        return null;
    }

    function applyChangesSelection(changes) {
        deployguardNarrowPostIds     = {};
        deployguardNarrowOptionNames = [];

        changes.content.forEach(function (c) {
            var cb = document.querySelector('.deployguard-post-type[value="' + c.type + '"]');
            if (cb && !cb.checked) {
                cb.checked = true;
                cb.dispatchEvent(new Event('change'));
            }

            // Hidden auto-bundled types (Divi's et_ templates, wp_global_styles,
            // ACF/SCF's own post types — see DeployTracker::autoBundledPostTypes())
            // have no Post Types picker checkbox at all (cb is null above) — they
            // only actually travel with a real export once their triggering
            // settings group is ticked (ExportManager::resolveDiviTemplatePostTypes()/
            // resolveGlobalStylesPostType()/resolveAcfConfigPostTypes()). Tick that
            // group's checkbox too, even when changes.settings didn't separately
            // flag it (a template's own content can change with no Divi *option*
            // value changing at all). Confirmed live: an edited Divi body template
            // alone left nothing selected for export, since narrowing a type that
            // was never actually in the job's post_types is a no-op.
            if (!cb) {
                var bundleGroup = deployguardAutoBundleGroupForType(c.type);
                if (bundleGroup) {
                    var bundleGroupCb = document.querySelector('.deployguard-option-group[value="' + bundleGroup + '"]');
                    if (bundleGroupCb && !bundleGroupCb.checked) {
                        bundleGroupCb.checked = true;
                        bundleGroupCb.dispatchEvent(new Event('change'));
                    }
                }
            }

            if (c.type === 'page') {
                // Pages already have a real picker — same pattern the "Include
                // these pages" button (checkMenuPageCoverage()) already uses:
                // open it, start from nothing, check only the changed ones.
                var picker = document.getElementById('deployguard-page-picker');
                if (picker && c.items && c.items.length) {
                    deployguardSetPagePickerOpen(true);
                    document.querySelectorAll('.deployguard-page-id').forEach(function (pcb) { pcb.checked = false; });
                    c.items.forEach(function (item) {
                        document.querySelectorAll('.deployguard-page-id[value="' + item.id + '"]').forEach(function (pcb) { pcb.checked = true; });
                    });
                }
            } else if (deployguardIsPro && c.items && c.items.length) {
                // No picker UI for this type — narrow invisibly via the hidden
                // job field (Pro only; ExportAjax zeroes this for Free/wporg
                // regardless, but skip building it client-side too).
                deployguardNarrowPostIds[c.type] = c.items.map(function (item) { return item.id; });
            }
        });

        // Decoupled from changes.media_count on purpose — that's a site-wide
        // "did any attachment get added" signal, independent of whether the
        // posts just selected above actually reference any media at all. This
        // checkbox (default checked, rendered by renderChangesBanner()) is
        // what actually decides whether to pull in related media, so it still
        // works when only post types changed and media_count is 0.
        // Only fires when the checkbox actually exists AND is checked — it's
        // only rendered when changes.content.length (see renderChangesBanner()),
        // so a plugins/themes/settings-only change (no content changed) must
        // NOT fall through to "select related media": there's nothing to
        // relate media to, and an absent checkbox is not an implicit yes.
        var includeRelatedMediaCb = document.getElementById('deployguard-changes-include-related-media');
        if (includeRelatedMediaCb && includeRelatedMediaCb.checked) {
            var mediaCb = document.getElementById('deployguard-include-media');
            if (mediaCb && !mediaCb.checked) {
                mediaCb.checked = true;
                mediaCb.dispatchEvent(new Event('change'));
            }
        }

        if (changes.plugins && changes.plugins.length) {
            var pluginCb = document.getElementById('deployguard-include-plugins');
            if (pluginCb && !pluginCb.checked) {
                pluginCb.checked = true;
                pluginCb.dispatchEvent(new Event('change'));
            }
            // Narrow to just the specific changed plugin(s) when the per-plugin
            // picker is actually usable (Pro) — same reasoning as the theme
            // block below.
            if (deployguardIsPro) {
                document.querySelectorAll('.deployguard-plugin-file-slug').forEach(function (cb) {
                    cb.checked = changes.plugins.indexOf(cb.value) !== -1;
                });
            }
        }

        if (changes.themes && changes.themes.length) {
            var themeCb = document.getElementById('deployguard-include-themes');
            if (themeCb && !themeCb.checked) {
                themeCb.checked = true;
                themeCb.dispatchEvent(new Event('change'));
            }
            // Narrow to just the specific changed theme(s) when the per-theme
            // picker is actually usable (Pro) — Free's picker is always every
            // theme checked+disabled, so there's nothing to narrow there.
            if (deployguardIsPro) {
                document.querySelectorAll('.deployguard-theme-slug').forEach(function (cb) {
                    cb.checked = changes.themes.indexOf(cb.value) !== -1;
                });
            }
        }

        if (changes.menu_changed) {
            var menuCb = document.getElementById('deployguard-include-menus');
            if (menuCb && !menuCb.checked) {
                menuCb.checked = true;
                menuCb.dispatchEvent(new Event('change'));
            }
        }

        Object.keys(changes.settings || {}).forEach(function (slug) {
            var groupCb = document.querySelector('.deployguard-option-group[value="' + slug + '"]');
            if (groupCb && !groupCb.checked) {
                groupCb.checked = true;
                groupCb.dispatchEvent(new Event('change'));
            }
            if (deployguardIsPro) {
                deployguardNarrowOptionNames = deployguardNarrowOptionNames.concat(changes.settings[slug]);
            }
        });

        checkMenuPageCoverage();
        autoUpdatePackageName();
    }

    function renderChangesBanner() {
        var target = document.getElementById('deployguard-changes-banner');
        if (!target) { return; }

        var changes = (window.deployguard && deployguard.deploy_changes) || null;
        if (!changes || changes.enabled === false) { target.innerHTML = ''; return; }

        if (!changes.has_tracker) {
            target.innerHTML = '<div class="notice notice-info inline"><p>' + escHtml(S.changesFirstRun) + '</p></div>';
            return;
        }

        var parts = [];
        changes.content.forEach(function (c) {
            parts.push(c.count + ' ' + c.label.toLowerCase() + ' changed');
        });
        if (changes.media_count > 0) { parts.push(S.changesMediaLabel(changes.media_count)); }
        if (changes.menu_changed)    { parts.push(S.changesMenuLabel); }
        if (changes.plugins && changes.plugins.length) { parts.push(S.changesPluginsLabel(changes.plugins.length)); }
        if (changes.themes && changes.themes.length)   { parts.push(S.changesThemesLabel(changes.themes.length)); }
        Object.keys(changes.settings || {}).forEach(function (slug) {
            var groupsInfo = (window.deployguard && deployguard.option_groups_info) || {};
            var label = (groupsInfo[slug] && groupsInfo[slug].label) || slug;
            parts.push(label + ' changed');
        });

        var undoHtml = changes.has_previous
            ? ' <button type="button" id="deployguard-undo-tracking" class="button-link">' + escHtml(S.undoTrackingUpdate) + '</button>'
            : '';

        // Nothing changed — hide the banner entirely rather than showing an
        // empty "nothing appears to have changed" notice.
        if (!parts.length) {
            target.innerHTML = '';
            return;
        }

        // Only meaningful when there's actual content changed to relate media
        // to — shown regardless of changes.media_count (see
        // applyChangesSelection()'s docblock for why those two are
        // deliberately independent signals).
        var relatedMediaCbHtml = changes.content.length
            ? '<label style="font-weight:normal;margin-left:8px"><input type="checkbox" id="deployguard-changes-include-related-media" checked /> ' + escHtml(S.includeRelatedMediaLabel) + '</label>'
            : '';

        target.innerHTML = '<div class="notice notice-info inline"><p><strong>' + escHtml(S.changesSinceLastDeploy) + '</strong> '
            + escHtml(parts.join(' · ')) + '. '
            + '<button type="button" id="deployguard-select-changes" class="button button-small">' + escHtml(S.selectTheseChanges) + '</button>'
            + relatedMediaCbHtml
            + undoHtml
            + '</p></div>';

        document.getElementById('deployguard-select-changes').addEventListener('click', function () {
            applyChangesSelection(changes);
        });
        deployguardWireUndoTracking();
    }

    renderChangesBanner();

    // Package-name defaults for every mode whose name is a single computed
    // value (not Selective's selection-derived one — see generatePackageName()/
    // nameManuallySet further down, which stay as-is) are wired via the shared
    // wirePackageNameField() helper — see its own docblock for why sessionStorage,
    // not localStorage, is what makes these correctly "sandboxed to tabs".
    var deployguardDomainRoot = (window.deployguard && deployguard.domain_root) || 'site';
    wirePackageNameField('deployguard-package-name-tracking', 'deployguard_pkgname_tracking', deployguardDomainRoot + '-tracked');

    // ── Tracking Deploy — single-screen panel driven entirely by deploy_changes ──
    // Null-checked throughout: the panel doesn't exist at all on Free/wporg.

    function renderTrackingDeploySummary(changes) {
        var target = document.getElementById('deployguard-tracking-summary');
        if (!target) { return; }

        if (!changes || changes.enabled === false) {
            target.innerHTML = '<p class="description">' + escHtml(S.trackingUnavailable) + '</p>';
            return;
        }
        if (!changes.has_tracker) {
            target.innerHTML = '<div class="notice notice-info inline"><p>' + escHtml(S.changesFirstRun) + '</p></div>';
            return;
        }

        var resetSelectedHtml = '<button type="button" id="deployguard-tracking-reset-selected" class="button button-small">' + escHtml(S.resetSelectedButton) + '</button>';

        var hasAnyChange = changes.content.length > 0 || changes.media_count > 0 || changes.menu_changed
            || Object.keys(changes.settings || {}).length > 0
            || (changes.plugins && changes.plugins.length > 0) || (changes.themes && changes.themes.length > 0);

        if (!hasAnyChange) {
            target.innerHTML = '<div class="notice notice-info inline"><p>' + escHtml(S.changesNothingChanged) + '</p></div>';
        } else {
            target.innerHTML = '<p><strong>' + escHtml(S.changesSinceLastDeploy) + '</strong></p><p>' + resetSelectedHtml + '</p>';
        }
    }

    // "Reset Current Export Baseline" lives below the changed-items list (see
    // #deployguard-tracking-reset-baseline in wizard.php) rather than in the
    // summary above it, with a short explanation of what it actually does.
    function renderTrackingResetBaseline(changes) {
        var target = document.getElementById('deployguard-tracking-reset-baseline');
        if (!target) { return; }
        if (!changes || changes.enabled === false) {
            target.innerHTML = '';
            return;
        }
        target.innerHTML = '<p class="description">' + escHtml(S.resetBaselineExplanation) + '</p>'
            + '<button type="button" id="deployguard-tracking-reset-all" class="button button-small">' + escHtml(S.resetBaselineButton) + '</button>';
    }

    function trackingTooltip(text) {
        return '<span class="deployguard-tooltip-wrap">'
            + '<span class="dashicons dashicons-editor-help deployguard-tooltip-icon" tabindex="0" aria-label="' + escHtml(S.tooltipMoreInfo) + '"></span>'
            + '<span class="deployguard-tooltip-text">' + escHtml(text) + '</span>'
            + '</span>';
    }

    /**
     * A native <details>/<summary> disclosure listing which plugins/themes
     * a "N plugins changed"/"N themes changed" count actually refers to —
     * needs no custom JS toggle logic or open/closed state tracking, and is
     * keyboard-accessible by default. $names is the slug=>display-Name map
     * DeployTracker::computeChanges() adds alongside 'plugins'/'themes'
     * specifically for this (see its own docblock note on why 'plugins'/
     * 'themes' themselves stay plain slug arrays) — falls back to the bare
     * slug if a name is somehow missing.
     */
    function renderRevealableSlugList(slugs, names) {
        if (!slugs || !slugs.length) { return ''; }
        names = names || {};
        var items = slugs.map(function (slug) {
            return '<li>' + escHtml(names[slug] || slug) + '</li>';
        }).join('');
        return '<details style="display:inline-block;margin-left:8px;vertical-align:top">'
            + '<summary style="cursor:pointer;color:#787c82;font-size:12px">' + escHtml(S.showChangedListLabel) + '</summary>'
            + '<ul style="margin:4px 0 8px 18px">' + items + '</ul>'
            + '</details>';
    }

    function renderTrackingDeployItems(changes) {
        var target = document.getElementById('deployguard-tracking-items');
        if (!target) { return; }

        if (!changes || changes.enabled === false || !changes.has_tracker) {
            target.innerHTML = '';
            return;
        }

        var html = '';

        changes.content.forEach(function (c) {
            if (c.type === 'page') {
                html += '<p class="deployguard-option-section">' + escHtml(S.trackingPagesHeading(c.count)) + '</p>';
                html += '<div style="max-height:220px;overflow-y:auto;max-width:480px;margin-bottom:14px;border:1px solid #dcdcde;padding:6px 10px">';
                c.items.forEach(function (item) {
                    html += '<label style="display:block;padding:2px 0">'
                        + '<input type="checkbox" class="deployguard-tracking-page" value="' + escHtml(String(item.id)) + '" checked /> '
                        + escHtml(item.title || S.noTitle)
                        + '</label>';
                });
                html += '</div>';
            } else {
                html += '<label style="display:block;margin-bottom:8px">'
                    + '<input type="checkbox" class="deployguard-tracking-type" data-type="' + escHtml(c.type) + '" checked /> '
                    + escHtml(S.trackingTypeChanged(c.count, c.label))
                    + '</label>';
            }
        });

        if (changes.media_count > 0) {
            html += '<label style="display:block;margin-bottom:8px">'
                + '<input type="checkbox" class="deployguard-tracking-media" checked /> '
                + escHtml(S.changesMediaLabel(changes.media_count))
                + '</label>';
        }

        if (changes.menu_changed) {
            html += '<label style="display:block;margin-bottom:8px">'
                + '<input type="checkbox" class="deployguard-tracking-menu" checked /> '
                + escHtml(S.changesMenuLabel)
                + '</label>';
        }

        if (changes.plugins && changes.plugins.length) {
            html += '<div style="margin-bottom:8px">'
                + '<label>'
                + '<input type="checkbox" class="deployguard-tracking-plugins" checked /> '
                + escHtml(S.changesPluginsLabel(changes.plugins.length))
                + '</label>'
                + renderRevealableSlugList(changes.plugins, changes.plugin_names)
                + '<div id="deployguard-tracking-plugin-repo-wrap" style="margin:6px 0 0 24px">'
                + '<label>'
                + '<input type="checkbox" id="deployguard-tracking-include-plugin-files"' + (deployguardIsPro ? '' : ' checked disabled') + '> '
                + escHtml(S.trackingIncludePluginFilesLabel)
                + '</label>'
                + '<p class="description" style="margin:2px 0 0 24px">' + escHtml(S.trackingIncludePluginFilesDesc) + '</p>'
                + (deployguardIsPro ? '' : '<p class="description" style="margin:2px 0 0 24px">' + escHtml(S.trackingIncludePluginFilesProNotice) + '</p>')
                + '</div>'
                + '</div>';
        }

        if (changes.themes && changes.themes.length) {
            html += '<div style="margin-bottom:8px">'
                + '<label>'
                + '<input type="checkbox" class="deployguard-tracking-themes" checked /> '
                + escHtml(S.changesThemesLabel(changes.themes.length))
                + '</label>'
                + renderRevealableSlugList(changes.themes, changes.theme_names)
                + '</div>';
        }

        var groupsInfoForSettings = (window.deployguard && deployguard.option_groups_info) || {};
        Object.keys(changes.settings || {}).forEach(function (slug) {
            var info = groupsInfoForSettings[slug] || { label: slug, short_description: '', description: '' };
            html += '<label style="display:block">'
                + '<input type="checkbox" class="deployguard-tracking-settings" data-group="' + escHtml(slug) + '" checked /> '
                + '<strong>' + escHtml(S.trackingSettingsChanged(info.label)) + '</strong>'
                + '</label>'
                + '<p class="description" style="margin:2px 0 10px 24px">' + escHtml(info.short_description) + ' ' + trackingTooltip(info.description) + '</p>';
        });

        target.innerHTML = html;

        // "Include Plugin Files" only makes sense while plugins are actually
        // part of this deploy at all — same nesting/toggle idea as Selective
        // Deploy's own #deployguard-selective-plugin-repo-wrap.
        var trackingPluginsCb = target.querySelector('.deployguard-tracking-plugins');
        var trackingRepoWrap  = document.getElementById('deployguard-tracking-plugin-repo-wrap');
        if (trackingPluginsCb && trackingRepoWrap) {
            trackingRepoWrap.style.display = trackingPluginsCb.checked ? '' : 'none';
            trackingPluginsCb.addEventListener('change', function () {
                trackingRepoWrap.style.display = this.checked ? '' : 'none';
            });
        }
    }

    function deployguardWireTrackingResetButtons() {
        // Reloading (rather than patching deployguard.deploy_changes in place
        // and re-rendering) makes a successful reset unambiguous — the whole
        // page re-fetches from the server, so there's no risk of the visible
        // panel looking unchanged/stale even though the reset did apply.
        var resetAllBtn = document.getElementById('deployguard-tracking-reset-all');
        if (resetAllBtn) {
            resetAllBtn.addEventListener('click', function () {
                if (!window.confirm(S.resetBaselineConfirm)) { return; }
                ajax('deployguard_reset_deploy_baseline', {}, function () {
                    window.location.reload();
                }, function (err) { window.alert(S.resetBaselineFailedError + ' ' + err); });
            });
        }
        var resetSelectedBtn = document.getElementById('deployguard-tracking-reset-selected');
        if (resetSelectedBtn) {
            resetSelectedBtn.addEventListener('click', function () {
                if (!window.confirm(S.resetSelectedConfirm)) { return; }
                var job = gatherTrackingJob();
                ajax('deployguard_reset_deploy_baseline_selected', job, function () {
                    window.location.reload();
                }, function (err) { window.alert(S.resetBaselineFailedError + ' ' + err); });
            });
        }
    }

    function renderTrackingDeployPanel() {
        var changes = (window.deployguard && deployguard.deploy_changes) || null;
        renderTrackingDeploySummary(changes);
        renderTrackingDeployItems(changes);
        renderTrackingResetBaseline(changes);
        deployguardWireTrackingResetButtons();
    }

    function gatherTrackingJob() {
        var changes = (window.deployguard && deployguard.deploy_changes) || null;
        var post_types        = [];
        var page_ids          = [];
        var narrow_post_ids   = {};
        var option_groups     = [];
        var options_keys      = [];

        if (changes && changes.content) {
            changes.content.forEach(function (c) {
                if (c.type === 'page') {
                    var checkedIds = Array.from(document.querySelectorAll('.deployguard-tracking-page:checked'))
                        .map(function (el) { return parseInt(el.value, 10); });
                    if (checkedIds.length) {
                        post_types.push('page');
                        page_ids = checkedIds;
                    }
                } else {
                    var cb = document.querySelector('.deployguard-tracking-type[data-type="' + c.type + '"]');
                    if (cb && cb.checked) {
                        post_types.push(c.type);
                        narrow_post_ids[c.type] = (c.items || []).map(function (item) { return item.id; });
                    }
                }
            });
        }

        var mediaChecked   = !!document.querySelector('.deployguard-tracking-media:checked');
        var menuChecked    = !!document.querySelector('.deployguard-tracking-menu:checked');
        var pluginsChecked = !!document.querySelector('.deployguard-tracking-plugins:checked');
        var themesChecked  = !!document.querySelector('.deployguard-tracking-themes:checked');
        // Same shared include_plugin_files field/off-by-default polarity as
        // Selective Deploy's own checkbox — no version-mode UI here either,
        // for the same reason (see ExportManager::init()'s comment): a
        // Tracking Deploy always wants the exact version currently running
        // here, so its settings match what's actually installed.
        var trackingIncludePluginFilesCb = document.getElementById('deployguard-tracking-include-plugin-files');
        var includePluginFilesChecked    = pluginsChecked && !!(trackingIncludePluginFilesCb && trackingIncludePluginFilesCb.checked);
        var themeSlugs     = (themesChecked && changes && changes.themes) ? changes.themes : [];
        var pluginSlugs    = (pluginsChecked && changes && changes.plugins) ? changes.plugins : [];

        if (changes && changes.settings) {
            Object.keys(changes.settings).forEach(function (slug) {
                var cb = document.querySelector('.deployguard-tracking-settings[data-group="' + slug + '"]');
                if (cb && cb.checked) {
                    option_groups.push(slug);
                    options_keys = options_keys.concat(changes.settings[slug]);
                }
            });
        }

        var nameEl = document.getElementById('deployguard-package-name-tracking');

        return {
            post_types:           post_types,
            page_ids:             page_ids,
            narrow_post_ids_json: JSON.stringify(narrow_post_ids),
            options_keys:         options_keys,
            include_menus:        menuChecked ? '1' : '',
            include_media:        mediaChecked ? '1' : '',
            media_mode:           'related',
            include_plugins:      pluginsChecked ? '1' : '',
            include_plugin_files: includePluginFilesChecked ? '1' : '',
            include_themes:       themesChecked ? '1' : '',
            theme_slugs:          themeSlugs,
            plugin_slugs:         pluginSlugs,
            package_name:         nameEl ? nameEl.value.trim() : '',
            option_groups:        option_groups,
            exclude_extensions:   [],
            tracking:             '1'
        };
    }

    renderTrackingDeployPanel();





    // ── Mode toggle (tracking / selective / full / plugin / theme) ─────

    // The config panel's own <h2> just names whichever mode is active, reusing
    // the text already rendered in that radio's own <strong> label rather than
    // duplicating it into a second string.
    function updateModeHeading() {
        var heading = document.getElementById('deployguard-mode-heading');
        if (!heading) { return; }
        var checked = document.querySelector('input[name="deployguard_mode"]:checked');
        var label   = checked ? checked.closest('label').querySelector('strong') : null;
        heading.textContent = label ? label.textContent : '';
    }

    function syncModePanels() {
        var mode     = getMode();
        var full     = (mode === 'full_backup');
        var plugin   = (mode === 'plugin_backup');
        var theme    = (mode === 'theme_backup');
        var media    = (mode === 'media_backup');
        var tracking = (mode === 'tracking');
        var dedicated = full || plugin || theme || media || tracking;

        updateModeHeading();

        // Exit wizard mode when switching to a dedicated mode (no step wizard
        // for backups, and Tracking Deploy is deliberately a single flat screen).
        if (dedicated && wizardMode) { exitWizardMode(); }

        document.getElementById('deployguard-btn-toggle-wizard').style.display = dedicated ? 'none' : '';

        document.getElementById('deployguard-selective-opts').style.display   = !dedicated ? '' : 'none';
        document.getElementById('deployguard-full-opts').style.display        = full   ? '' : 'none';
        document.getElementById('deployguard-plugin-opts').style.display      = plugin ? '' : 'none';
        document.getElementById('deployguard-theme-backup-opts').style.display = theme  ? '' : 'none';
        document.getElementById('deployguard-media-opts').style.display       = media  ? '' : 'none';
        // Null-checked: #deployguard-tracking-opts doesn't exist at all on
        // Free/wporg (its whole DG_UPSELL block is stripped/never rendered).
        var trackingPanel = document.getElementById('deployguard-tracking-opts');
        if (trackingPanel) { trackingPanel.style.display = tracking ? '' : 'none'; }

        if (full) { loadFolderGrid(); applyDatabaseOnlyVisibility(); }
    }

    document.querySelectorAll('input[name="deployguard_mode"]').forEach(function (radio) {
        radio.addEventListener('change', syncModePanels);
    });

    // Which radio starts checked is conditional (Tracking Deploy for Pro,
    // Selective Deploy otherwise) — browsers don't fire 'change' for a radio
    // that's already checked on page load, so the panels must be explicitly
    // synced once here rather than relying on static display:none in the HTML
    // to happen to match whichever radio PHP marked checked.
    syncModePanels();

    /**
     * Database Only hides every Full Backup option that only applies to file
     * export (Include Core / Exclude Folders / Exclude Extensions — see the
     * .deployguard-full-file-row rows in templates/export/wizard.php) and swaps
     * the warning notice to one that doesn't mention files. Purely a client-side
     * reflection — the actual file-export skip is server-side (ExportManager's
     * tickFullSqlTable(), gated on ExportJob::$database_only).
     */
    function applyDatabaseOnlyVisibility() {
        var dbOnlyCb = document.getElementById('deployguard-database-only');
        if (!dbOnlyCb) { return; }
        var dbOnly = dbOnlyCb.checked;
        document.querySelectorAll('.deployguard-full-file-row').forEach(function (row) {
            row.style.display = dbOnly ? 'none' : '';
        });
        // Null-checked like trackingPanel above — a 'change' event landing on a
        // mode radio while this markup isn't (yet, or no longer) in the DOM
        // (e.g. a browser restoring form state into a page whose Full Backup
        // panel hasn't rendered, such as mid-navigation or a cached/partial
        // page load) previously threw here and, since this runs from the
        // radio's own 'change' listener, silently aborted for good reason to
        // suspect it could also derail whatever else that listener call was
        // part of — confirmed via a real report where an export stalled with
        // this exact TypeError in the console.
        var filesWarning = document.getElementById('deployguard-full-warning-files');
        var dbOnlyWarning = document.getElementById('deployguard-full-warning-db-only');
        if (filesWarning)  { filesWarning.style.display  = dbOnly ? 'none' : ''; }
        if (dbOnlyWarning) { dbOnlyWarning.style.display = dbOnly ? '' : 'none'; }
    }

    document.getElementById('deployguard-database-only').addEventListener('change', function () {
        applyDatabaseOnlyVisibility();

        // Reflects the choice directly in the export's own filename, so a
        // database-only package is distinguishable from a full file+DB
        // backup at a glance without opening it.
        var nameInput = document.getElementById('deployguard-package-name-full');
        // An empty field isn't "no name" here — the placeholder text is just a
        // hint, and the server auto-generates a real domain-rooted name
        // (dg-{domain}-full-backup-{timestamp}) when it's left blank. Appending
        // '-db' straight onto an empty string produced a literal "-db" package
        // name instead of the intended root-name-plus-suffix. Fill in the same
        // domain-rooted base the server would use before appending the suffix.
        if (nameInput.value === '') {
            var domainRoot = (window.deployguard && deployguard.domain_root) || 'site';
            nameInput.value = 'dg-' + domainRoot + '-full-backup';
        }
        var hasSuffix = /-db$/.test(nameInput.value);
        if (this.checked && !hasSuffix) {
            nameInput.value += '-db';
        } else if (!this.checked && hasSuffix) {
            nameInput.value = nameInput.value.replace(/-db$/, '');
        }
        // Setting .value programmatically doesn't fire 'input' on its own —
        // dispatch it so wirePackageNameField()'s own listener persists this
        // change to sessionStorage the same way a hand-typed edit would.
        nameInput.dispatchEvent(new Event('input'));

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
            parts.push('media');
        }

        var optEls = Array.from(document.querySelectorAll('.deployguard-option-group:checked'));
        if (optEls.length === 1) {
            var groupShort = {
                'wordpress_settings': 'wp-settings',
                'theme_settings': 'theme-settings',
                'plugin_settings': 'plugin-settings',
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

    /**
     * Populates a package-name field with a real, editable default (never a
     * bare placeholder the user has to type into from scratch) and remembers
     * whatever's typed for the DURATION OF THIS TAB ONLY, via sessionStorage.
     *
     * Previously Tracking used localStorage and Full Backup used BOTH
     * localStorage (LS_KEY_FULL) and a site-wide server option
     * (deployguard_package_name_defaults, saved via ExportAjax::jobFromPost()'s
     * old save_name_default flag) — both are shared across every browser tab/
     * window of the same origin (localStorage) or literally every admin on the
     * whole site (the server option), so a name typed while running one export
     * in one tab would "bleed" into a completely different tab or a different
     * admin's session the next time that field loaded. sessionStorage is
     * scoped per-tab by the browser itself — a new tab always starts fresh —
     * which is what actually fixes that, while still letting a reload or
     * back-navigation within the SAME tab keep what was typed.
     *
     * Selective Deploy's own #deployguard-package-name field is NOT wired
     * through this — its name is derived fresh from the current selection via
     * generatePackageName()/autoUpdatePackageName() every time, not persisted
     * anywhere, so it was never exposed to this bleed in the first place.
     */
    function wirePackageNameField(inputId, storageKey, defaultName) {
        var input = document.getElementById(inputId);
        if (!input) { return; }

        var saved = null;
        try { saved = sessionStorage.getItem(storageKey); } catch (e) {}
        input.value = saved || defaultName;

        input.addEventListener('input', function () {
            try { sessionStorage.setItem(storageKey, input.value.trim()); } catch (e) {}
        });
    }

    wirePackageNameField('deployguard-package-name-full', 'deployguard_pkgname_full', 'dg-' + deployguardDomainRoot + '-full-backup');
    wirePackageNameField('deployguard-package-name-plugin', 'deployguard_pkgname_plugin', 'dg-' + deployguardDomainRoot + '-plugin-backup');
    wirePackageNameField('deployguard-package-name-theme', 'deployguard_pkgname_theme', 'dg-' + deployguardDomainRoot + '-theme-backup');

    // ── Ext-filter helpers ────────────────────────────────────────────

    function gatherExcludeExtensions() {
        // Selective and Full Backup each render their own copy of the
        // .deployguard-exclude-ext fieldset, and both stay in the DOM at all
        // times (mode switching only toggles display:none) — an unscoped
        // querySelectorAll would match both copies and double-count every
        // checked extension. Scope to the active mode's own fieldset wrapper,
        // same #deployguard-ext-filter / #deployguard-ext-filter-full pairing
        // the custom-ext field below already uses.
        var extWrapId = isFullBackup() ? 'deployguard-ext-filter-full' : 'deployguard-ext-filter';
        var extWrap = document.getElementById(extWrapId);
        var exts = extWrap
            ? Array.from(extWrap.querySelectorAll('.deployguard-exclude-ext:checked')).map(function (el) { return el.value; })
            : [];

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

    function gatherPluginFileSlugs() {
        return Array.from(document.querySelectorAll('.deployguard-plugin-file-slug:checked'))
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
        input.placeholder = S.excludeFolderPlaceholder;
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
    // renderFolderGrid()/folderPatternMatches(). deployguard-tmp isn't in this
    // list because it's never listed at all (filtered server-side in
    // ExportAjax::ajax_list_wp_dirs()). 'wp-content/' prefix matches the grid
    // picker's own path values (see ExportAjax::ajax_list_wp_dirs()) — these
    // must stay in sync or a fresh session's implicit defaults silently stop
    // pre-checking these entries. Entries may contain '*' wildcards (matched
    // by folderPatternMatches() against a listed folder's full path) for
    // patterns that don't correspond to one fixed name: '*cache*' catches
    // whichever cache-plugin-specific folder name a site happens to have
    // (wp-rocket-cache, w3tc-cache, ...), 'upgrade*' catches both WP's
    // pre-6.3 wp-content/upgrade and 6.3+'s upgrade-temp-backup. This is only
    // ever a DEFAULT pre-check decision, never how a choice is later saved/
    // restored — gatherExcludeFolders() always stores the literal checked
    // paths, not the pattern that happened to pre-check them.
    var DEFAULT_CHECKED_FOLDERS = [
        'wp-content/deployguard-packages',
        'wp-content/deployguard-imports',
        'wp-content/backups-dup-lite',
        'wp-content/*cache*',
        'wp-content/upgrade*'
    ];

    // Simple '*'-only glob match (no other special characters expected in a
    // folder name) — every other regex metacharacter is escaped literally
    // first so a folder name containing e.g. '.' or '+' can't be misread as
    // regex syntax.
    function folderPatternMatches(path, pattern) {
        if (pattern.indexOf('*') === -1) { return path === pattern; }
        var escaped = pattern.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*');
        return new RegExp('^' + escaped + '$').test(path);
    }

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

    /**
     * Fetches the live wp-content/root folder list and re-renders the
     * exclude-folders grid from it. Called on every switch to Full Backup
     * mode (syncModePanels()) AND, since a folder can be created/removed on
     * disk at any point during a long-lived page session, again right
     * before each Scan/Build actually runs (see their click handlers below)
     * — otherwise gatherExcludeFolders() would keep reading whatever
     * checkboxes were rendered at mode-switch time indefinitely, which is
     * exactly how stale entries (a deleted folder still offered, or a new
     * one never offered at all) crept in.
     *
     * Deliberately does NOT clear the grid before the request resolves: a
     * failed refresh must leave the previously-rendered checkboxes (and
     * their checked state) intact rather than silently wiping out whatever
     * the admin had already excluded, since gatherExcludeFolders() reads
     * those checkboxes directly. onComplete fires either way so a caller
     * gating a scan/build on this never blocks forever on a network hiccup.
     */
    function loadFolderGrid(onComplete) {
        var loading = document.getElementById('deployguard-folder-loading');
        loading.textContent   = S.scanningFolders;
        loading.style.display = '';
        ajax('deployguard_list_wp_dirs', {},
            function (data) {
                loading.style.display = 'none';
                renderFolderGrid(data.dirs || []);
                if (onComplete) { onComplete(); }
            },
            function () {
                loading.textContent = S.couldNotLoadFolderList;
                if (onComplete) { onComplete(); }
            }
        );
    }

    function renderFolderGrid(dirs) {
        lastFetchedDirs = dirs;
        var saved       = getSavedExcludedFolders();
        // Whether a save record exists at all — not whether it's non-empty.
        // An explicit "exclude nothing" choice saves as an empty array, which
        // must still be respected rather than treated as "never saved" and
        // reverted back to DEFAULT_CHECKED_FOLDERS.
        var hasSaved;
        try { hasSaved = localStorage.getItem(LS_KEY_FULL) !== null; } catch (e) { hasSaved = false; }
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
            if (hasSaved) { return saved.indexOf(path) !== -1; }
            return DEFAULT_CHECKED_FOLDERS.some(function (pattern) { return folderPatternMatches(path, pattern); });
        }

        // The wp-content section heading already says "wp-content/" (S.labelWpContent) —
        // repeating it on every single row read as "wp-content/ > wp-content/cache".
        // The checkbox's value stays the full path (gatherExcludeFolders()/isChecked()/
        // DEFAULT_CHECKED_FOLDERS all compare against that full value); this only
        // affects what's rendered next to it.
        function displayLabel(d) {
            return (d.section === 'wp-content' && d.path.indexOf('wp-content/') === 0)
                ? d.path.slice('wp-content/'.length)
                : d.path;
        }

        function section(label, list, hint) {
            if (!list.length) { return ''; }
            var s = '<p class="description" style="margin:0 0 5px"><strong>' + escHtml(label) + '</strong>'
                  + (hint ? ' <em>' + escHtml(hint) + '</em>' : '') + '</p>';
            s += '<div style="display:flex;flex-wrap:wrap;gap:4px 20px;margin-bottom:10px">';
            list.forEach(function (d) {
                var chk = isChecked(d.path) ? ' checked' : '';
                s += '<label style="min-width:150px"><input type="checkbox" class="deployguard-folder-checkbox" value="'
                   + escHtml(d.path) + '"' + chk + '> ' + escHtml(displayLabel(d)) + '</label>';
            });
            return s + '</div>';
        }

        contentGrid.innerHTML = section(S.labelWpContent, wpDirs);
        contentGrid.style.display = wpDirs.length ? '' : 'none';

        // Root-level folders (other than wp-admin/wp-includes, filtered above) are
        // always included in the backup by default and always excludable here,
        // regardless of Include Core.
        var rootHint = S.rootFolderHint;
        rootGrid.innerHTML = section(S.wpRootSectionLabel, rootDirs, rootHint);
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
                + '<td style="width:170px;padding:6px 12px 6px 0;color:#787c82;vertical-align:top;white-space:nowrap">' + escHtml(S.labelDatabase) + '</td>'
                + '<td style="padding:6px 0"><span style="color:#1d2327">&#10003; ' + escHtml(S.allTablesValue) + '</span></td>'
                + '</tr>'
                + '<tr>'
                + '<td style="width:170px;padding:6px 12px 6px 0;color:#787c82;vertical-align:top;white-space:nowrap">' + escHtml(S.labelFiles) + '</td>'
                + '<td style="padding:6px 0"><span style="color:#a7aaad"><em>' + escHtml(S.databaseOnlyFilesValue) + '</em></span></td>'
                + '</tr>'
                + '</table>';
        }

        var includeCore = document.getElementById('deployguard-include-core').checked;
        var includePluginFiles = deployguardChecked('deployguard-include-plugin-files');
        var includeImageSizes = deployguardChecked('deployguard-include-image-sizes');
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
        function noneFound() { return '<span style="color:#a7aaad"><em>' + S.noneFound + '</em></span>'; }

        var html = '<table style="width:100%;border-collapse:collapse;border-top:1px solid #e8e8e8">';
        html += row(S.labelDatabase, yes(S.allTablesValue));
        html += row(S.labelWpCoreFiles, includeCore
            ? yes(S.wpCoreFilesIncludedValue)
            : '<span style="color:#a7aaad"><em>' + S.notIncluded + '</em></span>');
        html += row(S.labelPluginFiles, includePluginFiles
            ? yes(S.pluginFilesIncludedValue)
            : '<span style="color:#a7aaad"><em>' + S.pluginFilesRepoValue + '</em></span>');
        html += row(S.labelImageSizes, includeImageSizes
            ? yes(S.imageSizesIncludedValue)
            : '<span style="color:#a7aaad"><em>' + S.imageSizesRegenValue + '</em></span>');
        html += row(S.labelWpContent, wpContentIncluded.length ? yes(wpContentIncluded.join(', ')) : noneFound());
        html += row(S.labelOtherRootFolders, rootIncluded.length ? yes(rootIncluded.join(', ')) : noneFound());
        if (excluded.length) {
            html += row(S.labelExcludedFolders, '<span style="color:#d63638">' + escHtml(excluded.join(', ')) + '</span>');
        }
        var excludedExts = gatherExcludeExtensions();
        html += row(S.labelExcludedExtensions, excludedExts.length
            ? excludedExts.map(function (e) { return '.' + e; }).join(', ')
            : '<span style="color:#a7aaad"><em>' + S.none + '</em></span>');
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

    // package_name is deliberately NOT part of this blob — see
    // wirePackageNameField() below for why every mode's package name now has
    // its own per-tab-only (sessionStorage) handling instead of sharing
    // durable, cross-tab localStorage with these genuinely-durable prefs.
    function saveFullBackupSettings() {
        var manual = Array.from(document.querySelectorAll('.deployguard-exclude-folder'))
            .map(function (el) { return el.value.trim().replace(/^\/+|\/+$/g, ''); })
            .filter(Boolean);
        var s = {
            exclude_folders: gatherExcludeFolders(),
            manual_folders:  manual,
            include_core:    document.getElementById('deployguard-include-core').checked,
            include_plugin_files: deployguardChecked('deployguard-include-plugin-files'),
            include_image_sizes: deployguardChecked('deployguard-include-image-sizes'),
            database_only:   document.getElementById('deployguard-database-only').checked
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
        if (s.include_plugin_files) {
            deployguardSetChecked('deployguard-include-plugin-files', true);
        }
        if (s.include_image_sizes) {
            deployguardSetChecked('deployguard-include-image-sizes', true);
        }
        if (s.database_only) {
            document.getElementById('deployguard-database-only').checked = true;
        }
        applyDatabaseOnlyVisibility();
    }

    // Note: no longer re-triggers loadFolderGrid() — the folder picker's contents
    // (both sections) no longer depend on this checkbox at all, so re-fetching on
    // every toggle would just be a wasted round-trip.
    document.getElementById('deployguard-include-core').addEventListener('change', function () {
        saveFullBackupSettings();
    });
    deployguardOnChange('deployguard-include-plugin-files', function () {
        saveFullBackupSettings();
    });
    deployguardOnChange('deployguard-include-image-sizes', function () {
        saveFullBackupSettings();
    });
    loadFullBackupSettings();

    // ── Plugin Backup: "Version To Fetch" only matters when a plugin's files
    // are actually being skipped in favor of a WordPress.org fetch — hide the
    // whole section whenever "Include Plugin Files" is checked, since there's
    // nothing to fetch a version for in that case. The radios themselves stay
    // disabled independent of visibility whenever `!deployguard.is_pro`
    // (server-rendered disabled there for the free tier) rather than this
    // handler blindly re-enabling them the first time it runs.
    function applyPluginBackupVersionModeState() {
        // Whole feature (this checkbox, the version-mode wrap, and both
        // radios) is one DG_UPSELL block, stripped together on wporg — if
        // the checkbox is gone, so is everything else this touches.
        var includeFilesEl = document.getElementById('deployguard-plugin-backup-include-files');
        if (!includeFilesEl) { return; }
        document.getElementById('deployguard-plugin-backup-version-wrap').style.display = includeFilesEl.checked ? 'none' : '';
        document.getElementById('deployguard-plugin-backup-version-installed').disabled = !deployguard.is_pro;
        document.getElementById('deployguard-plugin-backup-version-latest').disabled = !deployguard.is_pro;
    }
    deployguardOnChange('deployguard-plugin-backup-include-files', applyPluginBackupVersionModeState);
    applyPluginBackupVersionModeState();

    // ── gatherJob ─────────────────────────────────────────────────────

    function gatherJob() {
        if (isTrackingDeploy()) {
            return gatherTrackingJob();
        }

        var exts = gatherExcludeExtensions();

        if (isPluginBackup()) {
            var pbVersionModeEl = document.querySelector('input[name="deployguard_plugin_backup_version_mode"]:checked');
            return {
                plugin_backup:       '1',
                plugin_backup_slugs: gatherPluginSlugs(),
                include_plugin_files: deployguardChecked('deployguard-plugin-backup-include-files') ? '1' : '',
                plugin_backup_version_mode: pbVersionModeEl ? pbVersionModeEl.value : 'installed',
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
                include_plugin_files: deployguardChecked('deployguard-include-plugin-files') ? '1' : '',
                include_image_sizes: deployguardChecked('deployguard-include-image-sizes') ? '1' : '',
                database_only:      document.getElementById('deployguard-database-only').checked ? '1' : '',
                package_name:       document.getElementById('deployguard-package-name-full').value.trim(),
                exclude_extensions: exts,
                exclude_folders:    gatherExcludeFolders()
            };
        }

        if (isMediaBackup()) {
            return {
                media_backup:       '1',
                include_image_sizes: deployguardChecked('deployguard-media-backup-include-image-sizes') ? '1' : '',
                package_name:       document.getElementById('deployguard-package-name-media').value.trim(),
                // No extension-filter UI in this mode's panel — the checkboxes
                // gatherExcludeExtensions() reads live in the Selective/Full
                // Backup panels only, both hidden here. Their defaults (zip,
                // tar.gz) are real user content inside uploads/, not build
                // artifacts to strip, so this mode never excludes by extension.
                exclude_extensions: []
            };
        }

        var types        = Array.from(document.querySelectorAll('.deployguard-post-type:checked')).map(function (el) { return el.value; });
        var mediaChecked = document.getElementById('deployguard-include-media').checked;

        return {
            post_types:          types,
            page_ids:            gatherPageIds(),
            // Populated only by the changes banner's "Select these" auto-fill
            // (applyChangesSelection()), Pro only — empty otherwise, meaning
            // "export the whole checked type(s)/group(s)" exactly like today.
            narrow_post_ids_json: JSON.stringify(deployguardNarrowPostIds),
            options_keys:        deployguardNarrowOptionNames,
            include_menus:      document.getElementById('deployguard-include-menus').checked   ? '1' : '',
            // "related" is the only mode Selective Deploy supports now — a
            // whole-library export is the dedicated Media Files export type.
            include_media:      mediaChecked ? '1' : '',
            media_mode:         'related',
            include_plugins:    document.getElementById('deployguard-include-plugins').checked ? '1' : '',
            // Shared include_plugin_files field/polarity with Full/Plugin Backup
            // (unchecked by default there too) — no plugin_backup_version_mode
            // sent here at all, so the server always resolves to its own
            // 'installed' default; Selective Deploy never exposes a "latest
            // version" choice, since a deploy should always match what's
            // actually running here.
            include_plugin_files: deployguardChecked('deployguard-selective-include-plugin-files') ? '1' : '',
            include_themes:     document.getElementById('deployguard-include-themes').checked  ? '1' : '',
            theme_slugs:        gatherThemeSlugs(),
            plugin_slugs:       gatherPluginFileSlugs(),
            package_name:       document.getElementById('deployguard-package-name').value.trim(),
            option_groups:      gatherOptionGroups(),
            exclude_extensions: exts
        };
    }

    // ── Scan (all three buttons share this flow) ──────────────────────

    function setScanButtonsDisabled(disabled) {
        document.querySelectorAll('.deployguard-scan-btn').forEach(function (b) { b.disabled = disabled; });
    }

    // Locks the export-type radios while a scan or build is actually running,
    // so the visible options/results can't drift out of sync with a job
    // that's already in flight.
    function setModeRadiosDisabled(disabled) {
        document.querySelectorAll('input[name="deployguard_mode"]').forEach(function (r) { r.disabled = disabled; });
        var toggle = document.querySelector('.deployguard-mode-toggle');
        if (toggle) { toggle.classList.toggle('deployguard-locked', disabled); }
    }

    document.querySelectorAll('.deployguard-scan-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var scanBtn = this;
            // Refresh the exclude-folders grid immediately before gathering the
            // job — see loadFolderGrid()'s own docblock for why this can't just
            // rely on the mode-switch-time load.
            if (isFullBackup()) {
                saveFullBackupSettings();
                loadFolderGrid(function () { doScan(scanBtn); });
            } else {
                doScan(scanBtn);
            }
        });
    });

    // A scan has no incremental progress to report (unlike Build's tick loop) and,
    // for Full Backup especially, can genuinely take several minutes on a large site
    // (see ExportManager::scan()'s unchunked file/table walk) — without ANY visible
    // indicator, a slow-but-working scan looks identical to a broken one. Attached
    // next to whichever scan button was actually clicked (works for every mode's own
    // button) rather than a single shared/templated element, so no template change
    // is needed.
    function showScanningIndicator(btn) {
        if (!btn || !btn.parentNode) { return null; }
        var note = document.createElement('span');
        note.className = 'description deployguard-scanning-note';
        note.style.marginLeft = '8px';

        // Spinner: a scan is a single blocking request with no tick loop to
        // report real progress from (see the comment above this function's
        // definition), so visible motion is the only way to distinguish
        // "still working" from "silently stuck" — especially for a
        // WordPress.org plugin-availability check, which is one blocking
        // HTTP call per installed plugin and can genuinely run long.
        var spinner = document.createElement('span');
        spinner.className = 'deployguard-spinner';
        note.appendChild(spinner);

        var text = document.createElement('span');
        text.textContent = S.scanningInProgress;
        note.appendChild(text);

        btn.parentNode.insertBefore(note, btn.nextSibling);

        // Elapsed-time counter: the closest thing to "how fast this is
        // going" available without real server-side progress — ticks every
        // second so a slow-but-working scan visibly keeps moving forward
        // rather than sitting on one static message the whole time.
        var startedAt = Date.now();
        var timer = setInterval(function () {
            var seconds = Math.round((Date.now() - startedAt) / 1000);
            text.textContent = S.scanningInProgress + S.scanningElapsedSuffix(seconds);
        }, 1000);

        return { note: note, timer: timer };
    }

    function hideScanningIndicator(handle) {
        if (!handle) { return; }
        clearInterval(handle.timer);
        if (handle.note && handle.note.parentNode) { handle.note.parentNode.removeChild(handle.note); }
    }

    function doScan(scanBtn) {
        var job  = gatherJob();
        var mode = getMode();

        if (mode === 'selective' && !job.post_types.length && !job.include_menus && !job.include_media
                && !job.option_groups.length && !job.include_plugins && !job.include_themes) {
            showError(S.selectAtLeastOneItemError);
            return;
        }

        if (mode === 'tracking' && !job.post_types.length && !job.include_menus && !job.include_media
                && !job.option_groups.length) {
            showError(S.selectAtLeastOneItemError);
            return;
        }

        if (mode === 'selective' && job.include_media && job.media_mode === 'related'
                && !job.post_types.length && !job.include_menus && !job.option_groups.length) {
            showError(S.relatedMediaModeError);
            return;
        }

        if (deployguardIsPro && mode === 'selective' && job.include_themes && !job.theme_slugs.length) {
            showError(S.selectThemeOrUncheckError);
            return;
        }

        if (deployguardIsPro && mode === 'selective' && job.include_plugins && !job.plugin_slugs.length) {
            showError(S.selectPluginOrUncheckError);
            return;
        }

        if (deployguardIsPro && mode === 'selective' && job.post_types.indexOf('page') !== -1 && !job.page_ids.length) {
            showError(S.selectPageOrUncheckError);
            return;
        }

        if (deployguardIsPro && mode === 'theme_backup' && !job.theme_backup_slugs.length) {
            showError(S.selectThemeToBackup);
            return;
        }

        if (deployguardIsPro && mode === 'plugin_backup' && !job.plugin_backup_slugs.length) {
            showError(S.selectPluginToBackup);
            return;
        }

        hideError();
        if (isFullBackup()) { saveFullBackupSettings(); }
        setScanButtonsDisabled(true);
        setModeRadiosDisabled(true);
        var scanningNote = showScanningIndicator(scanBtn);

        // 240s — a scan is a single, unchunked request (no tick loop), and a Full
        // Backup's file/table walk can legitimately run long on a large site; longer
        // than ajax()'s 90s default so a genuinely slow-but-working scan isn't
        // preempted by our own client-side timeout before the server gets a chance
        // to finish (or before ITS OWN reverse-proxy timeout, typically shorter,
        // produces a real 502/503/504 we can classify properly).
        ajax('deployguard_export_scan', job, function (data) {
            hideScanningIndicator(scanningNote);
            renderScanResults(data);
            showResults();
        }, function (err, isTimeoutLike) {
            hideScanningIndicator(scanningNote);
            setScanButtonsDisabled(false);
            setModeRadiosDisabled(false);
            showError(err, buildErrorSuggestions(mode, err, isTimeoutLike));
        }, { timeoutMs: 240000 });
    }

    function renderScanResults(data) {
        var html = '';

        if (data.mode === 'plugin_backup' || data.mode === 'theme_backup' || data.mode === 'core_backup' || data.mode === 'media_backup') {
            if (data.content_size) {
                html += '<p>' + S.filesApprox(formatBytes(data.content_size)) + '</p>';
            }
        } else if (data.mode === 'full_backup') {
            html += '<h4>' + S.whatWillBeExportedHeading + '</h4>' + renderFullBackupSummary();
            if (data.table_counts) {
                html += '<table class="widefat"><thead><tr><th>' + S.columnTable + '</th><th>' + S.columnRows + '</th></tr></thead><tbody>';
                for (var t in data.table_counts) {
                    html += '<tr><td>' + escHtml(t) + '</td><td>' + data.table_counts[t] + '</td></tr>';
                }
                html += '</tbody></table>';
            } else {
                html += '<p>' + S.tablesRowsSummary(data.table_count, data.total_rows) + '</p>';
            }
            if (data.content_size) {
                html += '<p>' + S.filesApprox(formatBytes(data.content_size)) + '</p>';
            }
        } else {
            html += '<h4>' + S.whatWillBeExportedHeading + '</h4>' + renderSelectiveSummary();
            html += '<table class="widefat"><thead><tr><th>' + S.columnPostType + '</th><th>' + S.columnCount + '</th></tr></thead><tbody>';
            for (var type in data.post_counts) {
                html += '<tr><td>' + escHtml(type) + '</td><td>' + data.post_counts[type] + '</td></tr>';
            }
            html += '</tbody></table>';
            if (data.menu_count) {
                html += '<p>' + S.navigationMenusCount(data.menu_count) + '</p>';
            }
            if (data.safe_options && data.safe_options.length) {
                html += '<p>' + S.settingsToExportCount(data.safe_options.length) + '</p>';
            }
            if (data.grouped_options) {
                for (var slug in data.grouped_options) {
                    if (Object.prototype.hasOwnProperty.call(data.grouped_options, slug)) {
                        var count = data.grouped_options[slug].length;
                        var lbl = document.querySelector('.deployguard-group-count[data-group="' + slug + '"]');
                        if (lbl) { lbl.textContent = S.groupCountFound(count); }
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
    }

    // ── Build ─────────────────────────────────────────────────────────

    document.getElementById('deployguard-btn-build').addEventListener('click', function () {
        var buildBtn = this;
        // Same reasoning as the Scan button's own click handler above — refresh
        // the exclude-folders grid immediately before gathering the job, since
        // Build gathers its own job independently of whatever Scan last saw.
        if (isFullBackup()) {
            saveFullBackupSettings();
            loadFolderGrid(function () { runBuild(buildBtn); });
        } else {
            runBuild(buildBtn);
        }
    });

    function runBuild(buildBtn) {
        if (isPluginBackup() && deployguardIsPro) {
            if (!gatherPluginSlugs().length) {
                showError(S.selectPluginToBackup);
                return;
            }
        }
        if (isThemeBackup() && deployguardIsPro) {
            if (!gatherThemeBackupSlugs().length) {
                showError(S.selectThemeToBackup);
                return;
            }
        }
        var mode = getMode();
        buildBtn.disabled = true;
        setModeRadiosDisabled(true);
        showProgress();
        // Fresh run — don't let a previous run's stall-watchdog state (or
        // leftover Check Status/Cancel Export buttons) leak into this one.
        tickDurations = [];
        lastProgressFingerprint = null;
        lastProgressChangeAt = null;
        removeStallActions();
        var job = gatherJob();
        ajax('deployguard_export_init', job, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err, isTimeoutLike) {
            showError(err, buildErrorSuggestions(mode, err, isTimeoutLike));
        }, { timeoutMs: 240000 });
    }

    // ── Polling ───────────────────────────────────────────────────────

    function startPolling() { pollRetryCount = 0; schedulePoll(); }

    function schedulePoll() { pollInterval = setTimeout(poll, 400); }

    function stopPolling() {
        if (pollInterval) { clearTimeout(pollInterval); pollInterval = null; }
        jobActive = false;
    }

    function poll() {
        if (!jobId) { return; }
        tickRequestSentAt = Date.now();
        ajax('deployguard_export_tick', { job_id: jobId }, function (data) {
            pollRetryCount = 0;
            recordTickDuration(Date.now() - tickRequestSentAt);
            var msgs = Array.isArray(data.messages) ? data.messages : (data.message ? [data.message] : []);
            updateProgress(data.progress || 0);
            msgs.forEach(function (m) { if (m) { logLine(m); } });
            if (data.done) {
                stopPolling();
                setBuildSpinnerVisible(false);
                updateProgress(100);
                logLine(S.doneLog);
                showDownload(data.package_name, data.package_size);
                // No longer relevant once the run has finished — nothing left to poll.
                var verboseToggleWrap = document.getElementById('deployguard-verbose-toggle-wrap');
                if (verboseToggleWrap) { verboseToggleWrap.style.display = 'none'; }
                return;
            }
            // Stall watchdog — see this state's own declaration for why a
            // "successful" response can still mean nothing is actually moving.
            // A fingerprint change (even just the message text's row count
            // climbing, independent of the coarse progress% or tick name)
            // counts as real progress and resets the clock.
            var fp = progressFingerprint(data);
            if (lastProgressFingerprint === null || fp !== lastProgressFingerprint) {
                lastProgressFingerprint = fp;
                lastProgressChangeAt = Date.now();
            } else if (Date.now() - lastProgressChangeAt >= computeStallThresholdMs()) {
                handleStall();
                return; // do NOT schedulePoll() — see handleStall()'s own docblock
            }
            schedulePoll();
        }, function (err, isTimeoutLike) {
            // Retry a timeout-like failure (502/503/504, or the client-side
            // AbortController timeout) a bounded number of times before giving
            // up — see pollRetryCount's own declaration for why this is safe.
            // A non-timeout error (e.g. the server's own tick() caught a real
            // PHP exception and returned wp_send_json_error) is never retried —
            // that's a real failure, not a transient one, and retrying it would
            // just delay showing the admin an error that won't resolve itself.
            if (isTimeoutLike && pollRetryCount < POLL_MAX_RETRIES) {
                pollRetryCount++;
                var backoffMs = Math.min(2000 * Math.pow(2, pollRetryCount - 1), 15000);
                logLine('Retrying after a temporary connection issue… (attempt ' + pollRetryCount + '/' + POLL_MAX_RETRIES + ')');
                pollInterval = setTimeout(poll, backoffMs);
                return;
            }
            stopPolling();
            setBuildSpinnerVisible(false);
            // A real network-level failure is unambiguous evidence, unlike the
            // stall watchdog's heuristic — clear any leftover Check Status/
            // Cancel Export buttons from an earlier stall before showing this
            // (different, auto-cancelled) error instead.
            removeStallActions();
            // Unlike the data.done branch above, a failed build leaves the wizard on
            // this same step so the admin can change mode and retry — re-enable the
            // radios only here, not on success, where the wizard has moved on to the
            // terminal "download ready" screen and changing mode there would be
            // meaningless (see setModeRadiosDisabled()'s own docblock).
            setModeRadiosDisabled(false);
            showError(err, buildErrorSuggestions(getMode(), err, isTimeoutLike));
            // Best-effort: the server's own tick() already cleans up on a caught PHP
            // exception, but a network-level failure (a reverse-proxy 502/503/504, or
            // a dropped connection) never reaches that catch at all — ask the server
            // to clean up this job's temp dir/tmp.zip/state directly rather than
            // leaving it for the hourly cleanup cron's 4h+ age gate. Safe to call even
            // if the job already cleaned itself up (ExportManager::cleanupJob() is a
            // no-op on anything already gone) — response ignored either way.
            if (jobId) {
                ajax('deployguard_export_cancel', { job_id: jobId }, function () {}, function () {});
            }
        });
    }

    // ── Stall watchdog ───────────────────────────────────────────────

    function recordTickDuration(ms) {
        tickDurations.push(ms);
        if (tickDurations.length > TICK_DURATION_WINDOW) { tickDurations.shift(); }
    }

    // Nothing server-side exposes a config value (e.g. max_execution_time) or
    // any historical timing to derive a fixed threshold from — see this
    // file's stall-watchdog state declarations for why. Instead, adapt to
    // THIS job's own observed cadence: a naturally slow host or an unchunked
    // full-backup tick gets a proportionally longer allowance automatically,
    // rather than one fixed guess tripping on every host/tick type alike.
    function computeStallThresholdMs() {
        if (!tickDurations.length) { return STALL_FLOOR_MS; }
        var sum = 0;
        for (var i = 0; i < tickDurations.length; i++) { sum += tickDurations[i]; }
        var avg = sum / tickDurations.length;
        return Math.min(STALL_CEILING_MS, Math.max(STALL_FLOOR_MS, avg * STALL_MULTIPLIER));
    }

    // Combines every field a healthy, advancing tick would plausibly change —
    // not just the coarse progress% (which can legitimately stay flat for a
    // long time on a single huge table with Verbose Logging off) but also the
    // tick/next_tick phase names and the log message text itself, which
    // typically climbs a row/file count even when progress% doesn't move.
    function progressFingerprint(data) {
        // data.scanned — a running files-found count the chunked file-scan
        // phase (files_scan tick) sends specifically so this fingerprint has
        // SOMETHING to see change: that phase's progress%/tick/next_tick/
        // message are all otherwise fixed for the entire scan (no total is
        // known until it finishes, and the count is deliberately NOT in
        // `message`, to avoid spamming the visible log once per tick — see
        // ExportManager::tickFilesScanChunked()'s own comment). Undefined for
        // every other tick type, which is fine — a value that's merely absent
        // is still a real difference from a real number, so this can't ever
        // make some OTHER tick type's fingerprint falsely look unchanged.
        return JSON.stringify([data.progress, data.tick, data.next_tick, data.message, data.messages, data.scanned]);
    }

    function formatDuration(ms) {
        var totalSeconds = Math.max(0, Math.round(ms / 1000));
        var minutes = Math.floor(totalSeconds / 60);
        var seconds = totalSeconds % 60;
        if (minutes === 0) { return seconds + 's'; }
        return minutes + 'm ' + (seconds < 10 ? '0' : '') + seconds + 's';
    }

    // Fires when the fingerprint hasn't changed in at least computeStallThresholdMs().
    // Deliberately does NOT auto-cancel the way the network-timeout give-up
    // path does (see poll()'s failure callback) — that path has unambiguous
    // evidence the connection failed; this is a heuristic on the client's own
    // observed behavior, and the server-side process could still legitimately
    // be running. Destroying its temp files/state on a guess would be worse
    // than leaving it (it already self-expires via AbstractJobState's 4-hour
    // TTL / the hourly cleanup sweep). Stops polling and offers two explicit,
    // user-driven choices instead of picking one automatically.
    function handleStall() {
        stopPolling();
        setBuildSpinnerVisible(false);
        setModeRadiosDisabled(false);
        var stalledFor = formatDuration(Date.now() - lastProgressChangeAt);
        showError(S.errorExportStalled(stalledFor), []);
        renderStallActions();
    }

    function removeStallActions() {
        var el = document.getElementById('deployguard-stall-actions');
        if (el && el.parentNode) { el.parentNode.removeChild(el); }
    }

    function renderStallActions() {
        removeStallActions();
        var banner = document.getElementById('deployguard-error-banner');
        if (!banner) { return; }

        var wrap = document.createElement('p');
        wrap.id = 'deployguard-stall-actions';
        wrap.style.marginTop = '8px';

        var checkBtn = document.createElement('button');
        checkBtn.type = 'button';
        checkBtn.className = 'button button-secondary';
        checkBtn.style.marginRight = '8px';
        checkBtn.textContent = S.checkStatusButtonText;
        checkBtn.addEventListener('click', function () {
            checkBtn.disabled = true;
            cancelBtn.disabled = true;
            // Removed unconditionally, not left for a future handleStall() to
            // clean up — if the server HAS moved on, poll() below never calls
            // renderStallActions() again, and these buttons would otherwise
            // sit in the DOM (hidden along with the banner, but never freed)
            // for the rest of the page's life.
            removeStallActions();
            hideError();
            showProgress();
            // A single manual re-check reusing poll() itself: if the server
            // really has moved on, the fingerprint change resets the clock
            // and polling resumes silently exactly as before (the escape
            // hatch for a false positive); if it's still identical, poll()
            // immediately re-triggers handleStall() with a freshly-timed
            // message rather than leaving the stale one showing.
            jobActive = true;
            poll();
        });

        var cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'button button-secondary';
        cancelBtn.textContent = S.cancelExportButtonText;
        cancelBtn.addEventListener('click', function () {
            checkBtn.disabled = true;
            cancelBtn.disabled = true;
            var idToCancel = jobId;
            jobId = null;
            if (idToCancel) {
                ajax('deployguard_export_cancel', { job_id: idToCancel }, function () {}, function () {});
            }
            removeStallActions();
            showError(S.stallCanceledText, []);
        });

        wrap.appendChild(checkBtn);
        wrap.appendChild(cancelBtn);
        banner.appendChild(wrap);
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
        link.textContent = S.downloadLinkText(name, formatBytes(size));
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

    // escHtml/formatBytes are now shared — see the aliases at the top of this
    // file. formatBytes now has a GB tier (>= comparisons) it didn't have here
    // before — see util.js's own docblock.

})();
