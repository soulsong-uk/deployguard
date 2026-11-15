<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Plain data object describing one requested import: source package path,
 * declared source/destination URLs (for UrlReplacer), and mode-specific
 * options. Built from Import Wizard POST data by ImportAjax::jobFromPost().
 * Carries no behaviour — ImportManager interprets a job against the
 * manifest read by PackageReader.
 */
class ImportJob
{
    public string $package_path        = '';
    public string $source_url          = '';
    public string $destination_url     = '';

    // Mode: full restore vs selective import
    public bool   $full_restore        = false;

    // Selective import options
    public string $conflict_strategy   = 'overwrite_by_slug'; // overwrite_by_slug|overwrite_by_id|skip_existing|create_new
    public string $author_strategy     = 'map_to_admin';       // map_to_admin|preserve_by_login|preserve_id

    // Pro: back up each installed plugin/theme a Selective import is about to
    // overwrite, before writing any file (ImportManager::tickPreImportBackup()).
    // Unticked by default. backup_bundle_plugin_files false = a plugin still on
    // WordPress.org at its installed version is recorded for a reinstall
    // instead of copied; themes are always copied.
    public bool   $backup_replaced_files      = false;
    public bool   $backup_bundle_plugin_files = false;

    public static function fromArray(array $data): self
    {
        $job = new self();
        foreach (get_object_vars($job) as $prop => $default) {
            if (isset($data[$prop])) {
                $job->$prop = $data[$prop];
            }
        }
        return $job;
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
