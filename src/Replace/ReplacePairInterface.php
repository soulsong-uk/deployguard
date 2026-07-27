<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/** One search/replace strategy (case-sensitive, case-insensitive, or regex) applied to a single string. */
interface ReplacePairInterface
{
    public function apply(string $subject): string;
}
