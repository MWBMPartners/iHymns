<?php

declare(strict_types=1);

/**
 * iHymns — Admin Revisions Audit (#400)
 *
 * Global revision log across every song. Filters by user, date range,
 * song id, and action. Each row links into the editor with the song
 * pre-selected (the existing History modal there supplies the full
 * diff + restore flow).
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php'; /* #2290 shared <time> element, viewer-local via js/utils/datetime.js */

requireAuth();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('verify_songs', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('verify_songs');
}

$activePage = 'revisions';
$db = getDbMysqli();

$filterUser   = trim((string)($_GET['user']   ?? ''));
$filterSong   = trim((string)($_GET['song']   ?? ''));
$filterAction = trim((string)($_GET['action'] ?? ''));
$filterDays   = (int)($_GET['days']   ?? 30);
if (!in_array($filterDays, [7, 30, 90, 365], true)) { $filterDays = 30; }
$since = (new DateTime("-{$filterDays} days"))->format('Y-m-d H:i:s');

/* mysqli takes positional `?` placeholders, not named ones — and a
   placeholder repeated in the SQL needs the value bound twice (PDO
   allowed reusing :user across multiple positions; mysqli doesn't).
   Build $params + $types in lock-step with the order the ?s appear
   in the WHERE clause. The same array is then passed to both the
   COUNT(*) and the main SELECT — they share the WHERE clause. */
$where  = ['r.CreatedAt >= ?'];
$params = [$since];
$types  = 's';
if ($filterUser !== '') {
    $where[]  = '(u.Username LIKE ? OR u.Email LIKE ?)';
    $userLike = '%' . $filterUser . '%';
    $params[] = $userLike;
    $params[] = $userLike;
    $types   .= 'ss';
}
if ($filterSong !== '') {
    $where[]  = 'r.SongId LIKE ?';
    $params[] = '%' . $filterSong . '%';
    $types   .= 's';
}
if (in_array($filterAction, ['create', 'edit', 'restore', 'delete'], true)) {
    $where[]  = 'r.Action = ?';
    $params[] = $filterAction;
    $types   .= 's';
}
$whereSql = 'WHERE ' . implode(' AND ', $where);

$rows = [];
$total = 0;
try {
    $countStmt = $db->prepare(
        'SELECT COUNT(*)
           FROM tblSongRevisions r
           LEFT JOIN tblUsers u ON u.Id = r.UserId ' . $whereSql
    );
    $countStmt->bind_param($types, ...$params);
    $countStmt->execute();
    $row = $countStmt->get_result()->fetch_row();
    $total = (int)($row[0] ?? 0);
    $countStmt->close();

    $stmt = $db->prepare(
        /* @deleted-visible: AUDIT surface (#1694) — a soft-deleted song's
           revision history must keep displaying its title; hiding it would
           make the audit trail lie about what was edited.
           @disabled-visible: same reasoning, one predicate over (#1765) —
           a song in a disabled songbook still needs its revision history to
           display accurately in this admin audit trail. */
        'SELECT r.Id, r.SongId, r.Action, r.CreatedAt, r.UserId, u.Username,
                s.Title AS SongTitle, s.SongbookAbbr, s.Number
           FROM tblSongRevisions r
           LEFT JOIN tblUsers u ON u.Id = r.UserId
           LEFT JOIN tblSongs s ON s.SongId = r.SongId ' . $whereSql . '
           ORDER BY r.CreatedAt DESC, r.Id DESC
           LIMIT 200'
    );
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (\Throwable $e) {
    error_log('[manage revisions] ' . $e->getMessage());
    logActivityError('admin.revisions.list', 'song_revision', '', $e);
    $rows = [];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit History — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

<div class="container-admin py-4">

    <div class="d-flex flex-wrap align-items-end justify-content-between mb-3 gap-2">
        <h1 class="h4 mb-0">Edit history</h1>
        <span class="text-muted small">
            <?= number_format(count($rows)) ?> showing (of <?= number_format($total) ?> in this range)
        </span>
    </div>

    <form method="get" class="card-admin p-3 mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label for="f-user" class="form-label small mb-1">User (name/email contains)</label>
                <input id="f-user" name="user" type="text" class="form-control form-control-sm"
                       value="<?= htmlspecialchars($filterUser) ?>" placeholder="e.g. salem">
            </div>
            <div class="col-md-3">
                <label for="f-song" class="form-label small mb-1">Song ID contains</label>
                <input id="f-song" name="song" type="text" class="form-control form-control-sm"
                       value="<?= htmlspecialchars($filterSong) ?>" placeholder="e.g. CP-">
            </div>
            <div class="col-md-2">
                <label for="f-action" class="form-label small mb-1">Action</label>
                <select id="f-action" name="action" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach (['create', 'edit', 'restore', 'delete'] as $a): ?>
                        <option value="<?= $a ?>" <?= $filterAction === $a ? 'selected' : '' ?>><?= $a ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="f-days" class="form-label small mb-1">Last N days</label>
                <select id="f-days" name="days" class="form-select form-select-sm">
                    <?php foreach ([7, 30, 90, 365] as $d): ?>
                        <option value="<?= $d ?>" <?= $filterDays === $d ? 'selected' : '' ?>><?= $d ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-amber-solid w-100">Filter</button>
                <a href="/manage/revisions" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </div>
    </form>

    <div class="card-admin p-0">
        <?php if (!$rows): ?>
            <p class="text-muted p-4 mb-0">No revisions match these filters.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-dark table-hover mb-0 align-middle small cp-sortable admin-table-responsive">
                    <thead>
                        <tr>
                            <th scope="col" data-sort-key="when"     data-sort-type="text">When</th>
                            <th scope="col" data-sort-key="action"   data-sort-type="text">Action</th>
                            <th scope="col" data-sort-key="song"     data-sort-type="text">Song</th>
                            <th scope="col" data-sort-key="user"     data-sort-type="text">User</th>
                            <th scope="col" class="text-end" data-sort-key="revision" data-sort-type="number">Revision</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r):
                            $badgeClass = match ($r['Action']) {
                                'create'  => 'bg-success',
                                'restore' => 'bg-info',
                                'delete'  => 'bg-danger',
                                default   => 'bg-secondary',
                            };
                        ?>
                            <tr>
                                <td class="text-muted"><?= ihymnsTimeHtml($r['CreatedAt']) ?></td>
                                <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($r['Action']) ?></span></td>
                                <td>
                                    <code><?= htmlspecialchars($r['SongId']) ?></code>
                                    <?php if ($r['SongTitle']): ?>
                                        <span class="text-muted">— <?= htmlspecialchars($r['SongTitle']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($r['Username'] ?? '—') ?></td>
                                <td class="text-end">
                                    <a class="btn btn-sm btn-outline-info"
<?php /* #1623 — `song`, NOT `open`. The editor reads `?song=` (editor.js's
         #407 contract, also used by duplicate-songs.php and the public song
         page). This link said `open=`, which the editor has no handler for,
         so it was SILENTLY IGNORED: the editor loaded fine and simply never
         selected anything. `tab=history` is now honoured too, which is what
         the title attribute below has always promised. */ ?>
                                       href="/manage/editor/?song=<?= urlencode($r['SongId']) ?>&tab=history"
                                       title="Open this song in the editor — the History modal will show every revision in full">
                                        Open in editor
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <p class="small text-muted mt-3 mb-0">
        <i aria-hidden="true" class="bi bi-info-circle me-1"></i>
        This table shows the 200 most recent matching rows. Full diffs and
        the restore action live in the editor's History modal (click
        <strong>Open in editor</strong> on any row).
    </p>

</div>

<!-- Sortable table headers (#1786 sweep — tagged cp-sortable but never
     booted; every header click was a silent no-op until now). -->
<script type="module">
    import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
    bootSortableTables();
</script>

<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>

</body>
</html>
