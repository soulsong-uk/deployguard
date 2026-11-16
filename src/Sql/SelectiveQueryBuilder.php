<?php

namespace DeployGuard\Sql;

defined('ABSPATH') || exit;

/**
 * Builds the parameterized, offset-paginated SELECT queries SqlExporter runs
 * for each selective-export table (posts, postmeta, terms, term_taxonomy,
 * term_relationships, termmeta). Pure query construction — no DB calls, no
 * side effects; every method returns a ready-to-execute prepared SQL string.
 * post_status is hardcoded to the standard front-end-visible/queryable set
 * ('publish','draft','future','private','inherit') — trashed posts are
 * never exported.
 *
 * Table names use $wpdb->prepare()'s %i identifier placeholder (WordPress
 * 6.2+) rather than interpolating `{$this->prefix}table` directly into the
 * query template — %i backtick-quotes the value itself, so this is both the
 * modern-recognized-safe form and avoids every prepare() call having a raw
 * variable baked into its own template string.
 *
 * Plugin Check: every query here interpolates only placeholder scaffolding
 * ('%s'/'%d' lists from array_fill(), sized at runtime by how many post
 * types/IDs were selected) and the hardcoded post_status list, and passes
 * every value to prepare() as one args array. PHPCS can't count placeholders
 * built at runtime or see inside an args array, so it reports
 * InterpolatedNotPrepared/ReplacementsWrongNumber on every method; the whole
 * class is that pattern, hence one file-level exception.
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
class SelectiveQueryBuilder
{
    private string $prefix;

    public function __construct()
    {
        global $wpdb;
        $this->prefix = $wpdb->prefix;
    }

    /**
     * Query for wp_posts rows matching selected post types, offset-paginated.
     *
     * @param string[]             $post_types
     * @param array<string,int[]>  $post_ids_by_type  Pro only: for any post type
     *                              present here with a non-empty ID list,
     *                              constrains that type's rows to exactly those
     *                              IDs while every other selected/bundled type
     *                              (nav_menu_item, Divi et_* templates, ACF
     *                              config posts, wp_global_styles, other post
     *                              types not present in this map, etc.) stays
     *                              fully included, unfiltered. Empty = today's
     *                              behavior, every row of every checked type.
     */
    public function postsQuery(array $post_types, int $offset, int $chunk, array $post_ids_by_type = [], ?int $after_id = null): string
    {
        global $wpdb;
        [$where, $params] = $this->postsWhereParams($post_types, $post_ids_by_type);

        // $after_id given: keyset paging (see SqlExporter::pageDone(), audit P5-M3).
        if ($after_id !== null) {
            return $wpdb->prepare(
                "SELECT * FROM %i WHERE $where AND `ID` > %d ORDER BY `ID` LIMIT %d",
                array_merge([$this->prefix . 'posts'], $params, [$after_id, $chunk])
            );
        }
        return $wpdb->prepare(
            "SELECT * FROM %i WHERE $where ORDER BY `ID` LIMIT %d, %d",
            array_merge([$this->prefix . 'posts'], $params, [$offset, $chunk])
        );
    }

    /**
     * Row-count companion to postsQuery(), sharing the exact same WHERE clause
     * so exportPosts()'s 'done' tick-completion check stays consistent with
     * however post_ids_by_type may have narrowed the actual result set.
     *
     * @param string[]             $post_types
     * @param array<string,int[]>  $post_ids_by_type
     */
    public function postsCountQuery(array $post_types, array $post_ids_by_type = []): string
    {
        global $wpdb;
        [$where, $params] = $this->postsWhereParams($post_types, $post_ids_by_type);

        return $wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE $where",
            array_merge([$this->prefix . 'posts'], $params)
        );
    }

    /**
     * @param string[]             $post_types
     * @param array<string,int[]>  $post_ids_by_type
     * @return array{0: string, 1: array} [$where_sql, $params_for_wpdb_prepare]
     */
    private function postsWhereParams(array $post_types, array $post_ids_by_type): array
    {
        $statuses = "'publish','draft','future','private','inherit'";

        $narrowed_types = array_values(array_filter(
            array_intersect(array_keys($post_ids_by_type), $post_types),
            fn(string $t): bool => !empty($post_ids_by_type[$t])
        ));

        if (empty($narrowed_types)) {
            $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
            return [
                "`post_type` IN ($placeholders) AND `post_status` IN ($statuses)",
                $post_types,
            ];
        }

        $unnarrowed_types = array_values(array_diff($post_types, $narrowed_types));
        $clauses = [];
        $params  = [];

        foreach ($narrowed_types as $type) {
            $ids = array_values($post_ids_by_type[$type]);
            $id_placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $clauses[] = "(`post_type` = %s AND `ID` IN ($id_placeholders))";
            $params[]  = $type;
            foreach ($ids as $id) {
                $params[] = $id;
            }
        }

        if (!empty($unnarrowed_types)) {
            $type_placeholders = implode(',', array_fill(0, count($unnarrowed_types), '%s'));
            $clauses[] = "`post_type` IN ($type_placeholders)";
            foreach ($unnarrowed_types as $t) {
                $params[] = $t;
            }
        }

        $where = '(' . implode(' OR ', $clauses) . ") AND `post_status` IN ($statuses)";
        return [$where, $params];
    }

    /**
     * Query for wp_postmeta rows belonging to a list of post IDs.
     *
     * @param int[] $post_ids
     */
    public function postmetaQuery(array $post_ids, int $offset, int $chunk, ?int $after_id = null): string
    {
        global $wpdb;
        if (empty($post_ids)) {
            return '';
        }
        $placeholders = implode(',', array_fill(0, count($post_ids), '%d'));

        // $after_id given: keyset paging (see SqlExporter::pageDone(), audit P5-M3).
        if ($after_id !== null) {
            return $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE `post_id` IN ($placeholders) AND `meta_id` > %d
                 ORDER BY `meta_id`
                 LIMIT %d",
                array_merge([$this->prefix . 'postmeta'], $post_ids, [$after_id, $chunk])
            );
        }
        return $wpdb->prepare(
            "SELECT * FROM %i
             WHERE `post_id` IN ($placeholders)
             ORDER BY `meta_id`
             LIMIT %d, %d",
            array_merge([$this->prefix . 'postmeta'], $post_ids, [$offset, $chunk])
        );
    }

    /**
     * Query for wp_termmeta rows belonging to a list of term IDs.
     *
     * @param int[] $term_ids
     */
    public function termmetaQuery(array $term_ids, int $offset, int $chunk, ?int $after_id = null): string
    {
        global $wpdb;
        if (empty($term_ids)) {
            return '';
        }
        $placeholders = implode(',', array_fill(0, count($term_ids), '%d'));

        // $after_id given: keyset paging (see SqlExporter::pageDone(), audit P5-M3).
        if ($after_id !== null) {
            return $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE `term_id` IN ($placeholders) AND `meta_id` > %d
                 ORDER BY `meta_id`
                 LIMIT %d",
                array_merge([$this->prefix . 'termmeta'], $term_ids, [$after_id, $chunk])
            );
        }
        return $wpdb->prepare(
            "SELECT * FROM %i
             WHERE `term_id` IN ($placeholders)
             ORDER BY `meta_id`
             LIMIT %d, %d",
            array_merge([$this->prefix . 'termmeta'], $term_ids, [$offset, $chunk])
        );
    }

    /** All wp_terms rows used by nav_menu taxonomy (menu names). */
    public function menuTermsQuery(int $offset, int $chunk): string
    {
        global $wpdb;
        return $wpdb->prepare(
            "SELECT t.* FROM %i t
             INNER JOIN %i tt ON t.term_id = tt.term_id
             WHERE tt.taxonomy = 'nav_menu'
             ORDER BY t.`term_id`
             LIMIT %d, %d",
            $this->prefix . 'terms',
            $this->prefix . 'term_taxonomy',
            $offset,
            $chunk
        );
    }

    /**
     * wp_term_taxonomy rows for given term IDs.
     *
     * @param int[] $term_ids
     */
    public function termTaxonomyQuery(array $term_ids, int $offset, int $chunk): string
    {
        global $wpdb;
        if (empty($term_ids)) {
            return '';
        }
        $placeholders = implode(',', array_fill(0, count($term_ids), '%d'));

        return $wpdb->prepare(
            "SELECT * FROM %i
             WHERE `term_id` IN ($placeholders)
             ORDER BY `term_taxonomy_id`
             LIMIT %d, %d",
            array_merge([$this->prefix . 'term_taxonomy'], $term_ids, [$offset, $chunk])
        );
    }

    /**
     * Distinct (term_id, term_taxonomy_id) pairs referenced by wp_term_relationships for a
     * set of post IDs, regardless of taxonomy — used to discover which non-nav_menu terms
     * (categories, tags, Divi Library's scope/layout_type/module_width, etc.) need their
     * term/term_taxonomy definitions exported alongside whatever posts reference them.
     *
     * @param int[] $post_ids
     */
    public function contentTermTaxonomyQuery(array $post_ids): string
    {
        global $wpdb;
        if (empty($post_ids)) {
            return '';
        }
        $placeholders = implode(',', array_fill(0, count($post_ids), '%d'));

        return $wpdb->prepare(
            "SELECT DISTINCT tt.term_id, tt.term_taxonomy_id
             FROM %i tr
             INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE tr.object_id IN ($placeholders)",
            array_merge([$this->prefix . 'term_relationships', $this->prefix . 'term_taxonomy'], $post_ids)
        );
    }

    /**
     * wp_terms rows for an explicit list of term IDs (taxonomy-agnostic — the caller already
     * knows which term_ids it wants).
     *
     * @param int[] $term_ids
     */
    public function termsByIdsQuery(array $term_ids, int $offset, int $chunk): string
    {
        global $wpdb;
        if (empty($term_ids)) {
            return '';
        }
        $placeholders = implode(',', array_fill(0, count($term_ids), '%d'));

        return $wpdb->prepare(
            "SELECT * FROM %i
             WHERE `term_id` IN ($placeholders)
             ORDER BY `term_id`
             LIMIT %d, %d",
            array_merge([$this->prefix . 'terms'], $term_ids, [$offset, $chunk])
        );
    }

    /**
     * wp_term_relationships for any post IDs (by object_id) OR specific term_taxonomy_ids.
     * Covers nav_menu items, Polylang language/translation assignments, categories, tags, etc.
     *
     * @param int[] $post_ids         All exported post IDs whose taxonomy assignments should be included.
     * @param int[] $term_taxonomy_ids Additional term_taxonomy_ids to include (nav_menu membership rows).
     * @param int[] $exclude_tt_ids    Rows with these term_taxonomy_ids are left out — see
     *                                 termRelationshipsWhere().
     */
    public function termRelationshipsQuery(array $post_ids, array $term_taxonomy_ids, int $offset, int $chunk, array $exclude_tt_ids = []): string
    {
        global $wpdb;

        [$where, $where_params] = $this->termRelationshipsWhere($post_ids, $term_taxonomy_ids, $exclude_tt_ids);
        if ($where === '') {
            return '';
        }

        $params   = array_merge([$this->prefix . 'term_relationships'], $where_params);
        $params[] = $offset;
        $params[] = $chunk;

        // $where (termRelationshipsWhere()) contains only static `column` IN (%d,%d,...)
        // placeholder scaffolding built from array_fill()/count(), never user-supplied values;
        // actual data substitution happens via $wpdb->prepare() and $params below.
        // The placeholder COUNT is only known at runtime (depends on how many
        // post_ids/term_taxonomy_ids were passed in), which is exactly what
        // trips PreparedSQLPlaceholders.ReplacementsWrongNumber/
        // PreparedSQL.InterpolatedNotPrepared as static-analysis false
        // positives — prepare() itself is still given the whole args array
        // correctly, just built dynamically.
        return $wpdb->prepare(
            "SELECT * FROM %i
             WHERE " . $where . "
             ORDER BY `object_id`, `term_taxonomy_id`
             LIMIT %d, %d",
            $params
        );
    }

    /**
     * The WHERE clause shared by termRelationshipsQuery() and
     * SqlExporter::exportTermRelationships()'s COUNT, so the page query and
     * the "done" count always describe the same rows.
     *
     * $exclude_tt_ids: the export runs two stages, menu rows by
     * term_taxonomy_id first, then the exported posts' rows by object_id.
     * Menu items are exported posts, so without this the second stage wrote
     * every menu-item row again, and each copy failed on import with
     * "Duplicate entry" (counted as a failed row). The second stage passes
     * the first stage's IDs here.
     *
     * Returns ['', []] when there is nothing to select. The SQL is only
     * `column` IN (%d,…) scaffolding; values go through $wpdb->prepare().
     *
     * @return array{0: string, 1: int[]}
     */
    public function termRelationshipsWhere(array $post_ids, array $term_taxonomy_ids, array $exclude_tt_ids = []): array
    {
        $clauses = [];
        $params  = [];

        if (!empty($post_ids)) {
            $clauses[] = '`object_id` IN (' . implode(',', array_fill(0, count($post_ids), '%d')) . ')';
            $params    = array_merge($params, array_map('intval', $post_ids));
        }

        if (!empty($term_taxonomy_ids)) {
            $clauses[] = '`term_taxonomy_id` IN (' . implode(',', array_fill(0, count($term_taxonomy_ids), '%d')) . ')';
            $params    = array_merge($params, array_map('intval', $term_taxonomy_ids));
        }

        if (empty($clauses)) {
            return ['', []];
        }

        $where = '(' . implode(' OR ', $clauses) . ')';
        if (!empty($exclude_tt_ids)) {
            $where .= ' AND `term_taxonomy_id` NOT IN (' . implode(',', array_fill(0, count($exclude_tt_ids), '%d')) . ')';
            $params = array_merge($params, array_map('intval', $exclude_tt_ids));
        }

        return [$where, $params];
    }

    /**
     * wp_options rows for a specific set of option names.
     *
     * @param string[] $option_names
     */
    public function optionsQuery(array $option_names, int $offset, int $chunk, ?int $after_id = null): string
    {
        global $wpdb;
        if (empty($option_names)) {
            return '';
        }
        $placeholders = implode(',', array_fill(0, count($option_names), '%s'));

        // $after_id given: keyset paging (see SqlExporter::pageDone(), audit P5-M3).
        if ($after_id !== null) {
            return $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE `option_name` IN ($placeholders) AND `option_id` > %d
                 ORDER BY `option_id`
                 LIMIT %d",
                array_merge([$this->prefix . 'options'], $option_names, [$after_id, $chunk])
            );
        }
        return $wpdb->prepare(
            "SELECT * FROM %i
             WHERE `option_name` IN ($placeholders)
             ORDER BY `option_id`
             LIMIT %d, %d",
            array_merge([$this->prefix . 'options'], $option_names, [$offset, $chunk])
        );
    }

    public function prefix(): string
    {
        return $this->prefix;
    }
}
