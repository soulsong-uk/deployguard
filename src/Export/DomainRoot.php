<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Extracted from ExportManager::domainRoot() so both the export-naming path
 * and the Settings screen (which shows this value pre-filled so an admin can
 * see and edit what would otherwise be auto-detected) can call the same
 * algorithm rather than duplicating it.
 */
class DomainRoot
{
    /**
     * Extracts the "root" label of the site's domain for use in export
     * filenames — e.g. 'soulsong' from 'dev.soulsong.co.uk', or 'example'
     * from 'staging.example.com'. Handles the common compound-TLD case
     * (.co.uk, .com.au, etc.) via a small hardcoded list rather than a full
     * public-suffix list — this is filename cosmetics only, never used for
     * anything security-sensitive, so an approximation covering the common
     * cases is enough; an unrecognized compound TLD just falls back to the
     * label immediately before the (single-part) TLD instead.
     */
    public static function detect(): string
    {
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $labels = array_values(array_filter(explode('.', $host)));
        $count  = count($labels);

        if ($count === 0) {
            return 'site';
        }

        $compound_suffixes = [
            'co.uk', 'org.uk', 'me.uk', 'ac.uk', 'gov.uk', 'ltd.uk', 'plc.uk', 'net.uk', 'sch.uk',
            'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au',
            'co.nz', 'net.nz', 'org.nz',
            'co.za', 'co.jp', 'co.in', 'com.br',
        ];

        if ($count >= 3) {
            $last_two = $labels[$count - 2] . '.' . $labels[$count - 1];
            if (in_array($last_two, $compound_suffixes, true)) {
                return $labels[$count - 3];
            }
        }

        if ($count >= 2) {
            return $labels[$count - 2];
        }

        return $labels[0];
    }
}
