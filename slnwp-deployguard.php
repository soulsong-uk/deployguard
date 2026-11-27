<?php
/**
 * Plugin Name: SLNWP DeployGuard
 * Plugin URI:  https://github.com/deployguard/deployguard
 * Description: A real <strong>deployment &amp; update workflow</strong> for WordPress — make changes in development, push what changed, test, keep or roll back, <strong>keeping user data untouched</strong>. Every update backs up automatically and can be restored even if wp-admin won't load.
 * Version:     1.8.90
 * Requires at least: 6.2
 * Requires PHP: 8.2
 * Author:      James Harvey
 * License:     GPLv2 or later
 * Text Domain: slnwp-deployguard
 */

defined('ABSPATH') || exit;

/*
 * Only one copy of DeployGuard may load. The plugin's folder used to be
 * deployguard/ and is now slnwp-deployguard/, so WordPress treats the two as
 * separate plugins and both can be active; loading the same functions and
 * constants twice is a fatal error. WordPress loads plugins in folder-name
 * order, so the old copy always loads first.
 *
 * The rest of this file sits inside the else on purpose: PHP declares
 * top-level functions before it runs any code, so an early return here would
 * not prevent that error. Nothing in this branch may use a DeployGuard\ class:
 * the autoloader registered is the OTHER copy's, reading its own src/.
 */
if (defined('DEPLOYGUARD_PLUGIN_FILE')) {
    // Another copy loaded first. Which one is switched off:
    //   - the old deployguard/ copy (always): it has no check like this one;
    //   - (Pro only) a free copy: Freemius installs Pro in its own
    //     slnwp-deployguard-premium/ folder, which loads after the free
    //     slnwp-deployguard/ one, so Pro arrives as a second plugin.
    // Silent, so the other copy's deactivation hook doesn't clear the cron
    // events this copy keeps using. LegacySlug::finishTakeover() completes the
    // job on the next admin load (runs this copy's activation setup, notice).
    $deployguard_other_copy = plugin_basename(DEPLOYGUARD_PLUGIN_FILE);
    $deployguard_replace    = '';
    if ($deployguard_other_copy === 'deployguard/deployguard.php') {
        $deployguard_replace = 'legacy';
    }
    // This copy is being DELETED, not activated: WordPress includes the main
    // file of a plugin that has no uninstall.php (the Pro build, see
    // resources/uninstall-cleanup.php) to run its uninstall callback, here
    // while another copy is the active one. Never switch that one off.
    $deployguard_uninstalling = function_exists('did_action') && did_action('pre_uninstall_plugin');
    if ($deployguard_replace !== '' && !$deployguard_uninstalling) {
        $deployguard_takeover = static function () use ($deployguard_other_copy, $deployguard_replace): void {
            deactivate_plugins($deployguard_other_copy, true);
            set_transient('deployguard_legacy_copy_replaced', $deployguard_replace, HOUR_IN_SECONDS);
        };
        // deactivate_plugins() exists while plugins load only on the request
        // that activates this copy; on any other wp-admin request it is loaded
        // just after, so finish there instead.
        if (function_exists('deactivate_plugins')) {
            $deployguard_takeover();
        } else {
            add_action('admin_init', $deployguard_takeover);
        }
    }
    unset($deployguard_other_copy, $deployguard_replace, $deployguard_takeover, $deployguard_uninstalling);
} else {

/**
 * Plugin bootstrap.
 *
 * Defines plugin-wide constants, registers a PSR-4 autoloader for the
 * DeployGuard\ namespace (source lives under src/, no Composer/build step),
 * and wires activation/deactivation to Plugin::activate()/deactivate().
 * All actual behaviour (hooks, admin screens, AJAX handlers) is registered
 * from Plugin::boot(), not from this file.
 */

define('DEPLOYGUARD_VERSION',   '1.8.90');
// Bump after manually verifying Safe Update / Reinstall / Auto-backup against
// a new WordPress major release (see CLAUDE.md "Forward-compatibility watch list").
define('DEPLOYGUARD_TESTED_UP_TO', '7.1');
// Single source of truth for the minimum PHP version — keep in sync by hand
// with the "Requires PHP" header above and readme.txt's "Requires PHP" line
// (same manual-sync convention already used for DEPLOYGUARD_VERSION against
// the "Version" header / readme's "Stable tag").
define('DEPLOYGUARD_MIN_PHP_VERSION', '8.2');
define('DEPLOYGUARD_PLUGIN_FILE', __FILE__);
define('DEPLOYGUARD_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DEPLOYGUARD_PLUGIN_URL', plugin_dir_url(__FILE__));



/**
 * True when the running PHP satisfies DEPLOYGUARD_MIN_PHP_VERSION. Deliberately
 * plain, untyped-nowhere-near-8.x procedural code (no DeployGuard\* class is
 * ever touched to answer this) so it can safely run and report the problem
 * even on PHP old enough that autoloading any class file under src/ — which
 * may use newer syntax — would otherwise fatal outright.
 */
function deployguard_php_version_ok() {
    return version_compare(PHP_VERSION, DEPLOYGUARD_MIN_PHP_VERSION, '>=');
}

/**
 * WordPress (5.1+) already refuses to ACTIVATE a plugin whose "Requires PHP"
 * header isn't met, reading the header via get_file_data() rather than
 * executing this file — so that path is already safe regardless of anything
 * below. This is the defensive fallback for the cases that check doesn't
 * cover: a plugin already active before a host downgrades PHP, or hosts old
 * enough to predate that WP-level enforcement. Runs on every request the
 * plugin is loaded for, not just activation.
 */
if (!deployguard_php_version_ok()) {
    add_action('admin_notices', function (): void {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            sprintf(
                // translators: %1$s is the minimum PHP version required, %2$s is the PHP version this site is currently running.
                esc_html__('DeployGuard requires PHP %1$s or higher and has not been loaded. This site is running PHP %2$s — ask your host to upgrade PHP, then reactivate DeployGuard.', 'slnwp-deployguard'),
                esc_html(DEPLOYGUARD_MIN_PHP_VERSION),
                esc_html(PHP_VERSION)
            )
        );
    });
} else {
    // PSR-4 autoloader — safe to register unconditionally (a lazy callback,
    // nothing under src/ is actually parsed until a DeployGuard\* class is
    // referenced), but only the plugins_loaded boot below is what triggers
    // that, and that's gated on the PHP check above.
    spl_autoload_register(function (string $class): void {
        $prefix = 'DeployGuard\\';
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
            return;
        }
        $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
        $file     = DEPLOYGUARD_PLUGIN_DIR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
        if (file_exists($file)) {
            require $file;
        }
    });

    if (is_multisite()) {
        // Not supported on multisite (audit H1, 2026-11-09): every site there
        // shares the user tables and plugins are network-wide, so restores and
        // backups built for one site would act on the whole network, and a
        // single site's admin could restore code or the network's users.
        // Nothing boots — no menus, AJAX handlers or cron work — so none of
        // that untested logic can run. The autoloader above stays registered
        // only so deactivation/uninstall can still load their classes.
        add_action('network_admin_notices', 'deployguard_multisite_notice');
        add_action('admin_notices', 'deployguard_multisite_notice');
    } else {
        add_action('plugins_loaded', function (): void {
            \DeployGuard\Plugin::instance()->boot();
        });
    }
}

/**
 * Shown to network admins only, on a multisite network where DeployGuard is
 * active but does nothing (see the is_multisite() branch above).
 */
function deployguard_multisite_notice() {
    if (!current_user_can('manage_network_plugins')) {
        return;
    }
    printf(
        '<div class="notice notice-error"><p>%s</p></div>',
        esc_html__('DeployGuard does not support WordPress multisite and has not been loaded. Deactivate it on this network.', 'slnwp-deployguard')
    );
}

/**
 * Refuses activation on multisite, before Plugin::activate() runs (same
 * registration-order reasoning as deployguard_activation_php_check() below).
 */
function deployguard_activation_multisite_check() {
    if (!is_multisite()) {
        return;
    }
    deactivate_plugins(plugin_basename(__FILE__), false, is_network_admin());
    wp_die(
        esc_html__('DeployGuard does not support WordPress multisite. Its backups and restores are built for a single site, and on a network they would act on every site at once. The plugin has been deactivated.', 'slnwp-deployguard'),
        esc_html__('Plugin Activation Error', 'slnwp-deployguard'),
        ['back_link' => true]
    );
}

/**
 * Registered FIRST so it runs before the Plugin::activate callback below —
 * WordPress fires every hooked activation callback in registration order,
 * and wp_die() halts execution outright, so on an incompatible PHP version
 * Plugin::activate() (which would touch newer-syntax class files) never runs.
 */
function deployguard_activation_php_check() {
    if (deployguard_php_version_ok()) {
        return;
    }
    deactivate_plugins(plugin_basename(__FILE__));
    wp_die(
        sprintf(
            // translators: %1$s is the minimum PHP version required, %2$s is the PHP version this site is currently running.
            esc_html__('DeployGuard requires PHP %1$s or higher — this site is running PHP %2$s. The plugin has been deactivated; ask your host to upgrade PHP, then activate DeployGuard again.', 'slnwp-deployguard'),
            esc_html(DEPLOYGUARD_MIN_PHP_VERSION),
            esc_html(PHP_VERSION)
        ),
        esc_html__('Plugin Activation Error', 'slnwp-deployguard'),
        ['back_link' => true]
    );
}

register_activation_hook(__FILE__, 'deployguard_activation_php_check');
register_activation_hook(__FILE__, 'deployguard_activation_multisite_check');
register_activation_hook(__FILE__, [\DeployGuard\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\DeployGuard\Plugin::class, 'deactivate']);

} // End of the only-one-copy guard at the top of this file.
