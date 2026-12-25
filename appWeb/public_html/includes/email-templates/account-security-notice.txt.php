<?php
declare(strict_types=1);

/**
 * iHymns - a change was made to your account (text) (#2300, plan phase W4). Same vars as the HTML twin.
 */
require_once __DIR__ . '/../account_security_notice.php';

$event         = isset($event) ? (string)$event : 'password_change';
$displayName   = isset($displayName) ? (string)$displayName : '';
$whenUtc       = isset($whenUtc) ? (string)$whenUtc : '';
$detail        = isset($detail) ? (string)$detail : '';
$via           = isset($via) ? (string)$via : 'self';
$link          = isset($link) ? (string)$link : '';
$expiresInDays = isset($expiresInDays) ? (int)$expiresInDays : 7;
$expiresOn     = isset($expiresOn) ? (string)$expiresOn : '';

$parts   = accountSecurityNoticeWording($event, $via);
$SUBJECT = $parts['subject'];

$greeting = $displayName !== '' ? 'Hi ' . $displayName . ',' : 'Hi,';
?>
<?= $greeting ?>


<?= $parts['sentence'] ?><?= $detail !== '' ? ' ' . $detail : '' ?><?= $whenUtc !== '' ? ' (' . $whenUtc . ')' : '' ?>.

If this was you, there is nothing more to do.
<?php if ($link !== ''): ?>

If it was not you, open the link below and press "This wasn't me". We then sign you out everywhere and email you a link to choose a new password. The link works once, <?= $expiresOn !== '' ? 'until ' . $expiresOn . '. Signing in to your account before then also cancels the deletion' : 'for ' . (int)$expiresInDays . ' days' ?>:

<?= $link ?>
<?php else: ?>

If it was not you, please sign in and change your password, then contact the site administrator.
<?php endif; ?>


-- iHymns
