<?php
declare(strict_types=1);

/**
 * iHymns - an update on a song request (HTML) (#2300, plan phase W13)
 *
 * Sent only when the person ticked "Tell me when this changes" and left an email, and only
 * when the status or the message really changed. It is handed ONLY these fields, so the
 * curators' private staff notes cannot appear here.
 *
 * Vars: string $title, $status (pending|reviewed|added|declined), $message (may be ''), $link
 */
require_once __DIR__ . '/../song_request_admin.php';

$title   = isset($title) ? (string)$title : '';
$status  = isset($status) ? (string)$status : '';
$message = isset($message) ? (string)$message : '';
$link    = isset($link) ? (string)$link : '';

$SUBJECT = 'An update on your song request';

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

ob_start();
?>
<h1>An update on your song request</h1>
<p>Your request: <strong><?= $e($title) ?></strong></p>
<p><?= $e(songRequestStatusSentence($status)) ?></p>
<?php if ($message !== ''): ?>
<p>Message from the curators:</p>
<blockquote style="margin:0 0 16px;padding:8px 14px;border-left:3px solid #cbd5e1;"><?= nl2br($e($message)) ?></blockquote>
<?php endif; ?>
<?php if ($link !== ''): ?>
<p style="margin:20px 0;">
  <a class="btn" href="<?= $e($link) ?>">See your requests</a>
</p>
<?php endif; ?>
<?php
$bodyHtml    = (string)ob_get_clean();
$previewText = songRequestStatusSentence($status);
$reasonLine  = 'You received this email because you asked to be told when your song request changes.';
include __DIR__ . DIRECTORY_SEPARATOR . '_layout.php';
