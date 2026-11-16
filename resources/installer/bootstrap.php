<?php
/**
 * DeployGuard — Standalone Installer
 *
 * This folder (dg-installer/) sits alongside a *.deployguard.zip package at
 * the root of the destination site (e.g. dropped into an empty hosting
 * account, or next to an existing WordPress install for Plugin/Theme/Core
 * Backup restores). Visit this file (dg-installer/bootstrap.php) in a
 * browser to run the restore wizard.
 *
 * Supports Full Backup packages (bootstraps a fresh WordPress install — no
 * existing WordPress required), and Plugin Backup / Theme Backup / Core
 * Backup packages (restores files directly into an existing WordPress
 * install — no database involved). Selective packages are not supported
 * here; restore those via the Import Wizard inside wp-admin.
 *
 * WordPress.org Plugin Check note: this file deliberately has NO
 * `defined('ABSPATH') || exit;` guard, and none should ever be added. That
 * guard exists to stop a WordPress template/include file from being requested
 * directly outside the WordPress bootstrap — the exact opposite of this
 * file's purpose, which is to run standalone, on-demand, in a browser,
 * frequently with no WordPress loaded (or even installed) at all — Full
 * Backup's entire "restore onto an empty server" capability depends on
 * ABSPATH never being required here. Plugin Check's
 * missing_direct_file_access_protection finding on this file is expected and
 * intentionally left unaddressed; "fixing" it would break the installer for
 * its primary use case.
 *
 * Requesting this file where it ships, inside the plugin's own folder
 * (wp-content/plugins/<plugin>/resources/installer/bootstrap.php), does
 * nothing: there is no config.php there (it is generated per package), so
 * it stops with an error before reading any input. Even with one, the
 * folder-name check below only lets the installer run from a folder named
 * dg-installer-<16+ random letters/digits>, which only the download loader
 * creates; anywhere else every installer action is refused.
 *
 * This file acts as both the AJAX endpoint (when $_POST['installer_action']
 * is set) and the HTML wizard UI (when loaded as a normal GET request) — it
 * only dispatches; the actual logic lives in the classes under src/.
 *
 * Unlike the single-file installer this replaced, every piece of restore
 * logic here ships as its own small, single-purpose class file (State,
 * Environment, Db, Manifest, Sql\*, Actions\*, Wizard) rather than one large
 * procedural script — see DeployGuard's project notes for why.
 */

define('DEPLOYGUARD_INSTALLER_VERSION', '1.0.0');

// This installer's own folder (dg-installer/) — where its class files,
// state file, and config.php live.
define('DEPLOYGUARD_INSTALLER_SELF_DIR', __DIR__);

// The destination site's root — dg-installer/'s parent directory. Every
// filesystem operation that touches the site being restored (wp-config.php,
// wp-content/, wp-admin/, .htaccess, the *.deployguard.zip package itself)
// uses this, not DEPLOYGUARD_INSTALLER_SELF_DIR.
define('DEPLOYGUARD_INSTALLER_ROOT', dirname(__DIR__));

// A .php file whose first line exits (see State::write()), so a direct web
// request returns nothing: the state holds database credentials and any
// admin password typed into the wizard. A .json file here was served as
// plain text by any web server.
define('DEPLOYGUARD_STATE_FILE', DEPLOYGUARD_INSTALLER_SELF_DIR . DIRECTORY_SEPARATOR . 'installer-state.php');

// The installer only runs from a folder whose name carries a long random
// token (dg-installer-<16+ letters/digits>), so its URL can't be guessed.
// The loader extracts it under such a name; a folder pulled out of the ZIP
// by hand is plain "dg-installer" and gets a "rename this folder" page
// instead of the wizard (renaming needs file access, which an attacker
// lacks). This is the default protection — see State::verifyAccess() for
// the optional database-password check on top.
define('DEPLOYGUARD_INSTALLER_FOLDER_OK', (bool) preg_match('/^dg-installer-[A-Za-z0-9]{16,}$/', basename(__DIR__)));

// ─── Autoloader ────────────────────────────────────────────────────────────
// Same PSR-4-ish pattern as the main plugin's own deployguard.php autoloader
// (DeployGuard\ -> src/) — no Composer, matching this project's no-build-step
// philosophy.
spl_autoload_register(function (string $class): void {
    $prefix = 'DeployGuard\\Installer\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file     = DEPLOYGUARD_INSTALLER_SELF_DIR . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

// ─── Per-package config ──────────────────────────────────────────────────
// config.php is generated fresh for every package (Full-Backup auto-embed,
// or the Packages page's "Download Installer" action) — never hand-written,
// never checked into version control. It defines two constants:
//   DEPLOYGUARD_INSTALLER_SECRET     — gates every AJAX action (State::verifySecret()).
//   DEPLOYGUARD_INSTALLER_PACKAGE_ID — this installer copy's paired package identity.
// Fails closed if it's missing rather than falling back to an empty secret
// silently — matching the fail-closed philosophy documented on
// State::verifySecret().
$deployguard_config_file = DEPLOYGUARD_INSTALLER_SELF_DIR . DIRECTORY_SEPARATOR . 'config.php';
if (!file_exists($deployguard_config_file)) {
    http_response_code(500);
    exit('DeployGuard Installer: config.php not found next to bootstrap.php. Re-download this installer from DeployGuard\'s Export Wizard or Packages screen — this copy is incomplete.');
}
require $deployguard_config_file;
if (!defined('DEPLOYGUARD_INSTALLER_SECRET')) {
    define('DEPLOYGUARD_INSTALLER_SECRET', '');
}
if (!defined('DEPLOYGUARD_INSTALLER_PACKAGE_ID')) {
    define('DEPLOYGUARD_INSTALLER_PACKAGE_ID', '');
}
// DeployGuard's "Require the database password to run the installer"
// setting, captured when the package was exported.
if (!defined('DEPLOYGUARD_INSTALLER_REQUIRE_DB_PASSWORD')) {
    define('DEPLOYGUARD_INSTALLER_REQUIRE_DB_PASSWORD', false);
}

// Package-identity pairing (Duplicator-style): DEPLOYGUARD_INSTALLER_PACKAGE_ID
// above is cross-checked against manifest.json's own installer.package_id by
// Manifest::readManifest() — called from every action that reads a specific
// *.deployguard.zip (PreflightAction, StartAction) — so this installer copy
// refuses to proceed against any package it wasn't generated for.

use DeployGuard\Installer\Actions\CleanupAction;
use DeployGuard\Installer\Actions\PreflightAction;
use DeployGuard\Installer\Actions\ScanAction;
use DeployGuard\Installer\Actions\StartAction;
use DeployGuard\Installer\Actions\TickFilesAction;
use DeployGuard\Installer\Actions\TickSqlAction;
use DeployGuard\Installer\State;
use DeployGuard\Installer\Wizard;

// ─── AJAX dispatcher ─────────────────────────────────────────────────────────
// No WordPress nonce exists here (this file runs outside WordPress — see the
// missing_direct_file_access_protection note above) — State::verifySecret()/
// verifyToken() a few lines below are the actual auth gate, checked via
// hash_equals() before any action runs. $_POST['installer_action'] and the
// per-action fields it's routed to are all (string)-cast and either compared
// with hash_equals(), attempted directly against the filesystem/DB, or
// validated against this installer's own manifest.json — never echoed or
// built into a raw query unescaped.
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
if (isset($_POST['installer_action'])) {
    header('Content-Type: application/json');
    try {
        $deployguard_action = (string) $_POST['installer_action'];

        if (!DEPLOYGUARD_INSTALLER_FOLDER_OK) {
            throw new \Exception('This installer folder must be renamed before it can run. Reload this page for instructions.');
        }

        // Every action requires either the per-package secret or, when the
        // database-password setting applies, the site's database password
        // (see State::verifyAccess()) — scan/preflight/start included.
        State::verifyAccess();

        switch ($deployguard_action) {
            case 'scan':
                $deployguard_result = (new ScanAction())->run();
                break;
            case 'preflight':
                $deployguard_result = (new PreflightAction())->run();
                break;
            case 'start':
                $deployguard_result = (new StartAction())->run();
                break;
            case 'tick_files':
                State::verifyToken();
                $deployguard_result = (new TickFilesAction())->run();
                break;
            case 'tick_sql':
                State::verifyToken();
                $deployguard_result = (new TickSqlAction())->run();
                break;
            case 'cleanup':
                State::verifyToken();
                $deployguard_result = (new CleanupAction())->run();
                break;
            default:
                throw new \Exception('Unknown action: ' . htmlspecialchars($deployguard_action, ENT_QUOTES));
        }
        echo json_encode(['success' => true, 'data' => $deployguard_result]);
    } catch (\Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ─── HTML wizard ─────────────────────────────────────────────────────────────

if (!DEPLOYGUARD_INSTALLER_FOLDER_OK) {
    Wizard::renderRenameNotice();
    exit;
}

Wizard::render();
