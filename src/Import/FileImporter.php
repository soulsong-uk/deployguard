<?php

namespace DeployGuard\Import;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Extracts the files/ directory from a .deployguard.zip package to the filesystem.
 *
 * Uses a two-phase approach: enumerate → extract in batches.
 * The file list is saved to a temp JSON file (not state) to avoid bloating wp_options.
 *
 * Streams ZIP entries directly to disk via fopen()/fclose() (extractBatch()) rather
 * than WP_Filesystem's put_contents(), which only takes a whole string — buffering
 * every extracted file (potentially large media/plugin/theme files) into PHP memory
 * first isn't an acceptable tradeoff here. One-shot, non-streaming operations
 * elsewhere in this class already use the Filesystem\Fs wrapper (see copyDir()/
 * extractAllViaExec() above).
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
class FileImporter
{
    /**
     * Enumerate all file entries in the ZIP under $zip_prefix and save to a JSON list file.
     * Returns total number of files found.
     */
    /**
     * @param string[] $exclude_rel_prefixes Entries whose path (relative to
     *        $zip_prefix) starts with any of these are left out of the list
     *        entirely — used by ImportManager's live in-admin Full Restore to
     *        skip DeployGuard's own plugin folder (see PluginDirs::selfSlug()),
     *        since overwriting the currently-running plugin's own files
     *        mid-request risks corrupting it. Empty by default — every other
     *        caller (plugin/theme/media restore) is unaffected.
     */
    public function listFiles(string $zip_path, string $zip_prefix, string $list_file, array $exclude_rel_prefixes = []): int
    {
        if (!class_exists('ZipArchive')) {
            return 0;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return 0;
        }

        $entries = [];
        $prefix_len = strlen($zip_prefix);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }
            if (strncmp($name, $zip_prefix, $prefix_len) !== 0) {
                continue;
            }
            $rel = substr($name, $prefix_len);
            if (empty($rel) || substr($rel, -1) === '/') {
                continue; // skip directories
            }
            $excluded = false;
            foreach ($exclude_rel_prefixes as $excl) {
                if (strncmp($rel, $excl, strlen($excl)) === 0) {
                    $excluded = true;
                    break;
                }
            }
            if ($excluded) {
                continue;
            }
            $entries[] = [$i, $rel];
        }

        $zip->close();
        file_put_contents($list_file, json_encode($entries));

        return count($entries);
    }

    /**
     * Lists the normalised relative paths of every file entry under $zip_prefix,
     * without writing anything — used to work out which files a restore brought
     * in (see ImportManager::resolveRegenScopeIds()).
     *
     * @return array{paths: string[], capped: bool} capped=true means "unknown /
     *         too many" (ZipArchive unavailable, ZIP unreadable, or more than
     *         $max entries) — callers must not scope on a capped result.
     */
    public function listRelPaths(string $zip_path, string $zip_prefix, int $max): array
    {
        if (!class_exists('ZipArchive')) {
            return ['paths' => [], 'capped' => true];
        }

        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return ['paths' => [], 'capped' => true];
        }

        $paths      = [];
        $prefix_len = strlen($zip_prefix);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }
            if (strncmp($name, $zip_prefix, $prefix_len) !== 0) {
                continue;
            }
            $rel = substr($name, $prefix_len);
            if (empty($rel) || substr($rel, -1) === '/') {
                continue; // skip directories
            }
            $rel = ltrim(str_replace(["\0", '\\'], ['', '/'], $rel), '/');
            if ($rel === '' || in_array('..', explode('/', $rel), true)) {
                continue;
            }
            $paths[] = $rel;
            if (count($paths) > $max) {
                $zip->close();
                return ['paths' => [], 'capped' => true];
            }
        }

        $zip->close();
        return ['paths' => $paths, 'capped' => false];
    }

    /**
     * Extract one batch of files.
     *
     * @param string $zip_path    Absolute path to the .deployguard.zip package.
     * @param string $list_file   Path to the JSON file created by listFiles().
     * @param int    $offset      Entry index to start from.
     * @param string $dest_base   Absolute filesystem path to extract into (e.g. WP_CONTENT_DIR).
     * @return array ['extracted' => int, 'new_offset' => int, 'done' => bool, 'total' => int]
     */
    public function extractBatch(string $zip_path, string $list_file, int $offset, string $dest_base, float $maxSeconds = 5.0): array
    {
        if (!file_exists($list_file)) {
            return ['extracted' => 0, 'new_offset' => 0, 'done' => true, 'total' => 0];
        }

        $entries = json_decode(file_get_contents($list_file), true) ?: [];
        $total   = count($entries);

        if ($offset >= $total) {
            return ['extracted' => 0, 'new_offset' => $offset, 'done' => true, 'total' => $total];
        }

        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return ['extracted' => 0, 'new_offset' => $offset, 'done' => false, 'total' => $total, 'error' => 'Cannot open package ZIP.'];
        }

        $extracted = 0;
        // Files that couldn't be written (or were refused as unsafe paths) —
        // reported back so the restore says what's missing (audit M2), not
        // silently skipped while still reporting success.
        $failed       = 0;
        $failed_paths = [];
        $dest_base = rtrim($dest_base, '/\\');
        $start     = microtime(true);

        while ($offset < $total) {
            [$index, $rel] = $entries[$offset];
            $offset++;

            // Normalise separators and strip null bytes, then reject any path
            // containing a '..' segment. A str_replace('../', '') here is NOT safe:
            // it is a single non-recursive pass, so "....//" collapses back into
            // "../" and escapes $dest_base. Legitimate package entries never
            // contain a '..' segment.
            $rel = ltrim(str_replace(["\0", '\\'], ['', '/'], $rel), '/');
            if ($rel === '' || in_array('..', explode('/', $rel), true)) {
                self::noteFailure($failed, $failed_paths, (string) $rel);
                continue;
            }

            $dest = $dest_base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $dir  = dirname($dest);
            if (!is_dir($dir)) { wp_mkdir_p($dir); }

            // Use streaming to avoid loading large files (Divi, .mo files, etc.) into PHP memory.
            $name = $zip->getNameIndex($index);
            $stream = $name !== false ? $zip->getStream($name) : false;
            $fp     = $stream !== false ? @fopen($dest, 'wb') : false;
            if ($stream !== false && $fp) {
                $copied = stream_copy_to_stream($stream, $fp);
                $closed = fclose($fp);
                if ($copied === false || !$closed) {
                    self::noteFailure($failed, $failed_paths, $rel);
                } else {
                    $extracted++;
                }
            } else {
                self::noteFailure($failed, $failed_paths, $rel);
            }
            if ($stream !== false) {
                fclose($stream);
            }

            if ((microtime(true) - $start) >= $maxSeconds) { break; }
        }

        $zip->close();

        return [
            'extracted'    => $extracted,
            'failed'       => $failed,
            'failed_paths' => $failed_paths,
            'new_offset'   => $offset,
            'done'         => ($offset >= $total),
            'total'        => $total,
        ];
    }

    /** How many failed paths are kept as examples for the finished screen. */
    public const MAX_FAILED_PATHS = 5;

    private static function noteFailure(int &$failed, array &$failed_paths, string $rel): void
    {
        $failed++;
        if (count($failed_paths) < self::MAX_FAILED_PATHS) {
            $failed_paths[] = $rel;
        }
    }

    public function canUseSystemUnzip(): bool
    {
        return Fs::systemBinaryAvailable('unzip');
    }

    /**
     * Extract all ZIP entries under $zip_prefix to $dest_base via one exec call.
     * The prefix is stripped: plugins/woo/x.php → $dest_base/woo/x.php.
     * Returns ['success' => bool, 'count' => int, 'error' => string|null].
     */
    public function extractAllViaExec(string $zip_path, string $zip_prefix, string $dest_base, string $tmp_dir): array
    {
        $extract_dir = $tmp_dir . '/unzip_work';
        wp_mkdir_p($extract_dir);

        $prefix = rtrim($zip_prefix, '/');
        $cmd    = 'unzip -q -o ' . escapeshellarg($zip_path)
                . ' ' . escapeshellarg($prefix . '/*')
                . ' -d ' . escapeshellarg($extract_dir) . ' 2>&1';
        exec($cmd, $output, $exit_code);

        // exit code 1 = warnings only; still usable
        if ($exit_code !== 0 && $exit_code !== 1) {
            Fs::delete($extract_dir, true);
            return ['success' => false, 'count' => 0, 'error' => implode('; ', array_slice($output, 0, 3))];
        }

        $src = $extract_dir . '/' . $prefix;
        if (!is_dir($src)) {
            Fs::delete($extract_dir, true);
            return ['success' => false, 'count' => 0, 'error' => 'Extracted prefix not found: ' . $prefix];
        }

        $failed       = 0;
        $failed_paths = [];
        $count = $this->copyDir($src, rtrim($dest_base, '/\\'), '', $failed, $failed_paths);
        Fs::delete($extract_dir, true);

        return ['success' => true, 'count' => $count, 'failed' => $failed, 'failed_paths' => $failed_paths, 'error' => null];
    }

    /**
     * Moves (or copies) everything under $src into $dest. Anything that
     * can't be placed is counted in $failed (audit M2) rather than silently
     * left out. Symlinks unzip created are never followed or placed.
     */
    private function copyDir(string $src, string $dest, string $rel_base, int &$failed, array &$failed_paths): int
    {
        $count = 0;
        if (!is_dir($dest)) { wp_mkdir_p($dest); }

        foreach (scandir($src) ?: [] as $item) {
            if ($item === '.' || $item === '..') { continue; }
            $from = $src . '/' . $item;
            $to   = $dest . '/' . $item;
            $rel  = ltrim($rel_base . '/' . $item, '/');

            if (is_link($from)) {
                self::noteFailure($failed, $failed_paths, $rel);
            } elseif (is_dir($from)) {
                // Try atomic move first (same filesystem); fall back to recursive copy.
                if (!is_dir($to) && Fs::move($from, $to)) {
                    $count++;
                } else {
                    $count += $this->copyDir($from, $to, $rel, $failed, $failed_paths);
                }
            } else {
                if (Fs::move($from, $to) || @copy($from, $to)) {
                    $count++;
                } else {
                    self::noteFailure($failed, $failed_paths, $rel);
                }
            }
        }

        return $count;
    }
}
