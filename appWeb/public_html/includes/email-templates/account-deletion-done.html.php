<?php
declare(strict_types=1);

/**
 * iHymns - your account has been deleted (HTML) (#2300, plan phase W10)
 *
 * Sent after the account was erased. It names no personal data beyond the greeting.
 * Vars: string $displayName
 */
$displayName = isset($displayName) ? (string)$displayName : '';

$SUBJECT = 'Your iHymns account has been deleted';

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$greeting = $displayName !== '' ? 'Hi ' . $e($displayName) . ',' : 'Hi,';

ob_start();
?>
<h1>Your account has been deleted</h1>
<p><?= $greeting ?></p>
<p>Your iHymns account has been deleted.</p>
<p>Thank you for using iHymns. You are welcome to make a new account whenever you like.</p>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = $SUBJECT;
$reasonLine  = 'You received this email because an iHymns account that used this address was deleted.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
