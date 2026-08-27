<?php

namespace DeployGuard\Export;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Persists export job state between AJAX ticks.
 * Adapted from WPMDB MigrationState (deliciousbrains/wp-migrate-db).
 *
 * cleanup()/cleanupOrphanedFiles() below query wp_options directly by a
 * LIKE pattern on option_name (finding every deployguard_export_state_*
 * row to expire) — there's no get_option()-family call for "every option
 * matching this prefix," and no caching layer makes sense for a maintenance
 * sweep that runs once an hour via cron.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
class ExportState
{
    const OPTION_PREFIX  = 'deployguard_export_state_';
    const EXPIRATION     = 14400; // 4 hours — allows for large full backups

    private string $_id;

    public function __construct(string $id = '')
    {
        $this->_id = $id ?: uniqid('deployguard_exp_', true);
    }

    public function id(): string
    {
        return $this->_id;
    }

    public function set(array $value): bool
    {
        $value['_expires'] = time() + self::EXPIRATION;
        return (bool) update_option(self::OPTION_PREFIX . $this->_id, $value, false);
    }

    public function get(): ?array
    {
        $data = get_option(self::OPTION_PREFIX . $this->_id, null);
        if (null === $data) {
            return null;
        }
        if (isset($data['_expires']) && $data['_expires'] < time()) {
            $this->delete();
            return null;
        }
        return $data;
    }

    public function update(array $changes): bool
    {
        $current = $this->get() ?? [];
        return $this->set(array_merge($current, $changes));
    }

    public function delete(): void
    {
        delete_option(self::OPTION_PREFIX . $this->_id);
    }

    public static function load(string $id): self
    {
        return new self($id);
    }

    public static function cleanup(): void
    {
        global $wpdb;
        $prefix = self::OPTION_PREFIX;
        $rows   = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            )
        );
        $now = time();
        foreach ($rows as $name) {
            $data = get_option($name);
            if (is_array($data) && isset($data['_expires']) && $data['_expires'] < $now) {
                delete_option($name);
            }
        }
    }

    /**
     * Delete temp dirs and partial ZIPs left behind by abandoned jobs.
     * A dir is orphaned when neither an export nor import state option exists for its job ID.
     */
    public static function cleanupOrphanedFiles(): void
    {
        $tmp_base = WP_CONTENT_DIR . '/deployguard-tmp';
        $pkg_base = WP_CONTENT_DIR . '/deployguard-packages';

        if (is_dir($tmp_base)) {
            foreach (scandir($tmp_base) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') { continue; }
                $path = $tmp_base . '/' . $entry;
                if (!is_dir($path)) { continue; }
                $has_state = get_option('deployguard_export_state_' . $entry) !== false
                          || get_option('deployguard_import_state_' . $entry) !== false;
                if (!$has_state) {
                    Fs::delete($path, true);
                }
            }
        }

        // Remove partial package ZIPs older than 4 hours
        if (is_dir($pkg_base)) {
            $cutoff = time() - 14400;
            foreach (glob($pkg_base . '/*.tmp.zip') ?: [] as $file) {
                if (@filemtime($file) < $cutoff) {
                    Fs::delete($file);
                }
            }
        }
    }
}
