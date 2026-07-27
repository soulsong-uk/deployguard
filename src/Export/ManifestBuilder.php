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
    public function build(ExportJob $job, ExportState $state): array
    {
        $data = $state->get() ?? [];

        if ($job->plugin_backup)      { $mode = 'plugin_backup'; }
        elseif ($job->theme_backup)  { $mode = 'theme_backup'; }
        elseif ($job->core_backup)   { $mode = 'core_backup'; }
        elseif ($job->full_backup)   { $mode = 'full_backup'; }
        else                          { $mode = 'selective'; }

        $manifest = [
            'format_version' => '1.0',
            'created_at'     => gmdate('c'),
            'mode'           => $mode,
            'source'         => [
                'site_url'       => get_site_url(),
                'home_url'       => get_home_url(),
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
            // either, not the full installed-plugins list.
            $plugins_excluded = in_array('plugins', $excluded_folders, true);

            $manifest['full_backup'] = [
                'tables'             => $data['all_tables']        ?? [],
                'include_files'      => true,
                'include_core'       => $job->include_core,
                'exclude_extensions' => $job->exclude_extensions,
                'exclude_folders'    => $job->exclude_folders,
                // slug => display Name (get_plugins() — same source
                // ExportManager::scanPluginBackup() already uses) for every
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
            $manifest['content'] = [
                'post_types'           => $job->post_types,
                'include_menus'        => $job->include_menus,
                'include_media'        => $job->include_media,
                'include_media_files'  => $job->include_media,
                'media_mode'           => $job->media_mode,
                'include_plugins'      => $job->include_plugins,
                'include_themes'       => $job->include_themes,
                'post_ids'        => $data['post_ids']       ?? [],
                'term_ids'        => $data['term_ids_to_export'] ?? [],
                'menu_locations'  => $data['menu_locations'] ?? [],
                'menu_auto_add'   => $data['menu_auto_add']  ?? [],
                'attachment_ids'  => $data['attachment_ids'] ?? [],
                // Resolved by ExportManager::tickPluginThemeFilesScan() from the actual
                // zip prefixes, not $job->plugin_slugs/theme_slugs directly — plugins has
                // no export-time picker at all (always every installed plugin), and themes
                // falls back to the active theme when nothing was explicitly checked, so
                // the raw job fields don't reliably describe what's actually in the zip.
                'plugin_slugs'    => $data['exported_plugin_slugs'] ?? [],
                'theme_slugs'     => $data['exported_theme_slugs']  ?? [],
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
        // with. Only the four modes the standalone installer actually supports
        // get one; 'selective' packages are restored via the in-wp-admin Import
        // Wizard instead and have no standalone installer.
        if ($mode !== 'selective') {
            $manifest['installer'] = [
                'secret'     => bin2hex(random_bytes(24)),
                'package_id' => bin2hex(random_bytes(16)),
            ];
        }

        return $manifest;
    }

    public function toJson(array $manifest): string
    {
        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string,string> Every installed plugin's slug (directory
     *                   name, or the filename without .php for single-file
     *                   plugins — same derivation ExportManager::scanPluginBackup()
     *                   uses) mapped to its display Name (get_plugins()'s own
     *                   'Name' header field).
     */
    private function installedPluginNames(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $names = [];
        foreach (get_plugins() as $plugin_file => $plugin_data) {
            $slug = dirname($plugin_file);
            if ($slug === '.') {
                $slug = basename($plugin_file, '.php');
            }
            $names[$slug] = $plugin_data['Name'] ?? $slug;
        }

        return $names;
    }
}
