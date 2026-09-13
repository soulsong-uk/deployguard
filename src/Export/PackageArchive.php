<?php

namespace DeployGuard\Export;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Manages the output ZIP archive for an export job.
 * File batching pattern from WPMDB FullSiteExport (deliciousbrains/wp-migrate-db).
 */
class PackageArchive
{
    private string $zip_path;
    private ?\ZipArchive $zip = null;
    private string $last_error = '';

    public function __construct(string $zip_path)
    {
        $this->zip_path = $zip_path;
    }

    public function open(): bool
    {
        $this->last_error = '';
        $this->zip = new \ZipArchive();
        // Use CREATE for new archives, 0 (modify) for existing ones.
        // OVERWRITE would truncate an existing archive — wrong for multi-tick builds.
        $flag = file_exists($this->zip_path) ? 0 : \ZipArchive::CREATE;
        $code = $this->zip->open($this->zip_path, $flag);
        if ($code !== true) {
            $this->last_error = 'ZipArchive::open() returned code ' . $code;
            // Must be nulled, not left as a half-open handle: addFile() returns
            // false harmlessly on an uninitialized ZipArchive, but close() throws
            // ValueError('Invalid or uninitialized Zip object') — which is how an
            // open() failure previously surfaced, as a generic "export failed
            // unexpectedly" (or, from init(), an uncaught fatal breaking the
            // wizard's JSON response) instead of a real diagnosable error.
            $this->zip = null;
            return false;
        }
        return true;
    }

    /**
     * Add a file from disk to the archive.
     *
     * @param string $abs_path      Absolute path to the source file.
     * @param string $archive_path  Path inside the ZIP (e.g. 'sql/posts.sql').
     * @param bool   $encrypted     Placeholder for the not-yet-implemented zip
     *                              password protection feature — currently a
     *                              no-op. Callers that add installer bootstrap
     *                              files (which must stay readable without a
     *                              password so they can be extracted and run
     *                              before anything else can be decrypted) should
     *                              already pass false here so that work doesn't
     *                              have to re-audit which entries are safe to
     *                              encrypt once real encryption is added.
     */
    public function addFile(string $abs_path, string $archive_path, bool $encrypted = true): bool
    {
        if (!$this->zip) {
            return false;
        }
        return $this->zip->addFile($abs_path, $archive_path);
    }

    /**
     * Add a string directly into the archive without a temp file.
     *
     * @param bool $encrypted See addFile()'s $encrypted docblock — same no-op placeholder.
     */
    public function addFromString(string $archive_path, string $content, bool $encrypted = true): bool
    {
        if (!$this->zip) {
            return false;
        }
        return $this->zip->addFromString($archive_path, $content);
    }

    /**
     * Add a batch of files relative to a base directory.
     *
     * @param array  $files     [ 'absolute_path' => 'relative/path' ]
     * @param string $prefix    Archive prefix, e.g. 'files/uploads/'
     */
    public function addBatch(array $files, string $prefix = ''): int
    {
        if (!$this->zip) {
            return 0;
        }
        $added = 0;
        foreach ($files as $abs => $rel) {
            if ($this->zip->addFile($abs, $prefix . $rel)) {
                $added++;
            }
        }
        return $added;
    }

    public function close(): bool
    {
        if (!$this->zip) {
            $this->last_error = 'Archive is not open.';
            return false;
        }
        // close() — NOT addFile() — is where libzip actually reads every queued
        // source file and rewrites the archive, so disk-full, permission, and
        // vanished-source failures all surface HERE. Verified against real libzip
        // (PHP 8.2): a failed close() discards the ENTIRE tick's queued additions
        // and leaves the archive byte-identical to its pre-tick state — while
        // still structurally valid, so verify()'s validity check alone can never
        // detect it. Never discard this return value at a call site.
        $result = $this->zip->close();
        if (!$result) {
            // Read before the handle is dropped.
            $this->last_error = (string) $this->zip->getStatusString();
        }
        $this->zip = null;
        return $result;
    }

    /**
     * libzip's own reason for the most recent failed open()/close(), for use in
     * a user-facing error message. Empty string when nothing has failed.
     */
    public function lastError(): string
    {
        return $this->last_error;
    }

    public function path(): string
    {
        return $this->zip_path;
    }

    public function size(): int
    {
        return file_exists($this->zip_path) ? filesize($this->zip_path) : 0;
    }

    /**
     * Opens the archive read-only and reports whether it's structurally valid,
     * plus its entry count — added for Chunked Build, whose batched `zip -g`
     * writer is a genuinely different code path than the rest of a build's
     * libzip-based writes appending to it, and equally useful as a cheap sanity
     * check on the existing single-exec path, which had no verification at
     * all before this. A ZipArchive::open() failure (anything but true) means
     * the central directory itself is unreadable — treat that as a hard
     * failure, never as something to silently ship as a "successful" backup.
     * Entry-count comparison against an expected total is left to the caller
     * as a WARNING, not asserted here — files legitimately vanish mid-backup
     * on a live site, so an exact-match assertion here would fire constantly
     * on real sites for no real problem.
     *
     * @return array{valid: bool, file_count: int, error: string}
     */
    public function verify(): array
    {
        $zip    = new \ZipArchive();
        $opened = $zip->open($this->zip_path, \ZipArchive::CHECKCONS);
        if ($opened !== true) {
            return ['valid' => false, 'file_count' => 0, 'error' => 'ZipArchive::open() returned code ' . $opened];
        }
        $count = $zip->numFiles;
        $zip->close();
        return ['valid' => true, 'file_count' => $count, 'error' => ''];
    }

    /**
     * Move the archive from temp location to final destination.
     * Falls back to copy + unlink when rename() fails across filesystem boundaries
     * (e.g. temp dir on a RAM disk or separate partition from wp-content/uploads).
     */
    public function moveTo(string $dest_path): bool
    {
        if (!file_exists($this->zip_path)) {
            return false;
        }
        if (file_exists($dest_path)) {
            Fs::delete($dest_path);
        }

        // move() is atomic and fast when source and destination share a filesystem.
        // It returns false when they don't (e.g. a "cross-device link" case).
        $moved = Fs::move($this->zip_path, $dest_path);

        if (!$moved) {
            // Cross-device fallback: copy then remove the source.
            $moved = Fs::copy($this->zip_path, $dest_path);
            Fs::delete($this->zip_path);
        }

        if ($moved) {
            $this->zip_path = $dest_path;
        }

        return $moved;
    }
}
