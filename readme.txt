=== DeployGuard ===
Contributors: Jainanda
Tags: deploy, backup, migration, staging, restore
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.8.85
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A deployment & update workflow for WordPress: push what changed, test, keep or roll back, recover from broken updates, dynamic user data intact.

== Description ==

WordPress has never had a real deploy workflow — moving changes from staging to live shouldn't mean risking live orders, accounts, or data. DeployGuard lets you push exactly what changed — pages, menus, media, plugins, themes, settings — while leaving everything dynamic on the live site untouched. Matching is slug-based, so re-running a deploy updates the right content instead of duplicating it, and every selective import can be rolled back if something doesn't look right.

It also solves the other moment that keeps developers and site owners up at night: the update that breaks the site. Back up a plugin or theme with one click before you update it, and — critically — restore it via a standalone installer that runs independently of WordPress itself. If an update takes down wp-admin, you're not locked out of your own recovery path.

Full Backup restores fetch WordPress core through the installer if it's not already included, matching the original version when it's still available — so backups don't need to bundle core at all. Smaller packages, faster backups, without giving up a clean, complete restore.

= Key Features =

* **Selective Deploy** — export and import specific post types, navigation menus, media, and settings; conflict resolution matches by slug so re-running a deploy updates existing content instead of duplicating it.
* **Full Backup** — a complete database and file export, usable as a safety net before a selective deploy or as a standalone site backup.
* **Plugin Backup / Theme Backup** — back up every installed plugin or theme before updating them.
* **Standalone Installer** — Full, Plugin, Theme, and Core Backup packages can be restored on any server via a self-contained installer script, independent of whether DeployGuard is installed there.
* **Rollback** — undo a selective deploy's database changes if something doesn't look right, no separate manual backup required.
* **Safe Update** — update any plugin from the Plugins screen, or a theme from Dashboard → Updates, with a backup taken first, so an update that breaks your site is one restore away.
* **Update Notifications** — get emailed when an update completes, including which backup package(s) were created as a result, and suppress WordPress's own bare completion email to avoid duplicates.
* **Polylang Compatibility** — language assignments and per-language content travel correctly, not just the raw post data.


= Why Not a Full-Site Migration Plugin? =

Tools built for whole-site cloning are the wrong shape for a routine content deploy — restoring one overwrites every table, including the live site's own orders, users, and memberships. DeployGuard is built specifically for the opposite case: moving just the content and settings you actually changed, safely, as often as you need to.

== Installation ==

1. Upload the `deployguard` folder to `/wp-content/plugins/`, or install directly via Plugins → Add New.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to DeployGuard in the admin sidebar to configure your first deploy or backup.

== Frequently Asked Questions ==

= Does DeployGuard overwrite my live orders, users, or memberships? =
No. Selective Deploy only touches the content types you choose to export (pages, menus, media, settings, etc.). Dynamic data — orders, user accounts, memberships — is never part of a deploy.

= What happens if an update breaks my site? =
Use Safe Update on the Plugins screen, or on Dashboard → Updates for a theme, and the plugin or theme is backed up before it updates. If the site goes down afterward, the standalone installer can restore that backup independently of WordPress — so you're not locked out of your own recovery path even if wp-admin is inaccessible.

= Does the backup include WordPress core? =
Not by default. The standalone installer can fetch the matching WordPress core version on restore, keeping backup packages smaller and faster to create.

= Is this a migration/cloning plugin? =
Not primarily. Full Backup can move or clone an entire site — that capability is there — but it's built as a safety net and disaster-recovery tool, not the plugin's main workflow. The everyday, repeatable tool is Selective Deploy: it pushes only what changed and leaves the destination's own orders, accounts, and other dynamic data untouched, which is the opposite of what a full-site migration overwrites by default.

= Which settings does DeployGuard NOT deploy or track as changed? =
Selective Deploy's settings groups (WordPress Settings, Widgets, Divi, User Roles, Theme Settings, Plugin Settings) and the "since your last deploy" change tracker both work from the standard WordPress options store. A few things fall outside that on purpose:

* **Settings a plugin keeps in its own database tables.** Most plugins store settings the standard way, but some keep them in custom tables instead. Those settings are neither exported by a settings deploy nor flagged by change tracking. DeployGuard deliberately never reads or writes another plugin's private tables, since their contents are usually site-specific state (backup history, run logs, encryption keys) rather than portable configuration.
* **Dynamic data.** Orders, user accounts, memberships, form entries, and similar live data are never part of a deploy or the change tracker.
* **Caches, logs, secrets, and one-time markers.** Auto-regenerated CSS/asset caches, activity logs, site-specific keys, and install/upgrade markers from common plugins are filtered out so they don't show up as false "settings changed" activity.

If a plugin's settings matter for your dev-to-live workflow and it stores them in a custom table, move that data with a Full Backup, or change the setting directly on the live site.

= Which database tables does a Full Backup include? =
Every table that belongs to this site — the ones whose names start with the site's table prefix (usually wp_), including tables created by your plugins. If several sites share one database, the other sites' tables are never included. A plugin that creates its tables without the WordPress prefix (rare, and against WordPress's own guidelines) won't be backed up.

= Will a backup or export of a busy site match one exact moment? =
Only if nothing changes while it runs. A backup or Selective/Tracking Deploy export reads the database one table at a time, so an order, sign-up or edit made during those seconds may be only partly included. For a backup that matches one exact moment, run it at a quiet time, or tick "Pause the Site While the Database Is Read": visitors see a short "back in a minute" page, and new orders, sign-ups and scheduled tasks wait until the database has been read (usually seconds to a minute). Files are copied afterwards with the site back up, and if the export fails or is cancelled the site comes back straight away. Other administrators can still work in wp-admin, so ask them to wait.

= Can someone download my backups from the web? =
Backups are stored in wp-content/deployguard-packages/. On Apache and LiteSpeed, DeployGuard blocks web access to that folder automatically. Every backup's file name also ends in a random code, so it can't be found by guessing.

On nginx, which ignores those Apache rules, ask your host to add this to the site's server block so the folders can't be reached at all:

`location ~* ^/wp-content/deployguard-(packages|imports|tmp|quarantine)/ { deny all; }`

== Changelog ==

= 1.8.85 =
* Change: The site pause option is now on the scan results screen, next to Build Package, since it applies while the package is built.

= 1.8.84 =
* Add: Full Backups and Selective/Tracking Deploys can take the site offline while the database is read, so an export of a busy live site matches one exact moment. The site comes back on its own if the export fails or is cancelled.
* Change: During restores, shop checkouts, outside apps and scheduled tasks now wait as well as visitor pages.

= 1.8.83 =
* Fix: Deployed site logos now show on the destination, and Rollback puts the previous logo back.
* Fix: Deployed pages keep their images when the destination stores uploads in a different folder.
* Fix: An import that loses its package file part-way now stops and puts the settings back, instead of finishing with nothing restored.
* Fix: Large exports are no longer stopped by a false "export has stalled" warning.
* Change: Clearer messages when an import can no longer be applied, and when settings use images that aren't included or are missing.
* Change: With automatic backups on, the normal Update buttons now show the backup running first; single-file plugins update without one.

= 1.8.82 =
* Fix: Menu imports are now all-or-nothing: if an import fails part-way, your site keeps its existing menus and content instead of being left with no menus.

= 1.8.81 =
* Housekeeping: Internal maintenance.

= 1.8.80 =
* Fix: "Automatic updates only" now really means that. You no longer get an email for updates you run yourself with "Update now" or Safe Update.

= 1.8.79 =
* Fix: Import Wizard no longer turns a setting, post or postmeta value of exactly "NULL" into an empty database NULL on import

= 1.8.78 =
* Add: Security tab option to automatically quarantine hidden plugins found by the hourly scan, emailing a list of what was quarantined instead of a scan report (manual Scan Now still only reports)
* Change: Admin Account Reset on Restore moved to the end of the Security tab

= 1.8.77 =
* Fix: Plugin Settings change tracking false-flagged PMPro (visits/views/logins/library-conflicts) and Divi builder-cache options as 'changed' with no user action - excluded as diagnostic/cache noise
* Security: excluded PMPro payment-gateway secret keys (Stripe/Braintree/Payflow/2Checkout/reCAPTCHA) from Selective Deploy's Plugin Settings group
* Change: Settings -> Features 'Safe Update Default' is now a single 'Bundle plugin files' checkbox matching the Plugins-page checkbox's own wording, instead of an unrelated-looking radio pair

= 1.8.76 =
* Fix: imports and restores never updated Change Tracking's baseline, so freshly-imported content immediately showed as 'changed' on the destination's own next Tracking Deploy check - now baselined precisely per import/restore path
* Add: the Import Wizard's compatibility check (WordPress/PHP/DeployGuard version comparison) now runs for every import mode, not just Full Backup

= 1.8.75 =
* Fix: a re-deployed post whose destination copy was in the Trash was wrongly flagged as an ID conflict (WordPress renames a trashed post's slug) - now recognised and updated in place
* Fix: Selective Deploy's Import Wizard plugin restore picker only listed bundled plugin files, hiding any plugins fetched from WordPress.org instead - both are now shown and can be individually excluded

= 1.8.74 =
* Fix: Plugin Backup / Full Backup timed out on slow servers (e.g. a NAS) while checking plugins on WordPress.org - lookups now run in parallel batches and are cached per plugin
* Add: suggest ticking 'Include Plugin Files' on slow servers, in the option descriptions and in timeout error hints
* Fix: Export results page no longer shows the 'What will be exported' heading twice
* Add: Plugin Backup and Theme Backup results page lists the selected plugins/themes

= 1.8.73 =
* Add: Import wizard and standalone installer show the package file name at the top of the page
* Add: Export 'Building package' panel shows a summarised recap of selected posts, plugins and themes with expandable details
* Change: Full Backup 'other root folders' start ticked (excluded) on a fresh session
* Change: Post-import image-size regeneration is scoped to just the imported media files (up to 1000 attachments, otherwise the full-library scan)

= 1.8.72 =
* Fix: navigation menu items could lose their position under a submenu (e.g. "Courses") after import if the submenu's own item happened to collide with unrelated content on the destination and get reassigned a new ID - the item's children now correctly follow it to its new position instead of falling to the top level

= 1.8.71 =
* Add: the "Also include newly added media files" checkbox on the Selective Deploy changes banner now works on its own, in its own section, instead of only taking effect after clicking "Select these"
* Add: the image-regeneration admin-bar message is now short ("Regeneration Finished") with the full breakdown moved to a dismissible box on the Cleanup tab instead, which clears itself automatically when a new pass starts
* Fix: the Export Wizard's "Step-by-step wizard" toggle button no longer stays visible on every step - only on the first step, where switching to single-page view doesn't lose any step-specific choices already made
* Fix: a Selective Deploy import could leave a just-created navigation menu invisible on sites with a persistent object cache, since the raw database merge never told WordPress's own menu/post caches to refresh
* Add: a post-import warning now appears if a resolved navigation menu can't actually be found on the site right after import, for any reason, instead of failing silently

= 1.8.70 =
* Fix: a menus-only Selective Deploy import's ambiguous-match screen could offer to overwrite unrelated WordPress revision rows on the destination with menu-item data - it now only asks about genuine page/post ID collisions

= 1.8.69 =
* Add: Confirm Full Restore now shows a spinner and elapsed-time note while a large database is being restored, with a longer timeout so it isn't mistaken for a hang
* Fix: a Selective Deploy export containing only Navigation Menus showed "posts" and "taxonomies" in the Packages page's View Contents popup instead of menus - the exported data was always correct, only the display was wrong

= 1.8.68 =
* Add: the "Regenerate Missing Image Sizes" admin-bar notice now stays visible with a summary and a dismiss "x" once a run finishes, instead of just vanishing
* Fix: the admin-bar dismiss "x" showed as an empty box instead of an icon - it's now a plain text character with no icon-font dependency

= 1.8.67 =
* Add: an opt-in "Create or reset an admin account" step for Full Backup restores (Pro), on both the standalone installer and the in-admin Import Wizard, so you're never locked out after a restore replaces your user accounts
* Fix: the admin account password reset silently never ran at all - WordPress escapes every posted value, and the JSON was decoded before that escaping was undone
* Fix: Database Only Full Backup imports no longer show the "regenerating thumbnails in the background" notice, since a database-only restore never includes any media files to regenerate
* Fix: the "Clear Divi Static CSS Cache" button is no longer shown after a Full Restore, since that restore can invalidate the current session and make the button fail
* Fix: the Accept and Rollback buttons are no longer shown after a Full Restore for the same session-invalidation reason - use the Imports page instead, as the on-screen note already explains

= 1.8.66 =
* Add: a "Clear Divi Static CSS Cache" button and note on the Import Wizard's completion screen, since Divi never notices content DeployGuard writes directly into the database and won't refresh its own generated-CSS cache on its own
* Fix: the Packages page's bulk-delete notice now shows a plain count ("Deleted: 3 packages") instead of listing every deleted filename, which isn't actionable once the files are gone

= 1.8.65 =
* Fix: import compatibility checklist's ambiguous "Plugin version" row relabeled to "DeployGuard version" so it's clear which plugin the check refers to
* Fix: Full Backup database-only imports failing when a table does not exist on the destination (e.g. a plugin not installed there) - now falls back to the schema captured in the export
* Fix: the standalone installer loader could pair with the wrong package when more than one sits in the same restore folder, failing its "Package valid" check
* Add: Import Wizard's progress bar now has the same tick-driven activity spinner as the standalone installer, showing clearly when an import has stalled
* Fix: Database Only Full Backup packages no longer list plugins, files, or media in the Packages page's "View Contents" popup that were never actually included
* Fix: Selective/Tracking Deploy packages now correctly show a plugin in "View Contents" even when its files were fetched from WordPress.org instead of bundled

= 1.8.64 =
* Fix: exporting media without generated image sizes now also drops leftover thumbnail files from sizes that are no longer used, shrinking the export further
* Fix: the Cleanup tab's own progress numbers could disagree with the admin toolbar's after a page refresh — it now points to the admin toolbar for the live count instead of showing a second, possibly-stale number

= 1.8.63 =
* Fix: a PDF with its thumbnail already correctly generated could still be reported as missing and regenerated every single time, because WordPress doesn't record a PDF's file path the same way it does for images
* Fix: the note about PDFs needing a thumbnail no longer names a specific cause, since it can be more than one thing depending on the server

= 1.8.62 =
* Fix: the Regenerate/Pause/Resume/Cancel buttons could all show at once on some sites, due to other plugin/theme CSS overriding how they're hidden
* Change: the Regenerate Missing Image Sizes button is now greyed out rather than hidden while a pass is running or paused, so the other buttons don't shift position

= 1.8.61 =
* Add: "Regenerate Missing Image Sizes" now tells you when a PDF needs a thumbnail but the server's ImageMagick setup can't generate one, instead of silently skipping it
* Fix: the "could not be regenerated" summary now appears on its own line instead of running together with the rest of the message
* Fix: the Pause, Resume, and Cancel buttons on Cleanup now correctly reflect whether a regeneration pass is actually running or paused, including after reloading the page

= 1.8.60 =
* Fix: "Regenerate Missing Image Sizes" can now build missing PDF preview thumbnails too, not just image sizes, on servers whose PHP supports it
* Change: image regeneration now works through the most recently added media first instead of oldest first
* Fix: the "regenerating images" indicator in the admin toolbar no longer jumps to a different position when the page is refreshed
* Add: Pause, Resume, and Cancel controls for "Regenerate Missing Image Sizes" on the Cleanup tab

= 1.8.59 =
* Fix: "Regenerate Missing Image Sizes" could run forever without ever fixing every image — attachments a batch ran out of time to reach are no longer silently skipped, the run now keeps going until it genuinely catches up
* Fix: two regeneration passes running at once (e.g. the admin bar's auto-resume alongside the Settings tab) no longer double up and slow each other down
* Fix: an attachment whose original file is missing is now reported as permanently unfixable instead of identically to a failure that might succeed on retry
* Fix: an image imported with its responsive sizes never generated at all is now detected and regenerated, instead of being silently skipped forever
* Fix: the Cleanup tab now detects a standalone installer file even after it's been renamed
* Fix: the Export Wizard's "Download Installer" button now names the download after its paired export, matching the Packages page

= 1.8.58 =
* Add: standalone installer now has a dark mode toggle (follows the OS by default, remembered per browser)
* Add: standalone installer shows an activity spinner during file extraction and database import that keeps spinning while the restore is progressing and pauses if it stalls
* Add: standalone installer's install log has a "Show detailed log" checkbox — per-table and per-file progress lines are collapsed to a summary line unless ticked
* Change: Doc: readme FAQ explaining which settings change tracking and settings deploy do not detect (plugins that store settings in their own database tables, dynamic data, caches/logs/secrets)

= 1.8.57 =
* Add: new Security tab (Settings, 6th tab) detects plugin folders/files hidden from WordPress's own Plugins screen (no valid plugin header) - a common way malware disguises itself - with hourly automated scanning, email alerts, a manual Scan Now button, and a quarantine/restore/permanent-delete workflow for anything flagged

= 1.8.56 =
* Add: "Select specific pages" is now available for every selectable post type, not just Pages, with rows loading lazily so large post types stay fast
* Fix: Selective Deploy's "Select these" per-item narrowing was silently ignored on every real request (WordPress's automatic $_POST slashing broke the JSON payload) - every checked post type exported in full regardless of narrowing
* Fix: unchecking "Also include related media" before clicking "Select these" no longer leaves "Files used by post types" stuck checked

= 1.8.55 =
* Add: Tracking/Selective Deploy now show which plugin's settings changed as an expandable per-plugin list under Plugin Settings, with unidentified options grouped as "Other"
* Add: "Plugin Settings changed" now shows a count of the individual settings that changed

= 1.8.54 =
* Fix: a single new media upload could cause a Selective/Tracking Deploy export to include the whole media library instead of just the new or related file
* Fix: Tracking Deploy's "media changed" count no longer cleared after a successful export that included the changed media
* Fix: Selective Deploy could show a changed media file with no way to actually select and export it

= 1.8.53 =
* Change: moved the Misc settings tab after Cleanup
* Change: bold the whole line (name, "Plugin:"/"Theme:" prefix, and version) for each item in the Daily Update Summary email
* Change: "Delete Auto-backups After" now defaults to 30 days instead of never

= 1.8.52 =
* Add: option to replace WordPress's native per-update emails with the Daily Summary digest
* Change: split On Uninstall's "Remove All Data" checkbox into separate Remove All Data (settings/database, on by default) and Remove Packages (off by default) options
* Fix: dark-mode text contrast issues on several admin screens, including list content inside data tables that was previously illegible
* Change: reworked the Import Wizard's Conflict Strategy explainer - moved it under the dropdown, rewrote its wording, and added a "Good to Know" summary
* Fix: numerous accessibility and mobile-responsiveness improvements across the admin UI (screen reader labels, keyboard focus, touch-friendly layouts)

= 1.8.51 =
* Fix: "Since your last deploy" and the Tracking Deploy panel didn't detect changes to User Roles & Capabilities settings
* Fix: thumbnail regeneration could report "done" while some detected-missing image sizes were actually left unregenerated, with no indication a re-run was needed
* Fix: Packages "View Contents" always showed 0 attachments for a related-media selective package
* Fix: exporting a large number of Settings could time out or exhaust memory in a single tick - now paginated like every other export step
* Fix: added deterministic ordering to paginated export queries, preventing a row from being silently skipped or duplicated by activity on a live site during export
* Fix: a very large site's exported post/attachment ID list could produce an oversized database query - post IDs are now streamed and queried in bounded batches
* Fix: Packages "View Contents" could show a fatal error instead of a clean message for a malformed package manifest
* Fix: a Customizer-set logo/header image with "Include Media Files" unticked incorrectly blocked the whole export instead of just showing an advisory
* Fix: deleted packages could leave an orphaned .meta file behind; a maintenance pass now also cleans up any already-orphaned ones
* Housekeeping: removed unconditional debug logging from the Safe Update script on the Plugins/Updates screens
* Fix: two similarly-named plugin/theme folders could collide onto the same internal temp file during a multi-item Backup, corrupting one directory's file list
* Security: selective export requests now validate requested settings and media mode against the real whitelist rather than trusting the request
* Fix: a malformed export request could cause an uncaught error instead of a clean message
* Fix: related-media Selective Deploy could miss non-image documents (Word, Excel, ZIP, CSV, etc.) linked only by URL in content
* Fix: a still-pending Import History entry could theoretically be pushed out of the 50-entry history list by a long run of other restores
* Fix: WordPress's own update-completed email and DeployGuard's replacement could both go silent for the same update in rare edge cases
* Housekeeping: additional defensive hardening against corrupted or unexpected stored data in a few maintenance/history routines

= 1.8.50 =
* Fix: choosing "Replace" for an ambiguous term collision could silently delete an unrelated destination category/tag/menu term's taxonomy row (and its post associations), unrecoverable by rollback, due to a term_taxonomy unique-key collision the fix now resolves correctly

= 1.8.49 =
* Fix: an optional SQL file legitimately absent from a package (e.g. options.sql when no settings were exported) was falsely logged as an extraction failure
* Fix: a pending import's Accept/Rollback decision could become unreachable or permanently stuck after a partial-failure or all-skipped import
* Fix: rollback could silently destroy a backup table and report success even when the restore itself had failed
* Fix: rollback now removes content an import newly added, not just restores content it overwrote, so a rollback is actually complete

= 1.8.48 =
* Fix: a Selective Deploy import with no actual term, nav, or category changes could leave an empty dgrd_tmp_term_relationships staging table behind after accepting
* Fix: large SQL files in a package (e.g. WooCommerce product attribute/term/option data) could silently fail to extract during import instead of erroring, since the whole file was read into memory at once - extraction now streams to disk in chunks regardless of file size
* Fix: a PHP warning from a nonexistent property meant Selective Deploy imports that included media files never correctly triggered the post-import missing-thumbnail check
* Add: diagnostic logging (under WP_DEBUG) when import accept skips a staging table, to make this kind of issue traceable from the PHP error log

= 1.8.47 =
* Fix: Deploy Change Tracking's "Reset Current Export Baseline" description and confirmation text described the opposite of what it actually does
* Fix: Divi Library content could keep showing as "changed" in Deploy Change Tracking no matter how many times the baseline was reset, since Divi's Library post type wasn't loaded on the admin-ajax/admin-post requests those actions use
* Change: shortened the internal prefix used for temporary/backup database tables during import (deployguard_ to dgrd_) to leave more headroom within MySQL's 64-character table name limit

= 1.8.46 =
* Add: Packages screen "View Contents" button shows an expandable summary of what's inside each package (plugins, themes, posts, files, settings, database, media), including whether each plugin is bundled or will be restored via WordPress.org
* Add: Safe Update can now choose, per update (with a default in Settings), whether to bundle a plugin's real files or just its version info for a WordPress.org re-download on restore, for smaller backups
* Fix: export log said "Found 0 files to include" for backups made entirely of WordPress.org-restorable plugins, reading as broken - it now reports how many plugins will be fetched from WordPress.org instead

= 1.8.45 =
* Change: moved "Regenerate Missing Image Sizes" from the Misc tab to a new, always-visible Cleanup tab
* Add: an admin toolbar indicator shows live progress whenever an image-size regeneration is running, whether triggered manually or automatically after a restore
* Fix: refreshing or navigating away during an image-size regeneration used to permanently lose progress and leave the toolbar indicator stuck — it now persists a resume point and automatically continues on the next admin page load
* Add: an interrupted or superseded image-regeneration pass is now flagged to the user instead of silently discarded
* Add: the Import Wizard now announces when image-size regeneration is running in the background after a restore, with live progress

= 1.8.44 =
* Fix: a JS crash (missing null-check) in the Export Wizard could interrupt page state after selecting Full Backup mode
* Fix: Full Backup on large sites could get permanently stuck mid-export with no error shown, caused by an unbounded single-request system-zip call
* Fix: a latent stuck-cursor bug where a file list shorter than its recorded count could spin for thousands of ticks instead of completing
* Change: Selective Deploy's plugin-files/media system-zip archiving is now resumable and batched instead of a single unbounded call
* Change: removed the "Chunked Build" checkbox for Full Backup — both scanning and archiving are now always chunked, since there's no longer a reason to leave either off

= 1.8.43 =
* Fix: WooCommerce rollback silently skipped tables (64-char identifier limit + FK constraint name collision)
* Fix: deselecting WordPress.org-hosted plugins during import had no effect
* Fix: chunked Full Restore could crash with "Rollback point missing" due to a stale object cache after a raw table swap
* Fix: chunked scan on large sites could silently drop files (dead cache-exclude rule, undetected disk-full writes, stall-watchdog false positive)
* Add: adaptive per-tick execution-time budget derived from the host's own limits; fixed chunked-scan files being skipped/duplicated when site files change mid-scan
* Security: an empty destination URL in the standalone installer's Full Restore could wipe the site's siteurl/home — now rejected with a clear error first
* Fix: the Wizard's "Show detailed log" checkbox was permanently overwriting the global Verbose Logging setting instead of only affecting the current run
* Change: reworded a plugin-availability warning, added default Full Backup exclude patterns, aligned picker checkboxes, added an activity indicator during export

= 1.8.42 =
* Add: Export Wizard now detects a build that has stopped making progress (even when the server keeps responding normally) and offers to check its status or cancel it, instead of the wizard appearing to hang indefinitely

= 1.8.41 =
* Fix: Selective Deploy no longer silently drops categories/tags/menu links on sites with 2,000+ term relationships
* Fix: standalone installer's URL rewrite no longer risks blanking every source-URL occurrence when the destination URL is empty
* Fix: standalone installer's plugin-download step no longer loops indefinitely on multi-plugin Full Backup restores
* Fix: chunked Full Backup exports no longer silently omit files on large sites, and now survive a brief network blip instead of aborting
* Fix: Full Backup's Exclude Folders picker now correctly scopes to wp-content subfolders instead of matching a same-named folder anywhere in the tree (e.g. a plugin's own internal cache folder)
* Fix: Plugin Backup could fail to build on the WordPress.org release
* Fix: Export/Import wizards, Packages, and Import History screens now show a clear timeout error instead of hanging on a slow or dropped connection
* Fix: theme picker on the Full Backup screen now displays correctly on narrow browser windows
* Security: hardened nonce and capability checks across import/export AJAX endpoints

= 1.8.40 =
* Add: "Include Plugin Files" and "Include Generated Image Sizes" checkboxes are now hidden entirely on the wordpress.org build (rather than shown disabled with an upgrade notice), matching wordpress.org's guideline against in-plugin upsell nagging; the standalone Free build keeps the disabled-with-notice version
* Fix: build.bat now pauses on every error exit, not just on success, so the console window doesn't close before an error message can be read
* Fix: a descriptive code comment that happened to contain the literal build-strip marker tokens was breaking wporg builds (a false "nested marker" error) — reworded to stop the build script's marker scanner from misreading it

= 1.8.39 =
* Add: "Include Plugin Files" and "Include Generated Image Sizes" are now Pro-only everywhere they appear (Full Backup, Plugin Backup, Media Files, Selective Deploy, Tracking Deploy) — enforced server-side, not just in the UI, so a crafted request can't bypass it on Free/wporg
* Fix: automatic pre-update plugin backups now always bundle real plugin files instead of silently relying on a WordPress.org re-fetch during restore, matching their own safety-first design intent
* Add: dev-only "(Pro)" badge shown next to every Pro-gated feature when logged in as the plugin's own developer, to make Free/Pro boundaries visible while working in the Pro source tree
* Add: redesigned the Settings screen's Upgrade tab with a hero section and an icon-based feature-card grid for Free and Pro, viewable by the developer on the Pro build without switching to a Free build
* Add: dark-mode support for the Upgrade tab's feature-card panels, matching the rest of DeployGuard's existing dark-mode styling

= 1.8.38 =
* Add: new "Media Files" export type for backing up the whole uploads folder on its own, with the same "Include Generated Image Sizes" option as Full Backup — restorable via both the Import Wizard and the standalone installer
* Add: Selective Deploy's media option is now "Files used by post types" (the old whole-library "all uploads" mode was removed)
* Add: "Include Plugin Files" option for Selective Deploy and Tracking Deploy, re-downloading confirmed WordPress.org plugins during import instead of bundling them, always using the exact version installed here (no "latest version" choice, unlike Plugin Backup)
* Fix: a Full Backup restored through the in-admin Import Wizard (as opposed to the standalone installer) now also re-downloads WordPress.org plugins that were excluded via "Include Plugin Files", instead of leaving them missing on disk after restore
* Fix: Full Backup's Exclude Folders picker now rescans available folders immediately before every Scan and Build, instead of only when first switching to Full Backup mode, so it no longer offers deleted folders or misses newly created ones
* Fix: the Export Wizard's "type of deploy" radio buttons no longer become selectable again once a build finishes
* Add: an animated spinner and live elapsed-time counter next to every Scan button, since a WordPress.org plugin-availability check can take a long time with no other progress feedback
* Fix: DeployGuard's own admin panels, notices, and package/import lists now switch to dark grey under third-party WordPress dark-mode plugins instead of staying white
* Change: Plugin Backup's "Version to Fetch" section is now hidden (not just disabled) when "Include Plugin Files" is checked; on Selective Deploy, Theme Settings moved directly after Theme Files
* Housekeeping: standardized and corrected the "Include Plugin Files" description text across Full Backup, Plugin Backup, Selective Deploy, and Tracking Deploy to accurately reflect each mode's real behavior

= 1.8.37 =
* Add: new "Include Plugin Files" option for Full Backup — plugins confirmed available on WordPress.org can be left out of the backup and re-downloaded from WordPress.org during install instead, shrinking backup size; warns if a plugin's exact installed version is no longer archived there so it's included as a real file instead
* Fix: restoring a Full Backup through the in-admin Import (as opposed to the standalone installer) now always skips DeployGuard's own plugin folder, since overwriting its own running files mid-restore risked corrupting the import
* Housekeeping: Full Backup's WordPress.org plugin-availability check no longer runs twice in a row (once during scan, again when the export starts) — the scan's result is now reused, so a site with many plugins no longer waits through the same check twice

= 1.8.36 =
* Fix: Safe Update could fail with a JSON error when backing up many plugins at once (e.g. 17) — the combined backup job's file-listing and archiving steps ran as one unchunked call that could exceed the server's execution or reverse-proxy timeout; Plugin/Theme/Core Backup jobs now always build in chunks like Full Backup's optional Chunked Build setting, and Safe Update's own error handling now shows a real message instead of a raw JSON parse error and cleans up a failed job's temp files immediately
* Add: Tracking Deploy now also detects a plugin or theme that was changed by manually replacing its files (FTP, a plugin ZIP re-upload, etc.) even when its version number didn't change, using the same modification-time approach already used for pages/posts

= 1.8.35 =
* Fix: package name fields (Tracking Deploy, Full Backup, Plugin Backup, Theme Backup) no longer bleed a typed name across different browser tabs/windows — now per-tab only via sessionStorage instead of localStorage/a site-wide option, and every mode gets a real editable default instead of a bare placeholder
* Fix: a new install (or one upgraded from Free/wporg to Pro in place) could get permanently stuck showing no tracked changes on Selective Deploy while Tracking Deploy still showed items, because the deploy tracker was never lazily seeded; also fixed narrowed Tracking Deploys silently marking whole post types/the whole media library as deployed instead of just the items actually exported
* Add: Tracking Deploy's "N plugins/themes changed" now has a "Show list" disclosure revealing which ones
* Housekeeping: addressed a wporg Plugin Check compliance pass (nonce/sanitization, direct-database-query, and other lint warnings) across ~40 files with justified, documented exceptions where the underlying pattern is already safe

= 1.8.34 =
* Fix: "Email on Update" for Plugins & Themes no longer stays effectively on when the setting was never explicitly saved, and an auto-update run no longer lists unrelated earlier plugins' backup files in a later plugin's notification email
* Add: optional Daily Summary email — one digest per day of every update (manual, Safe Update, or automatic), sent at an admin-chosen hour regardless of the other Email on Update settings, skipped on days with no updates

= 1.8.33 =
* Fix: cancelling an import no longer leaves maintenance mode stuck — ImportManager::cancel() now clears both the per-request .maintenance file (in case an earlier tick was killed before its own cleanup ran) and the continuous front-end maintenance flag, matching what rollback() already does

= 1.8.32 =
* Add: optional "Chunked Build (Large Sites)" setting for Full Backup — spreads the file-listing walk and archive building across multiple requests instead of one continuous process, avoiding a reverse-proxy timeout on very large sites; off by default, opt-in only

= 1.8.31 =
* Add: Export and Import Wizards now show clear, actionable error messages (with mode-specific suggestions) for server/gateway errors like a 504 timeout, instead of silently failing with no feedback
* Fix: a failed or abandoned export/import job now automatically cleans up its temporary tables, staging files, and job state instead of leaving them until the hourly cleanup cron catches them hours later
* Change: bump WordPress "Tested up to" to 7.1

= 1.8.30 =
* Security: DeployGuard's own plugin files are now always excluded from Plugin Files (Selective Deploy) and Plugin Backup exports, including Safe Update's internal pre-update backup of DeployGuard itself - restoring DeployGuard's own files onto a running site (the normal case, since dev and live both already run it) risked corrupting the plugin mid-import

= 1.8.29 =
* Add: Plugin Files (Selective Deploy) and Plugin Backup now support selecting individual plugins, matching Theme Files/Theme Backup's existing pickers
* Add: Tracking Deploy now tracks and narrows exports to individual changed plugins instead of all-or-nothing
* Fix: selective import's Overwrite by Slug conflict resolution mismatched a page duplicated in dev (new ID, old slug) against its edited original (same ID, new slug) - the duplicate silently overwrote the live original while the original was wrongly flagged as a new page; both now resolve correctly when exported together
* Fix: Export Wizard no longer leaves the page scrolled to the bottom (looking blank) after clicking Scan, Build, or Back

= 1.8.28 =
* Fix: Tracking Deploy's package name field now defaults to "{site-root}-tracked" in both its placeholder and the actual generated filename when left blank, instead of the generic "-content" default it shared with Selective Deploy

= 1.8.27 =
* Fix: Tracking Deploy's Reset Selected and Reset Baseline buttons silently re-rendered in place with no visible confirmation, making a successful reset look like it did nothing
* Add: Start Another Export button on the completed-export download panel that reloads the page, so a finished Tracking Deploy export's baseline reset is visible instead of requiring a manual page reload

= 1.8.26 =
* Fix: locked Export Wizard mode-selector radios no longer dim the currently-selected export type, only the other unreachable options

= 1.8.25 =
* Fix: Export Wizard mode-selector radios could be switched during an active scan or build, causing stale results - now locked while a scan or build is running
* Fix: Full Backup folder-exclusion picker reverted an explicit exclude-nothing choice back to defaults when switching export type and back
* Fix: step-by-step wizard lost its step position when switching away from Selective Deploy and back

= 1.8.24 =
* Fix: Full Backup's 'Database Only' checkbox produced a literal '-db' package name instead of the domain-rooted name plus '-db' when the name field was empty

= 1.8.23 =
* Fix: Selective Deploy's 'Select these changes' no longer force-checks Media Files when only plugins/themes/settings changed with no actual post content changed

= 1.8.22 =
* Add: Full Backup restores via the Import Wizard can now offer to disable specific plugins after restore (Pro), mirroring the standalone installer
* Fix: 'Show Detailed Log' toggle could freeze the Import Wizard by blindly retrying a non-idempotent request
* Fix: package-name fields leaking values between sites via browser autofill
* Add: standalone installer's Full Backup restore gets a 'delete existing wp-content before restoring' destructive-import option
* Change: consistent 'bracketed card' admin UI design across Settings, Export, Import, Packages, and Import History pages
* Change: Packages page splits Manual/Automatic backups into separate cards with independent select-all
* Add: Import History can delete resolved history entries, individually or via select-all
* Change: Export Wizard's Database Only option now appends '-db' to the export name automatically
* Add: Deploy Change Tracking now also tracks plugin/theme updates and new media uploads, with a new 'include related media' option
* Fix: Deploy Change Tracking's plugin/theme detection didn't reach the Tracking Deploy panel's actual export job

= 1.8.21 =
* Fix: Bug fix for selecting DIVI theme layouts
* Change: Updated the Theme Settings tooltip wording, with the Divi-reference sentence now shown only when Divi is active, on both the Selective Deploy and Tracking Deploy screens

= 1.8.20 =
* Add: New "Tracking Deploy" mode (Pro) on the Export page — a single-screen view built from exactly what's changed since your last deploy, with simplified checkboxes, a plain changed-pages list, and one-line settings descriptions with a "?" tooltip for detail
* Add: "Reset Current Export Baseline" and "Reset Selected" actions directly on the Export page for Tracking Deploy, in addition to Settings -> Features
* Fix: Selective export could fatal with a JSON parse error when any post type was included, due to a leftover unrenamed variable
* Fix: change-tracking date comparisons used the database server's timezone instead of UTC, silently missing recent edits on servers not set to UTC
* Fix: the change tracker could falsely flag "Plugin Settings changed" from its own internal bookkeeping option, and separately from common plugin/theme cache and log options (Elementor, EventON, Members) that regenerate on their own
* Fix: newly-registered but empty widget types no longer falsely flag "Widgets changed"
* Fix: Divi Theme Builder templates, block theme Global Styles, and ACF/SCF field groups are now correctly tracked for changes, and correctly included when using "Select these" on Selective Deploy, even when no separate settings value changed
* Change: "Plugin Settings" and "Other Settings" export groups are merged back into one, less confusing group
* Change: the page picker on Selective Deploy no longer auto-expands when Pages is checked

= 1.8.19 =
* Fix: Divi pages created via "create as new page" import conflicts no longer show blank in Divi Builder (bigint ID-remap clamping bug)
* Fix: dg-installer.php no longer misidentifies cached option content as a CREATE TABLE statement, which could corrupt wp_options on restore
* Fix: cross-table-prefix imports now remap usermeta meta_keys and option_names that embed the old table prefix (capabilities, user_roles, and related keys)
* Fix: .maintenance file now clears as soon as a restore actually completes, not only when the installer is deleted
* Add: Settings page can detect and clean up leftover Full Backup/installer files left on the server
* Add: Export Wizard splits Theme, Plugin, and Other Settings into separate selectable groups, with source-scanned attribution now catching non-autoloaded plugin options that were previously missed
* Add: Cancel Import button clears staging tables and tmp files and returns to the import page
* Fix: Selective imports of settings-only packages no longer falsely show "posts" as an affected table, and large option sets no longer silently break Rollback

= 1.8.18 =
* Fix: postmeta/term meta/post_parent/term_relationships silently failed to follow a page's reassigned ID after an import conflict (MySQL unsigned-column clamping bug in the remap logic)
* Fix: Full Restore no longer risks silent data loss if interrupted mid-swap - pending-backup state is now recorded before the swap runs, not after
* Fix: standalone installer and in-admin import now fail loudly with a clear message if a backup package is missing a table's SQL, instead of a confusing "table doesn't exist" error later
* Add: advisory note on Full Restore suggesting the standalone installer for very large packages

= 1.8.17 =
* Add: opt-in 'Remove All Data' setting (Misc tab) permanently deletes all DeployGuard packages and leftover database tables when the plugin is uninstalled; off by default
* Fix: uninstall cleanup previously looked for package directories under the uploads folder instead of their real location under wp-content, so it silently never removed them; also now covers deployguard-tmp and recurses into subdirectories

= 1.8.16 =
* Change: minimum required PHP version raised from 7.4 to 8.2 (Requires PHP header + readme.txt)
* Add: activation now hard-blocks (deactivates + shows an error) on PHP below the new minimum, and an ongoing admin notice covers a host later downgrading PHP on an already-active install

= 1.8.15 =
* Fix: term/category ID-collision resolution during selective import could itself collide with another unmodified term still to be inserted from the same package, silently dropping that term (e.g. a category); replacement IDs are now allocated deterministically up front instead of relying on the destination's auto-increment counter

= 1.8.14 =
* Fix: selective import could silently lose a term (e.g. a category) whenever its term_id or term_taxonomy_id collided with an unrelated, already-existing term on the destination site; the newly-assigned ID is now tracked and propagated to the term's taxonomy row and post relationships instead of being discarded

= 1.8.13 =
* Fix: Divi 5 global presets option (et_divi_builder_global_presets_d5) was silently dropped from exports once it held more than a couple of presets, tripping the options-export complexity heuristic meant for cache/catalog blobs; that option and its related preset-history/workspace options are now exempted from that check

= 1.8.12 =
* Fix: small selective imports (Pages/Settings without menus/media) no longer pay for one AJAX round-trip per near-empty table — consecutive small/empty sql_* steps are now coalesced into a single request
* Fix: UrlReplacer skipped its expensive unserialize/walk/reserialize pass even when there was nothing to replace (same-domain imports)
* Add: per-tick timing now shown in the Import Wizard's log so slow steps are visible without server access

= 1.8.11 =
* Fix: selective import of Navigation Menus now clears the destination's old menu content before merging in the new set (previously old menus were only merged alongside, never removed, causing duplicate/orphaned menus), with full rollback support to restore the old menus and remove the new ones

= 1.8.10 =
* Fix: The "Include these pages" button (shown when a navigation menu links to pages not yet selected for export) was selecting every page on the site instead of just the ones the menu actually links to.

= 1.8.9 =
* Add: When Navigation Menus is checked, a warning now appears if the menus link to pages that aren't currently selected for export, with a one-click button to include exactly those pages.
* Change: The Recent/All Pages selection is now a proper set of tabs (keyboard navigable) instead of two separate buttons.

= 1.8.8 =
* Fix: A page copied and reworked into new content (same ID, new slug) could leave navigation menu links pointing at the wrong page after import - the destination page ID a menu item referenced was never updated when a slug conflict assigned it a new ID.
* Add: When an import finds a page's ID already used by different existing content, you're now asked whether to update that existing page in place or create the new content as a separate page, instead of the choice being made silently.
* Add: After import, a check now flags any navigation menu items that no longer point at real content on the destination.
* Add: Exporting Navigation Menus without the content types those menus link to now shows a warning (export is not blocked).

= 1.8.7 =
* Fix: Selective Deploy's package name stopped auto-updating from your selection after the first export, because the "remember the last name" feature (meant only for Full Backup) was also applying to Selective and permanently locking the name field. Remembering a package name is now Full Backup-only.
* Add: The page picker in Selective Deploy now has two tabs - "Recent" (10 most recently modified pages) and "All Pages" (alphabetical, scrollable, with a filter).

= 1.8.6 =
* Fix: Long-running import steps (e.g. hundreds of settings rows) showed a flat, unmoving progress percentage with no log activity for minutes at a time - indistinguishable from a hang even though the import was working correctly. Progress now advances smoothly within each step and the log shows periodic status updates.
* Change: The import wizard now retries a failed tick a few times with backoff instead of freezing permanently on a single transient error.
* Fix: An option row with a null value no longer fails to import (imports as empty instead of being rejected).

= 1.8.5 =
* Fix: Import silently wrote zero rows for every table when the source and destination sites used different table prefixes (e.g. wpsoul_ -> wp_) - the row-matching logic assumed both prefixes always matched. Now remaps the source's prefix before matching, and per-row skip/failure counts are surfaced instead of being silently dropped.

= 1.8.4 =
* Fix: Theme & Plugin Settings import could stall partway through (options step) when a theme/plugin's cache autoloaded as a huge, deeply-nested option value - now detected and bounded generically by value shape, not by hardcoding specific theme/plugin names.

= 1.8.3 =
* Add: Selective Deploy's auto-generated package name now includes the site's domain root, matching Full Backup's naming pattern.
* Change: new exports and auto-backups now use the .dg.zip extension instead of .deployguard.zip. Older .deployguard.zip packages still import/restore normally — nothing needs renaming.

= 1.8.2 =
* Add: Automatic maintenance mode during restores — visible to front-end visitors for the whole restore duration, without blocking the Import Wizard's own progress polling.
* Add: Verbose Logging now also applies to imports — off by default shows one summary line per phase instead of a line per file or table.
* Fix: restoring a package directly from the Packages page no longer deletes it afterward — only one-off uploads are cleaned up.
* Fix: Rollback's wording across the Import Wizard and Imports History screens now makes clear it only reverts database changes, never files already written to disk.

= 1.8.1 =
* Add: Automatic Updates tab now detects when WordPress's native auto-update toggle isn't actually on for Core, Plugins, or the current theme, disables the affected dropdown, and offers one-click enable buttons (bulk for all plugins, current theme or all themes, and Core).
* Add: DeployGuard now permanently excludes itself from WordPress's native plugin auto-updater, regardless of policy or the native auto-update list, so it can never be silently replaced mid-export/mid-import.
* Fix: Plugin/Theme Backup exports no longer abort entirely when one plugin or theme can't be found on disk (e.g. a single-file plugin like Hello Dolly with no matching folder) or resolves to zero files — it's now skipped with a warning instead of failing the whole backup.

= 1.8.0 =
* Add: Free/Pro tier split, built as physically separate distributables (build.bat free/pro) with genuine build-time code exclusion, not just runtime gating.
* Add: Safe Update and Reinstall are now Pro-only, with independent enable/disable toggles in Settings (on by default).
* Add: Individual plugin/theme selection in Backup and Selective Deploy, and Selective Deploy's Options & Settings groups, are now Pro-only.
* Add: Tabbed Settings screen (General, Auto-backup, Features, Automatic Updates, Update Notifications, Misc, and a free-tier Upgrade tab).
* Add: Domain-root override for auto-generated export filenames, pre-filled with the live auto-detected value.
* Add: Export Wizard remembers the last-used package name per export type.
* Add: Reset Settings button on the Misc tab.

= 1.7.11 =
* Change: Made the Packages and Imports admin screens responsive with a flexbox-based list layout, replacing the old fixed-width table.

= 1.7.10 =
* Change: Allowed installed plugins on full-backup to be disabled.
* Change: Pushed auto install back 6 hours to stop immediate install on import.

= 1.7.9 =
* Fix: Bug on full backup wordpress check.
* Change: Version warning extended to plugins and theme.
* Change: Tick messages improved and packages tick alignment.

= 1.7.8 =
* Change: Make filenames site recognisable.

= 1.7.7 =
* Fix: Duplicate options rows handled.

= 1.7.6 =
* Fix: circular-reference recursion could hang the importer with no output.

= 1.7.5 =
* Fix: the standalone installer's URL-rewrite step only reversed quote and backslash escaping on large database values, not newline/tab/etc. escaping — for any large, deeply nested setting (confirmed with a page builder's global settings) this desynced the value's internal length markers, silently corrupting it during restore. Now reverses all standard escape sequences, matching the same logic already used by the normal (non-standalone) import path.

= 1.7.4 =
* Add: auto-backups created before an update can now be automatically deleted after a configurable number of days (Settings → Auto-backup Before Updates), always keeping the most recent one for each plugin/theme/core. The Packages page now groups Automatic Backups separately from Manual Exports & Backups.
* Fix: Full Backup's progress log now reports which plugin/theme/folder is currently being archived, instead of a flat, unchanging file counter across tens of thousands of files.
* Fix: the standalone installer's Table Prefix (and other database) fields are now disabled with an explanation when an existing wp-config.php is found, instead of silently accepting edits that were always discarded on import.
* Fix: the standalone installer now writes a higher default WP_MEMORY_LIMIT into a freshly-created wp-config.php, and its preflight checks now flag a low PHP memory_limit before restoring, rather than only surfacing as a wp-admin fatal afterward.
* Fix: a regression from 1.7.3's `wp_handle_upload()` change — the Import Wizard's file upload could fatal with "cannot access private method" due to an internal callback's visibility; also hardened so the upload directory filter is always cleaned up even if something else throws.

= 1.7.3 =
* Fix: Full Backup, Plugin/Theme Backup, and Selective file exports could silently skip legitimate files whose names merely *contained* an excluded extension as a substring (e.g. class.login.php, brand.logo.png), instead of only excluding files that actually ended in it — an unanchored pattern-matching regex was matching anywhere in the path, not just at the end.
* Security: replaced a direct `move_uploaded_file()` call in the Import Wizard's upload handler with WordPress's own `wp_handle_upload()`, alongside the existing file-extension and ZIP-signature checks.
* Fix: two internal backup-table timestamp calls now use a UTC-based time source instead of the server's local timezone, avoiding a rare edge case around DST transitions.
* Housekeeping: addressed several WordPress.org Plugin Check findings from a follow-up scan (comment placement on existing suppressions, a justified false-positive suppression, no functional changes).

= 1.7.2 =
* Fix: a critical bug from 1.7.1's WP_Filesystem changes — recursively deleting a backup's temporary staging folder could follow a symlink used internally during Plugin/Theme/Full/Selective backups and delete files from the real plugin or theme directory being backed up, instead of just the temporary copy. Recursive deletes are now handled by dedicated, symlink-safe code that never follows a symlink into its target.

= 1.7.1 =
* Security: the standalone installer now requires a unique, per-download secret on every request (previously some of its endpoints had no authentication check at all).
* Security: hardened the standalone installer's database-import step against a table-name identifier issue.
* Security: added stricter validation of table/plugin/theme names read from a package's manifest before they're used to build file paths, closing a path-traversal edge case in the import pipeline.
* Security: added a disk-space check before importing a package, an actual-file-type check on uploads (not just the file extension), and tighter confinement of file paths accepted by the Import Wizard's AJAX handlers.
* Security: added the standard `defined('ABSPATH') || exit;` direct-access guard to every PHP class file (already present in all templates and the plugin's main file).

= 1.7 =
* Add: the Import Wizard's Conflict Strategy dropdown now explains what each option actually does, what's *not* covered by it (menus/categories/tags are always matched by slug regardless of the setting; media and settings always overwrite by path/name), and warns that the plugin assumes a same-site dev-to-live package — a matching slug or ID on an unrelated site is coincidence, not the same content.
* Add: Selective Deploy packages that bundle Plugin Files and/or Theme Files now offer a restore picker on import — uncheck any you don't want written to this site, so a single bad plugin update can be rolled back from an existing package without needing a dedicated Plugin Backup on hand.
* Fix: the "Import: Posts / Menus / Options" checkboxes never actually affected what was imported — removed them, and made the package analysis table show only what's actually present (adding Settings/Plugin Files/Theme Files rows it was previously missing entirely).
* Fix: Conflict Strategy / Author Mapping no longer show for packages with no post content — neither setting has ever affected anything else.
* Fix: a package with only files (no posts or menus) no longer pauses on an empty "Preview Changes" confirmation with nothing to confirm — it applies immediately, and the done screen lists everything that was actually imported (files and/or table data).
* Fix: the Preview Changes screen now also lists any plugin/theme/media files included in a mixed import — previously only post-type table data was shown there, even though the files had already been written to disk by that point.

= 1.6.12 =
* Add: after scanning, the results page now shows a "What will be exported" recap of your selections (Full Backup and Selective Deploy), instead of duplicating them on the page you just came from.
* Add: new "Verbose Logging" setting (off by default) — when off, Full Backup's progress log and results page show one summary line for the database instead of a full per-table breakdown.

= 1.6.11 =
* Change: auto-generated backup package names now use a short "dg-" prefix instead of "deployguard-" (e.g. dg-full-backup-20260720-120000.deployguard.zip) — the .deployguard.zip extension already identifies these as DeployGuard packages.

= 1.6.10 =
* Fix: sites that used this plugin under its pre-rename name (wp-selective-deploy) could have orphaned wpsd-tmp/wpsd-packages/wpsd-imports folders left on disk, which Full Backup would otherwise sweep into every new backup as dead weight. Now excluded the same way as their deployguard- equivalents, and hidden from the folder picker.

= 1.6.9 =
* Fix: Full Backup with "Include WordPress Core Files" unchecked still included every loose file at the WordPress root (index.php, wp-login.php, wp-config.php, and the rest of WordPress's own root-level files) — only the wp-admin/wp-includes folders were actually being excluded. Now excludes all of them together, using a blanket "every loose root file" rule rather than a hand-maintained list.
* Fix: the folder picker's "WordPress root/" section now hides wp-admin/wp-includes regardless of the Include Core checkbox's state (previously only hidden while unchecked), since they have their own dedicated control either way.

= 1.6.8 =
* Fix: the Full Backup scan-size preview ignored every exclusion entirely, so a checked/unchecked folder never changed the number shown, and always counted things (like DeployGuard's own temp folder) that are unconditionally excluded from the real archive regardless of any setting.
* Fix: excluding a WordPress-root-level folder (e.g. a sibling subdomain install) had no effect unless "Include WordPress Core Files" was also checked, since that was the only thing that made the WordPress root a scan target at all. The root is now always scanned, and Include Core narrows specifically to WordPress's own wp-admin/wp-includes folders — any other root-level folder is always includable/excludable regardless of that checkbox.
* Fix: a folder-exclusion pattern used internally to avoid double-archiving wp-content could also accidentally match a same-named folder nested deeper in the tree — e.g. a sibling WordPress install's own wp-content/wp-admin/wp-includes subfolders — silently discarding real content that should have been backed up.

= 1.6.7 =
* Fix: term meta (custom fields on categories, tags, and other taxonomy terms) was listed in every export's manifest but never actually written into the package, so it silently failed to transfer on import.
* Fix: import state cleanup now also expires stale tracking data left behind by interrupted imports, matching the cleanup exports already had.
* Change: Automatic Updates now defaults to leaving WordPress's own update behavior untouched on install instead of silently changing it. "None"/"Minor only"/"Minor and major" remain available as explicit choices per type (Core, Plugins, Themes) on the Settings screen.
* Improvement: Full Backup's "Exclude Folders" picker now shows WordPress-root-level folders (e.g. a sibling subdomain's own separate WordPress install) so they can be found and excluded, and pre-checks DeployGuard's own package/import folders by default so they aren't mistaken for content that will be included.

= 1.0.0 =
* Initial release.
