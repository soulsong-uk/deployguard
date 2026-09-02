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

        if (isset($manifest['plugin_backup'])) {
            $repo_map = $manifest['plugin_backup']['plugins_from_repo'] ?? [];
            foreach ($manifest['plugin_backup']['plugins'] ?? [] as $p) {
                $slug    = (string) ($p['slug'] ?? '');
                $items[] = [
                    'slug'    => $slug,
                    'name'    => $p['name'] ?? $slug,
                    'version' => $p['version'] ?? null,
                    'source'  => array_key_exists($slug, $repo_map) ? 'download' : 'bundled',
                ];
            }
        } elseif (isset($manifest['full_backup']) && array_key_exists('plugin_names', $manifest['full_backup'])) {
            // full_backup.plugin_names is slug => display Name only — no
            // version field exists at this level, don't invent one.
            $repo_map = $manifest['full_backup']['plugins_from_repo'] ?? [];
            foreach ($manifest['full_backup']['plugin_names'] as $slug => $name) {
                $items[] = [
                    'slug'    => (string) $slug,
                    'name'    => $name,
                    'version' => null,
                    'source'  => array_key_exists((string) $slug, $repo_map) ? 'download' : 'bundled',
                ];
            }
        } elseif (isset($manifest['content']) && array_key_exists('plugin_slugs', $manifest['content'])) {
            // Selective mode: content.plugin_slugs is a bare slug array
            // (resolved from actual zip prefixes, not the job's own
            // plugin_slugs field — see ManifestBuilder.php's own comment) —
            // no name/version anywhere, the slug itself is the only label.
            $repo_map = $manifest['content']['plugins_from_repo'] ?? [];
            foreach ($manifest['content']['plugin_slugs'] as $slug) {
                $slug    = (string) $slug;
                $items[] = [
                    'slug'    => $slug,
                    'name'    => $slug,
                    'version' => null,
                    'source'  => array_key_exists($slug, $repo_map) ? 'download' : 'bundled',
                ];
            }
        } else {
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

        if (isset($manifest['theme_backup'])) {
            foreach ($manifest['theme_backup']['themes'] ?? [] as $t) {
                $slug    = (string) ($t['slug'] ?? '');
                $items[] = [
                    'slug'    => $slug,
                    'name'    => $t['name'] ?? $slug,
                    'version' => $t['version'] ?? null,
                    'source'  => 'bundled',
                ];
            }
        } elseif (isset($manifest['content']) && array_key_exists('theme_slugs', $manifest['content'])) {
            foreach ($manifest['content']['theme_slugs'] as $slug) {
                $slug    = (string) $slug;
                $items[] = ['slug' => $slug, 'name' => $slug, 'version' => null, 'source' => 'bundled'];
            }
        } else {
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
     */
    private static function postsCategory(array $manifest): ?array
    {
        if (!isset($manifest['content'])) {
            return null;
        }
        $content = $manifest['content'];

        return [
            'post_count'       => count($content['post_ids'] ?? []),
            'post_types'       => array_values($content['post_types'] ?? []),
            'post_ids'         => array_values($content['post_ids'] ?? []),
            'term_count'       => count($content['term_ids'] ?? []),
            'term_ids'         => array_values($content['term_ids'] ?? []),
            'attachment_count' => count($content['attachment_ids'] ?? []),
            'attachment_ids'   => array_values($content['attachment_ids'] ?? []),
        ];
    }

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
            if ($name === false || substr($name, -1) === '/') {
                continue; // directory entry, not a real file
            }
            $prefix = strstr($name, '/', true);
            $key    = ($prefix === false ? 'other' : $prefix) . '/';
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

        return ['count' => count($keys), 'items' => $keys];
    }

    /** full_backup only — full_backup.tables is already the real table-name list. */
    private static function databaseCategory(array $manifest): ?array
    {
        if (!isset($manifest['full_backup']) || !array_key_exists('tables', $manifest['full_backup'])) {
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
        if (isset($manifest['media_backup'])) {
            return [
                'itemizable'          => false,
                'uploads_dir'         => $manifest['media_backup']['uploads_dir'] ?? 'uploads/',
                'include_image_sizes' => !empty($manifest['media_backup']['include_image_sizes']),
            ];
        }
        if (isset($manifest['full_backup'])) {
            // full_backup.include_files is always true (ManifestBuilder
            // hardcodes it) whenever this key exists at all, so its presence
            // alone is sufficient here.
            return [
                'itemizable'          => false,
                'uploads_dir'         => 'uploads/',
                'include_image_sizes' => !empty($manifest['full_backup']['include_image_sizes']),
            ];
        }

        return null;
    }
}
