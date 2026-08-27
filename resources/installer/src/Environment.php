<?php

namespace DeployGuard\Installer;

/**
 * Host/environment detection — everything that answers "what does the server
 * this installer is running on look like" without touching a specific backup
 * ZIP's contents (see Manifest for that side).
 *
 * WordPress Coding Standards note: standalone installer file, runs outside
 * WordPress (see Wizard.php's class-level note) — sanitize_text_field()/
 * esc_url_raw() aren't available. $_SERVER values here (HTTPS/SERVER_PORT/
 * HTTP_HOST/SCRIPT_NAME) only ever compute a DEFAULT destination-URL
 * suggestion the user sees and can edit before proceeding — never trusted
 * for an actual security decision or written unescaped, the same "read
 * $_SERVER raw to guess a default" pattern WordPress core itself uses in
 * wp-admin/setup-config.php.
 */
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class Environment
{
    public static function installerDir(): string
    {
        return rtrim(str_replace('\\', '/', __DIR__), '/');
    }

    public static function detectDestUrl(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
        $host   = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
        $script = $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '';
        // bootstrap.php (the script actually running) lives one directory level
        // BELOW the destination site's root — inside dg-installer/, not in the
        // root itself, unlike the old single-file dg-installer.php this
        // replaced. One dirname() strips 'bootstrap.php' down to '.../dg-installer';
        // a second strips 'dg-installer' down to the actual site root.
        $path = rtrim(dirname(dirname($script)), '/\\');
        return ($https ? 'https' : 'http') . '://' . $host . ($path !== '' && $path !== '/' ? $path : '');
    }

    /**
     * Raw-filesystem equivalent of ImportManager::backupPrefixDest() — that method
     * calls WP_PLUGIN_DIR/get_theme_root(), which don't exist here since no
     * WordPress is loaded. DEPLOYGUARD_INSTALLER_ROOT is assumed to be the
     * WordPress root (ABSPATH), matching how the rest of this installer already
     * treats it.
     *
     * @return array{prefix: string, dest: string}
     */
    public static function backupPrefixDest(string $mode): array
    {
        switch ($mode) {
            case 'theme_backup': return ['prefix' => 'themes/',  'dest' => DEPLOYGUARD_INSTALLER_ROOT . '/wp-content/themes'];
            case 'core_backup':  return ['prefix' => 'core/',    'dest' => DEPLOYGUARD_INSTALLER_ROOT];
            default:              return ['prefix' => 'plugins/', 'dest' => DEPLOYGUARD_INSTALLER_ROOT . '/wp-content/plugins'];
        }
    }

    public static function wpConfigExists(): bool
    {
        return file_exists(DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-config.php');
    }

    public static function wpCoreExists(): bool
    {
        $dir = DEPLOYGUARD_INSTALLER_ROOT;
        return is_dir($dir . DIRECTORY_SEPARATOR . 'wp-admin')
            && is_dir($dir . DIRECTORY_SEPARATOR . 'wp-includes');
    }

    /**
     * Read the currently-installed WordPress version from this destination's own
     * wp-includes/version.php (same file WP core itself defines $wp_version in).
     * Returns '' if no core is installed here or the file can't be parsed.
     */
    public static function installedWpVersion(): string
    {
        $path = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-includes' . DIRECTORY_SEPARATOR . 'version.php';
        if (!file_exists($path)) {
            return '';
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            return '';
        }
        if (preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $m)) {
            return $m[1];
        }
        return '';
    }

    public static function canDownload(): bool
    {
        return function_exists('curl_init') || (bool) ini_get('allow_url_fopen');
    }

    /**
     * Parses a php.ini-style memory_limit value ('128M', '536870912', '-1' for
     * unlimited) into bytes, the same shorthand ini_get('memory_limit') returns.
     */
    public static function parseMemoryLimit(string $val): int
    {
        $val = trim($val);
        if ($val === '' || $val === '-1') {
            return -1;
        }

        $unit   = strtolower(substr($val, -1));
        $number = (int) $val;

        switch ($unit) {
            case 'g': return $number * 1024 * 1024 * 1024;
            case 'm': return $number * 1024 * 1024;
            case 'k': return $number * 1024;
            default:  return $number;
        }
    }

    /**
     * Rejects a zip entry's relative path if it contains a literal '..' segment
     * (checked after normalising backslashes to forward slashes), returning null.
     * A single str_replace('../', '') pass is NOT safe here — it's a single
     * non-recursive pass, so an input like "....//" collapses back into "../"
     * after replacement and escapes the destination directory.
     */
    public static function safeRelPath(string $rel): ?string
    {
        $rel = ltrim(str_replace(["\0", '\\'], ['', '/'], $rel), '/');
        if ($rel === '' || in_array('..', explode('/', $rel), true)) {
            return null;
        }
        return $rel;
    }
}
