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
    const MAX_MISSING_PER_SCAN = 20;

    /**
     * Resumable, budget-bounded scan for attachments with at least one
     * missing generated-size file, walking attachment posts in ID order.
     *
     * @param int   $after_id Resume point — only attachments with ID > this are checked.
     * @param float $maxSeconds
     * @return array{done: bool, last_id: int, missing_ids: int[], checked: int}
     */
    public function scanForMissing(int $after_id = 0, float $maxSeconds = self::SCAN_MAX_SECONDS): array
    {
        global $wpdb;

        $upload_dir = wp_get_upload_dir();
        $base_dir   = rtrim($upload_dir['basedir'], '/\\');

        $start       = microtime(true);
        $missing_ids = [];
        $checked     = 0;
        $last_id     = $after_id;

        // Small pages of attachment IDs at a time rather than loading the
        // whole media library's IDs into memory up front — mirrors this
        // codebase's other resumable-scan conventions (FileExporter::scanChunk()).
        while ((microtime(true) - $start) < $maxSeconds) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID FROM `{$wpdb->posts}`
                 WHERE post_type = 'attachment' AND ID > %d
                 ORDER BY ID ASC LIMIT 200",
                $last_id
            ));

            if (empty($rows)) {
                return ['done' => true, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked];
            }

            // Primes the post-meta cache for this page in one query instead of
            // one per attachment inside hasMissingSize()'s wp_get_attachment_metadata()
            // call — most of a page's time was otherwise spent on per-row DB
            // round trips rather than actual checking.
            update_meta_cache('post', array_map(static fn($r): int => (int) $r->ID, $rows));

            foreach ($rows as $row) {
                $id      = (int) $row->ID;
                $last_id = $id;
                $checked++;

                if ($this->hasMissingSize($id, $base_dir)) {
                    $missing_ids[] = $id;
                    if (count($missing_ids) >= self::MAX_MISSING_PER_SCAN) {
                        return ['done' => false, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked];
                    }
                }

                if ((microtime(true) - $start) >= $maxSeconds) {
                    return ['done' => false, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked];
                }
            }
        }

        return ['done' => false, 'last_id' => $last_id, 'missing_ids' => $missing_ids, 'checked' => $checked];
    }

    /**
     * True if this attachment's own metadata lists a size file that isn't
     * actually present on disk (the primary/original file is intentionally
     * NOT checked here — a missing original is a much bigger problem than
     * this feature is meant to solve, and re-generating sizes from a missing
     * original isn't possible anyway; wp_generate_attachment_metadata()
     * below will simply fail harmlessly for that attachment).
     */
    private function hasMissingSize(int $attachment_id, string $base_dir): bool
    {
        $meta = wp_get_attachment_metadata($attachment_id);
        if (!is_array($meta) || empty($meta['sizes']) || empty($meta['file'])) {
            return false;
        }
        $dir = dirname($meta['file']);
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

    // Independent of scanForMissing()'s own cap on how many IDs it hands
    // back (MAX_MISSING_PER_SCAN) — this bounds actual processing time in
    // case even that many images (or a few very large ones) run long. Any
    // ID not reached before the budget expires is simply left for a later
    // pass to pick up (the scan cursor has already moved past it by the
    // time this runs, so the standalone installer's one-way cron pass won't
    // retry it — the Settings page's manual button, which always restarts
    // from the beginning, is the fallback for anything missed this way).
    const REGEN_MAX_SECONDS = 15.0;

    /**
     * Regenerates every registered size for each given attachment ID via
     * WordPress's own image-editor stack. An attachment whose original file
     * is itself missing, or that fails to regenerate for any other reason,
     * is recorded as an error and skipped — never fatal for the batch.
     *
     * @param int[] $attachment_ids
     * @return array{regenerated: int, errors: string[]}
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

        $regenerated = 0;
        $errors      = [];
        $start       = microtime(true);

        foreach ($attachment_ids as $id) {
            if ((microtime(true) - $start) >= self::REGEN_MAX_SECONDS) {
                break;
            }

            $file = get_attached_file($id);
            if (!$file || !file_exists($file)) {
                $errors[] = "Attachment #{$id}: original file missing, cannot regenerate.";
                continue;
            }

            // Captured before regenerating so a size this destination can't
            // reproduce (a plugin/theme-registered custom size not active
            // here, a PDF preview needing Imagick/Ghostscript that isn't
            // installed) isn't silently discarded just because the fresh
            // metadata doesn't mention it — see the merge below.
            $old_meta = wp_get_attachment_metadata($id);

            $metadata = wp_generate_attachment_metadata($id, $file);
            if (empty($metadata)) {
                $errors[] = "Attachment #{$id}: wp_generate_attachment_metadata() returned nothing.";
                continue;
            }

            $dir = is_array($old_meta) ? dirname((string) ($old_meta['file'] ?? '')) : '';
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

        return ['regenerated' => $regenerated, 'errors' => $errors];
    }
}
