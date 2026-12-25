<?php
declare(strict_types=1);

/**
 * iHymns - your account will be deleted soon (HTML) (#2300, plan phase W10)
 *
 * The 3-day reminder. It carries NO sign-in link on purpose: the person signs in the usual way.
 * Vars: string $displayName, string $dueDate (for example "23 January 2027", may be '')
 */
$displayName = isset($displayName) ? (string)$displayName : '';
$dueDate     = isset($dueDate) ? (string)$dueDate : '';

$SUBJECT = $dueDate !== '' ? 'Your iHymns account will be deleted on ' . $dueDate : 'Your iHymns account will be deleted soon';

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$greeting = $displayName !== '' ? 'Hi ' . $e($displayName) . ',' : 'Hi,';

ob_start();
?>
<h1>Your account will be deleted soon</h1>
<p><?= $greeting ?></p>
<p>Your iHymns account will be deleted on <?= $dueDate !== '' ? '<strong>' . $e($dueDate) . '</strong> (UTC)' : 'the date you were shown' ?>, or shortly after.</p>
<p>Sign in before then to keep it. Signing in cancels the deletion.</p>
<p>If you want your account to be deleted, there is nothing more to do.</p>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = $SUBJECT;
$reasonLine  = 'You received this email because a deletion was asked for on an iHymns account that uses this address.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
