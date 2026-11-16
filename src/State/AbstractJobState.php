<?php

namespace DeployGuard\State;

defined('ABSPATH') || exit;

/**
 * Shared base for ExportState/ImportState — persists job state between AJAX
 * ticks as a single wp_options row per job, with a TTL-based expiry. The two
 * subclasses were ~90% identical (constructor, id(), set(), get(), update(),
 * delete(), load(), cleanup()) before this extraction — that duplication is
 * what let ImportState's cleanup() go missing entirely for a while (see its
 * own class docblock): the sweep only ever called ExportState::cleanup(),
 * which naturally has no idea import-side options exist at all.
 *
 * Uses late static binding throughout (`static::`, never `self::`) — this is
 * load-bearing, not stylistic: OPTION_PREFIX/ID_PREFIX are re-declared per
 * subclass, and load()'s `new static($id)` must resolve to whichever
 * subclass it was actually called on (ExportState::load() vs
 * ImportState::load()), or both would silently construct THIS base class —
 * with empty prefixes — instead of themselves, and one would clobber or
 * never find the other's option rows.
 *
 * cleanup() scans wp_options directly by a LIKE pattern on option_name
 * (every {OPTION_PREFIX}* row) — there's no get_option()-family call for
 * "every option matching this prefix," and no caching layer makes sense for
 * a maintenance sweep that runs once an hour via cron.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
abstract class AbstractJobState
{
    /** Overridden per subclass — the wp_options row prefix, e.g. 'deployguard_export_state_'. */
    const OPTION_PREFIX = '';
    /** Overridden per subclass — the uniqid() prefix for a freshly generated job ID. */
    const ID_PREFIX = '';
    const EXPIRATION = 14400; // 4 hours — allows for large full backups/restores

    private string $_id;

    public function __construct(string $id = '')
    {
        $this->_id = $id ?: uniqid(static::ID_PREFIX, true);
    }

    public function id(): string
    {
        return $this->_id;
    }

    public function set(array $value): bool
    {
        $value['_expires'] = time() + static::EXPIRATION;
        return (bool) update_option(static::OPTION_PREFIX . $this->_id, $value, false);
    }

    public function get(): ?array
    {
        $data = get_option(static::OPTION_PREFIX . $this->_id, null);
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
        delete_option(static::OPTION_PREFIX . $this->_id);
    }

    public static function load(string $id): static
    {
        return new static($id);
    }

    /**
     * True only for an ID this class itself could have minted — exactly what
     * uniqid(static::ID_PREFIX, true) produces: the prefix, then time+usec as
     * hex, then a single '.' and the fractional entropy digits (e.g.
     * deployguard_exp_6a996791f41085.33004057).
     *
     * Load-bearing for security, not cosmetics. A job ID is concatenated
     * straight into a filesystem path by ExportManager::tmpDirForJob()/
     * tempZipPath() and ImportManager::tmpDir(), and the result is handed to a
     * RECURSIVE Fs::delete(). sanitize_text_field() does not strip '../', so
     * without this check a crafted job_id reaches that delete as a path
     * escaping the intended deployguard-tmp/ folder. The character classes
     * here admit no '/', '\', ':', whitespace, null byte, or second '.', so a
     * validated ID can only ever name a direct child of the directory it is
     * appended to. Deliberately not a fixed length: uniqid()'s hex timestamp
     * grows a digit in 2106, and its entropy field can round to two digits
     * before the dot.
     */
    public static function isValidId(string $id): bool
    {
        return (bool) preg_match(
            '/^' . preg_quote(static::ID_PREFIX, '/') . '[0-9a-f]+\.[0-9]+$/',
            $id
        );
    }

    /** How recently a job must have saved its state to count as running. */
    const ACTIVE_WINDOW = 600; // 10 minutes; every tick saves state

    /**
     * True when any job of this kind saved its state within ACTIVE_WINDOW.
     * set() stamps _expires = save time + EXPIRATION, so the save time is
     * _expires - EXPIRATION. Used to postpone DeployGuard's own auto-update
     * while a job runs (AutoUpdateHooks).
     */
    public static function anyActive(): bool
    {
        global $wpdb;
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like(static::OPTION_PREFIX) . '%'
            )
        );
        $since = time() - static::ACTIVE_WINDOW;
        foreach ((array) $rows as $name) {
            $data = get_option($name);
            if (is_array($data) && isset($data['_expires'])
                && ((int) $data['_expires'] - static::EXPIRATION) >= $since
            ) {
                return true;
            }
        }
        return false;
    }

    public static function cleanup(): void
    {
        global $wpdb;
        $prefix = static::OPTION_PREFIX;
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
