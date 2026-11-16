<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Db;
use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Maintenance;
use DeployGuard\Installer\Sql\SqlEscaping;
use DeployGuard\Installer\State;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), running entirely outside WordPress —
 * WP_Filesystem and $wpdb aren't available (see Db.php's note; the whole
 * point of this tick is importing SQL into a database WordPress itself isn't
 * connected to yet), so this reads the package ZIP's SQL files with raw
 * fopen/fclose and executes them via the mysqli connection this installer
 * opened itself. wp_parse_url() isn't available either, so parse_url() is
 * used directly on strings this installer's own code already produced
 * (source_url/dest_url), not raw external input. No WordPress nonce exists
 * here either — bootstrap.php's dispatch calls State::verifyToken() (a
 * per-session token minted by StartAction) before routing to this class,
 * the standalone-installer equivalent of a nonce check for an action that
 * assumes start() already ran.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.DB.RestrictedFunctions, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.parse_url_parse_url, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
class TickSqlAction
{
    public function run(): array
    {
        $state      = State::read();
        $tables     = $state['tables'];
        $total_tbl  = count($tables);
        $idx        = (int) $state['sql_index'];
        $offset     = (int) $state['sql_offset'];

        // Re-entry guard: if JS somehow polls again after done, return immediately.
        if ($idx >= $total_tbl) {
            return ['done' => true, 'progress' => 100, 'message' => 'Database import complete.', 'site_url' => $state['dest_url'] ?? '', 'warnings' => State::problemWarnings($state)];
        }

        // Re-stamp .maintenance's timestamp each tick — see TickFilesAction's
        // identical call for why this must repeat on every tick, not just once.
        if (!empty($state['maintenance_enabled'])) {
            Maintenance::enable();
        }

        $zip_path       = $state['zip_path'];
        $sql_dir        = $state['sql_dir'];
        $src_prefix     = $state['src_prefix'];
        $dest_prefix    = $state['db_prefix'];
        $source_url     = $state['source_url'];
        $aux_source_url = $state['aux_source_url'] ?? '';
        $dest_url       = $state['dest_url'];
        $tmp_dir        = $state['tmp_dir'];

        // Build search/replace pairs from all known source URLs (both protocols each),
        // plus an http→https normalisation pass when the destination is https.
        ['search' => $search, 'replace' => $replace] = $this->buildUrlPairs([$source_url, $aux_source_url], $dest_url);

        // Compute destination table name
        $full_table = $tables[$idx];
        // $full_table comes straight from manifest.full_backup.tables (external — the
        // manifest is user-suppliable JSON, not re-derived from the ZIP's own contents),
        // and ends up quoted with a plain string-escaping function (mysqli_real_escape_string,
        // which does not escape backticks) rather than a real identifier-quoting one below —
        // a table name containing a backtick would otherwise break out of that identifier
        // and inject arbitrary SQL. No legitimate DeployGuard export ever produces a table
        // name outside this charset, so reject anything else outright.
        if (!preg_match('/^[A-Za-z0-9_]+$/', $full_table)) {
            throw new \Exception('Backup contains an invalid table name — refusing to import.');
        }
        $short_table = Environment::stripPrefix($full_table, $src_prefix);
        $dest_table  = $dest_prefix . $short_table;

        // Rewrite table-prefix-embedded meta_key/option_name values — WordPress core
        // stores a user's role/capability meta (and the site's own role definitions,
        // in wp_options) under a key literally equal to {table_prefix}{suffix}, not a
        // fixed literal string (see SqlImporter::PREFIXED_USERMETA_SUFFIXES/
        // PREFIXED_OPTION_SUFFIXES in the main plugin for the full rationale and the
        // WordPress core source references). Reuses the same value-token search/
        // replace mechanism already used for URL rewriting below, since these are
        // just string values within the row like any other — applied to the whole
        // row rather than a specific column, safe here since these are specific
        // compound literals (e.g. "wpsoul_capabilities") very unlikely to
        // coincidentally appear elsewhere in the same usermeta/options row.
        $prefixed_key_suffixes = [];
        if ($src_prefix !== $dest_prefix && $src_prefix !== '') {
            if ($short_table === 'usermeta') {
                $prefixed_key_suffixes = ['capabilities', 'user_level', 'user-settings', 'user-settings-time'];
            } elseif ($short_table === 'options') {
                $prefixed_key_suffixes = ['user_roles'];
            }
        }
        foreach ($prefixed_key_suffixes as $suffix) {
            $search[]  = $src_prefix . $suffix;
            $replace[] = $dest_prefix . $suffix;
        }
        // Recomputed here (not just once, above) since the prefix-remap pairs
        // just above are appended after the URL pairs and can make $search
        // non-empty on their own. Safe to check $search alone without also
        // re-checking $dest_url !== '' — buildUrlPairs() already guarantees
        // it never contributed anything when $dest_url was blank.
        $do_replace = !empty($search);

        // Extract SQL file from ZIP to tmp on first access
        $tmp_sql = $tmp_dir . DIRECTORY_SEPARATOR . rawurlencode($full_table) . '.sql';
        if (!file_exists($tmp_sql)) {
            $zip = new \ZipArchive();
            if ($zip->open($zip_path) !== true) { throw new \Exception('Cannot open backup ZIP.'); }
            $entry_name = $sql_dir . $full_table . '.sql';
            $stream = $zip->getStream($entry_name);
            if ($stream === false) {
                $zip->close();
                // Skip tables not found in ZIP — StartAction's own preflight should already
                // have caught this before the restore even began; logged here too as
                // defense in depth in case that check is ever bypassed (e.g. a hand-edited
                // state file resuming a run).
                error_log('[DeployGuard] Table SQL not found in package, skipping: ' . $entry_name); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- server-side record of a restore problem (no WordPress debug log exists yet here); also shown on the completion screen.
                // Also shown on the completion screen (audit P2-L2), so the
                // restore can't report a clean success with a table missing.
                $state['missing_tables'][] = $dest_table;
                $state['sql_index']  = $idx + 1;
                $state['sql_offset'] = 0;
                State::write($state);
                $pct = 66 + (int) round(($idx + 1) / max(1, $total_tbl) * 34);
                return ['done' => false, 'progress' => min(99, $pct), 'message' => 'Skipping ' . $dest_table . ' (not found in ZIP)…'];
            }
            $fp = fopen($tmp_sql, 'wb');
            stream_copy_to_stream($stream, $fp);
            fclose($fp);
            fclose($stream);
            $zip->close();
        }

        // Open DB
        $conn = Db::dbConnect($state['db_host'], $state['db_user'], $state['db_pass'], $state['db_name']);

        // Parse + execute SQL
        $fh     = fopen($tmp_sql, 'r');
        fseek($fh, $offset);
        $buffer = '';
        $start  = microtime(true);
        $budget = 5.0;

        while (!feof($fh) && (microtime(true) - $start) < $budget) {
            $line = fgets($fh);
            if ($line === false) { break; }
            $line = rtrim($line, "\r\n");

            // Skip empty lines, comments, and SET statements
            if ($line === ''
                || strncmp($line, '--', 2) === 0
                || strncmp($line, '/*', 2) === 0
                || stripos($line, 'SET FOREIGN_KEY_CHECKS') === 0
                || stripos($line, 'SET SQL_MODE') === 0) {
                continue;
            }

            $buffer .= $line;

            if (substr($buffer, -1) !== ';') { continue; }

            $stmt   = $buffer;
            $buffer = '';

            // Remap table prefix in backtick-quoted identifiers
            if ($src_prefix !== $dest_prefix && $src_prefix !== '') {
                $stmt = SqlEscaping::remapPrefix($stmt, $src_prefix, $dest_prefix);
            }

            // Anchored to the START of the statement, not stripos()'s previous
            // unanchored "anywhere in the string" match — an ordinary row's data
            // (e.g. a cached RSS feed option) can innocuously contain the literal
            // phrase "create table" (confirmed live: an Elegant Themes blog feed
            // cached in wp_options mentioning "...post templates to create tables
            // of contents..."). An unanchored match misidentified that INSERT row
            // as a CREATE TABLE statement, dropped the just-populated live table,
            // then tried to execute the INSERT's own text as CREATE TABLE SQL —
            // leaving the table gone for every subsequent legitimate INSERT,
            // surfacing as "Table '...' doesn't exist" partway through that
            // table's import. Matches this file's own INSERT branch below, which
            // was already correctly anchored the same way.
            if (stripos($stmt, 'CREATE TABLE') === 0) {
                $safe = '`' . mysqli_real_escape_string($conn, $dest_table) . '`';
                mysqli_query($conn, "DROP TABLE IF EXISTS {$safe}");
                mysqli_query($conn, $stmt);
            } elseif (stripos($stmt, 'INSERT INTO') === 0) {
                if ($do_replace) {
                    $stmt = SqlEscaping::replaceInInsert($stmt, $search, $replace, $conn);
                }
                // REPLACE INTO, not INSERT INTO: the destination table was just
                // dropped+recreated fresh above, so a duplicate-key conflict here
                // means the SOURCE export itself has two rows sharing a unique key
                // (confirmed live: a plugin's own cron-tracking option duplicated
                // in the source wp_options table) — REPLACE overwrites instead of
                // aborting the whole import over one row, matching the overwrite
                // behavior a Full Backup restore is expected to have. Needs no
                // column-name lookup since it accepts the exact same positional
                // VALUES(...) syntax INSERT already uses. Wrapped in try/catch as
                // defense-in-depth so any other single-row failure (not just a
                // duplicate key) can't abort the rest of the import either.
                $stmt = preg_replace('/^INSERT INTO/i', 'REPLACE INTO', $stmt, 1);
                // A failed row is counted and reported on the completion
                // screen (State::problemWarnings()), not only logged — the
                // restore used to say "restored successfully" with rows
                // missing (audit P2-M1).
                try {
                    if (mysqli_query($conn, $stmt) === false) {
                        State::noteRowFailure($state, $dest_table, (string) mysqli_error($conn));
                    }
                } catch (\Throwable $e) {
                    State::noteRowFailure($state, $dest_table, $e->getMessage());
                    error_log('[DeployGuard] Row import failed for ' . $dest_table . ': ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- server-side record of a restore problem (no WordPress debug log exists yet here); also shown on the completion screen.
                }
            }
        }

        $new_offset = ftell($fh);
        $file_done  = feof($fh);
        fclose($fh);
        mysqli_close($conn);

        if ($file_done) {
            @unlink($tmp_sql);
            $state['sql_index']  = $idx + 1;
            $state['sql_offset'] = 0;
        } else {
            $state['sql_offset'] = $new_offset;
        }

        $new_idx  = (int) $state['sql_index'];
        $done     = ($new_idx >= $total_tbl);
        $progress = $done ? 100 : 66 + (int) round(($new_idx + ($file_done ? 0 : 0.5)) / max(1, $total_tbl) * 34);

        if ($done) {
            // All tables imported — force siteurl/home to dest, clear rewrite cache, write .htaccess.
            // This runs here (not in the top guard) because JS stops polling on the first done:true response.
            $conn_done = Db::dbConnect($state['db_host'], $state['db_user'], $state['db_pass'], $state['db_name']);
            $pfx       = $state['db_prefix'];
            $dest_esc  = mysqli_real_escape_string($conn_done, $state['dest_url'] ?? '');

            // Guard against a package that silently skipped wp_options above (e.g. missing
            // from the ZIP, see the getStream()===false branch) — without this check the
            // UPDATE below throws an uncaught mysqli_sql_exception (PHP 8.1+ mysqli default
            // error mode) that surfaces to the user as a bare "table doesn't exist" message
            // with no indication the package itself was incomplete.
            if (!$this->tableExists($conn_done, $pfx . 'options')) {
                $conn_done->close();
                throw new \Exception('The restored database is missing the wp_options table — this backup package is incomplete. Re-export from the source site and try again.');
            }

            // Force siteurl and home to the destination URL. Guarded against a
            // blank dest_url — StartAction now rejects that up front, but this
            // is the actual write that would otherwise blank out siteurl/home
            // (unlike buildUrlPairs() below, which already treats a blank
            // dest_url as a no-op), so it gets its own explicit check rather
            // than trusting that guard is the only way to reach this point
            // (e.g. a state file written by an older installer version).
            if (($state['dest_url'] ?? '') !== '') {
                $conn_done->query("UPDATE `{$pfx}options` SET option_value = '{$dest_esc}' WHERE option_name IN ('siteurl', 'home')");
            }
            $conn_done->query("DELETE FROM `{$pfx}options` WHERE option_name = 'rewrite_rules'");

            // Update wp_posts.guid for all known source URL variants.
            // GUIDs should reflect the permanent new home of the content for staging→live
            // and server-move migrations.  We run one REPLACE per search term so MySQL
            // can use the column index efficiently.
            // Not fatal if wp_posts is missing (unlike wp_options above) — skip quietly,
            // same reasoning as the getStream()===false skip during table import itself.
            if ($this->tableExists($conn_done, $pfx . 'posts')) {
                $guid_pairs = $this->buildUrlPairs(
                    [$state['source_url'] ?? '', $state['aux_source_url'] ?? ''],
                    $state['dest_url'] ?? ''
                );
                foreach ($guid_pairs['search'] as $i => $search) {
                    // $replace is always $state['dest_url'] here (buildUrlPairs()
                    // never maps to anything else) — reuse the already-escaped
                    // $dest_esc from above rather than re-escaping per iteration.
                    if ($search === $guid_pairs['replace'][$i]) { continue; }
                    $s_esc = mysqli_real_escape_string($conn_done, $search);
                    $conn_done->query("UPDATE `{$pfx}posts` SET guid = REPLACE(guid, '{$s_esc}', '{$dest_esc}')");
                }
            }


            // Delay WordPress's own update-check crons a few hours rather than
            // letting them fire on the very next page load — a Full Backup's
            // restored cron schedule is often already "overdue" relative to the
            // current server clock, which otherwise triggers an update attempt
            // (and the site going into maintenance mode) before the admin has
            // even logged in to look around. Only these 3 core hooks are
            // touched; every other scheduled cron job (WooCommerce, etc.) is
            // left exactly as restored.
            $row = $conn_done->query("SELECT option_value FROM `{$pfx}options` WHERE option_name = 'cron' LIMIT 1");
            $cron_row = $row ? $row->fetch_assoc() : null;
            if ($cron_row) {
                $cron = @unserialize($cron_row['option_value']);
                if (is_array($cron)) {
                    $delay_hooks = ['wp_version_check', 'wp_update_plugins', 'wp_update_themes'];
                    $new_time    = time() + (6 * 3600);
                    $changed     = false;

                    foreach ($cron as $timestamp => $hooks) {
                        if (!is_int($timestamp) || !is_array($hooks)) { continue; }
                        foreach ($delay_hooks as $hook) {
                            if (empty($hooks[$hook])) { continue; }
                            $cron[$new_time][$hook] = ($cron[$new_time][$hook] ?? []) + $hooks[$hook];
                            unset($cron[$timestamp][$hook]);
                            $changed = true;
                        }
                        if (empty($cron[$timestamp])) {
                            unset($cron[$timestamp]);
                        }
                    }

                    if ($changed) {
                        ksort($cron);
                        $cron_esc = mysqli_real_escape_string($conn_done, serialize($cron));
                        $conn_done->query("UPDATE `{$pfx}options` SET option_value = '{$cron_esc}' WHERE option_name = 'cron'");
                    }
                }
            }

            $conn_done->close();

            // Write .htaccess only if one does not already exist.
            // When the backup included core files, file extraction already restored the
            // original .htaccess (which was working and may contain server-specific rules).
            // Overwriting it with a static template would break setups that need those
            // rules (e.g. NAS nginx passthrough directives, PHP handler lines, etc.).
            // The mu-plugin below calls flush_rewrite_rules(true) on first WordPress load,
            // which updates the WordPress rewrite block inside .htaccess via WP's own
            // generator — the right tool for the job on every server type.
            $d_url    = $state['dest_url'] ?? '';
            $htaccess = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . '.htaccess';
            if (!file_exists($htaccess)) {
                $url_path = parse_url($d_url, PHP_URL_PATH) ?: '/';
                $base     = rtrim($url_path, '/') . '/';
                $ht_rules = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase {$base}\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$base}index.php [L]\n</IfModule>\n# END WordPress\n";
                file_put_contents($htaccess, $ht_rules);
            }

            // Drop a mu-plugin that performs a hard rewrite flush on the first WordPress
            // load after restore.  flush_rewrite_rules(true) regenerates the rewrite_rules
            // option AND rewrites .htaccess via WordPress's own logic, which is more
            // reliable than our static .htaccess template.  The file self-deletes afterward.
            $mu_dir  = DEPLOYGUARD_INSTALLER_ROOT . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'mu-plugins';
            @mkdir($mu_dir, 0755, true);
            file_put_contents(
                $mu_dir . DIRECTORY_SEPARATOR . 'deployguard-flush-rules.php',
                "<?php\nadd_action('wp_loaded', function () {\n    flush_rewrite_rules(true);\n    @unlink(__FILE__);\n});\n"
            );

            // Second self-deleting mu-plugin: regenerates any attachment's image
            // sizes missing on disk. Shared with Media Files backup restore's own
            // completion point (TickFilesAction) — see Environment::
            // dropRegenThumbsMuPlugin()'s docblock for the full reasoning.
            // Deliberately unconditional (not gated on include_image_sizes) —
            // ThumbnailRegenerator::scanForMissing() self-detects nothing to do
            // and exits cheaply, so this also self-heals sizes missing for any
            // OTHER reason (truncated ZIP entry, a per-file extraction failure),
            // not just the ones this feature intentionally excluded at export.
            Environment::dropRegenThumbsMuPlugin($mu_dir);


            $state['phase'] = 'done';

            // Lift maintenance mode now that the restore has actually finished —
            // previously this only happened when the admin manually clicked "Delete
            // Installer" on the wizard's final step (CleanupAction), which could be
            // skipped or delayed indefinitely, leaving the site stuck showing
            // WordPress's maintenance page with no code path ever fixing it.
            // Maintenance::enable() is never called again after this tick stops
            // polling, so this won't get silently re-enabled afterward.
            if (!empty($state['maintenance_enabled'])) {
                Maintenance::disable();
            }
        }
        State::write($state);

        return [
            'done'         => $done,
            'progress'     => min(100, $progress),
            'message'      => $done ? 'Database import complete.' : ('Importing table ' . ($idx + 1) . ' of ' . $total_tbl . ': ' . $dest_table . '…'),
            // Per-table progress lines are 'detail' — the wizard hides them
            // behind the "Show detailed log" checkbox by default, collapsing a
            // run of them to a single live "currently importing…" line.
            'kind'         => $done ? 'milestone' : 'detail',
            'site_url'     => $done ? ($state['dest_url'] ?? '') : '',
            'warnings'     => $done ? State::problemWarnings($state) : [],
            'nginx_config' => $done ? $this->nginxConfig($state['dest_url'] ?? '') : '',
        ];
    }

    private function tableExists(\mysqli $conn, string $table): bool
    {
        $safe   = mysqli_real_escape_string($conn, $table);
        $result = $conn->query("SHOW TABLES LIKE '{$safe}'");
        return $result instanceof \mysqli_result && $result->num_rows > 0;
    }

    /**
     * Builds search/replace pairs rewriting one or more known source URLs to
     * a single destination: both http and https variants of each source URL,
     * plus a normalisation pass for any lingering http://{dest} reference
     * when the destination itself is https. Shared by the per-row SQL
     * rewrite pass in run() and the wp_posts.guid pass above — previously
     * two independently-maintained copies of this exact logic in this file.
     *
     * Returns empty pairs outright when $dest_url is blank — folding this
     * guard in here (rather than leaving it to each caller) is the actual
     * fix for a real bug this method's extraction surfaced: run()'s own
     * $do_replace flag was computed twice, and the second computation
     * (after appending table-prefix-remap pairs) dropped the
     * `$dest_url !== ''` condition the first one had, so a blank dest_url
     * could have replaced every source-URL occurrence in the whole restored
     * database with an empty string. Guaranteeing empty search/replace
     * arrays here whenever $dest_url is blank makes every caller's
     * "!empty($search)" check correct by construction instead of relying on
     * each one to separately remember the guard.
     *
     * @param string[] $source_urls
     * @return array{search: string[], replace: string[]}
     */
    private function buildUrlPairs(array $source_urls, string $dest_url): array
    {
        if ($dest_url === '') {
            return ['search' => [], 'replace' => []];
        }

        $search = [];
        foreach (array_unique(array_filter($source_urls)) as $src) {
            $search[] = preg_replace('#^https?://#i', 'https://', $src);
            $search[] = preg_replace('#^https?://#i', 'http://',  $src);
        }
        $search  = array_values(array_unique($search));
        $replace = array_fill(0, count($search), $dest_url);

        // Also normalise any lingering http:// references to the dest domain
        // when dest is https.
        $dst_http = preg_replace('#^https?://#i', 'http://', $dest_url);
        if ($dst_http !== $dest_url) {
            $search[]  = $dst_http;
            $replace[] = $dest_url;
        }

        return ['search' => $search, 'replace' => $replace];
    }

    /**
     * If the current server is nginx, return the location block the operator
     * needs to add to their nginx server config to enable pretty permalinks.
     * Returns an empty string on Apache (where .htaccess handles it).
     */
    private function nginxConfig(string $dest_url): string
    {
        $software = strtolower($_SERVER['SERVER_SOFTWARE'] ?? '');
        if (strpos($software, 'nginx') === false) {
            return '';
        }
        $url_path = parse_url($dest_url, PHP_URL_PATH) ?: '/';
        $base     = rtrim($url_path, '/') . '/';
        $index    = $base . 'index.php';
        return "location {$base} {\n    try_files \$uri \$uri/ {$index}?\$args;\n}";
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.DB.RestrictedFunctions, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.parse_url_parse_url
