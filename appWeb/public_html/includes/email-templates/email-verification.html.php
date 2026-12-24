<?php
declare(strict_types=1);

/**
 * iHymns - email verification (HTML) (#898)
 *
 * Sent after password-based registration when an email address is
 * supplied. Confirming the link flips tblUsers.EmailVerified 0 -> 1.
 *
 * Required vars:
 *   string $link         full https URL with ?token=...
 *   int    $expiresInMin minutes until expiry (typically 24*60 = 1440)
 * Optional:
 *   string $displayName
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

$greeting = $displayName !== ''
    ? 'Hi ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . ','
    : 'Hi,';

ob_start();
?>
<h1>Verify your email address</h1>
<p><?= $greeting ?></p>
<p><?= htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') ?> The link expires in <?= htmlspecialchars($expiresHuman, ENT_QUOTES, 'UTF-8') ?>.</p>
<p style="margin:20px 0;">
  <a class="btn" href="<?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?>">Verify email address</a>
</p>
<p class="muted">If the button doesn't work, copy and paste this URL into your browser:<br>
<a href="<?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?></a></p>
<p class="muted"><?= htmlspecialchars($caution, ENT_QUOTES, 'UTF-8') ?></p>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = $moves
    ? 'Confirm to move an iHymns account to this address.'
    : 'Confirm your email address for iHymns.';
$reasonLine  = $needsSignIn || $account !== ''
    ? 'You received this email because this address was entered for an iHymns account.'
    : 'You received this email because someone signed up for an iHymns account using this address.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
