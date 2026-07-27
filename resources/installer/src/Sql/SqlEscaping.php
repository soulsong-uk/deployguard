<?php

namespace DeployGuard\Installer\Sql;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * $wpdb doesn't exist here (see Db.php's own note), so mysqli_real_escape_string()
 * against the raw mysqli connection this installer opened itself is the only
 * option for safely rewriting table-prefixed INSERT statements as they're
 * replayed against the destination database.
 */
// phpcs:disable WordPress.DB.RestrictedFunctions.mysql_mysqli_real_escape_string
class SqlEscaping
{
    /**
     * Reverses MySQL string-literal escaping on an already-unquoted token
     * (ValueTokenizer::tokenize()'s output with the outer quote chars
     * stripped) back to real bytes — \n, \r, \t, \0, \Z, plus \\ and the quote
     * char. Mirrors SqlImporter::parseValues()'s proven-correct inline unescape;
     * previously this only reversed the quote char and \\, leaving \r/\n/\t as
     * literal two-character text. That desynced PHP serialization length
     * prefixes (s:N:"...") from their real content length, so unserialize()
     * silently failed and this whole value fell through to a flat string
     * search-replace on the still-escaped blob — corrupting large nested
     * settings values (confirmed: Divi's et_divi option) instead of correctly
     * walking and re-serializing them.
     */
    public static function unescape(string $escaped): string
    {
        $out = '';
        $len = strlen($escaped);
        for ($i = 0; $i < $len; $i++) {
            $c = $escaped[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $next = $escaped[$i + 1];
                switch ($next) {
                    case 'n':  $out .= "\n";   break;
                    case 'r':  $out .= "\r";   break;
                    case 't':  $out .= "\t";   break;
                    case '0':  $out .= "\0";   break;
                    case 'Z':  $out .= "\x1a"; break;
                    default:   $out .= $next;  break; // \\, \", \'
                }
                $i++;
                continue;
            }
            $out .= $c;
        }
        return $out;
    }

    public static function remapPrefix(string $stmt, string $src, string $dest): string
    {
        return preg_replace('/`' . preg_quote($src, '/') . '([^`]+)`/', '`' . $dest . '$1`', $stmt);
    }

    public static function replaceInInsert(string $stmt, array $search, array $replace, \mysqli $conn): string
    {
        // Find ' VALUES(' (case-insensitive)
        $pos = stripos($stmt, ' VALUES(');
        if ($pos === false) { return $stmt; }

        // $header includes 'INSERT INTO `table` VALUES(' — keeps opening paren
        $header = substr($stmt, 0, $pos + 8);
        // $clause is the content between the outer parens (strips trailing ');')
        $clause = substr($stmt, $pos + 8, -2);

        $tokens  = ValueTokenizer::tokenize($clause);
        $changed = false;
        $rebuilt = [];

        foreach ($tokens as $token) {
            if (strtoupper($token) === 'NULL') {
                $rebuilt[] = 'NULL';
                continue;
            }
            // Handle both single-quoted ('...') and double-quoted ("...") strings.
            // TableHelper::escapeValue wraps values in double quotes, so we must handle both.
            $q = null;
            if (strlen($token) >= 2 && $token[0] === "'" && substr($token, -1) === "'") {
                $q = "'";
            } elseif (strlen($token) >= 2 && $token[0] === '"' && substr($token, -1) === '"') {
                $q = '"';
            }
            if ($q !== null) {
                $inner    = substr($token, 1, -1);
                $raw      = self::unescape($inner);
                $replaced = RecursiveReplacer::replace($raw, $search, $replace);
                if ($replaced !== $raw) {
                    $changed   = true;
                    $rebuilt[] = "'" . mysqli_real_escape_string($conn, $replaced) . "'";
                } else {
                    $rebuilt[] = $token;
                }
            } else {
                $rebuilt[] = $token; // numeric, hex, or other literal
            }
        }

        return $changed ? ($header . implode(', ', $rebuilt) . ');') : $stmt;
    }
}
// phpcs:enable WordPress.DB.RestrictedFunctions.mysql_mysqli_real_escape_string
