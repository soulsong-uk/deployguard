<?php

namespace DeployGuard\Options;

defined('ABSPATH') || exit;

/**
 * Discovers which theme or plugin "owns" a given wp_options row by scanning that
 * theme's/plugin's own PHP source for literal get_option()/update_option()/
 * add_option()/delete_option() calls — see OptionsWhitelist's class docblock for
 * why folder-slug guessing was already tried and abandoned (Contact Form 7's
 * `wpcf7` option has no lexical relation to its `contact-form-7` folder). Reading
 * what a plugin's own code actually references is a strictly more reliable
 * signal, and — unlike the autoload-driven catch-all — works for options an
 * author deliberately marked non-autoloaded too. Confirmed live: Booster Plus
 * for WooCommerce stores the bulk of its ~3,800 settings non-autoloaded
 * (sensible on its part — autoloading all of them would bloat every page load),
 * invisible to the old autoload-only approach.
 *
 * Two-tier matching per owner (see discover()):
 *   Tier 1 — exact literal match: any DB option name found verbatim as a string
 *   literal in that owner's own source. Always safe, works regardless of
 *   autoload.
 *   Tier 2 — derived common prefix: if an owner has 2+ distinct Tier-1 literal
 *   hits sharing a common prefix of at least MIN_PREFIX_LENGTH characters, any
 *   OTHER database option starting with that derived prefix is also attributed
 *   to the same owner — this is what catches an option name built dynamically
 *   at runtime (e.g. 'wcj_currency_' . $currency_code) that never appears as
 *   one complete literal string anywhere in the source. Requires 2+ agreeing
 *   literals specifically to avoid a single coincidental short match producing
 *   an overly broad, unreliable prefix.
 *
 * Computed once per export job (a real filesystem scan, not cheap) and cached
 * by the caller — see ExportManager's export-init wiring, which persists the
 * result in the job's own state for reuse across every tick.
 */
class PluginOptionScanner
{
    // Below this many characters, a derived Tier 2 prefix is too generic to
    // trust (risks matching unrelated options by coincidence) — fall back to
    // Tier 1 (exact match) only for that owner.
    private const MIN_PREFIX_LENGTH = 4;

    // Skip scanning a single plugin/theme's source past this many bytes total —
    // a defensive cap so one unusually large codebase can't stall an export.
    // Whatever was found before the cap is still used (partial results, not an
    // all-or-nothing failure).
    private const MAX_SCAN_BYTES_PER_OWNER = 4 * 1024 * 1024; // 4 MB

    // Total wall-clock budget across every owner combined — protects against a
    // plugin-heavy site where many small scans still add up to a slow export
    // init, even though each individual owner stays under its own byte cap.
    private const MAX_TOTAL_SCAN_SECONDS = 8.0;

    private const OPTION_CALL_PATTERN = '/\b(?:get|update|add|delete)_option\s*\(\s*[\'"]([A-Za-z0-9_\-]+)[\'"]/';

    // Matches the 900-second (15 min) TTL already used elsewhere in this codebase
    // for similarly expensive, infrequently-changing computed data (see
    // ExportAjax.php's Safe Update dedup transients) — active plugins/themes
    // change rarely enough that re-scanning on every Export Wizard checkbox
    // toggle would be wasted work.
    const CACHE_TTL_SECONDS = 900;
    const CACHE_KEY         = 'deployguard_option_owner_map';

    /**
     * Cached wrapper around discover() — the real filesystem scan only runs
     * once per CACHE_TTL_SECONDS window, since active plugins/themes rarely
     * change between an Export Wizard page load and the actual export ticks
     * that follow it (which reuse the same cached result rather than
     * re-scanning per tick).
     *
     * @return array<string, array{type:string, label:string, literals:string[], prefixes:string[]}>
     */
    public static function discoverCached(): array
    {
        $cached = get_transient(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        $result = self::discover();
        set_transient(self::CACHE_KEY, $result, self::CACHE_TTL_SECONDS);
        return $result;
    }

    /**
     * @return array<string, array{type:string, label:string, literals:string[], prefixes:string[]}>
     *         owner_key => discovery result. owner_key is the plugin file path
     *         (e.g. 'booster-plus-for-woocommerce/booster-plus-for-woocommerce.php')
     *         for plugins, or 'theme:{stylesheet}' for the active theme(s).
     */
    public static function discover(): array
    {
        $owners = [];
        $start  = microtime(true);

        foreach (self::themeDirectories() as $key => $dir) {
            if ((microtime(true) - $start) >= self::MAX_TOTAL_SCAN_SECONDS) {
                break;
            }
            $literals = self::scanDirectory($dir);
            if (!empty($literals)) {
                $theme = wp_get_theme(substr($key, strlen('theme:')));
                $owners[$key] = [
                    'type'     => 'theme',
                    // Human-readable display name (falls back to the internal
                    // 'theme:{slug}' key if the theme's own Name header is
                    // somehow empty) — used by DeployTracker's per-plugin
                    // changed-settings breakdown; findOwner()'s 'key' below
                    // remains the stable identifier for grouping/lookups.
                    'label'    => ($theme->exists() && $theme->get('Name')) ? $theme->get('Name') : $key,
                    'literals' => $literals,
                    'prefixes' => self::derivePrefixes($literals),
                ];
            }
        }

        // get_plugins() isn't autoloaded outside wp-admin (this runs during a
        // plain admin-ajax.php export tick), so it needs an explicit require —
        // same guard pattern used elsewhere in this codebase wherever plugin
        // header metadata is needed outside wp-admin proper.
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all_plugins = get_plugins();

        foreach (self::pluginDirectories() as $key => $dir) {
            if ((microtime(true) - $start) >= self::MAX_TOTAL_SCAN_SECONDS) {
                break;
            }
            $literals = self::scanDirectory($dir);
            if (!empty($literals)) {
                $owners[$key] = [
                    'type'     => 'plugin',
                    'label'    => $all_plugins[$key]['Name'] ?? $key,
                    'literals' => $literals,
                    'prefixes' => self::derivePrefixes($literals),
                ];
            }
        }

        return $owners;
    }

    /**
     * Looks up which owner (if any) claims $name — Tier 1 exact match checked
     * first across every owner, then Tier 2 derived-prefix match.
     *
     * @param array<string,array{type:string,label:string,literals:string[],prefixes:string[]}> $owners
     * @return array{type:string,label:string,key:string,literals:string[],prefixes:string[]}|null
     *         'key' is the stable owner_key (plugin file path or 'theme:{slug}')
     *         the caller can use for grouping/lookups; 'label' is the
     *         human-readable display name.
     */
    public static function findOwner(string $name, array $owners): ?array
    {
        foreach ($owners as $key => $owner) {
            if (in_array($name, $owner['literals'], true)) {
                return $owner + ['key' => $key];
            }
        }
        foreach ($owners as $key => $owner) {
            foreach ($owner['prefixes'] as $prefix) {
                if (strncmp($name, $prefix, strlen($prefix)) === 0) {
                    return $owner + ['key' => $key];
                }
            }
        }
        return null;
    }

    /**
     * @return array<string,string> owner_key => absolute theme directory
     */
    private static function themeDirectories(): array
    {
        $dirs  = [];
        $theme = wp_get_theme();
        if (!$theme->exists()) {
            return $dirs;
        }
        foreach ([$theme->get_stylesheet(), $theme->get_template()] as $slug) {
            if ($slug === '' || isset($dirs["theme:{$slug}"])) {
                continue;
            }
            $t = wp_get_theme($slug);
            if ($t->exists()) {
                $dirs["theme:{$slug}"] = $t->get_stylesheet_directory();
            }
        }
        return $dirs;
    }

    /**
     * @return array<string,string> owner_key (plugin file, e.g. 'foo/foo.php') => absolute plugin directory
     */
    private static function pluginDirectories(): array
    {
        $dirs = [];
        foreach ((array) get_option('active_plugins', []) as $plugin_file) {
            if (!is_string($plugin_file) || $plugin_file === '') {
                continue;
            }
            $folder = dirname($plugin_file);
            if ($folder === '.') {
                // Single-file plugin with no folder of its own — nothing to scan.
                continue;
            }
            $dir = WP_PLUGIN_DIR . '/' . $folder;
            if (is_dir($dir)) {
                $dirs[$plugin_file] = $dir;
            }
        }
        return $dirs;
    }

    /**
     * @return string[] distinct literal option names found in *.php files under $dir
     */
    private static function scanDirectory(string $dir): array
    {
        $literals   = [];
        $bytes_read = 0;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen -- read-only
        // recursive scan of a plugin/theme's own directory; WP_Filesystem's get_contents()
        // has no equivalent recursive iterator, and this only ever reads, never writes.
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($bytes_read >= self::MAX_SCAN_BYTES_PER_OWNER) {
                break;
            }
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }
            $contents = @file_get_contents($file->getPathname());
            if ($contents === false) {
                continue;
            }
            $bytes_read += strlen($contents);

            if (preg_match_all(self::OPTION_CALL_PATTERN, $contents, $matches)) {
                foreach ($matches[1] as $name) {
                    $literals[$name] = true;
                }
            }
        }

        return array_keys($literals);
    }

    /**
     * Derives a small set of trusted prefixes from a list of literal option
     * names — groups literals by their leading token (up to and including the
     * first '_' or '-', a cheap proxy for "shared namespace" that matches how
     * virtually every WordPress plugin actually prefixes its own options, e.g.
     * wcj_, wpforms_, astra-sites-), then refines each group to its true
     * longest common prefix. A group needs 2+ members to produce a prefix at
     * all — see MIN_PREFIX_LENGTH's docblock for why a single match isn't
     * trusted to infer a whole namespace.
     *
     * @param string[] $literals
     * @return string[]
     */
    private static function derivePrefixes(array $literals): array
    {
        if (count($literals) < 2) {
            return [];
        }

        sort($literals);
        $prefixes = [];
        $group    = [];
        $current  = null;

        foreach ($literals as $name) {
            $token = self::firstToken($name);
            if ($current !== null && $token !== $current) {
                self::addDerivedPrefix($prefixes, $group);
                $group = [];
            }
            $current = $token;
            $group[] = $name;
        }
        self::addDerivedPrefix($prefixes, $group);

        return array_values(array_unique($prefixes));
    }

    private static function firstToken(string $name): string
    {
        $pos = strpos($name, '_');
        $dash = strpos($name, '-');
        if ($dash !== false && ($pos === false || $dash < $pos)) {
            $pos = $dash;
        }
        return $pos === false ? $name : substr($name, 0, $pos + 1);
    }

    /**
     * @param string[] $prefixes Accumulator, appended to by reference.
     * @param string[] $group    Literals sharing the same leading token.
     */
    private static function addDerivedPrefix(array &$prefixes, array $group): void
    {
        if (count($group) < 2) {
            return;
        }
        $prefix = self::longestCommonPrefix($group);
        if (strlen($prefix) >= self::MIN_PREFIX_LENGTH) {
            $prefixes[] = $prefix;
        }
    }

    /**
     * @param string[] $strings Non-empty array.
     */
    private static function longestCommonPrefix(array $strings): string
    {
        $prefix = $strings[0];
        foreach ($strings as $s) {
            while ($prefix !== '' && strncmp($s, $prefix, strlen($prefix)) !== 0) {
                $prefix = substr($prefix, 0, -1);
            }
            if ($prefix === '') {
                return '';
            }
        }
        return $prefix;
    }
}
