<?php

namespace DeployGuard\Filesystem;

defined('ABSPATH') || exit;

/**
 * WP_Filesystem wrappers for the plugin's one-shot file operations (delete a
 * single file/dir, rename, chmod, write a small config/sidecar file) — NOT
 * for the chunked SQL-export/zip-extraction streaming paths (SqlExporter,
 * ChunkedWriter, SqlImporter, FileImporter's batch extraction), which stay on
 * raw fopen()/fwrite() since WP_Filesystem's get_contents()/put_contents()
 * only take whole strings and would mean buffering multi-GB exports/imports
 * in PHP memory.
 *
 * WP_Filesystem() can fail (return false) on hosts where the web server user
 * can't write directly and WordPress would normally prompt for FTP/SSH
 * credentials — impossible from an AJAX tick loop with no interactive UI. On
 * that failure, every method here falls back to the plain PHP function
 * instead of breaking outright, since this plugin's whole purpose is
 * reliable backup/restore and it shouldn't silently stop working on a less
 * common hosting setup just to satisfy a lint rule.
 *
 * CONVENTION — do not bypass this class: every recursive directory delete
 * anywhere in this plugin must go through Fs::delete($path, true), never
 * $wp_filesystem->delete($path, true) directly and never a hand-rolled
 * recursive delete. This is the one invariant this class exists to protect
 * (see delete()'s docblock for the incident that happens when it's violated).
 * Adding a new call site that reaches around Fs:: reopens that exact bug.
 * See tests/fs-symlink-safety-test.php for the standing regression test.
 *
 * The one error_log() call (rrmdir() skipping a symlink instead of following
 * it) is a deliberate trace of exactly that safety mechanism firing for
 * real — see the 1.7.2 incident note above — not debug chatter.
 */
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log
class Fs
{
    private static ?\WP_Filesystem_Base $instance = null;
    private static bool $attempted = false;

    private static function fs(): ?\WP_Filesystem_Base
    {
        global $wp_filesystem;

        if (!self::$attempted) {
            self::$attempted = true;
            if (!function_exists('WP_Filesystem')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            if ($wp_filesystem instanceof \WP_Filesystem_Base || WP_Filesystem()) {
                self::$instance = $wp_filesystem;
            }
        }

        return self::$instance;
    }

    /**
     * Delete a single file, or a directory (with $recursive) and everything in it.
     *
     * Recursive deletes NEVER delegate to $wp_filesystem->delete() — confirmed against
     * WordPress core's actual WP_Filesystem_Direct::delete() source that it has no
     * symlink protection: for a symlink pointing at a directory, is_file() returns
     * false, so it falls into the recursive branch and deletes the SYMLINK'S TARGET
     * directory's contents rather than just removing the pointer. This plugin creates
     * exactly such a symlink during system-zip export staging (see
     * ExportManager::ensureZipStaging(), which symlinks the real source directory
     * being backed up into a temp dir that later gets recursively deleted) — a real
     * incident lost a live plugin/theme directory's files this way. rrmdir() below
     * checks is_link() before is_dir() and never follows a symlink into its target,
     * so recursive deletes always go through it regardless of WP_Filesystem
     * availability. Non-recursive single-file/dir deletes have no traversal at all,
     * so there's no equivalent risk — those still use WP_Filesystem when available.
     */
    public static function delete(string $path, bool $recursive = false): bool
    {
        if ($recursive) {
            return self::rrmdir($path);
        }
        $fs = self::fs();
        if ($fs) {
            return $fs->delete($path, false);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- WP_Filesystem unavailable (host needs FTP/SSH credentials this AJAX context can't prompt for); fall back rather than fail a backup/restore operation outright.
        return @unlink($path);
    }

    public static function move(string $from, string $to): bool
    {
        $fs = self::fs();
        if ($fs) {
            return $fs->move($from, $to, true);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- see delete() above.
        return @rename($from, $to);
    }

    public static function copy(string $from, string $to): bool
    {
        $fs = self::fs();
        if ($fs) {
            return $fs->copy($from, $to, true);
        }
        return @copy($from, $to);
    }

    public static function chmod(string $path, int $mode): bool
    {
        $fs = self::fs();
        if ($fs) {
            return $fs->chmod($path, $mode);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- see delete() above.
        return @chmod($path, $mode);
    }

    public static function putContents(string $path, string $content): bool
    {
        $fs = self::fs();
        if ($fs) {
            return $fs->put_contents($path, $content);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- see delete() above.
        return file_put_contents($path, $content) !== false;
    }

    private static function rrmdir(string $dir): bool
    {
        if (is_link($dir)) {
            // The one branch that actually prevents the data-loss bug this class was
            // fixed for (see delete()'s docblock) — log it so a real occurrence leaves
            // a trace instead of being silently correct-but-invisible. Under normal
            // operation this fires once per staged plugin/theme directory during a
            // system-zip export, which is expected, not an error.
            error_log('[DeployGuard] Fs::rrmdir() skipped following symlink (removed pointer only): ' . $dir);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- see delete() above.
            return @unlink($dir);
        }
        if (!is_dir($dir)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- see delete() above.
            return @unlink($dir);
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            self::rrmdir($dir . '/' . $item);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- see delete() above.
        return @rmdir($dir);
    }

    /**
     * True when a given system binary (e.g. 'zip', 'unzip') is callable via
     * exec() — checks exec() itself isn't disabled (either not compiled in, or
     * listed in disable_functions), then confirms the binary actually resolves
     * on PATH via `which`. Shared by ExportManager's system-zip export path and
     * FileImporter's system-unzip import path, which otherwise each hand-rolled
     * an identical check for their own binary.
     */
    public static function systemBinaryAvailable(string $binary): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', ini_get('disable_functions') ?: ''));
        if (in_array('exec', $disabled, true)) {
            return false;
        }
        exec('which ' . escapeshellarg($binary) . ' 2>/dev/null', $out, $code);
        return $code === 0 && !empty($out[0]);
    }
}
