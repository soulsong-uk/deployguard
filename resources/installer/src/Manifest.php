<?php

namespace DeployGuard\Installer;

use DeployGuard\Installer\Sql\SqlEscaping;
use DeployGuard\Installer\Sql\ValueTokenizer;

/**
 * Everything that reads a specific *.deployguard.zip's contents — the
 * manifest.json inside it, and (for preflight's URL/plugins detection) a
 * couple of specific rows out of its exported options.sql. Zip-path safety
 * (validateZipPath) lives here too since it's the gate every other method
 * in this class assumes has already run.
 *
 * WordPress Coding Standards note: this is part of the standalone installer
 * (resources/installer/), running entirely outside WordPress — WP_Filesystem
 * isn't available (WordPress may not even be loaded, or may not exist yet on
 * a fresh Full Backup target), so ZipArchive's own stream API (fread/fclose
 * on a zip entry stream) is the only option. The exception messages thrown
 * here (ExceptionNotEscaped) are never echoed as raw HTML — bootstrap.php's
 * AJAX dispatcher only ever surfaces them through json_encode(), which
 * already handles safe encoding.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
class Manifest
{
    /**
     * Matches a plugin's main file path exactly as WordPress itself identifies
     * a plugin ('slug/main-file.php' or a flat 'file.php'), used to validate
     * plugin-file-path strings read from this manifest (or from POSTed
     * installer-wizard input) before they're trusted. Also defined, identically,
     * as DeployGuard\Import\ImportManager::PLUGIN_FILE_PATTERN on the plugin
     * side — this installer runs with no WordPress loaded and its own separate
     * autoloader, so it can't reference that class; keep both in sync if this
     * ever changes.
     */
    public const PLUGIN_FILE_PATTERN = '#^[A-Za-z0-9_.\-]+(?:/[A-Za-z0-9_.\-]+)?\.php$#';

    /**
     * Confines a POSTed zip path to DEPLOYGUARD_INSTALLER_ROOT — the destination
     * directory the installer's own dg-installer/ folder sits inside, not the
     * installer's own folder.
     */
    public static function validateZipPath(string $path): string
    {
        $allowed  = realpath(DEPLOYGUARD_INSTALLER_ROOT);
        $real     = realpath($path);
        if (!$real || !$allowed) {
            throw new \Exception('Invalid ZIP path — file not found.');
        }
        $sep = DIRECTORY_SEPARATOR;
        if (strncmp($real, $allowed . $sep, strlen($allowed) + 1) !== 0) {
            throw new \Exception('ZIP path is outside the installer directory.');
        }
        return $real;
    }

    public static function findZips(): array
    {
        $dir  = DEPLOYGUARD_INSTALLER_ROOT;
        // Both extensions: .dg.zip is what new exports write; .deployguard.zip
        // is the older naming a package sitting here from before this change
        // may still use.
        $zips = array_merge(
            glob($dir . DIRECTORY_SEPARATOR . '*.dg.zip') ?: [],
            glob($dir . DIRECTORY_SEPARATOR . '*.deployguard.zip') ?: []
        );
        $out  = [];
        foreach ($zips as $z) {
            $out[] = [
                'path' => str_replace('\\', '/', $z),
                'name' => basename($z),
                'size' => (int) filesize($z),
                'mode' => self::peekManifestMode($z),
            ];
        }
        return $out;
    }

    /**
     * Lenient, non-throwing peek at a package's manifest mode, for populating the
     * package dropdown (including packages this installer can't restore, like
     * selective — those still need to show up so the UI can explain why they're
     * disabled). Unlike readManifest(), this never rejects or throws; it
     * just reports whatever mode string (or 'unknown') it finds.
     */
    public static function peekManifestMode(string $zip_path): string
    {
        try {
            if (!class_exists('ZipArchive')) { return 'unknown'; }
            $zip = new \ZipArchive();
            if ($zip->open($zip_path) !== true) { return 'unknown'; }
            $json = $zip->getFromName('manifest.json');
            $zip->close();
            if ($json === false) { return 'unknown'; }
            $manifest = json_decode($json, true);
            return is_array($manifest) ? (string) ($manifest['mode'] ?? 'unknown') : 'unknown';
        } catch (\Throwable $e) {
            return 'unknown';
        }
    }

    public static function readManifest(string $zip_path): array
    {
        if (!class_exists('ZipArchive')) {
            throw new \Exception('ZipArchive PHP extension is not available.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            throw new \Exception('Cannot open ZIP: ' . basename($zip_path));
        }
        $json = $zip->getFromName('manifest.json');
        $zip->close();
        if ($json === false) {
            throw new \Exception('manifest.json not found in ZIP. This does not appear to be a DEPLOYGUARD package.');
        }
        $manifest = json_decode($json, true);
        if (!is_array($manifest)) {
            throw new \Exception('manifest.json is invalid.');
        }
        $mode = $manifest['mode'] ?? '';
        $supported = ['full_backup', 'plugin_backup', 'theme_backup', 'core_backup', 'media_backup'];
        if (!in_array($mode, $supported, true)) {
            throw new \Exception(
                $mode === 'selective'
                    ? 'Selective packages must be restored via the Import Wizard inside wp-admin (Selective Deploy -> Import) - this standalone installer only supports Full Backup, Plugin Backup, Theme Backup, Core Backup, and Media Files packages.'
                    : 'Unsupported package type for this installer. Got mode: ' . ($mode ?: 'unknown')
            );
        }
        self::verifyPackageIdentity($manifest);
        return $manifest;
    }

    /**
     * Duplicator-style pairing check: this installer copy was generated (see
     * InstallerBundle::configContents()) with the installer_package_id that was
     * minted once for one specific package at export time (manifest.json's
     * 'installer' key — see ManifestBuilder::build()). Refuses to proceed
     * against any other package — an installer copy left over from an older
     * export, or one downloaded for a different package entirely, should not
     * silently "work" against the wrong ZIP just because both happen to be
     * *.deployguard.zip files sitting in the same directory.
     */
    private static function verifyPackageIdentity(array $manifest): void
    {
        $expected = defined('DEPLOYGUARD_INSTALLER_PACKAGE_ID') ? (string) DEPLOYGUARD_INSTALLER_PACKAGE_ID : '';
        $actual   = (string) ($manifest['installer']['package_id'] ?? '');
        if ($expected === '' || $actual === '' || !hash_equals($expected, $actual)) {
            // "Re-download the installer" used to be the only advice given
            // here, but that's not actually the fix for the most common real
            // cause (confirmed via a live investigation): more than one
            // *.dg.zip sitting in this same directory, where dg-installer/'s
            // extracted config.php ended up carrying a DIFFERENT package's
            // identity than the one currently selected above. Re-downloading
            // changes nothing in that case — every loader download is
            // functionally identical once extracted here. The actual fix is
            // to remove the other package(s) from this directory (or the
            // dg-installer/ folder itself, so the next visit re-extracts
            // cleanly) and keep only the one being restored.
            throw new \Exception(
                'This installer copy is not paired with this package. If more than one *.dg.zip package is sitting in '
                . 'this same folder, remove the others (or delete this installer\'s dg-installer-… folder and open its loader file again) so '
                . 'only the package you want to restore remains. If this is the only package here, re-download the '
                . 'installer for it from DeployGuard\'s Packages screen (or the Export Wizard right after building it).'
            );
        }
    }

    /**
     * Read WP_SITEURL or WP_HOME constant from the backed-up wp-config.php in the ZIP.
     *
     * WordPress uses these constants instead of the options-table values, so all
     * generated page links in the content will match the constant — not what is
     * stored in wp_options.siteurl.  Reading the constant gives us the URL that was
     * actually in use on the source site.
     */
    public static function readSourceUrlFromWpConfig(string $zip_path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) { return ''; }
        $stream = $zip->getStream('files/core/wp-config.php');
        if ($stream === false) { $zip->close(); return ''; }
        $content = stream_get_contents($stream, 65536);
        fclose($stream);
        $zip->close();
        if (preg_match('/define\s*\(\s*["\']WP_(?:SITEURL|HOME)["\']\s*,\s*["\']([^"\']+)["\']\s*\)/i', $content, $m)) {
            return rtrim($m[1], '/');
        }
        return '';
    }

    /**
     * Read the actual siteurl stored in the options SQL file inside the backup ZIP.
     * Used as fallback when no wp-config.php constants are found.
     */
    public static function readSourceUrlFromBackup(string $zip_path, string $sql_dir, string $prefix): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) { return ''; }

        $entry  = $sql_dir . $prefix . 'options.sql';
        $stream = $zip->getStream($entry);
        if ($stream === false) { $zip->close(); return ''; }

        // siteurl is option_id 1 — always within the first 64 KB
        $chunk = fread($stream, 65536);
        fclose($stream);
        $zip->close();

        // Match VALUES(N, "siteurl", "URL", ...) — double or single quotes
        if (preg_match(
            '/INSERT INTO\s+`[^`]+`\s+VALUES\s*\(\s*\d+\s*,\s*["\']siteurl["\']\s*,\s*["\']([^"\']+)["\']/',
            $chunk,
            $m
        )) {
            return rtrim($m[1], '/');
        }
        return '';
    }

}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
