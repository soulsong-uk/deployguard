<?php

namespace DeployGuard\AutoUpdate;

defined('ABSPATH') || exit;

/**
 * Controls WordPress's own silent/background auto-updater for core, plugins,
 * and themes via the deployguard_auto_update option — independent of manual updates,
 * Safe Update, and Reinstall, none of which are affected by this class.
 *
 * Core has no per-item opt-in, so none/minor/major maps directly onto
 * WordPress's own allow_minor_auto_core_updates / allow_major_auto_core_updates
 * filters.
 *
 * Plugins/themes have no native minor/major distinction — only a per-item
 * on/off toggle (the "Enable auto-updates" links on their admin list pages).
 * This class layers a global policy on top of that, hybrid-style:
 *   - 'default' — true pass-through: don't touch whatever WordPress's own native
 *                 filter value already is. This is the default for core, plugins,
 *                 AND themes specifically so that installing DeployGuard can never
 *                 itself change a site's existing update behaviour either way —
 *                 not "safer" in one direction, just inert until the admin makes
 *                 an explicit choice on the Settings screen.
 *   - 'none'    — hard override: nothing auto-updates, regardless of the
 *                 per-item toggle or WordPress's native default.
 *   - 'minor'   — only items already individually enabled may auto-update, and
 *                 only for a same-leading-version-number (patch/minor) bump.
 *   - 'major'   — only items already individually enabled may auto-update, any
 *                 version bump allowed.
 * Outside of 'default', the global policy never promotes an item that isn't
 * individually opted in — it can only turn things off (via 'none') or further
 * restrict/allow the size of update for items already opted in.
 */
class AutoUpdateHooks
{
    public const POLICIES = ['default', 'none', 'minor', 'major'];
    public const DEFAULT_POLICY = 'default';

    public function register(): void
    {
        add_filter('allow_minor_auto_core_updates', [$this, 'allowMinorCoreUpdates']);
        add_filter('allow_major_auto_core_updates', [$this, 'allowMajorCoreUpdates']);
        add_filter('auto_update_plugin', [$this, 'filterPluginAutoUpdate'], 10, 2);
        add_filter('auto_update_theme', [$this, 'filterThemeAutoUpdate'], 10, 2);
    }

    public function allowMinorCoreUpdates($allow)
    {
        $policy = $this->policyFor('core');
        if ($policy === 'default') {
            return $allow;
        }
        return $policy !== 'none';
    }

    public function allowMajorCoreUpdates($allow)
    {
        $policy = $this->policyFor('core');
        if ($policy === 'default') {
            return $allow;
        }
        return $policy === 'major';
    }

    /**
     * @param mixed $update WordPress's own computed default — true only if this
     *                      plugin is individually opted in via auto_update_plugins.
     * @param object $item  Update data; ->plugin is the plugin file, ->new_version
     *                      the candidate version.
     */
    public function filterPluginAutoUpdate($update, $item)
    {
        // Absolute self-exclusion: never let WordPress's native auto-updater
        // replace DeployGuard's own files mid-operation, regardless of policy
        // or whether this plugin is individually opted in via auto_update_plugins.
        if (($item->plugin ?? '') === plugin_basename(DEPLOYGUARD_PLUGIN_FILE)) {
            return false;
        }

        $policy = $this->policyFor('plugins');

        if ($policy === 'default') {
            return $update;
        }
        if ($policy === 'none') {
            return false;
        }
        if (!$update) {
            // Not individually opted in — the global policy never promotes it.
            return $update;
        }
        if ($policy === 'major') {
            return true;
        }

        $installed = $this->installedPluginVersion((string) ($item->plugin ?? ''));
        $newVersion = (string) ($item->new_version ?? '');
        if ($installed === null || $newVersion === '') {
            return false; // can't classify confidently — fail closed
        }
        return !$this->isMajorVersionBump($installed, $newVersion);
    }

    /**
     * @param mixed  $update WordPress's own computed default — true only if this
     *                       theme is individually opted in via auto_update_themes.
     * @param object $item   Update data; ->theme is the stylesheet, ->new_version
     *                       the candidate version.
     */
    public function filterThemeAutoUpdate($update, $item)
    {
        $policy = $this->policyFor('themes');

        if ($policy === 'default') {
            return $update;
        }
        if ($policy === 'none') {
            return false;
        }
        if (!$update) {
            return $update;
        }
        if ($policy === 'major') {
            return true;
        }

        $installed = $this->installedThemeVersion((string) ($item->theme ?? ''));
        $newVersion = (string) ($item->new_version ?? '');
        if ($installed === null || $newVersion === '') {
            return false;
        }
        return !$this->isMajorVersionBump($installed, $newVersion);
    }

    private function installedPluginVersion(string $pluginFile): ?string
    {
        if ($pluginFile === '') {
            return null;
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = get_plugins();
        return $all[$pluginFile]['Version'] ?? null;
    }

    private function installedThemeVersion(string $stylesheet): ?string
    {
        if ($stylesheet === '') {
            return null;
        }
        $theme = wp_get_theme($stylesheet);
        return $theme->exists() ? $theme->get('Version') : null;
    }

    /**
     * Best-effort major-vs-minor classification: compares the leading numeric
     * component of each version string (before the first '.'). Plugin/theme
     * authors don't universally follow strict semver the way core does, so
     * this is a heuristic, not a guarantee — an unparseable version fails
     * closed (treated as a major bump, i.e. blocked under 'minor' policy).
     */
    private function isMajorVersionBump(string $installed, string $new): bool
    {
        if (!preg_match('/^(\d+)/', $installed, $mi) || !preg_match('/^(\d+)/', $new, $mn)) {
            return true;
        }
        return $mi[1] !== $mn[1];
    }

    private function policyFor(string $type): string
    {
        $settings = (array) get_option('deployguard_auto_update', []);
        $value    = $settings[$type] ?? self::DEFAULT_POLICY;
        return in_array($value, self::POLICIES, true) ? $value : self::DEFAULT_POLICY;
    }
}
