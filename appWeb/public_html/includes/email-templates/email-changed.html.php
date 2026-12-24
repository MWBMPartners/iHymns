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
 *   bool   $requested   true when the change is only requested so far
 */
$SUBJECT = 'Your iHymns email address was changed';

$displayName = isset($displayName) ? (string)$displayName : '';
$newEmail    = isset($newEmail)    ? (string)$newEmail    : '';

$greeting = $displayName !== ''
    ? 'Hi ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . ','
    : 'Hi,';

if (!empty($requested)) {
    $SUBJECT = 'A change to your iHymns email address was requested';
    $heading = 'A change of email address was requested';
    $line    = 'Someone signed in to your iHymns account asked to move it to ' . $newEmail . '. Nothing changes until that address confirms it.';
    $advice  = "Didn't expect this? Change your password, which cancels the request, or contact your iHymns administrator.";
} else {
    $heading = 'Your email address was changed';
    $line    = ($newEmail !== ''
        ? 'The email address on your iHymns account was changed to ' . $newEmail . '.'
        : 'The email address was removed from your iHymns account.') . ' This address is no longer used for it.';
    $advice  = "Didn't expect this? Please contact your iHymns administrator.";
}

ob_start();
?>
<h1><?= htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') ?></h1>
<p><?= $greeting ?></p>
<p><?= htmlspecialchars($line, ENT_QUOTES, 'UTF-8') ?></p>
<p class="muted"><?= htmlspecialchars($advice, ENT_QUOTES, 'UTF-8') ?></p>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = $heading . '.';
$reasonLine  = 'You received this email because this address was on an iHymns account.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
