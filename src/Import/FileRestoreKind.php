<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Configuration distinguishing the plugin-files and theme-files restore
 * phases — the only two differences between ImportManager's
 * tickPluginFilesScanImport()/tickThemeFilesScanImport() (and their
 * ...BatchImport pairs) were prefix/destination/transient/offset-key/list-
 * file/tick-name strings and which "what's next" resolver applies (plugins
 * have an extra WordPress.org-repo-download step theme/media restores
 * don't — see ImportManager::afterSelectivePluginFiles()). Media's restore
 * ticks are deliberately NOT unified onto this — they have no slug-based
 * filtering at all (media always restores everything under uploads/,
 * unconditionally), which is enough of a shape difference that forcing them
 * through this same value object would need a nullable/optional slug-key
 * escape hatch rather than a clean parameterization.
 */
final class FileRestoreKind
{
    /**
     * @param string        $label              e.g. 'plugin' | 'theme' — used in user-facing messages.
     * @param string        $manifestSlugsKey   e.g. 'plugin_slugs' | 'theme_slugs' — key into manifest.content.
     * @param string        $zipPrefix          e.g. 'plugins/' | 'themes/'.
     * @param \Closure       $destDir            (): string — lazy since get_theme_root() isn't a constant
     *                                           the way WP_PLUGIN_DIR is.
     * @param ?string       $transientToDelete  e.g. 'update_plugins' | 'update_themes'.
     * @param string        $offsetStateKey     e.g. 'plugin_files_offset' | 'theme_files_offset'.
     * @param string        $listFileName       e.g. 'plugin_files_import_list.json'.
     * @param string        $scanTick           e.g. 'plugin_files_scan_import'.
     * @param string        $batchTick          e.g. 'plugin_files_batch_import'.
     * @param int           $batchProgress      Static "still batching" progress percentage (matches
     *                                           each phase's own slice of the overall progress bar).
     * @param \Closure       $nextTickResolver   (array $data, string $current): string — resolves what
     *                                           tick runs after this phase finishes; plugins route through
     *                                           afterSelectivePluginFiles(), themes through
     *                                           selectiveNextTick() directly.
     */
    public function __construct(
        public readonly string $label,
        public readonly string $manifestSlugsKey,
        public readonly string $zipPrefix,
        public readonly \Closure $destDir,
        public readonly ?string $transientToDelete,
        public readonly string $offsetStateKey,
        public readonly string $listFileName,
        public readonly string $scanTick,
        public readonly string $batchTick,
        public readonly int $batchProgress,
        public readonly \Closure $nextTickResolver
    ) {
    }
}
