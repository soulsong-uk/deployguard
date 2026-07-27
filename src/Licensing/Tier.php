<?php

namespace DeployGuard\Licensing;

defined('ABSPATH') || exit;

/**
 * Free-build variant of src/Licensing/Tier.php — copied over the staged copy
 * of that file by build.bat's `free` target. Keep this file's public shape
 * identical to src/Licensing/Tier.php at all times (same class name, same
 * method signature) — only the boolean literal differs.
 */
class Tier
{
    public static function isPro(): bool
    {
        return false; // Free build.
    }
}
