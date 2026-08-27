<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Rewrites post_author on imported rows per the job's author_strategy.
 * 'preserve_by_login' needs buildFromStagingUsers() called explicitly with
 * the source site's user list before mapRow() — nothing in this class's own
 * constructor path populates $login_map (buildLoginMap() is a no-op
 * placeholder), so any staging user ID not covered by that call falls back
 * to the admin account, same as 'map_to_admin'.
 *
 * buildFromStagingUsers() reads the full wp_users table directly (ID + login
 * only) to build the login-match map in one query rather than one
 * get_user_by() call per staging row.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
class AuthorMapper
{
    private string $strategy;
    private int    $admin_id;
    private array  $login_map = []; // [staging_user_id => live_user_id]

    public function __construct(string $strategy = 'map_to_admin')
    {
        $this->strategy = $strategy;
        $this->admin_id = $this->resolveAdminId();

        if ($strategy === 'preserve_by_login') {
            $this->buildLoginMap();
        }
    }

    /**
     * Rewrite post_author in a post row array.
     *
     * @param array $row  A wp_posts row as associative array.
     * @return array      The row with post_author rewritten if needed.
     */
    public function mapRow(array $row): array
    {
        if (!isset($row['post_author'])) {
            return $row;
        }

        switch ($this->strategy) {
            case 'map_to_admin':
                $row['post_author'] = $this->admin_id;
                break;

            case 'preserve_by_login':
                $staging_id         = (int) $row['post_author'];
                $row['post_author'] = $this->login_map[$staging_id] ?? $this->admin_id;
                break;

            case 'preserve_id':
            default:
                // no change
                break;
        }

        return $row;
    }

    private function resolveAdminId(): int
    {
        $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => ['ID']]);
        return !empty($admins) ? (int) $admins[0]->ID : 1;
    }

    private function buildLoginMap(): void
    {
        // We can't query the staging site's users table — this map is built
        // from the manifest's author_id_to_login data if provided.
        // For now, fall back to admin mapping for any unmapped ID.
        $this->login_map = [];
    }

    /**
     * Build the login map from a staging users array (from manifest or separate export).
     *
     * @param array $staging_users  [ ['ID' => int, 'user_login' => string], ... ]
     */
    public function buildFromStagingUsers(array $staging_users): void
    {
        global $wpdb;

        $live_users = $wpdb->get_results(
            "SELECT ID, user_login FROM `{$wpdb->prefix}users`",
            ARRAY_A
        );
        $live_by_login = [];
        foreach ($live_users as $u) {
            $live_by_login[$u['user_login']] = (int) $u['ID'];
        }

        foreach ($staging_users as $staging_user) {
            $login = $staging_user['user_login'] ?? '';
            if ($login && isset($live_by_login[$login])) {
                $this->login_map[(int) $staging_user['ID']] = $live_by_login[$login];
            }
        }
    }
}
