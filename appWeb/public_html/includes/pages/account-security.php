<?php

/**
 * iHymns — "Secure your account" page (#2300, plan phase W4)
 *
 * ELI5: the page a security email's "This wasn't me" link opens. It shows one button. Opening
 * the page changes nothing (mail scanners open links by themselves); only pressing the button does.
 *
 * DETAILED: static server-rendered shell. js/modules/account-security.js (wired from the router's
 * afterPageLoad(), rule #30 — never an inline script) reads the link's `token` from the address,
 * POSTs `?action=account_security_report` and shows the answer by status + reason word (rule #35).
 * The token never goes to the server on the page load. No per-person data, but it is a one-off action
 * page, so it is NOT in api.php's `$_cacheablePages`.
 *
 * Loaded via AJAX: `/api?page=account-security`
 */

declare(strict_types=1);

?>
<section class="page-account-security" aria-labelledby="account-security-title">

    <h1 class="h4 mb-3" id="account-security-title">
        <i class="fa-solid fa-shield-halved me-2" aria-hidden="true"></i>
        Secure your account
    </h1>

    <div class="card">
        <div class="card-body">
            <div data-account-security-ready>
                <p>You are here because an email told you about a change to your iHymns account.</p>
                <p>If the change was not you, press the button. We will sign you out everywhere and email you a link to choose a new password. If it was you, you can close this page.</p>
                <button type="button" class="btn btn-danger" data-account-security-button>This wasn't me</button>
            </div>
            <p class="mb-0 d-none" data-account-security-unusable>This link is not complete. Please open it again from your email.</p>
            <div role="status" aria-live="polite" class="mt-3" data-account-security-result></div>
        </div>
    </div>

</section>
