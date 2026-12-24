<?php
declare(strict_types=1);

/**
 * iHymns - email address changed notice (HTML)
 *
 * Sent to the PREVIOUS address after the address on an account is changed or
 * removed.
 *
 * Optional vars:
 *   string $displayName
 *   string $newEmail    the new address, partly hidden; '' when removed
 */
$SUBJECT = 'Your iHymns email address was changed';

$displayName = isset($displayName) ? (string)$displayName : '';
$newEmail    = isset($newEmail)    ? (string)$newEmail    : '';

$greeting = $displayName !== ''
    ? 'Hi ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . ','
    : 'Hi,';

ob_start();
?>
<h1>Your email address was changed</h1>
<p><?= $greeting ?></p>
<p><?= $newEmail !== ''
    ? 'The email address on your iHymns account was changed to <strong>' . htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8') . '</strong>.'
    : 'The email address was removed from your iHymns account.' ?> This address is no longer used for it.</p>
<p class="muted"><strong>Didn't expect this?</strong> Please contact your iHymns administrator.</p>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = 'The email address on your iHymns account was changed.';
$reasonLine  = 'You received this email because this address was on an iHymns account.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
