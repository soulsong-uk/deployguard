<?php
/**
 * Settings screen — "Advanced" tab (Pro, 2026-12-07). Required from
 * templates/settings/index.php inside a DG_UPSELL block: Pro gets the form,
 * free a short upgrade note, the WordPress.org build no tab at all. Uses
 * $deployguard_is_pro and $deployguard_pro_badge from index.php.
 *
 * Everything here can leave a Full Backup without some of the site's data, so
 * it sits behind one switch that is off by default. See
 * DeployGuard\Export\AdvancedOptions.
 */
defined('ABSPATH') || exit;

use DeployGuard\Export\AdvancedOptions;
?>
<div class="deployguard-card">
    <div class="deployguard-section">
        <p class="deployguard-option-section"><?php esc_html_e('Advanced Options', 'slnwp-deployguard'); ?><?php echo $deployguard_pro_badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see $deployguard_pro_badge's own definition in index.php ?></p>
        <p><?php esc_html_e('Leave a large or troublesome database table out of your Full Backups, and skip a table a backup is stuck on, so you can still get a backup of everything else.', 'slnwp-deployguard'); ?></p>

        <?php if (!$deployguard_is_pro) : ?>
        <p>
            <?php esc_html_e('Advanced options are a DeployGuard Pro feature.', 'slnwp-deployguard'); ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=deployguard-settings&tab=upgrade')); ?>"><?php esc_html_e('Upgrade to Pro', 'slnwp-deployguard'); ?></a>
        </p>
        <?php endif; ?>

        <?php if ($deployguard_is_pro) :
            global $wpdb;
            $deployguard_adv          = (array) get_option(AdvancedOptions::OPTION, []);
            $deployguard_adv_enabled  = !empty($deployguard_adv['enabled']);
            $deployguard_adv_excludes = array_flip(AdvancedOptions::savedExcludes());
            $deployguard_adv_tables   = (new \DeployGuard\Export\SqlExporter())->getAllTables();
            // One information_schema read for every table's size (estimates).
            $deployguard_adv_stats = [];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only size lookup for this settings screen
            $deployguard_adv_rows = $wpdb->get_results('SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()', ARRAY_A);
            foreach ((array) $deployguard_adv_rows as $deployguard_adv_row) {
                $deployguard_adv_stats[$deployguard_adv_row['TABLE_NAME']] = $deployguard_adv_row;
            }
        ?>
        <div class="notice notice-warning inline" style="margin:12px 0;padding:8px 12px">
            <p style="margin:0"><strong><?php esc_html_e('Use with caution.', 'slnwp-deployguard'); ?></strong>
            <?php esc_html_e('A Full Backup without some tables is incomplete. When you restore it, this site keeps its own copies of the missing tables as they are, and on a new or empty server they simply won\'t exist, so the plugin that owns them may lose its data or stop working. WordPress\'s own tables are always backed up.', 'slnwp-deployguard'); ?></p>
        </div>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('deployguard_advanced_nonce'); ?>
            <input type="hidden" name="action" value="deployguard_save_advanced" />
            <input type="hidden" name="tab" value="advanced" />

            <p class="deployguard-option-section"><?php esc_html_e('Turn On Advanced Options', 'slnwp-deployguard'); ?></p>
            <label>
                <input type="checkbox" id="deployguard-advanced-enabled" name="deployguard_advanced_enabled" value="1" <?php checked($deployguard_adv_enabled); ?> />
                <?php esc_html_e('Use the table choices below, and show "Skip this table" while a Full Backup runs', 'slnwp-deployguard'); ?>
            </label>
            <p class="description"><?php esc_html_e('Off (default): every Full Backup includes every table, and your choices below are kept but not used.', 'slnwp-deployguard'); ?></p>

            <p class="deployguard-option-section"><?php esc_html_e('Tables in Full Backups', 'slnwp-deployguard'); ?></p>
            <p class="description"><?php esc_html_e('Untick a table to leave it out of every Full Backup. Sizes are the database\'s own estimates.', 'slnwp-deployguard'); ?></p>

            <?php // Greyed out until the switch above is on (settings.js keeps it in step); core tables stay greyed out. ?>
            <div class="deployguard-list deployguard-list-picker<?php echo $deployguard_adv_enabled ? '' : ' deployguard-advanced-tables-off'; ?>" id="deployguard-advanced-tables" role="table" aria-label="<?php esc_attr_e('Database tables', 'slnwp-deployguard'); ?>" style="max-width:640px;margin-top:8px">
                <div class="deployguard-list-header" role="row">
                    <div class="deployguard-col" role="columnheader" style="flex:0 0 32px"></div>
                    <div class="deployguard-col" role="columnheader" style="flex:3"><?php esc_html_e('Table', 'slnwp-deployguard'); ?></div>
                    <div class="deployguard-col" role="columnheader" style="flex:1"><?php esc_html_e('Rows', 'slnwp-deployguard'); ?></div>
                    <div class="deployguard-col" role="columnheader" style="flex:1"><?php esc_html_e('Size', 'slnwp-deployguard'); ?></div>
                </div>
                <?php
                $deployguard_adv_i = 0;
                foreach ($deployguard_adv_tables as $deployguard_adv_table) :
                    $deployguard_adv_short = AdvancedOptions::shortName($deployguard_adv_table, $wpdb->prefix);
                    if ($deployguard_adv_short === null) {
                        continue;
                    }
                    $deployguard_adv_core  = AdvancedOptions::isCoreTable($deployguard_adv_table, $wpdb->prefix);
                    $deployguard_adv_stat  = $deployguard_adv_stats[$deployguard_adv_table] ?? [];
                    $deployguard_adv_bytes = (int) ($deployguard_adv_stat['DATA_LENGTH'] ?? 0) + (int) ($deployguard_adv_stat['INDEX_LENGTH'] ?? 0);
                ?>
                <div class="deployguard-list-row<?php echo ($deployguard_adv_i % 2 === 1) ? ' deployguard-row-alt' : ''; ?>" role="row">
                    <div class="deployguard-col" role="cell" style="flex:0 0 32px;align-self:flex-start">
                        <input type="hidden" name="deployguard_tables_listed[]" value="<?php echo esc_attr($deployguard_adv_short); ?>" />
                        <input type="checkbox" class="<?php echo $deployguard_adv_core ? 'deployguard-advanced-core-table' : 'deployguard-advanced-table'; ?>" name="deployguard_tables_included[]" value="<?php echo esc_attr($deployguard_adv_short); ?>" aria-label="<?php echo esc_attr($deployguard_adv_table); ?>"
                            <?php checked($deployguard_adv_core || !isset($deployguard_adv_excludes[$deployguard_adv_short])); ?>
                            <?php disabled($deployguard_adv_core || !$deployguard_adv_enabled); ?> />
                    </div>
                    <div class="deployguard-col" role="cell" style="flex:3" data-label="<?php esc_attr_e('Table', 'slnwp-deployguard'); ?>">
                        <code><?php echo esc_html($deployguard_adv_table); ?></code>
                        <?php if ($deployguard_adv_core) : ?><span class="description"> (<?php esc_html_e('WordPress, always included', 'slnwp-deployguard'); ?>)</span><?php endif; ?>
                    </div>
                    <div class="deployguard-col" role="cell" style="flex:1" data-label="<?php esc_attr_e('Rows', 'slnwp-deployguard'); ?>"><?php echo esc_html(number_format_i18n((int) ($deployguard_adv_stat['TABLE_ROWS'] ?? 0))); ?></div>
                    <div class="deployguard-col" role="cell" style="flex:1" data-label="<?php esc_attr_e('Size', 'slnwp-deployguard'); ?>"><?php echo esc_html(size_format($deployguard_adv_bytes, 1) ?: '0 B'); ?></div>
                </div>
                <?php $deployguard_adv_i++; endforeach; ?>
            </div>

            <?php submit_button(__('Save Advanced Settings', 'slnwp-deployguard')); ?>
        </form>
        <?php endif; ?>
    </div>
</div>
