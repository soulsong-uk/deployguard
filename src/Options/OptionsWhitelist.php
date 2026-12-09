<?php

namespace DeployGuard\Options;

defined('ABSPATH') || exit;

/**
 * Defines which wp_options rows are safe to migrate, grouped into the
 * curated categories shown as checkboxes in the Export Wizard
 * (WordPress Settings, Widgets, Divi, User Roles & Capabilities, SCF/ACF,
 * Theme Settings, Plugin Settings). filter() is the actual
 * entry point (SqlExporter::getSafeOptionNames() calls it) —
 * getGroups()/getBlacklist() are its data, not independently useful.
 *
 * Three different discovery strategies coexist here:
 *   - Most groups (WordPress Settings, Widgets, Divi's 'et_' prefix, User
 *     Roles) are exact-name or prefix-wildcard lists in getGroups().
 *   - 'theme_settings'/'plugin_settings' are ownership-driven: PluginOptionScanner
 *     scans each active theme's/plugin's own PHP source for literal
 *     get_option()/update_option()/add_option() calls, so an option is
 *     attributed to whichever theme or plugin's own code actually references
 *     it (Tier 1 exact match) or shares a derived common-prefix namespace with
 *     one it references (Tier 2) — see PluginOptionScanner's class docblock.
 *     This works regardless of autoload, unlike the two prior approaches this
 *     project already tried and abandoned for this exact problem: guessing a
 *     plugin's option prefix from its folder slug (missed real plugins like
 *     Contact Form 7, whose option is `wpcf7`, unrelated to its
 *     `contact-form-7` folder), and a purely autoload-driven catch-all (missed
 *     any option a plugin author deliberately marked non-autoloaded —
 *     confirmed live: Booster Plus for WooCommerce stores the bulk of its
 *     ~3,800 settings this way). See CLAUDE.md for the full history.
 *   - 'plugin_settings' also carries an autoload-driven catch-all for whatever
 *     PluginOptionScanner couldn't attribute to a specific owner (leftover
 *     data from a deactivated plugin, or something the scan simply couldn't
 *     match with confidence): any option whose wp_options.autoload is
 *     'yes'/true (both legacy and WP 6.6+ granular values) that isn't already
 *     claimed by another group (isClaimedByCoreWidgetsOrDivi()) or by
 *     PluginOptionScanner. This used to be a separate 'other_settings' group
 *     with its own checkbox — folded into 'plugin_settings' because splitting
 *     "a plugin's own settings" from "settings we couldn't attribute to a
 *     plugin" was a distinction users found confusing, not useful; Theme
 *     Settings stays separate since that split serves a real purpose (large,
 *     slow-to-process theme/demo-content options can be left out of a routine
 *     content deploy without also dropping plugin settings).
 * getBlacklist() is defense-in-depth under all three strategies, excluding
 * known-non-portable rows (site-specific secrets, license/account tokens,
 * one-time migration markers) that would otherwise leak in as "settings" —
 * this is a name-based list because these are non-portable for reasons a
 * size/shape check can never detect (e.g. a secret key is small).
 * theme_mods_{slug} is handled as a further separate case
 * (resolveActiveThemeModsKeys()) since those rows stay autoloaded for every
 * theme ever activated on a site, not just the currently active one.
 *
 * A separate, deliberately NOT name-based check lives in
 * SqlExporter::exportOptions(): any option whose value is oversized or
 * unserializes to an excessive number of elements is skipped there as
 * presumed cache/catalog data, regardless of which theme or plugin produced
 * it (see Replace::estimateComplexity()) — this replaced an earlier attempt
 * at hardcoding a new getBlacklist() entry for every theme found to have
 * this shape of problem (first seen with Astra Sites/Astra Blocks, which is
 * in fact the separate Astra Sites plugin's own demo-content cache, not the
 * Astra theme's own settings — confirmed live and exactly the kind of
 * mix-up PluginOptionScanner's per-owner attribution now correctly resolves).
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
                'label'             => 'WordPress Settings',
                'short_description' => 'General, Writing, Reading, Discussion, Media, Permalinks and Privacy settings.',
                'description' => 'General, Writing, Reading, Discussion, Media, Permalinks, Connectors and Privacy — everything under the WordPress Settings menu.',
                'keys'        => [
                    // General
                    // site_logo: WordPress 5.8+ copy of the Customizer logo that
                    // overrides it when set — must travel with it (P5-M4).
                    'blogname', 'blogdescription', 'custom_logo', 'site_logo', 'site_icon', 'site_icon_url', 'header_textcolor',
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
                    'wp_random_base', // WordPress 7.2+: permalink base for random-content links
                    // Privacy
                    'wp_page_for_privacy_policy',
                ],
            ],
            'theme_settings' => [
                'label'             => 'Theme Settings',
                'short_description' => 'Your active theme\'s own settings, auto-discovered from its code.',
                'description' => 'This covers your active theme\'s settings. If you\'re using a block theme (Full Site Editing), this also includes your color/typography/spacing customizations from the Site Editor. It does not include custom fonts you uploaded through the Site Editor\'s Font Library — those need to be handled separately.'
                    . ($is_divi_active
                        ? ' Divi\'s own settings (theme options, Customiser, Custom CSS) aren\'t included here — tick the separate Divi group for those.'
                        : ''),
                'keys'        => [],
            ],
            'plugin_settings' => [
                'label'             => 'Plugin Settings',
                'short_description' => 'Your active plugins\' own settings, auto-discovered from their code.',
                'description' => 'This covers the settings for all your active plugins. It also picks up any other leftover settings that don\'t clearly belong to a theme or plugin you currently have active — for example, data left behind by a plugin you\'ve since deactivated, or anything the scan just couldn\'t confidently match to something.',
                'keys'        => [],
            ],
            'widgets_menus' => [
                'label'             => 'Widgets',
                'short_description' => 'Widget area content (menu assignments travel with Navigation Menus instead).',
                'description' => 'Widget area content. Menu location assignments (which menu is assigned to "Primary", "Footer" etc.) now travel with the Navigation Menus export instead — see the Content step above.',
                'keys'        => [
                    'sidebars_widgets',
                    'widget_',          // wildcard: all widget_* entries
                ],
            ],
            'user_roles' => [
                'label'             => 'User Roles & Capabilities',
                'short_description' => 'Role/capability definitions — overwrites the destination\'s roles entirely.',
                'description' => 'This covers what each user role is allowed to do — Administrator, Editor, Author, Contributor, Subscriber, and any custom roles a plugin added. IMPORTANT: importing this replaces the destination site\'s entire set of roles with the source site\'s version. Any custom roles or permission tweaks unique to the destination site get wiped out — there\'s no merging. This does not change which users have which role (that\'s stored separately) — only what each role is permitted to do.',
                'keys'        => [
                    $wpdb->prefix . 'user_roles',
                ],
            ],
            'divi' => [
                'label'             => 'Divi (Theme, Builder & Settings)',
                'short_description' => 'Divi theme, builder, Customiser and Theme Builder settings.',
                'description' => 'This covers all of Divi\'s own design and layout settings — things like your global colours and fonts, custom CSS code, saved module styles (presets), any Divi "Connectors" settings, and your Theme Builder layouts (the header/footer/body templates and which pages or posts they\'re assigned to). Your Theme Builder template designs also come along automatically with this group.',
                'keys'        => [
                    'et_', // wildcard: any option Divi stores under its own prefix (theme options,
                           // module presets, global colours/fonts, Theme Builder assignments, Connectors, etc.)
                ],
            ],
            'acf_config' => [
                'label'             => 'SCF/ACF (Field Groups, Post Types & Taxonomies)',
                'short_description' => 'ACF/SCF field group, post type and taxonomy definitions.',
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
        $list = [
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
            // DeployGuard's own tool-internal state (rollback snapshots, the deploy
            // change-tracker, last-backup markers, its own Settings, etc.) — never
            // portable site content, and self-referential if left out: without this,
            // PluginOptionScanner discovers option-name literals in DeployGuard's own
            // source (it doesn't exclude itself from the plugins it scans) and
            // attributes them to 'plugin_settings', which for the tracker specifically
            // creates a self-perpetuating "always changed" loop — its own write
            // invalidates the hash snapshot just taken of its pre-write value. Confirmed
            // live on mytest. Same principle already applied elsewhere (DeployGuard
            // excludes itself from WordPress's native auto-update system, never exports
            // its own tmp tables) — DeployGuard's configuration is per-site tooling
            // state, not something a dev→live deploy should ever carry across.
            'deployguard_',
            'wpmdb_',
            'updraftplus_',
            'wpforms_crypto_secret_key', // WPForms: site-specific encryption secret, never portable
            'et_divi_dynamic_css_',   // Divi: per-post generated CSS cache — regenerated automatically
            'et_divi_post_styles_',   // Divi: per-post style cache
            'et_support_center_',     // Divi: support tool data
            'et_automatic_updates_',  // Divi: license/update credentials
            'et_core_portability_',   // Divi: portability temp data
            // Elementor: same leading-underscore "private/internal state" convention
            // WordPress core itself uses (_transient_, _site_transient_) — Elementor's
            // own real user-facing settings use the elementor_ prefix (no leading
            // underscore) and are unaffected by this. Confirmed live: editing a page
            // updates _elementor_design_system_sync_css_meta's embedded timestamp on
            // every CSS re-sync, which made the "Plugin Settings changed" banner fire
            // on every page edit — a cache-touch side effect, not a real setting
            // change. _elementor_element_cache_unique_id (cache ID, regenerated
            // automatically) and _elementor_installed_time (one-time install marker,
            // same class as fresh_site/theme_switched below) are the same non-portable
            // shape, blacklisted together rather than one at a time.
            '_elementor_',
            'astra_partials_config_cache', // Astra: Customizer partial-refresh cache — regenerated automatically
            'astra_usage_',           // Astra: local telemetry opt-in flag, install timestamp, pending analytics queue
            'evo_dyn_css',            // EventON: dynamically generated CSS cache — regenerated automatically
            'evo_data_log',           // EventON: internal changelog, keyed by ever-changing timestamps — confirmed
                                      // live to false-flag "Plugin Settings changed" on every version-triggered log write
            'members_notifications',  // Members plugin: internal update/notification-check cache, embeds a
                                      // last-checked timestamp — confirmed live to keep re-triggering as "changed"
            // Paid Memberships Pro — report counters and diagnostics, never settings.
            // Confirmed live on a real PMPro+WooCommerce site: each of these is rewritten
            // with no user action, re-flagging "Plugin Settings changed" on the first page
            // load after a Change Tracking baseline reset.
            'pmpro_visits',            // hit counter, update_option() on every front-end view ('wp' hook)
            'pmpro_views',             // ditto, on 'wp_head'
            'pmpro_logins',            // ditto, on 'wp_login'
            'pmpro_library_conflicts', // re-stamped with current_time() on EVERY request (incl. wp-admin);
                                      // also stores absolute SOURCE-server filesystem paths
            'pmpro_addons_timestamp', // last add-on-list fetch time (class-pmpro-addons.php)
            'pmpro_license_check',    // license-check result cache (includes/license.php)
            'pmpro_last_known_url',   // the SOURCE site's own URL, PMPro's "has this site moved?"
                                      // marker — same class as siteurl/home above
            'pmpro_stripe_webhook_last_received_', // prefix: one last-received timestamp per webhook event type
            // Divi builder feature caches — leading-underscore internal state, so the
            // 'divi' group's own 'et_' pattern (see getGroups()) never claims them and they
            // fall through to the plugin_settings autoload catch-all instead.
            '_et_builder_',            // _et_builder_gf_feature_cache, _et_builder_da_feature_cache, _et_builder_version
            // Paid Memberships Pro — payment-gateway secrets, site-specific and never portable
            // (same class as wpforms_crypto_secret_key above). Confirmed live on a real
            // PMPro site: these are genuinely present in the plugin_settings group's
            // autoload/ownership discovery, not a hypothetical.
            'pmpro_stripe_secretkey',
            'pmpro_live_stripe_connect_secretkey',
            'pmpro_sandbox_stripe_connect_secretkey',
            'pmpro_apipassword',                    // Authorize.net API password
            'pmpro_braintree_privatekey',
            'pmpro_payflow_pwd',                     // PayPal Payflow password
            'pmpro_twocheckout_secretword',
            'pmpro_recaptcha_privatekey',
            'pmpro_restricted_files_random_string',  // used to derive protected-file URLs
            // WordPress core housekeeping — regenerated automatically or not portable settings.
            // Necessary because the 'plugin_settings' catch-all (see isClaimedByCoreWidgetsOrDivi())
            // matches anything autoloaded that isn't explicitly claimed elsewhere: many of these
            // are autoloaded too, and would otherwise leak in as "plugin settings".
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


        return array_values(array_unique($list));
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
     * activated, not just the current one — this keeps 'theme_settings'/
     * 'plugin_settings' (see filter()) from resurrecting abandoned themes'
     * Customiser settings just because they're still autoloaded.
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
     * or Divi (when active) — used by the 'plugin_settings' catch-all match so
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
     * @param string[]  $theme_slugs  Theme slug(s) to scope theme_mods_ to; empty =
     *                                currently active theme.
     * @param array<string,string> $autoload_map  option_name => autoload value (from
     *                                wp_options.autoload), used by 'plugin_settings' group's
     *                                catch-all to discover unattributed settings without
     *                                guessing names.
     * @param array<string,array{type:string,label:string,literals:string[],prefixes:string[]}> $owner_map
     *                                PluginOptionScanner::discover()'s result — used by
     *                                'theme_settings'/'plugin_settings' to attribute an
     *                                option to whichever theme/plugin's own source
     *                                actually references it, regardless of autoload.
     * @return string[]
     */
    public static function filter(array $all_names, array $groups = [], array $theme_slugs = [], array $autoload_map = [], array $owner_map = []): array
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

        $want_theme  = in_array('theme_settings', $groups, true);
        $want_plugin = in_array('plugin_settings', $groups, true);

        // Computed unconditionally (not just when $want_theme) — theme_mods_ and
        // PluginOptionScanner-owned options must never leak into the 'plugin_settings'
        // catch-all just because this particular filter() call didn't ask for
        // 'theme_settings'/'plugin_settings' too. getGroupedOptionNames() calls
        // filter() once per group in isolation, so each call needs the full picture
        // of what's already claimed, independent of which single group it's
        // currently resolving.
        $active_theme_mods = self::resolveActiveThemeModsKeys($theme_slugs);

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

            // Ordinary exact/prefix-wildcard groups (WordPress Settings, Widgets,
            // Divi, User Roles, ...).
            $matched = false;
            foreach ($patterns as $pattern) {
                if ($name === $pattern || strncmp($name, $pattern, strlen($pattern)) === 0) {
                    $safe[] = $name;
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                continue;
            }

            // Claimed by wordpress_settings/widgets_menus/user_roles/divi's own
            // pattern list even when THAT group isn't part of $groups for this call
            // — getGroupedOptionNames() calls filter() once per group in isolation,
            // so $patterns above only ever covers the group(s) actually requested.
            // Without this check, a plugin whose source code merely *reads* a core/
            // widgets/Divi option via get_option() (never actually owning it) would
            // have it wrongly claimed by ownership-attribution below. Confirmed
            // live: EventON reads blog_charset/permalink_structure/start_of_week for
            // its own logic, and all three were wrongly attributed to plugin_settings.
            if (self::isClaimedByCoreWidgetsOrDivi($name)) {
                continue;
            }

            // theme_mods_{slug} — always "claimed" by the theme, whether or not
            // 'theme_settings' was actually passed to THIS filter() call, so it
            // never leaks into the 'plugin_settings' catch-all as an unrecognized
            // autoloaded option.
            if (in_array($name, $active_theme_mods, true)) {
                if ($want_theme) {
                    $safe[] = $name;
                }
                continue;
            }

            // Ownership-based attribution (PluginOptionScanner) — likewise always
            // checked so a plugin- or theme-owned option is never miscounted as
            // 'other', regardless of which single group this call is resolving.
            $owner = PluginOptionScanner::findOwner($name, $owner_map);
            if ($owner !== null) {
                if ($owner['type'] === 'theme' && $want_theme) {
                    $safe[] = $name;
                } elseif ($owner['type'] === 'plugin' && $want_plugin) {
                    $safe[] = $name;
                }
                continue;
            }

            // Nothing claimed this option — the autoload-driven fallback, only
            // relevant when 'plugin_settings' was actually selected (this catch-all
            // used to be the separate 'other_settings' group; see class docblock).
            if ($want_plugin) {
                $autoload = $autoload_map[$name] ?? '';
                // 'yes'/'no' is the value WordPress has used since forever (still what
                // most plugins write via add_option()); 'on'/'off'/'auto'/'auto-on'/
                // 'auto-off' are the more granular values WordPress 6.6+ introduced.
                // Both families must be checked to work regardless of the site's WP
                // version or whether a given plugin has adopted the newer API.
                // isClaimedByCoreWidgetsOrDivi() no longer needs checking here —
                // the unconditional check earlier in this loop already excludes
                // anything it would catch before execution ever reaches this block.
                if (in_array($autoload, ['yes', 'on', 'auto', 'auto-on'], true)) {
                    $safe[] = $name;
                }
            }
        }

        return array_values(array_unique($safe));
    }
}
