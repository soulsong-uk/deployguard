<?php

namespace DeployGuard\Installer;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * WP_Filesystem requires WordPress to already be loaded, which a Full Backup
 * restore may run before at all, so this writes/removes the destination's
 * `.maintenance` file with raw file_put_contents()/unlink() the same way
 * every other installer class touches the destination filesystem.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions
/**
 * Same `.maintenance`-file gate as the main plugin's
 * DeployGuard\Import\MaintenanceMode — kept as a separate copy (not shared
 * code) because this installer runs standalone and can't autoload anything
 * under the plugin's own src/ tree. Only meaningful once an existing
 * WordPress install is actually present to protect: callers gate every
 * enable() on Environment::wpCoreExists() first (a fresh Full Backup restore
 * onto an empty server has no WordPress yet for wp_maintenance() to even
 * check this file against).
 */
class Maintenance
{
    private static function file(): string
    {
        return rtrim(DEPLOYGUARD_INSTALLER_ROOT, '/\\') . DIRECTORY_SEPARATOR . '.maintenance';
    }

    /**
     * Same marker as the plugin's MaintenanceMode::MARKER — keep in sync. Only
     * a .maintenance file carrying it is ever overwritten or removed; one
     * without it (e.g. WordPress mid-update) is left alone.
     */
    public const MARKER = '/* DeployGuard restore */';

    private static function isOurs(string $file): bool
    {
        $head = @file_get_contents($file, false, null, 0, 256);
        return is_string($head) && strpos($head, self::MARKER) !== false;
    }

    public static function enable(): void
    {
        $file = self::file();
        if (file_exists($file) && !self::isOurs($file)) {
            return;
        }
        @file_put_contents($file, "<?php " . self::MARKER . "\n\$upgrading = " . time() . ";\n");
    }

    public static function disable(): void
    {
        $file = self::file();
        if (file_exists($file) && self::isOurs($file)) {
            @unlink($file);
        }
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions
