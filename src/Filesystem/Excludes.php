<?php

namespace DeployGuard\Filesystem;

defined('ABSPATH') || exit;

/**
 * Glob-style path matching shared by FileExporter (full-backup file scan)
 * and any other file-based export path that needs to exclude/re-include
 * paths by pattern. Patterns are translated to regex, not matched via
 * fnmatch(), so behaviour is consistent across platforms (fnmatch() is
 * unavailable on some Windows PHP builds and its glob semantics vary by OS).
 */
class Excludes
{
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

        return (bool) preg_match($expr, $path);
    }
}
