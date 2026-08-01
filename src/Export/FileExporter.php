<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

use DeployGuard\Filesystem\Excludes;

/**
 * Scans directories and adds files to a PackageArchive in batches.
 *
 * Scan results are persisted in a temp JSON file (not wp_options) to avoid
 * bloating the database with potentially thousands of file paths.
 */
class FileExporter
{
    const FILES_PER_BATCH = 200;

    const DEFAULT_EXCLUDES = [
        '*.git*',
        '*/.git/*',
        '*/node_modules/*',
        '*/__pycache__/*',
        // vendor/ is intentionally NOT excluded — PHP Composer vendor dirs are runtime
        // dependencies (e.g. Polylang ships its own vendor/) and must be in the backup.
        '*.DS_Store',
        '*/wp-content/cache/*',
        '*/wp-cache/*',
        '*/object-cache/*',
        '*.log',
        '*.tmp',
        '*.lock',
        // Only exclude this plugin's own packages — NOT all zip/tar.gz files.
        // User-uploaded archives in /uploads are legitimate content.
        '*/deployguard-packages/*',
        '*/deployguard-imports/*',
        '*/deployguard-tmp/*',
        '*.deployguard.zip',
        '*.dg.zip',
        '*.tmp.zip',
        // Same three, under this plugin's pre-rename name (wp-selective-deploy,
        // "wpsd") — sites that used the plugin before the DeployGuard rename can
        // have these left over on disk; current code never creates them, but
        // nothing else excludes them either, so without this a Full Backup would
        // otherwise happily sweep up old orphaned export/import staging junk.
        '*/wpsd-packages/*',
        '*/wpsd-imports/*',
        '*/wpsd-tmp/*',
        '*.wpsd.zip',
    ];

    private array $excludes;
    private array $top_level_excludes;
    private bool  $exclude_top_level_files;

    /**
     * @param string[] $extra_excludes           Glob patterns (e.g. '*\/folder/*'), matched
     *                                           against the relative path anywhere in the tree.
     * @param string[] $top_level_excludes       Exact directory names, skipped only when they
     *                                           are a direct child of the scan's own base dir —
     *                                           NOT glob-matched, so a same-named folder nested
     *                                           deeper (e.g. a sibling WordPress install's own
     *                                           wp-content/wp-admin/wp-includes) is never
     *                                           accidentally caught by a dedup meant only for
     *                                           the site's own top-level folder of that name.
     * @param bool     $exclude_top_level_files  When true, skips every FILE (not folder) that
     *                                           is a direct child of the scan's own base dir —
     *                                           used to keep loose WordPress-root files
     *                                           (index.php, wp-login.php, wp-config.php, etc.)
     *                                           out of a non-core-inclusive scan without having
     *                                           to hand-maintain a name list for them the way
     *                                           $top_level_excludes does for folders.
     */
    public function __construct(array $extra_excludes = [], array $top_level_excludes = [], bool $exclude_top_level_files = false)
    {
        $this->excludes                = array_merge(self::DEFAULT_EXCLUDES, $extra_excludes);
        $this->top_level_excludes      = $top_level_excludes;
        $this->exclude_top_level_files = $exclude_top_level_files;
    }

    /**
     * Scan a directory recursively and save the file list to a JSON temp file.
     * Returns the number of files found.
     */
    public function scan(string $abs_dir, string $list_file): int
    {
        $files = [];
        $this->walkDir($abs_dir, $abs_dir, function (string $abs_path) use (&$files) {
            $files[] = $abs_path;
        });

        file_put_contents($list_file, json_encode($files));

        return count($files);
    }

    /**
     * Add one batch of files (from the saved list) to the archive.
     *
     * @param string         $list_file    Path to the JSON file created by scan().
     * @param string         $base_dir     Absolute base directory (stripped from paths to get relative paths).
     * @param string         $archive_prefix  Prefix inside the ZIP, e.g. 'files/wp-content/'.
     * @param int            $offset       File index to start from.
     * @param PackageArchive $archive      Open archive.
     * @return array ['added' => int, 'new_offset' => int, 'done' => bool, 'total' => int, 'last_rel' => string]
     */
    public function addBatch(string $list_file, string $base_dir, string $archive_prefix, int $offset, PackageArchive $archive): array
    {
        if (!file_exists($list_file)) {
            return ['added' => 0, 'new_offset' => 0, 'done' => true, 'total' => 0, 'last_rel' => ''];
        }

        $files = json_decode(file_get_contents($list_file), true) ?: [];
        $total = count($files);
        $batch = array_slice($files, $offset, self::FILES_PER_BATCH);
        $added = 0;
        $last_rel = '';

        $base_dir = rtrim($base_dir, '/\\') . DIRECTORY_SEPARATOR;

        foreach ($batch as $abs_path) {
            // Build relative path with forward slashes for ZIP portability
            $rel = str_replace('\\', '/', ltrim(str_replace($base_dir, '', $abs_path), '/\\'));
            if ($archive->addFile($abs_path, $archive_prefix . $rel)) {
                $added++;
                $last_rel = $rel;
            }
        }

        $new_offset = $offset + count($batch);
        $done       = $new_offset >= $total;

        return [
            'added'      => $added,
            'new_offset' => $new_offset,
            'done'       => $done,
            'total'      => $total,
            // Relative path of the last file archived in this batch — lets callers
            // covering a large undifferentiated directory (e.g. Full Backup's whole
            // wp-content/ scan) report which subfolder is currently being processed,
            // instead of a message that never changes across thousands of files.
            'last_rel'   => $last_rel,
        ];
    }

    /**
     * Estimate total size (bytes) of a directory for the scan preview.
     *
     * Reuses walkDir() — the same exclusion-aware traversal scan() uses — rather
     * than a separate unfiltered directory walk. A prior, independent
     * RecursiveIteratorIterator-based implementation here ignored $this->excludes
     * entirely, so the previewed size never reflected exclude_folders/exclude_extensions
     * at all (a checked-or-unchecked folder made no difference to the number shown),
     * and included things like deployguard-tmp that are always excluded from the
     * real archive regardless of any job setting.
     */
    public function estimateSize(string $abs_dir): int
    {
        $total = 0;
        $this->walkDir($abs_dir, $abs_dir, function (string $abs_path) use (&$total) {
            $total += @filesize($abs_path) ?: 0;
        });
        return $total;
    }

    // -------------------------------------------------------------------------

    private function scanDir(string $dir, string $base, array &$files): void
    {
        $this->walkDir($dir, $base, function (string $abs_path) use (&$files) {
            $files[] = $abs_path;
        });
    }

    /**
     * Shared exclusion-aware recursive walk — the single source of truth for
     * which files/folders under $base are eligible, used by both scan() (via
     * scanDir()) and estimateSize() so they can never diverge on what counts as
     * excluded. $on_file is called once per eligible file with its absolute path.
     */
    private function walkDir(string $dir, string $base, callable $on_file): void
    {
        if (!is_dir($dir) || !is_readable($dir)) {
            return;
        }

        $entries = @scandir($dir);
        if (!$entries) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            // Exact, depth-0-only exclusion — checked by name, not by glob pattern,
            // so it can never accidentally also match a same-named folder nested
            // deeper in the tree (e.g. a sibling WordPress install's own
            // wp-content/wp-admin/wp-includes subfolders).
            if ($dir === $base && in_array($entry, $this->top_level_excludes, true)) {
                continue;
            }

            $abs          = $dir . DIRECTORY_SEPARATOR . $entry;
            $is_dir_entry = is_dir($abs);

            // Blanket exclusion of every top-level loose file — see the
            // $exclude_top_level_files docblock on the constructor. Folders are
            // unaffected (that's what $top_level_excludes is for instead), since
            // a non-WordPress folder sitting at the root (e.g. a sibling
            // subdomain install) is exactly the content this feature exists to
            // keep includable.
            if ($dir === $base && !$is_dir_entry && $this->exclude_top_level_files) {
                continue;
            }

            // Check exclusions against the path relative to base. Prepend '/' so
            // patterns like '*/uploads/*' match top-level dirs — without it, regex
            // .*\/uploads\/.* needs a '/' before the name, which a bare relative
            // path like 'uploads/image.jpg' doesn't have. For a directory, also
            // append a trailing '/' so a pattern excluding the folder itself
            // matches the bare directory path, not just files found inside it —
            // this stops the walk from recursing into (and, for estimateSize(),
            // stat-ing every file inside) an excluded folder at all, which matters
            // for something the size of a whole sibling WordPress install.
            $rel        = str_replace('\\', '/', ltrim(str_replace($base, '', $abs), '/\\'));
            $check_path = '/' . $rel . ($is_dir_entry ? '/' : '');
            $excluded   = Excludes::shouldExcludeFile($check_path, $this->excludes);
            if (!empty($excluded['exclude'])) {
                continue;
            }

            if (is_link($abs)) {
                continue; // skip symlinks for safety
            }

            if ($is_dir_entry) {
                $this->walkDir($abs, $base, $on_file);
            } elseif (is_file($abs)) {
                $on_file($abs);
            }
        }
    }
}
