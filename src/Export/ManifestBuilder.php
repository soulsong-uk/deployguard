<?php

namespace DeployGuard\Export;

use DeployGuard\Licensing\Tier;

defined('ABSPATH') || exit;

/**
 * Builds manifest.json — the metadata file every export ZIP carries
 * describing its mode, source site, and (for selective mode) which
 * post/term/attachment IDs and option keys it contains.
 *
 * IMPORTANT: this class's 'sql_files' entry (line ~71-79) is descriptive
 * metadata only — it does NOT control which SQL files actually get written
 * into the ZIP. That's a separate, independently-maintained list inside
 * ExportManager::tickManifest(). The two must be kept in sync by hand; a
 * past bug (termmeta.sql listed here but never added to the archive) came
 * from updating only this file and not that one. If you add a new sql_files
 * entry, update both.
 */
class ManifestBuilder
{
    public function build(ExportJob $job, ExportState $state, string $tmp_dir = ''): array
    {
        $data = $state->get() ?? [];

        if ($job->plugin_backup)      { $mode = 'plugin_backup'; }
        elseif ($job->theme_backup)  { $mode = 'theme_backup'; }
        elseif ($job->core_backup)   { $mode = 'core_backup'; }
        elseif ($job->media_backup)  { $mode = 'media_backup'; }
        elseif ($job->full_backup)   { $mode = 'full_backup'; }
        else                          { $mode = 'selective'; }

        $manifest = [
            'format_version' => '1.0',
            'created_at'     => gmdate('c'),
            'mode'           => $mode,
            'source'         => [
                'site_url'       => get_site_url(),
                'home_url'       => get_home_url(),
                // So an import onto a site that keeps uploads elsewhere can
                // move content links to its folder (UrlReplacer::uploadsPair()).
                'uploads_url'    => function_exists('wp_get_upload_dir') ? (string) (wp_get_upload_dir()['baseurl'] ?? '') : '',
                'wp_version'     => get_bloginfo('version'),
                'php_version'    => PHP_VERSION,
                'db_prefix'      => $GLOBALS['wpdb']->prefix,
                'plugin_version' => DEPLOYGUARD_VERSION,
            ],
            'is_pro'         => Tier::isPro(),
        ];

        if ($job->plugin_backup) {
            $manifest['plugin_backup'] = [
                'plugins'     => array_values($data['plugin_info'] ?? []),
                'plugins_dir' => 'plugins/',
                ...$this->pluginRepoManifestFields($job),
                'plugin_backup_version_mode' => $job->plugin_backup_version_mode,
            ];
        } elseif ($job->theme_backup) {
            $manifest['theme_backup'] = [
                'themes'     => $data['theme_info'] ?? [],
                'themes_dir' => 'themes/',
            ];
        } elseif ($job->core_backup) {
            $manifest['core_backup'] = [
                'dirs' => ['wp-admin', 'wp-includes'],
            ];
        } elseif ($job->media_backup) {
            $manifest['media_backup'] = [
                'uploads_dir' => 'uploads/',
                // Same shared include_image_sizes flag full_backup uses —
                // see that field's own docblock. No plugins_from_repo-style
                // list needed: the restore side self-detects any attachment
                // whose recorded size file isn't actually on disk, same as
                // full_backup's own thumbnail regeneration.
                'include_image_sizes' => $job->include_image_sizes,
            ];
        } elseif ($job->full_backup) {
            $excluded_folders = array_map(
                static fn(string $f): string => trim($f, '/\\ '),
                $job->exclude_folders
            );
            // "Every plugin folder gets archived" is only true when the
            // wp-content/plugins folder itself wasn't deselected in the Export
            // Wizard's folder grid (exclude_folders) — if it was, this Full
            // Backup carries zero plugin files, so the standalone installer's
            // "disable after restore" checklist must have nothing to offer
            // either, not the full installed-plugins list. Checks both forms:
            // the grid picker now emits the fuller 'wp-content/plugins' (see
            // ExportAjax::ajax_list_wp_dirs()'s own note on why), but a manual
            // custom-path entry can still be the bare 'plugins' fragment.
            $plugins_excluded = in_array('plugins', $excluded_folders, true)
                || in_array('wp-content/plugins', $excluded_folders, true);

            $manifest['full_backup'] = [
                // Tables in the package: skipped ones are gone (Settings ->
                // Advanced, Pro). Left-out and skipped tables are listed so
                // both restore paths can say this site keeps its own copies.
                'tables'             => array_values(array_diff($data['all_tables'] ?? [], $data['skipped_tables'] ?? [])),
                'excluded_tables'    => array_values((array) ($data['excluded_tables'] ?? [])),
                'skipped_tables'     => array_values((array) ($data['skipped_tables'] ?? [])),
                // Was hardcoded `true` regardless of $job->database_only — a
                // genuine "Database Only" Full Backup (ExportManager's own
                // tickFullSqlTable()/etc. already correctly skip the whole
                // file-export phase for one, see ExportJob::$database_only's
                // own docblock) still claimed to include files in its own
                // manifest. Nothing else in this codebase reads this field
                // for a functional decision (confirmed via a repo-wide
                // search) so this was purely a reporting/display bug, not a
                // restore-correctness one — but it's exactly what
                // PackageSummary::mediaCategory()'s full_backup branch relied
                // on (incorrectly assuming it, see that method's own
                // updated comment) to decide whether "All media files" ever
                // applies, which is how a DB-only package's Packages-page
                // "View Contents" popup ended up listing media (and,
                // separately, plugins — see plugin_names below) that were
                // never actually bundled. Reported live: "when I click on
                // full backup in packages, it lists plugins, files and
                // media that aren't there" after a database-only export.
                'include_files'      => !$job->database_only,
                'include_core'       => $job->include_core,
                ...$this->pluginRepoManifestFields($job),
                // "Include Image Sizes" unchecked: tells both restore paths a
                // regeneration pass is expected (see ThumbnailRegenerator) —
                // no per-attachment list needed, restore self-detects what's
                // actually missing on disk rather than trusting this blindly.
                'include_image_sizes' => $job->include_image_sizes,
                'exclude_extensions' => $job->exclude_extensions,
                'exclude_folders'    => $job->exclude_folders,
                // slug => display Name (see PluginDirs) for every
                // plugin this package actually contains. The standalone
                // installer's "disable after restore" checklist (Preflight
                // Step 2) cross-checks the source DB's active_plugins option
                // against this — active_plugins alone just reflects DB state,
                // not what this specific package contains — and uses the name
                // to display something more readable than a raw
                // 'slug/slug.php' file path.
                'plugin_names'       => $plugins_excluded ? [] : $this->installedPluginNames(),
            ];
            $manifest['sql_dir']   = 'sql/tables/';
            $manifest['files_dir'] = 'files/';
        } else {
            // Exported post IDs live in a newline-delimited file (see
            // ExportManager::tickSqlPosts()'s own docblock), not in
            // ExportState — an unbounded, ever-growing array there was
            // exactly the problem that file replaced. Read only here, at
            // the very end of the job, once every ID has been written.
            $post_ids = $tmp_dir !== '' ? array_map('intval', (new FileList($tmp_dir . '/post_ids.txt'))->slice(0, PHP_INT_MAX)) : [];
            $manifest['content'] = [
                'post_types'           => $job->post_types,
                'include_menus'        => $job->include_menus,
                'include_media'        => $job->include_media,
                'include_media_files'  => $job->include_media,
                'media_mode'           => $job->media_mode,
                'include_plugins'      => $job->include_plugins,
                // Always resolved against 'installed' (never 'latest') — see
                // ExportManager::init()'s own comment on why. Covers Tracking
                // Deploy too, indistinguishable here from a manually
                // configured Selective Deploy job.
                ...$this->pluginRepoManifestFields($job),
                'include_themes'       => $job->include_themes,
                'post_ids'        => $post_ids,
                // [post_type => [slug, ...]] for the exported posts of the selected
                // types, so the Import Wizard's analyse step can say how many of
                // them already exist on the destination (PackageReader::
                // detectConflicts(), an indexed post_name lookup) without reading
                // posts.sql. Packages made before 2026-11-15 have none: no message.
                'post_slugs'      => $this->postSlugsByType($post_ids, (array) $job->post_types),
                'term_ids'        => $data['term_ids_to_export'] ?? [],
                'menu_locations'  => $data['menu_locations'] ?? [],
                'menu_auto_add'   => $data['menu_auto_add']  ?? [],
                // ExportManager's own tick state stores this under 'att_ids'
                // (see tickMediaScan()/tickMediaBatch()) — 'attachment_ids' is
                // this manifest's own output key name, not the state's.
                'attachment_ids'  => $data['att_ids'] ?? [],
                // Resolved by ExportManager::tickPluginThemeFilesScan() from the actual
                // zip prefixes, not $job->plugin_slugs/theme_slugs directly — both fields
                // fall back (Free/wporg, or nothing explicitly checked) to broader
                // defaults ("every installed plugin", "the active theme") rather than
                // "none", so the raw job fields don't reliably describe what's
                // actually in the zip.
                'plugin_slugs'    => $data['exported_plugin_slugs'] ?? [],
                'theme_slugs'     => $data['exported_theme_slugs']  ?? [],
                // Name + version of each bundled plugin/theme, so the Import Wizard
                // can show "installed -> package" beside them (2026-11-15). Plugins
                // fetched from WordPress.org carry their version in plugins_from_repo.
                'plugins'         => !empty($data['exported_plugin_slugs']) ? ExportManager::pluginInfo($data['exported_plugin_slugs']) : [],
                'themes'          => !empty($data['exported_theme_slugs']) ? ExportManager::themeInfo($data['exported_theme_slugs']) : [],
            ];
            $manifest['sql_files'] = [
                'posts'               => 'sql/posts.sql',
                'postmeta'            => 'sql/postmeta.sql',
                'terms'               => 'sql/terms.sql',
                'term_taxonomy'       => 'sql/term_taxonomy.sql',
                'term_relationships'  => 'sql/term_relationships.sql',
                'termmeta'            => 'sql/termmeta.sql',
                'options'             => 'sql/options.sql',
            ];
            $manifest['options_keys']        = $data['options_keys']      ?? [];
            $manifest['exclude_extensions']  = $job->exclude_extensions;
            $manifest['conflict_strategy']   = 'overwrite_by_slug';
            $manifest['author_mapping']      = 'map_to_admin';
        }

        // Minted once, here, and persisted — not regenerated per download. Lets
        // the standalone installer (dg-installer) be rebuilt identically any
        // number of times from the Packages admin page for a given package, and
        // lets the installer refuse to run against a package it wasn't paired
        // with. Only the modes the standalone installer actually supports
        // (full_backup, plugin_backup, theme_backup, core_backup, media_backup)
        // get one; 'selective' packages are restored via the in-wp-admin Import
        // Wizard instead and have no standalone installer.
        if ($mode !== 'selective') {
            $manifest['installer'] = self::newInstallerIdentity();
        }

        return $manifest;
    }

    /**
     * A fresh installer secret + package identity for one package. Shared with
     * ExportManager::createSyncBackup(): automatic pre-update backups used to
     * write their own manifest without this (and without dg-installer/), so
     * the standalone installer refused them — the very backups meant for an
     * update that breaks wp-admin (audit P4-H2).
     *
     * @return array{secret:string, package_id:string, require_db_password:bool}
     */
    public static function newInstallerIdentity(): array
    {
        $installer_security = (array) get_option('deployguard_installer_security', []);
        return [
            'secret'     => bin2hex(random_bytes(24)),
            'package_id' => bin2hex(random_bytes(16)),
            // Settings → Security → "Require the database password to run
            // the installer", captured now: the installer runs where this
            // site's settings can't be read (see State::verifyAccess()).
            'require_db_password' => !empty($installer_security['require_db_password']),
        ];
    }

    public function toJson(array $manifest): string
    {
        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,string> Every installed plugin's dir slug (see PluginDirs) => display Name. */
    private function installedPluginNames(): array
    {
        $names = [];
        foreach (PluginDirs::all() as $slug => $info) {
            $names[$slug] = $info['name'];
        }
        return $names;
    }

    /**
     * Shared by every mode's manifest section that carries the "Include
     * Plugin Files" flag (full_backup, plugin_backup, Selective/Tracking
     * Deploy's 'content') — "Include Plugin Files" unchecked means
     * plugins_from_repo (slug => {version, download_url, name}) lists
     * exactly which plugin directories were left OUT of this package
     * (decided once at export init time — see
     * ExportManager::applyPluginRepoAvailability()), so the restore side
     * (standalone installer or live Import) knows what to re-download.
     * Spread into each mode's own array alongside whatever else that mode
     * additionally records (e.g. plugin_backup's own version-mode field).
     *
     * @return array{include_plugin_files: bool, plugins_from_repo: array}
     */
    private function pluginRepoManifestFields(ExportJob $job): array
    {
        return [
            'include_plugin_files' => $job->include_plugin_files,
            'plugins_from_repo'    => $job->plugins_from_repo,
        ];
    }

    /**
     * Slugs of the exported posts of the selected post types, grouped by
     * type — content.post_slugs (see build()). Looked up in batches of 500 IDs
     * (bounded query size); posts with no slug (drafts never given one) can't
     * match by slug and are left out.
     *
     * @param int[]    $post_ids
     * @param string[] $post_types
     * @return array<string, string[]>
     */
    private function postSlugsByType(array $post_ids, array $post_types): array
    {
        global $wpdb;
        $post_types = array_values(array_filter(array_map('strval', $post_types)));
        if (empty($post_ids) || empty($post_types)) {
            return [];
        }
        $slugs = [];
        foreach (array_chunk(array_map('intval', $post_ids), 500) as $batch) {
            $id_marks   = implode(',', array_fill(0, count($batch), '%d'));
            $type_marks = implode(',', array_fill(0, count($post_types), '%s'));
            // Placeholder lists are built from array_fill(); every value goes through prepare().
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_type, post_name FROM %i WHERE ID IN ($id_marks) AND post_type IN ($type_marks) AND post_name <> ''",
                array_merge([$wpdb->posts], $batch, $post_types)
            ), ARRAY_A) ?: [];
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            foreach ($rows as $row) {
                $slugs[(string) $row['post_type']][] = (string) $row['post_name'];
            }
        }
        return $slugs;
    }
}
