<?php
declare(strict_types=1);

/**
 * iHymns - your account will not be deleted (text) (#2300, plan phase W10). Same vars as the HTML twin.
 */
$displayName = isset($displayName) ? (string)$displayName : '';
$via         = isset($via) && $via === 'admin' ? 'admin' : 'signin';

$SUBJECT = 'Your iHymns account will not be deleted';

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


<?php if ($via === 'admin'): ?>
A site administrator cancelled the deletion that was waiting on your iHymns account. Your account stays as it was.

If you still want the account deleted, you can ask again in Settings.
<?php else: ?>
Somebody signed in to your iHymns account, so the deletion that was waiting has been cancelled. Your account stays as it was.

If this was you, there is nothing more to do. If you want the account deleted, you can ask again in Settings.

If it was not you, please choose a new password using "Forgot password?" on the sign-in page, then contact the iHymns team.
<?php endif; ?>


-- iHymns
