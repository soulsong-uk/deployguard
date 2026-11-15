<?php

namespace DeployGuard\Installer;

/**
 * Installer session state (installer-state.php, one JSON blob per in-progress
 * restore behind an exit line) plus the auth gates every AJAX action passes
 * through: verifyAccess() (the per-package secret, or the site's database
 * password when that setting applies — gates every action including
 * scan/preflight/start) and verifyToken() (per-session token minted by
 * StartAction, gates only the tick_files/tick_sql/cleanup actions that
 * assume start() already ran).
 *
 * WordPress Coding Standards note: standalone installer file, runs outside
 * WordPress — verifySecret()/verifyToken() below ARE this file's nonce
 * equivalent (see above), so NonceVerification.Missing on the $_POST reads
 * inside them is a false positive, not a gap. Both values are cast to
 * string and compared with hash_equals(), never used unescaped.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class State
{
    /**
     * First line of the state file. The file is .php, so a direct web
     * request runs this and gets an empty response instead of the JSON
     * below it (which holds database credentials and any admin password).
     */
    private const GUARD = "<?php exit; ?>\n";

    public static function read(): array
    {
        if (!file_exists(DEPLOYGUARD_STATE_FILE)) { return []; }
        $raw = @file_get_contents(DEPLOYGUARD_STATE_FILE);
        if ($raw === false) { return []; }
        if (strncmp($raw, self::GUARD, strlen(self::GUARD)) === 0) {
            $raw = substr($raw, strlen(self::GUARD));
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function write(array $state): void
    {
        file_put_contents(DEPLOYGUARD_STATE_FILE, self::GUARD . json_encode($state, JSON_PRETTY_PRINT));
    }

    /**
     * Whether this session must prove access with the site's database
     * password instead of the per-package secret: DeployGuard's "Require the
     * database password" setting was on when the package was exported AND
     * WordPress already exists here (a wp-config.php to check against). On an
     * empty server there is no existing site to take over and nothing to
     * check against, so the random folder URL is the protection there.
     *
     * Decided once per session: StartAction records it in the state file, so
     * a wp-config.php the restore itself writes part-way through can't switch
     * modes under a running wizard. Before start() it's read from the
     * environment, which is also what Wizard::render() used for the page.
     */
    public static function dbPasswordRequired(): bool
    {
        $state = self::read();
        if (isset($state['auth_mode'])) {
            return $state['auth_mode'] === 'db_password';
        }
        return (bool) DEPLOYGUARD_INSTALLER_REQUIRE_DB_PASSWORD
            && file_exists(DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-config.php');
    }

    /** How many failed file paths are kept as examples. */
    private const MAX_EXAMPLES = 5;

    /**
     * Records one database row that couldn't be imported (audit P2-M1). The
     * caller writes $state back as usual. Counted per table, with the last
     * database error kept, so the completion screen can say what's missing
     * instead of reporting a clean success.
     */
    public static function noteRowFailure(array &$state, string $table, string $error): void
    {
        $entry = (array) ($state['row_failures'][$table] ?? []);
        $entry['count'] = (int) ($entry['count'] ?? 0) + 1;
        if ($error !== '') {
            $entry['error'] = $error;
        }
        $state['row_failures'][$table] = $entry;
    }

    /** Records one file that couldn't be written (audit P2-M1). */
    public static function noteFileFailure(array &$state, string $rel): void
    {
        $state['file_failures']['count'] = (int) ($state['file_failures']['count'] ?? 0) + 1;
        $examples = (array) ($state['file_failures']['examples'] ?? []);
        if (count($examples) < self::MAX_EXAMPLES && !in_array($rel, $examples, true)) {
            $examples[] = $rel;
        }
        $state['file_failures']['examples'] = $examples;
    }

    /**
     * Plain-English warnings for the completion screen: rows and files this
     * restore couldn't put back.
     *
     * @return string[]
     */
    public static function problemWarnings(array $state): array
    {
        $warnings = [];
        $files = (array) ($state['file_failures'] ?? []);
        if (!empty($files['count'])) {
            $warnings[] = sprintf(
                '%d file(s) could not be written and were not restored — usually a folder the web server isn\'t allowed to write to. For example: %s',
                (int) $files['count'],
                implode(', ', (array) ($files['examples'] ?? []))
            );
        }
        $missing = array_values(array_unique((array) ($state['missing_tables'] ?? [])));
        if (!empty($missing)) {
            $warnings[] = sprintf(
                'These tables were missing from the backup package and were not restored: %s. The package may have changed during the restore — re-download it and restore again.',
                implode(', ', $missing)
            );
        }
        foreach ((array) ($state['row_failures'] ?? []) as $table => $entry) {
            $warnings[] = sprintf(
                '%d row(s) of the %s table could not be imported%s. That data is missing from the restored site.',
                (int) ($entry['count'] ?? 0),
                (string) $table,
                !empty($entry['error']) ? ' (database said: ' . $entry['error'] . ')' : ''
            );
        }
        return $warnings;
    }

    /** The gate every installer action passes through first. */
    public static function verifyAccess(): void
    {
        if (self::dbPasswordRequired()) {
            self::verifyDbPassword();
            return;
        }
        self::verifySecret();
    }

    /**
     * Checks $_POST['site_db_password'] against DB_PASSWORD in this site's
     * wp-config.php. Fails closed when the password can't be read or is empty
     * (an empty password proves nothing), with the file-access way out.
     */
    public static function verifyDbPassword(): void
    {
        $expected = Db::readWpConfigDbPassword();
        if ($expected === null || $expected === '') {
            throw new \Exception('This installer requires the site\'s database password, but it could not be read from wp-config.php (it may be set from an environment variable, or be empty). To run the installer anyway, edit config.php in this installer\'s folder and change DEPLOYGUARD_INSTALLER_REQUIRE_DB_PASSWORD to false.');
        }
        $given = (string) ($_POST['site_db_password'] ?? '');
        if ($given === '' || !hash_equals($expected, $given)) {
            throw new \Exception('Incorrect database password. Enter the DB_PASSWORD value from this site\'s wp-config.php.');
        }
    }

    public static function verifyToken(): void
    {
        $state = self::read();
        $token = (string) ($_POST['token'] ?? '');
        if (empty($token) || empty($state['token']) || !hash_equals($state['token'], $token)) {
            throw new \Exception('Invalid or missing token.');
        }
    }

    /**
     * Gate applied to EVERY installer_action, including scan/preflight/start —
     * unlike verifyToken() (a per-SESSION check, only meaningful once start()
     * has minted a token), this is the per-DOWNLOAD secret baked into this
     * specific installer copy's config.php (see DEPLOYGUARD_INSTALLER_SECRET).
     * Without this, start() itself — the action that mints the session token —
     * had no gate at all, so anyone who could reach the URL could mint a valid
     * token for free and drive a full install; scan()/preflight() were equally
     * open and could disclose DB credentials / probe arbitrary MySQL hosts. If
     * config.php is missing or never stamped with a real secret, the constant
     * stays empty and hash_equals() against a real POSTed value can never
     * match, so the installer fails closed rather than open.
     */
    public static function verifySecret(): void
    {
        $secret = (string) ($_POST['secret'] ?? '');
        if (empty($secret) || empty(DEPLOYGUARD_INSTALLER_SECRET) || !hash_equals(DEPLOYGUARD_INSTALLER_SECRET, $secret)) {
            throw new \Exception('Invalid or missing installer secret. Re-download the installer from DeployGuard\'s Export or Packages screen — this copy is not authorized.');
        }
    }
}
