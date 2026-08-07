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

        // No-op if source is empty or identical to destination
        if ($source === '' || $source === $destination) {
            $this->engine = new Replace([], []);
            return;
        }

        // Search for both http and https variants of the source URL so a staging
        // http site's URLs are rewritten to the live destination regardless of
        // protocol.  Both variants always map to $destination as-is so we never
        // produce a wrong-protocol dest URL (e.g. http://live when dest is https).
        $src_http  = preg_replace('/^https?/i', 'http',  $source);
        $src_https = preg_replace('/^https?/i', 'https', $source);

        // Deduplicate in case source already uses http (avoids duplicate pairs).
        $search  = array_unique([$src_https, $src_http]);
        $replace = array_fill(0, count($search), $destination);

        // Normalise any lingering http://dest references in content (e.g. from a
        // partial earlier migration) when the destination itself is https.
        $dst_http = preg_replace('/^https?/i', 'http', $destination);
        if ($dst_http !== $destination) {
            $search[]  = $dst_http;
            $replace[] = $destination;
        }

        $this->engine = new Replace($search, $replace);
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
