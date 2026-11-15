<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Lists the standalone installer's real, unmodified source files
 * (resources/installer/) and builds the one generated file that goes with
 * them, config.php. Shared by ExportManager::bundleInstaller() (Full Backup:
 * bundled straight into the export ZIP) and ExportAjax::download_installer()
 * (Plugin/Theme/Core Backup, and re-downloads: served as a standalone
 * dg-installer.zip) so both delivery paths ship exactly the same file set.
 */
class InstallerBundle
{
    /**
     * @return array<string,string> archive-relative path ('bootstrap.php', 'src/State.php', ...) => absolute source path
     */
    public static function files(): array
    {
        $src_root = DEPLOYGUARD_PLUGIN_DIR . 'resources' . DIRECTORY_SEPARATOR . 'installer';
        if (!is_dir($src_root)) {
            return [];
        }

        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src_root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $rel          = str_replace('\\', '/', substr($file->getPathname(), strlen($src_root) + 1));
            $files[$rel] = $file->getPathname();
        }

        return $files;
    }

    /**
     * @param array{secret:string,package_id:string,require_db_password?:bool} $installer
     */
    public static function configContents(array $installer): string
    {
        return "<?php\n"
            . "// Generated at export/download time — one config.php per package, carrying\n"
            . "// that package's installer secret + identity (see manifest.json's 'installer'\n"
            . "// key, minted once by ManifestBuilder::build()).\n"
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- generating valid PHP source (a literal for the config.php this builds), not debug-dumping; var_export(...,true) is the correct, injection-safe way to embed a scalar as a PHP literal.
            . "define('DEPLOYGUARD_INSTALLER_SECRET', " . var_export($installer['secret'], true) . ");\n"
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- same reasoning as above
            . "define('DEPLOYGUARD_INSTALLER_PACKAGE_ID', " . var_export($installer['package_id'], true) . ");\n"
            . "// true = the installer asks for this site's database password before running.\n"
            . "define('DEPLOYGUARD_INSTALLER_REQUIRE_DB_PASSWORD', " . (!empty($installer['require_db_password']) ? 'true' : 'false') . ");\n";
    }
}
