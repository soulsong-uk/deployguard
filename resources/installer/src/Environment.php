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
            // Assumes the standard wp-content/uploads location — same
            // documented limitation the plugin/theme cases above already
            // have (no WordPress loaded here to ask wp_get_upload_dir() for
            // a custom UPLOADS path/legacy upload_path option), not a new gap.
            case 'media_backup': return ['prefix' => 'uploads/',  'dest' => DEPLOYGUARD_INSTALLER_ROOT . '/wp-content/uploads'];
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

    /**
     * Strips a source site's table prefix off a full table name, if present —
     * e.g. 'wp_posts' with prefix 'wp_' becomes 'posts'. Also defined,
     * identically, as DeployGuard\Sql\TableHelper::stripPrefix() on the plugin
     * side — this installer runs with no WordPress loaded and its own separate
     * autoloader, so it can't reference that class; keep both in sync if this
     * ever changes. Returns $table unchanged if it doesn't start with $prefix.
     */
    public static function stripPrefix(string $table, string $prefix): string
    {
        if ($prefix !== '' && strncmp($table, $prefix, strlen($prefix)) === 0) {
            return substr($table, strlen($prefix));
        }
        return $table;
    }

    /**
     * Validates a plugin/theme slug read from the backup ZIP's own manifest —
     * attacker-influenceable JSON inside the package, not re-derived from the
     * ZIP's actual contents — before it's used to build a filesystem path.
     * Mirrors ImportManager::sanitizeSlugs() on the WordPress side exactly
     * (same pattern, same '.'/'..' rejection); that method's own docblock
     * explains why a crafted slug like '..' or '../mu-plugins' must be
     * rejected outright rather than merely character-filtered.
     */
    public static function safeSlug(string $slug): ?string
    {
        if ($slug === '' || $slug === '.' || $slug === '..' || preg_match('/^[A-Za-z0-9._-]+$/', $slug) !== 1) {
            return null;
        }
        return $slug;
    }

    /**
     * Drops a self-deleting mu-plugin that regenerates any attachment's image
     * sizes missing on disk (see ThumbnailRegenerator — same class the live
     * in-admin restore uses, delegated to rather than duplicated here so
     * there's one implementation of the actual scan/regenerate logic).
     * Shared by TickSqlAction (Full Backup's SQL-phase completion) and
     * TickFilesAction (Media Files backup restore's completion — a mode that
     * never reaches the SQL phase) since neither reaches WordPress on their
     * own to run this.
     *
     * Regenerating potentially hundreds/thousands of images can't run as a
     * single wp_loaded call — it would stall whatever request triggers it
     * first. Instead this schedules a short recurring WP-Cron event that
     * processes one time-budgeted batch per run (ThumbnailRegenerator::
     * scanForMissing()'s own budget bounds each run), tracking its resume
     * point in a small option, and unschedules + deletes itself once a full
     * pass finds nothing left missing. Degrades gracefully (logs and gives
     * up) if DeployGuard's own class isn't loadable for any reason, rather
     * than looping forever or fataling a real visitor's request.
     * If WP-Cron never fires at all (DISABLE_WP_CRON is common on managed
     * hosts, and a Full Backup that included core restores wp-config.php
     * verbatim), nothing would ever unschedule this event or delete this
     * file — a fixed expiry (checked on the ONE event this mu-plugin's own
     * add_action() call registers, so it costs nothing on requests that
     * never fire it) bounds that to one week rather than forever.
     * DAY_IN_SECONDS is a WordPress constant — not available here, this
     * file runs entirely outside WordPress like the rest of the installer.
     */
    public static function dropRegenThumbsMuPlugin(string $mu_dir): void
    {
        // WP_Filesystem is never an option here — this whole installer runs
        // before WordPress loads (see this file's own class-level note), so
        // there's no fallback the way the live plugin's Fs.php wrapper has.
        @mkdir($mu_dir, 0755, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
        $regen_thumbs_deadline = time() + 7 * 86400;
        file_put_contents(
            $mu_dir . DIRECTORY_SEPARATOR . 'deployguard-regen-thumbs.php',
            "<?php\n"
            . "add_filter('cron_schedules', function (\$s) {\n"
            . "    \$s['deployguard_regen_thumbs'] = ['interval' => 60, 'display' => 'DeployGuard thumbnail regeneration'];\n"
            . "    return \$s;\n"
            . "});\n"
            . "if (!wp_next_scheduled('deployguard_regen_thumbs_event')) {\n"
            . "    wp_schedule_event(time(), 'deployguard_regen_thumbs', 'deployguard_regen_thumbs_event');\n"
            . "}\n"
            . "add_action('deployguard_regen_thumbs_event', function () {\n"
            . "    if (time() > " . (int) $regen_thumbs_deadline . ") {\n"
            . "        wp_clear_scheduled_hook('deployguard_regen_thumbs_event');\n"
            . "        delete_option('deployguard_regen_thumbs_cursor');\n"
            . "        @unlink(__FILE__);\n"
            . "        return;\n"
            . "    }\n"
            . "    if (!class_exists('DeployGuard\\\\Media\\\\ThumbnailRegenerator')) {\n"
            . "        error_log('[DeployGuard] Thumbnail regeneration mu-plugin: DeployGuard class unavailable, giving up.');\n"
            . "        wp_clear_scheduled_hook('deployguard_regen_thumbs_event');\n"
            . "        @unlink(__FILE__);\n"
            . "        return;\n"
            . "    }\n"
            . "    \$regenerator = new DeployGuard\\Media\\ThumbnailRegenerator();\n"
            . "    \$last_id = (int) get_option('deployguard_regen_thumbs_cursor', 0);\n"
            . "    \$scan = \$regenerator->scanForMissing(\$last_id);\n"
            . "    if (\$scan['done']) {\n"
            . "        if (!empty(\$scan['missing_ids'])) {\n"
            . "            \$regenerator->regenerateBatch(\$scan['missing_ids']);\n"
            . "        }\n"
            . "        delete_option('deployguard_regen_thumbs_cursor');\n"
            . "        wp_clear_scheduled_hook('deployguard_regen_thumbs_event');\n"
            . "        @unlink(__FILE__);\n"
            . "        return;\n"
            . "    }\n"
            . "    update_option('deployguard_regen_thumbs_cursor', \$scan['last_id'], false);\n"
            . "    if (!empty(\$scan['missing_ids'])) {\n"
            . "        \$regenerator->regenerateBatch(\$scan['missing_ids']);\n"
            . "    }\n"
            . "});\n"
        );
    }
}
