<?php

namespace DeployGuard\Import;

use DeployGuard\State\AbstractJobState;

defined('ABSPATH') || exit;

/**
 * Persists import job state between AJAX ticks — the import-side mirror of
 * Export\ExportState (same option-based storage + 4h TTL, separate option
 * prefix and ID namespace so an export and import running concurrently
 * never collide). Shared logic lives in AbstractJobState — see its own
 * docblock, which also explains why ImportState::cleanup() previously went
 * missing entirely (the two classes were separately hand-copied, and the
 * hourly sweep only ever called ExportState::cleanup()) until it was added
 * here. cleanupOrphanedFiles() for tmp dirs remains solely on ExportState,
 * since that one method already checks both option families by ID.
 */
class ImportState extends AbstractJobState
{
    const OPTION_PREFIX = 'deployguard_import_state_';
    const ID_PREFIX     = 'deployguard_imp_';
}
