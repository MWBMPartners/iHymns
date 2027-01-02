<?php

declare(strict_types=1);

/**
 * iHymns — "Works split in two" on Manage works (#2604, D-259)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: lists the works that were made as a pair (an empty parent with the ISWC,
 * a child with the CCLI number) and offers to join each back into one. Included
 * by manage/works.php, which has checked the sign-in and loaded $pairs and $csrf.
 * The joining itself is includes/work_pairs.php.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php';

$workLink = static fn(string $slug, string $title): string => '<a href="/work/' . htmlspecialchars($slug)
    . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($title) . '</a>';
?>
<div class="card-admin p-3 mb-4" id="work-pairs">
    <h2 class="h6 mb-2"><i aria-hidden="true" class="bi bi-link-45deg me-2"></i>Works split in two</h2>
    <p class="text-secondary small">
        A song with both an ISWC and a CCLI number used to get two works: an empty one holding the ISWC, with the
        song's work under it. Joining a pair keeps the song's work, gives it the ISWC, and removes the empty one.
        The old address still opens, and a join can be undone while the work is unchanged. Nothing is joined until
        you press a button.
    </p>
    <?php if (!$pairs['ready']): ?>
        <p class="small mb-0">To join pairs, first run the <strong>Work address redirects</strong> card on
            <a href="/manage/setup-database">database setup</a>.</p>
    <?php endif; ?>

    <?php if ($pairs['exact']): ?>
        <h3 class="h6 mt-3">Can be joined (<?= count($pairs['exact']) ?>)</h3>
        <?php if ($pairs['ready']): ?>
            <form method="POST" class="mb-2" data-unsaved="off" data-unsaved-reason="A one-click action with its own confirmation; nothing is typed in it"
                  data-confirm="Join all <?= count($pairs['exact']) ?> exact pairs? Each one can be undone afterwards." data-confirm-label="Join all">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="pair_join_all">
                <button type="submit" class="btn btn-sm btn-amber">Join all exact pairs</button>
            </form>
        <?php endif; ?>
        <table class="table table-sm align-middle mb-0 admin-table-responsive">
            <thead>
                <tr class="text-muted small">
                    <th scope="col" data-col-priority="primary">Song's work (kept)</th>
                    <th scope="col" data-col-priority="secondary">CCLI</th>
                    <th scope="col" data-col-priority="secondary">Empty work (removed)</th>
                    <th scope="col" data-col-priority="secondary">ISWC</th>
                    <th scope="col" data-col-priority="primary" class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pairs['exact'] as $p): ?>
                    <tr>
                        <td data-col-priority="primary"><?= $workLink($p['childSlug'], $p['childTitle']) ?></td>
                        <td data-col-priority="secondary"><code><?= htmlspecialchars($p['ccli']) ?></code></td>
                        <td data-col-priority="secondary"><?= $workLink($p['parentSlug'], $p['parentTitle']) ?></td>
                        <td data-col-priority="secondary"><code><?= htmlspecialchars($p['iswc']) ?></code></td>
                        <td data-col-priority="primary" class="text-end">
                            <?php if ($pairs['ready']): ?>
                                <form method="POST" class="d-inline" data-unsaved="off" data-unsaved-reason="A one-click action with its own confirmation; nothing is typed in it"
                                      data-confirm="Join these two works into one? It can be undone afterwards." data-confirm-label="Join">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                    <input type="hidden" name="action" value="pair_join">
                                    <input type="hidden" name="parent_id" value="<?= (int)$p['parentId'] ?>">
                                    <input type="hidden" name="child_id" value="<?= (int)$p['childId'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-info">Join</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if ($pairs['other']): ?>
        <h3 class="h6 mt-3">Not joined automatically (<?= count($pairs['other']) ?>)</h3>
        <p class="text-secondary small">These hold something that joining would lose, or may be real versions. Check and edit them by hand.</p>
        <ul class="small mb-0">
            <?php foreach ($pairs['other'] as $p): ?>
                <li>
                    <?= $workLink($p['parentSlug'], $p['parentTitle']) ?> (ISWC <code><?= htmlspecialchars($p['iswc']) ?></code>,
                    <a href="#work-row-<?= (int)$p['parentId'] ?>">edit</a>) and
                    <?= $workLink($p['childSlug'], $p['childTitle']) ?> (CCLI <code><?= htmlspecialchars($p['ccli']) ?></code>,
                    <a href="#work-row-<?= (int)$p['childId'] ?>">edit</a>):
                    <?= htmlspecialchars(implode(' ', $p['reasons'])) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($pairs['joined']): ?>
        <h3 class="h6 mt-3">Joined (<?= count($pairs['joined']) ?>)</h3>
        <ul class="small mb-0">
            <?php foreach ($pairs['joined'] as $p): ?>
                <li class="mb-1">
                    <code>/work/<?= htmlspecialchars($p['oldSlug']) ?></code> now opens
                    <?= $workLink($p['keptSlug'], $p['keptTitle']) ?> (joined <?= ihymnsTimeHtml($p['joinedAt']) ?>)
                    <?php if ($p['canUndo']): ?>
                        <form method="POST" class="d-inline ms-2" data-unsaved="off" data-unsaved-reason="A one-click action with its own confirmation; nothing is typed in it"
                              data-confirm="Undo this join and put both works back?" data-confirm-label="Undo">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                            <input type="hidden" name="action" value="pair_undo">
                            <input type="hidden" name="redirect_id" value="<?= (int)$p['redirectId'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Undo</button>
                        </form>
                    <?php else: ?>
                        <span class="text-muted ms-2">Changed since, so it cannot be undone.</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
