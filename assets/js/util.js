/*
 * DeployGuard — shared admin-screen JS utilities.
 *
 * Extracted from export-wizard.js/import-wizard.js, which had independently
 * maintained, near-identical copies of every function here (ajax()'s own
 * history is the clearest example: export-wizard.js had a client-side
 * AbortController timeout that import-wizard.js's copy never got, so a
 * request that never received ANY response could hang import-wizard.js's UI
 * forever with no error ever shown — a real bug, not just duplication).
 * Enqueued as 'deployguard-util', a dependency of every wizard script — see
 * AdminMenu::enqueueAssets().
 *
 * Depends on window.DeployGuardStrings.common (see strings.js) for every
 * user-facing message ajax()/classifyHttpError() can produce — these are
 * the messages genuinely shared across every screen that calls into this
 * module, as opposed to a screen's own mode-specific copy (e.g.
 * buildErrorSuggestions()'s per-mode suggestion lists stay in each wizard).
 */
window.DeployGuardUtil = (function () {
    'use strict';

    var C = window.DeployGuardStrings.common;

    function escHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function formatBytes(bytes) {
        if (bytes >= 1073741824) { return (bytes / 1073741824).toFixed(1) + ' GB'; }
        if (bytes >= 1048576)    { return (bytes / 1048576).toFixed(1) + ' MB'; }
        if (bytes >= 1024)       { return (bytes / 1024).toFixed(1) + ' KB'; }
        return bytes + ' B';
    }

    // Classifies a non-2xx HTTP response for display — a scan/build/tick step on a
    // large site can genuinely exceed a host's reverse-proxy execution time limit,
    // which returns the PROXY's own HTML error page (502/503/504), never reaching
    // this plugin's PHP at all. Previously (before this was shared) this fell
    // through to a raw JSON-parse-exception message on some screens.
    function classifyHttpError(status, statusText) {
        if (status === 502 || status === 503 || status === 504) {
            return C.errorGatewayTimeout(status);
        }
        if (status === 401 || status === 403) {
            return C.errorAuthExpired;
        }
        if (status >= 500) {
            return C.errorServerError(status);
        }
        return C.errorHttpGeneric(status, statusText);
    }

    // Cloudflare uses its own 520-527 range for origin/timeout-family errors in
    // front of a proxied site (common on shared hosts) — grouped with the standard
    // 502/503/504 gateway-timeout family for SUGGESTION purposes even though
    // classifyHttpError()'s message text differs per status. Deliberately a
    // status-code check, not a message-text regex — a translated error string
    // would never match a hardcoded English regex, silently losing the
    // suggestions list for every non-English install.
    function isTimeoutLikeStatus(status) {
        return status === 502 || status === 503 || status === 504 || (status >= 520 && status <= 527);
    }

    // Fallback only, for a caller that can't supply ajax()'s own isTimeoutLike
    // flag (e.g. an error message assembled from something other than ajax()'s
    // onError). A translated message won't match this English-only regex, so the
    // flag is always preferred when available.
    function looksLikeServerOrTimeoutError(message) {
        if (!message) { return false; }
        return /\b(50[0-9]|gateway|time[-\s]?out|timed out)\b/i.test(message);
    }

    // Swapping panels/steps replaces the visible content further up the page than
    // wherever the user had scrolled to — without resetting scroll, newly-shown
    // content can render entirely below the fold, making the page look blank
    // until the user manually scrolls up.
    function scrollToPanelTop() {
        window.scrollTo({ top: 0, behavior: 'instant' });
    }

    // Shared error-banner markup/IDs across every wizard screen (deployguard-
    // error-message / -error-suggestions / -error-banner — confirmed identical
    // in both templates/export/wizard.php and templates/import/wizard.php).
    //
    // Previously this called scrollToPanelTop(), which scrolls the WINDOW to
    // the top of the page — but the banner itself sits at the very bottom of
    // the wizard markup, after every step. Scrolling to the top while the
    // message appears at the bottom could leave it completely off-screen
    // right when it needs attention. banner.focus() below both brings it
    // into view (the browser auto-scrolls a newly-focused element into the
    // viewport) and moves screen-reader focus directly onto the alert, which
    // is more reliable than depending on role="alert" being announced purely
    // from a display:none -> visible change.
    function showError(msg, suggestions) {
        var msgEl = document.getElementById('deployguard-error-message');
        if (msgEl) { msgEl.textContent = msg; }
        var list = document.getElementById('deployguard-error-suggestions');
        if (list) {
            list.innerHTML = '';
            if (suggestions && suggestions.length) {
                suggestions.forEach(function (s) {
                    var li = document.createElement('li');
                    li.textContent = s;
                    list.appendChild(li);
                });
                list.style.display = '';
            } else {
                list.style.display = 'none';
            }
        }
        var banner = document.getElementById('deployguard-error-banner');
        if (banner) {
            banner.style.display = '';
            banner.focus();
        }
    }

    /**
     * @param {string}   action
     * @param {object}   data
     * @param {function} onSuccess  (data)
     * @param {function} onError    (message, isTimeoutLike)
     * @param {object}   [opts]
     * @param {number}   [opts.timeoutMs=90000]  Client-side AbortController timeout.
     *   Without this, a request that never gets ANY response — a proxy silently
     *   holding the connection open past its own limit, a dropped connection the
     *   browser never detects as a network error — produces no resolve, no reject,
     *   no showError() call, ever. fetch() has no built-in timeout.
     * @param {number}   [opts.retries=0]  Blind retries on a non-JSON response
     *   (e.g. WordPress core's own brief .maintenance-file gate transiently
     *   intercepting this one request — every tick/init/swap request briefly
     *   writes that file for its own duration, blocking any concurrent
     *   admin-ajax.php call before any plugin code runs). Opt-in only: safe to
     *   retry blindly just for cheap, idempotent, side-effect-free calls — a
     *   real, slow, non-idempotent server-side operation (a tick, swap, init)
     *   must NOT be silently re-fired after a timeout/non-JSON response.
     */
    function ajax(action, data, onSuccess, onError, opts) {
        opts = opts || {};
        var timeoutMs   = typeof opts.timeoutMs === 'number' ? opts.timeoutMs : 90000;
        var retriesLeft = typeof opts.retries === 'number' ? opts.retries : 0;

        var body = new FormData();
        body.append('action', action);
        body.append('nonce', deployguard.nonce);
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                var val = data[k];
                // FormData.append() would otherwise coerce an array to a single
                // comma-joined string (Array#toString), which PHP's $_POST would
                // then see as one scalar, not a real array.
                if (Array.isArray(val)) {
                    val.forEach(function (v) { body.append(k + '[]', v); });
                } else {
                    body.append(k, val);
                }
            }
        }

        var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var timedOut   = false;
        var timer      = controller ? setTimeout(function () { timedOut = true; controller.abort(); }, timeoutMs) : null;

        fetch(deployguard.ajax_url, { method: 'POST', body: body, signal: controller ? controller.signal : undefined })
            .then(function (r) {
                if (timer) { clearTimeout(timer); }
                var status = r.status, statusText = r.statusText, ok = r.ok;
                // Read the body as text first regardless of status — a non-2xx
                // response might still be this plugin's own JSON error payload
                // (e.g. a WP fatal wrapped by wp_send_json_error with a non-200
                // status), or it might be a reverse proxy's plain HTML error page
                // with no JSON at all. Only the latter should fall back to a
                // generic HTTP-status message (or retry, if configured).
                return r.text().then(function (text) {
                    var parsed = null;
                    try { parsed = JSON.parse(text); } catch (e) { /* not JSON */ }
                    return { status: status, statusText: statusText, ok: ok, parsed: parsed };
                });
            })
            .then(function (result) {
                if (result.parsed && typeof result.parsed.success !== 'undefined') {
                    if (result.parsed.success) { onSuccess(result.parsed.data); return; }
                    onError((result.parsed.data && result.parsed.data.message) || C.errorUnknown, false);
                    return;
                }
                if (retriesLeft > 0) {
                    setTimeout(function () {
                        ajax(action, data, onSuccess, onError, { timeoutMs: timeoutMs, retries: retriesLeft - 1 });
                    }, 400);
                    return;
                }
                if (!result.ok) {
                    onError(classifyHttpError(result.status, result.statusText), isTimeoutLikeStatus(result.status));
                    return;
                }
                // 2xx status but not the expected {success, data} shape — still
                // worth surfacing rather than letting onSuccess() run against
                // garbage data.
                onError(C.errorInvalidResponse, false);
            })
            .catch(function (e) {
                if (timer) { clearTimeout(timer); }
                // AbortController.abort() rejects with a DOMException named 'AbortError'.
                if (timedOut || (e && e.name === 'AbortError')) {
                    onError(C.errorTimedOut, true);
                    return;
                }
                onError((e && e.message) || C.errorNetwork, false);
            });
    }

    return {
        escHtml: escHtml,
        formatBytes: formatBytes,
        classifyHttpError: classifyHttpError,
        isTimeoutLikeStatus: isTimeoutLikeStatus,
        looksLikeServerOrTimeoutError: looksLikeServerOrTimeoutError,
        scrollToPanelTop: scrollToPanelTop,
        showError: showError,
        ajax: ajax
    };
})();
