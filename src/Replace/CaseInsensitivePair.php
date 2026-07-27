<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/** str_ireplace()-based pair — the only strategy PairFactory is actually ever asked to build (see Replace's constructor). */
class CaseInsensitivePair extends AbstractReplacePair
{
    public function apply(string $subject): string
    {
        return str_ireplace($this->pattern, $this->replace, $subject);
    }
}
