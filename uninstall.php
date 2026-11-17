<?php
/**
 * Uninstall cleanup for the free and WordPress.org builds. The work itself is
 * in resources/uninstall-cleanup.php, which the Pro build runs from
 * Freemius's 'after_uninstall' action instead: Freemius refuses to deploy a
 * plugin with this file in its main folder, so build/pro-exclude-files.txt
 * leaves it out of Pro.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

require __DIR__ . '/resources/uninstall-cleanup.php';
