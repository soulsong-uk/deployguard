<?php

namespace DeployGuard\Filesystem;

defined('ABSPATH') || exit;

/**
 * Glob-style path matching shared by FileExporter (full-backup file scan)
 * and any other file-based export path that needs to exclude/re-include
 * paths by pattern. Patterns are translated to regex, not matched via
 * fnmatch(), so behaviour is consistent across platforms (fnmatch() is
 * unavailable on some Windows PHP builds and its glob semantics vary by OS).
 *
 * VIP-ruleset false positive: WordPressVIPMinimum's WPQueryParams sniff
 * (a WordPress VIP-hosting-specific check, not applicable to a standard
 * WordPress.org submission at all) pattern-matches on the mere presence of
 * "exclude" in a parameter/variable name — this class's $excludes are glob
 * file-path patterns, entirely unrelated to WP_Query's post__not_in/exclude
 * arguments the sniff actually exists to catch.
 */
// phpcs:disable WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude
class Excludes
{
    // Compiled-regex cache keyed on pattern+case-sensitivity, populated by
    // pathMatches(). A file walk calls this once per (pattern, path) pair for
    // every entry it visits — with ~20 built-in patterns plus job-specific
    // exclude-folder/exclude-extension patterns (~25 total), that's the regex
    // string rebuilt from scratch (preg_replace_callback over the pattern text)
    // on every single call before PHP's own separate PCRE compiled-pattern
    // cache even comes into play. Confirmed as the dominant CPU cost of a large
    // file walk (Full Backup, Plugin/Theme Backup, Selective's file-inclusion) —
    // caching the STRING-BUILDING step here, not just relying on PCRE's own
    // cache, is what actually matters, since the pattern set is small/bounded
    // (never user-arbitrary at scale) so this cache can't grow unbounded.
    private static array $compiledCache = [];

    /**
     * Check whether a file path matches any of the given glob-style patterns.
     * Patterns prefixed with '!' are inclusion overrides.
     *
     * Ported from WPMDB Transfers\Files\Excludes (deliciousbrains/wp-migrate-db).
     */
    public static function shouldExcludeFile(string $filePath, array $excludes): array
    {
        $matches = [];

        if (empty($excludes)) {
            return $matches;
        }

        foreach ($excludes as $pattern) {
            $include = false;

            if (empty($pattern)) {
                continue;
            }

            if (strncmp($pattern, '!', 1) === 0) {
                $pattern = ltrim($pattern, '!');
                $include = true;
            }

            if (self::pathMatches($filePath, $pattern)) {
                $type                         = $include ? 'include' : 'exclude';
                $matches[$type][$filePath][]  = $pattern;
            }
        }

        if (!empty($matches['include'])) {
            $matches['exclude'] = [];
        }

        return $matches;
    }

    public static function pathMatches(string $path, string $pattern, bool $ignoreCase = false): bool
    {
        $cacheKey = ($ignoreCase ? 'i:' : 's:') . $pattern;

        if (!isset(self::$compiledCache[$cacheKey])) {
            $expr = preg_replace_callback('/[\\\\^$.[\\]|()?*+{}\\-\\/]/', static function (array $m): string {
                return $m[0] === '*' ? '.*' : ($m[0] === '?' ? '.' : '\\' . $m[0]);
            }, $pattern);

            // Anchored to the full path, not a substring search: unanchored, a pattern
            // like '*.log' (no trailing '*') compiled to /.*\.log/, which matched any
            // path merely *containing* ".log" anywhere — silently dropping legitimate
            // files such as class.login.php or brand.logo.png from every backup.
            // Patterns that already carry a leading/trailing '*' (e.g. '*/vendor/*',
            // '*.git*') are unaffected, since their own '.*' already reaches the anchors.
            $expr = '/^' . $expr . '$/';
            if ($ignoreCase) {
                $expr .= 'i';
            }
            self::$compiledCache[$cacheKey] = $expr;
        }

        return (bool) preg_match(self::$compiledCache[$cacheKey], $path);
    }
}
