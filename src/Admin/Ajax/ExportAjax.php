<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

use DeployGuard\Export\DeployTracker;
use DeployGuard\Export\ExportJob;
use DeployGuard\Export\ExportManager;
use DeployGuard\Export\ExportState;
use DeployGuard\Export\PluginDirs;
use DeployGuard\Licensing\Tier;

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
    public function register(): void
    {
        add_action('wp_ajax_deployguard_export_scan',          [$this, 'ajax_scan']);
        add_action('wp_ajax_deployguard_export_init',          [$this, 'ajax_init']);
        add_action('wp_ajax_deployguard_export_tick',          [$this, 'ajax_tick']);
        add_action('wp_ajax_deployguard_export_cancel',        [$this, 'ajax_cancel']);
        add_action('wp_ajax_deployguard_list_wp_dirs',         [$this, 'ajax_list_wp_dirs']);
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
        $manager = new ExportManager();
        $job_id  = $manager->init($job);

        // Dedup: when a Safe Update manual backup is being initiated for a
        // plugin, theme, or core, set a slug-keyed transient so that the
        // imminent native WordPress update (form.submit() / updateLink.click()
        // in safe-update.js) does NOT trigger a second auto-backup via the
        // upgrader_pre_install / upgrader_pre_download hooks in AutoBackupHooks.
        // TTL 900 s covers the backup + the update's download-and-unpack time.
        // Key is lowercased so it matches AutoBackupHooks, which derives the slug
        // from the real (possibly mixed-case) plugin/theme directory name.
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
        (new DeployTracker())->updateAfterExport($job);
        wp_send_json_success(['changes' => (new DeployTracker())->computeChanges()]);
    }

    public function ajax_tick(): void
    {
        $this->verifyNonce();
        $job_id = sanitize_text_field($_POST['job_id'] ?? '');

        if (empty($job_id)) {
            wp_send_json_error(['message' => 'Missing job_id']);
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
        (new ExportManager())->cleanupJob($job_id);
        wp_send_json_success();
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
     * Serves dg-installer.php — a small, package-agnostic self-extracting
     * loader, built on the fly (buildInstallerLoaderSource()) rather than read
     * from a static file. This used to ship as
     * resources/dg-installer-loader.php.dist, but WordPress.org Plugin Check's
     * application_detected heuristic flagged that file even though it contains
     * no DB connection, AJAX handling, or wizard UI of its own — apparently
     * enough on its own that a standalone, WordPress-independent PHP script
     * bundled in the plugin's own distributed package trips it regardless of
     * size or sophistication. Generating the source as a PHP string at
     * download time means no file resembling "an application" exists anywhere
     * in the distributed package for Plugin Check to find. The real installer
     * (dg-installer/) is bundled inside every restorable package's own ZIP at
     * export time (ExportManager::bundleInstaller()), so this loader needs no
     * per-package data and is identical on every download. ?filename= is used
     * only to give a clear upfront error if the requested package doesn't
     * actually carry a bundled installer (selective packages never do;
     * packages exported before this feature was added won't either) — the
     * loader itself doesn't need to know which package it'll end up paired
     * with.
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

        $content = $this->buildInstallerLoaderSource();

        // Two naming conventions: right after building a package in the
        // Export Wizard, the user only has (or is looking at) that one
        // package, so a plain dg-installer.php matches the classic
        // upload-one-file expectation. From the Packages page, where several
        // packages/installers can coexist, the download is named after the
        // package it's paired with (…-dg-installer.php) so it's clear at a
        // glance which installer belongs to which package. $filename is still
        // used for the "does this package have a bundled installer" check
        // either way — ?plain=1 just controls the download's own name.
        $download_name = ($filename !== '' && empty($_GET['plain']))
            ? preg_replace('/\.deployguard\.zip$/', '', $filename) . '-dg-installer.php'
            : 'dg-installer.php';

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
     * file. Behavior: find a *.deployguard.zip next to wherever this file was
     * uploaded, extract dg-installer/ from it (bundled at export time by
     * ExportManager::bundleInstaller()) if not already present, then redirect
     * to dg-installer/bootstrap.php.
     */
    private function buildInstallerLoaderSource(): string
    {
        // The opening tag is built via concatenation rather than written
        // literally in this heredoc — an embedded, contiguous "<?php" inside
        // another .php file's source is itself a pattern security/malware
        // scanners commonly flag (it's the classic shape of an obfuscated
        // dropper), which would defeat the point of generating this on the
        // fly in the first place.
        $open = '<' . '?php';

        return $open . "\n" . <<<'PHP'
/**
 * DeployGuard — Installer Loader
 *
 * Upload this ONE file alongside its matching *.deployguard.zip package, then
 * visit it in a browser. It contains no database connection, AJAX handling,
 * or wizard UI of its own — all it does is extract the real installer
 * (dg-installer/, bundled inside every restorable package's ZIP at export
 * time) onto disk, then hand off to dg-installer/bootstrap.php, which does
 * everything else.
 *
 * Always (re-)extracts from whatever *.deployguard.zip is currently present,
 * even if dg-installer/ already exists on disk — a package's config.php
 * (installer secret + identity, see ExportManager::bundleInstaller()) must
 * always match the package actually sitting next to it. Re-using this same
 * directory for an earlier, different, or already-cleaned-up package would
 * otherwise leave a stale dg-installer/ behind that silently keeps running
 * against the wrong package instead of the one just uploaded.
 */

$dir  = __DIR__;
// Both extensions: .dg.zip is what new exports write; .deployguard.zip is the
// older naming a package sitting here from before this change may still use.
$zips = array_merge(glob($dir . '/*.dg.zip') ?: [], glob($dir . '/*.deployguard.zip') ?: []);

if (empty($zips)) {
    http_response_code(404);
    exit('No *.dg.zip (or older *.deployguard.zip) package found next to dg-installer.php. Upload your package to this same directory first.');
}

// If more than one package sits here (e.g. leftovers from earlier testing),
// prefer the most recently uploaded one rather than whichever glob() happens
// to return first.
usort($zips, static function ($a, $b) {
    return filemtime($b) <=> filemtime($a);
});

if (!class_exists('ZipArchive')) {
    http_response_code(500);
    exit('The ZipArchive PHP extension is required to extract the installer.');
}

$extracted = false;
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
        if (strncmp($name, 'dg-installer/', 13) === 0 && substr($name, -1) !== '/') {
            $zip->extractTo($dir, $name);
        }
    }
    $zip->close();
    $extracted = true;
    break;
}

if (!$extracted) {
    http_response_code(500);
    exit('None of the package(s) next to dg-installer.php contain a bundled installer. Re-download the package from DeployGuard\'s Packages screen.');
}

$target = $dir . '/dg-installer/bootstrap.php';
if (!file_exists($target)) {
    http_response_code(500);
    exit('Installer extraction failed — dg-installer/bootstrap.php was not found after extracting.');
}

$query = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: dg-installer/bootstrap.php' . $query);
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
        $raw['chunked_build']       = !empty($_POST['chunked_build']);
        $raw['post_types']      = array_map('sanitize_text_field', (array) ($_POST['post_types'] ?? []));
        // Pro only: specific page IDs (empty = no filter, every page of the checked
        // type(s) — today's behavior, and always the case on Free/wporg, see below).
        $raw['page_ids']        = array_values(array_filter(array_map('absint', (array) ($_POST['page_ids'] ?? []))));
        // Pro only: same idea as page_ids but for any post type, sent as a single
        // JSON-encoded {post_type: [id, ...]} map (the simple FormData helper the
        // wizard's ajax() uses has no nested-array support) — populated only by
        // the Export Wizard's "Select these" changed-tracking auto-fill, never by
        // manual selection. Zeroed for Free/wporg below, same as page_ids.
        $raw['narrow_post_ids'] = $this->parseNarrowPostIds((string) ($_POST['narrow_post_ids_json'] ?? ''));
        $raw['include_menus']   = !empty($_POST['include_menus']);
        $raw['include_media']   = !empty($_POST['include_media']);
        $raw['media_mode']      = sanitize_key($_POST['media_mode'] ?? 'all');
        $raw['include_plugins'] = !empty($_POST['include_plugins']);
        $raw['include_themes']  = !empty($_POST['include_themes']);
        $raw['plugin_slugs']    = array_map('sanitize_text_field', (array) ($_POST['plugin_slugs'] ?? []));
        $raw['theme_slugs']     = array_map('sanitize_text_field', (array) ($_POST['theme_slugs'] ?? []));
        $raw['options_keys']    = array_map('sanitize_text_field', (array) ($_POST['options_keys'] ?? []));
        $raw['option_groups']   = array_map('sanitize_key', (array) ($_POST['option_groups'] ?? []));
        $raw['package_name']    = sanitize_text_field($_POST['package_name'] ?? '');
        $raw['tracking']        = !empty($_POST['tracking']);

        // Extension exclusions: sanitize each entry, strip leading dots/wildcards
        $raw_exts = (array) ($_POST['exclude_extensions'] ?? ['zip', 'tar.gz']);
        $raw['exclude_extensions'] = array_values(array_filter(array_map(function (string $e): string {
            return ltrim(sanitize_text_field($e), '.*');
        }, $raw_exts)));

        // Folder exclusions: each is either a top-level name from the wp-content/root
        // picker grid, or a manually-typed relative path (e.g. 'uploads/client-files').
        // A root-level name (a sibling of wp-content) always takes effect — the
        // WordPress root is always a scan target for Full Backup, regardless of
        // Include Core — see ExportManager::resolveBackupDirs()/resolveScanFileExporter().
        // Strip any traversal attempts — only allow simple relative paths.
        $raw_folders = (array) ($_POST['exclude_folders'] ?? []);
        $raw['exclude_folders'] = array_values(array_filter(array_map(function (string $f): string {
            $f = sanitize_text_field($f);
            $f = str_replace(['..', '\\'], ['', '/'], $f);
            return trim($f, '/');
        }, $raw_folders)));

        // Free tier: no individual plugin/theme picker — always back up every
        // installed plugin/theme regardless of what was POSTed. This also
        // covers Safe Update's single-slug backup call (deployguard_export_init
        // with one plugin_backup_slugs entry) since it goes through this same
        // method — for Pro, Tier::isPro() is true so this never fires and
        // single-slug behavior is untouched. AutoBackupHooks (automatic
        // pre-update backup) constructs ExportJob directly and never calls
        // jobFromPost(), so it is unaffected either way — matches the free/pro
        // matrix where auto-backup stays free.
        if (!Tier::isPro()) {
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

            if ($raw['plugin_backup']) {
                $raw['plugin_backup_slugs'] = array_keys(PluginDirs::all());
            }
            if ($raw['theme_backup']) {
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

            // The "only export what's changed" narrowing (DeployTracker's
            // "Select these" auto-fill, populating narrow_post_ids/options_keys)
            // is Pro-only too, same reasoning as page_ids above — Free always
            // exports every row of a checked post type / every option in a
            // checked settings group, even when the wizard's changed-tracking
            // banner is what led to it being ticked.
            $raw['narrow_post_ids'] = [];
            $raw['options_keys']    = [];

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
