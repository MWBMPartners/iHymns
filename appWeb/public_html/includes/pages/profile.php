<?php

/**
 * iHymns — Public profile page (#2300, plan phase W12)
 *
 * ELI5: /profile/<handle> shows a person's display name, picture and the set lists they chose to show.
 * It exists only if the person switched it on. An unknown handle, a switched-off page and a page an
 * administrator hid all give the SAME "not found" answer, so nobody can tell which one it was.
 *
 * DETAILED: everything is read through includes/public_profile.php (the one core). The page is
 * server-rendered and carries no script (rule #30); js/modules/public-profile.js only hooks up the page
 * title, imported from router.js's afterPageLoad(). It is deliberately NOT in api.php's `$_cacheablePages`
 * (rule #6): the answer depends on a person's choices, so it is never shared between visitors, and it
 * asks search engines not to list it (`X-Robots-Tag` from api.php, and the shell's meta tag from index.php).
 * The rule about the sharer's name still applies on each set list's own share page.
 *
 * Loaded via AJAX: `/api?page=profile&slug=<handle>` (the router passes the address segment as `slug`).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public_profile.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public_profile_report.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'error_page.php';

$profileHandle = isset($profileSlug) ? (string)$profileSlug : '';
$profile = null;
try {
    $profile = publicProfilePageData(getDbMysqli(), $profileHandle);
} catch (\Throwable $e) {
    error_log('[profile page] ' . $e->getMessage());
}

if ($profile === null) {
    http_response_code(404);
    echo '<div class="page-profile-not-found">' . renderErrorFragment(404, [
        'title'   => 'Profile not found',
        'message' => 'There is no public profile at this address.',
        'fa'      => 'fa-user-slash',
        'actions' => [['label' => 'Go Home', 'href' => '/', 'navigate' => 'home', 'primary' => true, 'fa' => 'fa-house']],
    ]) . '</div>';
    return;
}

$avatar = $profile['avatar'];
$reportReasons = publicProfileReportReasons();
?>
<section class="page-profile" aria-labelledby="profile-title" data-public-profile-page data-profile-name="<?= htmlspecialchars($profile['displayName'], ENT_QUOTES) ?>" data-profile-handle="<?= htmlspecialchars($profile['handle'], ENT_QUOTES) ?>">

    <header class="d-flex align-items-center gap-3 mb-4">
        <?php if ($avatar['url'] !== null): ?>
        <img src="<?= htmlspecialchars((string)$avatar['url'], ENT_QUOTES) ?>" alt="" width="96" height="96" class="rounded-circle" loading="lazy" referrerpolicy="no-referrer">
        <?php else: ?>
        <span class="avatar-initials rounded-circle d-inline-flex align-items-center justify-content-center text-white fw-semibold"
              style="width:96px;height:96px;background:<?= htmlspecialchars($avatar['colour'], ENT_QUOTES) ?>;font-size:38px;line-height:1;"
              aria-hidden="true"><?= htmlspecialchars($avatar['initials'], ENT_QUOTES) ?></span>
        <?php endif; ?>
        <div>
            <h1 class="h3 mb-0" id="profile-title"><?= htmlspecialchars($profile['displayName'] !== '' ? $profile['displayName'] : $profile['handle'], ENT_QUOTES) ?></h1>
            <p class="text-muted small mb-0">@<?= htmlspecialchars($profile['handle'], ENT_QUOTES) ?></p>
        </div>
    </header>

    <h2 class="h5 mb-3">Shared set lists</h2>
    <?php if ($profile['setlists'] === []): ?>
    <p class="text-muted">No set lists are shown on this profile.</p>
    <?php endif; ?>

    <?php foreach ($profile['setlists'] as $sl): ?>
    <div class="card card-settings mb-3">
        <div class="card-body">
            <h3 class="h6 mb-1">
                <a href="<?= htmlspecialchars($sl['url'], ENT_QUOTES) ?>" data-navigate="setlist-shared"><?= htmlspecialchars($sl['name'] !== '' ? $sl['name'] : 'Untitled set list', ENT_QUOTES) ?></a>
            </h3>
            <p class="text-muted small mb-2"><?= (int)$sl['songCount'] ?> <?= (int)$sl['songCount'] === 1 ? 'song' : 'songs' ?></p>
            <?php if ($sl['songs'] !== []): ?>
            <ol class="small mb-0">
                <?php foreach ($sl['songs'] as $song): ?>
                <?php if ($song['unavailable']): ?>
                <li class="text-muted fst-italic">Song not available</li>
                <?php else: ?>
                <li><a href="<?= htmlspecialchars($song['url'], ENT_QUOTES) ?>" data-navigate="song"><?= htmlspecialchars($song['title'], ENT_QUOTES) ?></a>
                    <?php if ($song['label'] !== ''): ?><span class="text-muted">(<?= htmlspecialchars($song['label'], ENT_QUOTES) ?>)</span><?php endif; ?></li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ol>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>

    <!-- "Report this page" (#2300 W12 follow-up): a PRIVATE report to the administrators, never a public place. The same
         form is drawn for every visitor, so nothing on the page shows whether a report exists. public-profile.js sends it. -->
    <details class="mt-4 small" data-profile-report>
        <summary class="text-muted">Report this page</summary>
        <form class="mt-3" data-profile-report-form novalidate style="max-width:32rem;">
            <p class="text-muted mb-3">Your report goes privately to the site administrators. It is not shown on this page and the person who owns the page is not told about it.</p>
            <div class="mb-3">
                <label class="form-label" for="profile-report-reason">What is wrong with this page?</label>
                <select class="form-select form-select-sm" id="profile-report-reason" required>
                    <option value="">Choose a reason&hellip;</option>
                    <?php foreach ($reportReasons as $rKey => $rLabel): ?>
                    <option value="<?= htmlspecialchars($rKey, ENT_QUOTES) ?>"><?= htmlspecialchars($rLabel, ENT_QUOTES) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label" for="profile-report-note">Anything we should know? <span class="text-muted">(optional, up to <?= (int)PUBLIC_PROFILE_REPORT_NOTE_MAX ?> characters)</span></label>
                <textarea class="form-control form-control-sm" id="profile-report-note" rows="3" maxlength="<?= (int)PUBLIC_PROFILE_REPORT_NOTE_MAX ?>"></textarea>
            </div>
            <div class="mb-3">
                <label class="form-label" for="profile-report-email">Your email address <span class="text-muted">(optional, only if you would like a reply)</span></label>
                <input type="email" class="form-control form-control-sm" id="profile-report-email" maxlength="<?= (int)PUBLIC_PROFILE_REPORT_EMAIL_MAX ?>" autocomplete="email">
            </div>
            <button type="submit" class="btn btn-sm btn-outline-secondary" id="profile-report-send">Send report</button>
            <div id="profile-report-msg" class="alert py-2 small mt-3 d-none" role="status"></div>
        </form>
    </details>

</section>
