<?php
declare(strict_types=1);

/**
 * iHymns - email address changed notice (text)
 */
$SUBJECT = 'Your iHymns email address was changed';

$displayName = isset($displayName) ? (string)$displayName : '';
$newEmail    = isset($newEmail)    ? (string)$newEmail    : '';

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
if (!empty($requested)) {
    $SUBJECT = 'A change to your iHymns email address was requested';
    $line    = 'Someone signed in to your iHymns account asked to move it to ' . $newEmail . '. Nothing changes until that address confirms it.';
    $advice  = "Didn't expect this? Change your password, which cancels the request, or contact your iHymns administrator.";
} else {
    $line    = ($newEmail !== ''
        ? 'The email address on your iHymns account was changed to ' . $newEmail . '.'
        : 'The email address was removed from your iHymns account.') . ' This address is no longer used for it.';
    $advice  = "Didn't expect this? Please contact your iHymns administrator.";
}
?>
<?= $greeting ?>


<?= $line ?>


<?= $advice ?>


-- iHymns
