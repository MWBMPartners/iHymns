<?php
declare(strict_types=1);

/**
 * iHymns - your account will be deleted soon (text) (#2300, plan phase W10). Same vars as the HTML twin.
 */
$displayName = isset($displayName) ? (string)$displayName : '';
$dueDate     = isset($dueDate) ? (string)$dueDate : '';

$SUBJECT = $dueDate !== '' ? 'Your iHymns account will be deleted on ' . $dueDate : 'Your iHymns account will be deleted soon';

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


Your iHymns account will be deleted on <?= $dueDate !== '' ? $dueDate . ' (UTC)' : 'the date you were shown' ?>, or shortly after.

Sign in before then to keep it. Signing in cancels the deletion.

If you want your account to be deleted, there is nothing more to do.


-- iHymns
