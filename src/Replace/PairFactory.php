<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/** Builds the right ReplacePairInterface strategy for a given pattern type. */
class PairFactory
{
    const REGEX           = 'REGEX';
    const CASE_SENSITIVE  = 'CASE_SENSITIVE';
    const CASE_INSENSITIVE = 'CASE_INSENSITIVE';

    public function create(string $pattern, string $replace, string $type = self::CASE_INSENSITIVE): ReplacePairInterface
    {
        switch ($type) {
            case self::REGEX:
                return new RegexPair($pattern, $replace);
            case self::CASE_SENSITIVE:
                return new CaseSensitivePair($pattern, $replace);
            default:
                return new CaseInsensitivePair($pattern, $replace);
        }
    }
}
