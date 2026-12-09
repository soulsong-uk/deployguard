<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

use DeployGuard\Sql\SelectiveQueryBuilder;
use DeployGuard\Sql\ChunkedWriter;
use DeployGuard\Sql\TableHelper;
use DeployGuard\Options\OptionsWhitelist;
use DeployGuard\Options\PluginOptionScanner;
use DeployGuard\Import\TableSwapper;
use DeployGuard\Replace\Replace;

/**
 * Writes the selective-mode SQL files (posts, postmeta, terms, term_taxonomy,
 * term_relationships, termmeta, options) that ExportManager's tick loop
 * assembles into the export ZIP. Each export*() method is chunked and
 * resumable across AJAX ticks (CHUNK_SIZE rows per call, an offset carried
 * in ExportState) and, following the same pattern throughout, returns early
 * without touching the output file at all when given an empty ID list —
 * callers relying on the file's mere existence (not just its contents) must
 * account for that (see ExportManager::tickManifest()'s "posts.sql must
 * always exist" special-case, and the bug this same gap caused for termmeta.sql
 * — a file the manifest listed but that was never actually written).
 * Full-backup mode (whole-table SQL dumps) is handled separately by
 * TableSwapper/ChunkedWriter, not by this class.
 *
 * Writes each chunk's INSERT statements directly via fopen()/fwrite()/fclose()
 * rather than WP_Filesystem's put_contents() (whole-string only — buffering an
 * entire exported table in PHP memory defeats the point of chunking a
 * potentially multi-GB export) or $wpdb->prepare()'s %i placeholder (the table
 * names here are written as literal INSERT-statement *text* into a .sql file
 * for later import, never executed via $wpdb, so %i doesn't apply — table
 * identifiers are already correctly quoted via TableHelper::backquote(),
 * which doubles embedded backticks). Suppressed file-wide since this reasoning
 * applies uniformly to every query/write in the class — see also ChunkedWriter,
 * whose docblock documents the same borrowed-from-Duplicator pattern. The
 * same file-wide scope also covers DirectDatabaseQuery/InterpolatedNotPrepared
 * (chunked SELECTs against arbitrary tables have no WP_Query equivalent) and
 * the two WP_DEBUG-gated error_log() calls (genuine chunk-write-failure
 * logging for an export tool, not debug chatter).
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.PHP.DevelopmentFunctions.error_log_error_log
class SqlExporter
{
    const CHUNK_SIZE = 2000;

    // exportOptions()'s own, much smaller per-tick page size — wp_options rows
    // can individually be up to MAX_OPTION_VALUE_BYTES (64 KB) each, far larger
    // than a typical postmeta/termmeta row, so CHUNK_SIZE's 2000 would risk a
    // multi-megabyte single tick on a site with many large autoloaded options.
    const OPTIONS_CHUNK_SIZE = 100;

    // Caps how many IDs go into a single WHERE ... IN (...) clause anywhere
    // exported post IDs fan out into a dependent query (postmeta,
    // term_relationships, the content-term discovery query, related-media
    // lookups). A large site's exported post count is unbounded, and a
    // single query listing every one of them as a placeholder risks
    // exceeding either $wpdb->prepare()'s own practical limits or MySQL's
    // max_allowed_packet — see this constant's callers in ExportManager.php
    // for the batching loops built around it.
    const ID_BATCH_SIZE = 500;

    // exportTableChunk()'s default per-tick wall-clock budget. Named so
    // ExportManager can pass it through ServerLimits::tickBudget() rather
    // than repeating the literal 5.0 at the call site.
    const CHUNK_MAX_SECONDS = 5.0;

    // Options rows above this size are skipped on export. SqlImporter reads its
    // source SQL file line-by-line and only checks its own 512KB chunk boundary
    // (SqlImporter::CHUNK_BYTES) *between* lines — a single oversized serialized
    // value (almost always a cache/log blob, never a genuine "setting") can blow
    // straight through that boundary in one line and stall the import tick well
    // past PHP's execution time limit. Keeping this well under CHUNK_BYTES leaves
    // headroom for SQL-escaping expansion of the raw value.
    // Confirmed on a real site: a 128,778-byte "WP Installer" demo-import state
    // blob (now separately blacklisted by name in OptionsWhitelist) slipped past
    // the previous 131072 (128KB) cap by ~2.3KB and still caused an import stall —
    // lowered well below that observed failure point for real safety margin, since
    // genuine hand-configured settings are essentially never anywhere near this size.
    const MAX_OPTION_VALUE_BYTES = 65536; // 64 KB

    // Companion to MAX_OPTION_VALUE_BYTES, catching the other half of the same
    // problem: cost of processing a serialized value on import (recursive
    // unserialize/replace/reserialize in UrlReplacer::replace()) scales with its
    // ELEMENT COUNT / nesting depth, not its raw byte size — a compact-but-deeply-
    // nested value can pass the byte cap and still be expensive. Replace::estimateComplexity()
    // gives a cheap, name-agnostic proxy for that element count; any option above
    // this threshold is presumed cache/catalog data and skipped, regardless of which
    // theme or plugin produced it. Calibrated against a real multi-plugin export:
    // legitimate large settings (e.g. Yoast's wpseo_titles, ~14KB/477) sit well
    // below this, while Starter Templates/Astra Blocks' cached remote demo-site
    // catalog (the first real repro of this exact stall, one row alone reaching
    // ~2,650) sits well above it.
    const MAX_OPTION_COMPLEXITY = 700;

    private SelectiveQueryBuilder $qb;
    private ChunkedWriter         $writer;
    private TableHelper           $helper;

    public function __construct()
    {
        \DeployGuard\Sql\SqlMode::ensureBackslashEscapes();
        $this->helper = new TableHelper();
        $this->writer = new ChunkedWriter($this->helper);
        $this->qb     = new SelectiveQueryBuilder();
    }

    /**
     * Export wp_posts for the given post types into a temp SQL file.
     * Returns [ 'row_count' => int, 'post_ids' => int[], 'done' => bool ].
     *
     * @param string[]             $post_types
     * @param array<string,int[]>  $post_ids_by_type  Pro only: see SelectiveQueryBuilder::postsQuery().
     */
    public function exportPosts(array $post_types, int $offset, string $tmp_path, array $post_ids_by_type = [], ?int $after_id = null): array
    {
        global $wpdb;

        $handle = $this->openHandle($tmp_path);
        if (!$handle) {
            return ['error' => 'Cannot open temp file: ' . $tmp_path];
        }

        // Still create (touch) the tmp file even with no post types selected —
        // ImportManager::tickSql() treats a missing posts.sql as a sign of a
        // corrupt package/failed extraction (it's the one file always expected
        // to exist, even empty), so an empty file here is what makes an
        // options/widgets-only export importable rather than rejected. Handled
        // here rather than inside writeChunk() since no other export*() method
        // has this "must exist even when empty" requirement.
        if (empty($post_types)) {
            fclose($handle);
            return ['row_count' => 0, 'post_ids' => [], 'done' => true, 'total' => 0];
        }
        fclose($handle);

        $sql    = $this->qb->postsQuery($post_types, $offset, self::CHUNK_SIZE, $post_ids_by_type, $after_id);
        $result = $this->writeChunk('posts', $sql, $tmp_path);
        if (isset($result['error'])) {
            return $result;
        }

        $post_ids = array_map(static fn(array $row): int => (int) $row['ID'], $result['rows']);
        $total    = (int) $wpdb->get_var($this->qb->postsCountQuery($post_types, $post_ids_by_type));

        return [
            'row_count' => $result['count'],
            'post_ids'  => $post_ids,
            'done'      => $this->pageDone($after_id, $offset, (int) $result['count'], self::CHUNK_SIZE, $total),
            'total'     => $total,
            'last_id'   => $this->lastId($result['rows'], 'ID', $after_id),
        ];
    }

    /**
     * Export wp_postmeta for specific post IDs.
     */
    public function exportPostmeta(array $post_ids, int $offset, string $tmp_path, ?int $after_id = null): array
    {
        return $this->exportMetaByIds('postmeta', 'post_id', $post_ids, $offset, $tmp_path, [$this->qb, 'postmetaQuery'], $after_id);
    }

    /**
     * Export wp_termmeta for specific term IDs.
     */
    public function exportTermMeta(array $term_ids, int $offset, string $tmp_path, ?int $after_id = null): array
    {
        return $this->exportMetaByIds('termmeta', 'term_id', $term_ids, $offset, $tmp_path, [$this->qb, 'termmetaQuery'], $after_id);
    }

    /**
     * Capture menu location assignments (Appearance → Menus → Manage Locations) as
     * {location_slug => menu_slug}. Stored by menu slug rather than term_id — term_ids
     * don't survive migration (ImportManager resolves the final term_id for each slug once
     * the destination's menu terms are merged; see ConflictResolver::resolveTerm()).
     *
     * Known limitation: Polylang hooks the theme_mod_nav_menu_locations filter to inject
     * its own per-language mapping, so get_theme_mod() here may return a Polylang-filtered
     * value that doesn't reflect what's actually stored. Not handled — see CLAUDE.md.
     *
     * @return array<string,string>
     */
    public function exportMenuLocations(): array
    {
        $locations = get_theme_mod('nav_menu_locations', []);
        if (empty($locations) || !is_array($locations)) {
            return [];
        }

        $result = [];
        foreach ($locations as $location_slug => $term_id) {
            $menu_slug = $this->resolveMenuTermIdToSlug((int) $term_id);
            if ($menu_slug) {
                $result[(string) $location_slug] = $menu_slug;
            }
        }
        return $result;
    }

    /**
     * Capture which menus have "Automatically add new top-level pages to this menu"
     * enabled (Appearance → Menus). Stored via a separate top-level option,
     * `nav_menu_options` (`['auto_add' => [term_id, ...]]`) — unlike nav_menu_locations
     * this genuinely is a plain wp_options row, but it has the exact same term-id-survival
     * problem, so it's captured/restored the same way: by menu slug, not term_id.
     *
     * @return string[] Menu slugs with auto-add enabled.
     */
    public function exportMenuAutoAdd(): array
    {
        $nav_menu_options = get_option('nav_menu_options', []);
        $auto_add = is_array($nav_menu_options) ? ($nav_menu_options['auto_add'] ?? []) : [];
        if (empty($auto_add) || !is_array($auto_add)) {
            return [];
        }

        $result = [];
        foreach ($auto_add as $term_id) {
            $menu_slug = $this->resolveMenuTermIdToSlug((int) $term_id);
            if ($menu_slug) {
                $result[] = $menu_slug;
            }
        }
        return array_values(array_unique($result));
    }

    private function resolveMenuTermIdToSlug(int $term_id): ?string
    {
        if ($term_id <= 0) {
            return null;
        }
        global $wpdb;
        $slug = $wpdb->get_var($wpdb->prepare(
            "SELECT t.slug FROM `{$wpdb->prefix}terms` t
             INNER JOIN `{$wpdb->prefix}term_taxonomy` tt ON t.term_id = tt.term_id
             WHERE tt.taxonomy = 'nav_menu' AND t.term_id = %d",
            $term_id
        ));
        return $slug ?: null;
    }

    /**
     * Export nav_menu terms.
     */
    public function exportMenuTerms(int $offset, string $tmp_path): array
    {
        global $wpdb;

        $sql    = $this->qb->menuTermsQuery($offset, self::CHUNK_SIZE);
        $result = $this->writeChunk('terms', $sql, $tmp_path);
        if (isset($result['error'])) {
            return $result;
        }

        $term_ids = array_map(static fn(array $row): int => (int) $row['term_id'], $result['rows']);

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM `{$wpdb->prefix}terms` t
             INNER JOIN `{$wpdb->prefix}term_taxonomy` tt ON t.term_id = tt.term_id
             WHERE tt.taxonomy = 'nav_menu'"
        );

        return [
            'row_count' => $result['count'],
            'term_ids'  => $term_ids,
            'done'      => ($offset + self::CHUNK_SIZE) >= $total,
            'total'     => $total,
        ];
    }

    /**
     * Export wp_term_taxonomy for given term IDs.
     */
    public function exportTermTaxonomy(array $term_ids, int $offset, string $tmp_path): array
    {
        global $wpdb;

        if (empty($term_ids)) {
            return ['row_count' => 0, 'done' => true, 'term_taxonomy_ids' => [], 'total' => 0];
        }

        $sql    = $this->qb->termTaxonomyQuery($term_ids, $offset, self::CHUNK_SIZE);
        $result = $this->writeChunk('term_taxonomy', $sql, $tmp_path);
        if (isset($result['error'])) {
            return $result;
        }

        $tt_ids = array_map(static fn(array $row): int => (int) $row['term_taxonomy_id'], $result['rows']);

        $placeholders = implode(',', array_fill(0, count($term_ids), '%d'));
        $total        = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM `{$wpdb->prefix}term_taxonomy` WHERE `term_id` IN ($placeholders)", ...$term_ids)
        );

        return [
            'row_count'         => $result['count'],
            'term_taxonomy_ids' => $tt_ids,
            'done'              => ($offset + self::CHUNK_SIZE) >= $total,
            'total'             => $total,
        ];
    }

    /**
     * Discover which terms/term_taxonomy rows are referenced by wp_term_relationships for a
     * set of post IDs, regardless of taxonomy. Used to export term/term_taxonomy definitions
     * for categories, tags, Divi Library's scope/layout_type/module_width, etc. — anything
     * beyond the nav_menu terms exportMenuTerms()/exportTermTaxonomy() already cover.
     *
     * @param int[] $post_ids
     * @return array{term_ids: int[], term_taxonomy_ids: int[]}
     */
    public function exportContentTermTaxonomyIds(array $post_ids): array
    {
        global $wpdb;

        if (empty($post_ids)) {
            return ['term_ids' => [], 'term_taxonomy_ids' => []];
        }

        $sql  = $this->qb->contentTermTaxonomyQuery($post_ids);
        $rows = $wpdb->get_results($sql, ARRAY_A);

        $term_ids = [];
        $tt_ids   = [];
        foreach ($rows as $row) {
            $term_ids[] = (int) $row['term_id'];
            $tt_ids[]   = (int) $row['term_taxonomy_id'];
        }

        return [
            'term_ids'          => array_values(array_unique($term_ids)),
            'term_taxonomy_ids' => array_values(array_unique($tt_ids)),
        ];
    }

    /**
     * Export wp_terms rows for an explicit list of term IDs (taxonomy-agnostic).
     * Mirrors exportMenuTerms()'s return shape so callers can accumulate term_ids the same way.
     */
    public function exportTermsByIds(array $term_ids, int $offset, string $tmp_path): array
    {
        if (empty($term_ids)) {
            return ['row_count' => 0, 'term_ids' => [], 'done' => true, 'total' => 0];
        }

        $sql    = $this->qb->termsByIdsQuery($term_ids, $offset, self::CHUNK_SIZE);
        $result = $this->writeChunk('terms', $sql, $tmp_path);
        if (isset($result['error'])) {
            return $result;
        }

        $ids   = array_map(static fn(array $row): int => (int) $row['term_id'], $result['rows']);
        $total = count($term_ids);

        return [
            'row_count' => $result['count'],
            'term_ids'  => $ids,
            'done'      => ($offset + self::CHUNK_SIZE) >= $total,
            'total'     => $total,
        ];
    }

    /**
     * Export wp_term_relationships for all exported post IDs and nav_menu term_taxonomy IDs.
     * Covers Polylang language/translation assignments, categories, tags, nav_menu membership, etc.
     *
     * @param int[] $exclude_tt_ids Rows with these term_taxonomy_ids were already
     *                              written by an earlier stage of the same export
     *                              (SelectiveQueryBuilder::termRelationshipsWhere()).
     */
    public function exportTermRelationships(array $post_ids, array $tt_ids, int $offset, string $tmp_path, array $exclude_tt_ids = []): array
    {
        global $wpdb;

        if (empty($post_ids) && empty($tt_ids)) {
            return ['row_count' => 0, 'done' => true, 'total' => 0];
        }

        $sql    = $this->qb->termRelationshipsQuery($post_ids, $tt_ids, $offset, self::CHUNK_SIZE, $exclude_tt_ids);
        $result = $this->writeChunk('term_relationships', $sql, $tmp_path);
        if (isset($result['error'])) {
            return $result;
        }

        // Same WHERE as the page query above (one shared builder), so 'done'
        // is computed against the rows the paginated SELECT draws from.
        [$where, $params] = $this->qb->termRelationshipsWhere($post_ids, $tt_ids, $exclude_tt_ids);
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM `{$wpdb->prefix}term_relationships` WHERE " . $where,
            ...$params
        ));

        return [
            'row_count' => $result['count'],
            'done'      => ($offset + self::CHUNK_SIZE) >= $total,
            'total'     => $total,
        ];
    }

    /**
     * Export whitelisted wp_options rows, one OPTIONS_CHUNK_SIZE-row page per
     * call — mirrors exportMetaByIds()'s offset/total/done shape (a plain
     * COUNT(*) against the same WHERE clause determines the real total, since
     * not every requested $option_names entry is guaranteed to exist as an
     * actual row). The Customizer Additional CSS synthetic row is appended
     * only once, on the final page, so a multi-tick export doesn't write it
     * once per page.
     *
     * @param string[] $option_names
     * @param int      $offset
     * @param string[] $groups  Option group slugs the user selected (e.g. from
     *                          $job->option_groups) — used only to decide whether
     *                          the Customizer Additional CSS should travel with
     *                          this export; does not affect which option rows match.
     */
    public function exportOptions(array $option_names, int $offset, string $tmp_path, array $groups = [], ?int $after_id = null): array
    {
        global $wpdb;

        if (empty($option_names)) {
            return ['row_count' => 0, 'done' => true, 'options_keys' => []];
        }

        $handle = $this->openHandle($tmp_path);
        if (!$handle) {
            return ['error' => 'Cannot open temp file: ' . $tmp_path];
        }

        $sql   = $this->qb->optionsQuery($option_names, $offset, self::OPTIONS_CHUNK_SIZE, $after_id);
        $rows  = $wpdb->get_results($sql, ARRAY_A);
        $rows  = is_array($rows) ? $rows : [];
        $count = 0;
        $exported_names  = [];
        $skipped_large   = 0;
        $skipped_complex = 0;

        foreach ($rows as $row) {
            $value = (string) $row['option_value'];

            if (strlen($value) > self::MAX_OPTION_VALUE_BYTES) {
                $skipped_large++;
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log(sprintf(
                        '[DEPLOYGUARD] Skipped oversized option "%s" (%d bytes) from export — treated as cache/log data, not a portable setting.',
                        $row['option_name'],
                        strlen($value)
                    ));
                }
                continue;
            }

            $complexity = Replace::estimateComplexity($value);
            if ($complexity > self::MAX_OPTION_COMPLEXITY && !OptionsWhitelist::isComplexityExempt($row['option_name'])) {
                $skipped_complex++;
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log(sprintf(
                        '[DEPLOYGUARD] Skipped highly-nested option "%s" (complexity %d) from export — treated as cache/catalog data, not a portable setting.',
                        $row['option_name'],
                        $complexity
                    ));
                }
                continue;
            }

            $values = $this->rowToValues($row);
            fwrite($handle, "INSERT INTO `{$wpdb->prefix}options` VALUES(" . implode(', ', $values) . ");\n");
            $exported_names[] = $row['option_name'];
            $count++;
        }

        $placeholders = implode(',', array_fill(0, count($option_names), '%s'));
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM `{$wpdb->prefix}options` WHERE `option_name` IN ($placeholders)",
            ...$option_names
        ));
        // Rows FETCHED, not written: oversized/complex options are skipped
        // above but still advance the page.
        $done = $this->pageDone($after_id, $offset, count($rows), self::OPTIONS_CHUNK_SIZE, $total);

        // When theme_mods are exported, also capture the Customizer Additional CSS.
        // That CSS lives in wp_posts (post_type=custom_css), not in wp_options, so it
        // won't appear in the rows above. Export it as a synthetic deployguard_customizer_css
        // option so the importer can apply it via direct SQL and fix custom_css_post_id.
        // Also triggered by the 'divi' group alone (independent of theme_mods_, which
        // only travels via 'theme_settings') since Divi's site-wide Custom CSS field
        // writes through this same Additional-CSS post, not an et_-prefixed option —
        // the Divi group should be a complete, self-contained export of Divi's
        // settings without also requiring Theme Settings to be ticked.
        // Only appended on the FINAL page — this row is unrelated to any
        // particular offset window, so writing it once per page (rather than
        // once per whole export) would duplicate it across every tick.
        if ($done) {
            $has_theme_mods = (bool) array_filter($option_names, function (string $n): bool {
                return strncmp($n, 'theme_mods_', 11) === 0;
            });
            if ($has_theme_mods || in_array('divi', $groups, true)) {
                $post_id = (int) get_theme_mod('custom_css_post_id', 0);
                if ($post_id) {
                    $post = get_post($post_id);
                    if ($post && $post->post_type === 'custom_css' && $post->post_content !== '') {
                        $vals = ['NULL', '"deployguard_customizer_css"', $this->helper->escapeValue($post->post_content), '"off"'];
                        fwrite($handle, "INSERT INTO `{$wpdb->prefix}options` VALUES(" . implode(', ', $vals) . ");\n");
                    }
                }
            }
        }

        fclose($handle);

        $result = [
            'row_count'    => $count,
            'done'         => $done,
            'options_keys' => $exported_names,
            // Includes rows skipped above: they were fetched, so the page moves past them.
            'last_id'      => $this->lastId($rows, 'option_id', $after_id),
        ];
        if ($skipped_large > 0) {
            $result['skipped_large_options'] = $skipped_large;
        }
        if ($skipped_complex > 0) {
            $result['skipped_complex_options'] = $skipped_complex;
        }

        return $result;
    }

    /**
     * Collect safe option names, optionally limited to specific groups.
     *
     * @param string[] $groups       Group slugs to include; empty = all groups.
     * @param string[] $theme_slugs  Theme slug(s) to scope theme_mods_ to; empty = active theme.
     * @return string[]
     */
    public function getSafeOptionNames(array $groups = [], array $theme_slugs = []): array
    {
        [$all, $autoload_map] = $this->fetchOptionNamesWithAutoload();
        $owner_map = PluginOptionScanner::discoverCached();
        return OptionsWhitelist::filter($all, $groups, $theme_slugs, $autoload_map, $owner_map);
    }

    /**
     * Return safe option names keyed by group slug (used in scan step for UI display).
     *
     * @param string[] $groups       Group slugs to include; empty = all groups.
     * @param string[] $theme_slugs  Theme slug(s) to scope theme_mods_ to; empty = active theme.
     * @return array<string, string[]>
     */
    public function getGroupedOptionNames(array $groups = [], array $theme_slugs = []): array
    {
        [$all, $autoload_map] = $this->fetchOptionNamesWithAutoload();
        $owner_map  = PluginOptionScanner::discoverCached();
        $groups_def = OptionsWhitelist::getGroups();
        $result     = [];

        if (empty($groups)) {
            return [];
        }

        foreach ($groups as $slug) {
            if (!isset($groups_def[$slug])) {
                continue;
            }
            $found = OptionsWhitelist::filter($all, [$slug], $theme_slugs, $autoload_map, $owner_map);
            if (!empty($found)) {
                $result[$slug] = $found;
            }
        }

        return $result;
    }

    /**
     * All wp_options names plus their autoload value, keyed for OptionsWhitelist's
     * 'plugin_settings' catch-all (see OptionsWhitelist::filter()).
     *
     * @return array{0: string[], 1: array<string,string>} [option names, name => autoload]
     */
    private function fetchOptionNamesWithAutoload(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT option_name, autoload FROM `{$wpdb->prefix}options`", ARRAY_A);
        return [array_column($rows, 'option_name'), array_column($rows, 'autoload', 'option_name')];
    }

    // -------------------------------------------------------------------------
    // Full backup methods
    // -------------------------------------------------------------------------

    /**
     * Return this site's own non-view tables (those starting with its table
     * prefix — never another site's that shares the database), excluding this
     * plugin's own transient staging/rollback tables (dgrd_tmp_*, dgrd_bak_*).
     * A plugin that creates tables without the WordPress prefix isn't included
     * (readme FAQ). dgrd_bak_* is
     * always a site-specific rollback snapshot, never meaningful on a
     * destination site. dgrd_tmp_* now legitimately lives for a whole
     * accept/rollback pending window (TableSwapper::upsert() keeps it on
     * purpose, to support a complete rollback that can remove rows an import
     * added, not just revert rows it overwrote — see its own docblock) rather
     * than only "momentarily during/immediately after an import" as before —
     * either way it's this site's own in-progress staging state, not content
     * a destination should ever receive.
     *
     * @return string[]
     */
    public function getAllTables(): array
    {
        global $wpdb;
        $prefix = (string) $wpdb->prefix;
        $tables = $wpdb->get_col("SHOW FULL TABLES WHERE Table_type != 'VIEW'");
        // $prefix is passed in explicitly: this closure used to read
        // $wpdb->prefix with no `global`/`use`, so the prefix was always
        // null, nothing was stripped, the dgrd_tmp_/dgrd_bak_ exclusion never
        // matched, and every table in the database was exported (audit H4).
        $tables = array_map('strval', (array) $tables);

        // Another WordPress install whose prefix merely STARTS with this one
        // (e.g. a "wp_dev_" copy beside "wp_") passes the prefix check below,
        // so it's recognised by having its own {prefix}options AND
        // {prefix}posts — every install has both, and no plugin creates that
        // pair under one name — and all its tables are left out.
        $other_prefixes = [];
        $lookup = array_flip($tables);
        foreach ($tables as $t) {
            if (strncmp($t, $prefix, strlen($prefix)) === 0 && substr($t, -7) === 'options' && $t !== $prefix . 'options') {
                $p = substr($t, 0, -7);
                if (isset($lookup[$p . 'posts'])) {
                    $other_prefixes[] = $p;
                }
            }
        }

        return array_values(array_filter($tables, static function (string $table) use ($prefix, $other_prefixes): bool {
            // Only this site's own tables. On shared hosting several
            // WordPress sites often share one database under different
            // prefixes, and their tables (users and password hashes
            // included) must never end up inside this site's backup.
            if ($prefix === '' || strncmp($table, $prefix, strlen($prefix)) !== 0) {
                return false;
            }
            foreach ($other_prefixes as $p) {
                if (strncmp($table, $p, strlen($p)) === 0) {
                    return false;
                }
            }
            $short = substr($table, strlen($prefix));
            return strncmp($short, TableSwapper::TMP_PREFIX, strlen(TableSwapper::TMP_PREFIX)) !== 0
                && strncmp($short, TableSwapper::BACKUP_PREFIX, strlen(TableSwapper::BACKUP_PREFIX)) !== 0;
        }));
    }

    /**
     * Export one full table (CREATE + all rows in chunks) to a file handle.
     * Designed for full backup mode: called once per table per tick until $done = true.
     *
     * @param resource $handle    Open file handle (append mode).
     * @param string   $table     Full table name (with DB prefix).
     * @param int      $offset    Row offset to start from.
     * @return array ['rows_written' => int, 'done' => bool, 'new_offset' => int, 'bytes' => int]
     *   'bytes' is the file's true byte size at return, via fstat($handle) —
     *   NOT ftell($handle), which on at least one real platform (Windows)
     *   does not reliably report the absolute position on an append-mode
     *   handle (observed: ftell() returns a count relative to this handle's
     *   own writes, starting from 0, rather than the pre-existing file's
     *   true end-of-file position — confirmed via a standalone repro before
     *   this was caught by tests/sql-export-idempotency-test.php). The
     *   caller persists this as a high-water mark so a retried tick from the
     *   same $offset can truncate back to it first, discarding rows written
     *   by an attempt whose new_offset was never actually acknowledged (see
     *   ExportManager's tickFullSqlTable() docblock).
     */
    public function exportTableChunk($handle, string $table, int $offset, float $maxSeconds = self::CHUNK_MAX_SECONDS, ?array $after_key = null): array
    {
        global $wpdb;

        if ($offset === 0) {
            $create = $this->helper->getCreateStatement($table);
            if ($create) {
                fwrite($handle, "/* TABLE: {$table} */\n");
                fwrite($handle, $create . ";\n\n");
            }
        }

        $total_written = 0;
        $done          = false;
        $start         = microtime(true);
        // Empty string when $table genuinely has no primary key (rare) —
        // exportTableChunk() then falls back to today's unordered behavior
        // rather than emitting an invalid ORDER BY with no columns. See
        // TableHelper::getPrimaryKeyColumns()'s own docblock for why a
        // deterministic order matters here: this SELECT is one of several
        // separate, offset-paginated queries against the same table, and
        // MySQL guarantees no row order at all without one — a row
        // inserted/deleted between two ticks (this can be a live site,
        // minutes can pass between AJAX ticks) could otherwise shift the
        // window and silently skip or duplicate a row at the boundary.
        $order_by = $this->helper->orderByPrimaryKey($table);

        // Keyset paging ("rows after the last key written") whenever the
        // table has a primary key: offset paging skips a row whenever a row
        // behind the cursor is deleted between ticks — routine on a live
        // site (transients, sessions, scheduled-action logs) — and ORDER BY
        // alone doesn't prevent that (audit P5-M3). Offset paging remains
        // for tables with no primary key, and for a table an export started
        // before this change was already part-way through ($offset > 0 with
        // no $after_key); its first page here returns a key, so the next
        // tick switches to keyset.
        $pk_cols   = $this->helper->getPrimaryKeyColumns($table);
        $use_keyset = !empty($pk_cols) && ($after_key !== null || $offset === 0);
        $last_key  = $after_key;

        do {
            $where = '';
            if ($use_keyset && $last_key !== null) {
                $cond = $this->helper->keysetCondition($table, $last_key);
                if ($cond === '') {
                    return ['error' => 'Could not continue exporting table ' . $table . ' from its last row.'];
                }
                $where = ' WHERE ' . $cond;
            }
            $limit = $use_keyset ? ' LIMIT ' . self::CHUNK_SIZE : " LIMIT {$offset}, " . self::CHUNK_SIZE;
            $rows  = $wpdb->get_results(
                "SELECT * FROM {$this->helper->backquote($table)}{$where}{$order_by}{$limit}",
                ARRAY_A
            );

            $count = 0;
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $values = $this->rowToValues($row);
                    fwrite($handle, "INSERT INTO {$this->helper->backquote($table)} VALUES(" . implode(', ', $values) . ");\n");
                    $count++;
                }
                if ($count > 0 && !empty($pk_cols)) {
                    $last_row = $rows[$count - 1];
                    $last_key = array_map(static fn(string $c) => $last_row[$c] ?? null, $pk_cols);
                    // From here on page by key, even if this page was the
                    // legacy offset page of an export already in progress.
                    $use_keyset = true;
                }
            }

            $offset        += $count;
            $total_written += $count;
            $done           = $count < self::CHUNK_SIZE;

        } while (!$done && (microtime(true) - $start) < $maxSeconds);

        if ($done) {
            fwrite($handle, "\n");
        }

        $stat = fstat($handle);

        return [
            'rows_written' => $total_written,
            'done'         => $done,
            'new_offset'   => $offset,
            'bytes'        => $stat['size'],
            // Primary-key values of the last row written (null for a table
            // with no primary key) — the caller persists it with new_offset
            // and passes it back as $after_key on the next tick.
            'last_key'     => !empty($pk_cols) ? $last_key : null,
        ];
    }

    // -------------------------------------------------------------------------

    private function openHandle(string $path)
    {
        return fopen($path, 'a') ?: null;
    }

    private function rowToValues(array $row): array
    {
        $values = [];
        foreach ($row as $value) {
            $values[] = is_null($value) ? 'NULL' : $this->helper->escapeValue($value);
        }
        return $values;
    }

    /**
     * Shared open→query→write-INSERT→close skeleton every export*() method
     * below repeats with only the table name and query differing. Runs $sql,
     * writes each result row as an INSERT into $table via the temp file, and
     * returns the row count plus the raw rows themselves — callers that need
     * to collect specific column values (post_ids, term_ids, etc.) do that
     * from the returned rows rather than this helper needing to know about
     * them. exportOptions() is NOT built on this — it conditionally SKIPS
     * writing certain rows (oversized/overly-complex option values), which
     * doesn't fit a helper whose whole contract is "write every row".
     *
     * @return array{count: int, rows: array[]}|array{error: string}
     */
    private function writeChunk(string $table, string $sql, string $tmp_path): array
    {
        global $wpdb;

        $handle = $this->openHandle($tmp_path);
        if (!$handle) {
            return ['error' => 'Cannot open temp file: ' . $tmp_path];
        }

        $rows  = $wpdb->get_results($sql, ARRAY_A);
        $count = 0;
        foreach ($rows as $row) {
            $values = $this->rowToValues($row);
            fwrite($handle, "INSERT INTO `{$wpdb->prefix}{$table}` VALUES(" . implode(', ', $values) . ");\n");
            $count++;
        }
        fclose($handle);

        return ['count' => $count, 'rows' => $rows];
    }

    /**
     * Shared body of exportPostmeta()/exportTermMeta() — ~95% identical apart
     * from the table name and which column scopes the affected rows. Both
     * paginate via writeChunk() then compute a real total (and therefore a
     * real 'done') via a COUNT query scoped to the same ID list.
     *
     * @param int[] $ids
     */
    private function exportMetaByIds(string $table, string $id_column, array $ids, int $offset, string $tmp_path, callable $query_builder, ?int $after_id = null): array
    {
        global $wpdb;

        if (empty($ids)) {
            return ['row_count' => 0, 'done' => true];
        }

        $sql    = $query_builder($ids, $offset, self::CHUNK_SIZE, $after_id);
        $result = $this->writeChunk($table, $sql, $tmp_path);
        if (isset($result['error'])) {
            return $result;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $total        = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM `{$wpdb->prefix}{$table}` WHERE `{$id_column}` IN ($placeholders)", ...$ids)
        );

        return [
            'row_count' => $result['count'],
            'done'      => $this->pageDone($after_id, $offset, (int) $result['count'], self::CHUNK_SIZE, $total),
            'total'     => $total,
            'last_id'   => $this->lastId($result['rows'], 'meta_id', $after_id),
        ];
    }

    /**
     * Whether a paged selective query has reached its end. Keyset paging
     * ($after_id given) is done when a page comes back short; offset paging
     * keeps its old rule. A COUNT taken after rows were deleted would end a
     * keyset export early, so it isn't used for that (audit P5-M3).
     */
    private function pageDone(?int $after_id, int $offset, int $fetched, int $chunk, int $total): bool
    {
        if ($after_id !== null) {
            return $fetched < $chunk;
        }
        return ($offset + $chunk) >= $total;
    }

    /**
     * The key of the last row fetched (rows are ordered by it), or the key
     * the page started after when it came back empty.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function lastId(array $rows, string $column, ?int $after_id): int
    {
        if (empty($rows)) {
            return (int) $after_id;
        }
        $last = end($rows);
        return (int) ($last[$column] ?? $after_id);
    }
}
