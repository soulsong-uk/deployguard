<?php
/**
 * Plugin Name: DeployGuard
 * Plugin URI:  https://github.com/deployguard/deployguard
 * Description: A real <strong>deployment &amp; update workflow</strong> for WordPress — make changes in development, push what changed, test, keep or roll back, <strong>keeping user data untouched</strong>. Every update backs up automatically and can be restored even if wp-admin won't load.
 * Version:     1.8.11
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author:      James Harvey
 * License:     GPLv2 or later
 * Text Domain: deployguard
 */

defined('ABSPATH') || exit;

/**
 * Plugin bootstrap.
 *
 * Defines plugin-wide constants, registers a PSR-4 autoloader for the
 * DeployGuard\ namespace (source lives under src/, no Composer/build step),
 * and wires activation/deactivation to Plugin::activate()/deactivate().
 * All actual behaviour (hooks, admin screens, AJAX handlers) is registered
 * from Plugin::boot(), not from this file.
 */

define('DEPLOYGUARD_VERSION',   '1.8.11');
// Bump after manually verifying Safe Update / Reinstall / Auto-backup against
// a new WordPress major release (see CLAUDE.md "Forward-compatibility watch list").
define('DEPLOYGUARD_TESTED_UP_TO', '7.0');
define('DEPLOYGUARD_PLUGIN_FILE', __FILE__);
define('DEPLOYGUARD_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DEPLOYGUARD_PLUGIN_URL', plugin_dir_url(__FILE__));

// PSR-4 autoloader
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

add_action('plugins_loaded', function (): void {
    \DeployGuard\Plugin::instance()->boot();
});

register_activation_hook(__FILE__, [\DeployGuard\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\DeployGuard\Plugin::class, 'deactivate']);
