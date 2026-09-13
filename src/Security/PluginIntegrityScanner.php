<?php

namespace DeployGuard\Security;

defined('ABSPATH') || exit;

/**
 * Detects plugin-directory entries WordPress itself can't see.
 *
 * get_plugins() (core) only recognizes a file as a plugin if it contains a
 * valid plugin header comment — anything else under wp-content/plugins/ is
 * invisible to it, and therefore invisible to both the native Plugins screen
 * AND DeployGuard's own plugin pickers (PluginDirs::all(), which is built
 * directly on get_plugins()). A folder or loose .php file that exists on
 * disk but produces no get_plugins() entry at all is exactly the shape a
 * webshell/backdoor takes when it's deliberately dropped into
 * wp-content/plugins/ to blend in with legitimate plugin folders while
 * staying off every admin-facing plugin list — reported live: a site's
 * DeployGuard backup picker and its native Plugins screen disagreed on what
 * plugins existed, traced to exactly this.
 *
 * Deliberately one-directional (extra-on-disk, not missing-from-disk): an
 * active_plugins DB entry with no matching file is a different, lower-
 * urgency "broken site" problem (WordPress already surfaces that itself, via
 * its own "Plugin file does not exist" deactivation notice) rather than a
 * hiding technique, and mixing the two would dilute what this scan is
 * actually for.
 */
class PluginIntegrityScanner
{
    /**
     * Well-known, legitimate loose files WordPress itself ships directly in
     * wp-content/plugins/ with no plugin header at all — must never be
     * flagged. index.php there is WordPress's own directory-listing blocker
     * (present in every core-managed directory), not a plugin.
     */
    private const KNOWN_SAFE_FILES = ['index.php'];

    /**
     * @return array<int, array{slug:string, path:string, type:string}>
     *         type is 'directory' or 'file'. Empty array = no offenders
     *         found (including when wp-content/plugins/ itself is missing
     *         or unreadable — nothing to flag, not an error condition here).
     */
    public static function scan(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $recognized_dirs  = [];
        $recognized_files = [];
        foreach (array_keys(get_plugins()) as $plugin_file) {
            $dir = dirname($plugin_file);
            if ($dir === '.') {
                $recognized_files[$plugin_file] = true;
            } else {
                $recognized_dirs[$dir] = true;
            }
        }

        $plugins_dir = WP_PLUGIN_DIR;
        $entries = @scandir($plugins_dir);
        if ($entries === false) {
            return [];
        }

        $offenders = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue; // hidden files/dirs (., .., .DS_Store, etc.) — not a plugin either way
            }

            $full_path = $plugins_dir . '/' . $entry;

            if (is_dir($full_path)) {
                if (!isset($recognized_dirs[$entry])) {
                    $offenders[] = ['slug' => $entry, 'path' => $full_path, 'type' => 'directory'];
                }
                continue;
            }

            // Loose top-level file — only .php files are ever plugin
            // candidates (a single-file plugin IS just a .php file directly
            // in wp-content/plugins/); anything else (readme.txt, a stray
            // image, etc.) is routine clutter, not a hiding technique.
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'php') {
                continue;
            }
            if (in_array($entry, self::KNOWN_SAFE_FILES, true)) {
                continue;
            }
            if (!isset($recognized_files[$entry])) {
                $offenders[] = ['slug' => $entry, 'path' => $full_path, 'type' => 'file'];
            }
        }

        return $offenders;
    }
}
