<?php

namespace DeployGuard\Security;

use DeployGuard\Filesystem\Fs;

defined('ABSPATH') || exit;

/**
 * Moves a PluginIntegrityScanner offender out of wp-content/plugins/ into a
 * protected holding directory, rather than deleting it outright — a
 * scanner-flagged item is a strong indicator, not a certainty (a
 * legitimately-installed plugin with a malformed/missing header would also
 * be flagged), so the initial action here is always reversible. A separate,
 * explicit permanentlyDelete() is the only irreversible step, and restore()
 * lets a false positive be put back exactly as it was.
 *
 * Quarantined items are tracked in one option (self::OPTION) rather than
 * re-derived from the quarantine directory's own contents on every page
 * load — same reasoning DeployGuard already applies elsewhere (e.g. the
 * deploy tracker): a directory listing can't tell you WHEN or WHY something
 * was quarantined, or reliably reconstruct its original location.
 *
 * Every .php file under a quarantined item is renamed to *.suspected (and
 * reversed on restore()) as defense-in-depth beyond the holding directory's
 * own .htaccess — a plain filesystem move plus a deny-all .htaccess is
 * already normally sufficient, but .htaccess is an Apache-only mechanism
 * (nginx ignores it entirely), so a renamed extension means the payload
 * can't execute as PHP even on a server where that protection doesn't apply.
 */
class PluginQuarantine
{
    const OPTION = 'deployguard_quarantined_plugins';

    public static function quarantineDir(): string
    {
        return WP_CONTENT_DIR . '/deployguard-quarantine';
    }

    /**
     * Creates and hardens the quarantine directory if it doesn't already
     * exist — normally done once at plugin activation (see Plugin::activate(),
     * which does the same for deployguard-packages/-imports/-tmp), but also
     * self-healed here for a site that upgraded to this feature in place
     * without a fresh activation, mirroring Plugin::maybeScheduleCrons()'s
     * own self-heal reasoning for the same class of gap.
     */
    public static function ensureDir(): void
    {
        $dir = self::quarantineDir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        Fs::chmod($dir, 0755);
        if (!file_exists($dir . '/.htaccess')) {
            Fs::putContents($dir . '/.htaccess',
                "Options -Indexes\n"
                . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n"
            );
            Fs::chmod($dir . '/.htaccess', 0644);
        }
        if (!file_exists($dir . '/index.php')) {
            Fs::putContents($dir . '/index.php', '<?php // Silence is golden.');
            Fs::chmod($dir . '/index.php', 0644);
        }
    }

    /** @return array<string, array{id:string, original_slug:string, type:string, quarantine_path:string, quarantined_at:int}> */
    public static function list(): array
    {
        return (array) get_option(self::OPTION, []);
    }

    /**
     * @param string      $slug  Directory or filename directly under WP_PLUGIN_DIR
     *                            — validated against a whitelist pattern by
     *                            the AJAX caller before this is ever reached
     *                            (never trust a client-supplied path
     *                            component outright).
     * @param string      $type  'directory' or 'file', from the same scan
     *                            result this slug came from.
     * @param string|null $error Set on failure to a human-readable reason —
     *                            confirmed live: the single most common real
     *                            failure is the quarantine directory existing
     *                            with the wrong OWNER (e.g. created once via
     *                            a WP-CLI/SSH session running as a different
     *                            OS user than the actual web server process),
     *                            which silently blocks every future move into
     *                            it with no PHP-level error otherwise
     *                            surfaced anywhere — a bare null return here
     *                            previously left that completely undiagnosable
     *                            without shell access to the server.
     * @return array{id:string, original_slug:string, type:string, quarantine_path:string, quarantined_at:int}|null
     *         null on any failure (source missing, move failed).
     */
    public static function quarantine(string $slug, string $type, ?string &$error = null): ?array
    {
        $source = WP_PLUGIN_DIR . '/' . $slug;
        if (!file_exists($source)) {
            $error = 'That item no longer exists at its expected location.';
            return null;
        }

        self::ensureDir();

        $id = wp_generate_password(12, false, false);
        $dest = self::quarantineDir() . '/' . $slug . '__' . gmdate('Ymd-His') . '__' . $id;

        if (!Fs::move($source, $dest)) {
            $error = sprintf(
                'Could not move it into the quarantine directory (%s). This usually means that directory is owned by a different user than the one your web server actually runs as (e.g. it was first created via an SSH/WP-CLI session running as a different account) — check its ownership/permissions, or delete the empty quarantine directory so it gets recreated correctly the next time something is quarantined through the actual website.',
                self::quarantineDir()
            );
            return null;
        }

        self::renameRunnableFiles($dest, $type, true);

        $entry = [
            'id'              => $id,
            'original_slug'   => $slug,
            'type'            => $type,
            'quarantine_path' => $dest,
            'quarantined_at'  => time(),
        ];

        $list = self::list();
        $list[$id] = $entry;
        update_option(self::OPTION, $list, false);

        return $entry;
    }

    /**
     * Moves a quarantined item back to wp-content/plugins/ under its
     * original name — for when the scan turned out to be a false positive.
     * Refuses to overwrite anything already occupying that path.
     *
     * @param string|null $error Set on failure to a human-readable reason —
     *                            see quarantine()'s own $error docblock for
     *                            the most common real cause (an ownership
     *                            mismatch on the quarantine directory).
     */
    public static function restore(string $id, ?string &$error = null): bool
    {
        $list = self::list();
        if (!isset($list[$id])) {
            $error = 'That item is no longer in quarantine.';
            return false;
        }
        $entry = $list[$id];
        $dest = WP_PLUGIN_DIR . '/' . $entry['original_slug'];
        if (file_exists($dest)) {
            $error = 'Something already exists at its original location — refusing to overwrite it.';
            return false;
        }

        self::renameRunnableFiles($entry['quarantine_path'], $entry['type'], false);

        if (!Fs::move($entry['quarantine_path'], $dest)) {
            // Best-effort: put the .suspected renaming back so the item is at
            // least left in a consistent (still-quarantined) state rather
            // than half-restored.
            self::renameRunnableFiles($entry['quarantine_path'], $entry['type'], true);
            $error = sprintf(
                'Could not move it back to %s. This usually means a permissions/ownership mismatch between the quarantine directory and your plugins folder.',
                WP_PLUGIN_DIR
            );
            return false;
        }

        unset($list[$id]);
        update_option(self::OPTION, $list, false);
        return true;
    }

    /**
     * Permanently, irreversibly deletes a quarantined item — the only
     * destructive step in this whole class. Always routed through
     * Fs::delete() (never a raw unlink/rmdir or $wp_filesystem call
     * directly), matching this project's own standing symlink-safety
     * convention for every recursive delete.
     */
    public static function permanentlyDelete(string $id): bool
    {
        $list = self::list();
        if (!isset($list[$id])) {
            return false;
        }
        $entry = $list[$id];
        $ok = Fs::delete($entry['quarantine_path'], $entry['type'] === 'directory');
        if (!$ok) {
            return false;
        }
        unset($list[$id]);
        update_option(self::OPTION, $list, false);
        return true;
    }

    /** Appended to every file quarantine neutralises. */
    private const SUSPECT_SUFFIX = '.suspected';

    /**
     * Extensions a web server may run as PHP. Malware often uses the less
     * obvious ones, so quarantine neutralises all of them, not just .php
     * (audit L2).
     */
    private const EXECUTABLE_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar'];

    /**
     * Files that change how PHP runs in their folder: .htaccess can map any
     * extension to PHP, .user.ini can auto-load a file into every request.
     */
    private const CONFIG_FILES = ['.htaccess', '.user.ini'];

    /** Whether quarantine must neutralise a file with this name. */
    private static function isRunnable(string $name): bool
    {
        $lower = strtolower($name);
        if (in_array($lower, self::CONFIG_FILES, true)) {
            return true;
        }
        $ext = pathinfo($lower, PATHINFO_EXTENSION);
        return $ext !== '' && in_array($ext, self::EXECUTABLE_EXTENSIONS, true);
    }

    /**
     * $neutralise = true: appends SUSPECT_SUFFIX to every runnable file
     * (isRunnable()). false: strips it again, but only from files whose
     * original name was runnable — which also restores items quarantined
     * before more extensions were covered (x.php.suspected).
     *
     * Applies to the single quarantined file itself (type 'file'), or every
     * matching file within the quarantined directory (type 'directory').
     * Never descends into a symlink (same principle as Fs::delete()'s own
     * recursive path — see this project's documented symlink-safety
     * incident): a symlink encountered here is skipped entirely.
     */
    private static function renameRunnableFiles(string $path, string $type, bool $neutralise): void
    {
        $apply = static function (string $file) use ($neutralise): void {
            $name = basename($file);
            if ($neutralise) {
                if (self::isRunnable($name)) {
                    Fs::move($file, $file . self::SUSPECT_SUFFIX);
                }
                return;
            }
            $len = strlen(self::SUSPECT_SUFFIX);
            if (strlen($name) > $len && substr($name, -$len) === self::SUSPECT_SUFFIX && self::isRunnable(substr($name, 0, -$len))) {
                Fs::move($file, substr($file, 0, -$len));
            }
        };

        if ($type === 'file') {
            if (is_file($path) && !is_link($path)) {
                $apply($path);
            }
            return;
        }

        if (!is_dir($path) || is_link($path)) {
            return;
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if (!$item->isLink() && $item->isFile()) {
                $files[] = $item->getPathname();
            }
        }
        // Renamed after the walk, so renaming never disturbs the iterator.
        foreach ($files as $file) {
            $apply($file);
        }
    }
}
