<?php
declare(strict_types=1);

/**
 * iHymns - an update on a song request (text) (#2300, plan phase W13). Same vars as the HTML twin.
 */
require_once __DIR__ . '/../song_request_admin.php';

$title   = isset($title) ? (string)$title : '';
$status  = isset($status) ? (string)$status : '';
$message = isset($message) ? (string)$message : '';
$link    = isset($link) ? (string)$link : '';

$SUBJECT = 'An update on your song request';
?>
Your song request: <?= $title ?>


<?= songRequestStatusSentence($status) ?>
<?php if ($message !== ''): ?>


Message from the curators:
<?= $message ?>
<?php endif; ?>
<?php if ($link !== ''): ?>


See your requests: <?= $link ?>
<?php endif; ?>


-- iHymns
