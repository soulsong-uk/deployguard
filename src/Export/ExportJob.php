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
    // Off by default, mirroring include_core's polarity: when off, any plugin
    // confirmed present on WordPress.org at its exact installed version is
    // excluded from the file scan, and the installer re-downloads it from
    // WordPress.org during restore instead (see ExportManager::resolvePluginRepoAvailability()).
    // Shared verbatim by Plugin Backup mode (same wording, same field, same
    // default) — the Export Wizard's own manual Plugin Backup panel sets
    // this the same way full_backup's checkbox does. Safe Update and
    // Reinstall (assets/js/safe-update.js) both build plugin_backup jobs
    // directly via POST and always send this explicitly rather than leaving
    // it to this field's default, but they no longer send the same value:
    // Reinstall always sends include_plugin_files=1 (its whole purpose is a
    // same-request, no-network-dependency safety copy that must never depend
    // on WordPress.org being reachable later), while Safe Update sends the
    // user's own per-action checkbox choice, defaulted from Settings →
    // Features → Safe Update Backup Method.
    public bool   $include_plugin_files = false;
    // Computed by ExportManager::init()/scan(), never read from POST (see
    // ExportAjax::jobFromPost() — these two keys are deliberately never set
    // there, so a client can't spoof them). slug => ['version' => ..., 'download_url' => ...]
    // and a list of human-readable warning strings, respectively.
    public array  $plugins_from_repo     = [];
    public array  $plugin_repo_warnings  = [];
    // Off by default, same polarity as include_plugin_files: when off, every
    // WordPress-generated image size (thumbnail/medium/large/custom sizes) is
    // excluded from the file scan — only the original upload is backed up —
    // and the restore side regenerates them via wp_generate_attachment_metadata()
    // (see ThumbnailRegenerator). Unlike plugins, no manifest list of "which
    // files were skipped" is needed: the restore side self-detects any
    // attachment whose recorded size file isn't actually on disk.
    public bool   $include_image_sizes = false;
    public bool   $database_only     = false; // full backup: skip all file export, database tables only
    // Full backup, opt-in: visitors, outside writes and scheduled tasks wait
    // while the database tables are read, so the backup matches one moment
    // (MaintenanceMode::startBackupPause()). Files are copied after it ends.
    public bool   $pause_site        = false;
    // Opt-in "Chunked Build (Large Sites)" — spreads the file-listing walk and the
    // system-zip archiving step (the two unchunked, single-request operations in an
    // otherwise fully chunked build) across multiple ticks instead of one, avoiding
    // a reverse-proxy timeout on a large site at the cost of a little overall time.
    // Off by default: fast and free on any site that isn't hitting the limit this
    // exists for. See ExportManager::tickFilesScan()/tickFilesZipExec().
    public bool   $chunked_build     = false;

    // Selective deploy options
    public array  $post_types       = [];
    // @deprecated Pages now travel through $narrow_post_ids['page'] like every
    // other post type, via the generalized per-post-type item picker — the
    // wizard no longer sends this. Kept, still parsed/merged (see
    // ExportManager::resolveNarrowedPostIds()/DeployTracker::updateAfterExport()),
    // purely so an ExportState job serialized by an older plugin version
    // still narrows correctly across an upgrade.
    public array  $page_ids         = [];
    // Pro only: specific IDs per post type (any type, including Pages) to
    // export instead of every row of that type — populated by the
    // per-post-type item picker's manual selection, and by the Export
    // Wizard's "Select these" changed-tracking auto-fill (see DeployTracker).
    // Empty on Free/wporg and whenever a type was left un-narrowed. Merged
    // with the legacy $page_ids by ExportManager::resolveNarrowedPostIds().
    public array  $narrow_post_ids  = [];
    public bool   $include_menus    = false;
    public bool   $include_media    = false;
    public string $media_mode      = 'all'; // 'all' or 'related'
    // Pro only: specific attachment IDs to export IN ADDITION to whatever the
    // 'related' scan finds from the exported posts. Populated only by the
    // Tracking Deploy panel / the changes-banner auto-fill (see DeployTracker's
    // media_items) — never by manual selection. This is the ONLY way a newly
    // uploaded attachment that no exported post references yet can travel,
    // since buildRelatedMediaList() can only ever find attachments reachable
    // FROM the posts being exported.
    public array  $media_ids       = [];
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
    // 'installed' (default, pins to whatever version is currently on this
    // site — matches full_backup's $include_plugin_files behavior exactly)
    // or 'latest' (always resolves to whatever WordPress.org currently
    // serves as the plugin's newest version, regardless of what's installed
    // here — e.g. for building a "current baseline" package not tied to this
    // specific site's installed versions). Only meaningful when
    // $include_plugin_files (above, shared with full_backup) is off.
    public string $plugin_backup_version_mode = 'installed';

    // Theme Backup mode: back up specific theme directories before updating them.
    public bool   $theme_backup       = false;

    // Pro: a pre-update backup made through the Plugins/Updates screens' own
    // Update buttons while automatic backups are on (safe-update.js). Marks the
    // package automatic (.meta 'auto'), like AutoBackupHooks' own backups.
    public bool   $auto_backup        = false;
    public array  $theme_backup_slugs = []; // directory names, e.g. ['twentytwenty', 'divi']

    // Core Backup mode: back up wp-admin and wp-includes before a core update.
    public bool   $core_backup = false;

    // Media Files mode: back up the whole uploads folder on its own, no
    // per-item picker (unlike plugin/theme backup) since there's nothing
    // meaningful to select — it's always every attachment. Shares
    // $include_image_sizes with full_backup (same field, same wording, same
    // default-off polarity — see that field's own docblock) for the
    // all-generated-sizes-vs-just-the-original-file choice.
    public bool   $media_backup = false;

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
