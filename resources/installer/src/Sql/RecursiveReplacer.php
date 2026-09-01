<?php

namespace DeployGuard\Installer\Sql;

class RecursiveReplacer
{
    /**
     * $depth + $budget guard against unserialize() reconstructing a circular
     * reference (PHP's r:N;/R:N; backreference markers) — confirmed live against
     * a real Duplicator package-tracking row. A depth cap alone isn't enough: a
     * shared substructure revisited at every level can still blow up the TOTAL
     * number of calls exponentially even while the recursion stays shallow, so
     * $budget bounds total work across the whole call tree, decrementing on
     * every single call regardless of depth and short-circuiting everywhere
     * once exhausted. Without both of these, this recursion can run
     * indefinitely, exhausting memory/stack with zero output produced (the AJAX
     * response arrives empty, failing response.json() client-side, before any
     * error can even be caught). Values are far beyond any legitimate
     * WordPress option's real shape; hitting either cap means give up and leave
     * that branch untouched rather than crash the whole import.
     */
    public static function replace($data, array $search, array $replace, int $depth = 0, int &$budget = 20000)
    {
        if ($depth > 100 || $budget <= 0) { return $data; }
        $budget--;
        if (empty($search)) { return $data; }
        try {
            if (is_string($data)) {
                // Try unserialize
                if (strlen($data) > 3 && in_array($data[0], ['a','O','s','i','b','d','C','r'], true)) {
                    $uns = @unserialize($data);
                    if ($uns !== false || $data === serialize(false)) {
                        return serialize(self::replace($uns, $search, $replace, $depth + 1, $budget));
                    }
                }
                // Try JSON
                if (strlen($data) > 1 && ($data[0] === '{' || $data[0] === '[')) {
                    // Decode WITHOUT the associative-array flag so JSON objects
                    // become stdClass and JSON arrays stay PHP arrays — forcing
                    // both to arrays (json_decode($data, true), the previous
                    // form here) makes an empty object "{}" and an empty array
                    // "[]" indistinguishable, and json_encode() below then
                    // always re-emits "[]" for both, silently corrupting any
                    // schema that expects an object there (e.g. WP_Theme_JSON's
                    // global styles data, full of empty placeholder objects for
                    // uncustomized categories). Mirrors the fix already shipped
                    // in the live plugin's Replace.php — the is_object()/
                    // is_array() branches below already walk stdClass and
                    // arrays correctly, so just delegate to them.
                    $decoded = json_decode($data);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $result = self::replace($decoded, $search, $replace, $depth + 1, $budget);
                        return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                }
                return str_ireplace($search, $replace, $data);
            }
            if (is_array($data)) {
                foreach ($data as $k => $v) {
                    if ($budget <= 0) { break; }
                    $data[$k] = self::replace($v, $search, $replace, $depth + 1, $budget);
                }
                return $data;
            }
            if (is_object($data)) {
                foreach (get_object_vars($data) as $k => $v) {
                    if ($budget <= 0) { break; }
                    try { $data->$k = self::replace($v, $search, $replace, $depth + 1, $budget); } catch (\Throwable $e) {}
                }
                return $data;
            }
        } catch (\Throwable $e) { /* return original */ }
        return $data;
    }
}
