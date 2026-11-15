<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Per-row conflict resolution for posts and terms/taxonomy during a
 * selective import, implementing this plugin's default and only
 * fully-supported strategy, 'overwrite_by_slug': match incoming rows to
 * existing destination rows by slug (post_name / term slug) for an
 * in-place update, or keep the source ID for a genuinely new row unless
 * that ID collides with unrelated existing content, in which case it's
 * nulled out so MySQL assigns a fresh one.
 *
 * For posts specifically, overwriteBySlug() also has whole-package
 * awareness ($package_post_ids/$package_post_slugs, populated once by
 * SqlImporter's pre-scan of posts.sql before any row is resolved) so a slug
 * match can never contradict what a DIFFERENT row in the same package is
 * about to do by ID, and vice versa — this is what correctly separates a
 * page duplicated in dev (new ID, old slug) from the original it was
 * duplicated from (same ID, edited to a new slug): the duplicate's slug
 * match is suppressed in favour of the original's own ID, and the original
 * is recognised as an in-place update rather than a spurious new post. Only
 * works when both rows are exported/imported in the SAME package — package-
 * wide knowledge doesn't span separate import jobs.
 *
 * Built for the plugin's actual use case — a dev site as the single source
 * of truth being pushed to a deploy target — not for merging two
 * independently-diverged sites. Under that assumption ID collisions are
 * rare in practice; where one does occur, the newly-assigned ID can't be
 * known ahead of time, so anything that references the old ID by value
 * (not by DB foreign key) can't be resolved for that one row — an accepted,
 * documented limitation rather than a bug, repeated consistently across
 * resolve()/resolveTerm()/resolveTermTaxonomy() below.
 *
 * Every collision/slug lookup is cached per-instance (live_slugs,
 * live_ids, live_term_slugs, etc.) since ConflictResolver is constructed
 * once per import job and reused across every SqlImporter tick for that
 * job — a fresh instance per request would repeat the same full-table
 * scans on every AJAX call.
 *
 * Those full-table scans (live post/term/term_taxonomy ID and slug lists,
 * for slug-collision detection during resolution) are direct $wpdb queries —
 * exactly the memoize-once-per-job design just described exists specifically
 * because they're expensive, so per-call caching wouldn't help and a
 * WP_Query per row would be far more expensive still. Two error_log() calls
 * (pending-ID-capture abandonment) are genuine failure/invariant-violation
 * logging for a data-import tool — needs to survive regardless of WP_DEBUG
 * so a real corrupted-import symptom is diagnosable in production, not
 * routine debug chatter.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.PHP.DevelopmentFunctions.error_log_error_log
class ConflictResolver
{
    /**
     * Post types whose ID collision must still be resolved (fresh ID
     * assigned, never a silent overwrite — see overwriteBySlug()'s own
     * id_in_live branch) but must NEVER be offered to the user as an
     * "ambiguous match" decision. Checked against BOTH sides of a collision:
     *
     * - the INCOMING post's own type — a nav_menu_item/wp_navigation post's
     *   ID is pure internal WordPress plumbing with no portable meaning
     *   across sites (the menu it belongs to is what matters, and that's
     *   recovered separately via term_relationships remapping), so there is
     *   no real question to ask about it at all;
     * - the LIVE post's type at that colliding ID — a `revision` is never a
     *   meaningful "update in place" target, and (this is the actual shape
     *   reported live) a revision row carries its PARENT's post_title, so
     *   showing it here makes an incoming nav_menu_item look like it's
     *   offering to overwrite a named real page ("Home", "My Late
     *   Diagnosis") when it would really overwrite an orphaned revision row.
     *
     * Reported live: a Navigation Menus-only Selective Deploy import onto a
     * real production site presented ~12 rows on the "ambiguous match"
     * screen, one per colliding nav_menu_item post, each showing a real
     * page's title next to a revision's slug ("Home (ID 18370, slug:
     * 9326-revision-v1)") — confirmed via Opus-orchestrated investigation:
     * every source ID was genuinely a nav_menu_item (some with literal
     * `<img>` HTML typed into the Navigation Label field, explaining the
     * images the user saw), colliding purely by coincidental raw numeric ID
     * with WordPress-native revision rows already on the destination
     * (`{parent_ID}-revision-v{n}` is core's own revision slug format, not
     * anything DeployGuard generates). "Update ... in place" would have
     * blindly REPLACE INTO'd that revision row (and wiped/replaced its
     * postmeta) with the menu item's data — a real, one-click data-loss risk
     * with no type check anywhere in the apply path, confirmed end-to-end
     * through TableSwapper::mergeIntoLive()'s default branch. The fresh-ID
     * reassignment `overwriteBySlug()` already does for this case is the
     * correct, safe outcome — only the user-facing PROMPT was wrong. Also
     * worth noting: TableSwapper::upsert() already deletes every
     * live nav_menu_item before the merge loop runs on a menus import, so a
     * nav_menu_item's live-ID "collision" was never a real merge target to
     * begin with.
     */
    private const NON_DECIDABLE_POST_TYPES = ['nav_menu_item', 'wp_navigation', 'revision'];

    /** WordPress core's trashed-post slug suffix — wp_add_trashed_suffix_to_post_name_for_post(), wp-includes/post.php. */
    private const TRASHED_SLUG_SUFFIX = '__trashed';
    /** Core truncates the base slug to this before appending the suffix (same function). */
    private const TRASHED_SLUG_BASE_MAX = 191;

    private string $strategy;

    // Cache live post slugs to avoid repeated queries: [post_type => [slug => ID]]
    private array $live_slugs = [];

    // Cache of all live post IDs (any type) to detect ID collisions for new posts
    private ?array $live_ids = null;

    // Cache of live post title/slug/post_type lookups by ID, for ambiguous-match display —
    // see getLiveRowInfo().
    private array $live_row_info_cache = [];

    // source_id → dest_id map built during overwriteBySlug remapping; used by
    // ImportManager to fix up postmeta post_id values after all posts are imported.
    private array $id_remap = [];

    // Every post ID present anywhere in this package's posts.sql (whether or not it ends
    // up colliding), keyed for O(1) lookup — set once via setPackagePostIds(), populated
    // by SqlImporter's one-time pre-scan of posts.sql (mirrors setPackageTermIds()).
    // overwriteBySlug() uses this so a slug match can never steal a live post's identity
    // away from a DIFFERENT row in the SAME package that's about to claim that exact live
    // ID as its own unchanged identity — see overwriteBySlug()'s docblock for the concrete
    // "duplicated then renamed" scenario this guards against.
    private array $package_post_ids = [];

    // [post_type => [slug => source_id]] for every post in this package — set once via
    // setPackagePostSlugs(), same pre-scan as $package_post_ids. Used to recognize the
    // other half of the same scenario: a row whose own ID already exists live, whose slug
    // no longer matches anything live, but where a DIFFERENT row in this same package has
    // claimed the live post's OLD slug — proof this row is that same live post, just
    // renamed, not a genuinely new/colliding one.
    private array $package_post_slugs = [];

    // Set by overwriteBySlug() when it nulls a row's ID for MySQL to auto-assign (the
    // "renamed copy" collision case — no slug match, but the source ID is occupied by
    // unrelated-by-slug destination content) — the fresh ID isn't known until the
    // corresponding INSERT actually runs, one layer up in SqlImporter. Single-slot: safe
    // because SqlImporter processes exactly one row (resolve -> build INSERT -> execute
    // -> capture) at a time, never interleaved, so there's only ever one row awaiting
    // capture. See captureAssignedId().
    private ?int $pending_insert_id_source = null;

    // Term-id/term_taxonomy_id collisions (see resolveTerm()/resolveTermTaxonomy()) pick a
    // deliberately-computed free ID up front — max(all live ids, all ids anywhere in the
    // package) + 1, incrementing for each subsequent allocation — rather than nulling the
    // column and letting the tmp table's own AUTO_INCREMENT assign one. Confirmed live why
    // that mattered: term 42 ("Dance") collided with an unrelated live term ("Divi-child")
    // and auto-assigned to term_id 43 via the tmp table's counter — but "Fiction" (term_id
    // 43) elsewhere in the very same package was about to use that exact id unchanged, so
    // Fiction's own insert then collided with Dance's row inside the tmp table and silently
    // failed. Only checking against LIVE data (the previous approach) can't catch a
    // collision against another row in the SAME package; only checking against the DB
    // AUTO_INCREMENT counter can't either, since that counter has no idea which ids this
    // package still intends to insert literally. Populated via setPackageTermIds()/
    // setPackageTermTaxonomyIds(), called once by SqlImporter from its existing
    // term_taxonomy.sql pre-scan (see buildTermIdTaxonomyMap()).
    //
    // Known scope limit: a fresh ConflictResolver/SqlImporter pair is created per AJAX
    // tick, so $next_free_term_id/$next_free_tt_id are recomputed from scratch each
    // tick rather than persisted across them (unlike $term_id_remap/$tt_id_remap, which
    // ARE accumulated into job state between ticks). Two collisions landing in
    // DIFFERENT ticks of the same import could theoretically compute the same "next
    // free" id and collide with each other. In practice terms.sql/term_taxonomy.sql are
    // small enough to fit in a single tick for virtually every real export (confirmed:
    // the reported case was 17 rows, well under one chunk), so this isn't reachable
    // today — flagged here rather than silently assumed safe for a future large-package
    // case.
    private array $package_term_ids = [];
    private array $package_term_taxonomy_ids = [];
    private ?int $next_free_term_id = null;
    private ?int $next_free_tt_id = null;

    // Diagnostic: rows seen as "new" (no slug match in live).
    private array $new_posts = [];

    // Diagnostic: term rows whose term_id and/or term_taxonomy_id collided with an
    // unrelated live term, offered as an "Update vs Replace" choice on the Preview
    // screen (see ImportManager::applyAmbiguousTermMatchDecisions()) — mirrors
    // $new_posts's id_collision case. Keyed [taxonomy][source_term_id] so a term_id
    // collision (resolveTerm()) and an independent term_taxonomy_id collision for
    // the same term (resolveTermTaxonomy(), which runs later against the same
    // taxonomy/source_term_id) merge into one combined decision rather than two.
    private array $new_terms = [];

    // Cache of live term name/slug/taxonomy lookups by term_id, for the ambiguous-term
    // Preview display — see getLiveTermInfo(). NOT taxonomy-scoped: a term_id is one
    // global sequence shared by every taxonomy, so the live term occupying a colliding
    // id can belong to any taxonomy at all — the UI needs to show exactly which one.
    private array $live_term_info_cache = [];

    // Cache of live term slugs, scoped per taxonomy: [taxonomy => [slug => term_id]]
    private array $live_term_slugs = [];

    // Cache of all live term_ids (any taxonomy) to detect ID collisions for new terms
    private ?array $live_term_ids = null;

    // source_term_id → dest_term_id map built during resolveTerm(), nested per taxonomy so
    // e.g. a category slug can't collide with an unrelated tag of the same slug; used to
    // remap term_taxonomy.term_id and to resolve nav_menu_locations after import.
    private array $term_id_remap = [];

    // [taxonomy => [slug => dest_term_id]] — same data as $term_id_remap but keyed by slug,
    // since nav_menu_locations is exported/restored by menu slug (term_ids don't survive
    // migration).
    private array $term_slug_map = [];

    // Cache of live term_taxonomy rows, scoped per taxonomy: [taxonomy => [term_id => term_taxonomy_id]]
    private array $live_term_taxonomy = [];

    // Cache of all live term_taxonomy_ids (any taxonomy) to detect ID collisions.
    private ?array $live_term_taxonomy_ids = null;

    // source_term_taxonomy_id → dest_term_taxonomy_id map built during resolveTermTaxonomy();
    // used to remap term_relationships.term_taxonomy_id. Flat (not nested by taxonomy) —
    // term_taxonomy_id is a single global sequence regardless of taxonomy.
    private array $tt_id_remap = [];

    public function __construct(string $strategy = 'overwrite_by_slug')
    {
        $this->strategy = $strategy;
    }

    /**
     * Resolve a single incoming post row against live data.
     *
     * Returns the row to insert (possibly modified), or null to skip the row.
     *
     * @param array $row  wp_posts row from the package.
     * @return array|null Row to insert into temp table, or null to skip.
     */
    public function resolve(array $row): ?array
    {
        switch ($this->strategy) {
            case 'overwrite_by_id':
                return $this->overwriteById($row);

            case 'skip_existing':
                return $this->skipExisting($row);

            case 'create_new':
                return $this->createNew($row);

            case 'overwrite_by_slug':
            default:
                return $this->overwriteBySlug($row);
        }
    }

    /**
     * Returns source_id → dest_id mapping built during slug-matching.
     * ImportManager stores this and uses it to remap postmeta post_id values
     * after the posts tick completes, so postmeta follows the remapped IDs.
     *
     * @return array<int,int>
     */
    public function getIdRemap(): array
    {
        return $this->id_remap;
    }

    /**
     * Full set of post ID values present anywhere in the package's posts.sql (i.e. every
     * post the package will try to insert, whether or not it ends up colliding) — must be
     * known before overwriteBySlug() can safely tell "a different package row legitimately
     * owns this live ID" apart from "nothing in this package claims it". See
     * $package_post_ids's property docblock.
     */
    public function setPackagePostIds(array $post_ids): void
    {
        $this->package_post_ids = array_flip(array_map('intval', $post_ids));
    }

    /** @param array<string,array<string,int>> $slugs_by_type [post_type => [slug => source_id]] */
    public function setPackagePostSlugs(array $slugs_by_type): void
    {
        $this->package_post_slugs = $slugs_by_type;
    }

    /**
     * Called by SqlImporter immediately after executing the INSERT for a row
     * overwriteBySlug() nulled the ID for (a resolved "renamed copy" collision) — records
     * the real, final auto-assigned ID into the same $id_remap every other resolution path
     * already populates, so downstream fixups (postmeta post_id, _thumbnail_id,
     * _menu_item_object_id, post_parent, Divi template refs) pick it up with no changes of
     * their own needed. A no-op whenever nothing is actually pending (the ordinary case,
     * every row that wasn't a collision) — safe to call unconditionally after every posts
     * INSERT.
     */
    public function captureAssignedId(int $insert_id): void
    {
        if ($this->pending_insert_id_source === null) {
            return;
        }
        $this->id_remap[$this->pending_insert_id_source] = $insert_id;
        $this->pending_insert_id_source = null;
    }

    /**
     * Called by SqlImporter when a posts INSERT it expected to succeed (for a row
     * overwriteBySlug() nulled the ID for) instead fails. Without this, the single-slot
     * $pending_insert_id_source (see its own docblock) would stay set and get wrongly
     * consumed by whichever LATER row's captureAssignedId() call happens to run next —
     * mapping that unrelated row's real insert ID against THIS row's source_id in
     * $id_remap, silently corrupting postmeta/_thumbnail_id/_menu_item_object_id fixups
     * for both rows. This row's own remap need is simply lost (it never got inserted),
     * which is logged here so it isn't silent too.
     */
    public function abandonPendingCapture(): void
    {
        if ($this->pending_insert_id_source === null) {
            return;
        }
        error_log('[DEPLOYGUARD] Abandoning pending ID capture for source_id=' . $this->pending_insert_id_source . ' — its INSERT failed, so no id_remap entry was recorded for it.');
        $this->pending_insert_id_source = null;
    }

    /**
     * Full set of term_id values present anywhere in the package's term_taxonomy.sql
     * (i.e. every term the package will try to insert, whether or not it ends up
     * colliding) — must be known before any collision can be safely resolved. See the
     * property docblock above for why.
     */
    public function setPackageTermIds(array $term_ids): void
    {
        $this->package_term_ids = array_map('intval', $term_ids);
    }

    /** Same as setPackageTermIds(), for term_taxonomy_id values. */
    public function setPackageTermTaxonomyIds(array $tt_ids): void
    {
        $this->package_term_taxonomy_ids = array_map('intval', $tt_ids);
    }

    /**
     * Picks a term_id guaranteed free of every live term_id AND every term_id anywhere
     * in this package, for a wp_terms row whose own id collided with an unrelated live
     * term (resolveTerm()'s $id_in_live branch). Known synchronously — no DB round trip
     * needed — so the resulting term_taxonomy row can be pointed at it immediately.
     */
    private function allocateFreeTermId(): int
    {
        if ($this->next_free_term_id === null) {
            $this->termIdExistsInLive(0); // force $live_term_ids to populate
            $live_max = empty($this->live_term_ids) ? 0 : max(array_keys($this->live_term_ids));
            $pkg_max  = empty($this->package_term_ids) ? 0 : max($this->package_term_ids);
            $this->next_free_term_id = max($live_max, $pkg_max) + 1;
        }
        return $this->next_free_term_id++;
    }

    /** Same as allocateFreeTermId(), for term_taxonomy_id. */
    private function allocateFreeTermTaxonomyId(): int
    {
        if ($this->next_free_tt_id === null) {
            $this->termTaxonomyIdExistsInLive(0); // force $live_term_taxonomy_ids to populate
            $live_max = empty($this->live_term_taxonomy_ids) ? 0 : max(array_keys($this->live_term_taxonomy_ids));
            $pkg_max  = empty($this->package_term_taxonomy_ids) ? 0 : max($this->package_term_taxonomy_ids);
            $this->next_free_tt_id = max($live_max, $pkg_max) + 1;
        }
        return $this->next_free_tt_id++;
    }

    public function getNewPosts(): array
    {
        return $this->new_posts;
    }

    /**
     * Returns [taxonomy => [source_term_id => diagnostic]] accumulated during
     * resolveTerm()/resolveTermTaxonomy() this instance's lifetime — the term-side
     * equivalent of getNewPosts(). ImportManager accumulates this across ticks for
     * the Preview screen's ambiguous_term_matches.
     *
     * @return array<string,array<int,array>>
     */
    public function getNewTerms(): array
    {
        return $this->new_terms;
    }

    /**
     * Returns [taxonomy => [source_term_id => dest_term_id]] mapping built during
     * resolveTerm(). Used to rewrite term_taxonomy.term_id so it follows the resolved term.
     *
     * @return array<string,array<int,int>>
     */
    public function getTermRemap(): array
    {
        return $this->term_id_remap;
    }

    /**
     * Returns [taxonomy => [slug => dest_term_id]] mapping built during resolveTerm().
     * nav_menu_locations is exported/restored by menu slug (source term_ids don't survive
     * migration), so this is what ImportManager uses to resolve the final term_id for each
     * location assignment (via the 'nav_menu' slice).
     *
     * @return array<string,array<string,int>>
     */
    public function getTermSlugMap(): array
    {
        return $this->term_slug_map;
    }

    /**
     * Returns source_term_taxonomy_id → dest_term_taxonomy_id mapping built during
     * resolveTermTaxonomy(). Used to remap term_relationships.term_taxonomy_id once all
     * terms (any taxonomy) are resolved.
     *
     * @return array<int,int>
     */
    public function getTermTaxonomyRemap(): array
    {
        return $this->tt_id_remap;
    }

    /**
     * True when $live_slug is exactly $incoming_slug with WordPress core's own
     * trashed-post suffix appended (wp_add_trashed_suffix_to_post_name_for_post(),
     * wp-includes/post.php: "{slug}__trashed", or "{slug truncated to 191
     * chars}__trashed" once the base would otherwise exceed core's own
     * _truncate_post_slug(191) limit). Public and static deliberately — this is
     * exercised directly by a standing regression test, not just indirectly via
     * overwriteBySlug().
     *
     * Only ever answers the trashed case: a live slug with no "__trashed" suffix
     * at all is out of scope for this helper and returns false, same as any other
     * genuine mismatch.
     */
    public static function isSameSlugIgnoringTrashSuffix(string $live_slug, string $incoming_slug): bool
    {
        if ($incoming_slug === '') {
            return false;
        }
        if (substr($live_slug, -strlen(self::TRASHED_SLUG_SUFFIX)) !== self::TRASHED_SLUG_SUFFIX) {
            return false;
        }
        $base = substr($live_slug, 0, -strlen(self::TRASHED_SLUG_SUFFIX));
        if ($base === $incoming_slug) {
            return true;
        }
        if (strlen($incoming_slug) > self::TRASHED_SLUG_BASE_MAX
            && $base === substr($incoming_slug, 0, self::TRASHED_SLUG_BASE_MAX)
        ) {
            return true;
        }
        return false;
    }

    /**
     * "Overwrite by ID": keeps the incoming post's ID, so the import replaces
     * the live post with that ID — but only when that live row is the same
     * post type (or nothing is there). A different kind of content at that ID
     * (an order, a product, another post type) is never overwritten: the
     * incoming post gets a fresh ID instead, tracked through the same
     * pending-capture/id_remap path as overwriteBySlug()'s collisions so its
     * postmeta and references still follow it (audit P3-H2).
     */
    private function overwriteById(array $row): array
    {
        $post_type = $row['post_type'] ?? 'post';
        $source_id = (int) ($row['ID'] ?? 0);
        if (!$source_id || !$this->idExistsInLive($source_id)) {
            return $row;
        }
        $live_info = $this->getLiveRowInfo($source_id);
        if ($live_info !== null && ($live_info['post_type'] ?? '') === $post_type) {
            return $row;
        }

        if ($this->pending_insert_id_source !== null) {
            error_log('[DEPLOYGUARD] overwriteById(): pending_insert_id_source was already set (source_id=' . $this->pending_insert_id_source . ') when resolving source_id=' . $source_id . '.');
        }
        $row['ID'] = null;
        $this->pending_insert_id_source = $source_id;
        $this->new_posts[] = [
            'type'             => $post_type,
            'slug'             => $row['post_name'] ?? '',
            'source_id'        => $source_id,
            'id_collision'     => true,
            'assigned_id'      => null,
            'source_title'     => $row['post_title'] ?? '',
            'live_title'       => $live_info['post_title'] ?? '',
            'live_slug'        => $live_info['post_name'] ?? '',
            'live_post_type'   => $live_info['post_type'] ?? '',
            'live_post_status' => $live_info['post_status'] ?? '',
            'decidable'        => false, // different post type — never offered as "update in place"
        ];
        return $row;
    }

    private function overwriteBySlug(array $row): array
    {
        $post_type = $row['post_type'] ?? 'post';
        $slug      = $row['post_name'] ?? '';
        $source_id = (int) ($row['ID'] ?? 0);
        $live_id   = $this->findLiveId($slug, $post_type);

        // A slug match doesn't win when a DIFFERENT row in this same package is about to
        // claim that exact live ID as its own unchanged identity — e.g. a page duplicated
        // in dev keeps the original's old slug while the edited original keeps its own ID
        // under a new slug. Left unchecked, the duplicate's slug match would silently
        // overwrite the live page out from under the row that's actually still that same
        // page by ID (confirmed as the root cause of a real reported "duplicate steals the
        // original's identity" bug). See $package_post_ids's docblock.
        if ($live_id && $live_id !== $source_id && isset($this->package_post_ids[$live_id])) {
            $live_id = null;
        }

        if ($live_id) {
            $row['ID'] = $live_id; // remap to destination ID so REPLACE updates the right row
            // Track remap so ImportManager can update postmeta post_id values after all posts imported.
            if ($source_id && $source_id !== $live_id) {
                $this->id_remap[$source_id] = $live_id;
            }
            return $row;
        }

        $id_in_live = $source_id && $this->idExistsInLive($source_id);
        $live_info  = $id_in_live ? $this->getLiveRowInfo($source_id) : null;
        // Whether the live row at this ID is the same KIND of content. Every
        // in-place update below requires it: the same ID on a live site can
        // belong to anything — an order (WooCommerce stores them as posts
        // unless HPOS is on), a product, another page — and REPLACE INTO
        // would overwrite it wholesale (audit P3-H1).
        $same_type_live = $live_info !== null && ($live_info['post_type'] ?? '') === $post_type;

        if ($id_in_live && $slug === '' && $same_type_live) {
            // Empty slug — can't match by slug, but the same ID already exists in the
            // destination as the same post type (it's the same row from the original
            // copy). Treat as an in-place update: keep the source ID so REPLACE INTO
            // overwrites the correct dest row and postmeta at post_id=source_id stays
            // correctly associated. A different post type at that ID falls through to
            // the collision handling below and gets a fresh ID.
            return $row;
        }

        // No slug match. If the source ID already exists in the destination (a DIFFERENT post
        // owns that ID), set ID to NULL so MySQL auto-assigns a fresh ID rather than silently
        // replacing unrelated content. NULL for an AUTO_INCREMENT column triggers auto-increment.
        if ($id_in_live) {

            // The destination's row at this exact ID is the SAME object, just sitting in the
            // Trash: WordPress rewrites a trashed post's post_name to "{slug}__trashed"
            // (wp_add_trashed_suffix_to_post_name_for_post()), which is why loadSlugs()'s
            // slug match above couldn't find it — the trash filter hides it AND the stored
            // slug no longer equals the incoming one. Same ID + same post_type + same base
            // slug is conclusive, so update in place rather than flagging a spurious
            // collision. Confirmed live: 12 Divi Theme Builder posts trashed on a deploy
            // target, each carrying core's own _wp_desired_post_slug proof of identity.
            if (($live_info['post_type'] ?? '') === $post_type
                && self::isSameSlugIgnoringTrashSuffix($live_info['post_name'] ?? '', $slug)
            ) {
                return $row; // keep source_id — REPLACE INTO updates (and un-trashes) the correct row
            }

            // The other half of the "duplicated then renamed" scenario above: this row's own
            // ID already exists live, and its own slug no longer matches anything live — but
            // if the live post CURRENTLY at that ID has a slug that a DIFFERENT row in this
            // same package has claimed (that other row is the duplicate, matched via the
            // suppression above), then this row is provably that same live post, just
            // renamed. Update it in place instead of flagging a spurious new-post/collision.
            $live_slug = $live_info['post_name'] ?? '';
            if ($same_type_live
                && $live_slug !== ''
                && isset($this->package_post_slugs[$post_type][$live_slug])
                && $this->package_post_slugs[$post_type][$live_slug] !== $source_id
            ) {
                return $row; // keep source_id — REPLACE INTO updates the correct dest row in place
            }

            // Canary: should be impossible now that SqlImporter always calls
            // abandonPendingCapture() on a failed posts INSERT (see that method's
            // docblock) — if this ever fires, a prior row's pending capture leaked
            // into this one and its id_remap entry may already be wrong.
            if ($this->pending_insert_id_source !== null) {
                error_log('[DEPLOYGUARD] overwriteBySlug(): pending_insert_id_source was already set (source_id=' . $this->pending_insert_id_source . ') when resolving source_id=' . $source_id . ' — a previous row\'s capture may have leaked.');
            }
            $row['ID'] = null;
            // The auto-assigned ID isn't known until the INSERT actually runs — flag this
            // source_id as awaiting capture so captureAssignedId() can record the real final
            // ID into $id_remap once SqlImporter executes the statement this row becomes.
            // Without this, anything referencing the source_id by value (postmeta like
            // _thumbnail_id/_menu_item_object_id, not a real FK) would keep pointing at the
            // old ID forever — this was the actual root cause behind a renamed-copy page
            // (same ID, new slug) silently breaking its own menu link on re-import. Default
            // outcome (no decision made): treated as a new, separate page — the safe default,
            // unless the Preview screen's "ambiguous match" decision (see ImportManager::
            // applyAmbiguousMatchDecisions()) later chooses to merge it back into the
            // original instead.
            $this->pending_insert_id_source = $source_id;
        }
        $this->new_posts[] = [
            'type'          => $row['post_type'] ?? '?',
            'slug'          => $slug,
            'source_id'     => $source_id,
            'id_collision'  => $id_in_live,
            'assigned_id'   => $row['ID'],
            // Present only when id_collision is true — what this row's source ID currently
            // holds on the destination, so the Preview screen can show the user exactly
            // what "update in place" would overwrite. See ImportManager's ambiguous-match
            // preview/decision handling.
            'source_title'  => $row['post_title'] ?? '',
            'live_title'    => $live_info['post_title'] ?? '',
            'live_slug'     => $live_info['post_name'] ?? '',
            'live_post_type' => $live_info['post_type'] ?? '',
            'live_post_status' => $live_info['post_status'] ?? '',
            // Same creation date as the live post at this ID: a renamed page keeps
            // its original date, while two pages created separately on each site
            // practically never share it to the second. The Preview pre-selects
            // "update in place" when true, "create as new" otherwise (2026-11-15).
            'same_created'  => $id_in_live && $same_type_live && self::sameCreationDate($row, (array) $live_info),
            // Whether this collision is actually worth asking the user
            // about — id_collision above stays true regardless (it's still
            // the signal that drives the fresh-ID reassignment/console
            // diagnostic), this is purely about whether ImportManager
            // should surface it on the Preview screen at all. See
            // NON_DECIDABLE_POST_TYPES's own docblock.
            // Same post type required: choosing "update in place" turns this
            // row back into a whole-row REPLACE of whatever is live at that
            // ID, so a different kind of content there (an order, a product)
            // must never be offered (audit P3-H1). ImportManager only acts on
            // rows marked decidable (applyAmbiguousMatchDecisions()).
            'decidable' => $id_in_live
                && $same_type_live
                && !in_array($post_type, self::NON_DECIDABLE_POST_TYPES, true)
                && !in_array($live_info['post_type'] ?? '', self::NON_DECIDABLE_POST_TYPES, true),
        ];
        return $row;
    }

    /**
     * Whether two post rows were created at the same moment: post_date_gmt when
     * both have one, else post_date (a draft never published keeps
     * post_date_gmt at all zeros, so two unrelated drafts would "match" on it).
     * Empty or zero dates never match.
     */
    private static function sameCreationDate(array $incoming, array $live): bool
    {
        $zero  = '0000-00-00 00:00:00';
        $in_g  = (string) ($incoming['post_date_gmt'] ?? '');
        $lv_g  = (string) ($live['post_date_gmt'] ?? '');
        if ($in_g !== '' && $lv_g !== '' && $in_g !== $zero && $lv_g !== $zero) {
            return $in_g === $lv_g;
        }
        $in_l = (string) ($incoming['post_date'] ?? '');
        $lv_l = (string) ($live['post_date'] ?? '');
        return $in_l !== '' && $in_l !== $zero && $in_l === $lv_l;
    }

    /**
     * One-shot lookup of a live post's basic display info by ID, for the ambiguous-match
     * collision case above — cached per-instance since the same ID is only ever looked up
     * once per row (no repeat-query risk, but cheap insurance against a pathological package
     * with duplicate source IDs).
     *
     * @return array{post_title:string,post_name:string,post_type:string,post_status:string,post_date:string,post_date_gmt:string}|null
     */
    private function getLiveRowInfo(int $id): ?array
    {
        if (array_key_exists($id, $this->live_row_info_cache)) {
            return $this->live_row_info_cache[$id];
        }
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT post_title, post_name, post_type, post_status, post_date, post_date_gmt FROM `{$wpdb->posts}` WHERE ID = %d",
                $id
            ),
            ARRAY_A
        );
        $this->live_row_info_cache[$id] = $row ?: null;
        return $this->live_row_info_cache[$id];
    }

    /**
     * One-shot lookup of a live term's name/slug/taxonomy by term_id, for the
     * ambiguous-term collision case — mirrors getLiveRowInfo() for posts. NOT
     * taxonomy-scoped: a term_id is one global sequence shared by every taxonomy,
     * so the live term occupying a colliding id can belong to any taxonomy at
     * all — the Preview screen needs to show exactly which one so "Replace"
     * isn't a blind choice.
     *
     * @return array{name:string,slug:string,taxonomy:string}|null
     */
    private function getLiveTermInfo(int $id): ?array
    {
        if (array_key_exists($id, $this->live_term_info_cache)) {
            return $this->live_term_info_cache[$id];
        }
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT t.name, t.slug, tt.taxonomy FROM `{$wpdb->prefix}terms` t
                 INNER JOIN `{$wpdb->prefix}term_taxonomy` tt ON t.term_id = tt.term_id
                 WHERE t.term_id = %d",
                $id
            ),
            ARRAY_A
        );
        $this->live_term_info_cache[$id] = $row ?: null;
        return $this->live_term_info_cache[$id];
    }

    /**
     * Resolve a single incoming wp_terms row against live data, scoped to its taxonomy (a
     * category slug can't match/collide with an unrelated tag or nav_menu of the same slug).
     *
     * Mirrors overwriteBySlug(): match by slug within the given taxonomy; if found, remap to
     * the destination's existing term_id (in-place update, since real associations already
     * point at that term_id there). If not found, keep the source term_id unless it collides
     * with an UNRELATED live term (term_id is a single sequence shared by every taxonomy —
     * category, tag, another menu, etc.), in which case null it out so MySQL auto-assigns a
     * fresh ID. Without this, TableSwapper's blind `REPLACE INTO` would silently overwrite
     * whichever unrelated live term already owns that term_id.
     *
     * @param array  $row      wp_terms row from the package (term_id, name, slug, term_group).
     * @param string $taxonomy The taxonomy this term belongs to (from the package's
     *                         term_taxonomy.sql — see SqlImporter's pre-scan).
     * @return array Row to insert into the temp table.
     */
    public function resolveTerm(array $row, string $taxonomy): array
    {
        $slug      = $row['slug'] ?? '';
        $source_id = (int) ($row['term_id'] ?? 0);
        $live_id   = $this->findLiveTermIdBySlug($slug, $taxonomy);

        // Menus: a slug match onto a live ID that another incoming menu uses
        // as its own source ID is skipped (that menu keeps the ID, see the
        // nav_menu branch below). Happens when the source gave a destination
        // menu's slug to a different menu; both would otherwise land on one ID.
        if ($live_id && $taxonomy === 'nav_menu' && $live_id !== $source_id
            && in_array($live_id, $this->package_term_ids, true)) {
            $live_id = null;
        }

        if ($live_id) {
            $row['term_id'] = $live_id;
            if ($source_id && $source_id !== $live_id) {
                $this->term_id_remap[$taxonomy][$source_id] = $live_id;
            }
            if ($slug !== '') {
                $this->term_slug_map[$taxonomy][$slug] = $live_id;
            }
            return $row;
        }

        $id_in_live = $source_id && $this->termIdExistsInLive($source_id);
        if ($id_in_live && $taxonomy === 'nav_menu' && $this->liveTermIdIsOnlyNavMenu($source_id)) {
            // A menu whose ID is taken on the destination only by another menu
            // keeps its source ID, with no Preview prompt: a menu import backs up
            // and deletes EVERY live menu before merging (TableSwapper::
            // backupStaleMenus(), restored by Rollback), so the ID is free by the
            // time this row lands. A fresh ID ("Update", the old default) only
            // broke things that store the menu's ID (Navigation Menu widgets,
            // Divi Menu modules), and asking was pointless either way.
            if ($slug !== '') {
                $this->term_slug_map[$taxonomy][$slug] = $source_id;
            }
            return $row;
        }
        if ($id_in_live) {
            // Source ID collides with an unrelated live term — allocate a genuinely
            // free one (see allocateFreeTermId()'s docblock for why this can't just be
            // nulled and left to the tmp table's AUTO_INCREMENT). Recorded as an
            // ambiguous match (getNewTerms()) so the Preview screen can offer an
            // explicit "Replace" opt-in, mirroring posts' id_collision case in
            // overwriteBySlug() — default outcome (no decision made) is this safe
            // fresh-id allocation, never touching the destination's colliding term.
            $new_id = $this->allocateFreeTermId();
            $row['term_id'] = $new_id;
            if ($source_id) {
                $this->term_id_remap[$taxonomy][$source_id] = $new_id;
            }
            $live_info = $this->getLiveTermInfo($source_id);
            $this->new_terms[$taxonomy][$source_id] = array_merge(
                $this->new_terms[$taxonomy][$source_id] ?? [],
                [
                    'taxonomy'         => $taxonomy,
                    'source_term_id'   => $source_id,
                    'source_name'      => $row['name'] ?? '',
                    'source_slug'      => $slug,
                    'assigned_term_id' => $new_id,
                    'live_name'        => $live_info['name'] ?? '',
                    'live_slug'        => $live_info['slug'] ?? '',
                    'live_taxonomy'    => $live_info['taxonomy'] ?? '',
                ]
            );
        } elseif ($slug !== '') {
            // Free ID kept as-is — final ID already known, record it now.
            $this->term_slug_map[$taxonomy][$slug] = $source_id;
        }
        return $row;
    }

    /**
     * Fallback for a wp_terms row whose taxonomy couldn't be determined from the package
     * (a shared term_id with no matching row in term_taxonomy.sql — rare on any WP site
     * migrated since the 4.3 shared-term split, but not impossible). Only checks for an ID
     * collision, since slug matching needs a taxonomy to scope against — same accepted-
     * limitation spirit as the collision case in resolveTerm() above.
     *
     * @param array $row wp_terms row from the package.
     * @return array Row to insert into the temp table.
     */
    public function resolveTermUnknownTaxonomy(array $row): array
    {
        $source_id = (int) ($row['term_id'] ?? 0);
        if ($source_id && $this->termIdExistsInLive($source_id)) {
            $row['term_id'] = null;
        }
        return $row;
    }

    /**
     * Resolve a single incoming wp_term_taxonomy row against live data. The row's own
     * `taxonomy` column drives resolution — no separate taxonomy lookup needed here.
     *
     * @param array $row  wp_term_taxonomy row from the package.
     * @return array Row to insert into the temp table.
     */
    public function resolveTermTaxonomy(array $row): array
    {
        $taxonomy       = $row['taxonomy'] ?? '';
        $source_term_id = (int) ($row['term_id'] ?? 0);
        $source_tt_id   = (int) ($row['term_taxonomy_id'] ?? 0);

        // Rewrite the term_id FK to whatever resolveTerm() decided for this term.
        $final_term_id  = $this->term_id_remap[$taxonomy][$source_term_id] ?? $source_term_id;
        $row['term_id'] = $final_term_id;

        // wp_term_taxonomy has a UNIQUE key on (term_id, taxonomy) — if a live term_taxonomy
        // row already exists for this (now-resolved) term_id, its term_taxonomy_id MUST be
        // reused, or inserting a second row for the same term_id would corrupt the migration.
        $live_tt_id = $this->findLiveTermTaxonomyId($final_term_id, $taxonomy);
        if ($live_tt_id) {
            $row['term_taxonomy_id'] = $live_tt_id;
            if ($source_tt_id && $source_tt_id !== $live_tt_id) {
                $this->tt_id_remap[$source_tt_id] = $live_tt_id;
            }
            return $row;
        }

        $tt_id_in_live = $source_tt_id && $this->termTaxonomyIdExistsInLive($source_tt_id);
        if ($tt_id_in_live) {
            // Source term_taxonomy_id collides with an unrelated live row — allocate a
            // genuinely free one, same reasoning as resolveTerm() above. Merged into
            // the same ambiguous-match entry as any term_id collision already recorded
            // for this term (they're independent checks, but the Preview screen offers
            // one combined "Update vs Replace" decision per term) — created fresh here
            // if term_id itself didn't collide but term_taxonomy_id independently did,
            // in which case source_name/live_name are left blank (this run never saw
            // the term's own name/slug, only its term_taxonomy row) — an accepted,
            // rare-edge-case limitation rather than a bug.
            $new_tt_id = $this->allocateFreeTermTaxonomyId();
            $row['term_taxonomy_id'] = $new_tt_id;
            if ($source_tt_id) {
                $this->tt_id_remap[$source_tt_id] = $new_tt_id;
            }
            $this->new_terms[$taxonomy][$source_term_id] = array_merge(
                $this->new_terms[$taxonomy][$source_term_id] ?? [
                    'taxonomy'         => $taxonomy,
                    'source_term_id'   => $source_term_id,
                    'source_name'      => '',
                    'source_slug'      => '',
                    'assigned_term_id' => $final_term_id,
                    'live_name'        => '',
                    'live_slug'        => '',
                    'live_taxonomy'    => '',
                ],
                [
                    'assigned_tt_id' => $new_tt_id,
                    'source_tt_id'   => $source_tt_id,
                ]
            );
        }
        return $row;
    }

    private function skipExisting(array $row): ?array
    {
        $live_id = $this->findLiveId($row['post_name'] ?? '', $row['post_type'] ?? 'post');
        return $live_id ? null : $row;
    }

    private function createNew(array $row): array
    {
        $slug = ($row['post_name'] ?? 'post') . '-imported-' . time();
        $row['post_name']   = $slug;
        $row['post_status'] = 'draft';
        $row['ID'] = null; // NULL triggers AUTO_INCREMENT in positional INSERT
        return $row;
    }

    private function findLiveId(string $slug, string $post_type): ?int
    {
        if (empty($slug)) {
            return null;
        }

        if (!isset($this->live_slugs[$post_type])) {
            $this->loadSlugs($post_type);
        }

        return $this->live_slugs[$post_type][$slug] ?? null;
    }

    private function loadSlugs(string $post_type): void
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_name FROM `{$wpdb->prefix}posts`
                 WHERE post_type = %s AND post_status != 'trash'",
                $post_type
            ),
            ARRAY_A
        );
        $this->live_slugs[$post_type] = [];
        foreach ($rows as $r) {
            $this->live_slugs[$post_type][$r['post_name']] = (int) $r['ID'];
        }
    }

    private function idExistsInLive(int $id): bool
    {
        if ($this->live_ids === null) {
            global $wpdb;
            $ids = $wpdb->get_col("SELECT ID FROM `{$wpdb->prefix}posts`");
            $this->live_ids = array_flip(array_map('intval', $ids));
        }
        return isset($this->live_ids[$id]);
    }

    private function findLiveTermIdBySlug(string $slug, string $taxonomy): ?int
    {
        if (empty($slug)) {
            return null;
        }
        if (!isset($this->live_term_slugs[$taxonomy])) {
            $this->loadTermSlugs($taxonomy);
        }
        return $this->live_term_slugs[$taxonomy][$slug] ?? null;
    }

    private function loadTermSlugs(string $taxonomy): void
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.term_id, t.slug FROM `{$wpdb->prefix}terms` t
                 INNER JOIN `{$wpdb->prefix}term_taxonomy` tt ON t.term_id = tt.term_id
                 WHERE tt.taxonomy = %s",
                $taxonomy
            ),
            ARRAY_A
        );
        $this->live_term_slugs[$taxonomy] = [];
        foreach ($rows as $r) {
            $this->live_term_slugs[$taxonomy][$r['slug']] = (int) $r['term_id'];
        }
    }

    private function termIdExistsInLive(int $id): bool
    {
        if ($this->live_term_ids === null) {
            global $wpdb;
            $ids = $wpdb->get_col("SELECT term_id FROM `{$wpdb->prefix}terms`");
            $this->live_term_ids = array_flip(array_map('intval', $ids));
        }
        return isset($this->live_term_ids[$id]);
    }

    private function findLiveTermTaxonomyId(int $term_id, string $taxonomy): ?int
    {
        if (!isset($this->live_term_taxonomy[$taxonomy])) {
            $this->loadTermTaxonomy($taxonomy);
        }
        return $this->live_term_taxonomy[$taxonomy][$term_id] ?? null;
    }

    private function loadTermTaxonomy(string $taxonomy): void
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT term_id, term_taxonomy_id FROM `{$wpdb->prefix}term_taxonomy` WHERE taxonomy = %s",
                $taxonomy
            ),
            ARRAY_A
        );
        $this->live_term_taxonomy[$taxonomy] = [];
        foreach ($rows as $r) {
            $this->live_term_taxonomy[$taxonomy][(int) $r['term_id']] = (int) $r['term_taxonomy_id'];
        }
    }

    /**
     * True when every live term_taxonomy row for this term_id is a nav_menu
     * (and there is at least one). A term shared with a category/tag (pre-4.3
     * shared terms) or a non-menu term returns false, so its collision still
     * goes to the Preview prompt.
     */
    private function liveTermIdIsOnlyNavMenu(int $term_id): bool
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total, SUM(`taxonomy` = 'nav_menu') AS menus
                 FROM `{$wpdb->prefix}term_taxonomy` WHERE `term_id` = %d",
                $term_id
            ),
            ARRAY_A
        );
        return $row && (int) $row['total'] > 0 && (int) $row['total'] === (int) $row['menus'];
    }

    private function termTaxonomyIdExistsInLive(int $id): bool
    {
        if ($this->live_term_taxonomy_ids === null) {
            global $wpdb;
            $ids = $wpdb->get_col("SELECT term_taxonomy_id FROM `{$wpdb->prefix}term_taxonomy`");
            $this->live_term_taxonomy_ids = array_flip(array_map('intval', $ids));
        }
        return isset($this->live_term_taxonomy_ids[$id]);
    }
}
