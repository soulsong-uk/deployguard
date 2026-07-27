<?php

namespace DeployGuard\Installer\Sql;

class ValueTokenizer
{
    public static function tokenize(string $clause): array
    {
        $tokens  = [];
        $buf     = '';
        $in_str  = false;
        $quote   = '';
        $len     = strlen($clause);

        for ($i = 0; $i < $len; $i++) {
            $c = $clause[$i];
            if ($in_str) {
                if ($c === '\\') {
                    $buf .= $c . ($clause[$i + 1] ?? '');
                    $i++;
                } elseif ($c === $quote) {
                    $buf    .= $c;
                    $in_str  = false;
                } else {
                    $buf .= $c;
                }
            } else {
                if ($c === "'" || $c === '"') {
                    $in_str = true;
                    $quote  = $c;
                    $buf   .= $c;
                } elseif ($c === ',') {
                    $tokens[] = trim($buf);
                    $buf      = '';
                } else {
                    $buf .= $c;
                }
            }
        }
        if ($buf !== '') { $tokens[] = trim($buf); }
        return $tokens;
    }
}
