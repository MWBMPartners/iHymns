<?php
declare(strict_types=1);

/**
 * iHymns - the email address on your account was changed (text) (#2300)
 */
$SUBJECT = 'The email address on your iHymns account was changed';

$displayName    = isset($displayName)    ? (string)$displayName : '';
$newEmailMasked = isset($newEmailMasked) ? (string)$newEmailMasked : '';

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


The email address on your iHymns account was changed<?= $newEmailMasked !== '' ? ' to ' . $newEmailMasked : '' ?>. The new address has not been confirmed yet.

If this was you, there is nothing more to do here. If it was not, please sign in and change your password, then contact the site administrator.

-- iHymns
