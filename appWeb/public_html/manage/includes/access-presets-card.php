<?php

declare(strict_types=1);

/**
 * iHymns — the "Ready-made choices" card on the Access Overview tab (#2419, D-132)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: shows what each site is set to now, three ready-made choices, a preview of
 * exactly what picking one would change, and an Undo for the last choice. It only
 * DRAWS; every decision and write is in includes/access_presets.php (the same core
 * the API twin uses). It works without JavaScript: the preview is an ordinary page
 * load, and Apply / Undo are ordinary form posts.
 *
 * Expects from the page: $db, $csrf (token), $accessPresetPreview (the preview
 * answer or null), $accessPresetFlash (a one-time message or null).
 *
 * @see includes/access_presets.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'access_presets.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php';

$_apH = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$_apOverview = accessPresetOverview();
$_apPreview  = $accessPresetPreview ?? null;
$_apFlash    = $accessPresetFlash ?? null;
$_apPickedPreset = is_array($_apPreview) && !empty($_apPreview['ok']) ? (string)$_apPreview['plan']['preset'] : '';
$_apPickedSites  = is_array($_apPreview) && !empty($_apPreview['ok']) ? $_apPreview['plan']['sites'] : [];
$_apHere = ihymns_environment();
?>
<section class="card-admin p-3 mb-4" id="access-presets" aria-labelledby="access-presets-h">
    <h2 class="h5 mb-1" id="access-presets-h"><i aria-hidden="true" class="bi bi-sliders2 me-2"></i>Ready-made choices</h2>
    <p class="text-secondary small mb-3">
        Pick one of three ready-made choices for one or more sites instead of setting each switch yourself.
        You see exactly what would change before anything happens, and you can undo the last choice with one click.
        The single settings (Settings &rarr; Feature gating and Public-domain songs only) are still there.
    </p>

    <?php if (is_array($_apFlash) && ($_apFlash['message'] ?? '') !== ''): ?>
        <div class="alert alert-<?= !empty($_apFlash['ok']) ? 'success' : 'warning' ?> py-2 small" role="status">
            <?= $_apH((string)$_apFlash['message']) ?>
        </div>
    <?php endif; ?>

    <div class="table-responsive mb-3">
        <table class="table table-sm align-middle mb-0">
            <caption class="visually-hidden">What each site is set to right now</caption>
            <thead><tr><th scope="col">Site</th><th scope="col">Set to</th><th scope="col">Content locking</th><th scope="col">Public-domain rule</th></tr></thead>
            <tbody>
            <?php foreach ($_apOverview['sites'] as $_apS): ?>
                <tr>
                    <th scope="row"><?= $_apH($_apS['label']) ?><?= $_apS['site'] === $_apHere ? ' <span class="badge bg-secondary">you are here</span>' : '' ?></th>
                    <td><span class="badge <?= $_apS['preset'] === 'custom' ? 'bg-warning text-dark' : 'bg-primary' ?>"><?= $_apH($_apS['presetLabel']) ?></span></td>
                    <td><?= $_apS['lock'] ? 'On' : 'Off' ?></td>
                    <td><?= $_apS['pd'] ? 'On' : 'Off' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="small text-secondary mt-1 mb-0">&ldquo;Custom&rdquo; means the single settings add up to something that is not one of the three ready-made choices.</p>
    </div>

    <form method="get" action="/manage/access" class="mb-3" aria-label="Preview a ready-made choice">
        <input type="hidden" name="tab" value="overview">
        <fieldset class="mb-2">
            <legend class="h6">1. Choose</legend>
            <?php foreach ($_apOverview['presets'] as $_apP): ?>
                <div class="form-check mb-1">
                    <input class="form-check-input" type="radio" name="preset" id="ap-preset-<?= $_apH($_apP['key']) ?>"
                           value="<?= $_apH($_apP['key']) ?>" required <?= $_apPickedPreset === $_apP['key'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="ap-preset-<?= $_apH($_apP['key']) ?>">
                        <strong><?= $_apH($_apP['label']) ?></strong><br>
                        <span class="small text-secondary"><?= $_apH($_apP['sentence']) ?></span>
                    </label>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <fieldset class="mb-2">
            <legend class="h6">2. For which sites?</legend>
            <?php foreach (CONTENT_LOCK_ALL_SITES as $_apSite): ?>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="checkbox" name="sites[]" id="ap-site-<?= $_apSite ?>" value="<?= $_apSite ?>"
                           <?= in_array($_apSite, $_apPickedSites, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="ap-site-<?= $_apSite ?>"><?= $_apH(CONTENT_LOCK_SITE_LABELS[$_apSite]) ?></label>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <button type="submit" class="btn btn-outline-primary btn-sm"><i aria-hidden="true" class="bi bi-eye me-1"></i>3. Show what would change</button>
    </form>

    <?php if (is_array($_apPreview) && empty($_apPreview['ok'])): ?>
        <div class="alert alert-warning py-2 small" role="alert"><?= $_apH((string)($_apPreview['message'] ?? 'That could not be previewed.')) ?></div>
    <?php elseif (is_array($_apPreview)): $_apPlan = $_apPreview['plan']; ?>
        <div class="border rounded p-3 mb-3" id="access-presets-preview" aria-live="polite">
            <h3 class="h6 mb-2">What &ldquo;<?= $_apH($_apPlan['presetLabel']) ?>&rdquo; would change</h3>
            <?php if ($_apPlan['noChange']): ?>
                <p class="mb-0">Nothing. The sites you ticked are already set exactly like this.</p>
            <?php else: ?>
                <p class="small mb-2"><strong><?= (int)$_apPlan['changeCount'] ?></strong> setting<?= $_apPlan['changeCount'] === 1 ? '' : 's' ?> would change, on:
                    <?= $_apH(implode(', ', array_map(static fn(array $r): string => $r['label'], array_filter($_apPlan['rows'], static fn(array $r): bool => $r['changes'] !== [])))) ?>.</p>
                <ul class="list-unstyled mb-2">
                    <?php foreach ($_apPlan['rows'] as $_apR): ?>
                        <li class="mb-1">
                            <strong><?= $_apH($_apR['label']) ?></strong>:
                            <?= $_apH($_apR['beforeLabel']) ?> &rarr; <?= $_apH($_apR['afterLabel']) ?>
                            <?php if ($_apR['changes'] === []): ?>
                                <span class="text-secondary small">(already like this)</span>
                            <?php else: ?>
                                <ul class="small mb-0">
                                    <?php foreach ($_apR['changes'] as $_apC): ?>
                                        <li><?= $_apH($_apC['settingLabel']) ?>: <?= $_apC['from'] ? 'On' : 'Off' ?> &rarr; <strong><?= $_apC['to'] ? 'On' : 'Off' ?></strong></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php $_apReady = $_apPreview['readiness'] ?? null; ?>
                <?php if (is_array($_apReady) && $_apReady['blockers'] !== []): ?>
                    <div class="alert alert-danger py-2 small" role="alert"><strong>Not ready to switch locking on:</strong>
                        <ul class="mb-0"><?php foreach ($_apReady['blockers'] as $_apB): ?><li><?= $_apH((string)$_apB) ?></li><?php endforeach; ?></ul>
                    </div>
                <?php endif; ?>

                <form data-unsaved="off" data-unsaved-reason="Confirmation step for a choice already previewed: the only field is the typed confirmation word, and nothing is saved until it is submitted" method="post" action="/manage/access?tab=overview" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= $_apH($csrf) ?>">
                    <input type="hidden" name="action" value="access_preset_apply">
                    <input type="hidden" name="preset" value="<?= $_apH($_apPlan['preset']) ?>">
                    <input type="hidden" name="fingerprint" value="<?= $_apH((string)($_apPreview['fingerprint'] ?? '')) ?>">
                    <?php foreach ($_apPlan['sites'] as $_apSite): ?><input type="hidden" name="sites[]" value="<?= $_apH($_apSite) ?>"><?php endforeach; ?>
                    <?php if (is_array($_apReady) && $_apReady['warnings'] !== []): ?>
                        <div class="alert alert-warning py-2 small" role="note"><strong>Worth knowing first:</strong>
                            <ul class="mb-1"><?php foreach ($_apReady['warnings'] as $_apW): ?><li><?= $_apH((string)$_apW) ?></li><?php endforeach; ?></ul>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="ack_warnings" value="1" id="ap-ack"><label class="form-check-label" for="ap-ack">I have read this and still want to switch it on.</label></div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($_apPreview['needsConfirm'])): ?>
                        <div class="mb-2">
                            <label for="ap-confirm" class="form-label small mb-1">This switches protection ON. Type <code><?= $_apH((string)$_apPreview['confirmWord']) ?></code> to confirm.</label>
                            <input type="text" class="form-control form-control-sm" style="max-width:12rem" id="ap-confirm" name="confirm" autocomplete="off" required>
                        </div>
                    <?php else: ?>
                        <p class="small text-secondary mb-2">This only switches things off, so no confirmation word is needed. You can still undo it.</p>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary btn-sm"><i aria-hidden="true" class="bi bi-check2-circle me-1"></i>Apply this choice</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($_apOverview['undo'])): $_apU = $_apOverview['undo']; ?>
        <div class="border rounded p-3" id="access-presets-undo">
            <h3 class="h6 mb-1">Undo the last choice</h3>
            <p class="small mb-2">
                Last choice: <strong><?= $_apH($_apU['presetLabel']) ?></strong> on
                <?= $_apH(implode(', ', array_map(static fn(string $s): string => CONTENT_LOCK_SITE_LABELS[$s] ?? $s, $_apU['sites']))) ?>,
                <?= ihymnsTimeHtml(str_replace(['T', 'Z'], [' ', ''], $_apU['at'])) ?>.
            </p>
            <?php if ($_apU['stillCurrent']): ?>
                <form data-unsaved="off" data-unsaved-reason="Button-only action: nothing is typed into this form, so nothing can be lost" method="post" action="/manage/access?tab=overview">
                    <input type="hidden" name="csrf_token" value="<?= $_apH($csrf) ?>">
                    <input type="hidden" name="action" value="access_preset_undo">
                    <button type="submit" class="btn btn-outline-secondary btn-sm"><i aria-hidden="true" class="bi bi-arrow-counterclockwise me-1"></i>Undo</button>
                </form>
            <?php else: ?>
                <p class="small text-secondary mb-0">The settings have been changed since that choice, so Undo is not offered (it would overwrite the newer change). Use the single settings.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
