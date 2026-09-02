<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Opens a .deployguard.zip and parses manifest.json for the Import Wizard's
 * analyse step — read-only, no state is created and no DB rows are touched.
 * detectConflicts() only counts existing live posts per post_type as a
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
     * Extract a named SQL file from the package to a local path.
     */
    /**
     * Streams a zip entry straight to disk rather than reading it whole into a
     * PHP string first — this class's own docblock predates this method being
     * used for real SQL dumps rather than just the small manifest.json, and
     * getFromName() decompresses the ENTIRE entry into memory before returning
     * anything. Confirmed live on a WooCommerce site: terms.sql/term_taxonomy.sql/
     * termmeta.sql/options.sql (large product-attribute/term/autoloaded-option
     * data) failed extraction while posts.sql/postmeta.sql/term_relationships.sql
     * — smaller for that particular catalog — succeeded, silently skipping every
     * downstream table with no clear error (getFromName() returns false rather
     * than a PHP fatal, so this looked like ordinary missing content rather than
     * an extraction failure until TableSwapper::upsert()'s own diagnostic
     * logging traced it back here). ZipArchive::getStream() decompresses on
     * read, in chunks, so memory use stays bounded by CHUNK_BYTES regardless of
     * the entry's real size — the same reasoning SqlImporter::importFile()'s own
     * line-by-line read and ChunkedWriter already apply on the export side.
     */
    private const EXTRACT_CHUNK_BYTES = 1048576; // 1 MB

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

        $out = fopen($dest_path, 'wb');
        if (!$out) {
            fclose($in);
            $zip->close();
            return false;
        }

        $ok = true;
        while (!feof($in)) {
            $chunk = fread($in, self::EXTRACT_CHUNK_BYTES);
            if ($chunk === false || ($chunk !== '' && fwrite($out, $chunk) === false)) {
                $ok = false;
                break;
            }
        }

        fclose($in);
        fclose($out);
        $zip->close();

        if (!$ok) {
            // Never leave a truncated file for the caller to mistake for a
            // complete, valid extraction.
            @unlink($dest_path);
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

        // We need to check slugs, so we need to get posts from the package by querying the zip SQL
        // For the analysis step we simply note that conflicts may exist; full conflict
        // resolution happens during SqlImporter. Here we just count live posts per type.
        $post_types = $manifest['content']['post_types'] ?? [];

        foreach ($post_types as $type) {
            $count = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM `{$wpdb->prefix}posts` WHERE post_type = %s AND post_status != 'trash'",
                    $type
                )
            );
            if ($count > 0) {
                $conflicts[] = [
                    'post_type'   => $type,
                    'live_count'  => $count,
                    'description' => "Live site has {$count} existing {$type} post(s) with potentially matching slugs — see Conflict Strategy below for how these will be handled.",
                ];
            }
        }

        return $conflicts;
    }
}
