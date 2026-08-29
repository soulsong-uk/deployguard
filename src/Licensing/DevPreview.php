<?php

namespace DeployGuard\Licensing;

defined('ABSPATH') || exit;

/**
 * Dev-only visual aid, NOT a licensing/tier gate (see Tier for that) — when
 * logged in as the plugin's own developer, appends a small "(Pro)" label
 * next to every Pro-gated feature in the admin UI, so it's obvious at a
 * glance which features are Pro vs Free while working in the Pro source
 * tree, where every feature is otherwise fully unlocked and looks identical
 * to a Free one.
 *
 * Deliberately its own class, not a method on Tier — Tier.php is wholesale
 * swapped out per build tier (see build.bat's `copy /y build\tier-free\
 * Tier.php`), and any surviving DG_UPSELL-branch code that called a method
 * that swap doesn't define would fatal on a Free/wporg build. This class is
 * never swapped, so it's safe to call unconditionally on any tier.
 */
class DevPreview
{
    private const DEV_EMAIL = 'james@soulsong.co.uk';

    public static function isActive(): bool
    {
        if (!function_exists('wp_get_current_user')) {
            return false;
        }
        $user = wp_get_current_user();
        return $user && $user->exists() && strtolower((string) $user->user_email) === self::DEV_EMAIL;
    }

    /**
     * Escaped '(Pro)' badge markup, or '' when not the dev-preview user —
     * echo directly next to a Pro-gated feature's own label/heading.
     */
    public static function badge(): string
    {
        if (!self::isActive()) {
            return '';
        }
        return ' <span class="description" style="color:#996800;font-weight:600">(Pro)</span>';
    }
}
