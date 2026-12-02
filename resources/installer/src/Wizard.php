<?php

namespace DeployGuard\Installer;

/*
 * WordPress Coding Standards note: this file is part of the standalone
 * installer (resources/installer/), which runs entirely outside WordPress —
 * often before a WordPress install exists on disk at all (Full Backup's
 * "bootstrap a fresh site" mode) or when wp-admin is broken (the whole reason
 * a standalone restore path exists at all — see DeployGuard's project
 * notes). esc_html()/esc_attr() and wp_enqueue_script() are WordPress
 * functions with no fallback here, since WordPress itself isn't loaded.
 * DEPLOYGUARD_INSTALLER_VERSION/DEPLOYGUARD_INSTALLER_SECRET are both
 * plugin-generated (a hardcoded string and a bin2hex() secret respectively —
 * never user input), and assets/wizard.js is a plain <script src> tag since
 * there is no enqueue system to register it with.
 */
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.EnqueuedResources.NonEnqueuedScript
class Wizard
{
    public static function render(): void
    {
        // In database-password mode the page carries no secret at all: every
        // request has to carry the password the person types (see
        // State::verifyAccess()). Otherwise the random folder URL is the
        // protection, and the page hands its own script the secret.
        $needs_db_password = State::dbPasswordRequired();
        ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>DeployGuard — Installer</title>
<style>
*{box-sizing:border-box}
/* Light palette (default). Dark equivalents are two identical selector groups
   below: the OS/browser preference wins unless the on-page toggle has forced
   light, and the toggle forcing dark always wins. Keep the three token lists
   in sync. */
:root{
  color-scheme:light;
  --bg:#f0f0f1;--fg:#1d2327;--faint:#9ca2a7;--muted:#646970;
  --card-bg:#fff;--card-border:#c3c4c7;--rule:#e2e4e7;--td-rule:#f0f0f0;
  --input-bg:#fff;--input-border:#8c8f94;
  --accent:#0073aa;--accent-hover:#006799;--accent-fg:#fff;
  --sec-bg:#f6f7f7;--sec-hover:#e2e4e7;
  --code-bg:#f0f0f0;--log-bg:#f6f7f7;--log-border:#ddd;
  --ok:#00a32a;--fail:#d63638;
  --n-info-bg:#f0f6fc;--n-info-bd:#72aee6;
  --n-ok-bg:#edfaef;--n-ok-bd:#00a32a;
  --n-err-bg:#fcf0f1;--n-err-bd:#d63638;
  --n-warn-bg:#fcf9e8;--n-warn-bd:#dba617;
}
@media (prefers-color-scheme:dark){
  :root:not([data-theme="light"]){
    color-scheme:dark;
    --bg:#16191d;--fg:#eceff1;--faint:#8c8f94;--muted:#a7aaad;
    --card-bg:#2c3338;--card-border:#3c434a;--rule:#3c434a;--td-rule:#3c434a;
    --input-bg:#2c3338;--input-border:#5a6169;
    --accent:#3582c4;--accent-hover:#4f94cd;--accent-fg:#fff;
    --sec-bg:#32373c;--sec-hover:#3c434a;
    --code-bg:#32373c;--log-bg:#101215;--log-border:#3c434a;
    --ok:#68de7c;--fail:#f86368;
    --n-info-bg:#1e2a38;--n-info-bd:#2271b1;
    --n-ok-bg:#1c2e22;--n-ok-bd:#00a32a;
    --n-err-bg:#33211f;--n-err-bd:#d63638;
    --n-warn-bg:#332d1a;--n-warn-bd:#dba617;
  }
}
:root[data-theme="dark"]{
  color-scheme:dark;
  --bg:#16191d;--fg:#eceff1;--faint:#8c8f94;--muted:#a7aaad;
  --card-bg:#2c3338;--card-border:#3c434a;--rule:#3c434a;--td-rule:#3c434a;
  --input-bg:#2c3338;--input-border:#5a6169;
  --accent:#3582c4;--accent-hover:#4f94cd;--accent-fg:#fff;
  --sec-bg:#32373c;--sec-hover:#3c434a;
  --code-bg:#32373c;--log-bg:#101215;--log-border:#3c434a;
  --ok:#68de7c;--fail:#f86368;
  --n-info-bg:#1e2a38;--n-info-bd:#2271b1;
  --n-ok-bg:#1c2e22;--n-ok-bd:#00a32a;
  --n-err-bg:#33211f;--n-err-bd:#d63638;
  --n-warn-bg:#332d1a;--n-warn-bd:#dba617;
}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--fg);margin:0;padding:20px}
.wrap{max-width:760px;margin:0 auto;background:var(--card-bg);border:1px solid var(--card-border);border-radius:4px;padding:28px 32px}
h1{font-size:1.4em;margin:0 0 20px;border-bottom:1px solid var(--rule);padding-bottom:12px;display:flex;align-items:baseline;gap:10px}
h1 small{font-size:.55em;color:var(--faint);font-weight:normal}
h2{font-size:1.1em;margin:0 0 16px}
#theme-toggle{margin-left:auto;align-self:center;padding:4px 10px;font-size:.78em;white-space:nowrap}
.step{display:none}
.step.active{display:block}
label{display:block;margin-bottom:4px;font-weight:600;font-size:.88em}
input[type=text],input[type=password],select{width:100%;padding:7px 10px;border:1px solid var(--input-border);border-radius:3px;font-size:.93em;margin-bottom:14px;background:var(--input-bg);color:var(--fg)}
.row2{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
button,.btn{padding:8px 18px;border:1px solid var(--accent);border-radius:3px;background:var(--accent);color:var(--accent-fg);cursor:pointer;font-size:.93em;text-decoration:none;display:inline-block;line-height:1.5}
button:hover,.btn:hover{background:var(--accent-hover)}
button:disabled{opacity:.5;cursor:not-allowed}
.btn-sec{background:var(--sec-bg);color:var(--fg);border-color:var(--input-border)}
.btn-sec:hover{background:var(--sec-hover)}
.notice{padding:10px 14px;border-radius:3px;margin-bottom:14px;border-left:4px solid;font-size:.92em}
.notice p{margin:0}
.n-info{background:var(--n-info-bg);border-color:var(--n-info-bd)}
.n-ok{background:var(--n-ok-bg);border-color:var(--n-ok-bd)}
.n-err{background:var(--n-err-bg);border-color:var(--n-err-bd)}
.n-warn{background:var(--n-warn-bg);border-color:var(--n-warn-bd)}
table.checks{width:100%;border-collapse:collapse;margin-bottom:14px}
table.checks td{padding:7px 8px;border-bottom:1px solid var(--td-rule);font-size:.9em;vertical-align:top}
table.checks td:first-child{width:30px;text-align:center}
.ok{color:var(--ok);font-size:1.1em}
.fail{color:var(--fail);font-size:1.1em}
.chk-note{color:var(--muted)}
.muted{color:var(--muted)}
.pbar-wrap{margin:10px 0 16px}
progress{width:100%;height:20px;border-radius:3px;display:block}
.pbar-label{font-size:.85em;color:var(--muted);margin-top:4px}
.log{background:var(--log-bg);border:1px solid var(--log-border);border-radius:3px;padding:10px 12px;max-height:180px;overflow-y:auto;font-size:.83em;font-family:monospace;white-space:pre-wrap;margin-top:10px}
.box{border:1px solid var(--rule);border-radius:3px;padding:14px 16px;margin-bottom:14px}
.box h3{margin:0 0 12px;font-size:.95em}
code{background:var(--code-bg);padding:2px 5px;border-radius:2px;font-size:.9em}
/* Activity spinner: spins continuously while database/file ticks keep coming
   back. JS pauses it mid-rotation (and turns it amber, with a note) if a tick
   is overdue, so a stalled restore actually looks stalled rather than the
   spinner running forever regardless. */
.spinner{display:inline-block;width:13px;height:13px;margin-right:7px;vertical-align:-2px;border:2px solid var(--rule);border-top-color:var(--accent);border-radius:50%}
.spinner.spin{animation:dg-spin .8s linear infinite}
.spinner.stalled{border-top-color:var(--n-warn-bd)}
.spinner.errored{border-top-color:var(--fail)}
@keyframes dg-spin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){
  .spinner.spin{animation:dg-pulse 1.2s ease-in-out infinite}
  @keyframes dg-pulse{0%,100%{opacity:1}50%{opacity:.25}}
}
.stall-note{color:var(--n-warn-bd);font-size:.82em;margin-top:6px}
.log-controls{margin:10px 0 0;font-size:.82em}
.log-controls label{display:inline-flex;align-items:center;gap:6px;font-weight:normal;margin:0}
.log-controls input{width:auto;margin:0}
</style>
<script>
// Apply a saved theme choice before first paint so there's no light-to-dark
// flash. No stored value = follow the OS/browser via the CSS media query.
(function(){try{var t=localStorage.getItem('dg_installer_theme');if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}}catch(e){}})();
</script>
</head>
<body>
<div class="wrap">
<h1>DeployGuard — Installer <small>v<?php echo DEPLOYGUARD_INSTALLER_VERSION; ?></small>
  <button id="theme-toggle" type="button" class="btn-sec" aria-label="Toggle dark mode" title="Toggle dark mode">&#9790; Dark mode</button>
</h1>
<p id="pkg-name" style="display:none;margin:0 0 12px"></p>

<!-- Step 0: database password (only in database-password mode) -->
<div id="step-0" class="step<?php echo $needs_db_password ? ' active' : ''; ?>">
  <h2>Confirm You Own This Site</h2>
  <p>This installer was set up to require this site's database password before it runs. Enter the <code>DB_PASSWORD</code> value from this site's <code>wp-config.php</code>.</p>
  <form id="db-gate-form" class="box" autocomplete="off">
    <label for="db-gate-password">Database password</label>
    <input type="password" id="db-gate-password" autocomplete="off">
    <p><button type="submit" class="btn" id="btn-db-gate">Continue</button></p>
  </form>
  <div id="db-gate-err" class="notice n-err" style="display:none"><p></p></div>
</div>

<!-- Step 1 -->
<div id="step-1" class="step<?php echo $needs_db_password ? '' : ' active'; ?>">
  <h2>Step 1: Select Package &amp; Configure</h2>
  <div id="s1-loading" class="notice n-info"><p>Scanning for backup packages…</p></div>
  <div id="s1-content" style="display:none">
    <div class="box">
      <h3>Backup Package</h3>
      <label>Select package</label>
      <select id="zip-select"></select>
    </div>
    <div id="s1-mode-notice" class="notice n-info" style="display:none"><p id="s1-mode-notice-msg"></p></div>
    <div id="s1-unsupported-notice" class="notice n-err" style="display:none"><p id="s1-unsupported-notice-msg"></p></div>
    <div class="box" id="db-box">
      <h3>Database</h3>
      <div id="cfg-note" class="notice n-info" style="display:none">
        <p>An existing <code>wp-config.php</code> was found and will not be overwritten, so these fields — including the table prefix — are loaded from it and locked: the import must write tables under the prefix WordPress is already configured to look for, or the restored site won't find its own data. To use a different prefix, edit <code>wp-config.php</code> directly before running this installer.</p>
      </div>
      <div id="db-form">
        <div class="row2">
          <div><label>DB Host</label><input type="text" id="db-host" value="localhost" /></div>
          <div><label>Database Name</label><input type="text" id="db-name" /></div>
        </div>
        <div class="row2">
          <div><label>DB User</label><input type="text" id="db-user" /></div>
          <div><label>DB Password</label><input type="password" id="db-pass" /></div>
        </div>
        <div style="max-width:200px"><label>Table Prefix</label><input type="text" id="db-prefix" value="wp_" /></div>
      </div>
    </div>
    <div class="box" id="dest-box">
      <h3>Destination</h3>
      <label>Site URL <span style="font-weight:normal;color:var(--muted)">(auto-detected — edit if wrong)</span></label>
      <input type="text" id="dest-url" />
    </div>
    <button id="btn-preflight">Run Preflight Checks &rarr;</button>
  </div>
  <div id="s1-err" class="notice n-err" style="display:none"><p id="s1-err-msg"></p></div>
</div>

<!-- Step 2 -->
<div id="step-2" class="step">
  <h2>Step 2: Preflight Check</h2>
  <table class="checks"><tbody id="checks-tbody"></tbody></table>
  <div id="url-map-box" class="box" style="display:none;margin-top:16px">
    <h3>URL Mapping</h3>
    <label>Source URL (from backup)</label>
    <input type="text" id="s2-source-url" readonly />
    <label>Destination URL <span style="font-weight:normal;color:var(--muted)">(edit if wrong — auto-matched to source protocol)</span></label>
    <input type="text" id="s2-dest-url" />
    <p style="margin:0;color:var(--muted);font-size:.85em">All URLs in the database will be rewritten from source to destination, including any mixed http/https references.</p>
  </div>
  <div id="plugins-box" class="box" style="display:none;margin-top:16px">
    <h3>Plugins</h3>
    <p style="margin:0 0 8px;color:var(--muted);font-size:.85em">This backup had these plugins active. Tick any you want disabled immediately after restore (e.g. a firewall or caching plugin that could interfere with a first look at the site).</p>
    <div id="plugins-list"></div>
  </div>
  <div id="destructive-box" class="box" style="display:none;margin-top:16px">
    <h3>Destructive Import</h3>
    <label style="font-weight:normal;display:flex;align-items:center;gap:8px;margin-bottom:6px">
      <input type="checkbox" id="destructive-import-cb" style="width:auto;margin:0" />
      Delete existing wp-content before restoring
    </label>
    <p style="margin:0;color:var(--muted);font-size:.85em">By default, this installer only adds and overwrites files from the backup — anything already in <code>wp-content</code> that isn't part of this backup (old plugins, themes, uploads) is left behind. Tick this to delete the destination's entire <code>wp-content</code> folder first, so the result matches the backup exactly. This cannot be undone — make sure you have a separate backup of the destination if you're unsure.</p>
    <p id="destructive-import-advisory" class="notice n-warn" style="display:none;margin:10px 0 0"><strong>wp-content already exists on this server</strong> — ticking this box will permanently delete it before the restore begins.</p>
  </div>
  <div id="admin-account-box" class="box" style="display:none;margin-top:16px">
    <h3>Admin Account</h3>
    <label style="font-weight:normal;display:flex;align-items:center;gap:8px;margin-bottom:6px">
      <input type="checkbox" id="admin-account-cb" style="width:auto;margin:0" />
      Create or reset an admin account after restoring
    </label>
    <p style="margin:0 0 10px;color:var(--muted);font-size:.85em">A Full Backup replaces your user accounts with whatever this backup contained — use this to guarantee a working login regardless of what that turns out to be. If the username below already exists after restoring, its password is reset and it's ensured to have the administrator role; nothing else about that account is touched.</p>
    <div id="admin-account-fields" style="display:none">
      <label for="admin-account-username">Username</label>
      <input type="text" id="admin-account-username" autocomplete="off" />
      <label for="admin-account-email">Email</label>
      <input type="email" id="admin-account-email" autocomplete="off" />
      <label for="admin-account-password">Password</label>
      <div style="display:flex;gap:8px;align-items:flex-start">
        <input type="password" id="admin-account-password" autocomplete="new-password" style="flex:1" />
        <button type="button" id="admin-account-password-reveal" class="btn-sec" aria-controls="admin-account-password" aria-pressed="false">Show</button>
      </div>
      <p style="margin:4px 0 0;color:var(--muted);font-size:.85em">At least 5 characters.</p>
    </div>
  </div>
  <div id="s2-err" class="notice n-err" style="display:none"><p id="s2-err-msg"></p></div>
  <button id="btn-back" class="btn-sec" style="margin-right:8px">&larr; Back</button>
  <button id="btn-begin" disabled>Begin Installation &rarr;</button>
</div>

<!-- Step 3 -->
<div id="step-3" class="step">
  <h2>Step 3: Extracting Files</h2>
  <div class="pbar-wrap">
    <progress id="prog-files" value="0" max="100"></progress>
    <div class="pbar-label"><span class="spinner" id="spin-files" hidden></span><span id="prog-files-lbl">Starting…</span></div>
    <div class="stall-note" id="stall-files" hidden></div>
  </div>
  <div class="log-controls"><label><input type="checkbox" id="log-detail-files"> Show detailed log</label></div>
  <div class="log" id="log-files"></div>
</div>

<!-- Step 4 -->
<div id="step-4" class="step">
  <h2>Step 4: Importing Database</h2>
  <div class="pbar-wrap">
    <progress id="prog-sql" value="0" max="100"></progress>
    <div class="pbar-label"><span class="spinner" id="spin-sql" hidden></span><span id="prog-sql-lbl">Starting…</span></div>
    <div class="stall-note" id="stall-sql" hidden></div>
  </div>
  <div class="log-controls"><label><input type="checkbox" id="log-detail-sql"> Show detailed log</label></div>
  <div class="log" id="log-sql"></div>
</div>

<!-- Step 5 -->
<div id="step-5" class="step">
  <h2>Installation Complete</h2>
  <div class="notice n-ok"><p><strong id="step5-message">Your site has been restored successfully.</strong></p></div>
  <div id="step5-warnings" class="notice n-warn" style="display:none"><ul id="step5-warnings-list" style="margin:0;padding-left:18px"></ul></div>
  <div id="nginx-notice" style="display:none;margin:16px 0;padding:14px 16px;background:var(--n-warn-bg);border-left:4px solid #d63638;border-radius:3px">
    <h3 style="margin:0 0 8px">nginx permalink configuration required</h3>
    <p style="margin:0 0 8px">This server runs <strong>nginx</strong>, which does not use <code>.htaccess</code>. Pretty permalinks will return 404 until you add the following block to your <strong>nginx server block config</strong> (e.g. <code>/etc/nginx/sites-available/your-site.conf</code>) and reload nginx:</p>
    <pre id="nginx-config-snippet" style="background:var(--log-bg);color:var(--fg);padding:10px 12px;border-radius:3px;overflow-x:auto;font-size:.9em;margin:0"></pre>
    <p style="margin:8px 0 0;font-size:.85em;color:var(--muted)">After saving the config, run <code>nginx -t &amp;&amp; nginx -s reload</code> (or use your NAS admin panel to restart nginx), then go to <strong>WP Admin → Settings → Permalinks → Save Changes</strong> to flush the routing table.</p>
  </div>
  <p>
    <a id="link-admin" href="#" class="btn" target="_blank">Open WP Admin &rarr;</a>
    <button id="btn-cleanup" class="btn-sec" style="margin-left:10px">Delete installer &amp; backup ZIP</button>
  </p>
  <p style="font-size:.85em;color:var(--muted)">Delete this installer's folder, its loader file and the backup ZIP from your server when you are finished.</p>
</div>

<div id="global-err" class="notice n-err" style="display:none"><p id="global-err-msg"></p></div>
</div>

<script>
// Baked in at export time into this installer's own config.php — see
// DEPLOYGUARD_INSTALLER_SECRET / State::verifyAccess(). Only handed to the
// page when the random folder URL is the protection; in database-password
// mode it's left empty and every request carries the typed password instead.
// Hex only (bin2hex output), so no escaping is needed for this single-quoted
// JS context.
var INSTALLER_SECRET = '<?php echo $needs_db_password ? '' : DEPLOYGUARD_INSTALLER_SECRET; ?>';
var INSTALLER_NEEDS_DB_PASSWORD = <?php echo $needs_db_password ? 'true' : 'false'; ?>;
</script>
<script src="assets/wizard.js"></script>
</body>
</html>
<?php
    }

    /**
     * Shown instead of the wizard when this installer sits in a folder whose
     * name has no random token (bootstrap.php's DEPLOYGUARD_INSTALLER_FOLDER_OK)
     * — normally because dg-installer/ was pulled out of the package ZIP by
     * hand. A guessable URL would let anyone run the restore, so the person
     * must rename the folder first, which needs the file access they used to
     * upload it. Carries no secret and runs nothing. The suggested name is
     * freshly random on every load; any 16+ letters/digits work.
     */
    public static function renderRenameNotice(): void
    {
        $suggested = 'dg-installer-' . bin2hex(random_bytes(12));
        $current   = htmlspecialchars(basename(DEPLOYGUARD_INSTALLER_SELF_DIR), ENT_QUOTES, 'UTF-8');
        http_response_code(403);
        ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>DeployGuard — Installer</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f0f0f1;color:#1d2327;margin:0;padding:24px 16px}
.wrap{max-width:640px;margin:0 auto;background:#fff;border-left:4px solid #d63638;border-radius:8px;padding:20px}
code{background:#f0f0f0;padding:2px 5px;border-radius:3px;word-break:break-all}
@media (prefers-color-scheme:dark){body{background:#16191d;color:#eceff1}.wrap{background:#2c3338}code{background:#32373c}}
</style>
</head>
<body>
<div class="wrap">
<h1>Rename this folder to continue</h1>
<p>For security, the installer won't run from a folder with an easy-to-guess name, because anyone who found it could start a restore on your site.</p>
<p>Using your file manager or FTP, rename the folder <code><?php echo $current; ?></code> to a name nobody could guess, for example:</p>
<p><code><?php echo $suggested; ?></code></p>
<p>The name must start with <code>dg-installer-</code> followed by at least 16 letters or numbers. Then open <code>bootstrap.php</code> inside the renamed folder.</p>
</div>
</body>
</html>
<?php
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.EnqueuedResources.NonEnqueuedScript
