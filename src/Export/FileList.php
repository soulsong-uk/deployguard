<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Newline-delimited file-path list, replacing the single-JSON-array format
 * FileExporter::scan()/addBatch() previously used for both writing and
 * reading a job's file list. That format required materializing the entire
 * list in memory on every single read (json_decode(file_get_contents(...)))
 * — for a large site's file count, re-parsed on every batch tick, this was
 * an existing, undiagnosed memory ceiling. append()/slice() here are both
 * streaming (fopen()/fgets()), so neither ever holds the whole list at once.
 *
 * Deliberately not JSON, and deliberately append-friendly: Chunked Build's
 * resumable listing walk (FileExporter::scanChunk()) writes to this
 * incrementally across many ticks, which a single JSON array can't do
 * without re-reading and re-writing the whole file every time.
 *
 * Every method here is genuinely chunked/streaming I/O (see the class docblock
 * above) — WP_Filesystem's whole-string-only get_contents()/put_contents()
 * would force buffering a large site's entire file list in memory on every
 * single call, exactly the memory ceiling this class exists to avoid.
 * Suppressed file-wide since this reasoning applies uniformly to every
 * fopen()/fwrite()/fclose() call in the class — same pattern and precedent
 * (Duplicator's phpDump()) already documented on SqlExporter/ChunkedWriter.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
class FileList
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return file_exists($this->path);
    }

    /** Truncates any existing list — used when a job (re)starts a fresh listing. */
    public function reset(): void
    {
        $handle = fopen($this->path, 'w');
        if ($handle) {
            fclose($handle);
        }
    }

    /** @param string[] $paths Absolute file paths — one per line, appended in order. */
    public function appendMany(array $paths): void
    {
        if (empty($paths)) {
            return;
        }
        $handle = fopen($this->path, 'a');
        if (!$handle) {
            return;
        }
        foreach ($paths as $path) {
            fwrite($handle, $path . "\n");
        }
        fclose($handle);
    }

    /** Streaming line count — never loads the whole file into memory. */
    public function count(): int
    {
        if (!file_exists($this->path)) {
            return 0;
        }
        $handle = fopen($this->path, 'r');
        if (!$handle) {
            return 0;
        }
        $count = 0;
        while (fgets($handle) !== false) {
            $count++;
        }
        fclose($handle);
        return $count;
    }

    /**
     * Up to $limit lines starting at 0-based line $offset. Streams via
     * fgets() — skips $offset lines without materializing them, then reads
     * $limit more. O(offset) per call, same as before (the old code's
     * json_decode() of the whole file was also O(n) time per call, just via
     * a different mechanism) — the win here is bounded memory, not less
     * total work; see the class docblock.
     *
     * @return string[]
     */
    public function slice(int $offset, int $limit): array
    {
        if (!file_exists($this->path) || $limit <= 0) {
            return [];
        }
        $handle = fopen($this->path, 'r');
        if (!$handle) {
            return [];
        }
        $skipped = 0;
        while ($skipped < $offset && fgets($handle) !== false) {
            $skipped++;
        }
        $out = [];
        while (count($out) < $limit) {
            $line = fgets($handle);
            if ($line === false) {
                break;
            }
            $line = rtrim($line, "\r\n");
            if ($line !== '') {
                $out[] = $line;
            }
        }
        fclose($handle);
        return $out;
    }
}
