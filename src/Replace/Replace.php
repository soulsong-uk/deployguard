<?php

namespace DeployGuard\Replace;

defined('ABSPATH') || exit;

/**
 * Standalone serialized find-and-replace engine.
 * Core algorithm derived from WPMDB's Replace class (deliciousbrains/wp-migrate-db),
 * which itself credits interconnectit/Search-Replace-DB.
 *
 * This version has no framework dependencies — pass search/replace arrays to the
 * constructor and call recursive_unserialize_replace() on any value.
 */
class Replace
{
    /** @var ReplacePairInterface[] */
    private array $pairs = [];

    private array $search;
    private array $replace;

    /**
     * @param string[] $search  Ordered list of strings to find.
     * @param string[] $replace Ordered list of replacement strings (same length as $search).
     */
    public function __construct(array $search, array $replace)
    {
        $this->search  = array_values($search);
        $this->replace = array_values($replace);

        $factory = new PairFactory();
        foreach ($this->search as $i => $pattern) {
            $this->pairs[] = $factory->create($pattern, $this->replace[$i], PairFactory::CASE_INSENSITIVE);
        }
    }

    /**
     * True when this instance has no search/replace pairs at all — e.g. a same-domain
     * import where source and destination URLs match. Lets a caller skip the full
     * unserialize/recurse/reserialize walk in recursive_unserialize_replace() entirely
     * rather than paying that cost only to have apply_replaces() no-op on every string.
     */
    public function isNoop(): bool
    {
        return empty($this->pairs);
    }

    /**
     * Apply all search/replace pairs to a plain string.
     */
    public function apply_replaces(string $subject): string
    {
        if (empty($this->pairs)) {
            return $subject;
        }
        foreach ($this->pairs as $pair) {
            $subject = $pair->apply($subject);
        }
        return $subject;
    }

    /**
     * Recursively unserialise, apply find/replace, and re-serialise.
     * Handles: serialized PHP, JSON, arrays, objects, plain strings.
     *
     * @param mixed $data
     * @param bool  $serialized  Whether $data needs re-serializing after processing.
     * @param int   $depth       Guards against unserialize() reconstructing a circular
     *                           reference (PHP's r:N;/R:N; backreference markers) —
     *                           confirmed live against a real Duplicator package-tracking
     *                           row.
     * @param int   $budget      A depth cap alone isn't enough: a shared substructure
     *                           revisited at every level can still blow up the TOTAL
     *                           number of calls exponentially while the recursion stays
     *                           shallow. $budget bounds total work across the whole call
     *                           tree, decrementing on every call regardless of depth and
     *                           short-circuiting everywhere once exhausted. Without both
     *                           of these guards this recursion can run indefinitely,
     *                           exhausting memory/stack with no output produced at all.
     *                           Values are far beyond any legitimate option's real
     *                           shape; hitting either cap means give up and leave that
     *                           branch untouched rather than crash the whole import.
     * @return mixed
     */
    public function recursive_unserialize_replace($data, bool $serialized = false, int $depth = 0, int &$budget = 20000)
    {
        if ($depth > 100 || $budget <= 0) {
            return $data;
        }
        $budget--;

        $is_json = false;

        try {
            if (is_string($data) && ($unserialized = @unserialize($data)) !== false) {
                // Avoid double-processing by checking it actually unserialized
                if ($unserialized !== false || $data === serialize(false)) {
                    $data = $this->recursive_unserialize_replace($unserialized, true, $depth + 1, $budget);
                } else {
                    $data = $this->apply_replaces($data);
                }
            } elseif (is_array($data)) {
                $tmp = [];
                foreach ($data as $key => $value) {
                    if ($budget <= 0) {
                        $tmp[$key] = $value;
                        continue;
                    }
                    $tmp[$key] = $this->recursive_unserialize_replace($value, false, $depth + 1, $budget);
                }
                $data = $tmp;
            } elseif (is_object($data)) {
                if ($this->is_cloneable($data)) {
                    $tmp = clone $data;
                    foreach ($data as $key => $value) {
                        if (is_int($key)) {
                            continue; // integer property keys are unpredictable
                        }
                        if ($budget <= 0) {
                            continue;
                        }
                        $tmp->$key = $this->recursive_unserialize_replace($value, false, $depth + 1, $budget);
                    }
                    $data = $tmp;
                }
            } elseif (is_string($data) && $this->is_json($data)) {
                // Decode WITHOUT the associative-array flag so JSON objects become
                // stdClass and JSON arrays stay PHP arrays — forcing both to arrays
                // (as json_decode($data, true) does) makes an empty object "{}" and
                // an empty array "[]" indistinguishable, and json_encode() below would
                // always re-emit "[]" for both, silently corrupting any schema that
                // expects an object there (e.g. WP_Theme_JSON's global styles data,
                // which is full of empty placeholder objects for uncustomized
                // categories). The existing is_object()/is_array() branches above
                // already walk stdClass and arrays correctly, so just delegate to them.
                $decoded = json_decode($data);
                $data    = $this->recursive_unserialize_replace($decoded, false, $depth + 1, $budget);
                $is_json = true;
            } elseif (is_string($data)) {
                $data = $this->apply_replaces($data);
            }

            if ($is_json) {
                $data = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            if ($serialized) {
                $data = serialize($data);
            }
        } catch (\Exception $e) {
            // Return original on failure — don't corrupt data
        }

        return $data;
    }

    private function is_cloneable(object $obj): bool
    {
        if ($obj instanceof \DateInterval || $obj instanceof \DatePeriod) {
            return false;
        }
        try {
            clone $obj;
            return true;
        } catch (\Error $e) {
            return false;
        }
    }

    private function is_json(string $data): bool
    {
        if (strlen($data) < 2) {
            return false;
        }
        $first = $data[0];
        if ($first !== '{' && $first !== '[') {
            return false;
        }
        json_decode($data);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Cheap, name-agnostic proxy for "how many elements will
     * recursive_unserialize_replace() have to visit" — WITHOUT actually
     * unserializing. A single substr_count() pass over the raw serialized
     * (SQL-escaped is fine — escaping only touches quotes/backslashes/
     * newlines, never the a:N:{ / s:N:" / O:N:" markers themselves) string,
     * counting PHP serialization type markers as a proxy for element count.
     *
     * This exists so oversized/deeply-nested option values can be identified
     * generically — by the objective shape of the data — rather than by
     * hardcoding the name of whichever theme/plugin produced the last one
     * found. Any theme or plugin that autoloads a large cached catalog
     * (Astra Sites' remote demo-site listing was the first real repro: one
     * row alone can carry ~350 nested arrays / ~2,000 string elements) looks
     * the same to this check, with zero foreknowledge of its name.
     */
    public static function estimateComplexity(string $raw): int
    {
        return substr_count($raw, 'a:') + substr_count($raw, 's:') + substr_count($raw, 'O:');
    }
}
