<?php

namespace DeployGuard\Installer;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress.
 * $wpdb doesn't exist here — there is no bootstrapped WordPress to own it,
 * and even where one exists (Plugin/Theme/Core Backup restores), $wpdb would
 * be connected to whatever's already configured in this site's wp-config.php,
 * not necessarily the DB credentials the user is entering in the restore
 * wizard for a fresh/different install — raw mysqli is the only option.
 * wp_remote_get() is similarly unavailable, so downloadUrlToFile() falls back
 * to cURL (or file_get_contents() with a stream context) directly. The
 * mysqli_connect_error()/mysqli_error() messages thrown here are never
 * echoed as raw HTML — bootstrap.php's AJAX dispatcher only ever surfaces
 * them through json_encode().
 */
// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions
class Db
{
    public static function readWpConfigDb(): array
    {
        $path = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-config.php';
        if (!file_exists($path)) { return []; }
        $content = @file_get_contents($path);
        if ($content === false) { return []; }
        $result = [];
        foreach (['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST'] as $const) {
            if (preg_match("/define\s*\(\s*['\"]" . $const . "['\"]\s*,\s*'([^']*)'/", $content, $m)
             || preg_match('/define\s*\(\s*[\'"]' . $const . '[\'"]\s*,\s*"([^"]*)"/', $content, $m)) {
                $result[$const] = $m[1];
            }
        }
        if (preg_match('/\$table_prefix\s*=\s*\'([^\']+)\'/', $content, $m)
         || preg_match('/\$table_prefix\s*=\s*"([^"]+)"/', $content, $m)) {
            $result['TABLE_PREFIX'] = $m[1];
        }
        return $result;
    }

    /**
     * DB_PASSWORD from this site's wp-config.php, for the installer's
     * optional database-password gate (State::verifyDbPassword()). Unlike
     * readWpConfigDb() above, handles escaped quotes inside the literal
     * ('pa\'ss', "pa\"ss"), since a truncated value here would lock the
     * owner out. Returns null when there's no wp-config.php or DB_PASSWORD
     * isn't a plain string literal (e.g. getenv()).
     */
    public static function readWpConfigDbPassword(): ?string
    {
        $path = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-config.php';
        if (!file_exists($path)) { return null; }
        $content = @file_get_contents($path);
        if ($content === false) { return null; }
        return self::parseDbPassword($content);
    }

    /** Pure parser behind readWpConfigDbPassword(), separate so it can be tested. */
    public static function parseDbPassword(string $content): ?string
    {
        if (preg_match("/define\s*\(\s*['\"]DB_PASSWORD['\"]\s*,\s*'((?:[^'\\\\]|\\\\.)*)'\s*\)/s", $content, $m)) {
            // Single-quoted PHP literal: only \' and \\ are escapes.
            return strtr($m[1], ["\\'" => "'", '\\\\' => '\\']);
        }
        if (preg_match('/define\s*\(\s*[\'"]DB_PASSWORD[\'"]\s*,\s*"((?:[^"\\\\]|\\\\.)*)"\s*\)/s', $content, $m)) {
            // Double-quoted: a "$" would mean interpolation, which can't be
            // resolved here, so treat it as unreadable rather than guess.
            if (preg_match('/(?<!\\\\)\$/', $m[1])) {
                return null;
            }
            return stripcslashes($m[1]);
        }
        return null;
    }

    /**
     * Whether $url is a real WordPress.org plugin download
     * (https://downloads.wordpress.org/…). Mirrors the plugin's
     * PluginVersionResolver::isWordPressOrgDownloadUrl() — keep both in sync.
     */
    public static function isWordPressOrgDownload(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'downloads.wordpress.org'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']);
    }

    public static function dbConnect(string $host, string $user, string $pass, string $name): \mysqli
    {
        $conn = @mysqli_connect($host, $user, $pass, $name);
        if (!$conn) {
            throw new \Exception('Cannot connect to database: ' . mysqli_connect_error());
        }
        mysqli_set_charset($conn, 'utf8mb4');
        self::ensureBackslashEscapes($conn);
        return $conn;
    }

    /**
     * Package SQL is written with backslash escaping and replayed as is, so a
     * server whose default sql_mode includes NO_BACKSLASH_ESCAPES would corrupt
     * every value holding a quote, line break or backslash (and break serialized
     * settings). WordPress 7.2 drops the mode on its own connections; this
     * connection is the installer's own, so it does the same, for this session
     * only. Mirrors the plugin's DeployGuard\Sql\SqlMode.
     */
    public static function ensureBackslashEscapes(\mysqli $conn): void
    {
        $res = mysqli_query($conn, 'SELECT @@SESSION.sql_mode');
        if (!$res) {
            return;
        }
        $row = mysqli_fetch_row($res);
        mysqli_free_result($res);
        $kept = self::withoutNoBackslashEscapes(is_array($row) ? (string) $row[0] : '');
        if ($kept === null) {
            return;
        }
        // The mode is still on here, and mysqli_real_escape_string() follows it.
        mysqli_query($conn, "SET SESSION sql_mode = '" . mysqli_real_escape_string($conn, $kept) . "'");
    }

    /**
     * The sql_mode list without NO_BACKSLASH_ESCAPES, or null when it isn't in
     * the list. Same logic as the plugin's SqlMode::withoutNoBackslashEscapes().
     */
    public static function withoutNoBackslashEscapes(string $mode): ?string
    {
        $modes = array_filter(array_map('trim', explode(',', $mode)), static fn($m) => $m !== '');
        $kept  = array_filter($modes, static fn($m) => strcasecmp($m, 'NO_BACKSLASH_ESCAPES') !== 0);
        if (count($kept) === count($modes)) {
            return null;
        }
        return implode(',', $kept);
    }

    public static function testDb(string $host, string $user, string $pass, string $name): array
    {
        if (!function_exists('mysqli_connect')) {
            return ['ok' => false, 'error' => 'mysqli extension not available.'];
        }
        $conn = @mysqli_connect($host, $user, $pass);
        if (!$conn) {
            return ['ok' => false, 'error' => 'Cannot connect: ' . mysqli_connect_error()];
        }
        $safe = mysqli_real_escape_string($conn, $name);
        if (!@mysqli_select_db($conn, $name)) {
            $created = @mysqli_query($conn, "CREATE DATABASE IF NOT EXISTS `{$safe}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            if (!$created) {
                mysqli_close($conn);
                return ['ok' => false, 'error' => 'DB does not exist and could not be created: ' . mysqli_error($conn)];
            }
        }
        mysqli_close($conn);
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Download $url to $dest, checking the HTTP status rather than just "did the
     * transfer complete" — a 404/error page would otherwise be silently saved and
     * treated as a valid zip. Returns ['ok' => bool, 'http_code' => ?int, 'error' => ?string].
     */
    public static function downloadUrlToFile(string $url, string $dest): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $fp = fopen($dest, 'wb');
            curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120]);
            curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fp);
            if ($err || $code < 200 || $code >= 300) {
                @unlink($dest);
                return ['ok' => false, 'http_code' => $code ?: null, 'error' => $err ?: "HTTP {$code}"];
            }
            return ['ok' => true, 'http_code' => $code, 'error' => null];
        }

        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 120]]);
        $data = @file_get_contents($url, false, $context);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        if ($data === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'http_code' => $code ?: null, 'error' => 'Cannot download from wordpress.org. Enable cURL or allow_url_fopen.'];
        }
        file_put_contents($dest, $data);
        return ['ok' => true, 'http_code' => $code, 'error' => null];
    }

    /**
     * Same cURL/file_get_contents fallback pair as downloadUrlToFile(), but
     * returns the response body as a string instead of writing it to a file —
     * for the small JSON API calls (WordPress.org's plugin_information
     * endpoint) that need the body itself, not a download.
     * Returns ['ok' => bool, 'body' => ?string, 'error' => ?string].
     */
    public static function fetchUrl(string $url, int $timeout = 15): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => $timeout]);
            $body = curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($err || $body === false || $code < 200 || $code >= 300) {
                return ['ok' => false, 'body' => null, 'error' => $err ?: "HTTP {$code}"];
            }
            return ['ok' => true, 'body' => $body, 'error' => null];
        }

        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => $timeout]]);
        $body    = @file_get_contents($url, false, $context);
        $code    = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        if ($body === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'body' => null, 'error' => 'Cannot reach wordpress.org. Enable cURL or allow_url_fopen.'];
        }
        return ['ok' => true, 'body' => $body, 'error' => null];
    }
}
// phpcs:enable WordPress.DB.RestrictedFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions
