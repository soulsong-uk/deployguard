<?php

namespace DeployGuard\Installer;

/**
 * Installer session state (installer-state.json, one JSON blob per in-progress
 * restore) plus the two auth gates every AJAX action passes through:
 * verifySecret() (per-download secret baked into config.php — gates every
 * action including scan/preflight/start) and verifyToken() (per-session token
 * minted by StartAction, gates only the tick_files/tick_sql/cleanup actions
 * that assume start() already ran).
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
    public static function read(): array
    {
        if (!file_exists(DEPLOYGUARD_STATE_FILE)) { return []; }
        $raw = @file_get_contents(DEPLOYGUARD_STATE_FILE);
        if ($raw === false) { return []; }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function write(array $state): void
    {
        file_put_contents(DEPLOYGUARD_STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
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
