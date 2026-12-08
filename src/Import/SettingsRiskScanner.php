<?php

namespace DeployGuard\Import;

defined('ABSPATH') || exit;

/**
 * Reads a Selective package's settings rows (sql/options.sql) before an
 * import starts, and reports two kinds of risk the Import Wizard must warn
 * about (audit P2-H1/P2-H2). Settings are written straight to the live
 * options table during an import, with no preview step, so this is the only
 * point where the person can still decide.
 *
 *  - credentials: settings that hold a password, API key, secret or token
 *    (e.g. a payment gateway's live secret key). Importing them replaces this
 *    site's own credentials with the source site's. The import needs an extra
 *    confirmation (ImportAjax::ajax_init()).
 *  - site_flags: changes to "Discourage search engines", "Anyone can
 *    register" and the default role — per-site choices a dev site usually
 *    sets differently from live. Shown as warnings only.
 *
 * Read-only: never decompresses more than options.sql, never writes.
 */
class SettingsRiskScanner
{
    /** Key/name fragments that mark a credential. */
    private const CREDENTIAL_PATTERN = '/(secret|passw(?:or)?d|passwd|api_?key|apikey|private_?key|access_?token|auth_?token|client_secret|license_?key)/i';

    /**
     * Key/name fragments that look credential-like but describe one: a
     * setting's label, message text, length limit, URL slug or on/off switch.
     */
    private const NOT_A_CREDENTIAL_PATTERN = '/(message|label|text|length|meter|endpoint|url|link|placeholder|confirm|show|min_|max_|enable|require|reset|lost|strength|copy)/i';

    /**
     * @return array{credentials: array<string, string[]>, site_flags: string[]}
     *         credentials: option name => the credential-like field names in it
     */
    public static function scan(string $zip_path): array
    {
        $result = ['credentials' => [], 'site_flags' => []];
        if (!class_exists('ZipArchive')) {
            return $result;
        }
        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return $result;
        }
        $stream = $zip->getStream('sql/options.sql');
        if ($stream === false) {
            $zip->close();
            return $result;
        }

        $incoming = [];
        $buffer   = '';
        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '' || strncmp($line, '--', 2) === 0 || strncmp($line, '/*', 2) === 0) {
                continue;
            }
            $buffer .= $line;
            if (substr($buffer, -1) !== ';') {
                continue;
            }
            $stmt   = $buffer;
            $buffer = '';
            if (!preg_match('/^INSERT INTO\s+`[^`]+`\s+VALUES\s*\((.+)\);$/s', $stmt, $m)) {
                continue;
            }
            // Positional: option_id, option_name, option_value, autoload.
            $tokens = SqlImporter::splitValues($m[1]);
            if (count($tokens) < 3 || !is_string($tokens[1])) {
                continue;
            }
            $name  = $tokens[1];
            $value = (string) ($tokens[2] ?? '');

            if (in_array($name, ['blog_public', 'users_can_register', 'default_role'], true)) {
                $incoming[$name] = $value;
            }

            $fields = self::credentialFields($name, $value);
            if (!empty($fields)) {
                $result['credentials'][$name] = $fields;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes a ZipArchive::getStream() entry stream read line by line; WP_Filesystem has no API for reading inside a ZIP.
        fclose($stream);
        $zip->close();

        $result['site_flags'] = self::siteFlagWarnings($incoming);
        return $result;
    }

    /**
     * Credential-looking fields in one setting: '(value)' when the setting
     * itself is a credential, otherwise the names of matching keys inside it.
     * A field only counts when it holds a real value (a string of 8+
     * characters that isn't just a number), which rules out on/off flags and
     * length limits.
     *
     * @return string[]
     */
    public static function credentialFields(string $name, string $raw_value): array
    {
        $fields = [];
        $value  = maybe_unserialize($raw_value);

        if (is_string($value) && self::looksLikeCredentialKey($name) && self::looksLikeSecretValue($value)) {
            $fields[] = '(value)';
        }

        $walk = static function ($node, int $depth) use (&$walk, &$fields): void {
            if ($depth > 20 || (!is_array($node) && !is_object($node))) {
                return;
            }
            foreach ((array) $node as $key => $child) {
                if (is_string($key) && is_scalar($child) && self::looksLikeCredentialKey($key) && self::looksLikeSecretValue((string) $child)) {
                    $fields[] = $key;
                }
                $walk($child, $depth + 1);
            }
        };
        $walk($value, 0);

        return array_values(array_unique($fields));
    }

    private static function looksLikeCredentialKey(string $key): bool
    {
        if (preg_match(self::NOT_A_CREDENTIAL_PATTERN, $key)) {
            return false;
        }
        if (preg_match(self::CREDENTIAL_PATTERN, $key)) {
            return true;
        }
        return false;
    }

    private static function looksLikeSecretValue(string $value): bool
    {
        $value = trim($value);
        return strlen($value) >= 8 && !is_numeric($value);
    }

    /**
     * Plain-English warnings for per-site switches the import would change on
     * THIS site. Only a change in the risky direction is reported.
     *
     * @param array<string,string> $incoming option name => value in the package
     * @return string[]
     */
    public static function siteFlagWarnings(array $incoming): array
    {
        $warnings = [];

        if (isset($incoming['blog_public']) && $incoming['blog_public'] === '0' && (string) get_option('blog_public', '1') !== '0') {
            $warnings[] = 'This import turns on "Discourage search engines from indexing this site" (Settings → Reading). Search engines will stop indexing this site until you turn it off again.';
        }

        if (isset($incoming['users_can_register']) && $incoming['users_can_register'] === '1' && (string) get_option('users_can_register', '0') !== '1') {
            $warnings[] = 'This import turns on "Anyone can register" (Settings → General). Anyone will be able to create an account on this site.';
        }

        if (isset($incoming['default_role']) && $incoming['default_role'] !== '' && $incoming['default_role'] !== (string) get_option('default_role', 'subscriber')) {
            $role  = sanitize_key($incoming['default_role']);
            $extra = in_array($role, ['administrator', 'editor', 'shop_manager'], true)
                ? ' Anyone who registers would get this powerful role.'
                : '';
            $warnings[] = sprintf(
                'This import changes the role new users get from "%s" to "%s" (Settings → General).%s',
                (string) get_option('default_role', 'subscriber'),
                $role,
                $extra
            );
        }

        return $warnings;
    }
}
