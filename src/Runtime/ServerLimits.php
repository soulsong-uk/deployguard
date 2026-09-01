<?php

namespace DeployGuard\Runtime;

defined('ABSPATH') || exit;

/**
 * Derives a tick's execution-time budget from the host's own PHP
 * configuration instead of trusting a single flat guess for every host.
 *
 * Modeled on a mechanism found in a competing plugin (Duplicator)'s
 * installer, with two deliberate adaptations for this codebase:
 *
 * 1. tickBudget() only ever clamps a caller's preferred budget DOWN, never
 *    up. This plugin's flat 5.0-second tick constants (FileExporter::
 *    LIST_MAX_SECONDS, SqlExporter::CHUNK_MAX_SECONDS) are an already-tested
 *    convention, and ExportManager's adaptive zip-byte-budget math is
 *    calibrated against exactly 5.0s — growing the derived budget past that
 *    on a host that merely CLAIMS headroom would invalidate that tuning for
 *    no real safety gain, since the actual binding constraint on many hosts
 *    is an undeclared reverse-proxy/FPM timeout that ini_get() can't see at
 *    all. The clamp only ever binds on a genuinely locked-down host.
 * 2. When max_execution_time reports 0/empty ("unlimited"), the budget is
 *    left unchanged rather than grown — "PHP says unlimited" is read as
 *    "the real ceiling is probably outside PHP's own visibility", not as
 *    license to run longer.
 *
 * raiseTimeLimit() verifies a raise actually took by RE-READING ini_get()
 * afterwards, rather than assuming @set_time_limit()'s silence means
 * success — some hosts disable it outright.
 */
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky -- deliberate, verified-not-trusted host-limit probing; see class docblock.
final class ServerLimits
{
    const SAFETY_MARGIN_SECONDS  = 2.0;
    const ABSOLUTE_FLOOR_SECONDS = 1.0;

    /**
     * Whether $setting can actually be changed at runtime via ini_set() —
     * checked before ever attempting a raise, not after. Fails open (assumes
     * changeable) if ini_get_all() itself is disabled, since that's a
     * reason to skip the check, not a reason to skip the raise attempt.
     */
    public static function isChangeable(string $setting): bool
    {
        if (!function_exists('ini_set')) {
            return false;
        }
        $all = @ini_get_all(null, true);
        if (!is_array($all) || !isset($all[$setting]['access'])) {
            return true;
        }
        return (bool) ($all[$setting]['access'] & INI_USER);
    }

    /**
     * Attempts to raise max_execution_time to $seconds and reports whether
     * it actually took, by re-reading ini_get() afterward — a host that
     * silently ignores set_time_limit() (some do) previously left callers
     * assuming a 300s budget they never actually had.
     */
    public static function raiseTimeLimit(int $seconds): bool
    {
        if (!function_exists('set_time_limit') || !self::isChangeable('max_execution_time')) {
            return false;
        }
        @set_time_limit($seconds);
        $now = (int) ini_get('max_execution_time');
        return $now === 0 || $now >= $seconds;
    }

    /**
     * Clamps $preferred down to fit within this request's remaining
     * max_execution_time headroom (limit minus SAFETY_MARGIN_SECONDS minus
     * time already spent this request), never up — see class docblock.
     */
    public static function tickBudget(float $preferred): float
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit <= 0) {
            return $preferred;
        }
        $request_start = isset($_SERVER['REQUEST_TIME_FLOAT'])
            ? (float) $_SERVER['REQUEST_TIME_FLOAT']
            : microtime(true);
        $elapsed  = microtime(true) - $request_start;
        $headroom = $limit - self::SAFETY_MARGIN_SECONDS - $elapsed;
        return max(self::ABSOLUTE_FLOOR_SECONDS, min($preferred, $headroom));
    }
}
