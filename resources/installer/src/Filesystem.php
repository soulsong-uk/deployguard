<?php

namespace DeployGuard\Installer;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * WP_Filesystem requires WordPress to already be loaded, which this restore
 * may run before at all, so raw unlink()/rmdir()/scandir() against the
 * destination filesystem is the only option.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
class Filesystem
{
    /**
     * Recursive delete that never follows a symlink into its target — mirrors
     * the fix applied to the main plugin's Fs::delete() after a real incident
     * where a naive recursive delete followed a symlink and destroyed a
     * plugin's real source files (see the main plugin's project notes for the
     * full incident writeup). Shared by CleanupAction (self-deleting
     * dg-installer/ after a successful restore) and TickFilesAction's
     * destructive-import wp-content wipe.
     */
    public static function rrmdir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir) || is_link($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') { continue; }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
