<?php
/**
 * iHymns — the "Help them sign in" window, shared by the church members list and the users list
 *
 * #2300 phase W3 (helping a person with no email back in). ONE window, loaded once per page (rule #22).
 *
 * ELI5: the button next to a person's name opens this window. The administrator proves it is really them, and the
 * link comes back once, ready to copy. All the behaviour is in js/modules/reset-help-admin.js; this file is only the
 * markup, so nothing here can leak a link.
 */
declare(strict_types=1);
?>
<div class="modal fade" id="reset-help-admin-modal" tabindex="-1" aria-labelledby="reset-help-admin-title" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="reset-help-admin-title"><i class="bi bi-life-preserver me-2" aria-hidden="true"></i>Help them sign in &mdash; <span id="reset-help-admin-who"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="reset-help-admin-msg" class="alert py-2 small mb-2 d-none" role="status" aria-live="polite"></div>
                <div id="reset-help-admin-form">
                    <p class="small">This makes a link that lets them choose a new password. It works once, for one hour. First, please prove it is you.</p>
                    <div class="mb-3">
                        <label class="form-label" for="reset-help-admin-password">Your own password</label>
                        <input type="password" class="form-control" id="reset-help-admin-password" autocomplete="current-password">
                    </div>
                    <p class="small text-muted mb-2">No password on your account? Use a code sent to your own email instead.</p>
                    <div class="row g-2 mb-2">
                        <div class="col-sm-8">
                            <label class="form-label" for="reset-help-admin-email">Your email address</label>
                            <input type="email" class="form-control" id="reset-help-admin-email" autocomplete="email">
                        </div>
                        <div class="col-sm-4 d-flex align-items-end">
                            <button type="button" class="btn btn-outline-secondary w-100" id="reset-help-admin-send-code">Send code</button>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label" for="reset-help-admin-code">The code</label>
                        <input type="text" class="form-control" id="reset-help-admin-code" inputmode="numeric" autocomplete="one-time-code">
                    </div>
                </div>
                <div id="reset-help-admin-result" class="d-none">
                    <label class="form-label" for="reset-help-admin-link">The link (shown once)</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="reset-help-admin-link" readonly>
                        <button type="button" class="btn btn-outline-secondary" id="reset-help-admin-copy">Copy</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-amber" id="reset-help-admin-go">Make the link</button>
            </div>
        </div>
    </div>
</div>
<script type="module">
    import { bindAdminResetHelp } from '/js/modules/reset-help-admin.js?v=<?= filemtime(dirname(__DIR__, 2) . '/js/modules/reset-help-admin.js') ?>';
    bindAdminResetHelp();
</script>
