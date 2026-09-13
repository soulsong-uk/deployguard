<?php
/**
 * One post type's per-item picker — the generalized replacement for what
 * used to be a Pages-only picker (its Recent/All tabs, checkbox list and
 * select-all/none controls, formerly inlined directly in wizard.php).
 *
 * Renders SHELL ONLY: the toggle's picker container, tabs, toolbar, and an
 * empty list target per tab. The rows themselves arrive lazily from
 * ExportAjax::ajax_list_post_type_items() the first time the user actually
 * opens this picker — see that method's own docblock for why the old
 * render-everything-at-page-load approach (fine for a site's handful of
 * pages) could not simply be copy-pasted once per post type (fatal for a
 * post type with thousands of rows).
 *
 * Expects $deployguard_picker_type (a WP_Post_Type), $deployguard_is_pro,
 * and $deployguard_pro_badge already set by the including loop in
 * wizard.php. Every id/class here is namespaced with the post type's own
 * name so any number of these can coexist on one page — the name comes from
 * get_post_types(), i.e. WordPress's own [a-z0-9_-]{1,20} constraint, so
 * it's safe in an id/class attribute, but still esc_attr()'d throughout as
 * a matter of course.
 */
defined('ABSPATH') || exit;

use DeployGuard\Strings;

$deployguard_pt_name  = $deployguard_picker_type->name;
$deployguard_pt_label = $deployguard_picker_type->label;
?>
<div id="deployguard-item-picker-<?php echo esc_attr($deployguard_pt_name); ?>"
     class="deployguard-item-picker"
     data-type="<?php echo esc_attr($deployguard_pt_name); ?>"
     data-label="<?php echo esc_attr($deployguard_pt_label); ?>"
     style="display:none;margin:4px 0 12px 24px">
    <?php if ($deployguard_is_pro) : ?>
    <?php else : ?>
    <?php
    $deployguard_upsell_notice_key = 'items_pro_notice';
    require DEPLOYGUARD_PLUGIN_DIR . 'templates/export/partial-upsell-notice.php';
    ?>
    <?php endif; ?>
</div>
