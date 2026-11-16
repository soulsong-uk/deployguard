<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Opens a .deployguard.zip and parses manifest.json for the Import Wizard's
 * analyse step — read-only, no state is created and no DB rows are touched.
 * detectConflicts() counts the package's posts that already exist here by slug as a
 * heads-up; it does not resolve individual slug/ID conflicts (that happens
 * later, per-row, in SqlImporter/ConflictResolver during the actual import).
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- detectConflicts() counts live rows per post_type directly (a single COUNT(*) per type is cheaper than a WP_Query per type just to read found_posts).
class PackageReader
{
    private string $zip_path;
    private ?\ZipArchive $zip = null;

    public function __construct(string $zip_path)
    {
        $this->zip_path = $zip_path;
    }

    /**
     * Open the ZIP and parse the manifest.
     * Returns ['ok' => true, 'manifest' => [...]] or ['error' => '...'].
     */
    public function read(): array
    {
        if (!file_exists($this->zip_path)) {
            return ['error' => 'Package file not found: ' . basename($this->zip_path)];
        }

        if (!class_exists('ZipArchive')) {
            return ['error' => 'PHP ZipArchive extension is required to read packages.'];
        }

        $zip = new \ZipArchive();
        if ($zip->open($this->zip_path) !== true) {
            return ['error' => 'Cannot open package file. File may be corrupt.'];
        }

        $manifest_json = $zip->getFromName('manifest.json');
        $zip->close();

        if (false === $manifest_json) {
            return ['error' => 'Package is missing manifest.json — not a valid DeployGuard package.'];
        }

        $manifest = json_decode($manifest_json, true);

        if (json_last_error() !== JSON_ERROR_NONE || !isset($manifest['format_version'])) {
            return ['error' => 'manifest.json is invalid or corrupt.'];
        }

        if ($manifest['format_version'] !== '1.0') {
            return ['error' => 'Unsupported package format version: ' . $manifest['format_version']];
        }

        // Detect URL mismatch
        $source_url      = $manifest['source']['site_url'] ?? '';
        $destination_url = get_site_url();
        $url_mismatch    = rtrim($source_url, '/') !== rtrim($destination_url, '/');

        // Build conflict table: existing slugs on live
        $conflicts = $this->detectConflicts($manifest);

        return [
            'ok'              => true,
            'manifest'        => $manifest,
            'source_url'      => $source_url,
            'destination_url' => $destination_url,
            'url_mismatch'    => $url_mismatch,
            'conflicts'       => $conflicts,
        ];
    }

    /**
     * Streams a zip entry straight to disk rather than reading it whole into a
     * PHP string first — this class's own docblock predates this method being
     * used for real SQL dumps rather than just the small manifest.json, and
     * getFromName() decompresses the ENTIRE entry into memory before returning
     * anything. ZipArchive::getStream() decompresses on read, in chunks, so
     * memory use stays bounded by EXTRACT_CHUNK_BYTES regardless of the entry's
     * real size — the same reasoning SqlImporter::importFile()'s own
     * line-by-line read and ChunkedWriter already apply on the export side.
     *
     * Returns false both when the entry genuinely doesn't exist in the package
     * (e.g. options.sql is only ever written when at least one settings group
     * was actually exported — see ExportManager::tickSqlOptions()) and when it
     * exists but extraction failed — callers that need to tell those two apart
     * (a missing-and-expected-to-be-missing file is not an error; a
     * present-but-failed-to-extract one is) must check entryExists() first.
     */
    private const EXTRACT_CHUNK_BYTES = 1048576; // 1 MB

    public function entryExists(string $archive_path): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->zip_path) !== true) {
            return false;
        }
        $exists = $zip->locateName($archive_path) !== false;
        $zip->close();
        return $exists;
    }

    public function extractSqlFile(string $archive_path, string $dest_path): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->zip_path) !== true) {
            return false;
        }

        $in = $zip->getStream($archive_path);
        if (!$in) {
            $zip->close();
            return false;
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- copies one .sql entry out of the package ZIP in EXTRACT_CHUNK_BYTES chunks; WP_Filesystem's put_contents() needs the whole file in memory, and these files can be hundreds of MB (same reasoning as SqlImporter/ChunkedWriter; precedent: Duplicator's chunked dump).
        $out = fopen($dest_path, 'wb');
        if (!$out) {
            fclose($in);
            $zip->close();
            return false;
        }

        $ok               = true;
        $consecutive_empty = 0;
        while (!feof($in)) {
            $chunk = fread($in, self::EXTRACT_CHUNK_BYTES);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            if ($chunk === '') {
                // fread() can return '' one call before feof() reports true on
                // some stream wrappers — loop again to let the feof() check
                // above end it cleanly, rather than treating a single empty
                // read as failure. Bounded, not unconditional: a genuinely
                // stuck stream (never reaches EOF) would otherwise spin here
                // forever instead of failing.
                if (++$consecutive_empty > 3) {
                    $ok = false;
                    break;
                }
                continue;
            }
            $consecutive_empty = 0;
            // fwrite() returns the number of BYTES written, not a bool — a
            // short write (disk full, quota) is not `false` and would
            // otherwise pass the old `!== false` check while silently
            // truncating the extracted file, which the caller would then
            // treat as a complete, valid extraction.
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                $ok = false;
                break;
            }
        }

        fclose($in);
        fclose($out);
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        $zip->close();

        if (!$ok) {
            // Never leave a truncated file for the caller to mistake for a
            // complete, valid extraction.
            wp_delete_file($dest_path);
        }

        return $ok;
    }

    private function detectConflicts(array $manifest): array
    {
        global $wpdb;
        $conflicts   = [];
        $post_ids    = $manifest['content']['post_ids'] ?? [];

        if (empty($post_ids)) {
            return $conflicts;
        }

        // How many of the package's posts already exist here with the same slug
        // (and type) — an indexed post_name lookup against the slugs the export
        // recorded in the manifest (ManifestBuilder::postSlugsByType()). Before
        // 2026-11-15 this counted EVERY live post of the type and called that
        // "potentially matching slugs" (13 pages reported for a 1-page package
        // with 1 real match). Packages without content.post_slugs (made before
        // then) get no message rather than a wrong one. Per-row resolution
        // still happens during the import (SqlImporter/ConflictResolver).
        $post_slugs = (array) ($manifest['content']['post_slugs'] ?? []);

        foreach ($post_slugs as $type => $slugs) {
            $slugs = array_values(array_unique(array_filter(array_map('strval', (array) $slugs))));
            if ($slugs === []) {
                continue;
            }
            $count = 0;
            foreach (array_chunk($slugs, 500) as $batch) {
                $marks  = implode(',', array_fill(0, count($batch), '%s'));
                // Placeholder list built from array_fill(); every value goes through prepare().
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
                $count += (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status <> 'trash' AND post_name IN ($marks)",
                    array_merge([$wpdb->posts, (string) $type], $batch)
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            }
            if ($count > 0) {
                $conflicts[] = [
                    'post_type'   => (string) $type,
                    'live_count'  => $count,
                    'description' => "{$count} {$type} post(s) in this package already exist on this site with the same slug — see Conflict Strategy below for how they'll be handled.",
                ];
            }
        }

        return $conflicts;
    }
}
