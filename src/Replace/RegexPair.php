<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/** preg_replace()-based pair; falls back to the original subject if the pattern fails to compile/match rather than propagating null. Currently unused — see CaseSensitivePair. */
class RegexPair extends AbstractReplacePair
{
    public function apply(string $subject): string
    {
        $result = preg_replace($this->pattern, $this->replace, $subject);
        return null !== $result ? $result : $subject;
    }
}
