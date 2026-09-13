<?php

namespace DeployGuard\Export;

defined('ABSPATH') || exit;

/**
 * Single source of truth for "which post types does the Export Wizard offer
 * as a manually-selectable checkbox" — previously inlined directly in
 * templates/export/wizard.php's own header. Extracted so the per-item
 * picker's AJAX endpoint (ExportAjax::ajax_list_post_type_items()) can
 * validate its post_type parameter against EXACTLY the same list the
 * template rendered a checkbox for, rather than maintaining two
 * hand-written copies that could silently drift.
 *
 * Deliberately excludes every show_ui => false type (Divi's et_template/
 * et_body_layout/etc., ACF's acf-field-group/acf-post-type/acf-taxonomy/
 * acf-ui-options-page) — those never appear as a picker checkbox at all;
 * they're auto-bundled behind their triggering settings group instead (see
 * ExportManager::resolveDiviTemplatePostTypes()/resolveAcfConfigPostTypes()),
 * with no manual selection possible. Giving them an item picker would imply
 * a selection the export pipeline has no way to honour.
 */
class SelectablePostTypes
{
    /** Otherwise get_post_types(['show_ui' => true])-visible types still hidden here. */
    public const SKIP = [
        'attachment', 'revision', 'nav_menu_item', 'custom_css', 'user_request', 'oembed_cache',
        'wp_navigation', 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page',
    ];

    /**
     * Post statuses Selective Deploy exports — shared by the item picker's
     * own list query and its "how many total" count, so neither can ever
     * disagree with the other (or with ExportManager's own query) about
     * what "every item of this type" means.
     */
    public const STATUSES = ['publish', 'draft', 'future', 'private', 'inherit'];

    /**
     * @return array{public: \WP_Post_Type[], builder: \WP_Post_Type[]}
     */
    public static function grouped(): array
    {
        $types   = get_post_types(['show_ui' => true], 'objects');
        $public  = [];
        $builder = [];
        foreach ($types as $type) {
            if (in_array($type->name, self::SKIP, true)) {
                continue;
            }
            if ($type->publicly_queryable || $type->public) {
                $public[] = $type;
            } else {
                $builder[] = $type;
            }
        }
        return ['public' => $public, 'builder' => $builder];
    }

    /** @return string[] every selectable post type's name */
    public static function names(): array
    {
        $grouped = self::grouped();
        return array_values(array_merge(
            array_map(static fn(\WP_Post_Type $t): string => $t->name, $grouped['public']),
            array_map(static fn(\WP_Post_Type $t): string => $t->name, $grouped['builder'])
        ));
    }

    public static function isSelectable(string $type): bool
    {
        return in_array($type, self::names(), true);
    }
}
