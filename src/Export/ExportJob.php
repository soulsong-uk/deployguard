<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Plain data object describing one requested export: which mode (full
 * backup / selective deploy / plugin/theme/core backup) and that mode's
 * options, built from the Export Wizard's POST data (see ExportAjax::jobFromPost())
 * or constructed directly by AutoBackupHooks for automatic pre-update backups.
 * Carries no behaviour — ExportManager is what actually interprets a job.
 */
class ExportJob
{
    // Mode: full backup vs selective deploy
    public bool   $full_backup       = false;
    public bool   $include_core      = false; // include WordPress core files in full backup
    public bool   $database_only     = false; // full backup: skip all file export, database tables only
    // Opt-in "Chunked Build (Large Sites)" — spreads the file-listing walk and the
    // system-zip archiving step (the two unchunked, single-request operations in an
    // otherwise fully chunked build) across multiple ticks instead of one, avoiding
    // a reverse-proxy timeout on a large site at the cost of a little overall time.
    // Off by default: fast and free on any site that isn't hitting the limit this
    // exists for. See ExportManager::tickFilesScan()/tickFilesZipExec().
    public bool   $chunked_build     = false;

    // Selective deploy options
    public array  $post_types       = [];
    // Pro only: specific page IDs to export instead of every page of that type.
    // Empty = no filter, i.e. every page matching post_types (today's behavior,
    // and always the case on Free/wporg — see ExportAjax::jobFromPost()).
    public array  $page_ids         = [];
    // Pro only: specific IDs per post type (any type, not just Pages) to export
    // instead of every row of that type — populated by the Export Wizard's
    // "Select these" changed-tracking auto-fill (see DeployTracker), never by
    // manual selection. Empty on Free/wporg and whenever auto-fill wasn't used.
    // Merged with page_ids by ExportManager::resolveNarrowedPostIds().
    public array  $narrow_post_ids  = [];
    public bool   $include_menus    = false;
    public bool   $include_media    = false;
    public string $media_mode      = 'all'; // 'all' or 'related'
    public bool   $include_plugins  = false;
    public bool   $include_themes   = false;
    public array  $plugin_slugs     = [];
    public array  $theme_slugs      = [];
    public array  $options_keys     = [];
    public string $package_name     = '';
    public string $profile_name     = '';
    // Set only by the Tracking Deploy panel (see gatherTrackingJob() in
    // export-wizard.js) — otherwise indistinguishable from a manually
    // configured Selective Deploy job, which ExportManager::defaultPackageName()
    // needs to know when the package name field is left blank.
    public bool   $tracking         = false;

    // Plugin Backup mode: back up specific plugin directories before updating them.
    public bool   $plugin_backup       = false;
    public array  $plugin_backup_slugs = []; // directory names, e.g. ['woocommerce', 'elementor']

    // Theme Backup mode: back up specific theme directories before updating them.
    public bool   $theme_backup       = false;
    public array  $theme_backup_slugs = []; // directory names, e.g. ['twentytwenty', 'divi']

    // Core Backup mode: back up wp-admin and wp-includes before a core update.
    public bool   $core_backup = false;

    // Option groups to include (group slugs from OptionsWhitelist::getGroups()).
    // Empty = all groups. Nothing is pre-selected in the UI.
    public array  $option_groups = [];

    // File extension exclusions (applied to all file-based export phases).
    // Defaults to zip and tar.gz — typically large plugin/theme backup archives.
    public array  $exclude_extensions = ['zip', 'tar.gz'];

    // Folder exclusions for full backup: paths relative to wp-content, e.g. 'updraft', 'uploads/large-video'.
    // Each becomes a */folder/* glob pattern applied during file scan.
    public array  $exclude_folders = [];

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
