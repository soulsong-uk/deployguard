<?php

namespace DeployGuard\Export;

use DeployGuard\Licensing\Tier;
use DeployGuard\Options\OptionsWhitelist;
use DeployGuard\Options\PluginOptionScanner;

defined('ABSPATH') || exit;

/**
 * Tracks, per content category, when it was last included in a successful
 * Selective Deploy export — so the Export Wizard can show "what's changed
 * since then" and, on Pro, narrow the next export down to just those rows
 * instead of a whole post type / settings group. One wp_options row, no new
 * table (same storage approach as deployguard_opts_pre_import). Only
 * Selective Deploy exports call updateAfterExport() — Plugin/Theme/Core
 * Backup and Full Backup never touch this (see ExportManager::tickDone()).
 *
 * A category with no stored 'current' entry yet is treated as "everything in
 * it has changed" — a useful first-run signal rather than an error state.
 * 'previous' holds exactly one prior snapshot of 'current', giving a single
 * level of undo for an export that was built but never actually reached its
 * destination.
 *
 * Direct, uncached $wpdb queries throughout (post-modified-time diffs across
 * every exportable post type, option-value hashing, widget-shell detection)
 * — bulk cross-post-type/cross-option scans with no WP_Query/get_option()
 * equivalent that wouldn't mean one API call per row. Table names are always
 * $wpdb's own properties (never user input, passed via %i where dynamic);
 * every value goes through $wpdb->prepare().
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
class DeployTracker
{
    private const OPTION_KEY = 'deployguard_deploy_tracker';

    // Settings groups worth hash-tracking, PLUS acf_config — acf_config carries
    // no wp_options keys of its own (it only bundles ACF's post types into the
    // export, see autoBundledPostTypes()), so it's always a no-op in the
    // options-hash loops below, but it still needs to be here so resetAll()'s
    // synthetic job includes it in option_groups, which is what makes
    // updateAfterExport() actually baseline ACF's hidden post types.
    private const SETTINGS_GROUPS = ['theme_settings', 'plugin_settings', 'wordpress_settings', 'widgets_menus', 'user_roles', 'divi', 'acf_config'];

    // Same skip list wizard.php uses to decide which post types get a
    // checkbox at all — must stay in sync with templates/export/wizard.php's
    // $skip array.
    private const SKIP_POST_TYPES = [
        'attachment', 'revision', 'nav_menu_item', 'custom_css', 'user_request', 'oembed_cache', 'wp_navigation',
        'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page',
    ];

    // Defensive cap on how many changed-item rows (id/title) are returned per
    // post type — avoids a pathological payload after a mass content edit.
    // 'count' always reflects the true total even if 'items' is truncated.
    private const MAX_ITEMS_PER_TYPE = 500;

    private function getStored(): array
    {
        $value = get_option(self::OPTION_KEY, []);
        return is_array($value) ? $value : [];
    }

    private function getCurrent(): array
    {
        return $this->getStored()['current'] ?? [];
    }

    /**
     * Seeds the baseline the first time it's actually read, if activation
     * never got the chance to. Plugin::activate()'s seeding is one-shot and
     * Pro-gated (Tier::isPro() must be true AT THE MOMENT OF ACTIVATION), so
     * it's missed whenever the plugin was first activated as Free/wporg and
     * later upgraded to Pro in place — a plugin UPDATE never re-fires
     * register_activation_hook — and will be missed by every Pro install
     * once Tier::isPro() becomes license-dependent (planned per its own
     * docblock) rather than a build-time constant. Without this, the tracker
     * sits permanently at has_tracker=false: computeChanges() diffs every
     * category against timestamp 0 (reporting the ENTIRE site as changed),
     * while the Selective changes banner and the Tracking Deploy panel both
     * treat has_tracker=false as "first run" and refuse to render the
     * change list or the "Select these" button at all — so a real install
     * can look like Tracking Deploy has changes to export while Selective
     * Deploy shows nothing, indefinitely, until someone happens to find and
     * click "Reset Current Export Baseline" by hand.
     *
     * Idempotent and cheap once seeded: resetAll() always writes at least
     * the media/menu keys (see its own body), so an empty 'current' means
     * the baseline was genuinely never written, never that it was written
     * and legitimately came back empty.
     */
    private function ensureSeeded(): void
    {
        if (empty($this->getCurrent())) {
            $this->resetAll();
        }
    }

    public function hasPrevious(): bool
    {
        return !empty($this->getStored()['previous']);
    }

    /**
     * Whether the whole change-tracking feature is enabled — Pro only (like
     * Safe Update/Reinstall, its Settings → Features tab neighbors), gated
     * further by the tab's "Enable Change Tracking" checkbox. Missing option
     * = enabled, matching this project's established default-on convention
     * for background features (see templates/settings/index.php's
     * $safe_update_on/$reinstall_on) — but only once the Pro check passes.
     */
    public function isEnabled(): bool
    {
        if (!Tier::isPro()) {
            return false;
        }
        $settings = (array) get_option('deployguard_deploy_tracking', []);
        return !isset($settings['enabled']) ? true : (bool) $settings['enabled'];
    }

    /**
     * Seed every trackable category's "last exported" point to right now —
     * used on first plugin activation, when the Settings toggle is switched
     * from off to on, and by the manual "Reset Current Export Baseline"
     * button (Settings → Features and the Tracking Deploy panel): marks
     * everything currently on the site as already deployed, so nothing
     * shows as changed until something genuinely changes further. This is
     * the intended, correct behavior for that button — do not confuse this
     * with a "clear my tracking history" action; there is no such feature
     * (a category with no stored baseline is treated as "changed since
     * forever" — see this class's own top-of-file docblock — which is why
     * an actual clear would show everything as changed instead, the
     * opposite of what "Reset Current Export Baseline" is for). Unlike
     * updateAfterExport(), this always covers everything regardless of what
     * any specific export job included.
     */
    public function resetAll(): void
    {
        $job = new ExportJob();
        $job->post_types      = array_keys($this->exportablePostTypes());
        $job->include_media   = true;
        $job->include_menus   = true;
        $job->option_groups   = self::SETTINGS_GROUPS;
        $job->include_plugins = true;
        $job->include_themes  = true;
        $job->theme_slugs     = array_keys(wp_get_themes());
        $this->updateAfterExport($job);
    }

    /**
     * Diff the live site against the stored 'current' snapshot.
     *
     * @return array{
     *     has_tracker: bool, has_previous: bool,
     *     content: array<int, array{type:string,label:string,count:int,items:array<int,array{id:int,title:string}>}>,
     *     media_count: int, media_items: array<int,array{id:int,title:string}>, menu_changed: bool,
     *     settings: array<string, string[]>
     * }
     */
    public function computeChanges(): array
    {
        if (!$this->isEnabled()) {
            return ['enabled' => false];
        }

        $this->ensureSeeded();

        global $wpdb;
        $current = $this->getCurrent();

        // Comparisons below use a literal UTC datetime string (gmdate()) rather
        // than FROM_UNIXTIME(%d) — FROM_UNIXTIME() converts using MySQL's
        // *server* timezone, not UTC, while post_modified_gmt is always UTC.
        // Confirmed live: a real page edit was silently missed on a server
        // running MySQL on system timezone +08, since FROM_UNIXTIME() shifted
        // the comparison threshold 8 hours into the future. A plain string
        // comparison against a DATETIME column applies no timezone conversion,
        // so this is correct regardless of the DB server's configured timezone.
        $content = [];
        $tracked_types = [];
        foreach ($this->exportablePostTypes() as $type => $label) {
            $tracked_types[$type] = true;
            $since        = (int) ($current['content'][$type]['timestamp'] ?? 0);
            $deployed_ids = $current['content'][$type]['ids'] ?? [];
            $entry = $this->queryChangedPostsForType($type, $label, $since, $deployed_ids);
            if ($entry !== null) {
                $content[] = $entry;
            }
        }

        // Post types that never appear in exportablePostTypes() (either genuinely
        // show_ui => false, like acf-field/et_template, or deliberately excluded
        // from the manual picker because they travel bundled with an option group
        // instead, like acf-field-group) but that a real export still includes —
        // see autoBundledPostTypes(). Skips anything already covered above so a
        // type present in both (e.g. et_pb_layout, which is show_ui => true AND
        // matches Divi's et_ bundling scan) is never double-counted.
        foreach ($this->autoBundledPostTypes() as $types) {
            foreach ($types as $type) {
                if (isset($tracked_types[$type])) {
                    continue;
                }
                $tracked_types[$type] = true;
                $type_obj = get_post_type_object($type);
                $label = ($type_obj && !empty($type_obj->label)) ? $type_obj->label : $type;
                $since        = (int) ($current['content'][$type]['timestamp'] ?? 0);
                $deployed_ids = $current['content'][$type]['ids'] ?? [];
                $entry = $this->queryChangedPostsForType($type, $label, $since, $deployed_ids);
                if ($entry !== null) {
                    $content[] = $entry;
                }
            }
        }

        // post_date_gmt (creation time), not post_modified_gmt — this reports
        // genuinely NEW uploads since the last deploy, not "any attachment
        // touched" (editing an existing attachment's alt text/metadata alone
        // no longer counts). $deployed_media is media's own per-ID map,
        // mirroring $deployed_ids above for content — a related-mode export
        // (every real export path, see updateAfterExport()'s own docblock)
        // only ever ships SOME attachments, so the type-wide 'timestamp'
        // alone can't tell "already deployed" from "still new" per row.
        $media_since    = (int) ($current['media']['timestamp'] ?? 0);
        $deployed_media = $current['media']['ids'] ?? [];
        $media_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title FROM %i
             WHERE post_type = 'attachment' AND post_status != 'trash'
             AND post_date_gmt > %s",
            $wpdb->posts,
            gmdate('Y-m-d H:i:s', $media_since)
        ), ARRAY_A);
        if (!empty($media_rows) && !empty($deployed_media)) {
            // Unlike queryChangedPostsForType()'s per-ID override, no
            // timestamp comparison is needed here: this is keyed on
            // post_date_gmt (CREATION time), which never moves once an
            // attachment exists — so "already deployed" is a plain
            // set-membership test, not a "modified after" one.
            $media_rows = array_values(array_filter(
                $media_rows,
                static fn(array $r): bool => !isset($deployed_media[(int) $r['ID']])
            ));
        }
        $media_count = count($media_rows);
        $media_items = array_map(
            static fn(array $r): array => ['id' => (int) $r['ID'], 'title' => $r['post_title']],
            array_slice($media_rows, 0, self::MAX_ITEMS_PER_TYPE)
        );

        $menu_since   = (int) ($current['menu']['timestamp'] ?? 0);
        $menu_changed = (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i
             WHERE post_type = 'nav_menu_item' AND post_status != 'trash'
             AND post_modified_gmt > %s",
            $wpdb->posts,
            gmdate('Y-m-d H:i:s', $menu_since)
        ));

        $settings_changed = [];
        $exporter    = new SqlExporter();
        $groups_def  = OptionsWhitelist::getGroups();
        foreach (self::SETTINGS_GROUPS as $slug) {
            if (!isset($groups_def[$slug])) {
                continue; // e.g. 'divi'/'wordpress_settings' only exist when relevant/Pro
            }
            $names = $exporter->getGroupedOptionNames([$slug])[$slug] ?? [];
            if ($slug === 'widgets_menus') {
                $names = $this->filterOutEmptyWidgetShells($names);
            }
            if (empty($names)) {
                continue;
            }
            $stored_hashes = $current['settings'][$slug]['hashes'] ?? [];
            $changed_names = $this->diffOptionHashes($names, $stored_hashes);
            if (!empty($changed_names)) {
                $settings_changed[$slug] = $changed_names;
            }
        }

        // Which PLUGIN each changed 'plugin_settings' option belongs to (Tracking/
        // Selective Deploy's expandable per-plugin changed-settings list) — purely
        // additive display+selection data alongside $settings_changed['plugin_settings']
        // itself, which keeps its existing flat option-name-array shape so nothing
        // that already reads it (option_groups/options_keys narrowing) needs to change.
        $plugin_settings_owners = $this->pluginSettingsOwnerBreakdown($settings_changed['plugin_settings'] ?? []);

        $plugins_changed = $this->diffVersionMap($this->currentPluginVersions(), $current['plugins'] ?? []);
        $themes_changed  = $this->diffVersionMap($this->currentThemeVersions(), $current['themes'] ?? []);

        // Version-string comparison alone misses a plugin/theme whose files
        // were replaced (FTP, a manual "Upload Plugin" ZIP, anything outside
        // WordPress's own update pipeline) without its Version: header also
        // changing — a common real workflow for an actively-developed custom/
        // private plugin. Union in a second, mtime-based signal, mirroring how
        // posts/media/menus are already compared by modification time rather
        // than relying on a human-maintained version string. See
        // diffMainFileMtimes()'s own docblock for the soft-rollout guard that
        // keeps this from flagging every already-tracked plugin on upgrade.
        $plugins_changed = array_values(array_unique(array_merge(
            $plugins_changed,
            $this->diffMainFileMtimes($this->pluginMainFiles(), $current['plugin_mtimes'] ?? [])
        )));
        $themes_changed = array_values(array_unique(array_merge(
            $themes_changed,
            $this->diffMainFileMtimes($this->themeMainFiles(), $current['theme_mtimes'] ?? [])
        )));

        // Purely additive display data for the client's revealable "which
        // plugins/themes changed" list (Tracking Deploy panel) — deliberately
        // NOT folded into 'plugins'/'themes' themselves, which stay flat slug
        // arrays because export-wizard.js sends them straight through as
        // plugin_slugs/theme_slugs (gatherTrackingJob()) for the actual
        // narrowed file bundling; changing that shape would break the real
        // export, not just the display.
        $plugin_names = $this->currentPluginNames();
        $theme_names  = $this->currentThemeNames();

        return [
            'enabled'      => true,
            'has_tracker'  => !empty($current),
            'has_previous' => $this->hasPrevious(),
            'content'      => $content,
            'media_count'  => $media_count,
            'media_items'  => $media_items,
            'menu_changed' => $menu_changed,
            'settings'     => $settings_changed,
            'plugin_settings_owners' => $plugin_settings_owners,
            'plugins'      => $plugins_changed,
            'plugin_names' => array_intersect_key($plugin_names, array_flip($plugins_changed)),
            'themes'       => $themes_changed,
            'theme_names'  => array_intersect_key($theme_names, array_flip($themes_changed)),
        ];
    }

    /**
     * Groups plugin_settings' changed option names by the plugin that owns
     * them, for the Tracking/Selective Deploy "which plugin settings changed"
     * expandable list — see PluginOptionScanner's own class docblock for why
     * this is source-scan attribution, not name/prefix guessing. Anything the
     * scan can't confidently attribute to a specific plugin falls into a
     * single 'other' bucket, mirroring the same "can't identify it, put it in
     * Other" fallback OptionsWhitelist's 'plugin_settings' catch-all already
     * applies at the option-ownership level (see its class docblock) — this
     * just surfaces that same distinction in the UI instead of collapsing it.
     *
     * @param string[] $changed_names
     * @return array<int, array{key:string, label:string, option_names:string[]}>
     */
    private function pluginSettingsOwnerBreakdown(array $changed_names): array
    {
        if (empty($changed_names)) {
            return [];
        }

        $owner_map = PluginOptionScanner::discoverCached();
        $buckets   = [];

        foreach ($changed_names as $name) {
            $owner = PluginOptionScanner::findOwner($name, $owner_map);
            if ($owner !== null && $owner['type'] === 'plugin') {
                $key   = $owner['key'];
                $label = $owner['label'];
            } else {
                // Includes the (currently theoretical — see OptionsWhitelist::
                // filter()'s $want_plugin branch, which never credits a
                // 'plugin_settings'-group name to a theme owner) case of a
                // theme-type owner, so this stays correct even if that ever changes.
                $key   = 'other';
                $label = 'Other';
            }
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['key' => $key, 'label' => $label, 'option_names' => []];
            }
            $buckets[$key]['option_names'][] = $name;
        }

        // 'other' always sorts last regardless of its label; everything else
        // sorts alphabetically by display name so the list reads predictably.
        uasort($buckets, static function (array $a, array $b): int {
            if ($a['key'] === 'other') {
                return 1;
            }
            if ($b['key'] === 'other') {
                return -1;
            }
            return strcasecmp($a['label'], $b['label']);
        });

        return array_values($buckets);
    }

    /** @return array<string,string> plugin directory slug (see PluginDirs) => Version */
    private function currentPluginVersions(): array
    {
        $versions = [];
        foreach (PluginDirs::all() as $slug => $info) {
            $versions[$slug] = $info['version'];
        }
        return $versions;
    }

    /** @return array<string,string> theme stylesheet slug => Version */
    private function currentThemeVersions(): array
    {
        $versions = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $versions[$slug] = (string) $theme->get('Version');
        }
        return $versions;
    }

    /** @return array<string,string> plugin directory slug => display Name */
    private function currentPluginNames(): array
    {
        $names = [];
        foreach (PluginDirs::all() as $slug => $info) {
            $names[$slug] = $info['name'];
        }
        return $names;
    }

    /** @return array<string,string> theme stylesheet slug => display Name */
    private function currentThemeNames(): array
    {
        $names = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $names[$slug] = (string) $theme->get('Name');
        }
        return $names;
    }

    /** @return array<string,string> plugin directory slug => absolute path to its main file */
    private function pluginMainFiles(): array
    {
        $files = [];
        foreach (PluginDirs::all() as $slug => $info) {
            $files[$slug] = WP_PLUGIN_DIR . '/' . $info['file'];
        }
        return $files;
    }

    /** @return array<string,string> theme stylesheet slug => absolute path to its style.css */
    private function themeMainFiles(): array
    {
        $files = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $files[$slug] = $theme->get_stylesheet_directory() . '/style.css';
        }
        return $files;
    }

    /**
     * @param array<string,string> $main_files slug => absolute path
     * @return array<string,int> slug => filemtime() (a slug whose file can't
     *         be stat'd is simply omitted, not an error — mirrors how a
     *         missing/renamed plugin is already tolerated elsewhere in this
     *         class rather than treated as fatal).
     */
    private function currentMainFileMtimes(array $main_files): array
    {
        $mtimes = [];
        foreach ($main_files as $slug => $path) {
            $mtime = @filemtime($path);
            if ($mtime !== false) {
                $mtimes[$slug] = $mtime;
            }
        }
        return $mtimes;
    }

    /**
     * Second, file-based "did this actually change" signal alongside
     * diffVersionMap()'s version-string comparison — see computeChanges()'s
     * own call site for why version alone isn't enough.
     *
     * Deliberately skips any slug with NO stored baseline in $stored_mtimes
     * at all (as opposed to treating a missing baseline as "since forever" /
     * always changed) — a soft rollout for existing installs: every already-
     * tracked plugin/theme has no mtime baseline yet the moment this feature
     * first ships, and treating that as "changed" would flag the admin's
     * entire plugin/theme list on the very next page load. mtime-based
     * detection activates for a given slug starting from its next real
     * baseline (a completed export, or "Reset Current Export Baseline") —
     * see updateAfterExport()'s matching write side.
     *
     * @param array<string,string> $main_files    slug => absolute path (this run)
     * @param array<string,int>    $stored_mtimes slug => baseline timestamp
     * @return string[] slugs whose main file is newer than their baseline
     */
    private function diffMainFileMtimes(array $main_files, array $stored_mtimes): array
    {
        $changed = [];
        foreach ($main_files as $slug => $path) {
            if (!isset($stored_mtimes[$slug])) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime > $stored_mtimes[$slug]) {
                $changed[] = $slug;
            }
        }
        return $changed;
    }

    /**
     * A slug missing from $stored (never tracked before, i.e. newly added)
     * or present with a different version string (updated) both count as
     * "changed" — matches how a post type doesn't distinguish a new post
     * from an edited one either. The version string itself is the
     * fingerprint; no separate hashing needed for a single scalar value.
     *
     * @param array<string,string> $current
     * @param array<string,string> $stored
     * @return string[] slugs that are new or whose version differs
     */
    private function diffVersionMap(array $current, array $stored): array
    {
        $changed = [];
        foreach ($current as $slug => $version) {
            if (!isset($stored[$slug]) || $stored[$slug] !== $version) {
                $changed[] = $slug;
            }
        }
        return $changed;
    }

    /**
     * Called once, only after a Selective Deploy export finishes
     * successfully (ExportManager::tickDone()). Advances the tracking point
     * only for the categories this specific job actually included; anything
     * else keeps its prior value untouched.
     */
    /**
     * Shared by both post-type baselining loops in updateAfterExport() (the
     * main $job->post_types loop and the auto-bundled-hidden-types loop
     * right after it) so they can never drift apart on how narrowing is
     * applied. A narrowed job — every Tracking Deploy, every "Select these"
     * auto-fill (see gatherTrackingJob()/applyChangesSelection() in
     * export-wizard.js) — must only ever advance the exported IDs for a
     * type, never the whole type, or un-exported rows would silently stop
     * showing as changed on the next check.
     *
     * @param array $current      Mutated in place — $current['content'][$type].
     * @param array $narrowed_ids [type => [id, ...]], from $job->narrow_post_ids (+ page_ids).
     */
    private function baselinePostType(array &$current, string $type, array $narrowed_ids, int $now): void
    {
        if (!empty($narrowed_ids[$type])) {
            // Only the exported IDs move forward; the type's own timestamp
            // (if any) stays put, so any row NOT in this map keeps showing
            // as changed via queryChangedPostsForType()'s per-ID override check.
            $current['content'][$type]['ids'] = array_replace(
                $current['content'][$type]['ids'] ?? [],
                array_fill_keys(array_map('intval', $narrowed_ids[$type]), $now)
            );
            return;
        }
        // Un-narrowed for this type: the whole type advances, and any stale
        // per-ID overrides from an earlier narrowed export are now redundant.
        $current['content'][$type] = ['timestamp' => $now];
    }

    /**
     * Media's own per-ID baselining, called once from updateAfterExport().
     * Extracted as its own method (mirroring baselinePostType() above) so it
     * can be tested directly without needing to drive the rest of
     * updateAfterExport()'s much larger dependency surface (SqlExporter,
     * OptionsWhitelist, wp_get_themes(), PluginDirs, etc.).
     *
     * 'related' mode only exports attachments referenced by the exported
     * posts (plus any explicitly picked via $job->media_ids) — every real
     * export path hardcodes this (see gatherTrackingJob()/gatherJob() in
     * export-wizard.js) — so it must advance ONLY those specific IDs, the
     * same per-ID approach baselinePostType() uses for content: the
     * library-wide timestamp stays put, so any attachment NOT actually
     * shipped keeps correctly showing as changed. A whole-library export
     * (media_mode 'all' — resetAll()'s synthetic job, or the dedicated Media
     * Files export type) REPLACES the entry outright, discarding
     * now-redundant per-ID overrides.
     *
     * @param array $current Mutated in place — $current['media'].
     * @param int[] $exported_attachment_ids Attachment IDs actually included
     *        in the completed export's package (ExportManager::tickDone()
     *        passes $data['att_ids']) — only read when $job->media_mode is
     *        'related'. Omitted/empty for any caller that doesn't know
     *        this (resetAll()'s synthetic job, ajax_reset_deploy_baseline()'s
     *        whole-baseline reset) — harmless, since those never set
     *        media_mode to 'related' in the first place.
     */
    private function baselineMedia(array &$current, ExportJob $job, array $exported_attachment_ids, int $now): void
    {
        if (!$job->include_media) {
            return;
        }
        if ($job->media_mode !== 'related') {
            $current['media'] = ['timestamp' => $now];
            return;
        }
        $this->baselineMediaIds($current, $exported_attachment_ids, $now);
    }

    /**
     * Extracted from baselineMedia()'s 'related'-mode tail so
     * baselineAfterImport() (the import-side counterpart) can advance
     * specific attachment IDs without needing an ExportJob at all — an
     * import/restore has no such thing. Pure per-ID merge, mirroring
     * baselinePostType()'s own ['ids'] map shape.
     *
     * @param array $current Mutated in place — $current['media'].
     * @param int[] $attachment_ids Attachment IDs to advance to $now.
     */
    private function baselineMediaIds(array &$current, array $attachment_ids, int $now): void
    {
        if (empty($attachment_ids)) {
            return;
        }
        $current['media']['timestamp'] = (int) ($current['media']['timestamp'] ?? 0);
        $current['media']['ids'] = array_replace(
            $current['media']['ids'] ?? [],
            array_fill_keys(array_map('intval', $attachment_ids), $now)
        );
    }

    /**
     * @param int[] $exported_attachment_ids Attachment IDs actually included
     *        in the completed export's package (ExportManager::tickDone()
     *        passes $data['att_ids']) — forwarded to baselineMedia(), see its
     *        own docblock. Omitted/empty for any caller that doesn't know
     *        this (resetAll()'s synthetic job, ajax_reset_deploy_baseline()'s
     *        whole-baseline reset) — harmless, since those never set
     *        media_mode to 'related' in the first place.
     */
    /**
     * Fingerprints of every setting in $option_groups as they are right now
     * (name => hash). ExportManager::init() takes this when an export STARTS
     * and hands it back to updateAfterExport() when it finishes — see that
     * method's $as_of/$settings_hashes parameters.
     *
     * @param string[] $option_groups
     * @return array<string,string>
     */
    public function settingsHashesNow(array $option_groups): array
    {
        $exporter   = new SqlExporter();
        $groups_def = OptionsWhitelist::getGroups();
        $names      = [];
        foreach ($option_groups as $slug) {
            if (!in_array($slug, self::SETTINGS_GROUPS, true) || !isset($groups_def[$slug])) {
                continue;
            }
            foreach ($exporter->getGroupedOptionNames([$slug])[$slug] ?? [] as $name) {
                $names[$name] = true;
            }
        }
        return empty($names) ? [] : $this->hashOptionValues(array_map('strval', array_keys($names)));
    }

    /**
     * (continued) $as_of and $settings_hashes are the moment the export
     * STARTED and the settings fingerprints taken then (settingsHashesNow()).
     * The baseline must describe what is in the package, not the site at the
     * moment the build finished: an export can run for minutes, and a post
     * or setting saved meanwhile is not in the package. Stamping the finish
     * time marked it deployed, so it never showed as changed (audit P4-M1).
     * Anything touched after $as_of now stays "changed" — at worst something
     * that did make it into the package is offered once more. Both default
     * to "now" for the explicit reset actions (resetAll() and the Tracking
     * panel's baseline buttons), which mean exactly that.
     *
     * @param int|null                  $as_of
     * @param array<string,string>|null $settings_hashes
     */
    public function updateAfterExport(ExportJob $job, array $exported_attachment_ids = [], ?int $as_of = null, ?array $settings_hashes = null): void
    {
        $stored   = $this->getStored();
        $current  = $stored['current'] ?? [];
        $previous = $current; // whole snapshot — one level of undo

        $now = ($as_of !== null && $as_of > 0) ? min($as_of, time()) : time();

        // Mirrors the options narrowing below (and the per-slug plugin/theme
        // narrowing further down): a job narrowed to specific IDs — every
        // Tracking Deploy, every "Select these" auto-fill, and now every
        // manual per-post-type item picker selection too (see
        // gatherTrackingJob()/applyChangesSelection()/gatherJob() in
        // export-wizard.js) — must not mark the whole post type deployed,
        // or the rows left behind would silently stop showing as changed on
        // the next check.
        // Confirmed: deploying 2 of 5 changed pages previously baselined all
        // 5, making the other 3 vanish from both the Tracking panel and the
        // Selective changes banner.
        $narrowed_ids = $job->narrow_post_ids;
        if (!empty($job->page_ids)) {
            $narrowed_ids['page'] = $job->page_ids;
        }

        foreach ($job->post_types as $type) {
            $this->baselinePostType($current, $type, $narrowed_ids, $now);
        }

        // Hidden post types (Divi's et_ templates, wp_global_styles, ACF/SCF's
        // own post types) never appear in $job->post_types — they travel
        // bundled behind their triggering option group instead. Mark them too
        // whenever that group was actually part of this export, or they'd
        // stay perpetually flagged as changed even after a real export
        // genuinely included them. See autoBundledPostTypes().
        //
        // Uses the SAME baselinePostType() helper as the loop above, not a
        // separate unconditional write — a bundled type (e.g. et_pb_layout)
        // can appear in BOTH loops for the same job (explicitly selected in a
        // narrowed Tracking Deploy AND auto-bundled via its triggering option
        // group), and this loop previously always overwrote the whole type's
        // timestamp regardless, discarding the main loop's ['ids'] map for
        // that exact type. Confirmed: a Tracking Deploy narrowed to some-but-
        // not-all changed Divi Library items, with the Divi settings group
        // also ticked, silently marked every un-exported item as deployed.
        foreach ($this->autoBundledPostTypes() as $group_slug => $types) {
            if (!in_array($group_slug, $job->option_groups, true)) {
                continue;
            }
            foreach ($types as $type) {
                $this->baselinePostType($current, $type, $narrowed_ids, $now);
            }
        }

        $this->baselineMedia($current, $job, $exported_attachment_ids, $now);

        if ($job->include_menus) {
            $current['menu'] = ['timestamp' => $now];
        }

        if (!empty($job->option_groups)) {
            // Tracking Deploy's "Select these" auto-fill narrows a ticked
            // group's export down to only the option names its hash-diff
            // flagged as changed (see ExportManager::tickSqlOptions() reading
            // $job->options_keys) — a manually-ticked full Selective Deploy
            // export leaves options_keys empty and exports every name in the
            // group. When narrowed, only merge in fresh hashes for the names
            // actually exported; leave every other name's stored hash alone
            // so it keeps showing as changed on the next check instead of
            // being silently marked "deployed" for data that never actually
            // left this site. Mirrors the per-slug narrowing Themes already
            // does a few lines below for the same reason. See
            // baselineSettings()'s own docblock for the extracted body.
            $this->baselineSettings(
                $current,
                $job->option_groups,
                !empty($job->options_keys) ? array_flip($job->options_keys) : null,
                $now,
                $settings_hashes
            );
        }

        // Plugins DO have a per-slug picker (job->plugin_slugs, see
        // PluginDirs) — only advance the specific plugins actually included,
        // same reasoning as Themes just below: Free/wporg and a manually-
        // checked-all Selective Deploy populate plugin_slugs with every
        // installed plugin anyway (see ExportAjax::jobFromPost()), so this
        // still resets everything in the common case. An empty plugin_slugs
        // (e.g. resetAll()'s synthetic job, which sets include_plugins but
        // never touches plugin_slugs) falls back to the old all-or-nothing
        // behaviour, matching resetAll()'s "always covers everything" intent.
        if ($job->include_plugins) {
            $all_plugin_versions = $this->currentPluginVersions();
            // Baselined alongside the version map (same narrowing) — see
            // diffMainFileMtimes()'s docblock for what this activates.
            // Capped at $now (the export's start): a main file replaced while
            // the export ran must still read as newer than its baseline.
            $all_plugin_mtimes = $this->capMtimes($this->currentMainFileMtimes($this->pluginMainFiles()), $now);
            if (!empty($job->plugin_slugs)) {
                $this->baselineSlugVersions($current, 'plugins', 'plugin_mtimes', $all_plugin_versions, $all_plugin_mtimes, $job->plugin_slugs);
            } else {
                // Empty plugin_slugs (resetAll()'s synthetic job, which sets
                // include_plugins but never touches plugin_slugs) falls back
                // to the old all-or-nothing behaviour — deliberately NOT
                // moved into baselineSlugVersions() itself: that helper is
                // also used by baselineAfterImport() (the import side), which
                // must NEVER take this "baseline everything installed"
                // fallback — an import only ever knows about the specific
                // plugins it actually restored.
                $current['plugins']       = $all_plugin_versions;
                $current['plugin_mtimes'] = $all_plugin_mtimes;
            }
        }

        // Themes DO have a per-slug picker (job->theme_slugs) — only advance
        // the specific themes actually included, so one whose files weren't
        // in this export doesn't get silently marked "deployed" anyway.
        if ($job->include_themes && !empty($job->theme_slugs)) {
            $this->baselineSlugVersions(
                $current, 'themes', 'theme_mtimes',
                $this->currentThemeVersions(),
                $this->capMtimes($this->currentMainFileMtimes($this->themeMainFiles()), $now),
                $job->theme_slugs
            );
        }

        update_option(self::OPTION_KEY, ['current' => $current, 'previous' => $previous], false);
    }

    /**
     * @param array<string,int> $mtimes
     * @return array<string,int> each value no later than $cap
     */
    private function capMtimes(array $mtimes, int $cap): array
    {
        return array_map(static fn(int $m): int => min($m, $cap), $mtimes);
    }

    /**
     * Extracted from updateAfterExport()'s settings-hashing block so
     * baselineAfterImport() can reuse the exact same group-resolution/
     * hashing logic for a specific set of option names an import just wrote
     * — see that method's own call site above for the narrowed-vs-whole-group
     * decision this takes as a parameter rather than deriving from a job.
     *
     * @param string[]                  $option_groups  Group slugs to resolve (self::SETTINGS_GROUPS for baselineAfterImport()'s
     *                                                   purposes, since an import never knows which GROUP an option belongs to
     *                                                   up front — only its exact name, filtered via $narrowed_names below).
     * @param array<string,mixed>|null  $narrowed_names name => anything (array_flip'd); null = whole group advances
     */
    private function baselineSettings(array &$current, array $option_groups, ?array $narrowed_names, int $now, ?array $known_hashes = null): void
    {
        $exporter   = new SqlExporter();
        $groups_def = OptionsWhitelist::getGroups();

        foreach ($option_groups as $slug) {
            if (!in_array($slug, self::SETTINGS_GROUPS, true) || !isset($groups_def[$slug])) {
                continue; // same existence guard computeChanges() applies — e.g. 'divi'/'wordpress_settings' only exist when relevant/Pro
            }
            $names = $exporter->getGroupedOptionNames([$slug])[$slug] ?? [];
            if ($slug === 'widgets_menus') {
                $names = $this->filterOutEmptyWidgetShells($names);
            }
            if ($narrowed_names !== null) {
                $names = array_values(array_filter($names, static fn(string $n): bool => isset($narrowed_names[$n])));
            }
            if (empty($names)) {
                continue;
            }
            // $known_hashes (taken when the export started) wins over a fresh
            // read. A name it doesn't have (a setting created since) gets no
            // hash at all, so it keeps showing as changed.
            $new_hashes = $known_hashes !== null
                ? array_intersect_key($known_hashes, array_flip($names))
                : $this->hashOptionValues($names);
            if ($known_hashes !== null && empty($new_hashes)) {
                continue;
            }
            $current['settings'][$slug] = [
                'timestamp' => $now,
                'hashes'    => $narrowed_names !== null
                    ? array_merge($current['settings'][$slug]['hashes'] ?? [], $new_hashes)
                    : $new_hashes,
            ];
        }
    }

    /**
     * Import-side counterpart of updateAfterExport() — marks content THIS SITE
     * just received via an import/restore as already at baseline, so it doesn't
     * immediately show as "changed" on this site's own next Tracking Deploy
     * check (raw REPLACE INTO merges copy the SOURCE's post_modified_gmt/
     * post_date_gmt verbatim, so without this, freshly-imported rows are
     * indistinguishable from a genuine local edit). Always per-ID/per-name,
     * NEVER whole-category — an import must never mark content this site didn't
     * actually receive as baseline, since that could hide real un-deployed local
     * changes. Does NOT touch the 'previous' snapshot slot (that belongs
     * exclusively to the export-undo flow, ExportAjax::ajax_undo_last_update())
     * — an import landing between an export and its own undo click must not
     * destroy that snapshot. Deliberately not wired to import rollback either:
     * 'previous' is a single un-namespaced slot already owned by export, the
     * cost of NOT rolling back is only a false negative (a genuinely-changed row
     * stays hidden until next edited) rather than a false positive, and
     * deployguard_* options are excluded from every selective export/rollback
     * snapshot anyway (see OptionsWhitelist's deployguard_ prefix blacklist) so
     * this option is never part of what a rollback restores in the first place.
     *
     * @param array{
     *   post_ids_by_type?: array<string,int[]>,  // DESTINATION post IDs (post-id_remap), attachment/nav_menu_item/wp_navigation/revision already excluded
     *   media_ids?: int[],                       // DESTINATION attachment IDs
     *   menu?: bool,
     *   option_names?: string[],                 // exact option names actually written (manifest.options_keys)
     *   plugin_slugs?: string[],                 // bundled files ∪ WordPress.org-downloaded, already narrowed to what was actually restored
     *   theme_slugs?: string[]
     * } $imported
     */
    public function baselineAfterImport(array $imported): void
    {
        $post_ids_by_type = $imported['post_ids_by_type'] ?? [];
        $media_ids        = $imported['media_ids'] ?? [];
        $menu             = !empty($imported['menu']);
        $option_names     = $imported['option_names'] ?? [];
        $plugin_slugs     = $imported['plugin_slugs'] ?? [];
        $theme_slugs      = $imported['theme_slugs'] ?? [];

        if (
            empty($post_ids_by_type) && empty($media_ids) && !$menu
            && empty($option_names) && empty($plugin_slugs) && empty($theme_slugs)
        ) {
            return; // nothing this import actually touched — write nothing, leave 'previous' alone
        }

        $stored  = $this->getStored();
        $current = $stored['current'] ?? [];
        $now     = time();

        foreach ($post_ids_by_type as $type => $ids) {
            if (empty($ids)) {
                continue;
            }
            // Always the whole map, never just [$type => $ids] — baselinePostType()
            // indexes $narrowed_ids[$type] internally, and passing only this one
            // type's slice would still work the same way here, but passing the
            // whole map keeps this call shape identical to updateAfterExport()'s
            // own loop above, which is what guarantees this always takes the
            // narrowed/per-ID branch, never the whole-type-advance one.
            $this->baselinePostType($current, (string) $type, $post_ids_by_type, $now);
        }

        $this->baselineMediaIds($current, $media_ids, $now);

        if ($menu) {
            $current['menu'] = ['timestamp' => $now];
        }

        if (!empty($option_names)) {
            // Unlike updateAfterExport(), which already knows which GROUP(s) a
            // job touched, an import only knows exact option NAMES (manifest.
            // options_keys) — so every settings group is offered to
            // baselineSettings() and its own $narrowed_names filter does the
            // real work of only matching names this import actually wrote.
            $this->baselineSettings($current, self::SETTINGS_GROUPS, array_flip($option_names), $now);
        }

        if (!empty($plugin_slugs)) {
            $this->baselineSlugVersions(
                $current, 'plugins', 'plugin_mtimes',
                $this->currentPluginVersions(),
                $this->currentMainFileMtimes($this->pluginMainFiles()),
                $plugin_slugs
            );
        }

        if (!empty($theme_slugs)) {
            $this->baselineSlugVersions(
                $current, 'themes', 'theme_mtimes',
                $this->currentThemeVersions(),
                $this->currentMainFileMtimes($this->themeMainFiles()),
                $theme_slugs
            );
        }

        // 'previous' is explicitly PRESERVED, never set to $current — unlike
        // updateAfterExport()/resetAll(), which intentionally do that for
        // their own single-level export-undo feature.
        update_option(self::OPTION_KEY, ['current' => $current, 'previous' => $stored['previous'] ?? []], false);
    }

    /**
     * Shared by updateAfterExport()'s per-slug plugin/theme baselining (when
     * narrowed to specific slugs) and baselineAfterImport()'s equivalent —
     * both only ever advance the SPECIFIC slugs given, never "everything
     * installed" (that whole-fallback behaviour is export/resetAll()-only
     * and deliberately stays inline in updateAfterExport(), not here — an
     * import must never take it).
     *
     * @param array<string,string> $all_versions slug => current version string
     * @param array<string,int>    $all_mtimes   slug => current main-file mtime
     * @param string[]             $slugs        slugs to advance
     */
    private function baselineSlugVersions(
        array &$current,
        string $versions_key,
        string $mtimes_key,
        array $all_versions,
        array $all_mtimes,
        array $slugs
    ): void {
        $current[$versions_key] = $current[$versions_key] ?? [];
        $current[$mtimes_key]   = $current[$mtimes_key] ?? [];
        foreach ($slugs as $slug) {
            if (isset($all_versions[$slug])) {
                $current[$versions_key][$slug] = $all_versions[$slug];
            }
            if (isset($all_mtimes[$slug])) {
                $current[$mtimes_key][$slug] = $all_mtimes[$slug];
            }
        }
    }

    /**
     * Restore the prior snapshot (one level only) — for an export that was
     * built but never actually reached its destination.
     */
    public function undoLastUpdate(): bool
    {
        $stored = $this->getStored();
        if (empty($stored['previous'])) {
            return false;
        }
        update_option(self::OPTION_KEY, ['current' => $stored['previous'], 'previous' => []], false);
        return true;
    }

    /**
     * Drops widget_{id_base} option names that represent a widget *type*
     * WordPress has registered but that has zero real instances placed
     * anywhere — their value is always exactly {'_multiwidget' => 1}, no
     * numbered instance keys. WordPress creates this shell automatically the
     * moment a plugin registers a new widget class (e.g. a plugin's widgets
     * only become available once a related post type/feature is used for
     * the first time) — confirmed live: creating an EventON event registered
     * five empty widget_evcalwidget* shells, which the tracker flagged as
     * "Widgets changed" even though no widget area was actually touched.
     * sidebars_widgets itself (the actual placement data) is never touched
     * by this filter — only widget_{id_base} entries are inspected.
     *
     * @param string[] $names
     * @return string[]
     */
    private function filterOutEmptyWidgetShells(array $names): array
    {
        $widget_names = array_values(array_filter(
            $names,
            static fn(string $n): bool => $n !== 'sidebars_widgets' && strncmp($n, 'widget_', 7) === 0
        ));
        if (empty($widget_names)) {
            return $names;
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($widget_names), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM %i WHERE option_name IN ({$placeholders})",
            array_merge([$wpdb->options], $widget_names)
        ), ARRAY_A);

        $empty_shells = [];
        foreach ($rows as $row) {
            $value = maybe_unserialize($row['option_value']);
            if (is_array($value) && array_keys($value) === ['_multiwidget']) {
                $empty_shells[$row['option_name']] = true;
            }
        }

        if (empty($empty_shells)) {
            return $names;
        }

        return array_values(array_filter($names, static fn(string $n): bool => !isset($empty_shells[$n])));
    }

    /**
     * @param string[] $names
     * @return array<string,string> option_name => md5(option_value)
     */
    private function hashOptionValues(array $names): array
    {
        global $wpdb;
        $hashes = [];
        foreach (array_chunk($names, 300) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, option_value FROM %i WHERE option_name IN ({$placeholders})",
                array_merge([$wpdb->options], $chunk)
            ), ARRAY_A);
            foreach ($rows as $row) {
                $hashes[$row['option_name']] = md5($row['option_value']);
            }
        }
        return $hashes;
    }

    /**
     * @param string[]             $names
     * @param array<string,string> $stored_hashes
     * @return string[] names that are new since the snapshot or whose value differs
     */
    private function diffOptionHashes(array $names, array $stored_hashes): array
    {
        $current_hashes = $this->hashOptionValues($names);
        $changed = [];
        foreach ($current_hashes as $name => $hash) {
            if (!isset($stored_hashes[$name]) || $stored_hashes[$name] !== $hash) {
                $changed[] = $name;
            }
        }
        return $changed;
    }

    /** @return array<string,string> post_type => label */
    private function exportablePostTypes(): array
    {
        $types  = get_post_types(['show_ui' => true], 'objects');
        $result = [];
        foreach ($types as $type) {
            if (in_array($type->name, self::SKIP_POST_TYPES, true)) {
                continue;
            }
            $result[$type->name] = $type->label;
        }
        return $result;
    }

    /**
     * Runs the "anything of this type modified since $since" query and
     * builds the content[] entry shape — shared by exportablePostTypes()'s
     * main loop and autoBundledPostTypes()'s hidden-type loop below, so both
     * stay in sync (same status filter, same UTC-safe comparison, same
     * MAX_ITEMS_PER_TYPE cap).
     *
     * @param array<int,int> $deployed_ids post ID => the timestamp it was
     *        last specifically included in (via a narrowed export — see
     *        updateAfterExport()'s $narrowed_ids handling). A row whose ID
     *        has an entry here is additionally required to have been
     *        modified AFTER that timestamp, not just after $since — $since
     *        alone is the type-wide floor and stays 0 (or old) for any post
     *        that's never been individually deployed.
     */
    private function queryChangedPostsForType(string $type, string $label, int $since, array $deployed_ids = []): ?array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_modified_gmt FROM %i
             WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft')
             AND post_modified_gmt > %s",
            $wpdb->posts,
            $type,
            gmdate('Y-m-d H:i:s', $since)
        ), ARRAY_A);

        if (!empty($rows) && !empty($deployed_ids)) {
            // Same literal-string comparison convention as the query above
            // (see this method's own UTC-safety note above computeChanges()'s
            // main loop) — never strtotime()/FROM_UNIXTIME() here either.
            $rows = array_values(array_filter($rows, static function (array $r) use ($deployed_ids): bool {
                $id = (int) $r['ID'];
                if (!isset($deployed_ids[$id])) {
                    return true;
                }
                return $r['post_modified_gmt'] > gmdate('Y-m-d H:i:s', $deployed_ids[$id]);
            }));
        }

        if (empty($rows)) {
            return null;
        }

        return [
            'type'  => $type,
            'label' => $label,
            'count' => count($rows),
            'items' => array_map(
                static fn(array $r): array => ['id' => (int) $r['ID'], 'title' => $r['post_title']],
                array_slice($rows, 0, self::MAX_ITEMS_PER_TYPE)
            ),
        ];
    }

    /**
     * Post types that never appear (or are deliberately excluded from)
     * exportablePostTypes()'s show_ui => true picker list, but that a real
     * Selective Deploy export still includes automatically once a specific
     * option group is ticked — mirrors ExportManager's own
     * resolveDiviTemplatePostTypes()/resolveGlobalStylesPostType()/
     * resolveAcfConfigPostTypes() exactly, so this list can never drift from
     * what actually gets exported. Keyed by the option group slug that
     * triggers their inclusion — used both to decide what to diff
     * (computeChanges()) and, given a completed job's own option_groups,
     * what to mark as freshly baselined (updateAfterExport()).
     *
     * Confirmed live: an SCF/ACF field group was created and never showed as
     * changed — acf-field-group is registered show_ui => true but is
     * deliberately hidden from the manual Post Types picker (see wizard.php's
     * own $skip list) since it travels bundled behind "SCF/ACF" instead; that
     * exclusion also meant DeployTracker never looked at it at all.
     *
     * @return array<string,string[]> option group slug => post type names
     */
    private function autoBundledPostTypes(): array
    {
        $map = [];

        // Divi's et_-prefixed template/library types — dynamically discovered,
        // not a fixed list, matching resolveDiviTemplatePostTypes() exactly,
        // including its et_builder_load_library() call: Divi only registers
        // its classic Library post type (et_pb_layout) on a handful of
        // specific wp-admin pages, deliberately skipped on admin-ajax.php/
        // admin-post.php requests — both of which are exactly how this method
        // gets called (Settings → Features's reset button, the Tracking
        // Deploy AJAX reset, and activation). Without this, et_pb_layout
        // would silently vanish from tracking on those requests while still
        // being diffed on the admin.php page load that renders the panel,
        // making it look permanently "changed" no matter how many times the
        // baseline is reset.
        if (function_exists('et_builder_load_library')) {
            et_builder_load_library();
        }
        $et_types = array_values(array_filter(
            get_post_types(),
            static fn(string $pt): bool => strncmp($pt, 'et_', 3) === 0
        ));
        if (!empty($et_types)) {
            $map['divi'] = $et_types;
        }

        // wp_global_styles (block theme Site Editor styles) — bundled via
        // theme_settings, matching resolveGlobalStylesPostType() exactly.
        if (post_type_exists('wp_global_styles')) {
            $map['theme_settings'] = ['wp_global_styles'];
        }

        // ACF/SCF's own post types — bundled via acf_config, matching
        // resolveAcfConfigPostTypes() exactly (including the ACF PRO-only
        // guards for acf-post-type/acf-taxonomy/acf-ui-options-page).
        $acf_types = array_values(array_filter([
            post_type_exists('acf-field-group')     ? 'acf-field-group'     : null,
            post_type_exists('acf-field')            ? 'acf-field'          : null,
            post_type_exists('acf-post-type')        ? 'acf-post-type'      : null,
            post_type_exists('acf-taxonomy')         ? 'acf-taxonomy'       : null,
            post_type_exists('acf-ui-options-page')  ? 'acf-ui-options-page' : null,
        ]));
        if (!empty($acf_types)) {
            $map['acf_config'] = $acf_types;
        }

        return $map;
    }
}
