=== SLNWP DeployGuard ===
Contributors: Jainanda
Tags: deploy, backup, migration, staging, restore
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.8.86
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

= 1.8.86 =
* Fix: Deleting a second, inactive copy of DeployGuard (for example the free version after installing Pro) can no longer remove the settings, packages and import history the active copy uses.

= 1.8.85 =
* Change: The site pause option is now on the scan results screen, next to Build Package, since it applies while the package is built.

= 1.8.84 =
* Add: Full Backups and Selective Deploys can take the site offline while the database is read, so an export of a busy live site matches one exact moment. The site comes back on its own if the export fails or is cancelled.
* Change: During restores, shop checkouts, outside apps and scheduled tasks now wait as well as visitor pages.

= 1.8.83 =
* Fix: Deployed site logos now show on the destination, and Rollback puts the previous logo back.
* Fix: Deployed pages keep their images when the destination stores uploads in a different folder.
* Fix: An import that loses its package file part-way now stops and puts the settings back, instead of finishing with nothing restored.
* Fix: Large exports are no longer stopped by a false "export has stalled" warning.
* Change: Clearer messages when an import can no longer be applied, and when settings use images that aren't included or are missing.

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

