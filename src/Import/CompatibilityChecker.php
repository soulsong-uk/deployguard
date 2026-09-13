<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Read-only pre-flight checks shown on the Import Wizard's analyse step.
 * Only meaningful for full_backup mode — selective-mode manifests return no
 * checks, since a selective import has no core-file/writability requirements
 * a full restore does. Purely informational: nothing here blocks an import,
 * it only surfaces ok/warn/error/info rows for the user to judge.
 */
class CompatibilityChecker
{
    public static function check(array $manifest): array
    {
        if (($manifest['mode'] ?? '') !== 'full_backup') {
            return [];
        }

        global $wpdb;
        $checks = [];
        $src    = $manifest['source']     ?? [];
        $fb     = $manifest['full_backup'] ?? [];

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
