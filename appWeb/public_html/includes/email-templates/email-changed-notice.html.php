<?php
declare(strict_types=1);

/**
 * iHymns - the email address on your account was changed (HTML) (#2300)
 *
 * Sent to the OLD address after the address on an account changes.
 * Optional vars: string $displayName, string $newEmailMasked
 */
$SUBJECT = 'The email address on your iHymns account was changed';

$displayName    = isset($displayName)    ? (string)$displayName : '';
$newEmailMasked = isset($newEmailMasked) ? (string)$newEmailMasked : '';

$greeting = $displayName !== ''
    ? 'Hi ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . ','
    : 'Hi,';

ob_start();
?>
<h1>Your email address was changed</h1>
<p><?= $greeting ?></p>
<p>The email address on your iHymns account was changed<?= $newEmailMasked !== '' ? ' to ' . htmlspecialchars($newEmailMasked, ENT_QUOTES, 'UTF-8') : '' ?>. The new address has not been confirmed yet.</p>
<p class="muted">If this was you, there is nothing more to do. If it was not, please sign in and change your password, then contact the site administrator.</p>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = 'The email address on your iHymns account was changed.';
$reasonLine  = 'You received this email because this address was on an iHymns account.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
