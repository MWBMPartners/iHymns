<?php
declare(strict_types=1);

/**
 * iHymns - your account has been deleted (text) (#2300, plan phase W10). Same vars as the HTML twin.
 */
$displayName = isset($displayName) ? (string)$displayName : '';

$SUBJECT = 'Your iHymns account has been deleted';

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


Your iHymns account has been deleted.

Thank you for using iHymns. You are welcome to make a new account whenever you like.


-- iHymns
