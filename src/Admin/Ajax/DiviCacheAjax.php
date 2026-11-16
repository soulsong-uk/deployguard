<?php

namespace DeployGuard\Admin\Ajax;

defined('ABSPATH') || exit;

/**
 * Manual "Clear Divi Static CSS Cache" action, offered on the Import
 * Wizard's completion screen — Divi caches its generated CSS to disk and
 * only knows to refresh it when a change is made through its own Builder/
 * Theme Options UI, so content DeployGuard writes directly into the
 * database (Divi Theme Builder templates, `et_pb_layout` content, `et_`
 * options) never triggers that refresh on its own. This is the same action
 * as Divi's own "Clear Divi's Static CSS File Cache" button in Theme
 * Options — offered here too purely for convenience right after an import,
 * not a replacement for it.
 *
 * `ET_Core_PageResource::remove_static_resources()` is Divi's own framework
 * method (loaded whenever the Divi/Extra theme or the Divi Builder plugin
 * is active) — not documented, versioned Plugin API, same caveat class as
 * the other WP/Divi-internals dependencies in this plugin's Forward-
 * compatibility watch list (.claude/CLAUDE.md) — hence the class_exists()
 * guard and try/catch below rather than trusting it unconditionally.
 *
 * Deliberately a manual, user-clicked action, never auto-fired after a
 * swap — see ImportAjax's own class docblock and its ajax_swap()/
 * ajax_rollback() notes on why a blanket wp_cache_flush() is avoided right
 * after a table swap (it can trigger plugin hooks that query the just-
 * replaced tables and break the JSON response mid-request). This action is
 * lower-risk than that, but there's no reason to take on any of that risk
 * automatically when a simple button covers the same need.
 */
class DiviCacheAjax
{
    public function register(): void
    {
        add_action('wp_ajax_deployguard_clear_divi_cache', [$this, 'ajax_clear']);
    }

    /**
     * Also used by AdminMenu.php to decide whether to localize divi_active
     * at all (import-wizard.js only shows the button/note when this is
     * true) — a single source of truth for "is Divi active here."
     */
    public static function isDiviActive(): bool
    {
        return class_exists('ET_Core_PageResource');
    }

    public function ajax_clear(): void
    {
        AjaxGuard::verify();

        if (!self::isDiviActive()) {
            wp_send_json_error(['message' => __('Divi does not appear to be active on this site.', 'slnwp-deployguard')]);
        }

        try {
            \ET_Core_PageResource::remove_static_resources('all', 'all');
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => __('Could not clear Divi\'s cache: ', 'slnwp-deployguard') . $e->getMessage()]);
        }

        wp_send_json_success(['cleared' => true]);
    }
}
