<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

use DeployGuard\Replace\Replace;

/**
 * Rewrites the source site's URL to the destination's throughout a row's
 * values — serialized/JSON-aware via Replace::recursive_unserialize_replace()
 * so PHP-serialized arrays (e.g. widget options, page-builder data) with
 * embedded string-length prefixes don't get corrupted by a naive find/replace.
 * Built once per import job from the two declared URLs (ImportJob::$source_url/
 * $destination_url); becomes a no-op engine (empty search/replace) if the
 * source URL is blank or already matches the destination.
 */
class UrlReplacer
{
    private Replace $engine;

    /**
     * @param string $source_url      e.g. https://staging.example.com
     * @param string $destination_url e.g. https://live.example.com
     */
    public function __construct(string $source_url, string $destination_url)
    {
        $source      = rtrim($source_url, '/');
        $destination = rtrim($destination_url, '/');

        // No-op if source is empty or identical to destination — deliberately
        // checked BEFORE calling buildPairs() below, not inside it: this skips
        // even the destination-http-normalisation pass buildPairs() otherwise
        // always attempts, matching this class's own original behavior exactly
        // (ImportManager::postRestoreFixup(), the OTHER caller of buildPairs(),
        // intentionally does NOT skip that pass just because the source was
        // blank — see its own call site for why).
        if ($source === '' || $source === $destination) {
            $this->engine = new Replace([], []);
            return;
        }

        $pairs        = self::buildPairs([$source], $destination);
        $this->engine = new Replace($pairs['search'], $pairs['replace']);
    }

    /**
     * Builds search/replace pairs rewriting one or more known source URLs to
     * a single destination: both http and https variants of each source URL
     * (so a staging http site's URLs are rewritten to the live destination
     * regardless of protocol — both variants always map to $destination
     * as-is, so this never produces a wrong-protocol dest URL), plus a
     * normalisation pass for any lingering http://{destination} reference
     * (e.g. from a partial earlier migration) when the destination itself
     * is https.
     *
     * Shared by this class's own constructor and
     * ImportManager::postRestoreFixup()'s wp_posts.guid rewrite — both need
     * the exact same pair set, just applied via different mechanisms
     * (recursive unserialize/replace vs a plain SQL REPLACE()).
     *
     * @param string[] $source_urls  One or more known source URLs for this
     *                               import. postRestoreFixup() passes two:
     *                               the primary $job->source_url (captured
     *                               via get_site_url() at export time, which
     *                               is WP_SITEURL-constant-aware) AND the raw
     *                               wp_options.siteurl value actually
     *                               imported, in case an older DB value was
     *                               masked by that constant on the source —
     *                               some serialized content may still
     *                               reference the older one. Empty/duplicate/
     *                               destination-matching entries are ignored.
     * @return array{search: string[], replace: string[]}
     */
    public static function buildPairs(array $source_urls, string $destination_url): array
    {
        $destination = rtrim($destination_url, '/');

        $search = [];
        foreach ($source_urls as $source) {
            $source = rtrim((string) $source, '/');
            if ($source === '' || $source === $destination) {
                continue;
            }
            $search[] = preg_replace('/^https?/i', 'https', $source);
            $search[] = preg_replace('/^https?/i', 'http',  $source);
        }
        $search  = array_values(array_unique($search));
        $replace = array_fill(0, count($search), $destination);

        $dst_http = preg_replace('/^https?/i', 'http', $destination);
        if ($destination !== '' && $dst_http !== $destination) {
            $search[]  = $dst_http;
            $replace[] = $destination;
        }

        return ['search' => $search, 'replace' => $replace];
    }

    /**
     * Apply URL replacement to a single value (handles serialized data and JSON).
     *
     * @param mixed $value
     * @return mixed
     */
    public function replace($value)
    {
        if (!is_string($value) || empty($value)) {
            return $value;
        }
        // A no-op engine (source URL blank or already matching the destination) has
        // nothing to replace — skip the full unserialize/recurse/reserialize walk
        // entirely rather than paying that cost only to change nothing.
        if ($this->engine->isNoop()) {
            return $value;
        }
        return $this->engine->recursive_unserialize_replace($value);
    }

    /**
     * Apply URL replacement to every value in a row array.
     */
    public function replaceRow(array $row): array
    {
        foreach ($row as $key => $value) {
            $row[$key] = $this->replace($value);
        }
        return $row;
    }
}
