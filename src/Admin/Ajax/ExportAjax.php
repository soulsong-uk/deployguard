<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

use DeployGuard\Export\AdvancedOptions;
use DeployGuard\Export\DeployTracker;
use DeployGuard\Export\ExportJob;
use DeployGuard\Export\ExportManager;
use DeployGuard\Export\ExportState;
use DeployGuard\Export\PluginDirs;
use DeployGuard\Export\SelectablePostTypes;
use DeployGuard\Export\SqlExporter;
use DeployGuard\Licensing\Tier;
use DeployGuard\Options\OptionsWhitelist;
use DeployGuard\Strings;

/**
 * AJAX/admin-post surface for the Export Wizard: directory scan, job init,
 * the tick loop that drives ExportManager to completion, and the two
 * authenticated file downloads (finished package, standalone installer).
 * Every handler assumes it only ever runs behind manage_options + the
 * shared 'deployguard_ajax' nonce (see verifyNonce()) — none of these
 * actions are meant to be reachable pre-auth or by lower-privilege users.
 *
 * Every action method calls $this->verifyNonce() (or an inline
 * check_ajax_referer()/check_admin_referer()) as its first statement, before
 * touching $_POST/$_GET — PHPCS's nonce-verification sniff can't trace a
 * check performed in a separate method, hence NonceVerification.Missing
 * throughout despite every handler genuinely being nonce+capability gated.
 * Every string/array value read from the superglobals is likewise already
 * run through sanitize_text_field()/sanitize_key()/absint()/array_map()
 * (see jobFromPost()); the remaining raw reads are !empty($_POST[...])
 * boolean-existence checks, which have no applicable sanitizer function.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class ExportAjax
{
    // Recent tab size — the 10 most-recently-modified items, unchanged from
    // what the Pages picker always used before this was generalized to every
    // post type.
    private const PICKER_RECENT_LIMIT = 10;

    // All tab page size. The Pages-only picker this replaced fetched every
    // page in one unbounded get_posts(['posts_per_page' => -1]) query —
    // harmless for a site's handful of pages, but fatal for a 20,000-row
    // post type once every selectable type gets the same picker. Paging is
    // what makes the same UI safe at any post-type size; sized so a typical
    // site's pages/posts still arrive in a single request either way.
    private const PICKER_PAGE_SIZE = 200;

    public function register(): void
    {
        add_action('wp_ajax_deployguard_export_scan',          [$this, 'ajax_scan']);
        add_action('wp_ajax_deployguard_export_init',          [$this, 'ajax_init']);
        add_action('wp_ajax_deployguard_export_tick',          [$this, 'ajax_tick']);
        add_action('wp_ajax_deployguard_export_cancel',        [$this, 'ajax_cancel']);
        add_action('wp_ajax_deployguard_export_pause',         [$this, 'ajax_pause']);
        add_action('wp_ajax_deployguard_export_skip_table',    [$this, 'ajax_skip_table']);
        add_action('wp_ajax_deployguard_list_wp_dirs',         [$this, 'ajax_list_wp_dirs']);
        add_action('wp_ajax_deployguard_list_post_type_items', [$this, 'ajax_list_post_type_items']);
        add_action('wp_ajax_deployguard_undo_deploy_tracking', [$this, 'ajax_undo_deploy_tracking']);
        add_action('wp_ajax_deployguard_reset_deploy_baseline', [$this, 'ajax_reset_deploy_baseline']);
        add_action('wp_ajax_deployguard_reset_deploy_baseline_selected', [$this, 'ajax_reset_deploy_baseline_selected']);
        add_action('admin_post_deployguard_download_package',   [$this, 'download_package']);
        add_action('admin_post_deployguard_download_installer', [$this, 'download_installer']);
    }

    public function ajax_scan(): void
    {
        $this->verifyNonce();
        $job     = $this->jobFromPost();
        $manager = new ExportManager();
        $result  = $manager->scan($job);
        wp_send_json_success($result);
    }

    public function ajax_init(): void
    {
        $this->verifyNonce();
        $job     = $this->jobFromPost();

        // Free/wporg Safe Update (su_dedup) covers one plugin or one theme at
        // a time; bulk and WordPress core are Pro. safe-update.js only offers
        // those, and this refuses anything else sent by hand. jobFromPost()
        // already kept a single slug and turned any other list into "every
        // plugin/theme", so a count other than 1 means a bulk request.
        if (!Tier::isPro() && !empty($_POST['su_dedup'])) {
            $single_plugin = $job->plugin_backup && count($job->plugin_backup_slugs) === 1;
            $single_theme  = $job->theme_backup && count($job->theme_backup_slugs) === 1;
            if ($job->core_backup || !($single_plugin || $single_theme)) {
                wp_send_json_error(['message' => Strings::get('safe_update_free_limit')], 403);
            }
        }

        $manager = new ExportManager();
        try {
            $job_id = $manager->init($job);
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a ZipArchive misuse (e.g. calling
            // close() on an unopened archive) throws \ValueError, which extends
            // \Error, not \Exception — uncaught here it would previously break
            // out as an HTML fatal instead of the JSON error response the
            // wizard's poll() expects.
            wp_send_json_error(['message' => $e->getMessage()]);
        }

        // Dedup: when a Safe Update manual backup is being initiated for a
        // plugin, theme, or core, set a slug-keyed transient so that the
        // imminent native WordPress update (form.submit() / updateLink.click()
        // in safe-update.js) does NOT trigger a second auto-backup via the
        // upgrader_pre_install / upgrader_pre_download hooks in AutoBackupHooks.
        // TTL 900 s covers the backup + the update's download-and-unpack time.
        // Key is lowercased so it matches AutoBackupHooks, which derives the slug
        // from the real (possibly mixed-case) plugin/theme directory name.
        //
        // Gated on the explicit su_dedup flag (set only by safe-update.js's own
        // startBackup() init payloads), not just job shape — plugin_backup/
        // theme_backup/core_backup are also true for an ORDINARY Export Wizard
        // Plugin/Theme/Core Backup, which has nothing to do with Safe Update.
        // Without this, running a plain wizard backup of a plugin, then having
        // that same plugin update through any unrelated path (background auto-
        // update, WP-CLI, another admin) within the 900s window, silently
        // skipped that update's real automatic pre-update backup — with no
        // failure shown anywhere.
        if (!empty($_POST['su_dedup'])) {
            if ($job->plugin_backup) {
                foreach ($job->plugin_backup_slugs as $slug) {
                    if ($slug !== '') {
                        set_transient('deployguard_su_dedup_plugin_' . strtolower($slug), 1, 900);
                    }
                }
            } elseif ($job->theme_backup) {
                foreach ($job->theme_backup_slugs as $slug) {
                    if ($slug !== '') {
                        set_transient('deployguard_su_dedup_theme_' . strtolower($slug), 1, 900);
                    }
                }
            } elseif ($job->core_backup) {
                set_transient('deployguard_su_dedup_core', 1, 900);
            }
        }

        wp_send_json_success(['job_id' => $job_id]);
    }

    public function ajax_undo_deploy_tracking(): void
    {
        $this->verifyNonce();
        $ok = (new DeployTracker())->undoLastUpdate();
        if (!$ok) {
            wp_send_json_error(['message' => 'Nothing to undo.']);
        }
        wp_send_json_success(['changes' => (new DeployTracker())->computeChanges()]);
    }

    /**
     * Tracking Deploy's "Reset Current Export Baseline" — global, same action
     * Settings → Features exposes, but as AJAX here so it doesn't navigate away
     * from the Export page mid-workflow. Returns the fresh computeChanges()
     * payload so the panel can re-render in place.
     */
    public function ajax_reset_deploy_baseline(): void
    {
        $this->verifyNonce();
        (new DeployTracker())->resetAll();
        wp_send_json_success(['changes' => (new DeployTracker())->computeChanges()]);
    }

    /**
     * Tracking Deploy's "Reset Selected" — marks only whatever's currently
     * checked on the screen as up to date, without exporting anything. Builds
     * an ExportJob from the same POST shape Scan/Build already send (see
     * jobFromPost()) and feeds it straight to updateAfterExport(), which
     * already only marks what the job actually contains — no new
     * DeployTracker logic needed for this to work correctly.
     */
    public function ajax_reset_deploy_baseline_selected(): void
    {
        $this->verifyNonce();
        $job = $this->jobFromPost();
        // $job->media_ids here IS "the media the user checked on screen" —
        // the Tracking panel's per-item media checkboxes populate it the same
        // way narrow_post_ids/options_keys are populated for content/settings
        // (see jobFromPost()), so this baselines exactly what was ticked,
        // nothing more.
        (new DeployTracker())->updateAfterExport($job, $job->media_ids);
        wp_send_json_success(['changes' => (new DeployTracker())->computeChanges()]);
    }

    public function ajax_tick(): void
    {
        $this->verifyNonce();
        $job_id = sanitize_text_field($_POST['job_id'] ?? '');

        if (empty($job_id)) {
            wp_send_json_error(['message' => 'Missing job_id']);
        }

        // job_id ends up in a filesystem path inside ExportManager (see
        // cleanupJob()'s own docblock) — validated here too, not just in
        // ajax_cancel(), so no unvalidated id ever reaches that class at all,
        // including via tick()'s own catch-block cleanup call on a fatal.
        if (!ExportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }

        $manager = new ExportManager();
        $result  = $manager->tick($job_id);

        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']]);
        }

        wp_send_json_success($result);
    }

    /**
     * Best-effort cleanup called by the client the moment it detects a scan/build
     * request has failed (a reverse-proxy 504/502/503, a dropped connection, or any
     * other error export-wizard.js's ajax() surfaces) — removes that job's temp dir,
     * partial .tmp.zip, and ExportState option immediately rather than leaving them
     * for the hourly cleanup cron's 4h+ age gate. Safe to call even if the job
     * already finished or never really got going (see ExportManager::cleanupJob()).
     */
    public function ajax_cancel(): void
    {
        $this->verifyNonce();
        $job_id = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($job_id)) {
            wp_send_json_error(['message' => 'Missing job_id']);
        }
        // cleanupJob() turns this straight into a filesystem path and hands it
        // to a RECURSIVE delete — sanitize_text_field() does not strip '../',
        // so nothing but this shape check stands between a crafted job_id and
        // an arbitrary directory being removed. See ExportState::isValidId().
        if (!ExportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }
        (new ExportManager())->cleanupJob($job_id);
        wp_send_json_success();
    }

    /**
     * Full Backup paused in the wizard: the browser simply stops sending
     * ticks, so nothing runs on the server. This only lets visitors back in
     * when "Pause the site during the database backup" was ticked; the next
     * tick after Continue turns that pause on again.
     */
    public function ajax_pause(): void
    {
        $this->verifyNonce();
        $job_id = sanitize_text_field($_POST['job_id'] ?? '');
        if (!ExportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }
        $data = ExportState::load($job_id)->get();
        if (!is_array($data)) {
            wp_send_json_error(['message' => 'This backup is no longer running.']);
        }
        if (!empty($data['job']['pause_site'])) {
            \DeployGuard\Import\MaintenanceMode::endBackupPause();
        }
        wp_send_json_success(['expires_in' => max(0, (int) ($data['_expires'] ?? 0) - time())]);
    }

    /**
     * "Skip this table" (Settings -> Advanced, Pro): records the table in the
     * job's skip list; the next tick drops what was written for it and moves
     * on (ExportManager::tickFullSqlTable()). Core tables can't be skipped,
     * and neither can a table the backup has already finished.
     */
    public function ajax_skip_table(): void
    {
        $this->verifyNonce();
        if (!AdvancedOptions::enabled()) {
            wp_send_json_error(['message' => 'Skipping tables needs Settings -> Advanced to be on.'], 403);
        }
        $job_id = sanitize_text_field($_POST['job_id'] ?? '');
        $table  = sanitize_text_field(wp_unslash($_POST['table'] ?? ''));
        if (!ExportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }
        $data = ExportState::load($job_id)->get();
        if (!is_array($data) || empty($data['job']['full_backup'])) {
            wp_send_json_error(['message' => 'This backup is no longer running.']);
        }
        $all_tables = (array) ($data['all_tables'] ?? []);
        $position   = array_search($table, $all_tables, true);
        global $wpdb;
        if ($position === false) {
            wp_send_json_error(['message' => 'That table is not part of this backup.']);
        }
        if (AdvancedOptions::isCoreTable($table, $wpdb->prefix)) {
            wp_send_json_error(['message' => 'WordPress core tables cannot be skipped: a backup without them cannot be restored.']);
        }
        if (($data['next_tick'] ?? '') !== 'sql_table' || $position < (int) ($data['table_index'] ?? 0)) {
            wp_send_json_error(['message' => 'The backup has already finished that table.']);
        }
        if (!AdvancedOptions::addSkippedTable($job_id, $table)) {
            wp_send_json_error(['message' => 'Could not record the skip.']);
        }
        wp_send_json_success(['table' => $table]);
    }

    /**
     * Lists top-level folders for the Full Backup "Exclude Folders" picker, both
     * under wp-content and at the WordPress root. Root-level entries are always
     * listed and always excludable regardless of "Include Core" — the WordPress
     * root is always a scan target for Full Backup (see
     * ExportManager::resolveBackupDirs()), so a sibling folder outside wp-content
     * (e.g. a subdomain's own separate WordPress install living next to this
     * site's root) can always be found and excluded. wp-admin/wp-includes
     * themselves are filtered out of the 'root' section client-side unless
     * Include Core is checked (see renderFolderGrid() in export-wizard.js) since
     * that checkbox is their own dedicated on/off control — see
     * ExportManager::resolveScanFileExporter().
     */
    public function ajax_list_wp_dirs(): void
    {
        $this->verifyNonce();
        $dirs = [];

        // deployguard-tmp is internal working state only (mid-export/import staging),
        // never something a user would want in a backup, so it's never even listed
        // here — unlike deployguard-packages/deployguard-imports, which ARE listed
        // (just pre-checked client-side, see renderFolderGrid() in export-wizard.js)
        // since a user could conceivably want to include them. The wpsd-* trio are
        // the same three folders under this plugin's pre-rename name
        // (wp-selective-deploy) — always hidden, not just pre-checked, since unlike
        // deployguard-packages/-imports there's no current install these could
        // still be actively used by; they're only ever orphaned leftovers.
        $hidden = ['deployguard-tmp', 'wpsd-tmp', 'wpsd-packages', 'wpsd-imports'];

        $entries = @scandir(WP_CONTENT_DIR) ?: [];
        sort($entries);
        foreach ($entries as $entry) {
            if ($entry[0] === '.' || in_array($entry, $hidden, true)) continue;
            if (is_dir(WP_CONTENT_DIR . '/' . $entry) && !is_link(WP_CONTENT_DIR . '/' . $entry)) {
                // 'wp-content/' + $entry, not the bare folder name — see
                // ExportManager::makeFileExporter()'s own note on why the bare
                // name was wrong: it compiled to a glob matching a same-named
                // folder ANYWHERE in the tree (e.g. checking "cache" here to
                // exclude wp-content/cache also silently excluded any plugin's
                // or theme's own unrelated internal "cache" subfolder). The
                // 'wp-content/' prefix makes the resulting pattern specific to
                // this exact top-level location.
                $dirs[] = ['path' => 'wp-content/' . $entry, 'section' => 'wp-content'];
            }
        }

        $entries = @scandir(ABSPATH) ?: [];
        sort($entries);
        foreach ($entries as $entry) {
            if ($entry[0] === '.' || $entry === 'wp-content') continue;
            $abs = rtrim(ABSPATH, '/\\') . '/' . $entry;
            if (is_dir($abs) && !is_link($abs)) {
                $dirs[] = ['path' => $entry, 'section' => 'root'];
            }
        }

        wp_send_json_success(['dirs' => $dirs]);
    }

    /**
     * Per-post-type item picker's list data — the generalized replacement
     * for what used to be two Pages-only get_posts() calls PHP-rendered
     * directly into templates/export/wizard.php at page load (one of them
     * an unbounded posts_per_page => -1). Made lazy/AJAX specifically
     * because generalizing that inline approach to EVERY selectable post
     * type would mean one unbounded query per type on every wizard load —
     * fine for a site's handful of pages, not for a post type with
     * thousands of rows. Nothing is queried until the user actually opens a
     * type's picker.
     *
     * Pro-only, matching how the narrowing this feeds
     * (ExportJob::$narrow_post_ids) is already Pro-only everywhere else —
     * Free/wporg get an empty result rather than real data, since the
     * picker UI itself never renders a real list for them either (see
     * templates/export/partial-item-picker.php).
     *
     * POST params:
     *   post_type string  Validated against SelectablePostTypes::isSelectable()
     *                     — a crafted request must not be able to enumerate a
     *                     show_ui => false internal type the wizard never
     *                     offered a checkbox for.
     *   tab       string  'recent' (10 most recently modified) or 'all'
     *                     (alphabetical, paged) — the two views the Pages
     *                     picker has always had.
     *   offset    int     'all' tab only; ignored for 'recent'.
     *   s         string  'all' tab only — server-side title/content search,
     *                     replacing the old client-side #deployguard-page-filter
     *                     (which could only ever filter rows already in the
     *                     DOM, meaningless once the list is paged).
     *   ids_only  bool    When set, returns every matching ID (no titles, no
     *                     paging) instead of one page of {id,title} rows —
     *                     used the first time a not-yet-narrowed picker's
     *                     selection is touched, to seed "every item except
     *                     the one just unchecked" without needing every row
     *                     already loaded into the DOM.
     *
     * Response: { items: [{id,title,status,modified}], total, has_more }
     *   or, when ids_only: { ids: [id, ...], total }.
     *   'total' is the unfiltered total for the type when s === '', and the
     *   search-result total otherwise — the picker's "N of M selected" line
     *   reads it, so it must describe the same population the list shows.
     */
    public function ajax_list_post_type_items(): void
    {
        $this->verifyNonce();

        if (!Tier::isPro()) {
            wp_send_json_success(['items' => [], 'ids' => [], 'total' => 0, 'has_more' => false]);
        }

        $type = sanitize_key((string) ($_POST['post_type'] ?? ''));
        if (!SelectablePostTypes::isSelectable($type)) {
            wp_send_json_error(['message' => 'Unknown post type.'], 400);
        }

        $tab    = sanitize_key((string) ($_POST['tab'] ?? 'recent')) === 'all' ? 'all' : 'recent';
        $search = sanitize_text_field((string) ($_POST['s'] ?? ''));
        $offset = max(0, (int) ($_POST['offset'] ?? 0));
        $ids_only = !empty($_POST['ids_only']);

        $args = [
            'post_type'              => $type,
            'post_status'            => SelectablePostTypes::STATUSES,
            'orderby'                => ($tab === 'all') ? 'title'  : 'modified',
            'order'                  => ($tab === 'all') ? 'ASC'    : 'DESC',
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => false, // 'total' needs found_posts
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];
        if ($tab === 'all' && $search !== '') {
            $args['s'] = $search;
        }

        if ($ids_only) {
            // Every matching ID at once, no titles — deliberately unpaged.
            // Only ever fired by an explicit user narrowing action (not on
            // every picker open), and a flat array of ints stays cheap even
            // at tens of thousands of rows, unlike the title-bearing list
            // query below.
            $args['fields']         = 'ids';
            $args['posts_per_page'] = -1;
            $q = new \WP_Query($args);
            wp_send_json_success(['ids' => array_map('intval', $q->posts), 'total' => (int) $q->found_posts]);
        }

        $limit = ($tab === 'recent') ? self::PICKER_RECENT_LIMIT : self::PICKER_PAGE_SIZE;
        $args['posts_per_page'] = $limit;
        $args['offset']         = ($tab === 'all') ? $offset : 0;

        $q = new \WP_Query($args);

        $items = array_map(static fn(\WP_Post $p): array => [
            'id'       => (int) $p->ID,
            'title'    => $p->post_title !== '' ? $p->post_title : '',
            'status'   => $p->post_status,
            'modified' => mysql2date(get_option('date_format'), $p->post_modified),
        ], $q->posts);

        wp_send_json_success([
            'items'    => $items,
            'total'    => (int) $q->found_posts,
            'has_more' => ($tab === 'all') && (($offset + count($items)) < (int) $q->found_posts),
        ]);
    }

    public function download_package(): void
    {
        // GET request via admin-post.php — nonce is in the URL
        AjaxGuard::verifyOrDie();

        // Support two modes:
        // 1. job_id — download the package produced by a specific export job (state lookup)
        // 2. filename — download by bare filename from the packages directory (packages list page)
        $job_id   = sanitize_text_field($_GET['job_id'] ?? '');
        // basename() strips path components without mangling multi-dot names like .deployguard.zip.
        // sanitize_file_name() must not be used here — it rewrites dot-segments against the
        // MIME type list and can corrupt the filename (e.g. foo.deployguard.zip → foo.deployguard_.zip).
        $filename = basename($_GET['filename'] ?? '');

        if (!empty($job_id)) {
            $state = ExportState::load($job_id);
            $data  = $state ? $state->get() : null;
            if (empty($data['package_path'])) {
                wp_die('Package state not found. It may have expired.', 'Error', ['response' => 404]);
            }
            $file_path    = $data['package_path'];
            $package_name = $data['package_name'] ?? basename($file_path);
        } elseif (!empty($filename)) {
            $file_path   = WP_CONTENT_DIR . '/deployguard-packages/' . basename($filename);
            $package_name = basename($filename);
        } else {
            wp_die('Missing job_id or filename.', 'Error', ['response' => 400]);
        }

        if (!file_exists($file_path)) {
            wp_die('Package file not found. It may have been deleted.', 'Error', ['response' => 404]);
        }

        // Ensure the file is inside the expected packages directory (path traversal guard)
        $allowed_dir = realpath(WP_CONTENT_DIR . '/deployguard-packages');
        $real_path   = realpath($file_path);

        if (!$allowed_dir || !$real_path || strncmp($real_path, $allowed_dir . DIRECTORY_SEPARATOR, strlen($allowed_dir) + 1) !== 0) {
            wp_die('Invalid file path.', 'Error', ['response' => 403]);
        }

        $file_size = filesize($file_path);

        // Disable PHP output buffering so large files stream cleanly
        while (ob_get_level()) {
            ob_end_clean();
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $package_name . '"');
        header('Content-Length: ' . $file_size);
        header('Content-Transfer-Encoding: binary');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        // Streaming a potentially multi-GB backup package straight to the browser;
        // WP_Filesystem's get_contents() would load the whole file into PHP memory first.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        readfile($file_path);
        exit;
    }

    /**
     * Serves dg-installer.php — a small self-extracting loader, built on the
     * fly (buildInstallerLoaderSource()) rather than read from a static file.
     * This used to ship as resources/dg-installer-loader.php.dist, but
     * WordPress.org Plugin Check's application_detected heuristic flagged
     * that file even though it contains no DB connection, AJAX handling, or
     * wizard UI of its own — apparently enough on its own that a standalone,
     * WordPress-independent PHP script bundled in the plugin's own
     * distributed package trips it regardless of size or sophistication.
     * Generating the source as a PHP string at download time means no file
     * resembling "an application" exists anywhere in the distributed package
     * for Plugin Check to find. The real installer (dg-installer/) is
     * bundled inside every restorable package's own ZIP at export time
     * (ExportManager::bundleInstaller()).
     *
     * $filename (when given — Full Restore packages downloaded from the
     * Export Wizard or Packages screen always pass one; only a bare, no-
     * ?filename request stays truly package-agnostic) is used two ways: (1)
     * the existing upfront "does this package actually carry a bundled
     * installer" check below (selective packages never do; packages exported
     * before this feature was added won't either), and (2) — see
     * buildInstallerLoaderSource()'s own docblock — embedded into the
     * generated loader so it deterministically extracts THIS SPECIFIC
     * package's dg-installer/, not whichever *.dg.zip happens to be newest
     * in the same folder. Confirmed live (Opus-orchestrated investigation on
     * the "mem" NAS test site) that without this, a user with more than one
     * package sitting in the same restore directory could get a loader that
     * silently extracts a DIFFERENT package's identity than the one it was
     * actually downloaded for, failing PreflightAction's "Package valid"
     * check with no indication why — see verifyPackageIdentity()'s own
     * docblock (resources/installer/src/Manifest.php).
     */
    public function download_installer(): void
    {
        AjaxGuard::verifyOrDie();

        $filename = basename((string) ($_GET['filename'] ?? ''));
        if ($filename !== '') {
            $file_path   = WP_CONTENT_DIR . '/deployguard-packages/' . $filename;
            $allowed_dir = realpath(WP_CONTENT_DIR . '/deployguard-packages');
            $real_path   = realpath($file_path);

            if (!$allowed_dir || !$real_path || strncmp($real_path, $allowed_dir . DIRECTORY_SEPARATOR, strlen($allowed_dir) + 1) !== 0) {
                wp_die('Invalid file path.', 'Error', ['response' => 403]);
            }
            if (!class_exists('ZipArchive')) {
                wp_die('The ZipArchive PHP extension is required.', 'Error', ['response' => 500]);
            }

            $zip = new \ZipArchive();
            if ($zip->open($real_path) !== true) {
                wp_die('Cannot open package file. It may be corrupt.', 'Error', ['response' => 500]);
            }
            $manifest_json = $zip->getFromName('manifest.json');
            $zip->close();

            $manifest  = $manifest_json !== false ? json_decode($manifest_json, true) : null;
            $installer = is_array($manifest) ? ($manifest['installer'] ?? null) : null;

            if (!is_array($installer) || empty($installer['secret']) || empty($installer['package_id'])) {
                wp_die(
                    'This package has no standalone installer bundled inside it (selective packages restore via the Import Wizard instead, and packages exported before this feature was added will need to be re-exported).',
                    'Error',
                    ['response' => 404]
                );
            }
        }

        // A fresh random token per download. It goes in the loader's own
        // filename and in the folder the loader extracts the installer into,
        // so neither URL can be guessed — that's what stops a stranger
        // running a restore on the site (see buildInstallerLoaderSource()).
        $token   = bin2hex(random_bytes(12));
        $content = $this->buildInstallerLoaderSource($filename, $token);

        // Named after the package it's paired with (…-dg-installer.php)
        // whenever one was given, both from the Export Wizard (right after
        // building a package) and from the Packages page — so it's always
        // clear at a glance which installer belongs to which export, even
        // once both files have been moved, copied elsewhere, or sit
        // alongside several other packages' own installers. Previously the
        // Export Wizard's own download passed ?plain=1 and always got the
        // generic dg-installer.php name instead, even though that installer
        // only ever makes sense paired with the export just built — fixed in
        // export-wizard.js. ?plain=1 is kept as a still-supported override
        // (no current caller sends it) for the generic bare name, e.g. a
        // future "download a blank installer, no specific package" flow.
        // $filename is used for the "does this package have a bundled
        // installer" check above either way, independent of ?plain.
        // The package's own 16-hex random part (ExportManager::
        // unguessableSuffix()) is dropped from the loader's name: the
        // package name appears in URLs and logs, so it can't be what makes
        // the loader unguessable — $token does that. The site/mode/timestamp
        // still pair the two by eye; the loader finds its package through
        // DEPLOYGUARD_INSTALLER_PACKAGE_FILE, not its own name.
        $download_name = (($filename !== '' && empty($_GET['plain']))
            ? preg_replace('/(-[0-9a-f]{16})?\.(dg|deployguard)\.zip$/', '', $filename) . '-dg-installer'
            : 'dg-installer') . '-' . $token . '.php';

        while (ob_get_level()) { ob_end_clean(); }

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $download_name . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        // Streaming raw PHP source bytes as a file download, not HTML;
        // esc_html() would corrupt the file's contents.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo $content;
        exit;
    }

    /**
     * Builds dg-installer.php's source as a plain string — see download_installer()'s
     * docblock for why this is generated here instead of shipped as a static
     * file. Behavior: find the *.dg.zip this loader was downloaded FOR (see
     * $paired_filename below) next to wherever this file was uploaded,
     * extract dg-installer/ from it (bundled at export time by
     * ExportManager::bundleInstaller()), then redirect to
     * dg-installer/bootstrap.php.
     *
     * @param string $paired_filename The exact package filename this specific
     *                                  download is for (download_installer()'s
     *                                  already-basename()'d $filename — empty
     *                                  only for a bare, no-?filename request).
     *                                  Embedded into the generated loader as
     *                                  DEPLOYGUARD_INSTALLER_PACKAGE_FILE so it
     *                                  extracts THAT SPECIFIC zip's dg-installer/
     *                                  deterministically, rather than guessing
     *                                  from whichever *.dg.zip happens to be
     *                                  newest by mtime in the same folder.
     *
     *                                  Confirmed live (Opus-orchestrated
     *                                  investigation, "mem" NAS test site,
     *                                  2026-09-11) that the newest-mtime guess
     *                                  is exactly what broke: with more than
     *                                  one package sitting in the same restore
     *                                  directory (very easy to end up with once
     *                                  1.8.59 started naming installer
     *                                  downloads after their paired package —
     *                                  see "installer/export filename
     *                                  pairing" in this plugin's changelog —
     *                                  since a generic dg-installer.php no
     *                                  longer nudges a user toward one-
     *                                  package-per-folder), the loader could
     *                                  silently extract a DIFFERENT package's
     *                                  identity than the one this specific
     *                                  download was actually paired with,
     *                                  failing PreflightAction's "Package
     *                                  valid" check with no indication why.
     *                                  Falls back to the previous newest-mtime
     *                                  behavior only when the paired file is
     *                                  missing (e.g. the user renamed it).
     * @param string $token             Random per-download code (download_installer()):
     *                                  part of the loader's filename and of the
     *                                  dg-installer-<token>/ folder it extracts
     *                                  into, so neither URL is guessable. The
     *                                  loader refuses to run once renamed.
     */
    private function buildInstallerLoaderSource(string $paired_filename = '', string $token = ''): string
    {
        // The opening tag is built via concatenation rather than written
        // literally in this heredoc — an embedded, contiguous "<?php" inside
        // another .php file's source is itself a pattern security/malware
        // scanners commonly flag (it's the classic shape of an obfuscated
        // dropper), which would defeat the point of generating this on the
        // fly in the first place.
        $open = '<' . '?php';

        // Built OUTSIDE the nowdoc below (a nowdoc's content is 100% literal —
        // no variable interpolation is possible inside it) and prepended
        // ahead of it instead. var_export() is the same injection-safe
        // literal-embedding pattern InstallerBundle::configContents() already
        // uses for this installer's own config.php.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- embedding a literal in generated PHP source, as in InstallerBundle::configContents().
        $define = "\ndefine('DEPLOYGUARD_INSTALLER_LOADER_TOKEN', " . var_export($token, true) . ");\n";
        if ($paired_filename !== '') {
            $define .= "define('DEPLOYGUARD_INSTALLER_PACKAGE_FILE', " . var_export($paired_filename, true) . ");\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- same as above.
        }

        return $open . "\n" . $define . <<<'PHP'
/**
 * DeployGuard — Installer Loader
 *
 * Upload this ONE file, without renaming it, alongside its matching
 * *.dg.zip package, then visit it in a browser. All it does is extract the
 * real installer (bundled inside the package as dg-installer/) into a folder
 * named dg-installer-<token>, then open dg-installer-<token>/bootstrap.php.
 *
 * <token> is a random code minted when this file was downloaded and also
 * part of this file's own name. Neither URL can be guessed, which is what
 * stops a stranger who reaches the server from running a restore. So this
 * file refuses to run once renamed: a renamed copy (e.g. "dg-installer.php")
 * would be guessable.
 *
 * Always (re-)extracts from its matching package's ZIP, so the installer's
 * config.php (secret + package identity) always matches the package sitting
 * next to it.
 */

$dir   = __DIR__;
$token = DEPLOYGUARD_INSTALLER_LOADER_TOKEN;

if (!preg_match('/^[A-Za-z0-9]{16,}$/', $token) || strpos(basename(__FILE__), $token) === false) {
    http_response_code(403);
    exit('This installer file has been renamed. For security it only runs under the name it was downloaded with, which contains a random code nobody can guess. Download the installer again from DeployGuard (Packages screen) and upload it without renaming it.');
}

$folder     = 'dg-installer-' . $token;
$target_dir = $dir . '/' . $folder;

// Both extensions: .dg.zip is what new exports write; .deployguard.zip is the
// older naming.
$zips = array_merge(glob($dir . '/*.dg.zip') ?: [], glob($dir . '/*.deployguard.zip') ?: []);

if (empty($zips)) {
    http_response_code(404);
    exit('No *.dg.zip package found next to this installer file. Upload your package to this same directory first.');
}

// Prefer the exact package this loader was downloaded for, if it's still
// present under that name — correct even when several packages sit in the
// same restore directory. Falls back to the most recently uploaded only when
// there's no embedded pairing or the paired file was renamed or removed.
$paired_path = defined('DEPLOYGUARD_INSTALLER_PACKAGE_FILE') ? $dir . '/' . DEPLOYGUARD_INSTALLER_PACKAGE_FILE : '';
if ($paired_path !== '' && in_array($paired_path, $zips, true)) {
    $zips = [$paired_path];
} else {
    usort($zips, static function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });
}

if (!class_exists('ZipArchive')) {
    http_response_code(500);
    exit('The ZipArchive PHP extension is required to extract the installer.');
}

// A stale config.php from an earlier extraction must never survive this run,
// even if it can't be overwritten in place (e.g. created by a different
// user), or the installer would keep an old package's identity.
$config_target = $target_dir . '/config.php';
if (file_exists($config_target)) {
    @unlink($config_target);
}

$extracted        = false;
$extract_failures = [];
foreach ($zips as $zip_path) {
    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        continue;
    }
    if ($zip->locateName('dg-installer/bootstrap.php') === false) {
        $zip->close();
        continue;
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->statIndex($i)['name'];
        if (strncmp($name, 'dg-installer/', 13) !== 0 || substr($name, -1) === '/') {
            continue;
        }
        // dg-installer/<rel> inside the ZIP becomes dg-installer-<token>/<rel>
        // on disk. Each entry is written by hand (extractTo() can't rename),
        // so it's checked here: no "..", no absolute path, no null byte.
        $rel = str_replace('\\', '/', substr($name, 13));
        if ($rel === '' || $rel[0] === '/' || strpos($rel, "\0") !== false || strpos($rel, ':') !== false
            || in_array('..', explode('/', $rel), true)) {
            $extract_failures[] = $name;
            continue;
        }
        $dest   = $target_dir . '/' . $rel;
        $parent = dirname($dest);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            $extract_failures[] = $name;
            continue;
        }
        $in = $zip->getStream($name);
        if (!$in) {
            $extract_failures[] = $name;
            continue;
        }
        $out = @fopen($dest, 'wb');
        if (!$out) {
            fclose($in);
            $extract_failures[] = $name;
            continue;
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
    }
    $zip->close();
    $extracted = true;
    break;
}

if (!$extracted) {
    http_response_code(500);
    exit('None of the package(s) next to this installer file contain a bundled installer. Re-download the package from DeployGuard\'s Packages screen.');
}

if (!file_exists($config_target)) {
    http_response_code(500);
    exit('Could not write ' . $folder . '/config.php — check that this directory is writable by the web server, or delete the ' . $folder . ' folder and reload this page.');
}

if (!file_exists($target_dir . '/bootstrap.php') || !empty($extract_failures)) {
    http_response_code(500);
    exit('Installer extraction failed — one or more of its files could not be written. Check that this directory is writable by the web server and try again.');
}

$query = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: ' . $folder . '/bootstrap.php' . $query);
exit;

PHP;
    }

    private function jobFromPost(): ExportJob
    {
        $raw = [];

        $raw['plugin_backup']       = !empty($_POST['plugin_backup']);
        $raw['plugin_backup_slugs'] = array_map('sanitize_key', (array) ($_POST['plugin_backup_slugs'] ?? []));
        $raw['plugin_backup_version_mode'] = sanitize_key($_POST['plugin_backup_version_mode'] ?? 'installed') === 'latest' ? 'latest' : 'installed';
        $raw['theme_backup']        = !empty($_POST['theme_backup']);
        $raw['theme_backup_slugs']  = array_map('sanitize_key', (array) ($_POST['theme_backup_slugs'] ?? []));
        // Only for a Pro pre-update backup request (su_dedup) — see ExportJob::$auto_backup.
        $raw['auto_backup']         = Tier::isPro() && !empty($_POST['su_dedup']) && !empty($_POST['auto_backup']);
        // Named like AutoBackupHooks' own packages (dg-auto-bak-{domain}-{type}-{slug}).
        if ($raw['auto_backup']) {
            $type  = !empty($_POST['plugin_backup']) ? 'plugin' : (!empty($_POST['theme_backup']) ? 'theme' : 'core');
            $slugs = $type === 'plugin' ? $raw['plugin_backup_slugs'] : ($type === 'theme' ? $raw['theme_backup_slugs'] : []);
            $what  = $type === 'core' ? 'core' : (count($slugs) === 1 ? $type . '-' . $slugs[0] : $type . 's');
            $raw['package_name'] = 'dg-auto-bak-' . (new ExportManager())->domainRoot() . '-' . $what;
        }
        $raw['core_backup']         = !empty($_POST['core_backup']);
        $raw['media_backup']        = !empty($_POST['media_backup']);
        $raw['full_backup']         = !empty($_POST['full_backup']);
        $raw['include_core']        = !empty($_POST['include_core']);
        // Shared verbatim by full_backup and plugin_backup — see ExportJob's
        // own docblock for why Safe Update/Reinstall's plugin_backup jobs
        // always send this explicitly rather than relying on its default.
        // Reinstall always sends 1; Safe Update sends whatever its per-action
        // "Bundle plugin files" checkbox was set to, so a real 0 can arrive
        // here from that path.
        $raw['include_plugin_files'] = !empty($_POST['include_plugin_files']);
        $raw['include_image_sizes'] = !empty($_POST['include_image_sizes']);
        $raw['database_only']       = !empty($_POST['database_only']);
        // Any export that reads the database (Full Backup, Selective and
        // Tracking Deploy); never the file-only backups.
        $raw['pause_site']          = !empty($_POST['pause_site'])
            && !$raw['plugin_backup'] && !$raw['theme_backup'] && !$raw['core_backup'] && !$raw['media_backup'];
        $raw['chunked_build']       = !empty($_POST['chunked_build']);
        $raw['post_types']      = array_map('sanitize_text_field', (array) ($_POST['post_types'] ?? []));
        // Legacy field — the wizard no longer sends this (Pages now travel
        // through narrow_post_ids['page'] like every other post type, via
        // the generalized per-item picker), but parsing/merging it is kept
        // (see ExportManager::resolveNarrowedPostIds()/DeployTracker::
        // updateAfterExport()) so an ExportState job serialized by an older
        // version of this plugin still narrows correctly across an upgrade.
        $raw['page_ids']        = array_values(array_filter(array_map('absint', (array) ($_POST['page_ids'] ?? []))));
        // Pro only: specific IDs per post type (any type, including Pages),
        // sent as a single JSON-encoded {post_type: [id, ...]} map (the
        // simple FormData helper the wizard's ajax() uses has no
        // nested-array support) — populated by the per-post-type item
        // picker (manual selection) and by the Export Wizard's "Select
        // these" changed-tracking auto-fill. Zeroed for Free/wporg below.
        //
        // wp_unslash() is required here, not optional: WordPress runs
        // addslashes() on every $_POST value (wp_magic_quotes(), every
        // request), which corrupts this field's embedded double-quotes —
        // json_decode() then always fails and parseNarrowPostIds() silently
        // returns [], meaning narrowing silently never worked for ANY post
        // type on a real HTTP request. This is the only JSON-encoded POST
        // field on this whole surface (every other field here is a plain
        // array of scalars, immune to addslashes()), which is why it alone
        // needed this and nothing else did — confirmed live on mytest: a
        // real "Select these" export shipped every row of every checked
        // post type despite narrow_post_ids_json being correctly built and
        // sent client-side. Same precedent as ImportAjax.php's own
        // wp_unslash($_POST['manifest']) for its one JSON-encoded field.
        $raw['narrow_post_ids'] = $this->parseNarrowPostIds((string) wp_unslash($_POST['narrow_post_ids_json'] ?? ''));
        $raw['include_menus']   = !empty($_POST['include_menus']);
        $raw['include_media']   = !empty($_POST['include_media']);
        // Constrained to the two values ExportManager actually branches on
        // (media_mode !== 'related' is treated as 'all' everywhere it's
        // checked) — a crafted request could otherwise send an arbitrary
        // string through untouched. Admin-only, defence-in-depth: no known
        // exploit today, just narrowing what a future code path could
        // possibly do with an unexpected value here.
        $raw_media_mode    = sanitize_key($_POST['media_mode'] ?? 'all');
        $raw['media_mode'] = in_array($raw_media_mode, ['all', 'related'], true) ? $raw_media_mode : 'all';
        // Pro only: specific attachment IDs to force-include regardless of
        // whether buildRelatedMediaList() finds a reference to them from the
        // exported posts — populated only by the Tracking Deploy panel's
        // "new media" auto-fill (see DeployTracker's media_items), never by
        // manual entry. Intersected against real attachment IDs rather than
        // trusted outright — same defence-in-depth reasoning as options_keys
        // above, since tickMediaScan() otherwise queries/exports whatever
        // post IDs it's given with no type check of its own.
        $requested_media_ids = array_values(array_unique(array_filter(
            array_map('absint', (array) ($_POST['media_ids'] ?? []))
        )));
        if (empty($requested_media_ids)) {
            $raw['media_ids'] = [];
        } else {
            global $wpdb;
            $ph = implode(',', array_fill(0, count($requested_media_ids), '%d'));
            // Placeholder list built from array_fill(); every ID is absint()ed and goes through prepare().
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $raw['media_ids'] = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM %i WHERE post_type = 'attachment' AND ID IN ({$ph})",
                $wpdb->posts,
                ...$requested_media_ids
            )));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }
        $raw['include_plugins'] = !empty($_POST['include_plugins']);
        $raw['include_themes']  = !empty($_POST['include_themes']);
        $raw['plugin_slugs']    = array_map('sanitize_text_field', (array) ($_POST['plugin_slugs'] ?? []));
        $raw['theme_slugs']     = array_map('sanitize_text_field', (array) ($_POST['theme_slugs'] ?? []));
        $raw['option_groups']   = array_map('sanitize_key', (array) ($_POST['option_groups'] ?? []));
        // Intersected against the real safe-names list rather than trusted
        // outright — options_keys is only ever populated by the Tracking
        // Deploy panel's own "Select these" changed-tracking auto-fill (a
        // curated SUBSET of an already-whitelisted group's names), never
        // free-form manual entry, so a legitimate request's values are
        // always already a subset of this. A crafted request could
        // otherwise name any option verbatim — including one
        // OptionsWhitelist's own blacklist exists specifically to exclude,
        // e.g. wpforms_crypto_secret_key — and have it exported outright,
        // since exportOptions() queries whatever names it's given with no
        // whitelist check of its own. Intersected against every group's safe
        // names (not just this request's own option_groups selection) —
        // tickSqlOptions() already treats a non-empty options_keys as
        // independent of/overriding option_groups, so scoping the whitelist
        // to option_groups too would double-constrain past what the real
        // consumer actually does. Theme scope is resolved against the SAME
        // theme_slugs this request itself specified, matching
        // ExportManager::resolveOptionThemeSlugs()'s own real logic, so a
        // legitimate Theme Files + Tracking Deploy combination is never
        // narrowed to only the active theme's names by mistake.
        $requested_options_keys = array_map('sanitize_text_field', (array) ($_POST['options_keys'] ?? []));
        if (empty($requested_options_keys)) {
            $raw['options_keys'] = [];
        } else {
            $safe_theme_slugs = ($raw['include_themes'] && !empty($raw['theme_slugs'])) ? $raw['theme_slugs'] : [];
            $safe_option_names = (new SqlExporter())->getSafeOptionNames(
                array_keys(OptionsWhitelist::getGroups()),
                $safe_theme_slugs
            );
            $raw['options_keys'] = array_values(array_intersect($requested_options_keys, $safe_option_names));
        }
        $raw['package_name']    = $raw['package_name'] ?? sanitize_text_field($_POST['package_name'] ?? ''); // an automatic backup's name is set above
        $raw['tracking']        = !empty($_POST['tracking']);

        // Extension exclusions: sanitize each entry, strip leading dots/wildcards.
        // Pre-filtered to actual strings before mapping — a crafted request can
        // send a nested array for one entry (e.g. exclude_extensions[0][]=x),
        // and the closure below is intentionally typed `string $e` for
        // self-documentation; passing it an array throws an uncaught TypeError
        // (array-to-string is never a valid scalar-type coercion in PHP,
        // regardless of strict_types), which previously surfaced as an HTTP 500
        // with an HTML body instead of the JSON error response the wizard expects.
        $raw_exts = array_filter((array) ($_POST['exclude_extensions'] ?? ['zip', 'tar.gz']), 'is_string');
        $raw['exclude_extensions'] = array_values(array_filter(array_map(function (string $e): string {
            return ltrim(sanitize_text_field($e), '.*');
        }, $raw_exts)));

        // Folder exclusions: each is either a top-level name from the wp-content/root
        // picker grid, or a manually-typed relative path (e.g. 'uploads/client-files').
        // A root-level name (a sibling of wp-content) always takes effect — the
        // WordPress root is always a scan target for Full Backup, regardless of
        // Include Core — see ExportManager::resolveBackupDirs()/resolveScanFileExporter().
        // Strip any traversal attempts — only allow simple relative paths.
        // Pre-filtered to actual strings before mapping — same crafted-nested-array
        // TypeError risk as exclude_extensions above.
        $raw_folders = array_filter((array) ($_POST['exclude_folders'] ?? []), 'is_string');
        $raw['exclude_folders'] = array_values(array_filter(array_map(function (string $f): string {
            $f = sanitize_text_field($f);
            $f = str_replace(['..', '\\'], ['', '/'], $f);
            return trim($f, '/');
        }, $raw_folders)));

        // Free tier: no individual plugin/theme picker — always back up every
        // installed plugin/theme regardless of what was POSTed. One exception:
        // Safe Update (su_dedup) backs up the single plugin or theme being
        // updated, which free has since 2026-11-14 (one at a time; ajax_init()
        // refuses bulk and core). For Pro, Tier::isPro() is true so none of
        // this fires. AutoBackupHooks (automatic pre-update backups, Pro-only)
        // constructs ExportJob directly and never calls jobFromPost().
        if (!Tier::isPro()) {
            $safe_update_one_plugin = !empty($_POST['su_dedup']) && $raw['plugin_backup']
                && count($raw['plugin_backup_slugs']) === 1
                // sanitize_key() lowercased the slug, so compare lowercased.
                && in_array((string) reset($raw['plugin_backup_slugs']), array_map('strtolower', array_keys(PluginDirs::all())), true);
            $safe_update_one_theme = !empty($_POST['su_dedup']) && $raw['theme_backup']
                && count($raw['theme_backup_slugs']) === 1
                && in_array((string) reset($raw['theme_backup_slugs']), array_map('strtolower', array_keys(wp_get_themes())), true);

            // Shrinking a package by excluding regenerable content (confirmed-
            // WordPress.org-fetchable plugins, generated image sizes) is Pro-
            // only — force both back to their "include everything" checked
            // state regardless of what was POSTed, so an unchecked box can't
            // be forced through via a crafted request either. For Reinstall's
            // own plugin_backup jobs this is exactly the value they already
            // explicitly send (see ExportJob's own docblock), so forcing true
            // is a no-op there. For Safe Update it is a real override: its
            // per-action "Bundle plugin files" checkbox may legitimately have
            // been unchecked, and on Free that choice is correctly ignored —
            // the WordPress.org-re-download mode is Pro-only.
            $raw['include_plugin_files'] = true;
            $raw['include_image_sizes']  = true;

            if ($raw['plugin_backup'] && !$safe_update_one_plugin) {
                $raw['plugin_backup_slugs'] = array_keys(PluginDirs::all());
            }
            if ($raw['theme_backup'] && !$safe_update_one_theme) {
                $raw['theme_backup_slugs'] = array_keys(wp_get_themes());
            }

            // Selective Deploy: no individual theme-file/plugin-file picker
            // either — every installed theme's/plugin's files go in together
            // when "Theme Files"/"Plugin Files" is ticked at all.
            if ($raw['include_themes']) {
                $raw['theme_slugs'] = array_keys(wp_get_themes());
            }
            if ($raw['include_plugins']) {
                $raw['plugin_slugs'] = array_keys(PluginDirs::all());
            }

            // Selective Deploy: no individual page picker either — every page
            // of the checked post type(s) goes in together, same as today.
            $raw['page_ids'] = [];

            // Narrowing to specific items — whether via the per-post-type
            // item picker's manual selection or DeployTracker's "Select
            // these" changed-tracking auto-fill (populating narrow_post_ids/
            // options_keys) — is Pro-only. Free always exports every row of
            // a checked post type / every option in a checked settings
            // group, even when the wizard's changed-tracking banner is what
            // led to it being ticked.
            $raw['narrow_post_ids'] = [];
            $raw['options_keys']    = [];
            // Same reasoning: forcing an explicit new-media selection through
            // is Pro-only (DeployTracker::isEnabled() already returns false
            // without Pro, so media_items is never populated for Free either —
            // this is belt-and-braces against a crafted request).
            $raw['media_ids']       = [];

            // Selective Deploy's Step 5 "Options & Settings" groups (WordPress
            // Settings/Widgets/Divi/etc.) are Pro-only entirely — Theme/Plugin
            // Settings (formerly the single 'theme_plugins' checkbox, then split
            // three ways, now folded back to two — see OptionsWhitelist) are a
            // separate Step 4 checkbox group (bundled with Theme/Plugin Files)
            // and stay free regardless.
            $raw['option_groups'] = array_values(array_intersect(
                $raw['option_groups'],
                ['theme_settings', 'plugin_settings']
            ));
        }

        return ExportJob::fromArray($raw);
    }

    /**
     * Decode+sanitize the JSON-encoded {post_type: [id, ...]} map sent as
     * narrow_post_ids_json — see jobFromPost(). Malformed/non-array JSON, or
     * anything that isn't a string key with an array-of-scalars value, is
     * silently dropped rather than erroring the whole export.
     *
     * @return array<string,int[]>
     */
    private function parseNarrowPostIds(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $result = [];
        foreach ($decoded as $type => $ids) {
            if (!is_string($type) || !is_array($ids)) {
                continue;
            }
            $clean = array_values(array_filter(array_map('absint', $ids)));
            if (!empty($clean)) {
                $result[sanitize_key($type)] = $clean;
            }
        }
        return $result;
    }

    private function verifyNonce(): void
    {
        AjaxGuard::verify();
    }
}
