<?php
declare(strict_types=1);

/**
 * iHymns - email address changed notice (text)
 */
$SUBJECT = 'Your iHymns email address was changed';

$displayName = isset($displayName) ? (string)$displayName : '';
$newEmail    = isset($newEmail)    ? (string)$newEmail    : '';

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


<?= $newEmail !== ''
    ? 'The email address on your iHymns account was changed to ' . $newEmail . '.'
    : 'The email address was removed from your iHymns account.' ?> This address is no longer used for it.

Didn't expect this? Please contact your iHymns administrator.

-- iHymns
