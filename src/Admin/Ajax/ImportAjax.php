<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

use DeployGuard\Import\CompatibilityChecker;
use DeployGuard\Import\ImportJob;
use DeployGuard\Import\ImportManager;
use DeployGuard\Import\ImportState;
use DeployGuard\Import\PackageReader;

/**
 * AJAX surface for the Import Wizard and the accept/rollback lifecycle:
 * upload → analyse (read manifest + compatibility check) → init → tick loop
 * → swap (apply) → accept | rollback. swap()/rollback() deliberately skip
 * wp_cache_flush() after touching the DB — see the inline notes on each —
 * because it can trigger a fatal-error HTML page that corrupts the JSON
 * response before wp_send_json_success() runs.
 *
 * Every action method calls $this->verifyNonce() as its first statement,
 * before touching $_POST/$_GET — see ExportAjax's identical docblock note
 * for why PHPCS's nonce sniff can't see that, and why the sanitization sniffs
 * are similarly false positives here (every string/array value already goes
 * through a real sanitizer; remaining raw reads are boolean-existence checks).
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class ImportAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_import_upload',   [$this, 'ajax_upload']);
        add_action('wp_ajax_deployguard_import_analyse',  [$this, 'ajax_analyse']);
        add_action('wp_ajax_deployguard_import_init',     [$this, 'ajax_init']);
        add_action('wp_ajax_deployguard_import_tick',     [$this, 'ajax_tick']);
        add_action('wp_ajax_deployguard_import_swap',     [$this, 'ajax_swap']);
        add_action('wp_ajax_deployguard_import_cancel',   [$this, 'ajax_cancel']);
        add_action('wp_ajax_deployguard_import_rollback', [$this, 'ajax_rollback']);
        add_action('wp_ajax_deployguard_import_accept',   [$this, 'ajax_accept']);
    }

    public function ajax_upload(): void
    {
        $this->verifyNonce();

        if (empty($_FILES['package_file'])) {
            wp_send_json_error(['message' => 'No file uploaded.']);
        }

        $file = $_FILES['package_file'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => 'Upload error code: ' . $file['error']]);
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'zip') {
            wp_send_json_error(['message' => 'Invalid file type. Expected a .dg.zip (or older .deployguard.zip) file.']);
        }

        // Extension alone is just a filename hint — check the actual file content
        // starts with a real ZIP signature before trusting it any further (the
        // extraction/manifest-parsing code downstream assumes a genuine zip).
        $signature = @file_get_contents($file['tmp_name'], false, null, 0, 4);
        $valid_zip_signatures = ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"];
        if ($signature === false || !in_array($signature, $valid_zip_signatures, true)) {
            wp_send_json_error(['message' => 'Invalid file type. Expected a .dg.zip (or older .deployguard.zip) file.']);
        }

        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        add_filter('upload_dir', [$this, 'redirectToImportsDir']);
        try {
            // 'zip' isn't in WordPress's default allowed mime types (deliberately, for
            // security) — this is the same override WordPress core itself uses for its
            // own plugin/theme .zip uploads. test_form is false since this request has
            // no $_POST['action'] form field to check against.
            $upload = wp_handle_upload($file, [
                'test_form' => false,
                'mimes'     => ['zip' => 'application/zip'],
            ]);
        } finally {
            remove_filter('upload_dir', [$this, 'redirectToImportsDir']);
        }

        if (!empty($upload['error'])) {
            wp_send_json_error(['message' => $upload['error']]);
        }

        wp_send_json_success([
            'package_path' => $upload['file'],
            'package_name' => basename($upload['file']),
            'package_size' => filesize($upload['file']),
        ]);
    }

    /**
     * Redirects wp_handle_upload()'s destination from the default uploads/YYYY/MM/
     * to this plugin's own imports directory, for the duration of a single upload.
     *
     * Must be public: registered via add_filter('upload_dir', [$this, ...]) and
     * invoked by WP_Hook::apply_filters() from an entirely different class scope —
     * call_user_func_array() enforces method visibility from the caller's scope,
     * so a private method here fatals the moment WordPress's hook system tries
     * to invoke it (confirmed live: "cannot access private method ... TypeError").
     */
    public function redirectToImportsDir(array $dirs): array
    {
        $import_dir = WP_CONTENT_DIR . '/deployguard-imports';
        wp_mkdir_p($import_dir);

        $dirs['path']   = $import_dir;
        $dirs['url']    = content_url('deployguard-imports');
        $dirs['subdir'] = '';

        return $dirs;
    }

    public function ajax_analyse(): void
    {
        $this->verifyNonce();

        $package_name = sanitize_text_field($_POST['package_name'] ?? '');
        if ($package_name !== '') {
            $package_path = $this->resolvePackagePath($package_name);
            if ($package_path === null) {
                wp_send_json_error(['message' => 'Package not found in packages directory.']);
            }
        } else {
            $package_path = $this->resolveRawPackagePath($_POST['package_path'] ?? '');
            if ($package_path === null) {
                wp_send_json_error(['message' => 'Package file not found.']);
            }
        }

        $reader = new PackageReader($package_path);
        $result = $reader->read();

        if (isset($result['error'])) {
            wp_send_json_error(['message' => $result['error']]);
        }

        $result['compatibility'] = CompatibilityChecker::check($result['manifest'] ?? []);
        $result['current_versions'] = $this->currentVersions($result['manifest'] ?? []);

        wp_send_json_success($result);
    }

    /**
     * Looks up what's currently installed on THIS (destination) site for
     * each plugin/theme this package would restore, keyed by slug — lets
     * the Import Wizard show "<current> -> <import>" so the admin knows what
     * version they'd actually end up with, not just what's in the backup.
     * Empty for any other package mode (nothing to compare against).
     *
     * @return array<string,string> slug => currently-installed version
     */
    private function currentVersions(array $manifest): array
    {
        $mode = $manifest['mode'] ?? '';
        $current = [];

        if ($mode === 'plugin_backup') {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $installed = get_plugins();
            foreach (($manifest['plugin_backup']['plugins'] ?? []) as $p) {
                $slug = $p['slug'] ?? '';
                if ($slug === '') { continue; }
                $slug_lower = strtolower($slug);
                foreach ($installed as $file => $data) {
                    $real_dir = dirname($file) === '.' ? basename($file, '.php') : dirname($file);
                    if (strtolower($real_dir) === $slug_lower || strtolower(basename($file, '.php')) === $slug_lower) {
                        $current[$slug] = $data['Version'];
                        break;
                    }
                }
            }
        } elseif ($mode === 'theme_backup') {
            $installed = wp_get_themes();
            foreach (($manifest['theme_backup']['themes'] ?? []) as $t) {
                $slug = is_array($t) ? ($t['slug'] ?? '') : (string) $t;
                if ($slug !== '' && isset($installed[$slug])) {
                    $current[$slug] = $installed[$slug]->get('Version');
                }
            }
        }

        return $current;
    }

    public function ajax_init(): void
    {
        $this->verifyNonce();

        $job = $this->jobFromPost();
        $manifest_json = wp_unslash($_POST['manifest'] ?? '');
        $manifest = json_decode($manifest_json, true);

        if (!$manifest) {
            wp_send_json_error(['message' => 'Invalid manifest data.']);
        }

        $manager = new ImportManager();
        try {
            $job_id = $manager->init($job, $manifest);
        } catch (\Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }

        wp_send_json_success(['job_id' => $job_id]);
    }

    public function ajax_tick(): void
    {
        $this->verifyNonce();

        $job_id = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($job_id)) {
            wp_send_json_error(['message' => 'Missing job_id']);
        }

        // job_id ends up in a filesystem path inside ImportManager (see
        // cancel()'s own comment) — validated here too, not just in
        // ajax_cancel(), so no unvalidated id ever reaches that class at all.
        if (!ImportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }

        $manager = new ImportManager();
        $result  = $manager->tick($job_id);

        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']]);
        }

        wp_send_json_success($result);
    }

    public function ajax_swap(): void
    {
        $this->verifyNonce();

        $job_id = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($job_id)) {
            wp_send_json_error(['message' => 'Missing job_id']);
        }

        // job_id ends up in a filesystem path inside ImportManager — same
        // invariant hardening as ajax_cancel()/ajax_tick() above.
        if (!ImportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }

        // Ambiguous-match source_ids (see ImportManager::applyAmbiguousMatchDecisions())
        // the user chose "update in place" for on the Preview screen — absint'd since
        // these end up in a direct SQL UPDATE; ImportManager itself independently
        // re-validates each one against this import's own recorded ambiguous_matches
        // before acting on it, so a crafted/incorrect ID here can't touch unrelated rows.
        $merge_source_ids = array_values(array_filter(array_map('absint', (array) ($_POST['merge_source_ids'] ?? []))));

        // Same idea, for terms the user chose "Replace" for — "{taxonomy}:{source_term_id}"
        // keys (see ImportManager::applyAmbiguousTermMatchDecisions()). Each half is
        // sanitized independently (taxonomy to a safe identifier charset via sanitize_key(),
        // id via absint()) before being re-validated server-side against this import's own
        // recorded term_collisions, same never-trust-the-client pattern as merge_source_ids.
        $merge_term_keys = array_values(array_filter(array_map(
            static function ($raw): string {
                $raw = (string) $raw;
                $sep = strrpos($raw, ':');
                if ($sep === false) {
                    return '';
                }
                $taxonomy = sanitize_key(substr($raw, 0, $sep));
                $id       = absint(substr($raw, $sep + 1));
                return ($taxonomy !== '' && $id > 0) ? ($taxonomy . ':' . $id) : '';
            },
            (array) ($_POST['merge_term_keys'] ?? [])
        )));

        // Plugin file paths ticked on the Full Restore "Ready to Apply" preview
        // screen (see ImportManager::activePluginsForFullRestoreChecklist()) —
        // validated against the same file-path shape the checklist itself only
        // ever offers, so a crafted value here can't reach disablePluginsAfterFullRestore()'s
        // active_plugins update as anything but a well-formed plugin file entry.
        $plugins_to_disable = array_values(array_filter(array_map(
            static function ($raw): string {
                $raw = (string) $raw;
                return preg_match(ImportManager::PLUGIN_FILE_PATTERN, $raw) ? $raw : '';
            },
            (array) ($_POST['plugins_to_disable'] ?? [])
        )));

        // Full Restore's opt-in "create or reset an admin account" checkbox
        // (see ImportManager::createOrResetAdminAfterFullRestore()'s own
        // docblock) — sent as one JSON object rather than three separate
        // POST fields since it's a single logical unit, all-or-nothing.
        // Deliberately only type-cast to strings here, NOT rejected/nulled
        // out on invalid content (empty username, malformed email, short
        // password) — createOrResetAdminAfterFullRestore() already owns
        // that exact validation and turns a failure into a user-visible
        // warning. Never logged, never echoed back.
        //
        // wp_unslash() is required here, not optional — WordPress's own
        // wp_magic_quotes() addslashes()-escapes every $_POST value on
        // EVERY request, so a raw json_decode() against
        // $_POST['admin_account'] always failed (the escaped quotes break
        // the JSON), silently leaving $admin_account null and this whole
        // step never running AT ALL — reported live as "the admin password
        // replacement did not work" a second time, after an unrelated fix,
        // and root-caused via an Opus-orchestrated live investigation on
        // mytest: a scratch script POSTing the exact same wizard-shaped
        // payload confirmed json_decode() on the raw (slashed) value
        // returns NULL every time, only succeeding once wp_unslash() is
        // applied first. Same exact bug class already documented at
        // ExportAjax.php's narrow_post_ids_json handling — this was the
        // third JSON-encoded POST field on this AJAX surface and the only
        // one that missed the rule ('manifest', decoded elsewhere in this
        // same method, already correctly uses wp_unslash()).
        $admin_account = null;
        $raw_admin_account_post = (string) ($_POST['admin_account'] ?? '');
        if ($raw_admin_account_post !== '') {
            $raw_admin_account = json_decode(wp_unslash($raw_admin_account_post), true);
            // A non-array result (a genuine decode failure — shouldn't
            // happen with a well-behaved client sending real JSON, but if
            // it ever does) deliberately still produces a non-null,
            // all-empty $admin_account rather than reverting to null:
            // createOrResetAdminAfterFullRestore()'s own validation then
            // catches the empty username and returns a real warning,
            // instead of this whole step silently evaporating with zero
            // feedback — the exact failure mode that let the bug above go
            // unnoticed the first time it was reported. Matches this
            // method's own "validation failure surfaces a clear warning,
            // never silently vanishes" design, consistently now.
            $admin_account = [
                'username' => is_array($raw_admin_account) ? (string) ($raw_admin_account['username'] ?? '') : '',
                'email'    => is_array($raw_admin_account) ? (string) ($raw_admin_account['email'] ?? '') : '',
                'password' => is_array($raw_admin_account) ? (string) ($raw_admin_account['password'] ?? '') : '',
            ];
        }

        $manager = new ImportManager();
        $result  = $manager->swap($job_id, $merge_source_ids, $merge_term_keys, $plugins_to_disable, $admin_account);

        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']]);
        }

        // Do NOT call wp_cache_flush() here — after the table swap it triggers plugin
        // hooks / shutdown functions that query the just-replaced tables and can output
        // a WordPress fatal-error HTML page before wp_send_json_success() runs, breaking
        // the JSON response. The object cache is naturally invalidated on the next page load.

        wp_send_json_success($result);
    }

    /**
     * Discards an import that finished ticking but was never confirmed — see
     * ImportManager::cancel()'s docblock for why this is safe (nothing live has
     * been touched yet at this point) and distinct from ajax_rollback() below.
     */
    public function ajax_cancel(): void
    {
        $this->verifyNonce();

        $job_id = sanitize_text_field($_POST['job_id'] ?? '');
        if (empty($job_id)) {
            wp_send_json_error(['message' => 'Missing job_id']);
        }

        // ImportManager::cancel() concatenates this straight into a filesystem
        // path and hands it to a RECURSIVE delete with no other guard at all —
        // see cancel()'s own comment. sanitize_text_field() does not strip
        // '../', so this shape check is the only thing standing between a
        // crafted job_id and an arbitrary directory being removed.
        if (!ImportState::isValidId($job_id)) {
            wp_send_json_error(['message' => 'Invalid job_id']);
        }

        (new ImportManager())->cancel($job_id);

        wp_send_json_success();
    }

    public function ajax_rollback(): void
    {
        $this->verifyNonce();

        $manager = new ImportManager();
        $result  = $manager->rollback();

        if (!empty($result['error'])) {
            wp_send_json_error(['message' => $result['error']]);
        }

        // Do NOT call wp_cache_flush() here — after the rollback it triggers plugin
        // hooks / shutdown functions that query the just-modified tables and can output
        // a WordPress fatal-error HTML page before wp_send_json_success() runs, breaking
        // the JSON response. The object cache is naturally invalidated on the next page load.
        wp_send_json_success($result);
    }

    public function ajax_accept(): void
    {
        $this->verifyNonce();

        $manager = new ImportManager();
        $result  = $manager->accept();

        if (!empty($result['noop'])) {
            wp_send_json_error(['message' => 'No pending import to accept — it may already have been resolved.']);
        }

        wp_send_json_success($result);
    }

    private function jobFromPost(): ImportJob
    {
        $raw = [];

        $package_name = sanitize_text_field($_POST['package_name'] ?? '');
        if ($package_name !== '') {
            $raw['package_path'] = $this->resolvePackagePath($package_name) ?? '';
        } else {
            $raw['package_path'] = $this->resolveRawPackagePath($_POST['package_path'] ?? '') ?? '';
        }
        $raw['source_url']        = esc_url_raw($_POST['source_url'] ?? '');
        $raw['destination_url']   = get_site_url();
        $raw['full_restore']      = !empty($_POST['full_restore']);
        $raw['conflict_strategy'] = sanitize_key($_POST['conflict_strategy'] ?? 'overwrite_by_slug');
        $raw['author_strategy']   = sanitize_key($_POST['author_strategy'] ?? 'map_to_admin');

        return ImportJob::fromArray($raw);
    }

    private function resolvePackagePath(string $filename): ?string
    {
        $filename = basename($filename);
        if ($filename === '' || $filename[0] === '.') { return null; }
        $path = WP_CONTENT_DIR . '/deployguard-packages/' . $filename;
        if (!file_exists($path) || !is_file($path)) {
            return null;
        }

        // basename() alone blocks path-traversal via the filename, but not a
        // symlink planted inside deployguard-packages/ pointing elsewhere on
        // disk — realpath()+prefix confinement closes that, same guard
        // resolveRawPackagePath() below already applies to its own input.
        $real_path   = realpath($path);
        $allowed_dir = realpath(WP_CONTENT_DIR . '/deployguard-packages');
        if (!$real_path || !$allowed_dir || strncmp($real_path, $allowed_dir . DIRECTORY_SEPARATOR, strlen($allowed_dir) + 1) !== 0) {
            return null;
        }

        return $real_path;
    }

    /**
     * Confines an arbitrary POSTed package_path (used when the JS already has a
     * full path in hand — a just-uploaded file, or a ?restore= filename resolved
     * client-side — rather than a bare filename resolved via resolvePackagePath()
     * above) to the two directories DeployGuard actually writes packages into.
     * Without this, sanitize_text_field() alone does nothing to stop an admin-
     * capable requester from pointing PackageReader at an arbitrary file elsewhere
     * on disk — mirrors the realpath()+prefix guard ExportAjax::download_package()
     * already uses for the equivalent download-side path.
     */
    private function resolveRawPackagePath($raw_path): ?string
    {
        $raw_path = sanitize_text_field((string) $raw_path);
        if ($raw_path === '' || !file_exists($raw_path)) {
            return null;
        }

        $real_path = realpath($raw_path);
        if (!$real_path) {
            return null;
        }

        foreach ([WP_CONTENT_DIR . '/deployguard-packages', WP_CONTENT_DIR . '/deployguard-imports'] as $dir) {
            $allowed_dir = realpath($dir);
            if ($allowed_dir && strncmp($real_path, $allowed_dir . DIRECTORY_SEPARATOR, strlen($allowed_dir) + 1) === 0) {
                return $real_path;
            }
        }

        return null;
    }

    private function verifyNonce(): void
    {
        AjaxGuard::verify();
    }
}
