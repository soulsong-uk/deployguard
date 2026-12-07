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
    var rowsWrittenTotal        = 0;    // running sum of every tick's data.rows - see progressFingerprint()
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
            suggestions = [S.suggestionDatabaseOnly, S.suggestionExcludeFolders, S.suggestionIncludePluginFiles];
        } else if (mode === 'plugin_backup') {
            suggestions = [S.suggestionIncludePluginFiles, S.suggestionFewerBackupItems];
        } else if (mode === 'theme_backup' || mode === 'media_backup') {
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
        // The site pause applies during the build of an export that reads
        // the database (Full Backup, Selective/Tracking Deploy) — never the
        // file-only Plugin/Theme/Media backups.
        var pauseWrap = document.getElementById('deployguard-pause-site-wrap');
        if (pauseWrap) {
            var readsDb = isFullBackup() || isTrackingDeploy() || getMode() === 'selective';
            pauseWrap.style.display = readsDb ? '' : 'none';
            if (!readsDb) { document.getElementById('deployguard-pause-site').checked = false; }
        }
        // Settings -> Advanced (Pro): say which tables this Full Backup leaves out.
        var advNote = document.getElementById('deployguard-advanced-tables-note');
        if (advNote) {
            var advTables = (window.deployguard && Array.isArray(deployguard.advanced_excluded_tables)) ? deployguard.advanced_excluded_tables : [];
            var showAdv = isFullBackup() && advTables.length > 0;
            advNote.textContent = showAdv ? S.advancedTablesNote(advTables) : '';
            advNote.style.display = showAdv ? '' : 'none';
        }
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

    /**
     * Two independent reasons the toggle can be hidden, both checked here so
     * neither call site has to duplicate the other's condition:
     *   - a dedicated mode (Full/Plugin/Theme/Media Backup, Tracking Deploy)
     *     has no step wizard at all — see syncModePanels()'s own comment.
     *   - mid-wizard, past the first step. Reported live: switching to
     *     single-page view after choices have already been made on later
     *     steps was confusing (single-page view doesn't re-show anything
     *     distinct per step, so it read as if those choices had vanished) —
     *     only offered on the wizard's first step (before any step-specific
     *     choice exists yet) or already in single-page view itself.
     */
    function updateWizardToggleVisibility() {
        var mode = getMode();
        var dedicated = mode === 'full_backup' || mode === 'plugin_backup' || mode === 'theme_backup'
            || mode === 'media_backup' || mode === 'tracking';
        var btn = document.getElementById('deployguard-btn-toggle-wizard');
        btn.style.display = (dedicated || (wizardMode && wizardStep !== 0)) ? 'none' : '';
    }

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
        updateWizardToggleVisibility();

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
                // A type narrowed via its per-item picker: show which ones —
                // reads deployguardPickerState directly (the picker's own
                // authoritative selection), not DOM checkbox state, since the
                // picker's rows may not even be loaded yet.
                if (deployguardIsPickerNarrowed(el.value)) {
                    var names = deployguardPickerSelectedTitles(el.value);
                    var total = deployguardPickerStateFor(el.value).total;
                    if (names.length && (total === null || names.length < total)) {
                        name = S.typeWithNames(name, names.join(', '));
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
                var container = el.closest('.deployguard-option-row') || el.closest('label');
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

    // ── Per-post-type item pickers ──────────────────────────────────────
    //
    // Generalized from what used to be a Pages-only picker (Recent/All tabs,
    // checkbox list, select-all/none) to every selectable post type. Rows
    // load LAZILY via the deployguard_list_post_type_items AJAX endpoint the
    // first time a type's picker is opened, rather than being rendered for
    // every type at page load — fine for a site's handful of pages, fatal
    // for a post type with thousands of rows (see that endpoint's own
    // docblock, ExportAjax.php).
    //
    // Selection lives in deployguardPickerState[type], NOT the DOM — with
    // rows loading lazily and paged, the DOM only ever holds a window onto
    // the list, so "which checkboxes are checked" can't answer "what did
    // the user select" on its own. The `narrowed` flag distinguishes "user
    // deselected everything" from "picker never opened" — both look like an
    // empty selection but must produce opposite exports (nothing vs.
    // everything). Only an explicit user action (a row click, Select all,
    // Select none) or a programmatic deployguardSetPickerSelection() call
    // sets it.
    //
    // The picker itself always stays collapsed by default — it only opens
    // via a direct click on its own "Select specific items…" toggle (or the
    // "Include these pages" menu-coverage button below, which deliberately
    // reveals what it just changed). Nothing here force-opens a picker as a
    // side effect of ticking a post type or of the changes banner's "Select
    // these" (see applyChangesSelection()) — a picker only ever opens
    // because the user clicked its own toggle.

    var deployguardPickerState = {};

    function deployguardPickerStateFor(type) {
        if (!deployguardPickerState[type]) {
            deployguardPickerState[type] = {
                narrowed: false, seeding: false, ids: {}, total: null,
                loaded: { recent: false, all: false }, allOffset: 0, search: ''
            };
        }
        return deployguardPickerState[type];
    }

    function deployguardIsPickerNarrowed(type) {
        return deployguardPickerStateFor(type).narrowed;
    }

    function deployguardPickerSelectedIds(type) {
        return Object.keys(deployguardPickerStateFor(type).ids).map(function (id) { return parseInt(id, 10); });
    }

    function deployguardPickerSelectedTitles(type) {
        var ids = deployguardPickerStateFor(type).ids;
        return Object.keys(ids).map(function (id) { return ids[id]; });
    }

    function deployguardPickerEl(type)     { return document.getElementById('deployguard-item-picker-' + type); }
    function deployguardPickerToggle(type) { return document.querySelector('.deployguard-toggle-item-picker[data-type="' + type + '"]'); }
    function deployguardIsPickerOpen(type) {
        var el = deployguardPickerEl(type);
        return !!el && el.style.display !== 'none';
    }
    function deployguardActiveTabFor(type) {
        var btn = document.querySelector('.deployguard-picker-tab-btn[data-type="' + type + '"].nav-tab-active');
        return btn ? btn.getAttribute('data-tab') : 'recent';
    }

    function deployguardApplyPickerCheckedState(type) {
        var st = deployguardPickerStateFor(type);
        document.querySelectorAll('.deployguard-picker-item[data-type="' + type + '"]').forEach(function (cb) {
            cb.checked = !st.narrowed || Object.prototype.hasOwnProperty.call(st.ids, cb.value);
        });
    }

    function deployguardUpdatePickerStatus(type) {
        var statusEl = document.querySelector('.deployguard-picker-status[data-type="' + type + '"]');
        if (!statusEl) { return; }
        var st = deployguardPickerStateFor(type);
        statusEl.textContent = st.narrowed
            ? S.pickerStatus(deployguardPickerSelectedIds(type).length, st.total)
            : (st.total !== null ? S.pickerAllSelected(st.total) : '');
    }

    function deployguardRenderPickerRow(type, item) {
        var st = deployguardPickerStateFor(type);
        var checked = !st.narrowed || Object.prototype.hasOwnProperty.call(st.ids, String(item.id));
        var title = item.title || S.noTitle;
        var statusSuffix = (item.status && item.status !== 'publish')
            ? ' <span class="description">(' + escHtml(item.status) + ')</span>' : '';
        return '<div class="deployguard-list-row" role="row">'
            + '<div class="deployguard-col" role="cell" style="flex:0 0 32px;text-align:center;align-self:flex-start">'
            + '<input type="checkbox" class="deployguard-picker-item" data-type="' + escHtml(type) + '" value="' + escHtml(String(item.id)) + '" aria-label="' + escHtml(title) + '"' + (checked ? ' checked' : '') + ' />'
            + '</div>'
            + '<div class="deployguard-col" role="cell" style="flex:2" data-label="' + escHtml((deployguardPickerEl(type) || {}).getAttribute ? deployguardPickerEl(type).getAttribute('data-label') : type) + '">'
            + '<strong class="deployguard-picker-item-title">' + escHtml(title) + '</strong>' + statusSuffix
            + '</div>'
            + '<div class="deployguard-col" role="cell" style="flex:1" data-label="' + escHtml(S.thModified) + '">' + escHtml(item.modified || '') + '</div>'
            + '</div>';
    }

    function deployguardRenderPickerList(type, tab, items, append) {
        var target = document.querySelector('.deployguard-picker-list-target[data-type="' + type + '"][data-tab="' + tab + '"]');
        if (!target) { return; }
        var pickerEl  = deployguardPickerEl(type);
        var colLabel  = (pickerEl && pickerEl.getAttribute('data-label')) || type;
        var rowsHtml  = items.map(function (item) { return deployguardRenderPickerRow(type, item); }).join('');
        if (append && target.dataset.hasList === '1') {
            var list = target.querySelector('.deployguard-list');
            if (list) { list.insertAdjacentHTML('beforeend', rowsHtml); }
        } else {
            target.innerHTML = '<div class="deployguard-list deployguard-list-picker" role="table" aria-label="' + escHtml(colLabel) + '" style="max-width:480px">'
                + '<div class="deployguard-list-header" role="row">'
                + '<div class="deployguard-col" role="columnheader" style="flex:0 0 32px"></div>'
                + '<div class="deployguard-col" role="columnheader" style="flex:2">' + escHtml(colLabel) + '</div>'
                + '<div class="deployguard-col" role="columnheader" style="flex:1">' + escHtml(S.thModified) + '</div>'
                + '</div>'
                + rowsHtml
                + '</div>';
            target.dataset.hasList = '1';
        }
    }

    function deployguardLoadPickerItems(type, tab, append) {
        var st      = deployguardPickerStateFor(type);
        var target  = document.querySelector('.deployguard-picker-list-target[data-type="' + type + '"][data-tab="' + tab + '"]');
        var moreBtn = (tab === 'all') ? document.querySelector('.deployguard-picker-more[data-type="' + type + '"]') : null;

        var payload = { post_type: type, tab: tab };
        if (tab === 'all') {
            payload.offset = append ? st.allOffset : 0;
            payload.s      = st.search;
        }

        ajax('deployguard_list_post_type_items', payload, function (data) {
            st.loaded[tab] = true;
            st.total = data.total;
            if (tab === 'all') { st.allOffset = (append ? st.allOffset : 0) + data.items.length; }

            if (target) {
                if (!data.items.length && !append) {
                    target.innerHTML = '<p class="description">' + escHtml(S.noItemsFound) + '</p>';
                    delete target.dataset.hasList;
                } else {
                    deployguardRenderPickerList(type, tab, data.items, append);
                }
            }
            if (moreBtn) {
                moreBtn.innerHTML = data.has_more
                    ? '<button type="button" class="button button-small deployguard-picker-load-more" data-type="' + escHtml(type) + '">' + escHtml(S.pickerLoadMore) + '</button>'
                    : '';
            }
            deployguardUpdatePickerStatus(type);
        }, function () {
            if (target && !append) { target.innerHTML = '<p class="description">' + escHtml(S.pickerLoadFailed) + '</p>'; }
        });
    }

    function deployguardEnsurePickerTabRendered(type, tab) {
        var st = deployguardPickerStateFor(type);
        if (st.loaded[tab]) {
            deployguardApplyPickerCheckedState(type);
            deployguardUpdatePickerStatus(type);
        } else {
            deployguardLoadPickerItems(type, tab, false);
        }
    }

    // Re-renders whichever tab is currently visible against the latest
    // state — used after a programmatic selection change (Select all/none,
    // applyChangesSelection()) so an already-open picker reflects it
    // immediately. A no-op when the picker isn't open (nothing to refresh;
    // the state is still correctly applied whenever it's next opened).
    function deployguardRefreshOpenPicker(type) {
        if (!deployguardIsPickerOpen(type)) { return; }
        deployguardEnsurePickerTabRendered(type, deployguardActiveTabFor(type));
    }

    function deployguardSetPickerOpen(type, open) {
        var el = deployguardPickerEl(type);
        var wasOpen = deployguardIsPickerOpen(type);
        if (el) { el.style.display = open ? '' : 'none'; }
        var toggle = deployguardPickerToggle(type);
        if (toggle) {
            var span = toggle.querySelector('.deployguard-toggle-item-picker-text');
            if (span) { span.textContent = open ? S.hideItemSelection : S.selectSpecificItems; }
        }
        if (open && !wasOpen) { deployguardEnsurePickerTabRendered(type, deployguardActiveTabFor(type)); }
    }

    // Sets this type's selection outright (not a merge) — every caller means
    // "select exactly these", matching the old Pages picker's
    // uncheck-all-then-check-these behaviour. Deliberately does NOT open the
    // picker: deployguardPickerState is authoritative, so a selection
    // applied while closed is already fully effective, and is correctly
    // reflected the moment the user does open it (or immediately, if it
    // happens to be open already — see deployguardRefreshOpenPicker()).
    function deployguardSetPickerSelection(type, items) {
        var st = deployguardPickerStateFor(type);
        st.narrowed = true;
        st.ids = {};
        (items || []).forEach(function (item) { st.ids[item.id] = item.title || S.noTitle; });
        deployguardRefreshOpenPicker(type);
    }

    function deployguardClearPickerSelection(type) {
        var st = deployguardPickerStateFor(type);
        st.narrowed = false;
        st.ids = {};
        deployguardRefreshOpenPicker(type);
    }

    // Every checked post type's explicit narrowing, as the {type: [id, ...]}
    // map narrow_post_ids_json carries. A checked-but-not-narrowed type is
    // correctly absent — server-side that means "every row of this type"
    // (SelectiveQueryBuilder::postsWhereParams()), exactly matching what an
    // unopened/un-narrowed picker means here.
    function deployguardGatherNarrowPostIds() {
        var map = {};
        Object.keys(deployguardPickerState).forEach(function (type) {
            if (deployguardIsPickerNarrowed(type)) { map[type] = deployguardPickerSelectedIds(type); }
        });
        return map;
    }

    // Which of the given post types are narrowed to zero selected items —
    // shared by doScan() and runBuild()'s validation so a Build triggered
    // without ever running Scan first still catches an all-unchecked picker
    // before it silently falls through to "export every row of this type".
    function deployguardEmptyNarrowedTypes(postTypes) {
        return postTypes.filter(function (t) {
            return deployguardIsPickerNarrowed(t) && !deployguardPickerSelectedIds(t).length;
        });
    }

    function deployguardActivatePickerTab(type, tab) {
        document.querySelectorAll('.deployguard-picker-tab-btn[data-type="' + type + '"]').forEach(function (b) {
            var selected = b.getAttribute('data-tab') === tab;
            b.classList.toggle('nav-tab-active', selected);
            b.setAttribute('aria-selected', selected ? 'true' : 'false');
            b.setAttribute('tabindex', selected ? '0' : '-1');
        });
        var recent = document.getElementById('deployguard-picker-tab-recent-' + type);
        var all    = document.getElementById('deployguard-picker-tab-all-' + type);
        if (recent) { recent.style.display = (tab === 'recent') ? '' : 'none'; }
        if (all)    { all.style.display    = (tab === 'all')    ? '' : 'none'; }
        deployguardEnsurePickerTabRendered(type, tab);
    }

    // Post type checked/unchecked: show/hide that type's toggle, and clear +
    // collapse its picker on uncheck (narrowing a type you've just excluded
    // from the export entirely is meaningless, and stale state here would
    // otherwise silently resurface if the type gets re-checked later).
    document.querySelectorAll('.deployguard-post-type').forEach(function (cb) {
        cb.addEventListener('change', function () {
            var type = this.value;
            var toggle = deployguardPickerToggle(type);
            if (toggle) { toggle.style.display = this.checked ? '' : 'none'; }
            if (!this.checked) {
                deployguardSetPickerOpen(type, false);
                deployguardClearPickerSelection(type);
            }
        });
    });

    // Delegated (not per-row) since rows load lazily/dynamically — binding
    // once here covers every row ever rendered, for every type, with no
    // re-binding needed after each AJAX load.
    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('.deployguard-toggle-item-picker');
        if (toggle) {
            var toggleType = toggle.getAttribute('data-type');
            deployguardSetPickerOpen(toggleType, !deployguardIsPickerOpen(toggleType));
            return;
        }

        var tabBtn = e.target.closest('.deployguard-picker-tab-btn');
        if (tabBtn) {
            deployguardActivatePickerTab(tabBtn.getAttribute('data-type'), tabBtn.getAttribute('data-tab'));
            return;
        }

        var selectAllBtn = e.target.closest('.deployguard-picker-select-all');
        if (selectAllBtn) {
            var allType = selectAllBtn.getAttribute('data-type');
            deployguardClearPickerSelection(allType);
            if (allType === 'page') { checkMenuPageCoverage(); }
            return;
        }

        var selectNoneBtn = e.target.closest('.deployguard-picker-select-none');
        if (selectNoneBtn) {
            var noneType = selectNoneBtn.getAttribute('data-type');
            var noneSt = deployguardPickerStateFor(noneType);
            noneSt.narrowed = true;
            noneSt.ids = {};
            deployguardRefreshOpenPicker(noneType);
            if (noneType === 'page') { checkMenuPageCoverage(); }
            return;
        }

        var moreBtn = e.target.closest('.deployguard-picker-load-more');
        if (moreBtn) {
            deployguardLoadPickerItems(moreBtn.getAttribute('data-type'), 'all', true);
        }
    });

    // WAI-ARIA tabs pattern: arrow/Home/End keys move focus AND activate
    // immediately ("automatic activation") — only 2 views per type today, so
    // Left/Right/Home/End all just toggle between them, but this stays
    // correct if a third is ever added. Delegated per-tablist (one per type).
    document.addEventListener('keydown', function (e) {
        var tablist = e.target.closest('.deployguard-picker-tabs[role="tablist"]');
        if (!tablist) { return; }
        var type = e.target.getAttribute('data-type');
        var tabs = Array.from(tablist.querySelectorAll('.deployguard-picker-tab-btn'));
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
        deployguardActivatePickerTab(type, tabs[nextIndex].getAttribute('data-tab'));
    });

    // Row checkbox toggled (delegated). The first narrowing interaction on a
    // not-yet-narrowed picker needs every matching ID, not just the loaded
    // window — an inclusion-list payload can't express "everything except
    // the one just unchecked" without first knowing every other ID, so this
    // seeds the full set (ids_only) once before applying the actual toggle.
    document.addEventListener('change', function (e) {
        var cb = e.target.closest('.deployguard-picker-item');
        if (!cb) { return; }
        var type = cb.getAttribute('data-type');
        var st   = deployguardPickerStateFor(type);
        var id   = cb.value;
        var titleEl = cb.closest('.deployguard-list-row').querySelector('.deployguard-picker-item-title');
        var title   = titleEl ? titleEl.textContent.trim() : id;

        if (st.narrowed) {
            if (cb.checked) { st.ids[id] = title; } else { delete st.ids[id]; }
            deployguardUpdatePickerStatus(type);
            if (type === 'page') { checkMenuPageCoverage(); }
            return;
        }

        if (st.seeding) { return; }
        st.seeding = true;
        cb.disabled = true;
        ajax('deployguard_list_post_type_items', { post_type: type, ids_only: '1' }, function (data) {
            st.seeding  = false;
            cb.disabled = false;
            st.narrowed = true;
            st.ids = {};
            (data.ids || []).forEach(function (fid) {
                var row = document.querySelector('.deployguard-picker-item[data-type="' + type + '"][value="' + fid + '"]');
                var rt  = row ? row.closest('.deployguard-list-row').querySelector('.deployguard-picker-item-title') : null;
                st.ids[fid] = rt ? rt.textContent.trim() : String(fid);
            });
            if (cb.checked) { st.ids[id] = title; } else { delete st.ids[id]; }
            deployguardUpdatePickerStatus(type);
            if (type === 'page') { checkMenuPageCoverage(); }
        }, function () {
            st.seeding  = false;
            cb.disabled = false;
            cb.checked  = !cb.checked; // couldn't actually apply a narrowing — revert
            window.alert(S.pickerLoadFailed);
        });
    });

    // Server-side title/content search for the All tab (debounced), scoped
    // per type — replaces the old client-side #deployguard-page-filter,
    // which could only ever filter rows already in the DOM and would be
    // meaningless once the list is paged.
    var deployguardPickerSearchTimers = {};
    document.addEventListener('input', function (e) {
        var input = e.target.closest('.deployguard-picker-search');
        if (!input) { return; }
        var type = input.getAttribute('data-type');
        var st = deployguardPickerStateFor(type);
        clearTimeout(deployguardPickerSearchTimers[type]);
        deployguardPickerSearchTimers[type] = setTimeout(function () {
            st.search    = input.value.trim();
            st.allOffset = 0;
            st.loaded.all = false;
            deployguardLoadPickerItems(type, 'all', false);
        }, 300);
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

        var missing;
        if (!pageTypeChecked) {
            // Pages not selected at all — every referenced page is missing.
            missing = referenced;
        } else if (deployguardIsPickerNarrowed('page')) {
            var selected = {};
            deployguardPickerSelectedIds('page').forEach(function (id) { selected[id] = true; });
            missing = referenced.filter(function (p) { return !selected[p.id]; });
        } else {
            // Not narrowed — ticking Pages already includes every page, so
            // there's nothing granular to be missing.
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
            if (pageType && !pageType.checked) {
                pageType.checked = true;
                pageType.dispatchEvent(new Event('change'));
            }
            // Merge with whatever's already selected rather than replacing it
            // outright — this button ADDS the missing pages. When Pages
            // wasn't selected at all (or had no prior narrowing), "existing"
            // is empty, so this naturally reduces to "select just the
            // missing ones", matching the pre-generalization behavior.
            var existingSt = deployguardPickerStateFor('page');
            var byId = {};
            if (existingSt.narrowed) {
                Object.keys(existingSt.ids).forEach(function (pid) { byId[pid] = existingSt.ids[pid]; });
            }
            missing.forEach(function (p) { byId[p.id] = p.title; });
            var merged = Object.keys(byId).map(function (pid) { return { id: parseInt(pid, 10), title: byId[pid] }; });
            deployguardSetPickerSelection('page', merged);
            // Unlike "Select these" (see applyChangesSelection()), this
            // button's whole point is showing the user exactly what it just
            // changed — reveal the picker here.
            deployguardSetPickerOpen('page', true);
            checkMenuPageCoverage();
            autoUpdatePackageName();
        });
    }

    document.getElementById('deployguard-include-menus').addEventListener('change', checkMenuPageCoverage);
    document.querySelectorAll('.deployguard-post-type').forEach(function (el) {
        el.addEventListener('change', checkMenuPageCoverage);
    });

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

    // Per-post-type narrowing itself now lives entirely in
    // deployguardPickerState (see the item-picker module above) — both the
    // manual picker AND applyChangesSelection()'s "Select these" auto-fill
    // write through deployguardSetPickerSelection(), and gatherJob() reads
    // it live via deployguardGatherNarrowPostIds(), so there's no separate
    // snapshot variable to reset here any more.
    var deployguardNarrowOptionNames = [];
    // Populated only by applyChangesSelection() ticking the "Include the N
    // newly added media files" checkbox — the specific attachment IDs
    // DeployTracker::computeChanges() flagged as new (changes.media_items).
    // Distinct from #deployguard-changes-include-related-media below: that
    // one decides whether to scan the SELECTED POSTS for related media at
    // all; this is "also force these specific new uploads in, whether or
    // not any selected post references them yet" — the only way a brand-new,
    // not-yet-placed upload can travel (see ExportJob::$media_ids's own
    // docblock).
    var deployguardNarrowMediaIds    = [];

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
        deployguardNarrowOptionNames = [];
        deployguardNarrowMediaIds    = [];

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

            // Every selectable post type now has a real picker (generalized
            // from what used to be Pages-only) — record the changed items as
            // that type's selection via the same state the picker itself
            // uses, so the picker (if the user later opens it) already shows
            // exactly this. Deliberately does NOT open the picker: unlike the
            // "Include these pages" button (checkMenuPageCoverage()), which
            // exists specifically to show the user what it just changed, a
            // click on "Select these" should not unconditionally dump a list
            // into the step for every changed type — see
            // deployguardSetPickerSelection()'s own docblock for why the
            // selection is still fully effective either way.
            if (deployguardIsPro && c.items && c.items.length) {
                deployguardSetPickerSelection(c.type, c.items);
            }
        });

        // Decoupled from changes.media_count on purpose — that's a site-wide
        // "did any attachment get added" signal, independent of whether the
        // posts just selected above actually reference any media at all. This
        // checkbox (default checked, rendered by renderChangesBanner()) is
        // what actually decides whether to pull in related media, so it still
        // works when only post types changed and media_count is 0.
        // Only acts when the checkbox actually exists — it's only rendered
        // when changes.content.length (see renderChangesBanner()), so a
        // plugins/themes/settings-only change (no content changed) must NOT
        // fall through to touching media at all: there's nothing to relate
        // media to either way, and an absent checkbox is not an implicit
        // yes OR no. When it does exist, it's the explicit signal either
        // way: checked forces "Files used by post types" on, unchecked
        // forces it off — previously only the checked direction was
        // applied, so unchecking this before "Select these" left the media
        // checkbox stuck on from a stale prior state instead of following
        // this checkbox's own current value.
        var includeRelatedMediaCb = document.getElementById('deployguard-changes-include-related-media');
        var mediaCb = document.getElementById('deployguard-include-media');
        if (includeRelatedMediaCb && mediaCb) {
            if (includeRelatedMediaCb.checked && !mediaCb.checked) {
                mediaCb.checked = true;
                mediaCb.dispatchEvent(new Event('change'));
            } else if (!includeRelatedMediaCb.checked && mediaCb.checked) {
                mediaCb.checked = false;
                mediaCb.dispatchEvent(new Event('change'));
            }
        }

        // Newly added media (changes.media_items) — independent of the
        // related-media checkbox above, since a fresh upload may not be
        // referenced by any selected post at all. Forces media_ids so
        // ExportManager::tickMediaScan() includes these specific attachments
        // regardless of what buildRelatedMediaList() finds.
        var includeNewMediaCb = document.getElementById('deployguard-changes-include-new-media');
        if (includeNewMediaCb && includeNewMediaCb.checked && changes.media_items && changes.media_items.length) {
            deployguardNarrowMediaIds = changes.media_items.map(function (item) { return item.id; });
            var mediaCb2 = document.getElementById('deployguard-include-media');
            if (mediaCb2 && !mediaCb2.checked) {
                mediaCb2.checked = true;
                mediaCb2.dispatchEvent(new Event('change'));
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

            // Plugin Settings' own per-plugin breakdown belongs directly
            // under its checkbox in the Options & Settings step (not this
            // banner), and only appears once "Select these" is actually
            // clicked — render it into that step's own container here.
            // Unlike every other group above, the actual narrowing this
            // produces is read LIVE at submit time (see gatherJob()), not
            // snapshotted into deployguardNarrowOptionNames now — that's
            // what lets toggling an individual plugin off afterwards still
            // take effect, and what lets deselecting every plugin exclude
            // the whole group cleanly instead of relying on options_keys'
            // "empty = export everything in the group" fallback
            // (ExportManager::tickSqlOptions()'s Elvis-operator default for
            // a manually-ticked, non-narrowed export).
            if (slug === 'plugin_settings') {
                var ownersWrap = document.getElementById('deployguard-plugin-settings-owners');
                if (deployguardIsPro && ownersWrap && changes.plugin_settings_owners && changes.plugin_settings_owners.length) {
                    ownersWrap.innerHTML = renderPluginSettingsOwnersList(changes.plugin_settings_owners, 'deployguard-changes-plugin-owner');
                }
                return;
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
            // Plugin Settings alone gets an individual-option count appended —
            // it's the one group with a meaningful "which named settings"
            // breakdown (see plugin_settings_owners); the others are coarser
            // curated groups where a raw option-name count isn't as useful.
            var suffix = (slug === 'plugin_settings' && changes.settings[slug].length)
                ? ' (' + S.pluginSettingCount(changes.settings[slug].length) + ')'
                : '';
            parts.push(label + ' changed' + suffix);
        });

        var undoHtml = changes.has_previous
            ? '<div style="margin-top:6px"><button type="button" id="deployguard-undo-tracking" class="button-link">' + escHtml(S.undoTrackingUpdate) + '</button></div>'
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
            ? '<label style="font-weight:normal;display:block;margin-top:6px"><input type="checkbox" id="deployguard-changes-include-related-media" checked /> ' + escHtml(S.includeRelatedMediaLabel) + '</label>'
            : '';

        // Its own separate notice box, deliberately NOT nested inside the
        // "Select these" banner below (unlike relatedMediaCbHtml, which
        // genuinely only matters once post types are actually selected —
        // see its own comment above). Reported live: "The Also include the
        // X newly added media files is checked, but no files were exported.
        // this seems to be dependent on the Select These being triggered.
        // This should be independent of Select These and in its own
        // section." Confirmed — gatherJob() used to read media_ids from a
        // one-shot snapshot ONLY populated inside applyChangesSelection()
        // (the "Select these" click handler), so this checkbox had zero
        // effect on its own. Now read LIVE at submit time instead (see
        // gatherJob()'s own comment) — this box's placement/wording no
        // longer implies any dependency on "Select these" either, since
        // there genuinely isn't one: a fresh, unattached upload has no
        // relation to post-type selection at all, which is exactly why a
        // menus-only (or any other narrowly-scoped) export would want this
        // checked without wanting "Select these"'s broader auto-selection.
        // A heading (rather than an explanatory note under the checkbox)
        // is what makes that independence clear at a glance.
        var newMediaCbHtml = changes.media_count > 0
            ? '<div class="notice notice-info inline"><p style="margin-bottom:4px"><strong>' + escHtml(S.includeNewMediaHeading) + '</strong></p>'
                + '<p><label style="font-weight:normal"><input type="checkbox" id="deployguard-changes-include-new-media" checked /> '
                + escHtml(S.includeNewMediaLabel(changes.media_count)) + '</label></p></div>'
            : '';

        // Plugin Settings' own per-plugin breakdown does NOT render here — it
        // belongs under the actual "Plugin Settings" checkbox in the Options
        // & Settings step instead, and only appears once "Select these" is
        // actually clicked (see applyChangesSelection(), which populates
        // #deployguard-plugin-settings-owners).

        // relatedMediaCbHtml/undoHtml stay inside the main banner box (each
        // its own block-level element, closed out of the intro <p> here
        // rather than nested inside it, since a <p> can't validly contain
        // block children) — newMediaCbHtml is appended as a separate
        // sibling box below, see its own comment above.
        target.innerHTML = '<div class="notice notice-info inline"><p><strong>' + escHtml(S.changesSinceLastDeploy) + '</strong> '
            + escHtml(parts.join(' · ')) + '. '
            + '<button type="button" id="deployguard-select-changes" class="button button-small">' + escHtml(S.selectTheseChanges) + '</button>'
            + '</p>'
            + relatedMediaCbHtml
            + undoHtml
            + '</div>'
            + newMediaCbHtml;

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

    // Expandable per-plugin breakdown of Plugin Settings' own changed option
    // names (DeployTracker::computeChanges()'s plugin_settings_owners) —
    // shared by the Selective Deploy changes banner and the Tracking Deploy
    // panel, each with their own checkbox class so gathering one context's
    // selections never picks up the other's checkboxes. Each owner's full
    // list of changed option names travels on the checkbox itself
    // (data-options, JSON-encoded) rather than a separate lookup table, so
    // reading a checked selection back out never needs anything but the DOM.
    function renderPluginSettingsOwnersList(owners, checkboxClass) {
        if (!owners || !owners.length) { return ''; }
        var rows = owners.map(function (o) {
            var label = (o.key === 'other') ? S.otherPluginSettingsLabel : o.label;
            return '<label style="display:block;padding:2px 0;font-weight:normal">'
                + '<input type="checkbox" class="' + checkboxClass + '" data-owner-key="' + escHtml(o.key) + '" data-options="' + escHtml(JSON.stringify(o.option_names)) + '" checked /> '
                + escHtml(label) + ' (' + escHtml(S.pluginSettingCount(o.option_names.length)) + ')'
                + '</label>';
        }).join('');
        return '<details style="margin-top:4px">'
            + '<summary style="cursor:pointer;color:#787c82;font-size:12px">' + escHtml(S.whichPluginSettingsChanged) + '</summary>'
            + '<div style="margin:6px 0 8px 4px">' + rows + '</div>'
            + '</details>';
    }

    // Reads back whichever owner checkboxes (rendered by
    // renderPluginSettingsOwnersList() under $selector) are currently
    // checked, concatenating their carried option-name lists. Returns null
    // (not []) when no such checkboxes exist at all — e.g. Free/wporg, or a
    // deploy where the scan simply found nothing to attribute — so callers
    // can tell "no breakdown available, use the whole group's names" apart
    // from "a breakdown exists and every owner in it was deselected".
    function deployguardCheckedOwnerNames(selector) {
        var all = document.querySelectorAll(selector);
        if (!all.length) { return null; }
        var names = [];
        document.querySelectorAll(selector + ':checked').forEach(function (cb) {
            names = names.concat(JSON.parse(cb.getAttribute('data-options')));
        });
        return names;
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
            // Per-item picker (mirrors the Pages picker above), not a single
            // blanket checkbox — media has no per-post relationship the way
            // "related" media export normally finds attachments through, so
            // without an explicit list of IDs here there would be no way for
            // gatherTrackingJob() to actually target just these new uploads.
            html += '<p class="deployguard-option-section">' + escHtml(S.trackingMediaHeading(changes.media_count)) + '</p>';
            html += '<div style="max-height:220px;overflow-y:auto;max-width:480px;margin-bottom:14px;border:1px solid #dcdcde;padding:6px 10px">';
            (changes.media_items || []).forEach(function (item) {
                html += '<label style="display:block;padding:2px 0">'
                    + '<input type="checkbox" class="deployguard-tracking-media-id" value="' + escHtml(String(item.id)) + '" checked /> '
                    + escHtml(item.title || S.noTitle)
                    + '</label>';
            });
            html += '</div>';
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
            // Same plugin_settings-only count suffix as renderChangesBanner()'s
            // summary line — see that block's comment for why it's not
            // applied to the other, coarser curated groups.
            var settingsTitle = S.trackingSettingsChanged(info.label);
            if (slug === 'plugin_settings' && changes.settings[slug].length) {
                settingsTitle += ' (' + S.pluginSettingCount(changes.settings[slug].length) + ')';
            }
            html += '<label style="display:block">'
                + '<input type="checkbox" class="deployguard-tracking-settings" data-group="' + escHtml(slug) + '" checked /> '
                + '<strong>' + escHtml(settingsTitle) + '</strong>'
                + '</label>'
                + '<p class="description" style="margin:2px 0 10px 24px">' + escHtml(info.short_description) + ' ' + trackingTooltip(info.description) + '</p>';
            if (slug === 'plugin_settings' && changes.plugin_settings_owners && changes.plugin_settings_owners.length) {
                html += '<div style="margin:-6px 0 10px 24px">'
                    + renderPluginSettingsOwnersList(changes.plugin_settings_owners, 'deployguard-tracking-plugin-owner')
                    + '</div>';
            }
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
                        // Pages travel through narrow_post_ids['page'] like
                        // every other post type now — see ExportJob::$page_ids's
                        // @deprecated docblock.
                        narrow_post_ids['page'] = checkedIds;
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

        var mediaIds = Array.from(document.querySelectorAll('.deployguard-tracking-media-id:checked'))
            .map(function (el) { return parseInt(el.value, 10); });
        var mediaChecked   = mediaIds.length > 0;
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
                if (!cb || !cb.checked) { return; }

                // Plugin Settings' own per-plugin owner checkboxes narrow this
                // group further than the flat changes.settings[slug] list —
                // read live here (this whole function already re-reads every
                // checkbox at gather time, unlike the Selective Deploy changes
                // banner's one-shot "Select these" snapshot). Every owner
                // deselected excludes the group entirely rather than sending
                // an empty options_keys, which ExportManager::tickSqlOptions()
                // would treat as "export the whole group" instead.
                if (slug === 'plugin_settings') {
                    var ownerNames = deployguardCheckedOwnerNames('.deployguard-tracking-plugin-owner');
                    if (ownerNames !== null) {
                        if (ownerNames.length) {
                            option_groups.push(slug);
                            options_keys = options_keys.concat(ownerNames);
                        } else {
                            cb.checked = false;
                        }
                        return;
                    }
                }

                option_groups.push(slug);
                options_keys = options_keys.concat(changes.settings[slug]);
            });
        }

        var nameEl = document.getElementById('deployguard-package-name-tracking');

        return {
            post_types:           post_types,
            narrow_post_ids_json: JSON.stringify(narrow_post_ids),
            options_keys:         options_keys,
            include_menus:        menuChecked ? '1' : '',
            include_media:        mediaChecked ? '1' : '',
            media_mode:           'related',
            media_ids:            mediaIds,
            include_plugins:      pluginsChecked ? '1' : '',
            include_plugin_files: includePluginFilesChecked ? '1' : '',
            include_themes:       themesChecked ? '1' : '',
            theme_slugs:          themeSlugs,
            plugin_slugs:         pluginSlugs,
            package_name:         nameEl ? nameEl.value.trim() : '',
            pause_site:           (document.getElementById('deployguard-pause-site') || {}).checked ? '1' : '',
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

        updateWizardToggleVisibility();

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
    // Media Backup's own package-name field existed in the markup (same
    // shape as full/plugin/theme's) but was never actually wired up here —
    // it sat with only a static grey placeholder, never a real, editable,
    // domain-prefixed default value the way the other three already had.
    // Reported live: "make it so that the default package name can be
    // edited and it's automatically prefixed by the Domain root override
    // in admin settings."
    wirePackageNameField('deployguard-package-name-media', 'deployguard_pkgname_media', 'dg-' + deployguardDomainRoot + '-media-backup');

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
        'wp-content/upgrade*',
        'wp-content/wflogs',
        'wp-content/deployguard-quarantine',
        'wp-content/duplicator-backups',
        'wp-content/backups-dup-pro'
    ];

    // Defaults added after the first release of this picker. A browser that
    // already saved its choices never sees DEFAULT_CHECKED_FOLDERS again (the
    // saved choice wins), so these get ticked once on top of the saved
    // choice, then FULL_DEFAULTS_VERSION is saved and the user's own choice
    // rules from then on. Wordfence's wflogs (live firewall state), the
    // quarantine folder (neutralised suspect code) and backup plugins' own
    // backup folders don't belong in a restorable Full Backup.
    var FULL_DEFAULTS_VERSION = 2;
    var DEFAULTS_ADDED_V2 = [
        'wp-content/wflogs',
        'wp-content/deployguard-quarantine',
        'wp-content/duplicator-backups',
        'wp-content/backups-dup-pro'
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
        var needsDefaultsUpgrade = hasSaved && getSavedDefaultsVersion() < FULL_DEFAULTS_VERSION;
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
            if (hasSaved) {
                if (saved.indexOf(path) !== -1) { return true; }
                return needsDefaultsUpgrade && DEFAULTS_ADDED_V2.indexOf(path) !== -1;
            }
            // Fresh session: every "other root folder" starts ticked too.
            if (rootDirs.some(function (d) { return d.path === path; })) { return true; }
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
        // Same for a saved choice that just had newer defaults ticked on top.
        if (!hasSaved || needsDefaultsUpgrade) { saveFullBackupSettings(); }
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

    function getSavedDefaultsVersion() {
        var raw; try { raw = localStorage.getItem(LS_KEY_FULL); } catch (e) { return 0; }
        if (!raw) { return 0; }
        var s; try { s = JSON.parse(raw); } catch (e) { return 0; }
        return (s && typeof s.defaults_version === 'number') ? s.defaults_version : 1;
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
            defaults_version: FULL_DEFAULTS_VERSION,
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
                // Never remembered between visits (unlike the options above):
                // pausing a live site should be a deliberate choice each time.
                // Read directly: deployguardChecked() treats a missing box as
                // ticked, and a pause must never start by default.
                pause_site:         (document.getElementById('deployguard-pause-site') || {}).checked ? '1' : '',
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

        // "Also include the N newly added media files" — read LIVE here,
        // same established pattern as pluginOwnerNames below (see its own
        // comment), NOT just deployguardNarrowMediaIds's one-shot "Select
        // these" snapshot. Reported live: checking this box without
        // clicking "Select these" exported nothing — media_ids stayed []
        // regardless of this checkbox's state, since it was only ever read
        // inside applyChangesSelection(). The whole point of this checkbox
        // is to let brand-new, unattached uploads travel alongside an
        // export that has nothing to do with post-type changes (e.g. "menus
        // + new media") — which is exactly the case where a user would NOT
        // want to click "Select these" at all, since that button also
        // auto-selects every changed post type/setting, not just media.
        // Forces include_media on too — ExportManager's own tick sequencing
        // skips the whole media-scan step whenever include_media is false,
        // regardless of what media_ids contains (see tickCurrent()/
        // nextAfterOptions()'s "return $job->include_media ? 'media_scan' :
        // 'manifest'" gate) — so media_ids alone, without this, would still
        // silently export nothing.
        var finalMediaIds     = deployguardNarrowMediaIds;
        var forceIncludeMedia = false;
        var newMediaCbLive    = document.getElementById('deployguard-changes-include-new-media');
        var changesForMedia   = (window.deployguard && deployguard.deploy_changes) || null;
        if (newMediaCbLive && newMediaCbLive.checked && changesForMedia && changesForMedia.media_items && changesForMedia.media_items.length) {
            var liveNewMediaIds = changesForMedia.media_items.map(function (item) { return item.id; });
            finalMediaIds = finalMediaIds.concat(liveNewMediaIds.filter(function (id) { return finalMediaIds.indexOf(id) === -1; }));
            forceIncludeMedia = true;
        }

        // Plugin Settings' own per-plugin owner checkboxes (rendered under
        // its checkbox in the Options & Settings step only after "Select
        // these" has been clicked — see applyChangesSelection()) are read
        // LIVE here, unlike deployguardNarrowOptionNames above which is a
        // one-shot snapshot taken at that click — this is what lets
        // toggling an individual plugin off between clicking "Select these"
        // and actually submitting still take effect. Returns null when no
        // such checkboxes exist at all (Free/wporg, or "Select these" was
        // never clicked), in which case plugin_settings is left exactly as
        // deployguardNarrowOptionNames already has it, unchanged from today.
        var finalOptionsKeys = deployguardNarrowOptionNames;
        var pluginOwnerNames = deployguardCheckedOwnerNames('.deployguard-changes-plugin-owner');
        if (pluginOwnerNames !== null) {
            if (pluginOwnerNames.length) {
                finalOptionsKeys = finalOptionsKeys.concat(pluginOwnerNames);
            } else {
                // Every plugin owner deselected — exclude Plugin Settings
                // from this export entirely rather than sending an empty
                // options_keys, which ExportManager::tickSqlOptions() would
                // treat as "export the whole group" instead (see the
                // matching comment in applyChangesSelection()).
                var pluginSettingsGroupCb = document.querySelector('.deployguard-option-group[value="plugin_settings"]');
                if (pluginSettingsGroupCb) { pluginSettingsGroupCb.checked = false; }
            }
        }

        return {
            post_types:          types,
            // page_ids intentionally not sent — Pages now travel through
            // narrow_post_ids_json['page'] like every other post type, via
            // the generalized per-post-type item picker (see
            // ExportJob::$page_ids's own @deprecated docblock).
            //
            // Populated by the per-type item picker's manual selection
            // and/or the changes banner's "Select these" auto-fill
            // (applyChangesSelection()), Pro only — empty for any
            // type left un-narrowed, meaning "export every row of that
            // type" exactly like today.
            narrow_post_ids_json: JSON.stringify(deployguardGatherNarrowPostIds()),
            options_keys:        finalOptionsKeys,
            include_menus:      document.getElementById('deployguard-include-menus').checked   ? '1' : '',
            // "related" is the only mode Selective Deploy supports now — a
            // whole-library export is the dedicated Media Files export type.
            // forceIncludeMedia: see finalMediaIds's own comment above — the
            // "Also include newly added media" checkbox must be able to turn
            // this on by itself, independent of the main media checkbox.
            include_media:      (mediaChecked || forceIncludeMedia) ? '1' : '',
            media_mode:         'related',
            media_ids:          finalMediaIds,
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
            pause_site:         (document.getElementById('deployguard-pause-site') || {}).checked ? '1' : '',
            option_groups:      gatherOptionGroups(),
            exclude_extensions: exts
        };
    }

    // ── Build summary (shown under "Building package…") ───────────────

    // Display name for a slug: the picker checkbox's own aria-label when one
    // exists (all four plugin/theme pickers set it), else the raw slug.
    function summaryNameFor(selector, slug) {
        var cbs = document.querySelectorAll(selector);
        for (var i = 0; i < cbs.length; i++) {
            if (cbs[i].value === slug && cbs[i].getAttribute('aria-label')) { return cbs[i].getAttribute('aria-label'); }
        }
        return slug;
    }

    function summaryPostTitle(type, id) {
        var st = deployguardPickerState[type];
        if (st && st.ids && st.ids[id]) { return st.ids[id]; }
        var changes = (window.deployguard && deployguard.deploy_changes) || null;
        if (changes && changes.content) {
            for (var i = 0; i < changes.content.length; i++) {
                var c = changes.content[i];
                if (c.type !== type) { continue; }
                var hit = (c.items || []).filter(function (item) { return String(item.id) === String(id); })[0];
                if (hit && hit.title) { return hit.title; }
            }
        }
        return '#' + id;
    }

    function summaryBlock(label, summaryText, names) {
        var head = '<strong>' + escHtml(label) + ':</strong> ' + escHtml(summaryText);
        if (!names || !names.length) { return '<p style="margin:4px 0">' + head + '</p>'; }
        return '<details style="margin:4px 0"><summary style="cursor:pointer">' + head + '</summary>'
            + '<ul style="margin:6px 0 6px 20px;list-style:disc">'
            + names.map(function (n) { return '<li>' + escHtml(n) + '</li>'; }).join('')
            + '</ul></details>';
    }

    // Recaps what THIS build was started with, straight from the job object
    // about to be submitted — a pure display of already-gathered state.
    function renderBuildSummary(job) {
        var el = document.getElementById('deployguard-build-summary');
        if (!el) { return; }
        var html = '';

        // Posts (selective / tracking)
        var types = job.post_types || [];
        if (types.length) {
            var narrow = {};
            try { narrow = JSON.parse(job.narrow_post_ids_json || '{}') || {}; } catch (e) {}
            var names = [], total = 0, allOfType = [];
            types.forEach(function (t) {
                if (Array.isArray(narrow[t]) && narrow[t].length) {
                    total += narrow[t].length;
                    narrow[t].forEach(function (id) { names.push(t + ': ' + summaryPostTitle(t, id)); });
                } else {
                    allOfType.push(t);
                    names.push(t + ': ' + S.allItemsValue);
                }
            });
            var text = total ? S.buildSummaryCount(total, 'item') : '';
            if (allOfType.length) { text += (text ? ' + ' : '') + 'all of ' + allOfType.join(', '); }
            html += summaryBlock(S.buildSummaryPosts, text, names);
        }

        // Plugins
        var pluginSlugs = job.plugin_backup_slugs || job.plugin_slugs || [];
        pluginSlugs = pluginSlugs.map(function (p) { return typeof p === 'string' ? p : (p.slug || p.name || ''); }).filter(Boolean);
        if (job.plugin_backup || job.include_plugins) {
            var pn = pluginSlugs.map(function (s) {
                return summaryNameFor('.deployguard-plugin-slug, .deployguard-plugin-file-slug', s);
            });
            html += summaryBlock(S.buildSummaryPlugins, pn.length ? S.buildSummaryCount(pn.length, 'plugin') : 'settings only', pn);
        }

        // Themes
        var themeSlugs = job.theme_backup_slugs || job.theme_slugs || [];
        themeSlugs = themeSlugs.map(function (t) { return typeof t === 'string' ? t : (t.slug || t.name || ''); }).filter(Boolean);
        if (job.theme_backup || job.include_themes) {
            var tn = themeSlugs.map(function (s) {
                return summaryNameFor('.deployguard-theme-slug, .deployguard-theme-backup-slug', s);
            });
            html += summaryBlock(S.buildSummaryThemes, tn.length ? S.buildSummaryCount(tn.length, 'theme') : 'settings only', tn);
        }

        // Full Backup: what was left out
        if (job.full_backup && job.exclude_folders && job.exclude_folders.length) {
            html += summaryBlock(S.buildSummaryExcludedFolders, S.buildSummaryCount(job.exclude_folders.length, 'folder'), job.exclude_folders);
        }

        // Everything else, one line
        var other = [];
        if (job.include_menus)  { other.push('navigation menus'); }
        if (job.include_media || job.media_backup) { other.push('media'); }
        if (job.full_backup) {
            other.push(job.database_only ? 'database only' : 'database + files');
            if (job.include_core) { other.push('WordPress core'); }
        }
        if (job.option_groups && job.option_groups.length) { other.push('settings: ' + job.option_groups.join(', ')); }
        if (other.length) { html += summaryBlock(S.buildSummaryOther, other.join(', '), null); }

        el.innerHTML = html;
        el.style.display = html ? '' : 'none';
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

        // media_ids is the exception: a media-only export genuinely CAN ship
        // something in 'related' mode when it's carrying specific forced
        // attachment IDs (Tracking Deploy's "newly added media" selection —
        // see ExportManager::tickMediaScan()'s forced_att_ids merge) even
        // with nothing else selected. Without job.media_ids.length here, a
        // "just export this one new upload" job was rejected outright with
        // no way around it.
        if (mode === 'selective' && job.include_media && job.media_mode === 'related'
                && !job.post_types.length && !job.include_menus && !job.option_groups.length
                && !job.media_ids.length) {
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

        // Generalized from the old Pages-only check now that every post type
        // has a picker: a NARROWED type with zero items selected must be
        // rejected as an error, not silently exported in full — an empty
        // narrow_post_ids entry is omitted entirely (see
        // deployguardGatherNarrowPostIds()), which would otherwise fall
        // through to ExportManager::tickSqlOptions()'s/postsWhereParams()'s
        // "no narrowing = every row of this type" default, the exact
        // opposite of what an all-unchecked picker means here. An
        // un-narrowed type is correctly NOT flagged — exporting all of it is
        // precisely what leaving its picker untouched means. Shared with
        // runBuild() (see deployguardEmptyNarrowedTypes()) so a Build
        // triggered without ever running Scan first still catches this.
        if (deployguardIsPro && mode === 'selective') {
            var emptyNarrowedTypes = deployguardEmptyNarrowedTypes(job.post_types);
            if (emptyNarrowedTypes.length) {
                showError(S.selectItemsOrUncheckError(emptyNarrowedTypes.join(', ')));
                return;
            }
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
            // What was ticked in the picker, from the same live DOM state gatherJob() reads.
            if (data.mode === 'plugin_backup') {
                var pbNames = gatherPluginSlugs().map(function (s) { return summaryNameFor('.deployguard-plugin-slug', s); });
                html += summaryBlock(S.buildSummaryPlugins, S.buildSummaryCount(pbNames.length, 'plugin'), pbNames);
            } else if (data.mode === 'theme_backup') {
                var tbNames = gatherThemeBackupSlugs().map(function (s) { return summaryNameFor('.deployguard-theme-backup-slug', s); });
                html += summaryBlock(S.buildSummaryThemes, S.buildSummaryCount(tbNames.length, 'theme'), tbNames);
            }
            if (data.content_size) {
                html += '<p>' + S.filesApprox(formatBytes(data.content_size)) + '</p>';
            }
        } else if (data.mode === 'full_backup') {
            // No heading of its own — the results panel's title already says "What will be exported".
            html += renderFullBackupSummary();
            // Tables left out on Settings -> Advanced (Pro): listed, but
            // marked as not in this backup and not counted in the totals.
            var excludedTables = Array.isArray(data.excluded_tables) ? data.excluded_tables : [];
            if (data.table_counts) {
                var tableRows = [];
                for (var t in data.table_counts) { tableRows.push({ name: t, rows: String(data.table_counts[t]), excluded: false }); }
                excludedTables.forEach(function (name) { tableRows.push({ name: name, rows: S.tableLeftOutRows, excluded: true }); });
                tableRows.sort(function (a, b) { return a.name < b.name ? -1 : (a.name > b.name ? 1 : 0); });
                html += '<table class="widefat"><thead><tr><th>' + S.columnTable + '</th><th>' + S.columnRows + '</th></tr></thead><tbody>';
                tableRows.forEach(function (r) {
                    html += r.excluded
                        ? '<tr class="deployguard-table-left-out"><td><s>' + escHtml(r.name) + '</s> <span class="description">' + escHtml(S.tableLeftOutLabel) + '</span></td><td>' + escHtml(r.rows) + '</td></tr>'
                        : '<tr><td>' + escHtml(r.name) + '</td><td>' + escHtml(r.rows) + '</td></tr>';
                });
                html += '</tbody></table>';
            } else if (excludedTables.length) {
                html += '<p>' + S.tablesRowsSummary(data.table_count, data.total_rows) + ' ' + escHtml(S.tablesLeftOutSummary(excludedTables.length)) + '</p>';
            } else {
                html += '<p>' + S.tablesRowsSummary(data.table_count, data.total_rows) + '</p>';
            }
            if (data.content_size) {
                html += '<p>' + S.filesApprox(formatBytes(data.content_size)) + '</p>';
            }
        } else {
            html += renderSelectiveSummary();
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

        // Set explicitly both ways, not just when disabling — previously only
        // ever set to true, so once one scan result disabled the button (e.g.
        // a validation warning), a later scan on the same page load that came
        // back clean (can_proceed true/undefined) never re-enabled it, leaving
        // the admin stuck without a full page reload.
        document.getElementById('deployguard-btn-build').disabled = !!(data && data.can_proceed === false);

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
        // gatherJob() is called once here and reused below for the actual
        // submission — it's not purely a read (see its plugin_settings
        // branch, which can uncheck a checkbox as a side effect), so this
        // must not be called a second time just to re-check post_types.
        var job = gatherJob();
        // Same guard doScan() runs (see deployguardEmptyNarrowedTypes()) —
        // Build can be triggered without ever running Scan first (there's no
        // hard requirement to scan before building), so this can't rely on
        // doScan() having already caught it.
        if (deployguardIsPro && mode === 'selective') {
            var emptyNarrowedTypesBuild = deployguardEmptyNarrowedTypes(job.post_types);
            if (emptyNarrowedTypesBuild.length) {
                showError(S.selectItemsOrUncheckError(emptyNarrowedTypesBuild.join(', ')));
                return;
            }
        }
        buildBtn.disabled = true;
        setModeRadiosDisabled(true);
        renderBuildSummary(job);
        showProgress();
        // Fresh run — don't let a previous run's stall-watchdog state (or
        // leftover Check Status/Cancel Export buttons) leak into this one.
        tickDurations = [];
        lastProgressFingerprint = null;
        rowsWrittenTotal = 0;
        lastProgressChangeAt = null;
        removeStallActions();
        resetRunControls(isFullBackup());
        ajax('deployguard_export_init', job, function (data) {
            jobId = data.job_id;
            jobActive = true;
            startPolling();
        }, function (err, isTimeoutLike) {
            // A failed init() (bad path, a thrown validation error, a network
            // blip before the job even started) previously left buildBtn and
            // the mode radios disabled forever — set above at the top of this
            // function — with no way to retry short of a full page reload.
            buildBtn.disabled = false;
            setModeRadiosDisabled(false);
            hideRunControls();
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
        pollInterval = null;
        if (!jobId) { return; }
        if (pauseRequested) { enterPaused(); return; }
        var myGeneration = pollGeneration;
        tickInFlight = true;
        tickRequestSentAt = Date.now();
        ajax('deployguard_export_tick', { job_id: jobId }, function (data) {
            // A request abandoned by "Skip this table" or Stop: ignore it.
            if (myGeneration !== pollGeneration) { return; }
            tickInFlight = false;
            pollRetryCount = 0;
            showCurrentTable(data);
            recordTickDuration(Date.now() - tickRequestSentAt);
            rowsWrittenTotal += Number(data.rows) || 0;
            var msgs = Array.isArray(data.messages) ? data.messages : (data.message ? [data.message] : []);
            updateProgress(data.progress || 0);
            msgs.forEach(function (m) { if (m) { logLine(m); } });
            if (data.done) {
                stopPolling();
                hideRunControls();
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
            if (pauseRequested) { enterPaused(); return; }
            schedulePoll();
        }, function (err, isTimeoutLike) {
            if (myGeneration !== pollGeneration) { return; }
            tickInFlight = false;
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
            hideRunControls();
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
            // meaningless (see setModeRadiosDisabled()'s own docblock). Same
            // reasoning for the Build button itself — set disabled at the top of
            // runBuild() and never reset on this path before now, leaving the
            // admin stuck without a full page reload after a real build failure.
            document.getElementById('deployguard-btn-build').disabled = false;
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

    // ── Full Backup run controls: Pause / Continue / Stop / Skip ──────
    // Pause never interrupts a request: it waits for the one in flight to
    // return, then sends no more (two requests working on the same table at
    // once would write the same file twice). "Skip this table" (Settings ->
    // Advanced, Pro) is the way out of a request that never returns: the
    // server records the skip apart from the job state, the stuck request's
    // answer is ignored here (pollGeneration) and refused on the server.

    var pollGeneration  = 0;
    var tickInFlight    = false;
    var pauseRequested  = false;
    var runPaused       = false;
    var currentTable    = '';
    var advancedEnabled = !!(window.deployguard && deployguard.advanced_enabled);

    function runEl(id) { return document.getElementById(id); }

    function resetRunControls(show) {
        pollGeneration++;
        tickInFlight = false;
        pauseRequested = false;
        runPaused = false;
        currentTable = '';
        var wrap = runEl('deployguard-run-controls');
        if (!wrap) { return; }
        runEl('deployguard-btn-pause').textContent = S.pauseButtonText;
        runEl('deployguard-btn-continue').textContent = S.continueButtonText;
        runEl('deployguard-btn-stop').textContent = S.stopButtonText;
        runEl('deployguard-btn-skip-table').textContent = S.skipTableButtonText;
        runEl('deployguard-btn-pause').style.display = '';
        runEl('deployguard-btn-pause').disabled = false;
        runEl('deployguard-btn-continue').style.display = 'none';
        runEl('deployguard-btn-skip-table').style.display = 'none';
        runEl('deployguard-current-table').style.display = 'none';
        runEl('deployguard-paused-note').style.display = 'none';
        wrap.style.display = show ? '' : 'none';
    }

    function hideRunControls() {
        var wrap = runEl('deployguard-run-controls');
        if (wrap) { wrap.style.display = 'none'; }
        currentTable = '';
    }

    // Database stage only: the table the next request works on.
    function showCurrentTable(data) {
        var line = runEl('deployguard-current-table');
        if (!line) { return; }
        var inDb = data && data.tick === 'sql_table' && data.next_tick === 'sql_table' && data.current_table;
        currentTable = inDb ? String(data.current_table) : '';
        line.textContent = inDb ? S.currentTableText(currentTable, data.table_number, data.table_count) : '';
        line.style.display = inDb ? '' : 'none';
        runEl('deployguard-btn-skip-table').style.display = (inDb && advancedEnabled) ? '' : 'none';
    }

    function enterPaused() {
        pauseRequested = false;
        runPaused = true;
        if (pollInterval) { clearTimeout(pollInterval); pollInterval = null; }
        setBuildSpinnerVisible(false);
        var note = runEl('deployguard-paused-note');
        note.textContent = S.pausedText;
        note.style.display = '';
        runEl('deployguard-btn-pause').style.display = 'none';
        runEl('deployguard-btn-continue').style.display = '';
        logLine(S.pausedLog);
        // Lets visitors back in if "Pause the site" was ticked.
        if (jobId) { ajax('deployguard_export_pause', { job_id: jobId }, function () {}, function () {}); }
    }

    function continueRun() {
        if (!runPaused || !jobId) { return; }
        runPaused = false;
        runEl('deployguard-paused-note').style.display = 'none';
        runEl('deployguard-btn-continue').style.display = 'none';
        var pauseBtn = runEl('deployguard-btn-pause');
        pauseBtn.style.display = '';
        pauseBtn.disabled = false;
        pauseBtn.textContent = S.pauseButtonText;
        setBuildSpinnerVisible(true);
        logLine(S.continuedLog);
        // The pause doesn't count as a stall.
        lastProgressChangeAt = Date.now();
        lastProgressFingerprint = null;
        jobActive = true;
        startPolling();
    }

    function wireRunControls() {
        if (!runEl('deployguard-run-controls')) { return; }
        runEl('deployguard-btn-pause').addEventListener('click', function () {
            if (!jobId || runPaused) { return; }
            if (!tickInFlight) { enterPaused(); return; }
            pauseRequested = true;
            this.disabled = true;
            this.textContent = S.pausingText;
        });
        runEl('deployguard-btn-continue').addEventListener('click', continueRun);
        runEl('deployguard-btn-stop').addEventListener('click', function () {
            if (!jobId) { return; }
            // eslint-disable-next-line no-alert
            if (!window.confirm(S.confirmStop)) { return; }
            var idToStop = jobId;
            pollGeneration++;
            jobId = null;
            stopPolling();
            hideRunControls();
            removeStallActions();
            setBuildSpinnerVisible(false);
            ajax('deployguard_export_cancel', { job_id: idToStop }, function () {}, function () {});
            document.getElementById('deployguard-btn-build').disabled = false;
            setModeRadiosDisabled(false);
            showError(S.stoppedText, []);
        });
        runEl('deployguard-btn-skip-table').addEventListener('click', function () {
            if (!jobId || !currentTable) { return; }
            var table = currentTable;
            // eslint-disable-next-line no-alert
            if (!window.confirm(S.confirmSkipTable(table))) { return; }
            var skipBtn = this;
            var clickedAt = Date.now();
            skipBtn.disabled = true;
            ajax('deployguard_export_skip_table', { job_id: jobId, table: table }, function () {
                skipBtn.disabled = false;
                logLine(S.skipTableLog(table));
                // A request sent after the click already sees the skip on the
                // server: leave it be. Abandoning it and sending another would
                // put two requests on the same table.
                if (tickInFlight && tickRequestSentAt >= clickedAt) { return; }
                // Otherwise abandon the request still out (the one stuck on
                // this table) and carry on with the next table.
                pollGeneration++;
                tickInFlight = false;
                removeStallActions();
                document.getElementById('deployguard-error-banner').style.display = 'none';
                lastProgressChangeAt = Date.now();
                lastProgressFingerprint = null;
                if (pollInterval) { clearTimeout(pollInterval); pollInterval = null; }
                if (pauseRequested) { enterPaused(); return; }
                if (!runPaused) {
                    setBuildSpinnerVisible(true);
                    jobActive = true;
                    startPolling();
                }
            }, function (err) {
                skipBtn.disabled = false;
                logLine(err);
            });
        });
    }
    wireRunControls();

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
        // rowsWrittenTotal: a long table (e.g. 300k post meta rows in a
        // Selective Deploy) sends the same progress%, tick and "Exporting post
        // meta…" message on every tick, so without it a healthy export was
        // declared stalled after ~90s and polling stopped (manual test P5-M3).
        // Every database tick reports the rows it wrote; any rows = progress.
        return JSON.stringify([data.progress, data.tick, data.next_tick, data.message, data.messages, data.scanned, rowsWrittenTotal]);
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
            // No &plain=1 — this installer only makes sense paired with the
            // export just built, so its downloaded filename should match
            // that export's own filename the same way the Packages page's
            // own "Download Installer" link already does (see ExportAjax::
            // download_installer()'s $download_name). Previously this was
            // the one place that still downloaded the generic dg-installer.php
            // name, which made it easy to end up with an installer file that
            // no longer visibly pairs with the export it belongs to once
            // both are moved/renamed/collected alongside others.
            installerLink.href = deployguard.admin_url + 'admin-post.php?action=deployguard_download_installer'
                + '&filename=' + encodeURIComponent(name)
                + '&nonce='    + encodeURIComponent(deployguard.nonce);
            installerLink.style.display = '';
        }
        document.getElementById('deployguard-download-wrap').style.display = '';
    }

    // escHtml/formatBytes are now shared — see the aliases at the top of this
    // file. formatBytes now has a GB tier (>= comparisons) it didn't have here
    // before — see util.js's own docblock.

})();
