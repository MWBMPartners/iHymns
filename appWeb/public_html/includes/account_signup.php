<?php

declare(strict_types=1);

/**
 * iHymns - the rule for joining by yourself (#2300, plan phase W2, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * When somebody makes their own account on the website, they must give an email address, so
 * that a forgotten password can be sorted out by an emailed link. Two kinds of account are
 * exempt, because there is nobody to email or somebody else is vouching for them:
 *   - the very first account on a brand-new site (the person setting it up);
 *   - an account made by a signed-in administrator on someone's behalf.
 * Accounts that already exist are never touched by this rule.
 *
 * Detailed
 * --------
 * `accountSignupEmailDecision()` is PURE (no database, no request) so a test can call it. It
 * answers with a status number plus a short machine word (`reason`), because the website and
 * the apps must branch on those and never on the sentence (rule #35). The word is exported as a
 * constant; `js/modules/auth-window.js` holds the same word and a guard keeps the two equal.
 */

/** The machine word the server sends and the sign-in window reads (kept equal by a guard test). */
const ACCOUNT_SIGNUP_REASON_EMAIL_REQUIRED = 'email_required';

/**
 * May this sign-up go ahead, as far as the email address is concerned?
 *
 * @param int    $existingAccounts How many accounts exist right now (0 = brand-new site).
 * @param bool   $madeByAdmin      True when a signed-in administrator is creating the account.
 * @param string $email            The address given (already trimmed and lower-cased), or ''.
 * @return array{ok:bool,status:int,reason:?string}
 */
function accountSignupEmailDecision(int $existingAccounts, bool $madeByAdmin, string $email): array
{
    if ($email !== '') {
        return ['ok' => true, 'status' => 200, 'reason' => null];
    }
    if ($existingAccounts <= 0 || $madeByAdmin) {
        return ['ok' => true, 'status' => 200, 'reason' => null];
    }
    return ['ok' => false, 'status' => 400, 'reason' => ACCOUNT_SIGNUP_REASON_EMAIL_REQUIRED];
}
