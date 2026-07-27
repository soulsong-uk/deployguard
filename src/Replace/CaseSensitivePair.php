<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/** str_replace()-based pair. Currently unused — PairFactory is only ever invoked with CASE_INSENSITIVE — but kept as a selectable strategy for callers that need exact-case matching. */
class CaseSensitivePair extends AbstractReplacePair
{
    public function apply(string $subject): string
    {
        return str_replace($this->pattern, $this->replace, $subject);
    }
}
