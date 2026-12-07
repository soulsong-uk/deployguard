/*
 * DeployGuard — centralized user-facing copy for the admin JS files.
 * Every string shown to a user anywhere in export-wizard.js, import-wizard.js,
 * packages.js, import-history.js, and safe-update.js lives here instead of
 * inline in those files, so all of it can be found and edited in one place.
 * Plain, unbundled JS (no build step — see CLAUDE.md) exposing a single
 * global, enqueued before every file that reads from it (see
 * AdminMenu::enqueueAssets() / SafeUpdateAdmin::enqueueAssets()).
 *
 * Static copy is a plain string; copy built from a dynamic value (a count, a
 * filename, etc.) is a small function each call site calls with that value,
 * instead of rebuilding the sentence inline at the call site.
 */
window.DeployGuardStrings = {

    // Shared by assets/js/util.js's classifyHttpError()/ajax() — every screen
    // that enqueues 'deployguard-util' reads these directly, instead of each
    // wizard keeping its own copy (export-wizard.js and import-wizard.js's
    // copies of all 8 of these were already byte-identical apart from one
    // trivial wording difference in errorServerError, normalized to the more
    // generic "operation" here). packages.js and importHistory.js are now
    // migrated too (their own errorUnknown/errorNetwork duplicates removed).
    // Deliberately NOT deleting exportWizard/importWizard's own copies of
    // these same keys yet: import-wizard.js's ajaxFile() (file upload, a
    // separate helper this shared module doesn't cover) still reads
    // S.errorUnknown/S.errorNetwork from its own namespace directly, and
    // export-wizard.js's copies would need the same audit before removal.
    common: {
        errorUnknown: 'Unknown error',
        errorNetwork: 'Network error',
        errorTimedOut: 'This step took too long and your browser gave up waiting for a reply — the server may still be working, or the connection may have been silently dropped.',
        errorInvalidResponse: 'The server sent an unexpected response instead of the usual result — it may have crashed, run out of memory, or been interrupted partway through.',
        errorHttpGeneric: function (status, statusText) { return 'Request failed (HTTP ' + status + (statusText ? ' ' + statusText : '') + ').'; },
        errorGatewayTimeout: function (status) { return 'The server timed out (HTTP ' + status + ') before this step could finish.'; },
        errorServerError: function (status) { return 'The server returned an error (HTTP ' + status + ') and the operation could not continue.'; },
        errorAuthExpired: 'Your session may have expired or you may have been logged out. Try reloading the page and logging in again.',
    },

    packages: {
        typeLabels: {
            plugin_backup: 'Plugin',
            theme_backup:  'Theme',
            full_backup:   'Full Backup',
            selective:     'Content',
            core_backup:   'WP Core',
            media_backup:  'Media Files',
        },
        autoBadgeTitle: 'Created automatically before an update',
        autoBadgeText: 'Auto',
        installerLinkTitle: 'Download the standalone installer for this package. Upload it next to the package without renaming it — its name contains a random code that keeps it hidden.',
        installerLinkText: 'Installer',
        exportButtonText: 'Export',
        restoreButtonText: 'Restore',
        columnType: 'Type',
        columnSize: 'Size',
        columnCreated: 'Created',
        columnDownloads: 'Downloads',
        columnActions: 'Actions',
        groupManual: 'Manual Exports & Backups',
        groupAutomatic: 'Automatic Backups',
        autoRetentionNote: function (days) {
            return 'Deleted automatically after ' + days + ' day' + (days === 1 ? '' : 's') + ' (the most recent for each item is always kept)';
        },
        confirmDelete: function (label) {
            return 'Delete ' + label + '? This cannot be undone.';
        },
        deleteLabelSingle: function (filename) {
            return '"' + filename + '"';
        },
        deleteLabelMultiple: function (count) {
            return count + ' packages';
        },
        // A plain count, not the deleted filenames themselves — a bulk
        // delete's own confirm() dialog already warned this can't be undone,
        // so by the time this notice shows, the list of names is no longer
        // actionable information for the user, just noise (and could get
        // very long for a large bulk delete).
        deletedNotice: function (count) {
            return 'Deleted: ' + count + ' package' + (count === 1 ? '' : 's');
        },
        deleteErrorsNotice: function (list) {
            return 'Some files could not be deleted: ' + list;
        },
        loadFailedError: function (err) {
            return 'Failed to load packages: ' + err;
        },
        // Accessible names for controls that otherwise have none — a bare
        // checkbox has no visible text of its own, so a screen reader would
        // announce only "checkbox, not checked" with no indication of WHICH
        // package/group it applies to.
        selectPackageLabel: function (name) {
            return 'Select ' + name;
        },
        viewContentsButtonText: 'View Contents',
        loadingContents: 'Loading…',
        noContentsAvailable: 'No details available for this package.',
        bundledBadge: 'Bundled',
        downloadBadge: 'From WordPress.org',
        postTypesLine: function (types) {
            return 'Post types: ' + types.join(', ');
        },
        termCountLine: function (count) {
            return count + ' term' + (count === 1 ? '' : 's') + ' (menus, categories, tags, etc.)';
        },
        // Menus-only selective export (content.post_types === [], .include_menus
        // === true — see PackageSummary::postsCategory()'s own docblock for why
        // this shape guarantees every post/term here is menu-related, never
        // real page/post content). categorySummaryLine()'s own 'posts' case
        // below inlines the equivalent top-line wording directly (rather than
        // calling one of these) since nothing else in this file relies on
        // cross-referencing a sibling key from inside a value function; these
        // remaining helpers are used by packages.js's detail-view renderer,
        // in place of the generic "N posts/page(s)/item(s)" + termCountLine
        // wording that reported live told a user their Navigation Menus-only
        // export contained "104 posts" and "7 terms (menus, categories,
        // tags, etc.)".
        menuCountLabel: function (count) {
            return count + ' navigation menu' + (count === 1 ? '' : 's') + ':';
        },
        menuItemCountLabel: function (count) {
            return count + ' menu item' + (count === 1 ? '' : 's') + ':';
        },
        menuLocationCountLine: function (count) {
            return count + ' menu location' + (count === 1 ? '' : 's') + ' assigned.';
        },
        // Mixed case: menus included ALONGSIDE real post types selected.
        // Every ID is still a real ID either way — there's no per-ID
        // type mapping in the manifest to split them cleanly (see
        // PackageSummary::postsCategory()'s own docblock) — so this is a
        // note appended to the existing generic wording rather than a
        // full re-framing like the menus-only case above.
        menuMixedNote: 'This also includes the navigation menu items and menu definitions for the menus selected below, counted in the totals above.',
        attachmentCountLine: function (count) {
            return count + ' media attachment' + (count === 1 ? '' : 's');
        },
        allMediaNote: function (includeImageSizes) {
            return 'All media files in the uploads directory are included.'
                + (includeImageSizes ? ' Generated image sizes are included.' : ' Image sizes will be regenerated on import.');
        },
        // One summary line per category — the collapsed-by-default text shown
        // before a category's detail is expanded. Shapes here must match
        // PackageSummary::build()'s per-category return arrays exactly (see
        // that class's own docblocks for what each field honestly represents,
        // e.g. why posts.post_count has no per-type breakdown).
        categorySummaryLine: function (key, cat) {
            switch (key) {
                case 'plugins':
                    return cat.count + ' plugin' + (cat.count === 1 ? '' : 's')
                        + ' (' + cat.bundled_count + ' bundled, ' + cat.download_count + ' from WordPress.org)';
                case 'themes':
                    return cat.count + ' theme' + (cat.count === 1 ? '' : 's') + ' (bundled)';
                case 'posts':
                    // Menus-only shape — see menuSummaryLine()'s own comment.
                    // Mixed (menus + real post types) keeps the generic
                    // wording below; menuMixedNote in the detail view covers
                    // that case instead. Not calling this.menuSummaryLine()/
                    // a sibling-key reference here — nothing else in this
                    // file relies on `this` binding inside a value function,
                    // so this stays consistent with the rest of the file
                    // rather than depending on always being invoked as
                    // S.categorySummaryLine(...).
                    if (cat.include_menus && !cat.post_types.length) {
                        return cat.term_count + ' navigation menu' + (cat.term_count === 1 ? '' : 's')
                            + ' (' + cat.post_count + ' menu item' + (cat.post_count === 1 ? '' : 's') + ')';
                    }
                    return cat.post_count + ' post' + (cat.post_count === 1 ? '' : 's') + '/page(s)/item(s)';
                case 'files':
                    return cat.count + ' file' + (cat.count === 1 ? '' : 's') + ' in package';
                case 'settings':
                    return cat.count + ' setting' + (cat.count === 1 ? '' : 's') + '/option(s)';
                case 'database':
                    return cat.count + ' database table' + (cat.count === 1 ? '' : 's');
                case 'media':
                    return 'Media files';
                default:
                    return null;
            }
        },
    },

    importHistory: {
        // Matches PackageAjax/ExportManager's package-type vocabulary exactly (see
        // packages.js's own TYPE_LABELS) — swap/upsert are aliased to the same
        // Full Backup/Content labels used there, for entries recorded before
        // Plugin/Theme/Core Backup restores started being tracked here too (see
        // ImportManager::recordBackupRestoreHistory()); those already store the
        // real type string directly, no aliasing needed.
        typeLabels: {
            swap:          'Full Backup',
            upsert:        'Content',
            plugin_backup: 'Plugin',
            theme_backup:  'Theme',
            core_backup:   'WP Core',
            media_backup:  'Media Files',
        },
        statusLabels: {
            pending:     'Pending',
            accepted:    'Accepted',
            rolled_back: 'Rolled Back',
            expired:     'Auto-accepted',
            superseded:  'Superseded',
            restored:    'Restored',
        },
        loadFailedError: function (err) {
            return 'Failed to load imports: ' + err;
        },
        // Accessible name for each row's delete checkbox — see packages.js's
        // selectPackageLabel() for the identical reasoning. Built from the
        // type label + created date rather than imp.id (a raw YmdHis
        // timestamp string, meaningless read aloud).
        selectImportLabel: function (typeLabel, dateStr) {
            return 'Select ' + typeLabel + ' import from ' + dateStr;
        },
        acceptButtonText: 'Accept',
        rollbackButtonText: 'Rollback',
        columnCreated: 'Created',
        columnType: 'Type',
        columnSummary: 'Summary',
        columnStatus: 'Status',
        columnResolution: 'Actions / Resolution',
        closeButtonText: 'Close',
        tableSingular: 'table',
        tablePlural: 'tables',
        pluginSingular: 'plugin',
        pluginPlural: 'plugins',
        themeSingular: 'theme',
        themePlural: 'themes',
        noDetails: '—',
        confirmAccept: 'Accept this import? This finalizes it and removes the rollback backup.',
        acceptedNotice: 'Import accepted.',
        confirmRollback: 'Are you sure you want to rollback? This reverts the database changes from this import. Files already written to disk (media, plugin, or theme files, if any) are not affected and will remain as imported.',
        // Same wording as importWizard's rollbackCompleteAlert below — matched
        // deliberately so the two Rollback buttons (here and on the Import
        // Wizard's own Step 4) give identical feedback.
        rollbackCompleteAlert: 'Rollback complete. The database changes from this import have been reverted. Files already written to disk, if any, are not affected.',
        confirmDeleteHistory: function (count) {
            return 'Delete ' + count + ' history ' + (count === 1 ? 'entry' : 'entries') + '? This only removes the log entry — no site data is changed either way. This cannot be undone.';
        },
        deletedHistoryNotice: 'Deleted the selected history entries.',
        noneSelectedError: 'Select at least one entry first.',
    },

    importWizard: {
        errorUnknown: 'Unknown error',
        errorNetwork: 'Network error',
        errorGatewayTimeout: function (status) { return 'The server timed out (HTTP ' + status + ') before this step could finish.'; },
        errorServerError: function (status) { return 'The server returned an error (HTTP ' + status + ') and the import could not continue.'; },
        errorHttpGeneric: function (status, statusText) { return 'Request failed (HTTP ' + status + (statusText ? ' ' + statusText : '') + ').'; },
        errorInvalidResponse: 'The server sent an unexpected response instead of the usual result — it may have crashed, run out of memory, or been interrupted partway through.',
        errorAuthExpired: 'Your session may have expired or you may have been logged out. Try reloading the page and logging in again.',
        suggestionContactHost: 'If this keeps happening, your hosting provider may have a strict execution time limit on requests — ask them to raise it, or try again during lower server load.',
        suggestionRetry: 'A slow server or momentary network issue can sometimes succeed on a second attempt — it may be worth trying again.',
        beforeUnloadWarning: 'A restore is running or an import decision is pending. Leaving now may interrupt it or leave changes unresolved.',
        importStalledNote: function (seconds) {
            return 'No response from the server for ' + seconds + 's — the import may still be working on a large step, or it may have stopped.';
        },
        diviCacheClearing: 'Clearing…',
        diviCacheCleared: 'Divi\'s static CSS cache has been cleared.',
        diviCacheClearFailed: function (message) {
            return 'Could not clear Divi\'s cache: ' + message;
        },
        uploadHttpError: function (status) {
            return 'Server returned HTTP ' + status + '. The file may exceed your server\'s upload size limit (check PHP upload_max_filesize / post_max_size).';
        },
        restoringFromNote: function (filename) {
            return 'Restoring from: ' + filename;
        },
        importFileLabel: 'Import file:',
        pleaseSelectFile: 'Please select a file.',
        selectedFileLabel: function (name) { return 'Selected: ' + name; },

        labelSourceSite: 'Source Site',
        labelWpVersion: 'WP Version',
        labelPackageMode: 'Package Mode',
        modeLabels: {
            plugin: 'Plugin Backup',
            theme: 'Theme Backup',
            core: 'Core Backup',
            media: 'Media Files',
            full: 'Full Backup',
            selective: 'Selective Deploy',
        },
        mediaBackupFilesRow: function (includeImageSizes) {
            return includeImageSizes
                ? 'All uploads, including every generated image size'
                : 'All uploads (originals only — other sizes are regenerated during restore)';
        },
        mediaBackupNotice: 'This package restores your uploads folder only — no database changes will be made.',
        labelPlugins: 'Plugins',
        noPluginsRecorded: 'No plugins recorded.',
        labelThemes: 'Themes',
        noThemesRecorded: 'No themes recorded.',
        labelDirectories: 'Directories',
        labelTables: 'Tables',
        tablesCount: function (n) { return n + ' database tables'; },
        labelFiles: 'Files',
        filesRow: function (includeCore) {
            return 'wp-content directory' + (includeCore ? ' + WordPress core' : '');
        },
        labelPostTypes: 'Post Types',
        labelPosts: 'Posts',
        labelMenus: 'Menus',
        labelMediaFiles: 'Media Files',
        labelSettings: 'Settings',
        settingsCount: function (n) { return n + ' option(s)'; },
        labelPluginFiles: 'Plugin Files',
        labelThemeFiles: 'Theme Files',
        labelContent: 'Content',
        noContentSelected: 'No content selected.',
        yes: 'Yes',

        urlMismatchNotice: function (sourceHtml, destHtml) {
            return '<strong>URL mismatch detected.</strong> Source: <code>' + sourceHtml + '</code> → Destination: <code>' + destHtml + '</code>. URLs will be replaced automatically.';
        },
        potentialConflictsHeading: 'Potential conflicts:',
        fullBackupNotice: '<strong>Full backup detected.</strong> Restoring this package will replace ALL site content including users and orders.',
        pluginBackupNotice: '<strong>Plugin backup detected.</strong> Only the backed-up plugin directories will be overwritten. No database changes will be made.',
        themeBackupNotice: '<strong>Theme backup detected.</strong> Only the backed-up theme directories will be overwritten. No database changes will be made.',
        coreBackupNotice: '<strong>Core backup detected.</strong> Only wp-admin and wp-includes will be overwritten. No database changes will be made.',
        restoreBlockedNotice: '<strong>Restore blocked.</strong> Fix the errors listed in the compatibility table before proceeding.',

        // Was "Restore Compatibility" — renamed once this same table started
        // rendering for every import mode, not just a full_backup restore.
        restoreCompatibilityHeading: 'Compatibility Check',
        noPluginInfo: 'No plugin information found in this package.',
        columnPlugin: 'Plugin',
        columnInstalledImport: 'Installed → Import',
        selectAll: 'Select all',
        // Same wording as the Packages page's own bundledBadge/downloadBadge
        // (packages.js) — kept as a separate copy in this namespace rather
        // than cross-referenced, matching this file's existing convention of
        // not reaching into a sibling top-level key from inside a value.
        bundledBadge: 'Bundled',
        downloadBadge: 'From WordPress.org',
        themesWillBeRestored: 'The following themes will be restored:',
        columnTheme: 'Theme',
        noThemeInfo: 'No theme information found in this package.',
        directoriesWillBeRestored: function (dirsHtml) {
            return 'The following directories will be restored: <code>' + dirsHtml + '</code>';
        },

        restoredItem: function (name) { return 'Restored: ' + name; },
        pluginFilesRestored: 'Plugin files restored.',
        pluginFilesRestoredTitle: 'Plugin Files Restored!',
        pluginFilesRestoredText: 'Plugin files have been restored. No database changes were made — rollback is not applicable.',
        restoredTheme: function (slug) { return 'Restored theme: ' + slug; },
        themeFilesRestoredTitle: 'Theme Files Restored!',
        themeFilesRestoredText: 'Theme files have been restored. No database changes were made.',
        coreRestoredTitle: 'WordPress Core Restored!',
        coreRestoredText: 'Core files have been restored. No database changes were made.',
        mediaFilesRestoredTitle: 'Media Files Restored!',
        mediaFilesRestoredText: 'Your uploads folder has been restored. No database changes were made.',
        importCompleteTitle: 'Import Complete!',
        settingsAppliedDirectlyText: 'Settings were applied directly to the database — there was no other content to preview first. Rollback can still undo just this settings change.',
        nothingToReviewText: 'No content required a database change, so nothing needed review — rollback is not applicable.',
        completeLabel: 'Complete',

        navMenusLabel: 'Navigation Menus',
        ambiguousIntro: '<strong>Some imported pages have the same ID as a page here but a different web address (slug).</strong> Usually either the page was renamed on the source (same creation date: update it in place), or each site made its own new page and they happen to share an ID (different creation date: add it as a new page so the page already here is kept). The likely choice is pre-selected for each one:',
        ambiguousLooksRenamed: 'Same creation date: looks like the same page, renamed.',
        ambiguousLooksDifferent: 'Different creation date: looks like a different page.',
        columnIncoming: 'Incoming',
        columnCurrentlyOnSite: 'Currently on this site',
        columnChoice: 'Choice',
        untitled: '(untitled)',
        createAsNewPage: 'Create as new page',
        updateInPlace: function (title) { return 'Update "' + title + '" in place'; },
        // ConflictResolver already filters out the non-decidable cases this
        // screen used to show (see ConflictResolver::NON_DECIDABLE_POST_TYPES's
        // own docblock) — this is just transparency for whatever genuinely
        // ambiguous row remains, so a real cross-type collision (were one ever
        // to reach this screen) is visible rather than silently looking like a
        // same-type rename.
        postTypeNote: function (type) { return type ? ' (' + type + ')' : ''; },
        // Transparency for the "currently on site" column when the live row
        // happens to be trashed — most trashed same-object matches never reach
        // this screen at all (ConflictResolver::isSameSlugIgnoringTrashSuffix()
        // resolves them in place), but a genuinely ambiguous row (e.g. a
        // post_type mismatch) can still legitimately be trashed.
        trashNote: function (status) { return status === 'trash' ? ' (in trash)' : ''; },

        stagedTables: function (count) {
            return 'Staged: <strong>' + count + ' tables</strong> ready to replace live data.';
        },
        largePackageAdvisory: function (sizeText) {
            return 'This package is ' + sizeText + '. For very large sites, restoring via the standalone installer (download it from the Packages page) can be more resilient than this in-admin restore if your host has a short execution time limit.';
        },
        mediaFilesLine: 'Media files',
        pluginFilesLine: function (list) { return 'Plugin files: ' + list; },
        themeFilesLine: function (list) { return 'Theme files: ' + list; },
        alreadyWrittenToDiskNote: function (lines) {
            return '<strong>Already written to disk this import:</strong> ' + lines + ' — these are not affected by Confirm &amp; Apply below.';
        },
        settingsLine: function (n) { return 'Settings: ' + n + ' option(s)'; },
        importedHeading: 'Imported:',
        deployedLabel: 'Deployed!',
        liveBeforeCount: function (n) { return ' (this site had ' + n + ' before)'; },
        waitingChoicesTitle: 'Action needed: choices to make before this import finishes',
        waitingChoicesText: 'Some incoming content matches content on this site in a way DeployGuard cannot decide on its own. Make the choices below, then click Confirm & Apply to Live. Until then, the pages, posts and menus in this package are not on the site.',
        waitingFullRestoreTitle: 'Action needed: confirm to finish the restore',
        waitingFullRestoreText: 'The files are restored, but the database is not replaced until you click Confirm Full Restore below. Check the options, then confirm or cancel.',
        waitingSiteOffline: 'Your site is offline to visitors until you confirm or cancel.',
        waitingSiteOnline: 'Visitors can still use the site while this waits; only you see this step.',
        confirmFullRestore: 'Are you absolutely sure? This will replace ALL database tables and files on the live site.',
        restoreCompleteLabel: 'Restore complete!',
        fullRestoreDoneText: 'The backup has been restored. To keep it, or to roll the database back to how it was, go to the Imports page (you may need to log in again first, since the restore replaced this site\'s user accounts). Rollback undoes database changes only; restored files stay.',
        restoringInProgress: 'Applying the full restore… this can take a while on a large database. Please don\'t close this page.',
        // Appended to restoringInProgress once a second while the swap
        // request is in flight — mirrors exportWizard's scanningElapsedSuffix
        // below for the same reason: a full-table-swap AJAX call is a single
        // blocking request with no tick loop to report real progress from,
        // so a ticking elapsed-time count is the only concrete feedback
        // available for a large database that can genuinely take minutes.
        restoringElapsedSuffix: function (seconds) { return ' (' + seconds + 's)'; },
        regenThumbsStarted: 'This backup was made without generated image sizes — DeployGuard is regenerating them in the background now. You can leave this page; a notice in the admin toolbar will show while it\'s still running.',
        regenThumbsStartedScoped: function (n) { return 'Regenerating image sizes for the ' + n + ' media file(s) this import added… You can leave this page; a notice in the admin toolbar will show while it\'s still running.'; },
        regenThumbsProgress: function (checked, regenerated) { return 'Regenerating missing image sizes… (' + checked + ' checked, ' + regenerated + ' regenerated so far)'; },
        regenThumbsSkippedNote: function (skipped) { return skipped + ' attachment(s) needed more than one attempt to reach within a server time limit, but were caught before this run finished.'; },
        fullRestorePluginsLockedNotice: 'Disabling plugins immediately after a Full Restore is a DeployGuard Pro feature — this package was created by a free-tier site.',
        confirmAccept: 'Accept this import? This finalizes it and removes the rollback backup.',
        acceptedAlert: 'Import accepted. The rollback backup has been removed.',
        confirmRollback: 'Are you sure you want to rollback? This reverts the database changes from this import. Files already written to disk (media, plugin, or theme files, if any) are not affected and will remain as imported.',
        rollbackCompleteAlert: 'Rollback complete. The database changes from this import have been reverted. Files already written to disk, if any, are not affected.',
        // Settings and files are written while the import runs, before the
        // preview — so what Cancel can promise depends on what the package held.
        confirmCancelImport: function (hasSettings, hasFiles) {
            var msg = 'Cancel this import? Staged content will be discarded.';
            if (hasSettings) { msg += ' Settings this import already wrote will be put back.'; }
            if (hasFiles) { msg += ' Files it already copied to this site stay in place.'; }
            if (!hasSettings && !hasFiles) { msg += ' Nothing on the live site has been changed.'; }
            return msg;
        },
        settingsAlreadyAppliedNote: function (n) {
            return '<strong>Already applied this import:</strong> ' + n + ' setting(s) — Cancel puts them back; Confirm &amp; Apply keeps them.';
        },
        cancelImportFailedError: function (err) {
            return 'Could not cancel this import: ' + err;
        },

        notInstalledArrow: function (importVersion) { return 'not installed → ' + importVersion; },
        versionArrow: function (current, importVersion) { return current + ' → ' + importVersion; },
        verboseToggleFailedError: function (err) {
            return 'Could not update Verbose Logging: ' + err;
        },

        ambiguousTermsIntro: '<strong>Some imported categories, tags, or other terms share an ID with different existing content</strong> — a term ID is shared across every taxonomy on this site, so this can affect content of a completely different type (e.g. a tag colliding with a category). Choose how to handle each one:',
        inTaxonomy: function (taxonomy) { return '(' + taxonomy + ')'; },
        updateChoiceLabel: 'Update (recommended — keeps a separate, safe ID)',
        replaceChoiceLabel: function (liveDisplay) { return 'Replace ' + liveDisplay + ' with this term'; },
    },

    safeUpdate: {
        beforeUnloadWarning: 'A backup is still running. Leaving now will interrupt it.',
        modalTitle: 'Safe Update',
        closeButton: 'Close',
        preparing: 'Preparing…',
        requestFailed: function (message) { return 'Request failed: ' + message; },
        errorGatewayTimeout: function (status) { return 'The server (or a proxy in front of it) timed out while building the backup (HTTP ' + status + '). Try backing up fewer plugins/themes at once.'; },
        errorAuthExpired: 'Your session may have expired or you may have been logged out. Try reloading the page and logging in again.',
        errorServerError: function (status) { return 'The server returned an error (HTTP ' + status + ') and the backup could not continue.'; },
        errorHttpGeneric: function (status, statusText) { return 'Request failed (HTTP ' + status + (statusText ? ' ' + statusText : '') + ').'; },
        errorInvalidResponse: 'The server sent an unexpected response instead of the usual result — it may have crashed, run out of memory, or been interrupted partway through.',
        errorTimedOut: 'This step took too long and your browser gave up waiting for a reply — the server may still be working, or the connection may have been silently dropped.',
        backupFailedStatus: 'Backup failed.',
        noChangesMadeLog: 'No changes were made. Use the standard Update button to update without a backup.',
        noChangesMadeAutoBackupLog: 'No changes were made. To update without a backup, untick this type (Plugins, Themes or WordPress Core) under DeployGuard → Settings → Auto-backup, or untick "Block the update if the backup fails" there.',
        backupCompleteStatus: 'Backup complete.',
        backupSavedLog: 'Backup saved. Applying update…',
        tickError: 'Tick error.',
        initFailed: 'Init failed.',
        noJobIdReturned: 'No job ID returned.',
        backingUpStatus: 'Backing up…',
        initialisingStatus: 'Initialising…',
        proLockedAlert: function (actionLabel) {
            return actionLabel + ' is a DeployGuard Pro feature. See DeployGuard → Settings → Upgrade.';
        },
        proSuffix: function (label) { return label + ' (Pro)'; },
        safeBackupCheckboxLabel: ' Safe Backup',
        bundleFilesCheckboxLabel: ' Bundle plugin files',
        bundleFilesCheckboxTitle: 'On: the backup contains the plugin\'s real files and can be restored with no internet connection. Off: it records only the plugin\'s slug and version, and restoring re-downloads that exact version from WordPress.org. Plugins not available there are always bundled either way.',

        safeUpdateActionLabel: 'Safe Update',
        safeUpdatePluginsButton: 'Safe Update Plugins',
        selectPluginToUpdate: 'Please select at least one plugin to update.',
        backingUpPlugin: function (slug) { return 'Backing up ' + slug + '…'; },
        backingUpPluginsCount: function (n) { return 'Backing up ' + n + ' plugins…'; },

        safeUpdateThemesButton: 'Safe Update Themes',
        selectThemeToUpdate: 'Please select at least one theme to update.',
        noThemeTickedForBackup: 'No themes are ticked for Safe Backup, so nothing was updated. Tick Safe Backup for at least one selected theme, or use Update Themes to update without a backup.',
        backingUpTheme: function (slug) { return 'Backing up theme ' + slug + '…'; },
        backingUpThemesCount: function (n) { return 'Backing up ' + n + ' themes…'; },
        autoBackupOnNote: 'DeployGuard – Automatic backups are on: each update is backed up before it runs.',
        autoBackupOverriddenNote: 'DeployGuard – Automatic backups are off for this page: updates you start here run without a backup.',
        autoBackupBundledStatus: 'Bundle plugin files is ON.',
        autoBackupRepoStatus: 'Bundle plugin files is OFF.',
        autoBackupChangeLink: 'Change backup settings',
        autoBackupSwitchLabel: 'Override for this page',
        autoBackupSwitchHint: 'Skips the backup for updates started on this page only. Your settings don\'t change.',
        oneThemeAtATime: 'Safe Update backs up one theme at a time. Tick Safe Backup for just one of the selected themes.',
        severalThemesIsPro: 'DeployGuard Pro backs up several themes in one go. See DeployGuard → Settings → Upgrade.',

        safeUpdateWordPressButton: 'Safe Update WordPress',
        backingUpCore: 'Backing up WordPress core…',

        reinstallingSlug: function (slug) { return 'Reinstalling ' + slug + '…'; },
        reinstallFailedLog: 'Reinstall failed.',
        reinstallLabel: 'Reinstall',
        pluginReinstallActionLabel: 'Plugin Reinstall',
        doneReloadingStatus: 'Done. Reloading…',
        reinstallFailedStatus: 'Reinstall failed.',
        reinstallingBatch: function (n) { return 'Reinstalling ' + n + ' plugin' + (n > 1 ? 's' : '') + '…'; },
        doneCounts: function (succeeded, failed) {
            return 'Done: ' + succeeded + ' succeeded, ' + failed + ' failed.';
        },
        processingItem: function (slug, idx, total) {
            return 'Processing ' + slug + ' (' + idx + '/' + total + ')…';
        },
        selectPluginToReinstall: 'Please select at least one WordPress.org-hosted plugin to reinstall.',

        attachFailureNotice: '<p>DeployGuard: the Safe Update / Reinstall UI did not attach to this page as expected — WordPress admin markup may have changed. Safe Update, Reinstall, and related backup-before-update protections may not be available here.</p>',
    },

    exportWizard: {
        allItemsValue: 'all items',
        buildSummaryPosts: 'Posts',
        buildSummaryPlugins: 'Plugins',
        buildSummaryThemes: 'Themes',
        buildSummaryExcludedFolders: 'Excluded folders',
        buildSummaryOther: 'Also included',
        buildSummaryCount: function (n, singular, plural) {
            return n + ' ' + (n === 1 ? singular : (plural || singular + 's'));
        },
        errorUnknown: 'Unknown error',
        errorNetwork: 'Network error',
        errorGatewayTimeout: function (status) { return 'The server timed out (HTTP ' + status + ') before this step could finish.'; },
        errorServerError: function (status) { return 'The server returned an error (HTTP ' + status + ') and the operation could not continue.'; },
        errorHttpGeneric: function (status, statusText) { return 'Request failed (HTTP ' + status + (statusText ? ' ' + statusText : '') + ').'; },
        errorInvalidResponse: 'The server sent an unexpected response instead of the usual result — it may have crashed, run out of memory, or been interrupted partway through.',
        errorAuthExpired: 'Your session may have expired or you may have been logged out. Try reloading the page and logging in again.',
        errorTimedOut: 'This step took too long and your browser gave up waiting for a reply — the server may still be working, or the connection may have been silently dropped.',
        // Distinct from errorTimedOut: the server IS responding normally (no
        // network-level failure), but the export's own progress hasn't moved
        // in this long — most likely a stuck server-side loop, but possibly
        // just a very slow phase. See handleStall()'s own docblock for why
        // this doesn't auto-cancel the way a real timeout does.
        errorExportStalled: function (duration) {
            return 'This export hasn\'t made any visible progress in over ' + duration + '. It may have stalled on the server, or it may just be unusually slow.';
        },
        checkStatusButtonText: 'Check Status',
        cancelExportButtonText: 'Cancel Export',
        stallCanceledText: 'Export canceled.',
        // Full Backup run controls (export-wizard.js wireRunControls()).
        tableLeftOutLabel: '(left out: Settings → Advanced)',
        tableLeftOutRows: '—',
        tablesLeftOutSummary: function (n) { return n + ' more table' + (n === 1 ? ' is' : 's are') + ' left out (Settings → Advanced).'; },
        pauseButtonText: 'Pause',
        continueButtonText: 'Continue',
        stopButtonText: 'Stop',
        skipTableButtonText: 'Skip this table',
        pausingText: 'Pausing after the current step…',
        pausedText: 'Paused. Nothing is running on the server. Continue picks up where it stopped. Keep this tab open: a paused backup is removed after 4 hours, and a closed tab cannot resume it.',
        pausedLog: 'Backup paused.',
        continuedLog: 'Backup continued.',
        confirmStop: 'Stop this backup? What has been built so far is deleted.',
        stoppedText: 'Backup stopped. Nothing was saved.',
        currentTableText: function (table, number, count) {
            return 'Reading table ' + table + (number && count ? ' (' + number + ' of ' + count + ')' : '');
        },
        confirmSkipTable: function (table) {
            return 'Skip ' + table + '? This backup will not contain it. Restoring the backup keeps the copy of the table already on the destination as it is (or none, on an empty server).';
        },
        skipTableLog: function (table) { return 'Skipping table ' + table + ' at your request.'; },
        advancedTablesNote: function (tables) {
            return 'Settings → Advanced leaves ' + tables.length + ' table' + (tables.length === 1 ? '' : 's') + ' out of this backup: ' + tables.join(', ') + '. Restoring it keeps the copies of those tables already on the destination.';
        },
        scanningInProgress: 'Scanning… this can take several minutes on a large site.',
        // Appended to scanningInProgress once a second while a scan runs — a
        // scan has no real progress percentage to report (see
        // showScanningIndicator()'s own comment), so a ticking elapsed-time
        // count is the only concrete feedback available for a WordPress.org
        // plugin-availability check that can genuinely run long.
        scanningElapsedSuffix: function (seconds) { return ' (' + seconds + 's)'; },
        suggestionDatabaseOnly: 'Try "Database Only" to skip scanning wp-content files entirely.',
        suggestionExcludeFolders: 'Exclude large folders (e.g. uploads, cache, node_modules) using Exclude Folders below, then try again.',
        suggestionFewerPostTypes: 'Select fewer post types, or narrow down to specific pages.',
        suggestionUncheckFiles: 'Uncheck Media, Theme Files, or Plugin Files below if they\'re not needed for this deploy.',
        suggestionIncludePluginFiles: 'On a slow server or NAS, tick "Include Plugin Files" — it skips the WordPress.org plugin lookup, which is the slowest part and can time out.',
        suggestionFewerBackupItems: 'Back up fewer plugins or themes at once, or run separate backups for each.',
        suggestionContactHost: 'If this keeps happening, your hosting provider may have a strict execution time limit on requests — ask them to raise it, or try again during lower server load.',
        suggestionRetry: 'A slow server or momentary network issue can sometimes succeed on a second attempt — it may be worth trying again.',
        beforeUnloadWarning: 'A backup is still running. Leaving now will interrupt it.',
        singlePageViewButton: 'Single-page view',
        stepByStepWizardButton: 'Step-by-step wizard',

        notIncluded: 'Not included',
        noneSelected: 'None selected',
        none: 'None',
        noneFound: 'None found',
        labelContent: 'Content',
        labelNavigation: 'Navigation',
        labelMedia: 'Media',
        labelFiles: 'Files',
        labelSettings: 'Settings',
        labelExcludedExtensions: 'Excluded Extensions',
        wizardStepLabels: {
            content: 'Content',
            navigation: 'Navigation',
            files: 'Files',
            settings: 'Settings',
            review: 'Review',
        },
        wpRootSectionLabel: 'WordPress root/',
        // Generalized from what used to be a Pages-only picker (Recent/All
        // tabs, checkbox list) to every selectable post type — see
        // export-wizard.js's item-picker module.
        selectSpecificItems: 'Select specific items…',
        hideItemSelection: 'Hide selection',
        typeWithNames: function (label, names) { return label + ' (' + names + ')'; },
        noItemsFound: 'No items found.',
        thModified: 'Modified',
        pickerStatus: function (selected, total) { return selected + ' of ' + total + ' selected'; },
        pickerAllSelected: function (total) { return 'All ' + total + ' items will be exported.'; },
        pickerLoadMore: 'Load more',
        pickerLoadFailed: 'Could not load the item list.',
        selectItemsOrUncheckError: function (types) { return 'Please select at least one item for: ' + types + ' — or uncheck those content types.'; },

        changesFirstRun: 'DeployGuard hasn’t tracked a deploy from this site yet. Once this export finishes, it’ll remember what was included so next time it can show you exactly what’s changed.',
        changesNothingChanged: 'Nothing appears to have changed since your last deploy.',
        changesSinceLastDeploy: 'Since your last deploy:',
        changesMenuLabel: 'Navigation Menu changed',
        changesMediaLabel: function (n) { return n + ' media file' + (n === 1 ? '' : 's') + ' added'; },
        changesPluginsLabel: function (n) { return n + ' plugin' + (n === 1 ? '' : 's') + ' changed'; },
        changesThemesLabel: function (n) { return n + ' theme' + (n === 1 ? '' : 's') + ' changed'; },
        // Same feature/wording as Selective Deploy's own
        // selective_include_plugin_files_desc (src/Strings.php) — kept as a
        // separate constant since Tracking Deploy's panel is client-rendered
        // (this file) rather than server-rendered (Strings::get()), not a
        // different behavior. See that string's own comment for why this
        // says "import" not "install" and omits the "warning shown here"
        // clause Full/Plugin Backup's wording has.
        trackingIncludePluginFilesLabel: 'Include Plugin Files',
        trackingIncludePluginFilesDesc: 'Include plugin files (can be large). Plugins confirmed available on WordPress.org are re-downloaded during import if not included. Always fetches the exact version currently installed on this site. Custom, commercial, or unarchived plugins are always included as real files regardless of this checkbox.',
        // Same feature/reasoning as Full/Plugin Backup's own
        // include_plugin_files_pro_notice (src/Strings.php) — this checkbox
        // stays checked and disabled on Free/wporg.
        trackingIncludePluginFilesProNotice: 'Unchecking this to shrink your package by re-downloading confirmed plugins from WordPress.org during restore instead is a DeployGuard Pro feature — plugin files always stay included on Free.',
        showChangedListLabel: 'Show list',
        // Expandable per-plugin breakdown of Plugin Settings' own changed
        // options (Tracking/Selective Deploy) — 'Other' matches the same
        // "can't identify it" bucket OptionsWhitelist's own plugin_settings
        // catch-all already uses at the option-ownership level (see its class
        // docblock); here it's just surfaced instead of collapsed away.
        whichPluginSettingsChanged: 'Which plugin settings changed?',
        otherPluginSettingsLabel: 'Other',
        pluginSettingCount: function (n) { return n + ' setting' + (n === 1 ? '' : 's'); },
        includeRelatedMediaLabel: 'Also include related media',
        includeNewMediaHeading: 'Newly Added Media',
        includeNewMediaLabel: function (n) { return 'Also include the ' + n + ' newly added media file' + (n === 1 ? '' : 's'); },
        selectTheseChanges: 'Select these',
        undoTrackingUpdate: 'Undo last tracking update',
        undoTrackingConfirm: 'This restores the change tracker to what it was before your last export. Continue?',
        undoTrackingFailedError: 'Could not undo the tracking update.',

        trackingUnavailable: 'Tracking Deploy requires DeployGuard Pro with Change Tracking enabled.',
        noTitle: '(no title)',
        trackingPagesHeading: function (n) { return n + ' page' + (n === 1 ? '' : 's') + ' changed:'; },
        trackingMediaHeading: function (n) { return n + ' new media file' + (n === 1 ? '' : 's') + ':'; },
        trackingTypeChanged: function (count, label) { return count + ' ' + label + ' changed'; },
        trackingSettingsChanged: function (label) { return label + ' changed'; },
        resetBaselineButton: 'Reset Current Export Baseline',
        resetBaselineExplanation: 'Already deployed everything above some other way? Reset the baseline instead of exporting it again.',
        resetBaselineConfirm: 'Reset the export baseline? DeployGuard will mark everything currently on this site as already deployed — nothing will show as "changed" the next time you open this page until you make further edits. This only affects DeployGuard\'s own tracking data; nothing on this site or any destination site is changed or deleted.',
        resetBaselineFailedError: 'Could not reset the tracking baseline.',
        resetSelectedButton: 'Reset Selected',
        resetSelectedConfirm: 'Mark only the currently checked items as up to date, without exporting anything? Unchecked items will keep showing as changed.',
        tooltipMoreInfo: 'More info',
        // Settings-group label/short_description/description text is NOT here —
        // it's localized from OptionsWhitelist::getGroups() into
        // window.deployguard.option_groups_info (see AdminMenu.php), the single
        // source of truth also used by Selective Deploy's PHP-rendered tooltips.
        // Edit that file's group definitions, not this one, for that text.
        navigationMenusValue: 'Navigation menus',
        allUploads: 'All uploads',
        filesForSelectedPostsOnly: 'Files for selected posts only',
        themeFilesWithNames: function (names) { return 'Theme files (' + names + ')'; },
        themeFilesNoneSelected: 'Theme files (none selected)',
        themeFilesAllThemes: 'Theme files (all themes)',
        pluginFilesValue: 'Plugin files',
        pluginFilesWithNames: function (names) { return 'Plugin files (' + names + ')'; },
        pluginFilesNoneSelected: 'Plugin files (none selected)',
        pluginFilesAllPlugins: 'Plugin files (all plugins)',
        selectAtLeastOneToExport: 'Please go back and select at least one item to export.',
        rootFolderHint: '(WordPress\'s own wp-admin/wp-includes are controlled by "Include WordPress Core Files" above, not listed here)',
        couldNotLoadFolderList: 'Could not load folder list.',
        // Mirrors src/Strings.php's 'scanning_folders' — that PHP string only
        // renders the loading paragraph's initial text once, at page load;
        // this JS copy is needed to restore it after a prior failed refresh
        // left couldNotLoadFolderList showing (see loadFolderGrid()).
        scanningFolders: 'Scanning folders…',
        excludeFolderPlaceholder: 'e.g. uploads/client-files',

        labelDatabase: 'Database',
        allTablesValue: 'All tables',
        databaseOnlyFilesValue: 'Not included (Database Only)',
        labelWpCoreFiles: 'WordPress core files',
        wpCoreFilesIncludedValue: 'Included (wp-admin, wp-includes, index.php, wp-config.php, and the rest of the WordPress root)',
        labelPluginFiles: 'Plugin files',
        pluginFilesIncludedValue: 'Included (all installed plugins)',
        pluginFilesRepoValue: 'Not included for plugins confirmed available on WordPress.org — re-downloaded during install. Other plugins (custom, commercial, or an unarchived version) are still included.',
        labelImageSizes: 'Generated image sizes',
        imageSizesIncludedValue: 'Included (every thumbnail/medium/large size)',
        imageSizesRegenValue: 'Not included — only originals are backed up; other sizes are regenerated during restore.',
        labelWpContent: 'wp-content/',
        labelOtherRootFolders: 'Other WordPress-root folders',
        labelExcludedFolders: 'Excluded folders',

        selectAtLeastOneItemError: 'Please select at least one item to export.',
        relatedMediaModeError: 'The "Files for selected posts only" mode requires at least one post type, Navigation Menus, or Settings group to be selected.',
        selectThemeOrUncheckError: 'Please select at least one theme, or uncheck Theme Files.',
        selectPluginOrUncheckError: 'Please select at least one plugin, or uncheck Plugin Files.',
        selectThemeToBackup: 'Please select at least one theme to back up.',

        filesApprox: function (bytesFormatted) { return 'Files: ~<strong>' + bytesFormatted + '</strong>'; },
        columnTable: 'Table',
        columnRows: 'Rows',
        columnPostType: 'Post Type',
        columnCount: 'Count',
        tablesRowsSummary: function (tableCount, totalRows) {
            return '<strong>' + tableCount + ' tables</strong>, ' + totalRows + ' total rows.';
        },
        navigationMenusCount: function (n) { return 'Navigation menus: <strong>' + n + '</strong>'; },
        settingsToExportCount: function (n) { return 'Settings to export: <strong>' + n + '</strong>'; },
        groupCountFound: function (n) { return ' (' + n + ' found)'; },

        selectPluginToBackup: 'Please select at least one plugin to back up.',
        doneLog: 'Done!',
        downloadLinkText: function (name, sizeFormatted) { return 'Download ' + name + ' (' + sizeFormatted + ')'; },
        startAnotherExportButton: 'Start Another Export',
        verboseToggleFailedError: function (err) {
            return 'Could not update Verbose Logging: ' + err;
        },
    },

};
