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

    // scanChunk()'s per-tick budget — matches this codebase's existing
    // $maxSeconds=5.0 convention (SqlExporter::exportTableChunk(),
    // FileImporter's own batch budget) rather than a file-count budget, since
    // a chunked walk owns its own control flow and can check the clock
    // between entries; see ExportManager's zip-exec batching for the
    // different reasoning that applies once work is handed to a single
    // uninterruptible exec() call instead.
    const LIST_MAX_SECONDS          = 5.0;
    const LIST_MAX_ENTRIES_PER_TICK = 20000;
    // Caps the persisted DFS stack (unvisited sibling directories along the
    // current root-to-leaf path) — not the file count, which is unbounded by
    // design. A real WordPress install's stack peaks in the low hundreds;
    // this is a safety valve against a pathologically wide tree, not a limit
    // expected to bind in practice. Hit only when something has gone
    // structurally wrong (e.g. a runaway symlink loop elsewhere managed to
    // slip past the is_link() check), so it fails the job loudly rather than
    // silently truncating — see scanChunk()'s 'error' return.
    const LIST_MAX_FRONTIER = 100000;

    const DEFAULT_EXCLUDES = [
        '*.git*',
        '*/.git/*',
        '*/node_modules/*',
        '*/__pycache__/*',
        // vendor/ is intentionally NOT excluded — PHP Composer vendor dirs are runtime
        // dependencies (e.g. Polylang ships its own vendor/) and must be in the backup.
        '*.DS_Store',
        // '*/wp-content/cache/*' deliberately NOT here — for the wp-content-
        // rooted archiving pass, relative paths never contain the literal
        // substring "wp-content/" (already stripped by relativization to
        // that walk's own base), so this pattern could never match there;
        // for the ABSPATH-rooted core pass, wp-content is excluded at the
        // top level before any pattern is even checked. It was dead in both
        // passes. The actual, correctly-anchored default lives instead in
        // ExportManager::resolveScanFileExporter()'s 'files/wp-content/'
        // branch ('/cache/*') and the size-estimate call in scan()
        // ('/wp-content/cache/*') — the two places that actually know which
        // base each walk is rooted at.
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
    private array $exact_excludes;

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
     * @param string[] $exact_excludes           Exact relative paths (e.g. 'uploads/2024/03/
     *                                           photo-150x150.jpg'), checked via O(1) hash
     *                                           lookup rather than glob matching — used for
     *                                           "Include Image Sizes" unchecked, where a media
     *                                           library can produce tens of thousands of
     *                                           individual excluded files; matching each one
     *                                           against $extra_excludes' glob-pattern loop would
     *                                           make the scan itself scale with exclude count,
     *                                           which this avoids entirely.
     */
    public function __construct(
        array $extra_excludes = [],
        array $top_level_excludes = [],
        bool $exclude_top_level_files = false,
        array $exact_excludes = []
    ) {
        $this->excludes                = array_merge(self::DEFAULT_EXCLUDES, $extra_excludes);
        $this->top_level_excludes      = $top_level_excludes;
        $this->exclude_top_level_files = $exclude_top_level_files;
        // Flipped to a value-less lookup map once here, not per-entry in
        // classifyEntry() — the whole point is an O(1) isset() check.
        $this->exact_excludes          = array_flip($exact_excludes);
    }

    /**
     * Scan a directory recursively and save the file list to a JSON temp file.
     * Returns the number of files found, or null if the list could not be
     * written — previously returned count($files) unconditionally even when
     * file_put_contents() failed outright (disk full, permissions, a vanished
     * tmp dir), so a write failure silently produced an EMPTY/missing list
     * file paired with a non-zero "files found" count. Every downstream
     * consumer (addBatch(), the chunked scan's own file_exists() checks)
     * treats a missing/empty list file as "nothing left to do", so the whole
     * tick chain reported a normal "Package complete!" with zero files
     * actually in the package. Checked against strlen($json), not just
     * truthy — file_put_contents() returns the byte count written, and a
     * partial write (some bytes land, then the disk fills) returns a smaller
     * int than the full JSON string's length, which a bare falsy/truthy check
     * would miss entirely.
     */
    public function scan(string $abs_dir, string $list_file): ?int
    {
        $files = [];
        $this->walkDir($abs_dir, $abs_dir, function (string $abs_path) use (&$files) {
            $files[] = $abs_path;
        });

        $json    = json_encode($files);
        $written = file_put_contents($list_file, $json);

        if ($written === false || $written !== strlen($json)) {
            return null;
        }

        return count($files);
    }

    /**
     * Add one batch of files (from the saved list) to the archive.
     *
     * @param string         $list_file    Path to the list file created by scan() (JSON array,
     *                                     '.json') or scanChunk() (newline-delimited FileList,
     *                                     '.txt' — see the extension check below).
     * @param string         $base_dir     Absolute base directory (stripped from paths to get relative paths).
     * @param string         $archive_prefix  Prefix inside the ZIP, e.g. 'files/wp-content/'.
     * @param int            $offset       File index to start from.
     * @param PackageArchive $archive      Open archive.
     * @param int|null       $known_total  The list's total entry count, if the caller already
     *                                     knows it (e.g. from the scan phase that built this
     *                                     list) — skips re-deriving it here. Both FileList::
     *                                     count() (a full streaming re-read of the whole file)
     *                                     and the .json branch's json_decode() of the whole
     *                                     file are O(n) per call; called once per batch tick
     *                                     with $offset growing every time makes the WHOLE
     *                                     scan-to-zip phase O(n^2) — for a large uploads
     *                                     folder (media sorts last in a Full Backup's
     *                                     wp-content walk, so it's the deepest/slowest part
     *                                     of the run) this was a real, confirmed cause of
     *                                     per-tick time growing until a tick exceeded a
     *                                     reverse-proxy's timeout, which surfaced as media
     *                                     appearing to be silently skipped. Pass it whenever
     *                                     it's available; only recomputed here as a fallback
     *                                     for callers that don't have it.
     * @return array ['added' => int, 'new_offset' => int, 'done' => bool, 'total' => int, 'last_rel' => string]
     */
    public function addBatch(string $list_file, string $base_dir, string $archive_prefix, int $offset, PackageArchive $archive, ?int $known_total = null): array
    {
        if (!file_exists($list_file)) {
            return ['added' => 0, 'new_offset' => 0, 'done' => true, 'total' => 0, 'last_rel' => ''];
        }

        // Chunked Build's scanChunk() writes FileList's streaming newline-delimited
        // format (see FileList's own docblock for why — re-encoding a growing JSON
        // array on every incremental write would be O(n^2) over a chunked scan) —
        // distinguished purely by its distinct .txt extension (scanChunk()'s callers
        // never write a .json file), never by sniffing content.
        if (substr($list_file, -4) === '.txt') {
            $list  = new FileList($list_file);
            $total = $known_total ?? $list->count();
            $batch = $list->slice($offset, self::FILES_PER_BATCH);
        } else {
            $files = json_decode(file_get_contents($list_file), true) ?: [];
            $total = $known_total ?? count($files);
            $batch = array_slice($files, $offset, self::FILES_PER_BATCH);
        }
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
            $classified = $this->classifyEntry($dir, $base, $entry);
            if ($classified['type'] === 'dir') {
                $this->walkDir($classified['abs'], $base, $on_file);
            } elseif ($classified['type'] === 'file') {
                $on_file($classified['abs']);
            }
        }
    }

    /**
     * Classifies one scandir() entry (an $entry inside $dir, itself somewhere
     * under $base) as 'skip', 'dir', or 'file' — the single per-entry
     * eligibility decision extracted out of walkDir() so it can also drive
     * scanChunk()'s resumable walk without a second, independently-maintained
     * copy of this logic that could silently drift out of sync on what counts
     * as excluded. Behaviour-identical extraction — same checks, same order,
     * same comments, just returning a classification instead of recursing/
     * calling $on_file directly.
     *
     * @return array{type: string, abs: string}
     */
    private function classifyEntry(string $dir, string $base, string $entry): array
    {
        $abs = $dir . DIRECTORY_SEPARATOR . $entry;

        if ($entry === '.' || $entry === '..') {
            return ['type' => 'skip', 'abs' => $abs];
        }

        // Exact, depth-0-only exclusion — checked by name, not by glob pattern,
        // so it can never accidentally also match a same-named folder nested
        // deeper in the tree (e.g. a sibling WordPress install's own
        // wp-content/wp-admin/wp-includes subfolders).
        if ($dir === $base && in_array($entry, $this->top_level_excludes, true)) {
            return ['type' => 'skip', 'abs' => $abs];
        }

        $is_dir_entry = is_dir($abs);

        // Blanket exclusion of every top-level loose file — see the
        // $exclude_top_level_files docblock on the constructor. Folders are
        // unaffected (that's what $top_level_excludes is for instead), since
        // a non-WordPress folder sitting at the root (e.g. a sibling
        // subdomain install) is exactly the content this feature exists to
        // keep includable.
        if ($dir === $base && !$is_dir_entry && $this->exclude_top_level_files) {
            return ['type' => 'skip', 'abs' => $abs];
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

        // O(1) exact-path check, before the (comparatively expensive at scale)
        // glob-pattern loop below — see the constructor's $exact_excludes docblock.
        if (!$is_dir_entry && isset($this->exact_excludes[$rel])) {
            return ['type' => 'skip', 'abs' => $abs];
        }

        $check_path = '/' . $rel . ($is_dir_entry ? '/' : '');
        $excluded   = Excludes::shouldExcludeFile($check_path, $this->excludes);
        if (!empty($excluded['exclude'])) {
            return ['type' => 'skip', 'abs' => $abs];
        }

        if (is_link($abs)) {
            return ['type' => 'skip', 'abs' => $abs]; // skip symlinks for safety
        }

        if ($is_dir_entry) {
            return ['type' => 'dir', 'abs' => $abs];
        }
        if (is_file($abs)) {
            return ['type' => 'file', 'abs' => $abs];
        }
        return ['type' => 'skip', 'abs' => $abs];
    }

    /**
     * Resumable, budget-bounded variant of the walk behind scan() — lists one
     * directory's eligible files across as many ticks as needed instead of
     * one unchunked recursive walkDir() call, the same class of fix Chunked
     * Scan already applies to the size-estimate step. Only a small DFS stack
     * (unvisited sibling directories along the current root-to-leaf path)
     * needs to survive between ticks — cheap even for a very large tree,
     * since it never holds more than one path per tree depth times whatever
     * siblings haven't been visited yet, not the whole tree. Found files are
     * appended straight to $list (streaming), never held in memory as a
     * growing PHP array.
     *
     * @param array{stack: string[], current_dir: ?string, current_index: int, current_name: ?string}|null $cursor
     *        Opaque state from a prior call for the SAME $abs_dir, or null to start fresh.
     * @return array{done: bool, cursor: ?array, added: int, error?: string}
     */
    public function scanChunk(
        string $abs_dir,
        FileList $list,
        ?array $cursor = null,
        float $maxSeconds = self::LIST_MAX_SECONDS,
        int $maxEntriesPerTick = self::LIST_MAX_ENTRIES_PER_TICK,
        int $maxFrontier = self::LIST_MAX_FRONTIER
    ): array {
        if ($cursor === null) {
            $cursor = ['stack' => [$abs_dir], 'current_dir' => null, 'current_index' => 0, 'current_name' => null];
        }
        // Cursors persisted by a version before 'current_name' existed (an
        // in-flight job resumed across a plugin update) — fall back to plain
        // positional resume rather than fatal on a missing key.
        if (!array_key_exists('current_name', $cursor)) {
            $cursor['current_name'] = null;
        }

        $base   = $abs_dir; // constant for the whole walk, mirrors walkDir()'s own $base param
        $start  = microtime(true);
        $ticked = 0;
        $found  = [];

        while (true) {
            if ($cursor['current_dir'] === null) {
                if (empty($cursor['stack'])) {
                    break; // nothing left anywhere — done
                }
                $cursor['current_dir']   = array_pop($cursor['stack']);
                $cursor['current_index'] = 0;
                $cursor['current_name']  = null;
            }

            if (!is_dir($cursor['current_dir']) || !is_readable($cursor['current_dir'])) {
                // Vanished or became unreadable between ticks — skip it, not fatal;
                // the same tolerance walkDir() already has for an unreadable dir.
                $cursor['current_dir']  = null;
                $cursor['current_name'] = null;
                continue;
            }

            $dir_entries = @scandir($cursor['current_dir']);
            if (!$dir_entries) {
                $cursor['current_dir']  = null;
                $cursor['current_name'] = null;
                continue;
            }

            if ($cursor['current_name'] !== null) {
                $i = $cursor['current_index'];
                // Fast path: the directory listing is unchanged since the last
                // tick, and the index still points just past the last entry we
                // actually consumed — O(1), the overwhelmingly common case.
                if (!($i > 0 && ($dir_entries[$i - 1] ?? null) === $cursor['current_name'])) {
                    // The listing changed under us (a file was created or
                    // deleted in this directory between ticks) — re-derive the
                    // resume point by NAME instead of trusting the old index.
                    // scandir()'s default sort order is deterministic and
                    // names are unique within a directory, so "the first entry
                    // that sorts strictly after the last one we consumed" is
                    // an exact resume point regardless of what was inserted or
                    // removed before it — no entry is silently skipped (an
                    // insertion) or revisited/duplicated (a deletion), unlike
                    // the plain positional index this replaces.
                    for ($i = 0; $i < count($dir_entries) && strcmp($dir_entries[$i], $cursor['current_name']) <= 0; $i++) {
                    }
                    $cursor['current_index'] = $i;
                }
            }

            while ($cursor['current_index'] < count($dir_entries)) {
                if ($ticked >= $maxEntriesPerTick || (microtime(true) - $start) >= $maxSeconds) {
                    // Budget spent this tick — persist and resume this exact
                    // directory at this exact index next call. Checked, not
                    // fire-and-forget — a write failure here (disk full,
                    // permissions) previously vanished silently: the cursor
                    // still advanced past these $found entries in memory,
                    // so a retried/resumed tick would never revisit them,
                    // permanently dropping them from the backup with no
                    // trace anywhere.
                    if (!empty($found) && !$list->appendMany($found)) {
                        return [
                            'done'  => true,
                            'cursor' => null,
                            'added'  => 0,
                            'error'  => 'Could not write to the file list (' . $list->path() . ') — the disk may be full or the temp directory unwritable.',
                        ];
                    }
                    return ['done' => false, 'cursor' => $cursor, 'added' => count($found)];
                }

                $entry = $dir_entries[$cursor['current_index']];
                $cursor['current_index']++;
                $cursor['current_name'] = $entry;
                $ticked++;

                $classified = $this->classifyEntry($cursor['current_dir'], $base, $entry);
                if ($classified['type'] === 'dir') {
                    if (count($cursor['stack']) >= $maxFrontier) {
                        $write_ok = empty($found) || $list->appendMany($found);
                        return [
                            'done'   => true,
                            'cursor' => null,
                            'added'  => $write_ok ? count($found) : 0,
                            'error'  => $write_ok
                                ? ('This site\'s folder structure is unusually wide (over '
                                    . $maxFrontier . ' pending directories) — the chunked scan could not '
                                    . 'safely continue tracking where it left off.')
                                : ('Could not write to the file list (' . $list->path() . ') — the disk may be full or the temp directory unwritable.'),
                        ];
                    }
                    $cursor['stack'][] = $classified['abs'];
                } elseif ($classified['type'] === 'file') {
                    $found[] = $classified['abs'];
                }
            }

            // Finished every entry in this directory — move on to the next one
            // (popped from the stack, or done if nothing's left).
            $cursor['current_dir']   = null;
            $cursor['current_index'] = 0;
            $cursor['current_name']  = null;
        }

        if (!empty($found) && !$list->appendMany($found)) {
            return [
                'done'   => true,
                'cursor' => null,
                'added'  => 0,
                'error'  => 'Could not write to the file list (' . $list->path() . ') — the disk may be full or the temp directory unwritable.',
            ];
        }
        return ['done' => true, 'cursor' => null, 'added' => count($found)];
    }
}
