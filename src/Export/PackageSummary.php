<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Turns a package's already-parsed manifest.json (see
 * DeployGuard\Import\PackageReader::read()) into a structured, per-category
 * summary for the Packages admin page's read-only "View Contents" popup —
 * the inverse operation of ManifestBuilder.
 *
 * Deliberately honest about what the manifest can and can't answer: post/
 * term/attachment IDs and settings option names are real, but the manifest
 * never records post titles, a per-ID post-type mapping, or settings-group
 * labels (that identity is discarded before the manifest is built — see
 * OptionsWhitelist::filter()) — this class surfaces counts/IDs/raw names
 * rather than inventing friendly labels the source data doesn't have.
 *
 * No WordPress-function or other DeployGuard-class dependency beyond
 * ZipArchive — kept standalone-testable via plain PHP-CLI (see
 * tests/package-summary-test.php), matching this codebase's established
 * no-PHPUnit testing convention.
 */
class PackageSummary
{
    /**
     * @return array<string, array> Keyed by category id ('plugins',
     *   'themes', 'posts', 'files', 'settings', 'database', 'media') —
     *   only categories relevant to this manifest's mode are present.
     */
    public static function build(array $manifest, string $zip_path): array
    {
        $categories = [
            'plugins'  => self::pluginsCategory($manifest),
            'themes'   => self::themesCategory($manifest),
            'posts'    => self::postsCategory($manifest),
            'files'    => self::filesCategory($zip_path),
            'settings' => self::settingsCategory($manifest),
            'database' => self::databaseCategory($manifest),
            'media'    => self::mediaCategory($manifest),
        ];

        return array_filter($categories, static function ($cat) {
            return $cat !== null;
        });
    }

    /**
     * Bundled-vs-download reduces to one check in every mode: is the slug a
     * KEY in that manifest section's plugins_from_repo map? The `?? []`
     * fallback is load-bearing — ExportManager::buildSyncManifest() (the
     * automatic Safe-Update/Reinstall backup path) never writes a
     * plugins_from_repo key at all, since those backups always bundle real
     * files; an absent key must fall through to "bundled" for every plugin,
     * not error or misreport.
     */
    private static function pluginsCategory(array $manifest): ?array
    {
        $items = [];
        // Only the selective branch below sets this — plugin_backup/
        // full_backup packages exist specifically to bundle plugins, so a
        // genuinely empty list there is still worth surfacing as-is. See
        // the empty-check just below the branches for why selective mode
        // needs different treatment.
        $selective_branch = false;

        if (isset($manifest['plugin_backup']) && is_array($manifest['plugin_backup'])) {
            $section  = $manifest['plugin_backup'];
            $repo_map = (array) ($section['plugins_from_repo'] ?? []);
            foreach ((array) ($section['plugins'] ?? []) as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $slug    = (string) ($p['slug'] ?? '');
                $items[] = [
                    'slug'    => $slug,
                    'name'    => $p['name'] ?? $slug,
                    'version' => $p['version'] ?? null,
                    'source'  => array_key_exists($slug, $repo_map) ? 'download' : 'bundled',
                ];
            }
        } elseif (
            isset($manifest['full_backup']) && is_array($manifest['full_backup'])
            && array_key_exists('plugin_names', $manifest['full_backup'])
            // plugin_names records every plugin installed on the SOURCE at
            // export time (for the standalone installer's own "disable
            // after restore" checklist, which cares about what the
            // DATABASE's active_plugins will say after a restore —
            // meaningful regardless of whether files came along) — it is
            // NOT a record of what this package's ZIP actually contains.
            // A Database Only Full Backup (include_files false) bundles no
            // plugin files at all, so showing this list here under
            // "Plugins" would misrepresent the package's real contents.
            // Confirmed live: this is exactly what a user reported seeing.
            && !empty($manifest['full_backup']['include_files'])
        ) {
            // full_backup.plugin_names is slug => display Name only — no
            // version field exists at this level, don't invent one.
            $section  = $manifest['full_backup'];
            $repo_map = (array) ($section['plugins_from_repo'] ?? []);
            foreach ((array) $section['plugin_names'] as $slug => $name) {
                $items[] = [
                    'slug'    => (string) $slug,
                    'name'    => $name,
                    'version' => null,
                    'source'  => array_key_exists((string) $slug, $repo_map) ? 'download' : 'bundled',
                ];
            }
        } elseif (isset($manifest['content']) && is_array($manifest['content']) && array_key_exists('plugin_slugs', $manifest['content'])) {
            // Selective mode: content.plugin_slugs is a bare slug array
            // resolved from actual zip prefixes (see ManifestBuilder.php's
            // own comment) — it ONLY ever lists plugins whose FILES were
            // bundled. A plugin confirmed available on WordPress.org is
            // deliberately left OUT of the zip and re-downloaded during
            // install instead (see Strings::plugin_backup_include_files_desc)
            // — that plugin exists ONLY in content.plugins_from_repo, with
            // no plugin_slugs entry at all, so iterating plugin_slugs alone
            // made it entirely invisible here. Confirmed live: a real
            // package with Duplicator fetched from wordpress.org
            // (plugins_from_repo had it, plugin_slugs was empty) showed NO
            // plugin at all in "View Contents". Union both sources instead
            // — and, since plugins_from_repo entries DO carry a real
            // name/version (unlike a bare bundled slug, which has neither),
            // use those when available rather than falling back to the slug
            // for every item unconditionally as before.
            $selective_branch = true;
            $repo_map = (array) ($manifest['content']['plugins_from_repo'] ?? []);
            $slugs = array_unique(array_merge(
                array_map('strval', (array) $manifest['content']['plugin_slugs']),
                array_map('strval', array_keys($repo_map))
            ));
            foreach ($slugs as $slug) {
                $repo_entry = is_array($repo_map[$slug] ?? null) ? $repo_map[$slug] : [];
                $items[] = [
                    'slug'    => $slug,
                    'name'    => $repo_entry['name'] ?? $slug,
                    'version' => $repo_entry['version'] ?? null,
                    'source'  => array_key_exists($slug, $repo_map) ? 'download' : 'bundled',
                ];
            }
        } else {
            return null;
        }

        // Selective mode always writes content.plugin_slugs (even as []) —
        // ManifestBuilder writes it unconditionally, so its mere presence
        // isn't evidence the user selected anything plugin-related. Reported
        // live: a Navigation Menus-only selective export showed a phantom
        // "0 plugins (0 bundled, 0 from WordPress.org)" row for exactly this
        // reason. plugin_backup/full_backup packages don't hit this branch.
        if ($selective_branch && $items === []) {
            return null;
        }

        $bundled = 0;
        foreach ($items as $item) {
            if ($item['source'] === 'bundled') {
                $bundled++;
            }
        }

        return [
            'count'          => count($items),
            'bundled_count'  => $bundled,
            'download_count' => count($items) - $bundled,
            'items'          => $items,
        ];
    }

    /**
     * Themes never have a repo-download concept anywhere in this codebase
     * (confirmed via repo-wide search — no themes_from_repo/theme_repo_
     * availability exists) — every theme entry is always 'bundled'.
     */
    private static function themesCategory(array $manifest): ?array
    {
        $items = [];
        // Only the selective branch below sets this — see pluginsCategory()'s
        // identical flag for why theme_backup keeps showing even when empty.
        $selective_branch = false;

        if (isset($manifest['theme_backup']) && is_array($manifest['theme_backup'])) {
            foreach ((array) ($manifest['theme_backup']['themes'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $slug    = (string) ($t['slug'] ?? '');
                $items[] = [
                    'slug'    => $slug,
                    'name'    => $t['name'] ?? $slug,
                    'version' => $t['version'] ?? null,
                    'source'  => 'bundled',
                ];
            }
        } elseif (isset($manifest['content']) && is_array($manifest['content']) && array_key_exists('theme_slugs', $manifest['content'])) {
            $selective_branch = true;
            foreach ((array) $manifest['content']['theme_slugs'] as $slug) {
                $slug    = (string) $slug;
                $items[] = ['slug' => $slug, 'name' => $slug, 'version' => null, 'source' => 'bundled'];
            }
        } else {
            return null;
        }

        // Same reasoning as pluginsCategory()'s identical check — selective
        // mode always writes content.theme_slugs, even as [].
        if ($selective_branch && $items === []) {
            return null;
        }

        return ['count' => count($items), 'items' => $items];
    }

    /**
     * Selective mode only. Deliberately counts/IDs only — content.post_ids
     * (real numeric IDs) and content.post_types (type names) are two
     * SEPARATE flat lists with no per-ID mapping between them anywhere in
     * the manifest, so a true "N posts, M pages" breakdown isn't derivable
     * without a ManifestBuilder schema change (recording post_ids grouped
     * by type at export time) — out of scope here. Same honesty for
     * term_ids/attachment_ids: real IDs, no titles/filenames recorded.
     *
     * include_menus/menu_location_count are carried through so the client
     * can tell a menus-only job (content.post_types === [] and
     * content.include_menus === true — ExportManager::tickSqlPosts() only
     * ever exports nav_menu_item/wp_navigation in that shape, and
     * tickSqlTerms()'s 'menu' stage only ever exports nav_menu terms) from
     * a genuine posts/pages export, and render "N navigation menus (M menu
     * items)" instead of the generic "N posts/page(s)/item(s)" + "N terms
     * (menus, categories, tags, etc.)" wording. Reported live: a Navigation
     * Menus-only selective export's "View Contents" told the user it
     * contained 104 posts and 7 taxonomy terms — every one of those rows
     * was in fact a nav_menu_item/wp_navigation post or a nav_menu term
     * (confirmed against a real exported package), just mislabeled.
     */
    private static function postsCategory(array $manifest): ?array
    {
        if (!isset($manifest['content']) || !is_array($manifest['content'])) {
            return null;
        }
        $content = $manifest['content'];

        // Each leaf list is cast to array before count()/array_values() —
        // a hand-edited or future-format manifest with a scalar where an
        // array is expected (e.g. "post_ids": 42) would otherwise throw a
        // PHP TypeError here (count()/array_values() require an array in
        // PHP 8+), turning "View Contents" into an HTML fatal error page
        // instead of a clean popup. Matches the same (array)-cast pattern
        // settingsCategory()/databaseCategory() already use.
        $post_ids       = array_values((array) ($content['post_ids'] ?? []));
        $post_types     = array_values((array) ($content['post_types'] ?? []));
        $term_ids       = array_values((array) ($content['term_ids'] ?? []));
        $attachment_ids = array_values((array) ($content['attachment_ids'] ?? []));

        return [
            'post_count'          => count($post_ids),
            'post_types'          => $post_types,
            'post_ids'            => $post_ids,
            'term_count'          => count($term_ids),
            'term_ids'            => $term_ids,
            'attachment_count'    => count($attachment_ids),
            'attachment_ids'      => $attachment_ids,
            'include_menus'       => !empty($content['include_menus']),
            'menu_location_count' => count((array) ($content['menu_locations'] ?? [])),
        ];
    }

    /**
     * dg-installer/ (the bundled standalone-restore installer,
     * ExportManager::bundleInstaller()) and manifest.json itself are present
     * in every restorable package regardless of mode — package plumbing, not
     * site content a user selected to export. Without excluding them, a
     * package with genuinely nothing else in its ZIP (a Database Only Full
     * Backup — see ManifestBuilder::build()'s own comment on
     * include_files) still showed a non-empty "Files" category (dg-installer/'s
     * own ~19 files, plus manifest.json lumped into a generic "other" bucket)
     * — confirmed live as part of the same report as the plugins/media
     * over-reporting fixed alongside this.
     */
    private const NON_CONTENT_ZIP_PREFIXES = ['dg-installer/'];

    /**
     * Independent of the manifest's own descriptive fields (ManifestBuilder's
     * own docblock warns its 'sql_files' entry can drift from what's
     * actually zipped) — this reads the REAL zip's entry list and groups by
     * top-level prefix, so it stays accurate regardless of what any manifest
     * field claims.
     */
    private static function filesCategory(string $zip_path): ?array
    {
        $scan = self::scanZipEntries($zip_path);
        if (!$scan['available'] || empty($scan['groups'])) {
            return null;
        }

        return ['count' => array_sum($scan['groups']), 'groups' => $scan['groups']];
    }

    /**
     * @return array{available: bool, groups: array<string,int>}
     */
    private static function scanZipEntries(string $zip_path): array
    {
        if (!class_exists('ZipArchive')) {
            return ['available' => false, 'groups' => []];
        }

        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return ['available' => false, 'groups' => []];
        }

        $groups = [];
        $count  = $zip->numFiles;
        for ($i = 0; $i < $count; $i++) {
            // getNameIndex() reads only the central-directory entry name —
            // never decompresses — cheap even for a package with thousands
            // of entries.
            $name = $zip->getNameIndex($i);
            if ($name === 'manifest.json') {
                continue;
            }
            if ($name === false || substr($name, -1) === '/') {
                continue; // directory entry, not a real file
            }
            $prefix = strstr($name, '/', true);
            $key    = ($prefix === false ? 'other' : $prefix) . '/';
            if (in_array($key, self::NON_CONTENT_ZIP_PREFIXES, true)) {
                continue; // package plumbing (see this class's own docblock on the constant), not site content
            }
            $groups[$key] = ($groups[$key] ?? 0) + 1;
        }
        $zip->close();

        return ['available' => true, 'groups' => $groups];
    }

    /**
     * Selective mode only — the only mode that ever writes options_keys at
     * all. Raw option_name strings; no group-name reversal is attempted
     * since the manifest genuinely doesn't retain that identity (the user's
     * group selection is consumed once by OptionsWhitelist::filter() to
     * produce this flat list, and the group membership is then discarded).
     */
    private static function settingsCategory(array $manifest): ?array
    {
        if (!array_key_exists('options_keys', $manifest)) {
            return null;
        }
        $keys = array_values((array) $manifest['options_keys']);
        // ManifestBuilder writes options_keys unconditionally in selective
        // mode, even as [] — same reasoning as pluginsCategory()/
        // themesCategory()'s selective-branch empty check.
        if ($keys === []) {
            return null;
        }

        return ['count' => count($keys), 'items' => $keys];
    }

    /** full_backup only — full_backup.tables is already the real table-name list. */
    private static function databaseCategory(array $manifest): ?array
    {
        // is_array($manifest['full_backup']) is load-bearing, not just belt-
        // and-suspenders: array_key_exists()'s second argument must itself be
        // an array — a scalar full_backup value (a hand-edited or
        // future-format manifest) would otherwise throw a PHP TypeError here
        // before ever reaching the already-defensive (array) cast below.
        if (!isset($manifest['full_backup']) || !is_array($manifest['full_backup']) || !array_key_exists('tables', $manifest['full_backup'])) {
            return null;
        }
        $tables = array_values((array) $manifest['full_backup']['tables']);

        return ['count' => count($tables), 'items' => $tables];
    }

    /**
     * media_backup and full_backup only — neither carries an attachment ID
     * list (only selective's content.attachment_ids does, covered by
     * postsCategory() instead, since that path has real IDs to show).
     * Returns an explicit itemizable:false shape so the client renders
     * "All media files" prose rather than fabricating a count.
     */
    private static function mediaCategory(array $manifest): ?array
    {
        if (isset($manifest['media_backup']) && is_array($manifest['media_backup'])) {
            return [
                'itemizable'          => false,
                'uploads_dir'         => $manifest['media_backup']['uploads_dir'] ?? 'uploads/',
                'include_image_sizes' => !empty($manifest['media_backup']['include_image_sizes']),
            ];
        }
        if (
            isset($manifest['full_backup']) && is_array($manifest['full_backup'])
            // include_files USED to be hardcoded true by ManifestBuilder
            // whenever this key existed at all, so its presence alone used
            // to be sufficient here — no longer true now that a Database
            // Only Full Backup correctly records include_files as false
            // (see ManifestBuilder::build()'s own comment). Without this
            // check, a database-only package — no media files bundled at
            // all — still claimed "All media files" here, confirmed live as
            // part of the same report as the plugins-category bug above.
            && !empty($manifest['full_backup']['include_files'])
        ) {
            return [
                'itemizable'          => false,
                'uploads_dir'         => 'uploads/',
                'include_image_sizes' => !empty($manifest['full_backup']['include_image_sizes']),
            ];
        }

        return null;
    }
}
