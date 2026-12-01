/**
 * "Override for this update" in DeployGuard's automatic-backups note on the
 * "This plugin/theme is already installed" screen after a zip upload
 * (AutoBackupHooks::uploadReplaceNote()). Ticked: the note says this update
 * runs without a backup, and WordPress's own "Replace current with uploaded"
 * link gets the skip flag AutoBackupHooks::maybeBackupBeforeUploadReplace()
 * honours. Unticked again: back to normal. Nothing is saved.
 */
(function () {
    'use strict';

    function init() {
        var note = document.querySelector('.deployguard-upload-replace-note');
        if (!note) { return; }
        var cb     = note.querySelector('.deployguard-upload-replace-override');
        var status = note.querySelector('.deployguard-autobackup-status');
        var param  = (window.deployguardUploadReplace && window.deployguardUploadReplace.param) || 'deployguard_skip_backup';
        if (!cb || !status) { return; }

        cb.addEventListener('change', function () {
            status.textContent = (cb.checked ? note.getAttribute('data-off') : note.getAttribute('data-on')) + ' ';
            document.querySelectorAll('a.update-from-upload-overwrite').forEach(function (link) {
                var url = new URL(link.href, window.location.href);
                if (cb.checked) {
                    url.searchParams.set(param, '1');
                } else {
                    url.searchParams.delete(param);
                }
                link.href = url.toString();
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
