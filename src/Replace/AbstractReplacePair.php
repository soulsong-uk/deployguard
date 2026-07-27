<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/** Base class holding the pattern/replace pair; apply() here is a pass-through, overridden by each concrete strategy. */
abstract class AbstractReplacePair implements ReplacePairInterface
{
    protected string $pattern;
    protected string $replace;

    public function __construct(string $pattern, string $replace)
    {
        $this->pattern = $pattern;
        $this->replace = $replace;
    }

    public function apply(string $subject): string
    {
        return $subject;
    }
}
