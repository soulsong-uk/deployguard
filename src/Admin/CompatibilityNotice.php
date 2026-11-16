<?php

namespace DeployGuard\Admin;

defined('ABSPATH') || exit;

/**
 * Warns when the site is running a newer WordPress major/minor than this
 * plugin has been manually verified against. Safe Update, Reinstall, and
 * Auto-backup depend on internal wp-admin classes and hooks (Plugin_Upgrader,
 * upgrader_pre_install, etc.) that aren't guaranteed stable API — see
 * CLAUDE.md "Forward-compatibility watch list".
 */
class CompatibilityNotice
{
    public function register(): void
    {
        add_action('admin_notices', [$this, 'maybeShowNotice']);
    }

    public function maybeShowNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (!$this->onRelevantScreen()) {
            return;
        }

        $running = get_bloginfo('version');
        if (!$this->isNewerMajorMinor($running, DEPLOYGUARD_TESTED_UP_TO)) {
            return;
        }

        printf(
            '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
            sprintf(
                // translators: %1$s is the WordPress version DeployGuard has been tested up to, %2$s is the version this site is currently running.
                esc_html__('DeployGuard has been tested up to WordPress %1$s — this site is running %2$s. Safe Update, Reinstall, and Auto-backup rely on internal WordPress upgrader classes and admin-screen markup that could change between versions; verify these still work as expected.', 'slnwp-deployguard'),
                esc_html(DEPLOYGUARD_TESTED_UP_TO),
                esc_html($running)
            )
        );
    }

    private function onRelevantScreen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id     = $screen ? (string) $screen->id : '';

        return $id === 'plugins'
            || $id === 'update-core'
            || strpos($id, 'deployguard') !== false;
    }

    private function isNewerMajorMinor(string $running, string $tested): bool
    {
        $runningMajorMinor = implode('.', array_slice(explode('.', $running), 0, 2));
        $testedMajorMinor  = implode('.', array_slice(explode('.', $tested), 0, 2));

        return version_compare($runningMajorMinor, $testedMajorMinor, '>');
    }
}
