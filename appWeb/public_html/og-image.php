<?php

declare(strict_types=1);

/**
 * iHymns — Dynamic Open Graph Image Generator
 *
 * PURPOSE:
 * Generates social sharing preview images (OG images) for link previews
 * in iMessage, Facebook, Twitter/X, LinkedIn, Slack, Discord, WhatsApp,
 * Telegram, Pinterest, and Android share sheets.
 *
 * MODES:
 *   /og-image.php                   — Generic app branding image
 *   /og-image.php?song=CP-1        — Song-specific image (#173)
 *   /og-image.php?songbook=CP      — Songbook-specific image
 *   /og-image.php?setlist=abc123   — Shared setlist image
 *
 * LAYOUT:
 *   All critical content is centred within a ~630x630 "safe zone" so that
 *   iMessage's square centre-crop still shows the key information (#172).
 *
 * OUTPUT:
 *   PNG image, 1200x630px, Content-Type: image/png
 *
 * PLATFORM COMPATIBILITY:
 *   - Facebook/LinkedIn: 1200x630 (1.91:1) — native
 *   - Twitter/X: summary_large_image uses 1200x628 — near-identical
 *   - WhatsApp: Crops to ~1.91:1, falls back to square thumbnail — safe zone handles both
 *   - iMessage: Centre-crops to ~630x630 square — safe zone designed for this
 *   - Slack/Discord: 1200x630 — native
 *   - Telegram: Uses 1200x630 — native
 *   - Pinterest: Can crop tall; safe zone keeps content visible
 *   - Google Search: Rich results use this image — native
 *   - Android share sheets: Uses og:image directly — native
 */

/* =========================================================================
 * BOOTSTRAP (minimal — only what we need for song/setlist data)
 * ========================================================================= */
/* First: record this request (#2497). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'request_log_start.php';
requestLogStart('og_image');

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'SongData.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_scope.php';   /* #2280 — public-domain rule (O5 wording) */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'content_access.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log.php';
/* #1840 §7 — Share Card Option B (the branded setlist band). Both
   side-effect-free to require (no connection opened until actually called,
   mirroring pdf_renderer.php's identical discipline for org_logo_helpers.php):
   organisation_validation.php for ihymnsOrgBrandColourRgb()/
   orgBrandColumnsExist(); org_logo_helpers.php for orgLogoListForOrg()/
   orgLogoFetchServeRow()/orgLogoTableExists()/ihymnsOrgLogoResolveThemedAsset(). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'organisation_validation.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'org_logo_helpers.php';
/* Per-channel search-engine visibility (#2024/#2025) — a share-card image
   is actively handed to external scrapers/unfurlers, so it gets the same
   noindex signal as the page it illustrates when this channel is hidden. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'search_visibility.php';
searchVisibilityEmitNoindexHeader();
/* Mirror every uncaught \Throwable + PHP fatal into tblActivityLog
   so a broken OG image (e.g. GD failure, SongData migration drift)
   surfaces in /manage/activity-log alongside other server errors. */
installGlobalActivityLogHandlers('og_image');

/* #1906 — defensive headers matching the qr.php / org-logo.php sibling image
   endpoints. Set BEFORE the rate-limit exit below so even a 429 carries them.
   nosniff stops a content-type-confusion sniff of the PNG bytes; the CSP
   sandboxes a DIRECT navigation to this URL (a PNG needs nothing, so
   `default-src 'none'; sandbox` is the tightest correct policy); no-referrer
   keeps the ?song=/?setlist= id out of the outbound Referer. */
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Referrer-Policy: no-referrer');

/* #1906 — rate-limit the heaviest public render (fail-open, per-token/IP),
   mirroring the qr.php / org-logo.php sibling image endpoints. og-image builds a
   1200×630 truecolor canvas + TTF layout + icon resample + DB reads on EVERY
   request, and a cache-busting query param (?song=X&_=rand) defeats the
   Cache-Control max-age below — so without this, a varying-URL loop forces
   unbounded fresh GD renders. Generous ceiling; real crawlers/unfurlers never
   trip it. Placed before any output so a 429 carries no image content-type. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'read_rate_limit.php';
try {
    enforceReadRateLimitKeyed('og_image', 240);
} catch (\Throwable $e) {
    /* fail-open — never let the limiter itself break the endpoint */
}

/* Cache for 24 hours — images rarely change, EXCEPT when the public-domain rule is in force. */
/* #2410 — a book's card must not be cached for everyone when the answer depends on the
   viewer (the public-domain rule hides songs, so a book can look empty to one reader and not
   to another). */
header(pdScopeRuleOn()
    ? 'Cache-Control: private, no-store'
    : 'Cache-Control: public, max-age=86400');
/* #2613 (D-266) — a card drawn for someone following a church's service says whether it may be kept. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'room_keep.php';
roomKeepSend(roomKeepSignedInUserId());
header('Content-Type: image/png');

/* =========================================================================
 * CONSTANTS
 * ========================================================================= */
$W = 1200;
$H = 630;

/* Safe zone for iMessage square crop — centred 630x630 */
$safeLeft  = ($W - $H) / 2;   /* 285 */
$safeRight = $safeLeft + $H;   /* 915 */

/* Font paths (DejaVu Sans — available on most Linux servers) */
$fontRegular = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
$fontBold    = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';

/* Songbook accent colours — sourced from APP_CONFIG['songbook_colours']
   so a colour change in config.php propagates everywhere instead of
   drifting between the SPA palette and the share-preview generator
   (#529). The config map stores [light_hex, dark_hex, solid_hex,
   "r, g, b"]; the 4th entry is already a comma-separated RGB triple
   (used elsewhere for CSS box-shadow rgba) — split it here into
   integer RGB for GD's imagecolorallocate. */
$_ogToRgb = static function (string $bookId): array {
    $colours = APP_CONFIG['songbook_colours'][$bookId]
            ?? APP_CONFIG['songbook_colours']['Misc']
            ?? ['#8b5cf6', '#a78bfa', '#8b5cf6', '139, 92, 246'];
    $rgb = array_map('intval', array_map('trim', explode(',', (string)($colours[3] ?? '139, 92, 246'))));
    return count($rgb) === 3 ? $rgb : [139, 92, 246];
};

/* =========================================================================
 * DETECT MODE — generic, song, songbook, or setlist
 * ========================================================================= */
$songId     = $_GET['song'] ?? null;
$songbookId = $_GET['songbook'] ?? null;
$setlistId  = $_GET['setlist'] ?? null;

$songInfo    = null;
$bookInfo    = null;
$setlistInfo = null;
$mode        = 'generic';
/* #1840 §7 — resolved ONLY for mode==='setlist'; null means "render the
   card unbranded" (no org, no consent, no BrandColor, un-migrated install,
   or any resolution failure — see _ogResolveSetlistBranding()'s own
   doc-block for the full fail-open posture). */
$setlistBrand = null;

try {
    $songData = new SongData();

    /* #1343-B — accept a SongId OR the opaque PublicId permalink (widen-only);
       getSongById() resolves either, so a shared /song/<PublicId> link unfurls rich. */
    if ($songId !== null && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $songId)) {
        $songInfo = $songData->getSongById($songId);
        if ($songInfo !== null) $mode = 'song';
    } elseif ($songbookId !== null && preg_match('/^[A-Za-z0-9]{1,10}$/', $songbookId)) { /* abbreviations may include digits */
        $bookInfo = $songData->getSongbook($songbookId, true); /* #2410 */
        if ($bookInfo !== null) $mode = 'songbook';
    } elseif ($setlistId !== null) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'SharedSetlist.php';
        /* #1791 — the ONE share-id fold (accepts legacy 8-hex AND base64url
           capability tokens), replacing the old `[a-f0-9]` strip so a long-token
           share's social card resolves instead of silently 404-ing. */
        $cleanId = sharedSetlistSafeShareId((string)$setlistId);
        if ($cleanId !== '') {
            /* #1380 / FIX 5 — resolve through the SHARED live-vs-snapshot resolver so
               the social card reflects the owner's CURRENT setlist (name + count),
               not the frozen share-time snapshot. Returns the same XSS-safe id shape
               the API serves. `unavailable` (a live link whose underlying setlist the
               owner deleted) and null (no such share) both fall through to the generic
               card — there's nothing meaningful to preview. */
            $wire = sharedSetlistResolveWire(getDbMysqli(), $cleanId);
            if (is_array($wire) && empty($wire['unavailable'])) {
                $setlistInfo = $wire;   /* ['name','songs','arrangements','live','unavailable'] */
                $mode = 'setlist';
                /* #1840 §7.2 — org branding, own try/catch inside the
                   resolver itself (never lets a branding failure blank the
                   card — rule #28-C's fail-open posture). */
                $setlistBrand = _ogResolveSetlistBranding($cleanId);
            }
        }
    }
} catch (\Throwable $e) {
    /* Fall through to generic image. Logged so admins notice when
       share-preview generation is silently degraded — previously this
       catch swallowed every DB / SongData / SharedSetlist failure with
       no signal. (#526) */
    error_log('[og-image] fallback to generic — ' . $e->getMessage());
}

/* =========================================================================
 * CREATE CANVAS
 * ========================================================================= */
$img = imagecreatetruecolor($W, $H);
if (!$img) {
    http_response_code(500);
    exit;
}
imagealphablending($img, true);
imagesavealpha($img, true);

/* =========================================================================
 * DRAW BACKGROUND GRADIENT — dark navy matching the app's dark theme
 * ========================================================================= */
for ($y = 0; $y < $H; $y++) {
    $ratio = $y / $H;
    $r = (int)(30 + (42 - 30) * $ratio);
    $g = (int)(32 + (45 - 32) * $ratio);
    $b = (int)(48 + (68 - 48) * $ratio);
    $color = imagecolorallocate($img, $r, $g, $b);
    imageline($img, 0, $y, $W, $y, $color);
}

/* =========================================================================
 * ALLOCATE COMMON COLOURS
 * ========================================================================= */
$white     = imagecolorallocate($img, 255, 255, 255);
$grey      = imagecolorallocate($img, 160, 165, 185);
$greyLight = imagecolorallocate($img, 120, 125, 145);
$greyDark  = imagecolorallocate($img, 80, 85, 100);
$accent    = imagecolorallocate($img, 124, 88, 246);  /* Purple accent */

/* =========================================================================
 * HELPER FUNCTIONS
 * ========================================================================= */

/**
 * Draw text centred horizontally within the canvas.
 */
function drawCentredText(GdImage $img, float $size, string $font, string $text, int $y, int $color, int $canvasWidth): void
{
    $bbox = imagettfbbox($size, 0, $font, $text);
    $textWidth = abs($bbox[4] - $bbox[0]);
    $x = (int)(($canvasWidth - $textWidth) / 2);
    imagettftext($img, $size, 0, $x, $y, $color, $font, $text);
}

/**
 * Draw text left-aligned at a given x position. Returns the bounding box.
 */
function drawText(GdImage $img, float $size, string $font, string $text, int $x, int $y, int $color): array
{
    imagettftext($img, $size, 0, $x, $y, $color, $font, $text);
    return imagettfbbox($size, 0, $font, $text);
}

/**
 * Truncate text to fit within a max pixel width, adding ellipsis if needed.
 */
function truncateText(string $text, float $size, string $font, int $maxWidth): string
{
    $bbox = imagettfbbox($size, 0, $font, $text);
    if (abs($bbox[4] - $bbox[0]) <= $maxWidth) {
        return $text;
    }
    while (mb_strlen($text) > 0) {
        $text = mb_substr($text, 0, -1);
        $bbox = imagettfbbox($size, 0, $font, trim($text) . '…');
        if (abs($bbox[4] - $bbox[0]) <= $maxWidth) {
            return trim($text) . '…';
        }
    }
    return '…';
}

/**
 * Draw a filled rounded rectangle.
 */
function drawRoundedRect(GdImage $img, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
{
    imagefilledrectangle($img, $x1 + $radius, $y1, $x2 - $radius, $y2, $color);
    imagefilledrectangle($img, $x1, $y1 + $radius, $x2, $y2 - $radius, $color);
    imagefilledellipse($img, $x1 + $radius, $y1 + $radius, $radius * 2, $radius * 2, $color);
    imagefilledellipse($img, $x2 - $radius, $y1 + $radius, $radius * 2, $radius * 2, $color);
    imagefilledellipse($img, $x1 + $radius, $y2 - $radius, $radius * 2, $radius * 2, $color);
    imagefilledellipse($img, $x2 - $radius, $y2 - $radius, $radius * 2, $radius * 2, $color);
}

/**
 * Word-wrap text into multiple lines that fit within maxWidth.
 * Returns an array of line strings.
 */
function wordWrapText(string $text, float $size, string $font, int $maxWidth, int $maxLines = 2): array
{
    $bbox = imagettfbbox($size, 0, $font, $text);
    if (abs($bbox[4] - $bbox[0]) <= $maxWidth) {
        return [$text];
    }

    $words = explode(' ', $text);
    $lines = [];
    $current = '';

    foreach ($words as $word) {
        $test = $current === '' ? $word : $current . ' ' . $word;
        $testBbox = imagettfbbox($size, 0, $font, $test);
        if (abs($testBbox[4] - $testBbox[0]) <= $maxWidth) {
            $current = $test;
        } else {
            if ($current !== '') {
                $lines[] = $current;
            }
            $current = $word;
            if (count($lines) >= $maxLines - 1) {
                /* Last allowed line — truncate remainder */
                $remaining = implode(' ', array_slice($words, array_search($word, $words)));
                $lines[] = truncateText($remaining, $size, $font, $maxWidth);
                return $lines;
            }
        }
    }
    if ($current !== '') {
        $lines[] = $current;
    }

    return array_slice($lines, 0, $maxLines);
}

/**
 * Draw the iHymns branding at the bottom-centre of the image.
 */
function drawBranding(GdImage $img, int $W, int $H, int $grey, string $fontBold): void
{
    $iconPath = __DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'icon-512.png';
    if (file_exists($iconPath)) {
        $icon = imagecreatefrompng($iconPath);
        if ($icon) {
            $iconSize = 28;
            $brandY = $H - 55;
            $iconX = ($W / 2) - 55;
            imagecopyresampled($img, $icon, (int)$iconX, $brandY, 0, 0, $iconSize, $iconSize, imagesx($icon), imagesy($icon));
            imagettftext($img, 12, 0, (int)$iconX + 34, $brandY + 20, $grey, $fontBold, 'iHymns');
        }
    }
}

/**
 * #1840 §7.2 — resolve the org branding for a SHARED SETLIST card, or
 * `null` when nothing should be branded. EVERY failure path here falls
 * through to `null` (an unbranded, today's-behaviour card) — never a
 * fatal, never a half-rendered image (rule #28-C's fail-open posture,
 * mirrored from the content-access gate above).
 *
 * STRUCTURAL SCOPE (§7.1 of the plan): only a SETLIST card carries an
 * identity chain to an org at all (`?setlist=<shareId>` ->
 * `tblSharedSetlists.OwnerUserId` -> `tblOrganisationMembers`) — song and
 * songbook og:image URLs carry no sharer identity, so this function is
 * never called for those modes.
 *
 * PRIVACY GATE (§7.2 point 2): brands ONLY when the share link's OWN
 * `ShowSharerName` consent is set — a branded band names the sharer's
 * church far louder than a plain byline would, so this reuses the ONE
 * consent the owner already gave per link rather than minting a second,
 * parallel "show my church" flag (rule #44).
 *
 * NO `&org=` parameter exists anywhere in this flow — the org is derived
 * SERVER-SIDE from the share row's owner, so a crafted og-image URL can
 * only ever brand a card with the branding ITS OWN share row legitimately
 * resolves to (never an attacker-chosen org).
 *
 * @return array{orgName:string, brandColor:string, logoBytes:?string, logoMime:?string}|null
 */
function _ogResolveSetlistBranding(string $shareId): ?array
{
    try {
        $raw = sharedSetlistGet($shareId);
        if (!is_array($raw) || empty($raw['_showSharerName'])) {
            return null; // no per-link consent to name the sharer -> no consent to brand
        }
        $ownerUserId = $raw['_ownerUserId'] ?? null;
        if (!$ownerUserId) {
            return null; // legacy/anonymous share with no resolvable owner
        }

        $db = getDbMysqli();
        if (!orgBrandColumnsExist($db)) {
            return null; // un-migrated install — column-gated, rule #9
        }

        /* Owner's orgs, SAME order the my_organisations API uses (Name ASC)
           — every surface agrees on "first org" — filtered to the first
           with a non-NULL BrandColor. */
        $stmt = $db->prepare(
            'SELECT o.Id, o.Name, o.BrandColor
               FROM tblOrganisationMembers m
               JOIN tblOrganisations o ON o.Id = m.OrgId
              WHERE m.UserId = ? AND o.IsActive = 1 AND o.BrandColor IS NOT NULL
              ORDER BY o.Name ASC
              LIMIT 1'
        );
        $stmt->bind_param('i', $ownerUserId);
        $stmt->execute();
        $org = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$org) {
            return null; // no org of the owner's has set a brand colour
        }

        /* Never trust the stored value unchecked — re-run it through the
           ONE normaliser even though it was validated at write time (a
           stale row from before a stricter allowlist, or a hand-edited DB
           row, must never reach GD unchecked). */
        $normalisedColour = ihymnsOrgBrandColourNormalise((string)$org['BrandColor']);
        if ($normalisedColour === false || $normalisedColour === null) {
            return null;
        }

        /* Logo: ACTIVE rows, PNG only (GD cannot rasterise SVG), resolved
           via the 'og-card' themed ladder (always 'dark' context — the
           ground is the org's own brand colour). Bytes read DIRECTLY via
           orgLogoFetchServeRow() — the SAME "never mPDF/GD self-request
           over HTTP" doctrine _pdfInlineOrgLogo() (pdf_renderer.php)
           documents — never an HTTP round-trip to org-logo.php from here. */
        $logoBytes = null;
        $logoMime  = null;
        if (orgLogoTableExists($db)) {
            $activeRows = array_values(array_filter(
                orgLogoListForOrg($db, (int)$org['Id']),
                static fn(array $r): bool => (int)$r['IsActive'] === 1 && (string)$r['Mime'] === 'image/png'
            ));
            $asset = ihymnsOrgLogoResolveThemedAsset(
                array_map(
                    static fn(array $r): array => ['kind' => (string)$r['Kind'], 'variant' => (string)$r['Variant']],
                    $activeRows
                ),
                'og-card',
                'dark'
            );
            if ($asset !== null) {
                $row = orgLogoFetchServeRow($db, (int)$org['Id'], $asset['kind'], $asset['variant']);
                if ($row !== null && !empty($row['ContentSanitised']) && (string)$row['Mime'] === 'image/png') {
                    $logoBytes = (string)$row['ContentSanitised'];
                    $logoMime  = (string)$row['Mime'];
                }
            }
        }

        return [
            'orgName'    => (string)$org['Name'],
            'brandColor' => $normalisedColour,
            'logoBytes'  => $logoBytes,
            'logoMime'   => $logoMime,
        ];
    } catch (\Throwable $e) {
        error_log('[og-image] setlist branding resolve failed, rendering unbranded: ' . $e->getMessage());
        return null;
    }
}

/* #1906 — CONTENT-ACCESS GATE for the song card's lyric preview. The song
   render below draws the first ~4 lyric lines — copyrighted content that MUST
   obey the SAME gate every other read path runs (song-media.php, song.php,
   contentGatingApply()); og-image was the one path that skipped it, so a
   require_licence-restricted song's share card leaked the verse. On a DENY,
   downgrade to the generic branding image (never the lyrics). Anonymous by
   design — a social unfurler carries no auth; a present congregant's
   ihymns_sf_presence_token cookie still rides the org CCLI licence. DORMANT
   no-op today: with content_gating_enabled='0' the gate allows every song and
   the card renders byte-identically (rule #28A). While locking is on, a
   failed check gives the plain card (D-176). */
if ($mode === 'song' && $songId !== null) {
    $ogPresence = null;
    if (isset($_COOKIE['ihymns_sf_presence_token'])
        && preg_match('/^[A-Za-z0-9_\-]{43}$/D', (string)$_COOKIE['ihymns_sf_presence_token'])) {
        $ogPresence = (string)$_COOKIE['ihymns_sf_presence_token'];
    }
    try {
        $ogGate = checkContentAccess('song', (string)($songInfo['id'] ?? $songId), null, 'PWA', $ogPresence);
        if (empty($ogGate['allowed'])) {
            $mode = 'generic';   // gated → branding card, not the lyric preview
        }
    } catch (\Throwable $e) {
        /* While locking is on a failed check gives the plain card (D-176); otherwise nothing changes. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'content_lock_sites.php';
        if (contentLockEnabledHere()) { $mode = 'generic'; }
        error_log('[og-image] content gate check failed: ' . $e->getMessage());
    }
}

/* =========================================================================
 * RENDER — SONG-SPECIFIC IMAGE
 * ========================================================================= */
if ($mode === 'song') {
    $bookId = strtoupper($songInfo['songbook'] ?? 'Misc');
    $accentRgb = $_ogToRgb($bookId);
    $bookAccent = imagecolorallocate($img, $accentRgb[0], $accentRgb[1], $accentRgb[2]);

    /* --- Songbook accent bar (left side, decorative) --- */
    imagefilledrectangle($img, 0, 0, 6, $H, $bookAccent);

    /* --- Songbook badge (top-left of safe zone) --- */
    $badgeX = (int)$safeLeft + 30;
    $badgeY = 50;
    drawRoundedRect($img, $badgeX, $badgeY, $badgeX + 80, $badgeY + 36, 6, $bookAccent);

    /* Badge text — songbook abbreviation */
    $abbr = $songInfo['songbook'] ?? '';
    $abbrBbox = imagettfbbox(11, 0, $fontBold, $abbr);
    $abbrW = abs($abbrBbox[4] - $abbrBbox[0]);
    imagettftext($img, 11, 0, $badgeX + (int)((80 - $abbrW) / 2), $badgeY + 25, $white, $fontBold, $abbr);

    /* Song number next to badge (#85 — a numberless song must not draw "#0";
       (int)null === 0, so only render the number when there is a real one). */
    $_songNum = (int)($songInfo['number'] ?? 0);
    if ($_songNum > 0) {
        imagettftext($img, 13, 0, $badgeX + 92, $badgeY + 25, $grey, $fontRegular, '#' . $_songNum);
    }

    /* --- Song title (large, centred in safe zone) --- */
    $title = $songInfo['title'] ?? 'Untitled';
    $maxTextW = (int)($H - 60); /* Safe zone width minus padding */

    $titleSize = 32;
    $titleLines = wordWrapText($title, $titleSize, $fontBold, $maxTextW, 2);
    $titleY = 160;
    foreach ($titleLines as $i => $line) {
        drawCentredText($img, $titleSize, $fontBold, $line, $titleY + ($i * 44), $white, $W);
    }
    $titleBottom = $titleY + ((count($titleLines) - 1) * 44);

    /* --- Songbook name (below title) ---
       Shortened with "…" to the same width as the writer and lyric lines
       below it. Without this a long songbook name ran off both edges of
       the 1200px card, cut mid-word, while every other line was neatly
       trimmed. */
    $bookName = $songInfo['songbookName'] ?? '';
    if ($bookName !== '') {
        $bookName = truncateText($bookName, 16, $fontRegular, $maxTextW);
        drawCentredText($img, 16, $fontRegular, $bookName, $titleBottom + 50, $bookAccent, $W);
    }

    /* --- Writers (below songbook name) --- */
    $writers = $songInfo['writers'] ?? [];
    if (!empty($writers)) {
        $writerText = implode(', ', $writers);
        $writerText = truncateText($writerText, 13, $fontRegular, $maxTextW);
        drawCentredText($img, 13, $fontRegular, $writerText, $titleBottom + 80, $grey, $W);
    }

    /* --- Accent line --- */
    $lineY = $titleBottom + 105;
    imagefilledrectangle($img, ($W / 2) - 100, $lineY, ($W / 2) + 100, $lineY + 2, $bookAccent);

    /* --- First verse lyrics (faded, below accent) --- */
    /* Only the words a signed-out visitor may read (includes/public_preview.php; fails closed). */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_preview.php';
    $lyricsY = $lineY + 30;
    foreach (songPublicPreviewLines($songInfo, 4) as $line) {
        $lyricLine = truncateText($line, 12, $fontRegular, $maxTextW);
        drawCentredText($img, 12, $fontRegular, $lyricLine, $lyricsY, $greyLight, $W);
        $lyricsY += 22;
    }

    /* --- App branding (bottom centre) --- */
    drawBranding($img, $W, $H, $grey, $fontBold);
}

/* =========================================================================
 * RENDER — SONGBOOK-SPECIFIC IMAGE
 * ========================================================================= */
elseif ($mode === 'songbook') {
    $bookId = strtoupper($bookInfo['id'] ?? 'Misc');
    $accentRgb = $_ogToRgb($bookId);
    $bookAccent = imagecolorallocate($img, $accentRgb[0], $accentRgb[1], $accentRgb[2]);

    /* --- Songbook accent bar (left side) --- */
    imagefilledrectangle($img, 0, 0, 6, $H, $bookAccent);

    /* --- Large songbook abbreviation badge (centred, top area) --- */
    $badgeW = 140;
    $badgeH = 56;
    $badgeX = (int)(($W - $badgeW) / 2);
    $badgeY = 100;
    drawRoundedRect($img, $badgeX, $badgeY, $badgeX + $badgeW, $badgeY + $badgeH, 10, $bookAccent);

    /* Badge text — abbreviation */
    $abbr = $bookInfo['id'] ?? '';
    $abbrBbox = imagettfbbox(22, 0, $fontBold, $abbr);
    $abbrW = abs($abbrBbox[4] - $abbrBbox[0]);
    imagettftext($img, 22, 0, $badgeX + (int)(($badgeW - $abbrW) / 2), $badgeY + 40, $white, $fontBold, $abbr);

    /* --- Songbook full name --- */
    $bookName = $bookInfo['name'] ?? 'Songbook';
    $maxTextW = (int)($H - 60);
    $nameLines = wordWrapText($bookName, 28, $fontBold, $maxTextW, 2);
    $nameY = 220;
    foreach ($nameLines as $i => $line) {
        drawCentredText($img, 28, $fontBold, $line, $nameY + ($i * 38), $white, $W);
    }
    $nameBottom = $nameY + ((count($nameLines) - 1) * 38);

    /* --- Song count --- */
    $songCount = (int)($bookInfo['songCount'] ?? 0);
    $countText = number_format($songCount) . ' ' . ($songCount === 1 ? 'song' : 'songs');
    drawCentredText($img, 16, $fontRegular, $countText, $nameBottom + 45, $bookAccent, $W);

    /* --- Accent line --- */
    $lineY = $nameBottom + 75;
    imagefilledrectangle($img, ($W / 2) - 100, $lineY, ($W / 2) + 100, $lineY + 2, $bookAccent);

    /* --- Subtitle --- */
    drawCentredText($img, 14, $fontRegular, 'Browse hymns and worship songs', $lineY + 35, $grey, $W);

    /* --- App branding (bottom centre) --- */
    drawBranding($img, $W, $H, $grey, $fontBold);
}

/* =========================================================================
 * RENDER — SHARED SETLIST IMAGE
 * ========================================================================= */
elseif ($mode === 'setlist') {
    $setlistName = $setlistInfo['name'] ?? 'Shared Set List';
    $songs = $setlistInfo['songs'] ?? [];
    $songCount = count($songs);

    /* --- Purple accent bar (left side) for setlists --- */
    imagefilledrectangle($img, 0, 0, 6, $H, $accent);

    /* --- Setlist icon area (list icon placeholder) --- */
    $iconY = 65;
    /* Draw a simple list icon using rectangles */
    $iconCx = (int)($W / 2);
    for ($i = 0; $i < 3; $i++) {
        $dotY = $iconY + ($i * 16);
        /* Bullet dot */
        imagefilledellipse($img, $iconCx - 20, $dotY + 5, 6, 6, $accent);
        /* Line */
        imagefilledrectangle($img, $iconCx - 10, $dotY + 2, $iconCx + 30, $dotY + 8, $greyDark);
    }

    /* --- "SHARED SET LIST" label --- */
    drawCentredText($img, 11, $fontBold, 'SHARED SET LIST', 140, $accent, $W);

    /* --- Setlist name (large) --- */
    $maxTextW = (int)($H - 60);
    $nameLines = wordWrapText($setlistName, 28, $fontBold, $maxTextW, 2);
    $nameY = 200;
    foreach ($nameLines as $i => $line) {
        drawCentredText($img, 28, $fontBold, $line, $nameY + ($i * 38), $white, $W);
    }
    $nameBottom = $nameY + ((count($nameLines) - 1) * 38);

    /* --- Song count --- */
    $countText = number_format($songCount) . ' ' . ($songCount === 1 ? 'song' : 'songs');
    drawCentredText($img, 16, $fontRegular, $countText, $nameBottom + 45, $accent, $W);

    /* --- Accent line --- */
    $lineY = $nameBottom + 75;
    imagefilledrectangle($img, ($W / 2) - 100, $lineY, ($W / 2) + 100, $lineY + 2, $accent);

    /* --- Song titles preview (up to 5) --- */
    $previewY = $lineY + 30;
    $maxSongs = min(5, $songCount);
    /* #1840 §7.3 — the branded band occupies the bottom 84px (H-84..H); the
       floor tightens from H-70 to H-110 so a title line can never sit
       underneath it (unbranded mode is untouched — H-70, exactly as before
       this feature). */
    $previewFloor = ($setlistBrand !== null) ? $H - 110 : $H - 70;
    if ($maxSongs > 0 && isset($songData)) {
        for ($i = 0; $i < $maxSongs; $i++) {
            if ($previewY > $previewFloor) break; /* Leave room for the band / branding */
            $sid = $songs[$i] ?? '';
            if (!is_string($sid)) continue;

            /* Try to resolve the song title */
            $previewTitle = $sid;
            try {
                $resolved = $songData->getSongById($sid);
                if ($resolved) {
                    $previewTitle = ($i + 1) . '. ' . $resolved['title'];
                } elseif (function_exists('pdScopeRuleOn') && pdScopeRuleOn()) {
                    /* #2280 (O5) — a song this (anonymous) viewer may not see: neutral wording, not the id. */
                    $previewTitle = ($i + 1) . '. Song not available';
                } else {
                    $previewTitle = ($i + 1) . '. ' . $sid;
                }
            } catch (\Throwable $e) {
                /* Per-song resolution failure → fall back to the song
                   ID. Logged so a systemic outage (DB lost mid-loop)
                   leaves a trail rather than silently producing
                   ID-only previews. */
                error_log('[og-image] setlist preview getSongById(' . $sid . '): ' . $e->getMessage());
                $previewTitle = ($i + 1) . '. ' . $sid;
            }

            $previewTitle = truncateText($previewTitle, 12, $fontRegular, $maxTextW);
            drawCentredText($img, 12, $fontRegular, $previewTitle, $previewY, $greyLight, $W);
            $previewY += 22;
        }
        if ($songCount > $maxSongs) {
            $moreText = '+ ' . ($songCount - $maxSongs) . ' more';
            drawCentredText($img, 11, $fontRegular, $moreText, $previewY + 5, $greyDark, $W);
        }
    }

    /* --- #1840 §7.3 — branded band (Share Card Option B), or the plain
           App branding (bottom centre) when nothing resolved to brand. The
           credit replaces drawBranding() in branded mode — never two
           iHymns marks on the one card. --- */
    if ($setlistBrand !== null) {
        $bandY1 = $H - 84;
        $bandY2 = $H;
        $bandRgb = ihymnsOrgBrandColourRgb($setlistBrand['brandColor']);
        $bandColor = imagecolorallocate($img, $bandRgb[0], $bandRgb[1], $bandRgb[2]);
        imagefilledrectangle($img, 0, $bandY1, $W, $bandY2, $bandColor);

        /* Contrast: a pale brand colour still gets a readable name/credit —
           near-black on a light band, white on a dark one. */
        $bandFg = ihymnsOrgBrandColourIsLight($bandRgb)
            ? imagecolorallocate($img, 0x1e, 0x20, 0x30)
            : $white;

        $bandCenterY = (int)(($bandY1 + $bandY2) / 2);
        $bandLeftX   = (int)$safeLeft + 30; // inside the crop-safe zone

        /* "via iHymns" credit geometry — computed BEFORE the logo/org-name
           on the left so the org-NAME fallback (below) can be constrained
           to the space actually left over. A fixed "45% of $W" cap on the
           name text ignored the credit's own footprint and could run
           straight into it (caught by a rendering trial with a genuinely
           long org name — never assume a percentage-of-canvas budget when
           a SIBLING element on the same row has its own footprint). */
        $creditText = 'via iHymns';
        $creditBbox = imagettfbbox(12, 0, $fontBold, $creditText);
        $creditTextW = abs($creditBbox[4] - $creditBbox[0]);
        $creditIconSize = 20;
        $creditTextX = (int)$safeRight - 30 - $creditTextW;
        $creditIconX = $creditTextX - $creditIconSize - 8;

        if ($setlistBrand['logoBytes'] !== null) {
            /* Resample to max-height 56px, proportional, capped at
               max-width ~240px (never a distorted logo). */
            $logo = @imagecreatefromstring($setlistBrand['logoBytes']);
            if ($logo !== false) {
                $logoSrcW = imagesx($logo);
                $logoSrcH = imagesy($logo);
                if ($logoSrcW > 0 && $logoSrcH > 0) {
                    $maxLogoH = 56;
                    $maxLogoW = 240;
                    $targetH = $maxLogoH;
                    $targetW = (int)round($logoSrcW * ($targetH / $logoSrcH));
                    if ($targetW > $maxLogoW) {
                        $targetW = $maxLogoW;
                        $targetH = (int)round($logoSrcH * ($targetW / $logoSrcW));
                    }
                    $logoY = $bandCenterY - (int)round($targetH / 2);
                    /* imagealphablending()/imagesavealpha() are already set
                       true on $img at canvas creation (top of file) — the
                       resampled copy alpha-composites onto the band
                       correctly with no extra toggling here. */
                    imagecopyresampled($img, $logo, $bandLeftX, $logoY, 0, 0, $targetW, $targetH, $logoSrcW, $logoSrcH);
                }
            }
        } else {
            /* No PNG logo resolves (SVG-only org, or nothing dark-capable
               uploaded) -> the org NAME instead, in contrast text — still
               branded, never a broken/illegible mark. Width-capped to
               whatever space is left before the credit block (never the
               credit's own footprint, per the note above); a 60px floor
               keeps a pathologically narrow gap from truncating to nothing. */
            $availableNameW = max(60, $creditIconX - $bandLeftX - 20);
            $orgNameText = truncateText($setlistBrand['orgName'], 16, $fontBold, $availableNameW);
            imagettftext($img, 16, 0, $bandLeftX, $bandCenterY + 6, $bandFg, $fontBold, $orgNameText);
        }

        /* "via iHymns" credit — right side of the safe zone inside the band
           (geometry already computed above). */
        $creditIconPath = __DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'icon-512.png';
        if (file_exists($creditIconPath)) {
            $creditIcon = imagecreatefrompng($creditIconPath);
            if ($creditIcon) {
                imagecopyresampled($img, $creditIcon, $creditIconX, $bandCenterY - (int)($creditIconSize / 2), 0, 0, $creditIconSize, $creditIconSize, imagesx($creditIcon), imagesy($creditIcon));
            }
        }
        imagettftext($img, 12, 0, $creditTextX, $bandCenterY + 4, $bandFg, $fontBold, $creditText);
    } else {
        drawBranding($img, $W, $H, $grey, $fontBold);
    }
}

/* =========================================================================
 * RENDER — GENERIC BRANDING IMAGE
 * ========================================================================= */
else {
    /* Load and composite the app icon — centred in safe zone */
    $iconPath = __DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'icon-512.png';
    if (file_exists($iconPath)) {
        $icon = imagecreatefrompng($iconPath);
        if ($icon) {
            $iconSize = 200;
            $iconX = (int)(($W - $iconSize) / 2);
            $iconY = 100;
            imagecopyresampled(
                $img, $icon,
                $iconX, $iconY, 0, 0,
                $iconSize, $iconSize,
                imagesx($icon), imagesy($icon)
            );
        }
    }

    /* App name — large, centred below icon */
    drawCentredText($img, 36, $fontBold, 'iHymns', 365, $white, $W);

    /* Tagline */
    drawCentredText($img, 16, $fontRegular, 'Christian Hymns & Worship Songs', 405, $grey, $W);

    /* Accent line */
    imagefilledrectangle($img, ($W / 2) - 120, 430, ($W / 2) + 120, 433, $accent);

    /* Domain */
    drawCentredText($img, 13, $fontRegular, 'ihymns.app', 460, $greyLight, $W);
}

/* =========================================================================
 * OUTPUT
 * ========================================================================= */
imagepng($img);
