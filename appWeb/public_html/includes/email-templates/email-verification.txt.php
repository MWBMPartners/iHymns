<?php
declare(strict_types=1);

/**
 * iHymns - email verification (text) (#898)
 */
$SUBJECT = 'Verify your iHymns email address';

$link         = isset($link)         ? (string)$link : '';
$expiresInMin = isset($expiresInMin) ? (int)$expiresInMin : 1440;
$displayName  = isset($displayName)  ? (string)$displayName : '';

$expiresHuman = $expiresInMin >= 60
    ? (intdiv($expiresInMin, 60) . ' hour' . (intdiv($expiresInMin, 60) === 1 ? '' : 's'))
    : ($expiresInMin . ' minute' . ($expiresInMin === 1 ? '' : 's'));

/* Three kinds of message share this template:
     - sign-up: none of the vars below;
     - a link that needs a signed-in click (needsSignIn): a requested new
       address (isChange) or verifying the current one again;
     - an administrator added the address to an account (accountName only). */
$account     = isset($accountName) ? (string)$accountName : '';
$needsSignIn = !empty($needsSignIn);
$moves       = !empty($isChange);
if ($moves) {
    $intro = 'A request was made to move the iHymns account "' . $account . '" to this email address. '
           . 'Opening the link and confirming moves that account here. Nothing changes until you do.';
} elseif ($needsSignIn) {
    $intro = 'A request was made to verify this email address for the iHymns account "' . $account . '".';
} elseif ($account !== '') {
    $intro = 'An administrator put this email address on the iHymns account "' . $account . '". '
           . 'Opening the link confirms it, and this address can then be used to sign in to that account.';
} else {
    $intro = 'Thanks for joining iHymns. Please confirm this is your email address.';
}
$caution = $needsSignIn
    ? 'You will need to be signed in to that account. Only confirm if the account is yours; otherwise ignore this email.'
    : ($account !== ''
        ? "If that account is not yours, ignore this email."
        : "If you didn't sign up, you can ignore this email - no account will be created without confirmation.");

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


<?= $intro ?> The link expires in <?= $expiresHuman ?>:

<?= $link ?>


<?= $caution ?>


-- iHymns
