<?php

namespace DeployGuard\Options;

defined('ABSPATH') || exit;

/**
 * Defines which wp_options rows are safe to migrate, grouped into the
 * curated categories shown as checkboxes in the Export Wizard
 * (WordPress Settings, Widgets, Divi, User Roles & Capabilities, SCF/ACF,
 * Theme & Plugin Settings). filter() is the actual entry point
 * (SqlExporter::getSafeOptionNames() calls it) — getGroups()/getBlacklist()
 * are its data, not independently useful.
 *
 * Two different discovery strategies coexist here:
 *   - Most groups (WordPress Settings, Widgets, Divi's 'et_' prefix, User
 *     Roles) are exact-name or prefix-wildcard lists in getGroups().
 *   - 'theme_plugins' (Theme & Plugin Settings) is autoload-driven instead:
 *     its '__theme_plugins_catchall__' sentinel matches any option whose
 *     wp_options.autoload is 'yes'/true (both legacy and WP 6.6+ granular
 *     values) that isn't already claimed by another group
 *     (isClaimedByCoreWidgetsOrDivi()) — this was chosen after two more
 *     naive approaches both failed in practice (guessing a plugin's option
 *     prefix from its slug; a name-based "anything unclaimed" catch-all);
 *     see CLAUDE.md for the full history.
 * getBlacklist() is defense-in-depth under both strategies, excluding
 * known-non-portable rows (site-specific secrets, license/account tokens,
 * one-time migration markers) that would otherwise leak in as "settings" —
 * this is a name-based list because these are non-portable for reasons a
 * size/shape check can never detect (e.g. a secret key is small).
 * theme_mods_{slug} is handled as a third, separate case
 * (resolveActiveThemeModsKeys()) since those rows stay autoloaded for every
 * theme ever activated on a site, not just the currently active one.
 *
 * A separate, deliberately NOT name-based check lives in
 * SqlExporter::exportOptions(): any option whose value is oversized or
 * unserializes to an excessive number of elements is skipped there as
 * presumed cache/catalog data, regardless of which theme or plugin produced
 * it (see Replace::estimateComplexity()) — this replaced an earlier attempt
 * at hardcoding a new getBlacklist() entry for every theme found to have
 * this shape of problem (first seen with Astra Sites/Astra Blocks), which
 * doesn't scale to the many themes real sites use.
 */
class OptionsWhitelist
{
    /**
     * Options grouped by category. Each group has a 'label', 'description', and 'keys' array.
     * Keys are either exact option names or prefix wildcards (e.g. 'theme_mods_' matches all theme_mods_* entries).
     * Extend with: add_filter('deployguard_safe_options', function($list) { $list[] = 'my_plugin_setting'; return $list; });
     *
     * @return array<string, array{label: string, description: string, keys: string[]}>
     */
    public static function getGroups(): array
    {
        global $wpdb;

        // get_template() is the parent/template slug, so this still matches when a
        // Divi child theme is active rather than Divi itself.
        $is_divi_active = strtolower(get_template()) === 'divi';

        $groups = [
            'wordpress_settings' => [
                'label'       => 'WordPress Settings',
                'description' => 'General, Writing, Reading, Discussion, Media, Permalinks, Connectors and Privacy — everything under the WordPress Settings menu.',
                'keys'        => [
                    // General
                    'blogname', 'blogdescription', 'custom_logo', 'site_icon', 'site_icon_url', 'header_textcolor',
                    'blog_public', 'users_can_register',
                    'WPLANG', 'timezone_string', 'gmt_offset', 'blog_charset', 'default_role',
                    // Writing
                    'use_smilies', 'use_balanceTags', 'default_link_category',
                    'default_category', 'default_post_format',
                    // Reading
                    'show_on_front', 'page_on_front', 'page_for_posts',
                    'posts_per_page', 'posts_per_rss', 'rss_use_excerpt',
                    // Date & time
                    'date_format', 'time_format', 'start_of_week',
                    // Discussion — default post settings
                    'default_pingback_flag',        // Attempt to notify linked blogs
                    'default_ping_status',          // Allow pingbacks/trackbacks on new posts
                    'default_comment_status',       // Allow comments on new posts
                    // Discussion — other comment settings
                    'require_name_email',           // Author must fill out name and email
                    'comment_registration',         // Must be logged in to comment
                    'close_comments_for_old_posts', 'close_comments_days_old',
                    'thread_comments', 'thread_comments_depth',
                    'page_comments', 'comments_per_page', 'default_comments_page', 'comment_order',
                    // Discussion — email notifications
                    'comments_notify', 'moderation_notify',
                    // Discussion — moderation
                    'comment_moderation', 'comment_previously_approved', 'comment_whitelist',
                    'comment_max_links',
                    // Discussion — avatars
                    'show_avatars', 'avatar_rating', 'avatar_default',
                    // Media
                    'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop',
                    'medium_size_w', 'medium_size_h',
                    'large_size_w', 'large_size_h',
                    'uploads_use_yearmonth_folders',
                    // Permalinks
                    'permalink_structure', 'category_base', 'tag_base',
                    // Privacy
                    'wp_page_for_privacy_policy',
                ],
            ],
            'theme_plugins' => [
                'label'       => 'Theme & Plugin Settings',
                'description' => 'Every autoloaded option belonging to your theme(s) or installed plugins, discovered directly from the database rather than guessed by name — reliably covers any theme or plugin regardless of its own naming convention.'
                    . ($is_divi_active
                        ? ' Divi\'s theme, Customiser and Custom CSS settings are excluded from this group — tick the separate Divi group below to export those.'
                        : ''),
                'keys'        => [],
            ],
            'widgets_menus' => [
                'label'       => 'Widgets',
                'description' => 'Widget area content. Menu location assignments (which menu is assigned to "Primary", "Footer" etc.) now travel with the Navigation Menus export instead — see the Content step above.',
                'keys'        => [
                    'sidebars_widgets',
                    'widget_',          // wildcard: all widget_* entries
                ],
            ],
            'user_roles' => [
                'label'       => 'User Roles & Capabilities',
                'description' => 'The definitions of what each role (Administrator, Editor, Author, Contributor, Subscriber, and any custom roles added by a role-editor plugin) is allowed to do. Importing this OVERWRITES the destination site\'s entire role list with the source\'s version — any custom roles or capability changes unique to the destination will be permanently lost, with no merge. This does not affect which users are assigned to which role (stored separately per-user) — only the role/capability definitions themselves.',
                'keys'        => [
                    $wpdb->prefix . 'user_roles',
                ],
            ],
            'divi' => [
                'label'       => 'Divi (Theme, Builder & Settings)',
                'description' => 'Divi theme options, Customiser/theme settings, Custom CSS, module presets, global colours/fonts, Connectors, and Theme Builder template assignments (header/body/footer layouts and which pages, posts, categories or the homepage they apply to) — any option Divi stores under its own et_ prefix, plus the Customiser\'s Additional CSS field. This is the only group that exports these — they are deliberately excluded from Theme & Plugin Settings above to avoid double-counting. Theme Builder\'s template posts themselves travel automatically with this group too — see the Post Types step for details.',
                'keys'        => [
                    'et_', // wildcard: any option Divi stores under its own prefix (theme options,
                           // module presets, global colours/fonts, Theme Builder assignments, Connectors, etc.)
                ],
            ],
            'acf_config' => [
                'label'       => 'SCF/ACF (Field Groups, Post Types & Taxonomies)',
                'description' => 'Field group definitions (which custom fields exist and their settings), plus any post types or taxonomies you\'ve registered through the field-builder UI. Covers both Advanced Custom Fields (ACF/ACF PRO) and its WordPress.org fork.',
                'keys'        => [], // no wp_options rows — this group's real effect is bundling ACF's
                                     // own post types in ExportManager::tickSqlPosts(), same mechanism
                                     // already used for Divi's et_ templates above.
            ],
        ];

        // Divi settings are irrelevant noise on a non-Divi site — only offer this
        // group when Divi is actually the active theme.
        if (!$is_divi_active) {
            unset($groups['divi']);
        }

        // ACF-specific config is irrelevant noise when neither ACF nor its fork is
        // installed — only offer this group when one of them is actually active.
        // Confirmed against secure-custom-fields.php's own source: WordPress.org's
        // "Secure Custom Fields" fork deliberately defines the identical `class ACF`
        // (guarded by the same class_exists('ACF') check) so it drop-in-replaces the
        // original plugin — the two are mutually exclusive (installing one deactivates
        // the other) precisely because they'd otherwise redeclare the same class. This
        // single check therefore already covers both plugins.
        if (!class_exists('ACF')) {
            unset($groups['acf_config']);
        }

        return $groups;
    }

    /**
     * Flat list of all safe option patterns across all groups.
     * Filtered via deployguard_safe_options hook for programmatic extensions.
     *
     * @return string[]
     */
    public static function get(): array
    {
        $keys = [];
        foreach (self::getGroups() as $group) {
            $keys = array_merge($keys, $group['keys']);
        }
        return apply_filters('deployguard_safe_options', array_values(array_unique($keys)));
    }

    /**
     * Option names / prefixes that must never be migrated under any circumstance.
     *
     * @return string[]
     */
    public static function getBlacklist(): array
    {
        return [
            'siteurl',
            'home',
            'admin_email',
            'auth_key',
            'secure_auth_key',
            'logged_in_key',
            'nonce_key',
            'auth_salt',
            'secure_auth_salt',
            'logged_in_salt',
            'nonce_salt',
            'active_plugins',
            'cron',
            'wpmdb_',
            'updraftplus_',
            'wpforms_crypto_secret_key', // WPForms: site-specific encryption secret, never portable
            'et_divi_dynamic_css_',   // Divi: per-post generated CSS cache — regenerated automatically
            'et_divi_post_styles_',   // Divi: per-post style cache
            'et_support_center_',     // Divi: support tool data
            'et_automatic_updates_',  // Divi: license/update credentials
            'et_core_portability_',   // Divi: portability temp data
            'astra_partials_config_cache', // Astra: Customizer partial-refresh cache — regenerated automatically
            'astra_usage_',           // Astra: local telemetry opt-in flag, install timestamp, pending analytics queue
            'evo_dyn_css',            // EventON: dynamically generated CSS cache — regenerated automatically
            // WordPress core housekeeping — regenerated automatically or not portable settings.
            // Necessary because the 'theme_plugins' catch-all (see isClaimedByCoreWidgetsOrDivi())
            // matches anything autoloaded that isn't explicitly claimed elsewhere: many of these
            // are autoloaded too, and would otherwise leak in as "theme/plugin settings".
            '_site_transient_',      // update-check caches (plugins/themes/core) — large, regenerated automatically
            'db_version',
            'initial_db_version',
            'db_upgraded',
            'rewrite_rules',          // regenerated by a permalinks flush (see "known behaviours" doc)
            'recently_activated',
            'uninstall_plugins',
            'auto_core_update_notified',
            'wp_force_deactivated_plugins',
            'can_compress_scripts',
            'finished_splitting_shared_terms',
            'fresh_site',
            'theme_switched',
            'theme_switched_via_customizer',
            'mailserver_',            // legacy Post-by-Email credentials — mailserver_pass is a plaintext password
            'ping_sites',
            'recovery_keys',          // WSOD protection secret keys
            'recovery_mode_email_last_sent',
            'hack_file',                       // legacy wp-content/advanced-cache.php-style hook, not a setting
            'finished_updating_comment_type',  // one-time core migration marker, like finished_splitting_shared_terms
            // Third-party libraries/SDKs bundled into many plugins — internal bookkeeping,
            // license/account tokens, or install-state blobs, never portable settings.
            'wp_installer_settings',           // "WP Installer" demo-content utility (bundled with many ThemeForest
                                                // theme packages) — its "settings" are install-run state, often a large
                                                // compressed/base64 blob (seen at ~128KB on one real site, right at the
                                                // edge of MAX_OPTION_VALUE_BYTES) rather than anything user-configured.
            'installer_repositories_with_theme', // same theme-installer family
            'fs_accounts',            // Freemius SDK: cross-plugin account/licensing store (used by many premium plugins)
            'fs_active_plugins',      // Freemius SDK: internal active-plugin bookkeeping
            'fs_debug_mode',          // Freemius SDK: debug flag
            'duplicator_',            // Duplicator plugin's own internal backup-run state, not portable
            'dupcap-',                // Duplicator's separate "Duplicator Pro" capability-check/nag-dismissal state
            'dupcap_',                // same, inconsistently uses an underscore instead of a hyphen in places
            'action_scheduler_',      // Action Scheduler library (bundled in WooCommerce and others): internal DB
                                      // store/schema demarcation markers, regenerated automatically
            'schema-ActionScheduler_', // ditto — schema version markers
            'stellarwp_telemetry',    // StellarWP (The Events Calendar/Event Tickets etc.) telemetry opt-in/tracking state
        ];
    }

    /**
     * Option names/prefixes known to be legitimate, portable settings despite
     * possibly failing MAX_OPTION_COMPLEXITY (see SqlExporter::exportOptions()).
     * That heuristic assumes deep nesting means cache/catalog data, but some
     * genuine features are legitimately deep by design. Divi 5's global
     * presets store (et_divi_builder_global_presets_d5) is the confirmed case:
     * each saved preset carries a full per-module attrs/styleAttrs object, so
     * a handful of presets alone can exceed the 700-element threshold that
     * was calibrated against cache blobs like Astra Blocks' remote demo-site
     * catalog — verified live: a real site's presets option (19.8KB, well
     * under MAX_OPTION_VALUE_BYTES) scored complexity 1495 and was silently
     * dropped from every export, taking every saved preset with it, not just
     * the one the user noticed missing. Exempting these specific, curated
     * names still leaves the byte cap as a hard safety net, and leaves the
     * complexity check itself in place for everything else, including any
     * *other* et_-prefixed option Divi might introduce later.
     *
     * @return string[]
     */
    public static function getComplexityExemptPrefixes(): array
    {
        return [
            'et_divi_builder_global_presets_d5',
            'et_divi_builder_global_presets_ng',
            'et_divi_builder_global_presets_history_ng',
            'et_divi_builder_presets_history_item_', // numbered: _item_0, _item_1, ...
            'et_divi_builder_presets_history_meta',
            'et_divi_builder_workspaces',
        ];
    }

    /**
     * Whether $name should skip the complexity check entirely (see
     * getComplexityExemptPrefixes()). Exact match or prefix match, mirroring
     * the blacklist's own matching style.
     */
    public static function isComplexityExempt(string $name): bool
    {
        foreach (self::getComplexityExemptPrefixes() as $prefix) {
            if ($name === $prefix || strncmp($name, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Which theme_mods_{slug} option names are in scope for a given set of theme
     * slugs (e.g. $job->theme_slugs from the Export Wizard's Theme Files picker),
     * or the currently active theme if none were given.
     *
     * theme_mods_{slug} rows persist in the DB for every theme a site has ever
     * activated, not just the current one — this keeps the 'theme_plugins'
     * catch-all (see filter()) from resurrecting abandoned themes' Customiser
     * settings just because they're still autoloaded.
     *
     * Includes each theme's parent (WP_Theme::get_template()) too, so a child
     * theme's export still picks up the parent's Customiser data.
     *
     * @param string[] $theme_slugs
     * @return string[] theme_mods_{slug} option names
     */
    private static function resolveActiveThemeModsKeys(array $theme_slugs): array
    {
        $slugs = !empty($theme_slugs) ? $theme_slugs : [get_stylesheet()];

        $mods = [];
        $seen = [];

        foreach ($slugs as $slug) {
            $theme = wp_get_theme($slug);
            if (!$theme->exists()) {
                continue;
            }

            foreach ([$theme->get_stylesheet(), $theme->get_template()] as $theme_slug) {
                if ($theme_slug === '' || isset($seen[$theme_slug])) {
                    continue;
                }
                $seen[$theme_slug] = true;
                $mods[] = "theme_mods_{$theme_slug}";
            }
        }

        return array_values(array_unique($mods));
    }

    /**
     * Whether $name is already accounted for by WordPress core Settings, Widgets,
     * or Divi (when active) — used by the 'theme_plugins' catch-all match so
     * those options are never double-counted regardless of which groups the
     * caller actually selected.
     */
    private static function isClaimedByCoreWidgetsOrDivi(string $name): bool
    {
        $groups_def = self::getGroups();

        foreach (['wordpress_settings', 'widgets_menus', 'user_roles'] as $slug) {
            foreach ($groups_def[$slug]['keys'] as $pattern) {
                if ($name === $pattern || strncmp($name, $pattern, strlen($pattern)) === 0) {
                    return true;
                }
            }
        }

        if (isset($groups_def['divi'])) {
            foreach ($groups_def['divi']['keys'] as $pattern) {
                if (strncmp($name, $pattern, strlen($pattern)) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Given all option names in the DB, return those that are safe to migrate.
     *
     * @param string[]  $all_names    All option_name values from wp_options.
     * @param string[]  $groups       Limit to these group slugs; empty = all groups.
     * @param string[]  $theme_slugs  Theme slug(s) to scope 'theme_plugins'' theme_mods_
     *                                to; empty = currently active theme. Ignored unless
     *                                'theme_plugins' is among $groups.
     * @param array<string,string> $autoload_map  option_name => autoload value (from
     *                                wp_options.autoload), used by 'theme_plugins' to
     *                                discover settings without guessing option names.
     * @return string[]
     */
    public static function filter(array $all_names, array $groups = [], array $theme_slugs = [], array $autoload_map = []): array
    {
        // Empty groups = user selected nothing → export nothing.
        // Callers that genuinely want all groups must pass array_keys(getGroups()) explicitly.
        if (empty($groups)) {
            return [];
        }

        $blacklist  = self::getBlacklist();
        $groups_def = self::getGroups();
        $patterns   = [];
        foreach ($groups as $slug) {
            if (isset($groups_def[$slug])) {
                $patterns = array_merge($patterns, $groups_def[$slug]['keys']);
            }
        }

        // 'theme_plugins' has no reliable way to guess every theme/plugin's own
        // option prefix from its slug — many real plugins (Contact Form 7's
        // `wpcf7`, for instance) use an abbreviation with no lexical relation to
        // their folder slug, so a guess-the-prefix approach silently misses real
        // plugins. A sentinel pattern instead matches anything WordPress itself
        // autoloads (a signal the plugin/theme author chose, not one we guess)
        // that isn't already claimed by WordPress core / Widgets / Divi, plus
        // theme_mods_ scoped to the selected/active theme(s) specifically (since
        // theme_mods_ for abandoned themes stays autoloaded indefinitely).
        $active_theme_mods = [];
        if (in_array('theme_plugins', $groups, true)) {
            $active_theme_mods = self::resolveActiveThemeModsKeys($theme_slugs);
            $patterns[] = '__theme_plugins_catchall__';
        }

        $safe = [];

        foreach ($all_names as $name) {
            // Skip transients — WP core's own are always _transient_/_site_transient_/transient_
            // prefixed, but several plugins roll their own "transient-like" cache option under
            // their own namespace instead (e.g. WPForms' _wpforms_transient_upload_htaccess_file),
            // so a substring check catches those too. No known legitimate setting name contains
            // "transient" for any other reason.
            if (strpos($name, 'transient') !== false) {
                continue;
            }

            // Skip blacklist (exact or prefix)
            $blocked = false;
            foreach ($blacklist as $bl) {
                if ($name === $bl || strncmp($name, $bl, strlen($bl)) === 0) {
                    $blocked = true;
                    break;
                }
            }
            if ($blocked) {
                continue;
            }

            // Accept if matches a pattern (exact or prefix wildcard).
            foreach ($patterns as $pattern) {
                if ($pattern === '__theme_plugins_catchall__') {
                    if (in_array($name, $active_theme_mods, true)) {
                        $safe[] = $name;
                        break;
                    }
                    $autoload = $autoload_map[$name] ?? '';
                    // 'yes'/'no' is the value WordPress has used since forever (still what
                    // most plugins write via add_option()); 'on'/'off'/'auto'/'auto-on'/
                    // 'auto-off' are the more granular values WordPress 6.6+ introduced.
                    // Both families must be checked to work regardless of the site's WP
                    // version or whether a given plugin has adopted the newer API.
                    if (in_array($autoload, ['yes', 'on', 'auto', 'auto-on'], true)
                        && !self::isClaimedByCoreWidgetsOrDivi($name)) {
                        $safe[] = $name;
                        break;
                    }
                    continue;
                }
                if ($name === $pattern || strncmp($name, $pattern, strlen($pattern)) === 0) {
                    $safe[] = $name;
                    break;
                }
            }
        }

        return array_values(array_unique($safe));
    }
}
