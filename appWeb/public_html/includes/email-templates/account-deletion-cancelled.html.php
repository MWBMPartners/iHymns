<?php
declare(strict_types=1);

/**
 * iHymns - your account will not be deleted (HTML) (#2300, plan phase W10)
 *
 * Sent after somebody signs in while a deletion was waiting. The wording is neutral.
 * Vars: string $displayName
 */
$displayName = isset($displayName) ? (string)$displayName : '';
$via         = isset($via) && $via === 'admin' ? 'admin' : 'signin';

$SUBJECT = 'Your iHymns account will not be deleted';

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$greeting = $displayName !== '' ? 'Hi ' . $e($displayName) . ',' : 'Hi,';

ob_start();
?>
<h1>Your account will not be deleted</h1>
<p><?= $greeting ?></p>
<?php if ($via === 'admin'): ?>
<p>A site administrator cancelled the deletion that was waiting on your iHymns account. Your account stays as it was.</p>
<p>If you still want the account deleted, you can ask again in Settings.</p>
<?php else: ?>
<p>Somebody signed in to your iHymns account, so the deletion that was waiting has been cancelled. Your account stays as it was.</p>
<p>If this was you, there is nothing more to do. If you want the account deleted, you can ask again in Settings.</p>
<p>If it was not you, please choose a new password using "Forgot password?" on the sign-in page, then contact the iHymns team.</p>
<?php endif; ?>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = $SUBJECT;
$reasonLine  = 'You received this email because a deletion was waiting on an iHymns account that uses this address.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
