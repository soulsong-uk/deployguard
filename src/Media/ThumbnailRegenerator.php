<?php

namespace DeployGuard\Media;

use DeployGuard\Runtime\ServerLimits;

defined('ABSPATH') || exit;

/**
 * Detects and repairs attachments whose registered image sizes
 * (_wp_attachment_metadata's 'sizes' array) are missing on disk, and
 * regenerates them via WordPress's own wp_generate_attachment_metadata().
 *
 * Shared by three callers that all need the same detect-then-regenerate
 * logic: ImportManager's live in-admin Full Restore tick (a backup made with
 * "Include Image Sizes" unchecked needs its sizes rebuilt once files+DB are
 * back), the standalone installer's WP-Cron-scheduled background pass (same
 * reason, different restore path), and a manual "Regenerate Missing Image
 * Sizes" button on the Settings page (fallback for when either automatic
 * path didn't complete — WP-Cron not firing, a tick left mid-way, or images
 * missing for any unrelated reason).
 *
 * Detection is self-contained (never trusts an export-time list of "which
 * attachments were affected") — it just checks what's actually on disk
 * against what the database expects, so it safely no-ops on a backup that
 * already included every size, and self-heals regardless of why a file is
 * missing.
 *
 * Regenerating reflects whatever image sizes are registered on THIS site at
 * the time it runs (core defaults plus any active theme/plugin's own
 * add_image_size() calls) — if the destination is missing a plugin/theme the
 * source had, a size only that plugin registered simply won't be recreated.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
class ThumbnailRegenerator
{
    const SCAN_MAX_SECONDS = 5.0;
    // Caps how many missing attachments a single scan hands back to the
    // caller for regeneration, independent of the time budget above. Without
    // this, a package with every size stripped (this feature's own primary
    // use case) returns every attachment in one go — thousands of IDs — and
    // regenerateBatch() (real image-editor work per ID) reliably exceeds
    // max_execution_time on that first batch. Confirmed during review: this
    // caused the standalone installer's WP-Cron pass to fatal on every run
    // and never make progress, since its resume cursor was only persisted
    // AFTER regenerateBatch() — see regenerateBatch()'s own docblock and
    // every caller's ordering for the other half of that fix.
    //
    // Lowered from 20 — measured live against a real site with a lot of
    // registered sizes (Divi + WooCommerce + several other plugins, 15-21
    // sizes per attachment): mean real regen cost was ~690ms/attachment of
    // pure image-editor work alone, before WordPress's own overhead or
    // writing the files. 20 x 690ms already eats nearly all of
    // REGEN_MAX_SECONDS with zero margin, so most batches on a site like
    // that never finished — see regenerateBatch()'s 'unreached_ids' for how
    // that's now handled correctly even when it happens, but a batch that
    // can actually complete within budget converges faster and re-scans
    // less redundantly than one that constantly overruns.
    const MAX_MISSING_PER_SCAN = 8;

    // Scoped regeneration (after an import that brought in only a few media
    // files): at most this many attachment IDs are scoped; above that the
    // caller falls back to the full-library scan.
    const SCOPED_MAX_IDS   = 1000;
    // At most this many ZIP media entries are enumerated to derive that ID list.
    const SCOPED_MAX_PATHS = 5000;
    // Non-autoloaded option holding the current scope (ids/total/created_at).
    const SCOPE_OPTION     = 'deployguard_thumbnail_regen_scope';
    // A scope older than this (seconds) is ignored as stale.
    const SCOPE_MAX_AGE    = 3600;

    /**
     * Resumable, budget-bounded scan for attachments with at least one
     * missing generated-size file, walking attachment posts newest-ID
     * first, so a run works through recently added media before older
     * archive content — the newest uploads are the ones most likely to
     * still be actively referenced/noticed if something's missing.
     * Attachment IDs are assigned at creation time and DeployGuard's own
     * import preserves a source site's IDs where possible, so "highest ID
     * first" reliably tracks "most recently dated first" in practice,
     * without needing a separate date-based cursor (which would need
     * compound keyset pagination across post_date ties to stay correctly
     * resumable — not worth the added complexity/risk for what's ultimately
     * a prioritization nicety, not a correctness requirement).
     *
     * @param int   $after_id Resume point — only attachments with ID < this are checked; 0 (the default, and every genuine "start fresh" call) means start from the highest ID.
     * @param float $maxSeconds
     * @param int[]|null $only_ids When given, only these attachment IDs (sorted DESC) are considered instead of the whole library, and `done` means the scoped list is exhausted.
     * @return array{done: bool, last_id: int, missing_ids: int[], checked: int, editor_incapable: int}
     */
    public function scanForMissing(int $after_id = 0, float $maxSeconds = self::SCAN_MAX_SECONDS, ?array $only_ids = null): array
    {
        global $wpdb;

        $upload_dir = wp_get_upload_dir();
        $base_dir   = rtrim($upload_dir['basedir'], '/\\');

        $start             = microtime(true);
        $missing_ids       = [];
        $checked           = 0;
        $editor_incapable  = 0;
        $last_id           = $after_id;

        // Small pages of attachment IDs at a time rather than loading the
        // whole media library's IDs into memory up front — mirrors this
        // codebase's other resumable-scan conventions (FileExporter::scanChunk()).
        while ((microtime(true) - $start) < $maxSeconds) {
            $page = $this->fetchScanPage($last_id, $only_ids);

            if ($page['exhausted']) {
                return ['done' => true, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked, 'editor_incapable' => $editor_incapable];
            }

            // Scoped page whose candidate IDs no longer exist as attachments:
            // still advance the cursor past them, or the scan never ends.
            if (empty($page['ids'])) {
                $last_id = $page['cursor_floor'];
                continue;
            }

            $rows = array_map(static fn($id): object => (object) ['ID' => $id], $page['ids']);

            // Primes the post-meta cache for this page in one query instead of
            // one per attachment inside hasMissingSize()'s wp_get_attachment_metadata()
            // call — most of a page's time was otherwise spent on per-row DB
            // round trips rather than actual checking.
            update_meta_cache('post', array_map(static fn($r): int => (int) $r->ID, $rows));

            foreach ($rows as $row) {
                $id      = (int) $row->ID;
                $last_id = $id;
                $checked++;

                $reason = null;
                if ($this->hasMissingSize($id, $base_dir, $reason)) {
                    $missing_ids[] = $id;
                    if (count($missing_ids) >= self::MAX_MISSING_PER_SCAN) {
                        return ['done' => false, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked, 'editor_incapable' => $editor_incapable];
                    }
                } elseif ($reason === 'editor_incapable') {
                    // Not "missing" (attempting regeneration would just fail
                    // identically forever, same reasoning as an unrepairable
                    // missing original), but worth telling the admin about
                    // rather than leaving silently invisible like audio/video
                    // legitimately are — see wouldGenerateAnySize()'s own
                    // docblock for what this specifically means.
                    $editor_incapable++;
                }

                if ((microtime(true) - $start) >= $maxSeconds) {
                    return ['done' => false, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked, 'editor_incapable' => $editor_incapable];
                }
            }
        }

        return ['done' => false, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked, 'editor_incapable' => $editor_incapable];
    }

    /**
     * One page of attachment IDs to examine, newest first.
     *
     * @param int[]|null $only_ids Scoped ID list (sorted DESC), or null for the whole library.
     * @return array{ids: int[], exhausted: bool, cursor_floor: int}
     */
    private function fetchScanPage(int $last_id, ?array $only_ids): array
    {
        global $wpdb;

        if ($only_ids === null) {
            // $last_id === 0 only ever means "genuinely starting fresh" (see
            // scanForMissing()'s docblock) — PHP_INT_MAX as the upper bound then
            // matches every real attachment ID, i.e. no bound at all.
            $cursor = $last_id > 0 ? $last_id : PHP_INT_MAX;
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID FROM `{$wpdb->posts}`
                 WHERE post_type = 'attachment' AND ID < %d
                 ORDER BY ID DESC LIMIT 200",
                $cursor
            ));

            return [
                'ids'          => array_map(static fn($r): int => (int) $r->ID, (array) $rows),
                'exhausted'    => empty($rows),
                'cursor_floor' => 0,
            ];
        }

        $candidates = [];
        foreach ($only_ids as $id) {
            $id = (int) $id;
            if ($last_id > 0 && $id >= $last_id) {
                continue;
            }
            $candidates[] = $id;
            if (count($candidates) >= 200) {
                break;
            }
        }

        if (empty($candidates)) {
            return ['ids' => [], 'exhausted' => true, 'cursor_floor' => 0];
        }

        $placeholders = implode(',', array_fill(0, count($candidates), '%d'));
        // Placeholder list built from array_fill(); every value goes through prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID FROM %i WHERE post_type = 'attachment' AND ID IN ({$placeholders}) ORDER BY ID DESC",
            array_merge([$wpdb->posts], $candidates)
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return [
            'ids'          => array_map(static fn($r): int => (int) $r->ID, (array) $rows),
            'exhausted'    => false,
            'cursor_floor' => min($candidates),
        ];
    }

    /**
     * Maps relative upload paths (as found in an import package) to attachment
     * IDs via _wp_attached_file. A generated-size filename
     * ("photo-150x150.jpg") also maps to its original ("photo.jpg").
     *
     * @param string[] $rel_paths
     * @return int[] Unique IDs, sorted DESC.
     */
    public function resolveAttachmentIdsByRelPaths(array $rel_paths): array
    {
        global $wpdb;

        $candidates = [];
        foreach ($rel_paths as $path) {
            $path = (string) $path;
            if ($path === '') {
                continue;
            }
            $candidates[$path] = true;
            if (preg_match('/^(.+)-\d+x\d+(\.[A-Za-z0-9]+)$/', $path, $m)) {
                $candidates[$m[1] . $m[2]] = true;
            }
        }
        $candidates = array_map('strval', array_keys($candidates));

        $ids = [];
        foreach (array_chunk($candidates, 200) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '%s'));
            // Placeholder list built from array_fill(); every value goes through prepare().
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT post_id FROM %i WHERE meta_key = %s AND meta_value IN ({$placeholders})",
                array_merge([$wpdb->postmeta, '_wp_attached_file'], $batch)
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            foreach ((array) $found as $id) {
                $ids[(int) $id] = true;
            }
        }

        $ids = array_keys($ids);
        rsort($ids);
        return array_values($ids);
    }

    /** Persists the scoped ID list for the regen ticks that follow an import (autoload off). */
    public static function storeScope(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        rsort($ids);
        update_option(self::SCOPE_OPTION, ['ids' => $ids, 'total' => count($ids), 'created_at' => time()], false);
    }

    /** @return int[]|null Null when absent, empty, or stale. */
    public static function loadScopeIds(): ?array
    {
        $scope = get_option(self::SCOPE_OPTION, null);
        if (!is_array($scope) || empty($scope['ids']) || !is_array($scope['ids'])) {
            return null;
        }
        if ((time() - (int) ($scope['created_at'] ?? 0)) > self::SCOPE_MAX_AGE) {
            delete_option(self::SCOPE_OPTION);
            return null;
        }
        return array_map('intval', $scope['ids']);
    }

    public static function clearScope(): void
    {
        delete_option(self::SCOPE_OPTION);
    }

    /**
     * True if this attachment's own metadata lists a size file that isn't
     * actually present on disk, OR should have sizes at all and currently
     * has none recorded (see wouldGenerateAnySize()). The primary/original
     * file is intentionally NOT checked here — a missing original is a much
     * bigger problem than this feature is meant to solve, and re-generating
     * sizes from a missing original isn't possible anyway;
     * wp_generate_attachment_metadata() below will simply fail harmlessly
     * for that attachment.
     *
     * @param string|null $reason Out param — set to 'editor_incapable' when
     *        this returns false specifically because a PDF's page-1 preview
     *        can't be generated on THIS server (see wouldGenerateAnySize()),
     *        so the caller can tell that apart from every other "nothing to
     *        fix" reason and surface it distinctly rather than leaving it
     *        silently invisible.
     */
    private function hasMissingSize(int $attachment_id, string $base_dir, ?string &$reason = null): bool
    {
        $reason = null;
        $meta   = wp_get_attachment_metadata($attachment_id);

        if (is_array($meta) && !empty($meta['sizes'])) {
            // The directory each size file lives in used to come from
            // $meta['file'] — correct for a real image (WordPress always
            // sets that key there), but confirmed live: WordPress's OWN
            // wp_generate_attachment_metadata() PDF branch never sets
            // 'file' at all, only 'sizes'/'filesize'. That silently
            // excluded every PDF with a fully populated sizes array from
            // this whole disk-check branch, no matter how it got there —
            // it always fell through to wouldGenerateAnySize() instead,
            // which has no per-size disk check of its own and returns true
            // unconditionally whenever this server's editor is capable,
            // regardless of whether the sizes were actually fine. Two
            // compounding real effects: (1) every healthy PDF got
            // re-flagged as "missing" on every single scan, forever; (2)
            // regenerateBatch()'s own post-regeneration verification below
            // reuses this exact same method, so even a PDF that genuinely
            // DID just get repaired kept hitting the same true-if-capable
            // fallback and was recorded as "still missing after
            // regeneration" — the precise never-converges failure mode
            // this whole class exists to prevent, just self-inflicted by
            // the PDF-support code itself. _wp_attached_file is the
            // authoritative source for an attachment's own relative path
            // regardless of type — it's what get_attached_file() itself
            // reads — so use that instead of assuming $meta['file'].
            $attached_file = get_post_meta($attachment_id, '_wp_attached_file', true);
            $dir = is_string($attached_file) ? dirname($attached_file) : '';
            foreach ($meta['sizes'] as $size) {
                if (empty($size['file'])) {
                    continue;
                }
                $rel = ($dir !== '' && $dir !== '.') ? $dir . '/' . $size['file'] : $size['file'];
                if (!file_exists($base_dir . '/' . $rel)) {
                    return true;
                }
            }
            return false;
        }

        // No usable sizes array to check against disk at all — could mean
        // several different things: a real image genuinely smaller than
        // every registered crop (correct, zero sizes is expected); a type
        // with no size-preview concept at all (audio, docx, etc. — correct,
        // also nothing to do); or an attachment that should have sizes but
        // never got any generated in the first place, including one with NO
        // _wp_attachment_metadata row whatsoever (confirmed live: a real
        // site had 13 PDF attachments imported this way, sitting on a
        // server whose actual web-facing PHP — not necessarily whatever CLI
        // PHP binary is used for ad-hoc diagnostics; confirmed live those
        // can genuinely differ — has Imagick's PDF delegate and could
        // perfectly well have generated a preview for them). Previously this
        // method required an array with both 'file' and non-empty 'sizes'
        // just to reach any further reasoning at all, which made every one
        // of those "should have but doesn't" cases permanently invisible —
        // no number of repeat runs would ever catch them.
        // wouldGenerateAnySize() is what actually tells these cases apart;
        // see its own docblock. An empty array stands in for $meta here
        // whenever it isn't a real array at all, so a totally-absent
        // metadata row is handled exactly the same way as an array missing
        // the keys it needs — both mean "nothing usable to check yet".
        return $this->wouldGenerateAnySize($attachment_id, is_array($meta) ? $meta : [], $reason);
    }

    /**
     * True if this attachment SHOULD have at least one generated size but
     * currently has none recorded.
     *
     * Two cases, handled differently:
     *  - A real raster image (wp_attachment_is_image()): true only when at
     *    least one of the sizes currently registered on this site (core
     *    defaults plus any active theme/plugin add_image_size() calls)
     *    would actually produce a file — i.e. image_resize_dimensions()
     *    doesn't reject every one of them as "target is not smaller than
     *    the original". An image genuinely smaller than every registered
     *    crop legitimately gets zero sizes; that's correct, not broken.
     *  - Anything else WordPress can still generate a preview FOR — the
     *    common real case being a PDF, which core renders a page-1 preview
     *    of using Imagick's PDF delegate, when present. Gated on
     *    wp_get_image_editor() actually succeeding for the real file on
     *    THIS server, not just "the mime type is application/pdf" — a
     *    server without Imagick's PDF support (GD never has it) genuinely
     *    cannot produce this, and flagging it as missing anyway would just
     *    make it error identically on every future run forever, exactly the
     *    kind of never-converges problem this whole class exists to fix.
     *    There's no meaningful width/height-based eligibility check for
     *    this case (unlike a plain image, a PDF page doesn't have a prior
     *    "too small for any crop" concept worth reasoning about) — if the
     *    editor can load it at all, trust WordPress's own generation logic
     *    to produce whatever it can.
     *  - Audio, video, and anything else no registered image-editor
     *    implementation supports previewing stay excluded either way.
     *
     * @param string|null $reason Out param — see hasMissingSize()'s own doc.
     *        Only ever set for a PDF specifically (the one non-image type
     *        WordPress core actually knows how to preview at all) whose
     *        editor check failed — confirmed live this can happen even with
     *        Imagick's PDF delegate compiled in: ImageMagick's own
     *        policy.xml can separately forbid actually READING PDFs
     *        (`<policy domain="coder" rights="none" pattern="PDF" />`, a
     *        common security-hardening default against Ghostscript/PDF
     *        CVEs), which Imagick::queryFormats() alone doesn't reveal —
     *        only actually trying wp_get_image_editor() does.
     */
    private function wouldGenerateAnySize(int $attachment_id, array $meta, ?string &$reason = null): bool
    {
        if (wp_attachment_is_image($attachment_id)) {
            $width  = (int) ($meta['width'] ?? 0);
            $height = (int) ($meta['height'] ?? 0);
            if ($width <= 0 || $height <= 0) {
                return false; // no recorded dimensions to reason about — don't guess
            }
            if (!function_exists('wp_get_registered_image_subsizes')) {
                return false; // defensive only — this core function has existed since WP 5.3
            }
            foreach (wp_get_registered_image_subsizes() as $size) {
                $dims = image_resize_dimensions(
                    $width,
                    $height,
                    (int) ($size['width'] ?? 0),
                    (int) ($size['height'] ?? 0),
                    !empty($size['crop'])
                );
                if ($dims !== false) {
                    return true;
                }
            }
            return false;
        }

        $file = get_attached_file($attachment_id);
        if (!$file || !file_exists($file)) {
            return false; // regenerateBatch()'s own "original file missing" check
                           // is what surfaces this case — not this method's job.
        }
        if (!function_exists('wp_get_image_editor')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $editor = wp_get_image_editor($file);
        if (is_wp_error($editor)) {
            if (get_post_mime_type($attachment_id) === 'application/pdf') {
                $reason = 'editor_incapable';
            }
            return false;
        }
        return true;
    }

    // Independent of scanForMissing()'s own cap on how many IDs it hands
    // back (MAX_MISSING_PER_SCAN) — this bounds actual processing time in
    // case even that many images (or a few very large ones) run long. Any ID
    // not reached before the budget expires is returned in 'unreached_ids'
    // (see below) so the caller can rewind its resume cursor to before it,
    // rather than silently losing it — scanForMissing()'s own cursor has
    // already moved past it by the time this runs, so without that rewind
    // nothing would ever look at it again until a whole separate run started
    // over from ID 0. Confirmed live: this was the actual cause of a real
    // site never converging to zero missing images no matter how many times
    // the Settings page's manual button was clicked — each run only fixed a
    // fraction of what it found (the ones that fit in budget) and quietly
    // dropped the rest, so the broken count only ever decayed, never reached
    // zero.
    const REGEN_MAX_SECONDS = 15.0;

    /**
     * The file to regenerate an attachment's sizes FROM.
     *
     * For an image WordPress scaled down on upload (wider or taller than
     * 2560px, WP 5.3+) the attached file is "photo-scaled.jpg", but its sizes
     * were made from the original and are named "photo-150x150.jpg".
     * Regenerating from the attached file names them
     * "photo-scaled-150x150.jpg" instead (confirmed live on mytest, audit
     * P4-M2) — the files pages link to stay missing, and the metadata is
     * repointed at names nothing references. Core's own regeneration starts
     * from wp_get_original_image_path(), which recreates the same names (and
     * the -scaled copy), so this does too. Falls back to the attached file
     * when the original isn't on disk.
     */
    private function regenerationSource(int $attachment_id, string $attached_file): string
    {
        if (!function_exists('wp_get_original_image_path')) {
            return $attached_file; // defensive only — core has had this since WP 5.3
        }
        $original = wp_get_original_image_path($attachment_id);
        if (is_string($original) && $original !== '' && $original !== $attached_file && file_exists($original)) {
            return $original;
        }
        return $attached_file;
    }

    /**
     * Regenerates every registered size for each given attachment ID via
     * WordPress's own image-editor stack. An attachment whose original file
     * is itself missing, or that fails to regenerate for any other reason,
     * is recorded as an error and skipped — never fatal for the batch.
     *
     * @param int[] $attachment_ids
     * @return array{
     *     regenerated: int, errors: string[], skipped: int,
     *     unreached_ids: int[], unrepairable: int
     * }
     */
    public function regenerateBatch(array $attachment_ids): array
    {
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        // Matches ExportManager's own use of this pattern for the same
        // reason: real image-editor work (GD/Imagick) for a batch of
        // attachments is exactly the kind of operation a host's default
        // memory_limit/max_execution_time can cut short mid-request.
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }
        if (!ServerLimits::raiseTimeLimit(300)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[DEPLOYGUARD] regenerateBatch(): host refused to raise max_execution_time; proceeding with the existing limit');
        }

        $upload_dir = wp_get_upload_dir();
        $base_dir   = rtrim($upload_dir['basedir'], '/\\');

        $regenerated  = 0;
        $errors       = [];
        // Attachments whose original file is itself gone can never be fixed
        // by this feature no matter how many times it runs — counted
        // separately from $errors (which still also gets the same message,
        // for the existing plain-text error display) so the caller can tell
        // an admin "N of these are permanently unrepairable" instead of
        // leaving every failure looking like it might just need another
        // pass. Confirmed live: on a real site, 52 attachments were in this
        // state — none of them will ever stop erroring.
        $unrepairable = 0;
        $start        = microtime(true);

        foreach ($attachment_ids as $id) {
            if ((microtime(true) - $start) >= self::REGEN_MAX_SECONDS) {
                break;
            }

            $file = get_attached_file($id);
            if (!$file || !file_exists($file)) {
                $errors[]      = "Attachment #{$id}: original file missing, cannot regenerate.";
                $unrepairable++;
                continue;
            }

            // Captured before regenerating so a size this destination can't
            // reproduce (a plugin/theme-registered custom size not active
            // here, a PDF preview needing Imagick/Ghostscript that isn't
            // installed) isn't silently discarded just because the fresh
            // metadata doesn't mention it — see the merge below.
            $old_meta = wp_get_attachment_metadata($id);

            $metadata = wp_generate_attachment_metadata($id, $this->regenerationSource($id, $file));
            if (empty($metadata)) {
                $errors[] = "Attachment #{$id}: wp_generate_attachment_metadata() returned nothing.";
                continue;
            }

            // The folder comes from _wp_attached_file, not $old_meta['file']:
            // a PDF's metadata has no 'file' key (see hasMissingSize()), which
            // put its existing preview sizes in the uploads root and dropped
            // them from the merge below.
            $attached_rel = get_post_meta($id, '_wp_attached_file', true);
            $dir          = is_string($attached_rel) ? dirname($attached_rel) : '';
            if (is_array($old_meta) && !empty($old_meta['sizes'])) {
                foreach ($old_meta['sizes'] as $size_key => $size) {
                    if (isset($metadata['sizes'][$size_key]) || empty($size['file'])) {
                        continue;
                    }
                    $rel = ($dir !== '' && $dir !== '.') ? $dir . '/' . $size['file'] : $size['file'];
                    if (file_exists($base_dir . '/' . $rel)) {
                        // Still genuinely on disk — this destination just
                        // didn't recreate it (e.g. a size this site's active
                        // theme/plugins don't register); keep the existing
                        // real file's entry rather than losing it.
                        $metadata['sizes'][$size_key] = $size;
                    }
                }
            }
            // WP 5.3+ "scaled" originals: wp_generate_attachment_metadata()
            // run against the already-scaled file (get_attached_file()'s
            // return value) produces no 'original_image' key of its own —
            // carry the source's forward so the true original isn't orphaned.
            if (empty($metadata['original_image']) && is_array($old_meta) && !empty($old_meta['original_image'])) {
                $metadata['original_image'] = $old_meta['original_image'];
            }

            wp_update_attachment_metadata($id, $metadata);

            // wp_generate_attachment_metadata() can return non-empty metadata
            // even when one or more size files failed to actually write (a
            // permissions problem, disk full, etc. surfaces as a PHP warning
            // from the image editor, not a thrown error) — confirmed live
            // during this feature's own testing. Re-check on disk before
            // counting this as a real success, rather than trusting the
            // function's return value alone. The merge above means this now
            // only fires for a size that's genuinely unrecoverable on this
            // destination, not one this method itself would have discarded.
            clearstatcache();
            if ($this->hasMissingSize($id, $base_dir)) {
                $errors[] = "Attachment #{$id}: one or more size files still missing after regeneration (check file permissions, or a plugin/theme that registered a custom size isn't active on this site).";
                continue;
            }
            $regenerated++;
        }

        // Every ID actually reached this tick resulted in exactly one of
        // $regenerated++ or an $errors[] entry above, in the same order
        // $attachment_ids was given — so the IDs from $reached onward are
        // exactly the ones the REGEN_MAX_SECONDS budget `break`d out before
        // reaching. Returning them (not just a count) is what lets the
        // caller rewind its resume cursor to before the first one instead of
        // permanently losing them — see REGEN_MAX_SECONDS's own docblock.
        // The very first ID in a batch is always attempted (the budget check
        // runs before, not during, each iteration), so this can only be
        // non-empty when real progress was made this tick, never a stall on
        // ID #1 forever.
        $reached       = $regenerated + count($errors);
        $unreached_ids = array_values(array_slice($attachment_ids, $reached));

        return [
            'regenerated'   => $regenerated,
            'errors'        => $errors,
            'skipped'       => count($unreached_ids),
            'unreached_ids' => $unreached_ids,
            'unrepairable'  => $unrepairable,
        ];
    }
}
