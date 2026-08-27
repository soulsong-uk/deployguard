<?php

namespace DeployGuard\Admin\Ajax;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Backs the Packages screen: lists exported .deployguard.zip files (plus
 * their sidecar .meta JSON — mode/subjects/auto flag) from the private
 * deployguard-packages directory, and deletes selected ones. Assumes every
 * package file that should be listed has a matching .meta written alongside
 * it at export time; a missing .meta just degrades to blank mode/subjects
 * rather than hiding the package.
 *
 * Every action method calls $this->verifyNonce() as its first statement —
 * see ExportAjax's identical docblock note for why PHPCS's nonce/sanitization
 * sniffs are false positives here.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class PackageAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_list_packages',   [$this, 'list_packages']);
        add_action('wp_ajax_deployguard_delete_packages', [$this, 'delete_packages']);
    }

    public function list_packages(): void
    {
        $this->verifyNonce();

        $package_dir = $this->packageDir();
        $packages    = [];

        // Both extensions: .dg.zip is what new exports write now; .deployguard.zip
        // is the older naming still sitting on disk from before this change and
        // must keep showing up here too.
        $files = array_merge(glob($package_dir . '/*.dg.zip') ?: [], glob($package_dir . '/*.deployguard.zip') ?: []);
        foreach ($files as $file) {
            $meta_file = $file . '.meta';
            $meta      = file_exists($meta_file) ? (json_decode(file_get_contents($meta_file), true) ?: []) : [];
            $packages[] = [
                'filename' => basename($file),
                'size'     => filesize($file),
                'created'  => filemtime($file),
                'mode'     => $meta['mode']     ?? '',
                'subjects' => $meta['subjects'] ?? [],
                'auto'     => !empty($meta['auto']),
            ];
        }

        usort($packages, function (array $a, array $b): int {
            return $b['created'] - $a['created'];
        });

        wp_send_json_success(['packages' => $packages]);
    }

    public function delete_packages(): void
    {
        $this->verifyNonce();

        $filenames   = (array) ($_POST['filenames'] ?? []);
        $package_dir = $this->packageDir();

        if (!is_dir($package_dir)) {
            wp_send_json_error(['message' => 'Packages directory not found.']);
        }

        $deleted = [];
        $errors  = [];

        foreach ($filenames as $raw) {
            // basename() strips all directory components — sufficient traversal protection.
            // Do NOT use sanitize_file_name(): it rewrites multi-dot filenames based on
            // MIME-type lookups and can corrupt the name (e.g. .deployguard.zip → .deployguard_.zip).
            $filename = basename((string) $raw);

            if ($filename === '' || $filename[0] === '.') {
                continue;
            }

            $file_path = $package_dir . DIRECTORY_SEPARATOR . $filename;

            if (!file_exists($file_path)) {
                $errors[] = $filename . ': not found';
                continue;
            }

            if (Fs::delete($file_path)) {
                Fs::delete($file_path . '.meta');
                $deleted[] = $filename;
            } else {
                $errors[] = $filename . ': could not delete';
            }
        }

        wp_send_json_success(['deleted' => $deleted, 'errors' => $errors]);
    }

    private function packageDir(): string
    {
        return WP_CONTENT_DIR . '/deployguard-packages';
    }

    private function verifyNonce(): void
    {
        if (!check_ajax_referer('deployguard_ajax', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid security token.'], 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
        }
    }
}
