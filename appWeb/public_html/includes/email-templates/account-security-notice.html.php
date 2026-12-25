<?php
declare(strict_types=1);

/**
 * iHymns - a change was made to your account (HTML) (#2300, plan phase W4)
 *
 * One template for every security notice. The wording is neutral: it says what changed and when,
 * and what the button does. It never says how anything could have gone wrong.
 *
 * Vars: string $event (password_change | email_change | username_change | deletion_request)
 *       string $displayName, $whenUtc (already formatted, ends "UTC"), $detail (plain text, may be ''),
 *       string $via ('self' | 'reset' | 'admin'), string $link ('' = no button), int $expiresInDays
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

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$greeting = $displayName !== '' ? 'Hi ' . $e($displayName) . ',' : 'Hi,';

ob_start();
?>
<h1><?= $e($parts['heading']) ?></h1>
<p><?= $greeting ?></p>
<p><?= $e($parts['sentence']) ?><?= $detail !== '' ? ' ' . $e($detail) : '' ?><?= $whenUtc !== '' ? ' (' . $e($whenUtc) . ')' : '' ?>.</p>
<p>If this was you, there is nothing more to do.</p>
<?php if ($link !== ''): ?>
<p>If it was not you, press the button. It opens a page where you confirm; we then sign you out everywhere and email you a link to choose a new password. The button works once, <?= $expiresOn !== '' ? 'until ' . $e($expiresOn) . '. Signing in to your account before then also cancels the deletion' : 'for ' . (int)$expiresInDays . ' days' ?>.</p>
<p style="margin:20px 0;">
  <a class="btn" href="<?= $e($link) ?>">This wasn't me</a>
</p>
<p class="muted">If the button doesn't work, copy and paste this address into your browser:<br>
<a href="<?= $e($link) ?>"><?= $e($link) ?></a></p>
<?php else: ?>
<p>If it was not you, please sign in and change your password, then contact the site administrator.</p>
<?php endif; ?>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = $parts['sentence'];
$reasonLine  = 'You received this email because a change was made to an iHymns account that uses this address.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
