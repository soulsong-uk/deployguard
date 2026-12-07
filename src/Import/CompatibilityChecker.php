<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Read-only pre-flight checks shown on the Import Wizard's analyse step.
 * Version checks (WordPress/PHP/DeployGuard) run for EVERY mode — manifest.source
 * is written unconditionally by ManifestBuilder regardless of mode, but until
 * now only full_backup ever compared it against the destination; every other
 * mode showed the source WP version as inert text with no warning at all, even
 * though Selective/Tracking Deploy pushes real content (posts, options,
 * plugin/theme files) between two WP installs just as much as a restore does.
 * The file/writability checks below remain full_backup-only — those genuinely
 * only apply to a restore that writes core files onto a fresh/existing
 * install, not to any other mode. Purely informational throughout: nothing
 * here blocks an import, it only surfaces ok/warn/error/info rows for the
 * user to judge (unchanged from before this).
 */
class CompatibilityChecker
{
    public static function check(array $manifest): array
    {
        $mode = $manifest['mode'] ?? '';
        $src  = $manifest['source'] ?? [];
        $checks = [];

        // WordPress version
        $checks[] = self::versionCheck('WordPress version', $src['wp_version'] ?? null, get_bloginfo('version'));

        // PHP version
        $src_php = $src['php_version'] ?? null;
        if ($src_php) {
            $checks[] = self::versionCheck('PHP version', $src_php, PHP_VERSION);
        } else {
            $checks[] = ['label' => 'PHP version', 'status' => 'info',
                         'detail' => 'Not recorded in this backup'];
        }

        // DeployGuard's own version (the plugin that made this backup vs. the
        // one restoring it) — labelled explicitly with the plugin's name
        // rather than a bare "Plugin version", since a user looking at this
        // checklist has no way to tell from a generic label that this row
        // is about DeployGuard itself and not one of the third-party
        // plugins the backup may also contain (those are named individually
        // in the plugin restore list below, via renderPluginRestoreList()).
        $src_plugin = $src['plugin_version'] ?? null;
        if ($src_plugin && $src_plugin !== DEPLOYGUARD_VERSION) {
            $checks[] = ['label' => 'DeployGuard version', 'status' => 'warn',
                         'detail' => $src_plugin . ' → ' . DEPLOYGUARD_VERSION];
        } else {
            $checks[] = ['label' => 'DeployGuard version', 'status' => 'ok',
                         'detail' => DEPLOYGUARD_VERSION];
        }

        if ($mode !== 'full_backup') {
            return $checks;
        }

        global $wpdb;
        $fb = $manifest['full_backup'] ?? [];

        // DB prefix — informational only (importer handles remapping)
        $src_prefix = $src['db_prefix'] ?? null;
        $dst_prefix = $wpdb->prefix;
        if ($src_prefix && $src_prefix !== $dst_prefix) {
            $checks[] = ['label' => 'DB prefix', 'status' => 'info',
                         'detail' => $src_prefix . ' → ' . $dst_prefix . ' (remapped automatically)'];
        } else {
            $checks[] = ['label' => 'DB prefix', 'status' => 'ok', 'detail' => $dst_prefix];
        }

        // wp-content writable
        $checks[] = wp_is_writable(WP_CONTENT_DIR)
            ? ['label' => 'wp-content writable', 'status' => 'ok',    'detail' => 'Yes']
            : ['label' => 'wp-content writable', 'status' => 'error', 'detail' => 'Not writable — check file permissions'];

        // WordPress root writable (only if core files were included)
        if (!empty($fb['include_core'])) {
            $checks[] = wp_is_writable(ABSPATH)
                ? ['label' => 'WordPress root writable', 'status' => 'ok',    'detail' => 'Yes']
                : ['label' => 'WordPress root writable', 'status' => 'error', 'detail' => 'Not writable — check file permissions'];
        }

        // Tables left out (Settings -> Advanced) or skipped while the backup
        // ran: a restore only replaces tables the package carries, so this
        // site keeps its own copies of these.
        $not_in_backup = array_values(array_unique(array_merge(
            array_filter((array) ($fb['excluded_tables'] ?? []), 'is_string'),
            array_filter((array) ($fb['skipped_tables'] ?? []), 'is_string')
        )));
        if (!empty($not_in_backup)) {
            $checks[] = ['label' => 'Tables not in this backup', 'status' => 'warn',
                         'detail' => implode(', ', $not_in_backup) . ' — left out when the backup was made. Restoring keeps the copies already on this site as they are.'];
        }

        // Core files included?
        if (empty($fb['include_core'])) {
            $checks[] = ['label' => 'WordPress core files', 'status' => 'info',
                         'detail' => 'Not included — a matching WordPress installation must already be in place'];
        } else {
            $checks[] = ['label' => 'WordPress core files', 'status' => 'ok', 'detail' => 'Included in backup'];
        }

        return $checks;
    }

    private static function versionCheck(string $label, ?string $src, string $dst): array
    {
        if (!$src) {
            return ['label' => $label, 'status' => 'info', 'detail' => 'Not recorded in backup'];
        }
        if ($src === $dst) {
            return ['label' => $label, 'status' => 'ok', 'detail' => $src];
        }
        $srcMajor = explode('.', $src)[0];
        $dstMajor = explode('.', $dst)[0];
        $status   = ($srcMajor !== $dstMajor) ? 'error' : 'warn';
        return ['label' => $label, 'status' => $status, 'detail' => $src . ' → ' . $dst];
    }
}
