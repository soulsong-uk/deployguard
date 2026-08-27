<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Persists import job state between AJAX ticks — the import-side mirror of
 * Export\ExportState (same option-based storage + 4h TTL, separate option
 * prefix and ID namespace so an export and import running concurrently
 * never collide). See ExportState for the shared design notes.
 *
 * cleanup() mirrors ExportState::cleanup() exactly (own prefix, same TTL
 * check) and is wired into the same hourly sweep in ImportCleanupHooks —
 * previously that sweep only called ExportState::cleanup(), which scans
 * strictly its own 'deployguard_export_state_' prefix and never touched
 * these deployguard_import_state_* options at all, so they leaked
 * indefinitely (the same class of bug found and fixed for export state
 * earlier, just never fixed on the import side until now).
 * cleanupOrphanedFiles() for tmp dirs remains solely on ExportState, since
 * that one method already checks both option families by ID.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cleanup() scans wp_options directly by a LIKE pattern on option_name (every deployguard_import_state_* row), same as ExportState::cleanup() — no get_option()-family call covers "every option matching this prefix."
class ImportState
{
    const OPTION_PREFIX = 'deployguard_import_state_';
    const EXPIRATION    = 14400; // 4 hours — allows for large full restores

    private string $_id;

    public function __construct(string $id = '')
    {
        $this->_id = $id ?: uniqid('deployguard_imp_', true);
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
}
