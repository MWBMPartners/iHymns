<?php

declare(strict_types=1);

/**
 * iHymns — Main Application Entry Point
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * This is the single-page application (SPA) shell for iHymns.
 * It renders the complete HTML document including:
 *   - Dynamic Open Graph meta tags for social sharing previews
 *   - Analytics integration with DNT (Do Not Track) support
 *   - Fixed top header bar with branding and search
 *   - PWA install banner (dismissible)
 *   - First-launch disclaimer/terms acceptance modal
 *   - Main content area (loaded dynamically via AJAX)
 *   - Fixed bottom footer with navigation and copyright
 *   - Script tags with CDN + local fallback loading
 *
 * CLEAN URLs:
 * All URLs are served without file extensions. The .htaccess
 * rewrites all paths to this file. The JavaScript router uses
 * the History API (pushState) for client-side navigation.
 *
 * SOCIAL SHARE PREVIEWS:
 * When a shared link is fetched by a social media crawler (Facebook,
 * Twitter, Slack, etc.), this file detects the URL path and renders
 * appropriate Open Graph / Twitter Card meta tags for rich previews.
 *
 * INTERNATIONALISATION:
 * Currently English only. The HTML lang attribute, text direction,
 * and UI strings are prepared for future multi-language support.
 */

/* =========================================================================
 * BOOTSTRAP — Load configuration and application metadata
 * ========================================================================= */

/* First: record this request (#2497). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'request_log_start.php';
requestLogStart('index');

/* On-demand debug mode (#TBD) — must come first so it catches errors
   anywhere downstream. Honoured only on Alpha/Beta when the page is
   loaded with both `?_debug=1` and `?_dev=1`; production ignores. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'debug_mode.php';
enableDebugModeIfRequested();

/* Remove HTML comments (developer notes) from everything this page sends.
   Whole-page buffer, so a comment can never be split between two chunks.
   See includes/html_comment_strip.php for what is left alone and why. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'html_comment_strip.php';
ob_start('ihymnsStripHtmlComments');

/* Themed error-page renderer — loaded BEFORE the bootstrap safety net below so
   it's available even if a later require fails. Self-contained, no deps. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'error_page.php';

/* =========================================================================
 * BOOTSTRAP SAFETY NET (#811)
 *
 * Catch any uncaught Throwable during request bootstrap and render a
 * friendly fallback page instead of a blank screen. Triggers when the
 * deployed code references schema (table / column) that the matching
 * migrate-*.php hasn't been applied for yet — typically the brief
 * window between a deploy landing and an admin running the migrations.
 *
 * Every site shows a general message and a reference; the error goes to the log
 * under that reference. Alpha / Beta also point admins at Setup database.
 *
 * Register before any DB-touching require (config.php pulls APP_CONFIG
 * but doesn't connect; SongData / channel_gate do).
 * ========================================================================= */
set_exception_handler(function (\Throwable $e): void {
    $rid = function_exists('activityLogRequestId') ? activityLogRequestId() : bin2hex(random_bytes(8));
    error_log('[index.php bootstrap rid=' . $rid . '] uncaught ' . get_class($e) . ': ' . $e->getMessage()
            . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    $GLOBALS['_ihymnsCrashAnswered'] = true;

    /* Pre-prod adds a setup link. */
    $serverPath = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    $isPreProd  = str_contains($serverPath, 'public_html_dev')
               || str_contains($serverPath, 'public_html_beta');

    $opts = [
        'title'      => 'iHymns is starting up',
        'message'    => 'The service is initialising. Please retry in a moment.',
        'code'       => '',
        'retryAfter' => 30,
        'actions'    => [['label' => 'Try again', 'href' => '/', 'primary' => true]],
    ];
    if ($isPreProd) {
        $opts['message']   = 'The service is initialising. Admins: open Setup database and apply any pending migrations.';
        $opts['actions'][] = ['label' => 'Setup database', 'href' => '/manage/setup-database'];
    }

    $opts['message'] .= ' Reference: ' . $rid;

    if (function_exists('renderErrorPage')) {
        renderErrorPage(503, $opts);          /* themed, theme-aware (no dark flash) */
    } else {
        /* error_page.php somehow unavailable — last-resort minimal fallback. */
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
            header('Retry-After: 30');
            header('Cache-Control: no-store');
        }
        echo '<!DOCTYPE html><title>iHymns</title><p style="font-family:system-ui;padding:2rem">'
           . 'iHymns is starting up. Please retry in a moment. Reference: ' . $rid . '</p>';
    }
});

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
/* #1676 — ihymns_bootstrap_icons_css_link(), the shared emitter for the bi-* font. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap_assets.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'infoAppVer.php';
/* #1906 — brand X-Powered-By as "iHymns/<version>" (our identity, never the PHP
   runtime version). Called here, at the top of the primary scanner-facing
   surface (the SPA catch-all answers every unmatched path), before any output. */
ihymns_emit_powered_by_header($app);
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'SongData.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log.php';
/* #1266 Phase 2 — pulls in USER_MARKUP_KINDS / USER_MARKUP_COLOURS, the ONE
   server-side allow-lists for the per-user song markup vocabulary, so the
   $iHymnsConfig block below can hand the SAME arrays to the client (rule
   #35 — one registry, never a second hand-typed JS copy). Lazy/cheap: like
   db_mysql.php above, requiring this opens no connection and defines no
   output. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'user_markup.php';
/* Mirror every uncaught \Throwable + PHP fatal into tblActivityLog so
   curators reading /manage/activity-log see every public-site error
   alongside admin events. Chains to the 503-emitting bootstrap
   safety net registered above. */
installGlobalActivityLogHandlers('index');

/* Channel gate (#407, reconnected in #2419 / D-133) — when an admin has switched
   invite-only on for this alpha or beta site, only global admins and members of a
   user group with that site ticked get past (see includes/channel_gate_sites.php).
   Off by default. This hides the WEB PAGES only; /api and the download files are
   not behind it. Never gates production
   or /api / /manage / static assets (those paths never hit index.php
   thanks to the root .htaccess). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'channel_gate.php';
enforceChannelGate($app["Application"]["Version"]["Development"]["Status"] ?? null);

/* System maintenance mode (WS-K #1021) — admin-toggled in
   /manage/configuration. When on, the public SPA serves a branded
   maintenance landing page (503 + Retry-After) to everyone. /manage/* is a
   separate entry point (not routed through index.php), so admins keep access
   to turn it off. A returning PWA user's service worker treats the 503 like a
   network error and serves the cached shell, preserving their offline-capable
   experience; the app shows a maintenance banner from ?action=app_status. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';
enforceMaintenanceForPublicSite();

/* Per-channel search-engine visibility (#2024/#2025) — an admin can switch
   a whole copy of the site (production/beta/alpha) off from search
   engines. When THIS channel is hidden, every response carries
   `X-Robots-Tag: noindex` (emitted now, alongside the other bootstrap
   gates, so it is set well before any other header/output point) and the
   SPA shell ALSO carries the matching <meta name="robots" content=
   "noindex"> further down in <head> (the one endpoint that gets BOTH forms
   — the meta tag survives a saved/proxied copy of the HTML). The flag is
   computed once here and reused by the <head> block below so the two can
   never disagree with each other. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'search_visibility.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'cross_site_sync.php'; /* #2143 — per-channel switch for the settings sync */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'profile_sync.php'; /* account/profile rewrite PR 2a — the new-account-behaviour switch + "table exists" check */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion_gate.php'; /* #2300 W10 — the "delete in 30 days" switch (accountDeletionActiveHere() fails closed) */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'device_signin_gate.php'; /* PR 3 H2 — the one-sign-in-per-device switch (deviceSigninActiveHere() loads its helpers only when ticked) */
$searchEngineHidden = !searchEngineVisibleHere();
searchVisibilityEmitNoindexHeader();

/* #947/#340 — the dormant CAPTCHA core, loaded before the CSP block below so
   captchaCspOrigins() can conditionally widen script-src/frame-src for the
   active provider ONLY when configured (byte-identical CSP when dormant). The
   origins come from the provider registry alone — no hostname literal appears
   in index.php (guard-enforced). Side-effect-free to require. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'captcha.php';

/* =========================================================================
 * APPLICATION METADATA — accessed directly via $app array
 * ========================================================================= */

/* Native app store IDs (#1403) — admin-editable via /manage/configuration
   ("Native app stores" card → tblAppSettings: native_app_ios /
   native_app_android / native_app_amazon), falling back to the
   APP_CONFIG['native_apps'] code-constant when the admin hasn't set a
   value (keeps a fresh/un-migrated install working). getAppSetting() is
   DB-safe (returns the default on any error), so this can never throw;
   ihymnsResolveNativeAppSetting() is the pure precedence function both
   this and tests/php/test-native-app-stores.php exercise. */
$nativeAppsFallback  = APP_CONFIG['native_apps'];
$nativeAppIosVal     = ihymnsResolveNativeAppSetting(getAppSetting('native_app_ios', ''), $nativeAppsFallback['ios'] ?? null);
$nativeAppAndroidVal = ihymnsResolveNativeAppSetting(getAppSetting('native_app_android', ''), $nativeAppsFallback['android'] ?? null);
$nativeAppAmazonVal  = ihymnsResolveNativeAppSetting(getAppSetting('native_app_amazon', ''), $nativeAppsFallback['amazon'] ?? null);

/* Verify native app availability (cached, 24h TTL) */
$iosApp     = verifyAppStoreApp('ios', $nativeAppIosVal);
$androidApp = verifyAppStoreApp('android', $nativeAppAndroidVal);
$amazonApp  = verifyAppStoreApp('amazon', $nativeAppAmazonVal);

/** Build the display version string per the owner display contract:
 *  "iHymns v<MAJOR.MINOR.PATCH> · build <commit-count>[ · Alpha|Beta]".
 *  The build number is ALWAYS labelled with the word "build" (never a bare
 *  .z / +z suffix); the channel suffix appears only off-production; the old
 *  raw 14-digit commit-date stamp is gone from the footer (it lives on,
 *  formatted, as Settings → About's "Date" row — see includes/pages/
 *  settings.php). Degrades gracefully on an un-injected local checkout
 *  (Build.Number NULL → no build segment).
 *  @see .claude/CLAUDE.md rule #46 (the full versioning contract) */
$versionDisplay = 'iHymns v' . $app["Application"]["Version"]["Number"];
if (!empty($app["Application"]["Version"]["Build"]["Number"])) {
    $versionDisplay .= ' · build ' . $app["Application"]["Version"]["Build"]["Number"];
}
if ($app["Application"]["Version"]["Development"]["Status"] !== null) {
    $versionDisplay .= ' · ' . $app["Application"]["Version"]["Development"]["Status"];
}

/** Per-deploy asset cache-buster: the marketing version above no longer
 *  changes on every deploy (only on a real feat/major/patch release), so
 *  the CSS `?v=` busters below (and the app.js bundle) fold in the
 *  injected build number (monotonic per commit — strictly fresher than the
 *  old commit-date stamp, and one shared mechanism instead of two) so
 *  every deploy still produces a fresh URL and .htaccess' max-age can
 *  never serve stale CSS/JS after a build-only deploy. Bare version on an
 *  un-injected local checkout — exactly the pre-split local behaviour.
 *  URL-only, not a display string, so the "always label with the word
 *  build" rule above does not apply here. */
$assetVersion = $app["Application"]["Version"]["Number"];
if (!empty($app["Application"]["Version"]["Build"]["Number"])) {
    $assetVersion .= '-' . $app["Application"]["Version"]["Build"]["Number"];
}

/**
 * Environment-badge colour (#1583).
 * ELI5: Alpha's badge stays yellow; Beta's badge is now blue, so the two
 * pre-production channels are told apart at a glance instead of both
 * wearing the same "caution" colour.
 * DETAIL: `Development.Status` (set in includes/infoAppVer.php from the
 * deploy-time SFTP path / `.env-channel` fallback) is one of exactly
 * `'Alpha' | 'Beta' | null` — see that file's `match(true)` arms — so a
 * simple two-way branch is exhaustive; `null` never reaches this line
 * because the badge markup below is itself wrapped in `if (Status)`.
 * Bootstrap 5.3 theme-aware utility classes only (no bespoke CSS), same
 * convention as the existing `bg-warning text-dark`.
 * https://getbootstrap.com/docs/5.3/utilities/colors/
 */
$envBadgeClass = ($app["Application"]["Version"]["Development"]["Status"] === 'Beta')
    ? 'bg-info text-dark'
    : 'bg-warning text-dark';

/** Library configuration shorthand */
$libs = APP_CONFIG['libraries'];

/** Internationalisation settings */
$locale = APP_CONFIG['i18n']['default_locale'];
$textDir = APP_CONFIG['i18n']['text_direction'];

/* =========================================================================
 * CONTENT SECURITY POLICY (CSP) — #117
 *
 * Generate a per-request nonce for inline scripts and send a strict CSP
 * header. This is the primary defence against XSS exploitation.
 * ========================================================================= */

$cspNonce = base64_encode(random_bytes(16));

$cspMatomoUrl = '';
if (!empty(APP_CONFIG['analytics']['matomo_url'])) {
    $cspMatomoUrl = ' ' . rtrim(APP_CONFIG['analytics']['matomo_url'], '/');
}

/* #947/#340 — widen script-src/frame-src/connect-src for the ACTIVE CAPTCHA
   provider only when configured (the same conditional-append shape as
   $cspMatomoUrl above). All THREE strings are '' when dormant, so the CSP
   header is byte-identical to today on every unconfigured install. Origins come
   from the provider registry (captchaCspOrigins()) — index.php never names a
   captcha hostname (guard §6.2).

   THE THIRD (connect-src) IS A MECHANISM, NOT A BELIEF. The original design
   appended only two directives, on the reading that a widget's own network
   traffic happens inside the provider's iframe and is therefore governed by
   that frame's CSP rather than ours. That reading was never verified against a
   live widget, and it is contradicted outright by hCaptcha's published CSP
   guidance. The failure it risks is the nastiest shape available here: a
   blocked XHR means the widget never mints a token, so every gated form refuses
   every real user — indistinguishable, from the outside, from the provider
   outage the grace window now exists to survive, and diagnosable only from a
   browser console nobody is watching. So each registry entry declares its own
   connect-src origins and this file consumes whatever they are. Every origin
   currently declared is one the same entry already trusts for script-src, so
   this widens nothing an active provider had not already been granted.
   (See .claude/captcha-native-and-outage-plan.md §0-2 / §3.4-F. Confirming the
   real per-provider requirement with DevTools once live keys exist is a
   required activation-runbook step; correcting it is then a registry-data edit,
   not a hunt through this file.) */
$cspCaptchaScript  = '';
$cspCaptchaFrame   = '';
$cspCaptchaConnect = '';
$captchaCsp = captchaCspOrigins();
if (!empty($captchaCsp['script'])) {
    $cspCaptchaScript = ' ' . implode(' ', $captchaCsp['script']);
}
if (!empty($captchaCsp['frame'])) {
    $cspCaptchaFrame = ' ' . implode(' ', $captchaCsp['frame']);
}
if (!empty($captchaCsp['connect'])) {
    $cspCaptchaConnect = ' ' . implode(' ', $captchaCsp['connect']);
}

$cspDirectives = [
    "default-src 'self'",
    /* appleid.cdn-apple.com serves the "Sign in with Apple JS" SDK for web SIWA (#1470 W2,
       #1484). The popup is a window.open to appleid.apple.com (not an iframe → no frame-src),
       and the token exchange is server-side (no connect-src needed). Harmless while web SIWA
       is dormant; required the moment an admin enables it. */
    "script-src 'self' 'nonce-{$cspNonce}' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://www.googletagmanager.com https://plausible.io https://www.clarity.ms https://cdn.usefathom.com https://appleid.cdn-apple.com{$cspMatomoUrl}{$cspCaptchaScript}",
    "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com",
    "img-src 'self' data: https:",
    /* #1906 — no plugin content exists anywhere in the app (grep: zero real
       <object>/<embed>/<applet>). default-src 'self' already implied this; the
       explicit 'none' is the strict, self-documenting form that blocks the
       legacy plugin XSS vector. (base-uri/form-action/frame-ancestors are
       already set below; style-src 'unsafe-inline' is retained deliberately —
       inline styles are pervasive across fragments + JS + Bootstrap runtime, and
       CSP nonces/hashes don't cover the style ATTRIBUTE.) */
    "object-src 'none'",
    "font-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com",
    "connect-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://www.google-analytics.com https://plausible.io https://www.clarity.ms https://*.usefathom.com{$cspMatomoUrl}{$cspCaptchaConnect}",
    "frame-src 'self'{$cspCaptchaFrame}",   /* #2143: the hidden settings frame (and its *.ihymns.app allowance) is gone; only the CAPTCHA frame remains */
    "worker-src 'self' https://cdn.jsdelivr.net blob:",
    "manifest-src 'self'",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'self'",
    "upgrade-insecure-requests",
];

header("Content-Security-Policy: " . implode('; ', $cspDirectives));

/* #1206 — declare the page's primary (UI) language. The actual content languages
   on a song page are carried per-component via lang/dir tags (#858/#1205); this
   header + <html lang> stay the UI language by design. */
header('Content-Language: ' . $locale);

/* #2613 (D-266) — a page opened while following a church's service says whether it may be kept on the device. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'room_keep.php';
roomKeepSend(roomKeepSignedInUserId());

/* =========================================================================
 * OPEN GRAPH META TAGS — Dynamic per-page social sharing previews
 *
 * When a social media platform or messaging app fetches a shared URL,
 * it reads these meta tags to generate a rich preview (title, description,
 * image). We detect the current URL path and customise the tags accordingly.
 *
 * Supported share URL formats:
 *   /song/CP-0001    → Song-specific preview with title and songbook
 *   /songbook/CP     → Songbook-specific preview with name and count
 *   /                → Generic app preview
 *
 * Note: In future iterations (v2+), additional permalink formats may be
 * supported (e.g., /s/CP-0001 for short links).
 * ========================================================================= */

$requestPath = getRequestPath();
$canonicalUrl = getCanonicalUrl();

/* Default OG values (used for generic pages) */
/* $ogTitle / $ogDescription hold PLAIN text. They are escaped once, where
   they are printed into the <head> below. Escaping them here as well made
   share previews show "I&#039;ll Fly Away" instead of "I'll Fly Away". */
$ogTitle       = $app["Application"]["Name"] . ' — Christian Hymns & Worship Songs';
$ogNoindex     = false; /* set for personal pages (favourites, settings…) below */
$ogDescription = $app["Application"]["Description"]["Synopsis"];
$ogType        = 'website';
$ogImage       = getCanonicalUrl('/og-image');
$ogImageAlt    = $app["Application"]["Name"] . ' logo';

/* JSON-LD structured data — built during OG detection, rendered in <head> */
$jsonLdScripts   = [];
$breadcrumbItems = [];
$pageType        = 'home'; /* 'home', 'song', 'songbook', or 'other' */

/* #1206 — hreflang alternates for a song's translation cluster. Filled in the
   song route below (empty for every other page); emitted in <head>. */
$hreflangLinks    = [];
$hreflangSongLang = '';

/* Detect specific page routes for customised OG tags */
try {
    $songData = new SongData();

    /* Song page: /song/CP-0001 OR /song/<PublicId> (#1343-B — widen-only; getSongById resolves either). */
    if (preg_match('#^/song/([A-Za-z0-9_-]{1,32})$#', $requestPath, $matches)) {
        $ogSong = $songData->getSongById($matches[1]);
        if ($ogSong === null) {
            /* Unknown song: answer with an honest status so search engines and
               link checkers don't treat it as a real page. A merged or renamed
               song is still a working link (the page forwards the visitor), so
               it keeps 200; a removed one is "gone" (410), anything else 404.
               Same redirect lookup the song page itself uses. */
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'song_redirects.php';
            $_ogRd = songRedirectResolve(getDbMysqli(), (string)$matches[1]);
            if (!$_ogRd['redirected']) {
                http_response_code(!empty($_ogRd['tombstone']) ? 410 : 404);
            }
        }
        if ($ogSong !== null) {
            $pageType = 'song';

            /* #1343-B — canonical/og:url is the opaque PublicId permalink (the
               stable form), even when a crawler hit a legacy /song/<SongId>. */
            if (!empty($ogSong['publicId'])) {
                $canonicalUrl = getCanonicalUrl('/song/' . rawurlencode((string)$ogSong['publicId']));
            }

            /* #1206 — translation-cluster hreflang alternates (SEO: marks these
               as language variants of one work). Only when the song has
               other-language versions. Self + each alternate (+ x-default in the
               head). Shares SongData::getSongTranslations() with the picker. */
            $hreflangSongLang = trim((string)($ogSong['language'] ?? ''));
            /* #2132 — `und` ("language not known") is not a language a search
               engine can act on, so it never becomes an hreflang value; nor,
               since the #2137 review, do `mul`, `zxx`, private-use tags or a
               malformed value — the same test as the song page's picker. */
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'media_language.php';
            if (!mediaLanguageIsOrdinaryLanguage($hreflangSongLang)) { $hreflangSongLang = ''; }
            $_cluster = $songData->getSongTranslations($matches[1]);
            if (!empty($_cluster)) {
                $_seen = [];
                if ($hreflangSongLang !== '') {
                    $hreflangLinks[$hreflangSongLang] = $canonicalUrl;   // self
                    $_seen[strtolower($hreflangSongLang)] = true;
                }
                foreach ($_cluster as $_c) {
                    $_lang = trim((string)($_c['target_language'] ?? ''));
                    $_sid  = (string)($_c['song_id'] ?? '');
                    if (!mediaLanguageIsOrdinaryLanguage($_lang) || $_sid === '' || isset($_seen[strtolower($_lang)])) { continue; }
                    $hreflangLinks[$_lang] = getCanonicalUrl('/song/' . rawurlencode($_sid));
                    $_seen[strtolower($_lang)] = true;
                }
            }
            /* #85 — a song with no number must NOT read "#0" in the share title:
               (int)null === 0, so only append "#N" when there is a real number. */
            $_ogNum  = (int)($ogSong['number'] ?? 0);
            /* Same shape and capitalisation as the song page's own tab title
               (includes/pages/song.php, $songDocTitle), so the title doesn't
               change once the page has loaded; no " — " when there is no
               songbook name. */
            $_ogBook = (string)($ogSong['songbookName'] ?? '');
            $ogTitle = toTitleCase((string)$ogSong['title'])
                     . ($_ogBook !== '' ? ' — ' . $_ogBook : '')
                     . ($_ogNum > 0 ? ' #' . $_ogNum : '');
            $ogDescription = 'View lyrics for "' . $ogSong['title']
                           . '" from ' . $ogSong['songbookName']
                           . ' on ' . $app["Application"]["Name"];
            if (!empty($ogSong['writers'])) {
                $ogDescription .= '. Written by ' . implode(', ', $ogSong['writers']);
            }
            /* Add first verse snippet for richer previews (#123) */
            /* The head is public (crawlers, shared links), so the words are quoted only when a signed-out
               visitor could read them; includes/public_preview.php asks the gating cores (fails closed). */
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_preview.php';
            $firstLines = songPublicPreviewLines($ogSong, 2);
            if ($firstLines !== []) {
                $ogDescription .= '. "' . implode(' / ', $firstLines) . '..."';
            }
            $ogType = 'article';
            $ogImage = getCanonicalUrl('/og-image?song=' . urlencode($matches[1]));
            $ogImageAlt = 'Preview of "' . $ogSong['title'] . '" from ' . $ogSong['songbookName'];

            /* JSON-LD: MusicComposition. #858 — inLanguage is the
               union of the song's primary language and every per-
               component override, so a Spanish-chorus / English-verse
               medley is correctly indexed as multilingual.
               #2132 — when the song's language is not known (empty or
               `und`), inLanguage is LEFT OUT. It used to fall back to the
               page's interface language ($locale), which told search engines
               a guess as if it were fact — an English label on a Zulu hymn
               (policy LANG-003 / TEXT-070: export the tag that was stored,
               never a stand-in). `und` sections are skipped for the same
               reason. */
            $jsonLdLanguages = [];
            $_songLang = trim((string)($ogSong['language'] ?? ''));
            if ($_songLang !== '' && strtolower($_songLang) !== 'und') {
                $jsonLdLanguages[] = $_songLang;
            }
            foreach (($ogSong['components'] ?? []) as $cmp) {
                $cl = trim((string)($cmp['language'] ?? ''));
                if ($cl !== '' && strtolower($cl) !== 'und' && !in_array($cl, $jsonLdLanguages, true)) {
                    $jsonLdLanguages[] = $cl;
                }
            }
            $musicComposition = [
                '@context' => 'https://schema.org',
                '@type'    => 'MusicComposition',
                'name'     => $ogSong['title'],
            ];
            /* inLanguage: single-value when only one language; array when the
               song carries per-component overrides. Both shapes are valid
               schema.org per the Web Schemas recommendation.
               #2132 — only when a language is actually known (see above). */
            if ($jsonLdLanguages !== []) {
                $musicComposition['inLanguage'] = count($jsonLdLanguages) > 1
                    ? $jsonLdLanguages
                    : $jsonLdLanguages[0];
            }
            /* #832 — alternateName for SEO. Search engines pick this up
               so a query for the original title / common misspelling /
               vernacular name still surfaces this song. Empty array on
               pre-migration deployments — key omitted in that case so
               the JSON-LD stays clean. */
            if (!empty($ogSong['alternativeTitles'])) {
                $musicComposition['alternateName'] = array_values(array_map(
                    static fn(array $a): string => (string)($a['title'] ?? ''),
                    array_filter(
                        $ogSong['alternativeTitles'],
                        static fn($a) => is_array($a) && !empty($a['title'])
                    )
                ));
            }
            /* #833 — sameAs for SEO. Search engines pick up the
               external-link URLs as authority signals; e.g. a
               linked Hymnary.org page reinforces the song identity. */
            if (!empty($ogSong['links']) && is_array($ogSong['links'])) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
                /* Only web addresses are offered to search engines. */
                $sameAs = array_values(array_filter(array_map(
                    static fn($l) => is_array($l) ? trim((string)($l['url'] ?? '')) : '',
                    $ogSong['links']
                ), static fn(string $u): bool => externalLinkRowUsable(1, $u)));
                if (!empty($sameAs)) {
                    $musicComposition['sameAs'] = $sameAs;
                }
            }
            if (!empty($ogSong['composers'])) {
                $musicComposition['composer'] = array_map(
                    fn($name) => ['@type' => 'Person', 'name' => $name],
                    $ogSong['composers']
                );
            }
            if (!empty($ogSong['writers'])) {
                $musicComposition['lyricist'] = array_map(
                    fn($name) => ['@type' => 'Person', 'name' => $name],
                    $ogSong['writers']
                );
            }
            if (!empty($ogSong['songbookName'])) {
                $musicComposition['isPartOf'] = [
                    '@type' => 'MusicAlbum',
                    'name'  => $ogSong['songbookName'],
                ];
            }
            /* #1750 — the five #1741 P1 song-identity fields, each gated on
               non-empty. ELI5: teaches search engines the subtitle,
               disambiguation, first-published year and copyright holder of
               a hymn, the same way the header/footer now show them to a
               human reader. DETAILED: $ogSong comes straight from
               getSongById() (SongData::_fetchSongRow()), so §1's
               always-present shape-blind keys land here automatically —
               no separate query needed. This array is emitted later by the
               shell's existing nonce'd <script type="application/ld+json">
               loop (no new <script>, no CSP concern — rule #30 n/a, this
               is the shell, not a shared-cache fragment). */
            if (!empty($ogSong['subtitle'])) {
                $musicComposition['alternativeHeadline'] = (string)$ogSong['subtitle'];
            }
            if (!empty($ogSong['disambiguation'])) {
                $musicComposition['disambiguatingDescription'] = (string)$ogSong['disambiguation'];
            }
            if (!empty($ogSong['firstPublishedYear'])) {
                /* Year-precision ISO-8601 is valid schema.org Date. */
                $musicComposition['datePublished'] = (string)(int)$ogSong['firstPublishedYear'];
            }
            if (!empty($ogSong['copyrightHolder'])) {
                $musicComposition['copyrightHolder'] = ['@type' => 'Organization', 'name' => (string)$ogSong['copyrightHolder']];
            }
            if (!empty($ogSong['copyrightYears']) && preg_match('/^\d{4}$/', trim((string)$ogSong['copyrightYears']))) {
                /* schema.org copyrightYear is a Number — emit ONLY when the
                   free-text field is a single plain year; multi-year strings
                   ("1978, 1987") fold into copyrightNotice below instead. */
                $musicComposition['copyrightYear'] = (int)trim((string)$ogSong['copyrightYears']);
            }
            $ldCopyright = trim(trim((string)($ogSong['copyrightYears'] ?? '')) . ' ' . trim((string)($ogSong['copyrightHolder'] ?? '')));
            if ($ldCopyright === '') { $ldCopyright = trim((string)($ogSong['copyright'] ?? '')); }
            if ($ldCopyright !== '') {
                $musicComposition['copyrightNotice'] = '© ' . $ldCopyright;
            }
            $jsonLdScripts[] = $musicComposition;

            /* Breadcrumb: Home > Songbooks > Songbook Name > #N */
            $songbookId = $ogSong['songbook'] ?? '';
            $breadcrumbItems = [
                ['name' => 'Home',      'url' => getCanonicalUrl('/')],
                ['name' => 'Songbooks', 'url' => getCanonicalUrl('/songbooks')],
                ['name' => $ogSong['songbookName'], 'url' => getCanonicalUrl('/songbook/' . $songbookId)],
                /* #85 — leaf crumb: the song number, or its title when it has none (never "#0"). */
                ['name' => ((int)($ogSong['number'] ?? 0) > 0 ? '#' . (int)$ogSong['number'] : (string)($ogSong['title'] ?? '')), 'url' => $canonicalUrl],
            ];
        }
    }
    /* Songbook page: /songbook/CP */
    elseif (preg_match('#^/songbook/([A-Za-z0-9]{1,10})$#', $requestPath, $matches)) {
        /* Abbreviations may contain digits (letters and digits, up to 10). */
        $ogBook = $songData->getSongbook($matches[1], true); /* #2410 */
        if ($ogBook === null) {
            http_response_code(404); /* unknown songbook — see the song branch above */
        }
        if ($ogBook !== null) {
            $pageType = 'songbook';
            $ogTitle = $ogBook['name'] . ' — ' . $app["Application"]["Name"];
            $ogDescription = 'Browse ' . number_format($ogBook['songCount'])
                           . ((int)$ogBook['songCount'] === 1 ? ' song' : ' songs')
                           . ' from ' . $ogBook['name'] . ' on ' . $app["Application"]["Name"];
            /* #832 — append "Also known as: …" to social previews when
               alt names are present, so a Twitter/Facebook share card
               surfaces vernacular names too. Capped at 3 alts to keep
               the OG description from blowing past the ~200 char
               threshold platforms truncate at. */
            if (!empty($ogBook['alternativeNames'])) {
                $altSlice = array_slice($ogBook['alternativeNames'], 0, 3);
                $altText  = implode(', ', array_map(
                    static fn(array $a): string => (string)($a['title'] ?? ''),
                    $altSlice
                ));
                if ($altText !== '') {
                    $ogDescription .= '. Also known as: ' . $altText;
                }
            }
            $ogImage = getCanonicalUrl('/og-image?songbook=' . urlencode($matches[1]));
            $ogImageAlt = $ogBook['name'] . ' songbook on ' . $app["Application"]["Name"];

            /* Breadcrumb: Home > Songbooks > Songbook Name */
            $breadcrumbItems = [
                ['name' => 'Home',      'url' => getCanonicalUrl('/')],
                ['name' => 'Songbooks', 'url' => getCanonicalUrl('/songbooks')],
                ['name' => $ogBook['name'], 'url' => $canonicalUrl],
            ];

            /* JSON-LD: MusicAlbum (#832 — alternateName, #833 — sameAs for SEO). */
            $musicAlbum = [
                '@context'  => 'https://schema.org',
                '@type'     => 'MusicAlbum',
                'name'      => $ogBook['name'],
                'numTracks' => (int)($ogBook['songCount'] ?? 0),
            ];
            if (!empty($ogBook['alternativeNames'])) {
                $musicAlbum['alternateName'] = array_values(array_map(
                    static fn(array $a): string => (string)($a['title'] ?? ''),
                    array_filter(
                        $ogBook['alternativeNames'],
                        static fn($a) => is_array($a) && !empty($a['title'])
                    )
                ));
            }
            if (!empty($ogBook['links']) && is_array($ogBook['links'])) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
                /* Only web addresses are offered to search engines. */
                $albumSameAs = array_values(array_filter(array_map(
                    static fn($l) => is_array($l) ? trim((string)($l['url'] ?? '')) : '',
                    $ogBook['links']
                ), static fn(string $u): bool => externalLinkRowUsable(1, $u)));
                if (!empty($albumSameAs)) {
                    $musicAlbum['sameAs'] = $albumSameAs;
                }
            }
            $jsonLdScripts[] = $musicAlbum;
        }
    }
    /* #1741 P4a-3 (owner decision D4) — /writer/<name-slug> is retired in favour
       of /musician/<registry-slug>. A resolvable slug gets a REAL 301 (mirrors
       the /people|/person 301 below) so crawlers + old external links converge
       on one canonical URL. An unresolvable slug falls through to the SPA shell
       — the fragment renders the name-based fallback, so no /writer/ URL that
       used to answer ever dies (rule #33). NOTE the pattern: ([^/]+) +
       rawurldecode, NOT the person branch's [a-z0-9\-]+ — historic writer slugs
       carry dots and percent-encoded bytes (sitemap fold, pre-D4).
       @link .claude/catalogue-1741-P4a3-plan.md §1.1 leg A / §2 A1-A2/A11-A12 */
    elseif (preg_match('#^/writer/([^/]+)$#', $requestPath, $matches)) {
        $pageType = 'other';
        try {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'musician_helpers.php';
            $writerResolved = musicianResolveLegacySlugDb(getDbMysqli(), rawurldecode($matches[1]));
        } catch (\Throwable $_e) {
            $writerResolved = null;   /* fail-open: serve the shell, never a 500 */
        }
        if ($writerResolved !== null) {
            header('Location: ' . getCanonicalUrl('/musician/' . rawurlencode($writerResolved)), true, 301);
            exit;
        }
    }
    /* #1741 P2-B — /people/<slug> and /person/<slug> are LEGACY path
       prefixes; the canonical route is now /musician/<slug>. Issue a real
       301 for any non-fragment (i.e. a genuine top-level HTTP request —
       this file is never reached by the SPA's internal `/api?page=...`
       fragment fetches, only by a fresh navigation / crawler / shared
       link) load of either old prefix, so search engines converge on ONE
       indexed URL and a stale bookmark/shared-link still lands on real
       content. This upgrades the #1453 soft "advertise one spelling via
       <link rel=canonical>" approach (which served both spellings 200
       with the plural form merely PREFERRED) to an actual redirect — the
       client-side SPA router (`js/modules/router.js`) still accepts all
       three prefixes for same-document navigation, which never re-hits
       this file. Kept as its own preg_match (not folded into the
       /musician/ match below) so the redirect is unconditional and
       doesn't need a DB round-trip just to bounce the request onward. */
    elseif (preg_match('#^/(?:people|person)/([a-z0-9\-]+)$#', $requestPath, $matches)) {
        header('Location: ' . getCanonicalUrl('/musician/' . rawurlencode($matches[1])), true, 301);
        exit;
    }
    /* Musician page: /musician/<slug> (#833 — sameAs JSON-LD; renamed
       from the Credit-Person "Person page" by #1741 P2-B). The Apple
       app's AASA + Universal Links claim BOTH the legacy `/person/*`
       component (kept indefinitely — shipped client contract,
       `.well-known/apple-app-site-association.php`) and the new
       canonical `/musician/*`. */
    elseif (preg_match('#^/musician/([a-z0-9\-]+)$#', $requestPath, $matches)) {
        $pageType = 'other';
        $personSlug = $matches[1];
        /* #1754 — ELI5: before we look this slug up, first ask "is there a
           MORE canonical spelling of this slug?" — so a crawler hitting a
           name-slug or alias URL (e.g. /musician/fanny-crosby when the
           registry slug is frances-jane-van-alstyne, or any song.php-emitted
           credit-name slug) still gets real JSON-LD instead of none.
           DETAILED / WHY: resolve name-slug / legacy-slug input through the
           ONE ladder (rule #22) BEFORE the exact lookup below. Fail-open: a
           null answer leaves the slug as arrived and the branch behaves
           exactly as pre-#1754. No rawurldecode needed — this route's
           charset is [a-z0-9-] (unlike /writer/'s, :484). NOTE $canonicalUrl
           is recomputed AFTER resolution so <link rel=canonical> / og:url
           agree with the fragment's data-musician-canonical marker — both
           now derive from the same resolver (rule #35). No 301 here
           (deliberate — leg C of the P4a-3 design: /musician/ soft-
           canonicalises via the fragment's data-musician-canonical +
           history.replaceState; only /writer/ hard-301s, :484). The
           driver itself never throws (musician_helpers.php:1103-1105); the
           try/catch below guards getDbMysqli() only.
           @see #1754 */
        try {
            if (!function_exists('musicianResolveLegacySlugDb')) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'musician_helpers.php';
            }
            $musicianResolved = musicianResolveLegacySlugDb(getDbMysqli(), $personSlug);
            if ($musicianResolved !== null) { $personSlug = $musicianResolved; }
        } catch (\Throwable $_e) { /* getDbMysqli() outage — serve the shell, never a 500 */ }
        $canonicalUrl = getCanonicalUrl('/musician/' . rawurlencode($personSlug));
        try {
            $personDb = getDbMysqli();
            $stmt = $personDb->prepare(
                'SELECT Id, Name, Slug FROM tblMusicians WHERE Slug = ? LIMIT 1'
            );
            $stmt->bind_param('s', $personSlug);
            $stmt->execute();
            $personRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($personRow) {
                $ogTitle       = (string)$personRow['Name'] . ' — ' . $app["Application"]["Name"];
                $ogDescription = 'Hymns and worship songs by ' . (string)$personRow['Name']
                               . ' on ' . $app["Application"]["Name"] . '.';
                $personJsonLd = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'Person',
                    'name'     => (string)$personRow['Name'],
                ];
                /* Check both new and legacy link tables — same fallback
                   as the public page. */
                $personLinks = [];
                $r = $personDb->query(
                    "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblMusicianExternalLinks' LIMIT 1"
                );
                $hasNewPersonLinks = $r && $r->fetch_row() !== null;
                if ($r) $r->close();
                if ($hasNewPersonLinks) {
                    $stmt = $personDb->prepare(
                        'SELECT Url FROM tblMusicianExternalLinks WHERE MusicianId = ?'
                    );
                    $pid = (int)$personRow['Id'];
                    $stmt->bind_param('i', $pid);
                    $stmt->execute();
                    $personLinks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stmt->close();
                }
                if (empty($personLinks)) {
                    try {
                        $stmt = $personDb->prepare(
                            'SELECT Url FROM tblMusicianLinks WHERE MusicianId = ?'
                        );
                        $pid = (int)$personRow['Id'];
                        $stmt->bind_param('i', $pid);
                        $stmt->execute();
                        $personLinks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                        $stmt->close();
                    } catch (\Throwable $_e) { /* legacy table missing */ }
                }
                if (!empty($personLinks)) {
                    require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
                    /* Only web addresses are offered to search engines. */
                    $personSameAs = array_values(array_filter(array_map(
                        static fn($l) => trim((string)($l['Url'] ?? $l['url'] ?? '')),
                        $personLinks
                    ), static fn(string $u): bool => externalLinkRowUsable(1, $u)));
                    if (!empty($personSameAs)) {
                        $personJsonLd['sameAs'] = $personSameAs;
                    }
                }
                $jsonLdScripts[] = $personJsonLd;
            }
        } catch (\Throwable $_e) { /* table missing — no JSON-LD */ }
    }
    /* Work page: /work/<slug> (#840 — sameAs JSON-LD + breadcrumb) */
    elseif (preg_match('#^/work/([a-z0-9\-]+)$#', $requestPath, $matches)) {
        $pageType = 'other';
        $workSlug = $matches[1];
        try {
            $workDb = getDbMysqli();
            /* Probe tblWorks; pre-migration deployments skip silently. */
            $r = $workDb->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblWorks' LIMIT 1"
            );
            $hasWorksTable = $r && $r->fetch_row() !== null;
            if ($r) $r->close();
            if ($hasWorksTable) {
                $stmt = $workDb->prepare(
                    'SELECT Id, Title, Slug, Iswc FROM tblWorks WHERE Slug = ? LIMIT 1'
                );
                $stmt->bind_param('s', $workSlug);
                $stmt->execute();
                $workRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($workRow) {
                    $ogTitle       = (string)$workRow['Title'] . ' — Work — ' . $app["Application"]["Name"];
                    $ogDescription = 'Work record on ' . $app["Application"]["Name"]
                                   . (!empty($workRow['Iswc']) ? ' — ISWC ' . (string)$workRow['Iswc'] : '');
                    $breadcrumbItems = [
                        ['name' => 'Home',  'url' => getCanonicalUrl('/')],
                        ['name' => 'Works', 'url' => getCanonicalUrl('/works')],
                        ['name' => (string)$workRow['Title'], 'url' => $canonicalUrl],
                    ];
                    $workJsonLd = [
                        '@context' => 'https://schema.org',
                        '@type'    => 'MusicComposition',
                        'name'     => (string)$workRow['Title'],
                    ];
                    if (!empty($workRow['Iswc'])) {
                        $workJsonLd['iswcCode'] = (string)$workRow['Iswc'];
                    }
                    $hasWorkLinks = false;
                    $r2 = $workDb->query(
                        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblWorkExternalLinks' LIMIT 1"
                    );
                    $hasWorkLinks = $r2 && $r2->fetch_row() !== null;
                    if ($r2) $r2->close();
                    if ($hasWorkLinks) {
                        $stmt = $workDb->prepare(
                            'SELECT Url FROM tblWorkExternalLinks WHERE WorkId = ?'
                        );
                        $wid = (int)$workRow['Id'];
                        $stmt->bind_param('i', $wid);
                        $stmt->execute();
                        $linkRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                        $stmt->close();
                        require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
                        /* Only web addresses are offered to search engines. */
                        $sameAs = array_values(array_filter(array_map(
                            static fn($l) => trim((string)($l['Url'] ?? '')),
                            $linkRows
                        ), static fn(string $u): bool => externalLinkRowUsable(1, $u)));
                        if (!empty($sameAs)) {
                            $workJsonLd['sameAs'] = $sameAs;
                        }
                    }
                    $jsonLdScripts[] = $workJsonLd;
                }
            }
        } catch (\Throwable $_e) { /* schema missing — no JSON-LD */ }
    }
    /* Shared setlist page: /setlist/shared/abc123 — #1791 widened the id class
       from `[a-f0-9]+` to the shared-fold grammar `[A-Za-z0-9_-]{6,64}` (legacy
       8-hex AND base64url capability tokens; the authoritative fold is
       sharedSetlistSafeShareId(), which resolveWire re-validates below). */
    elseif (preg_match('#^/setlist/shared/([A-Za-z0-9_-]{6,64})$#', $requestPath, $matches)) {
        $pageType = 'other';
        $shareId = $matches[1];
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'SharedSetlist.php';
        /* #1380 / FIX 5 — resolve through the SHARED live-vs-snapshot resolver so the
           OG/meta tags reflect the owner's CURRENT setlist (name + count) on a live
           share, not the frozen snapshot. `unavailable` (a live link the owner has
           since deleted) and null (no such share) both leave the static defaults in
           place — there's no live preview to advertise for a no-longer-shared link. */
        $shareData = sharedSetlistResolveWire(getDbMysqli(), $shareId);
        if (is_array($shareData) && empty($shareData['unavailable'])) {
            $setlistName = $shareData['name'] ?? 'Shared Set List';
            $setlistSongCount = count($shareData['songs'] ?? []);
            $ogTitle = $setlistName . ' — Shared Set List — ' . $app["Application"]["Name"];
            $ogDescription = 'A curated set list with ' . $setlistSongCount
                           . ' ' . ($setlistSongCount === 1 ? 'song' : 'songs')
                           . ' on ' . $app["Application"]["Name"];
            $ogImage = getCanonicalUrl('/og-image?setlist=' . urlencode($shareId));
            $ogImageAlt = 'Set list "' . $setlistName . '" on ' . $app["Application"]["Name"];
        }

        /* Breadcrumb: Home > Set Lists > Shared */
        $breadcrumbItems = [
            ['name' => 'Home',     'url' => getCanonicalUrl('/')],
            ['name' => 'Set List', 'url' => getCanonicalUrl('/setlist')],
            ['name' => 'Shared',   'url' => $canonicalUrl],
        ];
    }
    /* #1148 — the /themes A–Z index. Static OG (no DB read). */
    elseif ($requestPath === '/themes') {
        $pageType = 'other';
        $ogTitle = 'Browse songs by theme — ' . $app["Application"]["Name"];
        $ogDescription = 'Browse the full catalogue of worship songs and hymns by theme on '
                       . $app["Application"]["Name"] . '.';
        $breadcrumbItems = [
            ['name' => 'Home',   'url' => getCanonicalUrl('/')],
            ['name' => 'Themes', 'url' => $canonicalUrl],
        ];
    }
    /* #1148 — a per-theme page: the OG description carries the ALIGNED
       visible-song count (themeIndexOne — the SAME number the page lists), so
       the crawler card can never disagree with the page. Unknown slug falls
       through to the generic block (the writer matcher's posture). */
    elseif (preg_match('#^/tag/([a-z0-9\-]{1,50})$#', $requestPath, $matches)) {
        $pageType = 'other';
        $ogTag = null;
        try {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'theme_index.php';
            $ogTag = themeIndexOne(getDbMysqli(), $matches[1]);
        } catch (\Throwable $_e) { /* pre-#1152 / outage — generic OG */ }
        if ($ogTag) {
            $ogTitle = $ogTag['name'] . ' — songs by theme — ' . $app["Application"]["Name"];
            $ogDescription = number_format($ogTag['useCount']) . ' '
                           . ($ogTag['useCount'] === 1 ? 'song' : 'songs')
                           . ' tagged "' . $ogTag['name'] . '" on '
                           . $app["Application"]["Name"] . '.';
            $breadcrumbItems = [
                ['name' => 'Home',            'url' => getCanonicalUrl('/')],
                ['name' => 'Themes',          'url' => getCanonicalUrl('/themes')],
                ['name' => $ogTag['name'],    'url' => $canonicalUrl],
            ];
        }
    }
    /* Publisher and tune pages: their own name in the tab and in link previews.
       Only an exact address match is looked up here. Any other spelling keeps
       the generic title (the page itself still finds it through its aliases),
       and a miss never changes the status code, for the same reason. */
    elseif (preg_match('#^/(publisher|tune)/([A-Za-z0-9\-]{1,140})$#', $requestPath, $matches)) {
        $pageType = 'other';
        try {
            $_ogTable = $matches[1] === 'publisher' ? 'tblPublishers' : 'tblTunes'; /* fixed table names, never user input */
            /* Inactive publishers are "not found" on their own page, so they
               don't get a title here either. */
            $_ogActive = $matches[1] === 'publisher' ? ' AND IsActive = 1' : '';
            $stmt = getDbMysqli()->prepare('SELECT Name FROM ' . $_ogTable . ' WHERE Slug = ?' . $_ogActive . ' LIMIT 1');
            $_ogSlug = strtolower($matches[2]);
            $stmt->bind_param('s', $_ogSlug);
            $stmt->execute();
            $_ogRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($_ogRow) {
                $_ogName       = (string)$_ogRow['Name'];
                $ogTitle       = $_ogName . ' — ' . $app["Application"]["Name"];
                $ogDescription = $matches[1] === 'publisher'
                    ? 'Songbooks published by ' . $_ogName . ' on ' . $app["Application"]["Name"] . '.'
                    : 'Hymns sung to the tune ' . $_ogName . ' on ' . $app["Application"]["Name"] . '.';
            }
        } catch (\Throwable $_e) { /* registry not migrated yet — keep the generic title */ }
    }
    /* Songbooks listing page */
    elseif ($requestPath === '/songbooks') {
        $pageType = 'other';
        $breadcrumbItems = [
            ['name' => 'Home',      'url' => getCanonicalUrl('/')],
            ['name' => 'Songbooks', 'url' => $canonicalUrl],
        ];
    }
    /* Home page */
    elseif ($requestPath === '/' || $requestPath === '') {
        $pageType = 'home';
    }
    else {
        $pageType = 'other';
    }

} catch (\Throwable $e) {
    /* If song data isn't available, use defaults — no fatal error.
       Widened from \RuntimeException → \Throwable (#811) so a fresh
       deploy that lands new-schema code before its migrations have
       run still renders the page; the metadata block falls back to
       the static defaults rather than blanking the site. */
    error_log('[index.php] OG/route detection failed: ' . $e->getMessage());
}

/* Fixed pages get their own title and description, so a shared link or a
   search result says what the page is instead of repeating the home page.
   The titles match the ones router.js sets after the page loads
   (Router.updateTitle) — tests/test-polish-guard.js checks the two agree.
   Outside the database try/catch above on purpose: these need no database,
   so they still apply when it is down. */
$_ogStaticPages = [
    '/songbooks' => ['Songbooks',        'Browse every hymnal and worship songbook on ' . $app["Application"]["Name"] . '.'],
    '/search'    => ['Search',           'Search hymns and worship songs by title, first line, words, number or writer.'],
    '/help'      => ['Help',             'How to find songs, save favourites, build set lists and use ' . $app["Application"]["Name"] . ' offline.'],
    '/whats-new' => ["What's New",       'The latest improvements to ' . $app["Application"]["Name"] . '.'],
    '/terms'     => ['Terms of Use',     'The terms for using ' . $app["Application"]["Name"] . '.'],
    '/privacy'   => ['Privacy Policy',   'How ' . $app["Application"]["Name"] . ' looks after your information.'],
    '/request'   => ['Request a Song',   "Can't find a song? Ask for it to be added to " . $app["Application"]["Name"] . '.'],
];
/* Pages that only make sense for the person using them (their own
   favourites, set lists, settings…): titled, and kept out of search results. */
$_ogPrivatePages = [
    '/favorites'  => 'Favourites',
    '/favourites' => 'Favourites',
    '/setlist'    => 'Set Lists',
    '/setlists'   => 'Set Lists',
    '/settings'   => 'Settings',
    '/link'       => 'Link a Device',
    '/account-security' => 'Secure Your Account',
    '/stats'      => 'Usage Statistics',
    '/statistics' => 'Usage Statistics',
];
if (isset($_ogStaticPages[$requestPath])) {
    [$_ogT, $_ogD] = $_ogStaticPages[$requestPath];
    $ogTitle       = $_ogT . ' — ' . $app["Application"]["Name"];
    $ogDescription = $_ogD;
} elseif (isset($_ogPrivatePages[$requestPath])) {
    $ogTitle   = $_ogPrivatePages[$requestPath] . ' — ' . $app["Application"]["Name"];
    $ogNoindex = true;
}
/* #2300 W12 — a person's public profile page (/profile/<handle>): never listed by search engines, whatever the
   channel's visibility setting says. The page stays crawlable (a plain noindex, never a Disallow, so the
   instruction can be read); api.php sends the same header with the page's own content. */
if ($requestPath === '/profile' || str_starts_with($requestPath, '/profile/')) {
    $ogNoindex = true;
    if (!headers_sent()) { header('X-Robots-Tag: noindex, nofollow'); }
}

/* #1905 — HARD 404 for an unknown top-level route. The .htaccess SPA catch-all
   rewrites EVERY non-file path here, and this file used to render the shell with
   HTTP 200 no matter what — a soft-404 that told scanners /wp-admin/ was "valid",
   logged probe hits as request.success, and looked to search engines like a real
   page. The shell STILL renders below (the client router shows the themed
   "not found" card for an unknown route); only the STATUS becomes honest.

   The valid-segment set is DERIVED (includes/spa_routes.php: page fragments +
   identifier schemes + router aliases), so a new page never needs an edit here —
   CI (tests/php/test-route-allowlist-coverage.php) keeps it in lockstep with
   router.js. Case-sensitive, mirroring router.js's literal switch (/Song already
   renders not-found client-side, so the server agrees). $pageType is deliberately
   NOT used as the discriminator — known non-OG routes (/search, /settings, …) all
   set pageType='other', identical to a genuinely unknown path.

   Placed here — after the OG try/catch, before the first byte of body output
   (the `?>` at the end of this PHP block) so headers are not yet sent — and after
   the channel_gate/maintenance early-exits above, so their 503/403 are untouched. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'spa_routes.php';
if (!spaIsKnownRoute($requestPath)) {
    http_response_code(404);
}

/* JSON-LD: WebSite schema with SearchAction (home page only) */
if ($pageType === 'home') {
    $siteUrl = getCanonicalUrl('/');
    $jsonLdScripts[] = [
        '@context'        => 'https://schema.org',
        '@type'           => 'WebSite',
        'name'            => $app["Application"]["Name"],
        'url'             => $siteUrl,
        'potentialAction'  => [
            '@type'       => 'SearchAction',
            'target'      => $siteUrl . 'search?q={search_term_string}',
            'query-input' => 'required name=search_term_string',
        ],
    ];
}

/* JSON-LD: BreadcrumbList (all pages except home) */
if (!empty($breadcrumbItems)) {
    $breadcrumbListItems = [];
    foreach ($breadcrumbItems as $pos => $item) {
        $breadcrumbListItems[] = [
            '@type'    => 'ListItem',
            'position' => $pos + 1,
            'name'     => $item['name'],
            'item'     => $item['url'],
        ];
    }
    $jsonLdScripts[] = [
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $breadcrumbListItems,
    ];
}

?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($locale) ?>" dir="<?= htmlspecialchars($textDir) ?>">
<head>
    <!-- ================================================================
         META TAGS — Character encoding, viewport, and compatibility
         ================================================================ -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">

    <!-- ================================================================
         SEO & SOCIAL META TAGS — Dynamic per-page for share previews
         ================================================================ -->
    <title><?= htmlspecialchars($ogTitle) ?></title>
    <meta name="description" content="<?= htmlspecialchars($ogDescription) ?>">
    <meta name="keywords" content="<?= htmlspecialchars($app["Application"]["Description"]["Keywords"]) ?>">
    <?php /* #2024/#2025 — mirrors the X-Robots-Tag header set earlier in this
             file (same $searchEngineHidden flag, so the two can never
             disagree): this channel has been switched off from search
             engines by an admin. Absent entirely on a visible channel —
             never an empty/false-y meta tag. */ ?>
    <?php /* Also on personal pages (favourites, set lists, settings…),
             which have nothing for a search engine to show anyone else. */ ?>
    <?php if ($searchEngineHidden || $ogNoindex): ?>
    <meta name="robots" content="noindex">
    <?php endif; ?>
    <meta name="author" content="<?= htmlspecialchars($app["Application"]["Vendor"]["Name"]) ?>">
    <meta name="application-name" content="<?= htmlspecialchars($app["Application"]["Name"]) ?>">
    <meta name="generator" content="<?= htmlspecialchars($app["Application"]["Name"]) ?> PWA">

    <!-- Canonical URL — prevents duplicate content for search engines -->
    <link rel="canonical" href="<?= htmlspecialchars($canonicalUrl) ?>">
<?php /* #1206 — hreflang alternates: language variants of this song (only when a
         translation cluster exists). x-default points at the current page. */ ?>
<?php foreach ($hreflangLinks as $_hl => $_hurl): ?>
    <link rel="alternate" hreflang="<?= htmlspecialchars($_hl, ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($_hurl, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; ?>
<?php if (!empty($hreflangLinks)): ?>
    <link rel="alternate" hreflang="x-default" href="<?= htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>

    <!-- Open Graph Protocol (Facebook, LinkedIn, Slack, Discord, etc.) -->
    <meta property="og:type" content="<?= htmlspecialchars($ogType) ?>">
    <meta property="og:title" content="<?= htmlspecialchars($ogTitle) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($ogDescription) ?>">
    <meta property="og:site_name" content="<?= htmlspecialchars($app["Application"]["Name"]) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($canonicalUrl) ?>">
    <meta property="og:image" content="<?= htmlspecialchars($ogImage) ?>">
    <meta property="og:image:alt" content="<?= htmlspecialchars($ogImageAlt) ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:locale" content="<?= htmlspecialchars($locale) ?>">

    <!-- Twitter Card (X / Twitter) -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= htmlspecialchars($ogTitle) ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($ogDescription) ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage) ?>">
    <meta name="twitter:image:alt" content="<?= htmlspecialchars($ogImageAlt) ?>">

    <!-- ================================================================
         PWA & MOBILE META TAGS
         ================================================================ -->
    <meta name="theme-color" content="#4f46e5" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#1e1b4b" media="(prefers-color-scheme: dark)">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= htmlspecialchars($app["Application"]["Name"]) ?>">
    <!-- Smart App Banner — only shown when a verified native app exists (#99) -->
    <?php if ($iosApp['verified']): ?>
        <meta name="apple-itunes-app" content="app-id=<?= htmlspecialchars($iosApp['appId']) ?>, app-argument=<?= htmlspecialchars($requestPath) ?>">
    <?php endif; ?>
    <?php if ($androidApp['verified']): ?>
        <meta name="google-play-app" content="app-id=<?= htmlspecialchars($androidApp['appId']) ?>">
    <?php endif; ?>
    <!-- Amazon Appstore (Fire OS, #1403) has no standard smart-banner meta tag —
         it's covered by the native-app banner in pwa.js + the manifest, not here. -->
    <meta name="msapplication-TileColor" content="#4f46e5">
    <meta name="msapplication-config" content="none">
    <meta name="format-detection" content="telephone=no">

    <!-- PWA Manifest -->
    <link rel="manifest" href="/manifest.json">

    <!-- ================================================================
         FAVICON & APP ICONS
         ================================================================ -->
    <link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="/assets/icon-32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/assets/icon-16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">

    <!-- ================================================================
         THEME — apply the reader's saved appearance choice to <html>
         BEFORE any stylesheet loads (the same fix #955 made for
         /manage/*, reused here). Without this, <html> carried a
         hardcoded light theme until js/app.js finished loading, so
         anyone using dark mode, high contrast, or a colour-blind-
         friendly palette saw a flash of the wrong (light) theme on
         every cold start and every PWA launch — the first thing such a
         reader notices, every time.

         admin-theme-init.php already reads the reader's choice
         synchronously and stamps the matching attributes; it just
         needed a way to run under THIS page's strict nonce-based CSP
         (#117), which /manage/* doesn't send at all (see
         manage/includes/auth.php) and so never needed. Setting
         $ihymnsThemeInitNonce here (read by the partial itself) is that
         hand-off — see admin-theme-init.php's own doc-block for the
         contract. The storage keys it reads are kept in step with
         js/modules/settings.js by
         tests/php/test-public-theme-init-flash.php (CLAUDE.md rule #35
         — two files that must agree need a mechanism, not a comment).
         ================================================================ -->
    <?php
    $ihymnsThemeInitNonce = $cspNonce;
    require __DIR__ . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-theme-init.php';
    ?>

    <!-- ================================================================
         STYLESHEETS — CDN with local fallback
         ================================================================ -->

    <!-- Bootstrap CSS — CDN with local fallback for offline PWA. The CDN→/vendor
         fallback is wired by the nonce'd script below, NOT an inline onerror=
         (which the enforcing nonce CSP refuses — #1832). -->
    <link rel="stylesheet"
          href="<?= $libs['bootstrap']['css_cdn'] ?>"
          integrity="<?= $libs['bootstrap']['css_sri'] ?>"
          crossorigin="anonymous"
          id="bootstrap-css">

    <!-- Font Awesome CSS — CDN with local fallback (see the nonce'd script below, #1832) -->
    <link rel="stylesheet"
          href="<?= $libs['fontawesome']['css_cdn'] ?>"
          integrity="<?= $libs['fontawesome']['css_sri'] ?>"
          crossorigin="anonymous"
          id="fontawesome-css">

    <!-- Bootstrap Icons (#1347) — the external-link registry (tblExternalLinkTypes.IconClass)
         seeds bi-* classes (bi-spotify / bi-youtube / bi-instagram / …). The public app
         otherwise only loads Font Awesome, so those provider icons rendered blank on the
         song / person / work external-link buttons. CDN (jsdelivr is in the CSP style-src
         + font-src); decorative, so it degrades to text-only labels if the CDN is offline.
         #1676 — was the ONE external load in this shell not sourced from APP_CONFIG,
         and the only one with no `integrity`. Its neighbour (Font Awesome above)
         was already pinned + hashed + fallback-backed, which is
         exactly why nobody spotted this line: it sits in a block that looks handled.
         Now emitted by the shared helper, same registry. #1832 — passes false so
         the helper does NOT emit its inline onerror= fallback (the enforcing nonce
         CSP would refuse it); the nonce'd script below covers #bootstrap-icons-css. -->
    <?= ihymns_bootstrap_icons_css_link(false) ?>

    <noscript><style>.page-loader { display: none !important; }</style></noscript>

    <!-- iHymns Application Stylesheet -->
    <link rel="stylesheet" href="/css/app.css?v=<?= urlencode($assetVersion) ?>">

    <!-- Accessibility Stylesheet (high contrast, colour blind modes, RTL) -->
    <link rel="stylesheet" href="/css/accessibility.css?v=<?= urlencode($assetVersion) ?>">

    <!-- Print Stylesheet -->
    <link rel="stylesheet" href="/css/print.css?v=<?= urlencode($assetVersion) ?>" media="print">

    <!-- ================================================================
         #1832 — CSP-SAFE CDN → /vendor STYLESHEET FALLBACK
         The enforcing nonce CSP (script-src 'self' 'nonce-…', no
         'unsafe-inline'/'unsafe-hashes') REFUSES inline `onerror=` handlers, so
         the old per-<link> onerror fallback silently never fired when a CDN was
         down — the /vendor copy never loaded. A render-blocking
         <link rel="stylesheet"> blocks the following <script> until it has
         loaded or failed, so by the time THIS runs each CDN sheet is resolved.
         A FAILED load is NOT always `link.sheet === null`: Chromium keeps an
         empty stylesheet object whose cssRules throw a SecurityError, so a
         `!link.sheet` test alone never fired there and, with the CDN
         unreachable, Bootstrap and Font Awesome never loaded at all. Because
         every one of these <link>s is crossorigin="anonymous", a sheet that
         really loaded always has READABLE rules, so "no sheet, unreadable
         rules, or zero rules" is the failure test. This mirrors the
         Bootstrap-JS `typeof … === 'undefined'` fallback lower in this file.
         https://developer.mozilla.org/docs/Web/API/HTMLLinkElement/sheet
         https://developer.mozilla.org/docs/Web/API/CSSStyleSheet/cssRules
         ================================================================ -->
    <script nonce="<?= $cspNonce ?>">
        (function () {
            /* Local paths come straight from APP_CONFIG['libraries'] (server
               source, never user input) — same values the removed onerror=
               attributes used. */
            var fb = [
                { id: 'bootstrap-css',       local: '/<?= $libs['bootstrap']['css_local'] ?>' },
                { id: 'fontawesome-css',     local: '/<?= $libs['fontawesome']['css_local'] ?>' },
                { id: 'bootstrap-icons-css', local: '/<?= $libs['bootstrap_icons']['css_local'] ?? '' ?>' }
            ];
            for (var i = 0; i < fb.length; i++) {
                var el = document.getElementById(fb[i].id);
                /* Skip when the <link> is absent or no vendored copy is
                   configured (local resolves to a bare '/'). */
                if (!el || fb[i].local === '/') { continue; }
                /* Skip when the CDN sheet really loaded: it exists AND its rules
                   can be read and are not empty (see the comment above for why
                   a non-null sheet is not enough on its own). */
                var cdnLoaded = false;
                try { cdnLoaded = !!el.sheet && el.sheet.cssRules.length > 0; } catch (e) { cdnLoaded = false; }
                if (cdnLoaded) { continue; }
                /* The same-origin copy has no CORS headers and a different
                   byte-for-byte build, so its own hash would fail — strip both
                   before re-pointing (same as the old onerror did). */
                el.removeAttribute('integrity');
                el.removeAttribute('crossorigin');
                el.href = fb[i].local;
            }
        })();
    </script>

    <!-- ================================================================
         SIGN-IN HELP LINK (#2300 W3) — a link made by an administrator carries its secret after "#"
         (/login#reset_token=...). This runs BEFORE any analytics script below, moves that part out of
         the address bar into a one-time hand-over variable, and js/modules/user-auth.js picks it up
         from there. It has the page's nonce, so the enforcing CSP allows it (this is the shell, not a
         page fragment, so rule #30 does not apply). Nothing else is touched.
         ================================================================ -->
    <script nonce="<?= $cspNonce ?>">
        (function () {
            var h = window.location.hash || '';
            if (h.indexOf('reset_token=') === -1) { return; }
            window.__ihymnsResetHash = h;
            try { window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search); } catch (e) { /* the address keeps it: nothing more to do */ }
        })();
    </script>

    <!-- ================================================================
         PRECONNECT — Speed up CDN resource loading
         ================================================================ -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="dns-prefetch" href="https://cdn.jsdelivr.net">
    <link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">

    <!-- ================================================================
         ANALYTICS — Loaded conditionally based on configuration.
         DNT is respected: IP anonymisation is enforced when DNT=1.
         Nothing loads unless js/utils/analytics-privacy.js (written inline
         just below, so it runs first) allows it: never after "Decline", never
         before "Accept" (except under Do Not Track), and never on an address
         that carries a secret.
         ================================================================ -->
    <script nonce="<?= $cspNonce ?>">
<?php readfile(__DIR__ . '/js/utils/analytics-privacy.js'); ?>
    </script>
    <?php if (!empty(APP_CONFIG['analytics']['google_analytics_id'])): ?>
    <!-- Google Analytics 4 (GA4) — deferred until consent is granted -->
    <script nonce="<?= $cspNonce ?>">
        /**
         * GA4 loader — only fires when analytics consent is 'granted'.
         * When DNT is active the server never renders the consent banner
         * and this block still loads but with privacy-safe defaults.
         */
        (function() {
            var dnt = <?= json_encode(USER_DNT) ?>;
            var privacy = window.iHymnsAnalyticsPrivacy;
            /* Load if accepted (or Do Not Track), not declined, and this address holds no secret. */
            if (privacy && privacy.allows(dnt)) {
                privacy.markLoaded();
                var s = document.createElement('script');
                s.async = true;
                s.src = 'https://www.googletagmanager.com/gtag/js?id=' + <?= json_encode(APP_CONFIG['analytics']['google_analytics_id']) ?>;
                document.head.appendChild(s);

                window.dataLayer = window.dataLayer || [];
                function gtag(){dataLayer.push(arguments);}
                window.gtag = gtag;
                gtag('js', new Date());
                gtag('config', <?= json_encode(APP_CONFIG['analytics']['google_analytics_id']) ?>, {
                    <?php if (USER_DNT): ?>
                    'anonymize_ip': true,
                    'storage': 'none',
                    'client_storage': 'none',
                    <?php endif; ?>
                    'send_page_view': true
                });
            }
        })();
    </script>
    <?php endif; ?>

    <?php if (!empty(APP_CONFIG['analytics']['plausible_domain'])): ?>
    <!-- Plausible Analytics (privacy-focused, no cookies) -->
    <script nonce="<?= $cspNonce ?>">
        (function() {
            var privacy = window.iHymnsAnalyticsPrivacy;
            if (!privacy || !privacy.allows(<?= json_encode(USER_DNT) ?>)) { return; }
            privacy.markLoaded();
            /* Holds events sent before the file has arrived (Plausible's documented queue). */
            window.plausible = window.plausible || function () { (window.plausible.q = window.plausible.q || []).push(arguments); };
            var s = document.createElement('script');
            s.defer = true;
            s.setAttribute('data-domain', <?= json_encode(APP_CONFIG['analytics']['plausible_domain']) ?>);
            s.src = 'https://plausible.io/js/script.js';
            document.head.appendChild(s);
        })();
    </script>
    <?php endif; ?>

    <?php if (!empty(APP_CONFIG['analytics']['clarity_id'])): ?>
    <!-- Microsoft Clarity — SESSION RECORDING (clicks, pointer movement, scroll,
         page interaction). #1852 — loads ONLY on explicit consent, and is
         suppressed entirely under Do-Not-Track. This deliberately DIFFERS from
         the GA4/Matomo loaders above, which load under Do-Not-Track in a
         privacy-safe mode (IP-anonymised / setDoNotTrack): Clarity has no
         comparable anonymised mode — it records the actual session — so a
         Do-Not-Track signal must switch it off rather than merely soften it. The
         gate therefore requires consent-granted and excludes Do-Not-Track (which
         also covers a Do-Not-Track user carrying a stale prior consent). -->
    <script nonce="<?= $cspNonce ?>">
        (function() {
            var consent = localStorage.getItem('ihymns_analytics_consent');
            var dnt = <?= json_encode(USER_DNT) ?>;
            /* #1852 — consent granted AND Do-Not-Track absent. Session recording
               has no privacy-safe fallback, so Do-Not-Track always wins here. */
            var privacy = window.iHymnsAnalyticsPrivacy;
            if (privacy && privacy.allows(dnt) && consent === 'granted' && !dnt) {
                privacy.markLoaded();
                (function(c,l,a,r,i,t,y){
                    c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
                    t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
                    y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
                })(window,document,"clarity","script",<?= json_encode(APP_CONFIG['analytics']['clarity_id']) ?>);
            }
        })();
    </script>
    <?php endif; ?>

    <?php if (!empty(APP_CONFIG['analytics']['matomo_url']) && !empty(APP_CONFIG['analytics']['matomo_site_id'])): ?>
    <!-- Matomo Analytics (self-hosted) -->
    <script nonce="<?= $cspNonce ?>">
        (function() {
            var privacy = window.iHymnsAnalyticsPrivacy;
            if (!privacy || !privacy.allows(<?= json_encode(USER_DNT) ?>)) { return; }
            privacy.markLoaded();
            var _paq = window._paq = window._paq || [];
            <?php if (USER_DNT): ?>
            /* Under Do Not Track: no cookies (the privacy page says so), queued before the first page view. */
            _paq.push(['disableCookies']);
            _paq.push(['setDoNotTrack', true]);
            <?php endif; ?>
            _paq.push(['trackPageView']);
            _paq.push(['enableLinkTracking']);
            var u=<?= json_encode(rtrim(APP_CONFIG['analytics']['matomo_url'], '/') . '/') ?>;
            _paq.push(['setTrackerUrl', u+'matomo.php']);
            _paq.push(['setSiteId', <?= json_encode(APP_CONFIG['analytics']['matomo_site_id']) ?>]);
            var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];
            g.async=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);
        })();
    </script>
    <?php endif; ?>

    <?php if (!empty(APP_CONFIG['analytics']['fathom_site_id'])): ?>
    <!-- Fathom Analytics (privacy-focused) -->
    <script nonce="<?= $cspNonce ?>">
        (function() {
            var privacy = window.iHymnsAnalyticsPrivacy;
            if (!privacy || !privacy.allows(<?= json_encode(USER_DNT) ?>)) { return; }
            privacy.markLoaded();
            var s = document.createElement('script');
            s.defer = true;
            s.setAttribute('data-site', <?= json_encode(APP_CONFIG['analytics']['fathom_site_id']) ?>);
            s.src = 'https://cdn.usefathom.com/script.js';
            document.head.appendChild(s);
        })();
    </script>
    <?php endif; ?>

    <!-- ================================================================
         JSON-LD STRUCTURED DATA — SEO (#151)
         ================================================================ -->
    <?php foreach ($jsonLdScripts as $jsonLd): ?>
    <?php /* SECURITY: JSON_HEX_TAG|_AMP|_APOS|_QUOT so a DB song/songbook/person name
             containing a literal </script> (or &, ", ') cannot break out of this
             <script> element and inject HTML to every visitor (public stored XSS).
             JSON_HEX_TAG escapes < and > to </>. See security audit. */ ?>
    <script type="application/ld+json" nonce="<?= $cspNonce ?>"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <?php endforeach; ?>
</head>

<!-- data-clarity-mask: a Microsoft Clarity recording hides the words on screen, so search words,
     favourites, names and share links are not in it. -->
<body class="d-flex flex-column min-vh-100" data-clarity-mask="true">
<?php if (!empty($GLOBALS['_ihymnsMaintenanceBypass'])): /* #1233 — admin is bypassing maintenance; make that obvious. Self-contained styles (no icon/CSS deps). */ ?>
    <?php /* #1308 — was position:sticky;z-index:1080, which painted OVER the
       position:fixed .app-header (z-1030) and hid the nav brand / profile
       controls. Now position:fixed at the very top, and the nonce'd script
       below pushes BOTH the fixed header (.app-header top) and the scrollable
       content (.main-content padding-top) down by the banner's MEASURED height
       so nothing is occluded. Height is measured (not hard-coded) because the
       message wraps to 2–3 lines on narrow viewports; re-measured on resize.
       The PWA install banner is suppressed during maintenance (pwa.js #1301),
       so the single-banner layout is the only case to handle here. */ ?>
    <div id="ihymns-maint-bypass" role="status" style="position:fixed;top:0;left:0;right:0;z-index:1040;background:#ffc107;color:#000;text-align:center;padding:calc(0.5rem + env(safe-area-inset-top, 0px)) max(1rem, env(safe-area-inset-right, 0px)) 0.5rem max(1rem, env(safe-area-inset-left, 0px));font-size:0.85rem;line-height:1.3;"><!-- #1279: pad past the iOS safe area (Dynamic Island / clock) so the text isn't occluded; applyMaintBypassOffset() measures offsetHeight, so the header/content offset follows automatically -->
        🔧 <strong>Maintenance mode is ON</strong> for this environment — visitors see a maintenance page; you have admin access.
        <a href="/manage/configuration" style="color:#000;text-decoration:underline;font-weight:600;">Turn it off</a>.
    </div>
    <script nonce="<?= $cspNonce ?>">
    (function () {
        function applyMaintBypassOffset() {
            var bar = document.getElementById('ihymns-maint-bypass');
            if (!bar) return;
            var h = bar.offsetHeight;                 /* live height incl. wrapped lines */
            var hdr = document.querySelector('.app-header');
            if (hdr) {
                hdr.style.top = h + 'px';             /* push fixed header below the banner */
                /* #1279 review — h already includes the iOS safe-area inset (the banner's
                   own padding-top), and in a standalone PWA .app-header ALSO adds
                   padding-top:env(safe-area-inset-top). Zero it here so the inset isn't
                   counted twice (a visible gap above the navbar during maintenance bypass). */
                hdr.style.paddingTop = '0px';
            }
            var main = document.querySelector('.main-content');
            if (main) { main.style.paddingTop = 'calc(var(--header-height) + 8px + ' + h + 'px)'; }
        }
        /* .app-header / .main-content are emitted AFTER this script, so wait for
           the DOM before measuring; also re-run on resize (width → wrap → height). */
        if (document.readyState !== 'loading') { applyMaintBypassOffset(); }
        else { document.addEventListener('DOMContentLoaded', applyMaintBypassOffset); }
        window.addEventListener('resize', applyMaintBypassOffset);
    })();
    </script>
<?php endif; ?>
    <!-- ================================================================
         SKIP NAVIGATION LINK — Accessibility: allows keyboard users
         to skip directly to main content.
         ================================================================ -->
    <a href="#main-content"
       class="visually-hidden-focusable position-absolute top-0 start-0 p-3 bg-primary text-white z-3"
       id="skip-nav">
        Skip to main content
    </a>

    <!-- ================================================================
         PWA INSTALL BANNER — Shown for PWA-capable browsers.
         Offers to install the app or redirects to native app stores.
         Dismissible by user; remembers dismissal in localStorage.
         ================================================================ -->
    <?php /* a11y audit m1 (2026-08-28): role="banner" here creates a SECOND
             banner landmark — the real page header below is already the one
             banner landmark a page should have. role="region" is the correct
             landmark for a named, non-banner chunk of UI like this. */ ?>
    <div id="pwa-install-banner"
         class="pwa-install-banner d-none"
         role="region"
         aria-label="Install application">
        <div class="container-fluid d-flex align-items-center justify-content-between py-2 px-3">
            <div class="d-flex align-items-center gap-2 flex-grow-1">
                <i class="pwa-banner-icon" aria-hidden="true"></i>
                <span class="pwa-install-text"></span>
            </div>
            <button type="button"
                    class="btn btn-sm btn-install-app me-2 d-none"
                    id="pwa-install-btn"
                    aria-label="Install <?= htmlspecialchars($app["Application"]["Name"]) ?> app">
                <i class="me-1" aria-hidden="true"></i>
                <span></span>
            </button>
            <button type="button"
                    class="btn-close btn-close-white"
                    id="pwa-install-dismiss"
                    aria-label="Dismiss install banner"></button>
        </div>
    </div>

    <!-- ================================================================
         FIXED TOP HEADER BAR — Always visible, even when scrolling.
         Contains app branding, search toggle, and theme controls.
         ================================================================ -->
    <header id="app-header" class="app-header" role="banner">
        <nav class="navbar navbar-expand" aria-label="Main navigation">
            <div class="container-fluid px-3">
                <!-- App Logo & Name — Dropdown navigation -->
                <div class="dropdown">
                    <button type="button"
                            class="navbar-brand d-flex align-items-center gap-2 dropdown-toggle"
                            data-bs-toggle="dropdown"
                            aria-expanded="false"
                            aria-label="<?= htmlspecialchars($app["Application"]["Name"]) ?> navigation menu"
                            id="logo-nav-btn">
                        <i class="fa-solid fa-music fa-lg" aria-hidden="true"></i>
                        <span class="fw-bold"><?= htmlspecialchars($app["Application"]["Name"]) ?></span>
                        <?php if ($app["Application"]["Version"]["Development"]["Status"]): ?>
                            <!-- Environment badge (#812) — must remain visible at every
                                 viewport so functional differences between Alpha/Beta and
                                 production stay obvious. Uses the dedicated `env-badge`
                                 class (admin.css / app.css) for stable padding instead of
                                 Bootstrap's `small` modifier which collapsed awkwardly.
                                 Colour now split Alpha=warning/Beta=info ($envBadgeClass,
                                 #1583) so the two pre-production channels read apart at a
                                 glance; production still renders no badge at all (the `if`
                                 above). This <span> deliberately stays inside the
                                 `dropdown-toggle` <button> rather than becoming its own
                                 <a> — nesting an interactive element inside another is an
                                 accessibility violation (WCAG 4.1.2), so the "What's new"
                                 link lives as its own dropdown item below instead. -->
                            <span class="badge env-badge <?= $envBadgeClass ?> ms-1"><?= htmlspecialchars($app["Application"]["Version"]["Development"]["Status"]) ?></span>
                        <?php endif; ?>
                    </button>
                    <ul class="dropdown-menu" aria-labelledby="logo-nav-btn">
                        <li><a class="dropdown-item" href="/" data-navigate="home">
                            <i class="fa-solid fa-house me-2" aria-hidden="true"></i> Home
                        </a></li>
                        <li><a class="dropdown-item" href="/songbooks" data-navigate="songbooks">
                            <i class="fa-solid fa-book-open me-2" aria-hidden="true"></i> Songbooks
                        </a></li>
                        <li><a class="dropdown-item" href="/themes" data-navigate="themes">
                            <i class="fa-solid fa-tags me-2" aria-hidden="true"></i> Themes
                        </a></li>
                        <li><a class="dropdown-item" href="/favorites" data-navigate="favorites">
                            <i class="fa-solid fa-heart me-2" aria-hidden="true"></i> Favourites
                        </a></li>
                        <li><a class="dropdown-item" href="/setlist" data-navigate="setlist">
                            <i class="fa-solid fa-list-ol me-2" aria-hidden="true"></i> Set Lists
                        </a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="/stats" data-navigate="stats">
                            <i class="fa-solid fa-chart-simple me-2" aria-hidden="true"></i> Statistics
                        </a></li>

                        <!-- Single "Manage" entry — opens /manage/ which
                             shows per-entitlement cards for every
                             curator and administration surface. Visible
                             to any signed-in user with at least one
                             management entitlement (toggled by
                             user-auth.js). Sits in the same operations
                             group as Statistics (#582). -->
                        <li id="nav-manage-li" class="d-none">
                            <a class="dropdown-item" href="/manage/">
                                <i class="fa-solid fa-gears me-2" aria-hidden="true"></i> Manage
                            </a>
                        </li>

                        <!-- Help moved to the bottom (#582) — support
                             content is the natural last section in the
                             menu, separated from operations by its own
                             divider. -->
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="/help" data-navigate="help">
                            <i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i> Help
                        </a></li>
                        <!-- What's New (#1583) — a deploy-time CHANGELOG.md
                             excerpt (includes/pages/whats-new.php). Sits
                             beside Help in the same support group rather
                             than as a tap target on the env badge above,
                             because a <span> nested inside the
                             dropdown-toggle <button> can't also be an <a>
                             without nesting two interactive elements
                             (WCAG 4.1.2) — this dropdown item is the
                             tap-through instead. -->
                        <li><a class="dropdown-item" href="/whats-new" data-navigate="whats-new">
                            <i class="fa-solid fa-bullhorn me-2" aria-hidden="true"></i> What's New
                        </a></li>
                    </ul>
                </div>

                <!-- Right-side header actions -->
                <div class="d-flex align-items-center gap-2">
                    <!-- Search toggle button removed (#812) — the bottom
                         footer-nav already exposes a "Search" entry that
                         navigates to /search; one affordance is enough,
                         and the saved real-estate matters most on mobile
                         portrait. -->

                    <!-- Shuffle button — randomly pick a song -->
                    <button type="button"
                            class="btn btn-header-icon"
                            id="header-shuffle-btn"
                            aria-label="Random song"
                            title="Pick a random song">
                        <i class="fa-solid fa-shuffle" aria-hidden="true"></i>
                    </button>

                    <!-- Theme toggle dropdown -->
                    <div class="dropdown">
                        <button type="button"
                                class="btn btn-header-icon dropdown-toggle"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                                aria-label="Theme settings"
                                id="theme-dropdown-btn">
                            <i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="theme-dropdown-btn">
                            <li>
                                <button class="dropdown-item" data-theme="light" type="button">
                                    <i class="fa-solid fa-sun me-2" aria-hidden="true"></i> Light
                                </button>
                            </li>
                            <li>
                                <button class="dropdown-item" data-theme="dark" type="button">
                                    <i class="fa-solid fa-moon me-2" aria-hidden="true"></i> Dark
                                </button>
                            </li>
                            <li>
                                <button class="dropdown-item" data-theme="high-contrast" type="button">
                                    <i class="fa-solid fa-eye me-2" aria-hidden="true"></i> High Contrast
                                </button>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <button class="dropdown-item" data-theme="system" type="button">
                                    <i class="fa-solid fa-desktop me-2" aria-hidden="true"></i> System
                                </button>
                            </li>
                        </ul>
                    </div>

                    <!-- In-app notifications bell (#289). Hidden until the
                         user signs in; the notifications module reveals it
                         and populates the unread-count badge + dropdown
                         body from /api?action=notifications_list. -->
                    <div class="dropdown d-none" id="header-notifications-dropdown">
                        <button type="button"
                                class="btn btn-header-icon position-relative"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                                aria-label="Notifications"
                                id="header-notifications-btn"
                                title="Notifications">
                            <i class="fa-solid fa-bell" aria-hidden="true"></i>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none"
                                  id="header-notifications-badge"
                                  aria-live="polite">
                                0
                                <span class="visually-hidden">unread notifications</span>
                            </span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end p-0"
                             id="header-notifications-panel"
                             role="group"
                             aria-labelledby="header-notifications-btn"
                             style="width: 320px; max-width: 90vw;">
                            <div class="d-flex align-items-center justify-content-between px-3 py-2 border-bottom">
                                <strong class="small">Notifications</strong>
                                <button type="button"
                                        class="btn btn-sm btn-link text-decoration-none p-0 small"
                                        id="header-notifications-mark-all">
                                    Mark all read
                                </button>
                            </div>
                            <div id="header-notifications-list"
                                 style="max-height: 60vh; overflow-y: auto;">
                                <div class="text-center text-muted small py-4" id="header-notifications-empty">
                                    No notifications.
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- User account button — shows sign-in or user menu -->
                    <div class="dropdown" id="header-user-dropdown">
                        <button type="button"
                                class="btn btn-header-icon dropdown-toggle"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                                aria-label="Account"
                                id="header-user-btn"
                                title="Account">
                            <i class="fa-solid fa-user" aria-hidden="true" id="header-user-icon"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="header-user-btn">
                            <!-- Logged-out state (default) -->
                            <li id="header-user-guest">
                                <button class="dropdown-item" type="button" id="header-signin-btn">
                                    <i class="fa-solid fa-right-to-bracket me-2" aria-hidden="true"></i> Sign In
                                </button>
                            </li>
                            <li id="header-user-register-li">
                                <button class="dropdown-item" type="button" id="header-register-btn">
                                    <i class="fa-solid fa-user-plus me-2" aria-hidden="true"></i> Create Account
                                </button>
                            </li>
                            <!-- ============================================
                                 Logged-in state (hidden by default; visibility
                                 toggled by user-auth.js). This menu now holds
                                 only items that relate to the signed-in
                                 person; app-wide Curator + Administration
                                 sections live in the iHymns (logo) dropdown.
                                 ============================================ -->
                            <!-- Display name + role are clickable shortcuts that
                                 deep-link to the Account section of /settings (#tab-profile is the old tab name and still lands there). -->
                            <li id="header-user-name" class="d-none">
                                <a class="dropdown-item fw-semibold" href="/settings#tab-profile"
                                   data-navigate="settings" id="header-user-display-name"></a>
                            </li>
                            <li id="header-user-role-li" class="d-none">
                                <a class="dropdown-item small text-muted py-1" href="/settings#tab-profile"
                                   data-navigate="settings" id="header-user-role-text"></a>
                            </li>

                            <!-- ── Account ── -->
                            <li id="header-user-divider" class="d-none"><hr class="dropdown-divider"></li>
                            <li id="header-user-settings-li" class="d-none">
                                <a class="dropdown-item" href="/settings#tab-profile" data-navigate="settings">
                                    <i class="fa-solid fa-gear me-2" aria-hidden="true"></i> Settings
                                </a>
                            </li>
                            <li id="header-user-setlists-li" class="d-none">
                                <a class="dropdown-item" href="/setlist" data-navigate="setlist">
                                    <i class="fa-solid fa-list-ol me-2" aria-hidden="true"></i> My Set Lists
                                </a>
                            </li>
                            <!-- #2300 W5: the sync status line. Drawn by js/modules/sync-status.js; not a live region (the shared
                                 announcer says a change of state). The Retry button only shows after a failed sync. -->
                            <li id="header-user-sync-status-li" class="d-none sync-status-line" data-sync-status>
                                <span class="dropdown-item-text small text-muted d-flex align-items-center gap-2 flex-wrap">
                                    <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                                    <span data-sync-status-text></span>
                                    <button type="button" class="btn btn-sm btn-outline-primary sync-status-retry d-none" data-sync-retry>Retry</button>
                                </span>
                            </li>
                            <li id="header-user-sync-li" class="d-none">
                                <button class="dropdown-item" type="button" id="header-sync-btn">
                                    <i class="fa-solid fa-arrows-rotate me-2" aria-hidden="true"></i> Sync Set Lists
                                </button>
                            </li>

                            <!-- ── Sign out ── -->
                            <li id="header-user-divider2" class="d-none"><hr class="dropdown-divider"></li>
                            <li id="header-user-signout-li" class="d-none">
                                <button class="dropdown-item" type="button" id="header-signout-btn">
                                    <i class="fa-solid fa-right-from-bracket me-2" aria-hidden="true"></i> Sign Out
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Collapsible header search bar removed (#812) alongside its
             toggle button. The dedicated /search page reached via the
             footer-nav handles the use case. The autocomplete + Fuse
             index logic in js/modules/search.js degrades gracefully
             when neither element is present. -->
    </header>

    <!-- ================================================================
         MAIN CONTENT AREA — Dynamic content loaded via AJAX.
         Padding accounts for fixed header and footer.
         ================================================================ -->
    <!-- ⚠️ DO NOT re-add aria-live / aria-atomic here (#1645).
         It looks like an accessibility feature and is the opposite of one.

         Every page fragment is injected INSIDE this element, so marking it a
         live region queued the entire new page — breadcrumb, toolbar and every
         lyric line — for announcement on every navigation. aria-live is for
         status messages: short, specific, "your changes were saved". Announcing
         a whole page announces nothing useful, loudly.

         It also collided with the focus move router.js performs onto this same
         element, giving screen-reader users two competing streams of speech to
         silence on every single navigation.

         The replacement is js/utils/announce.js — one small dedicated region
         that says WHAT CHANGED ("Amazing Grace") in one line. router.js calls
         it after the focus move. tabindex="-1" stays: it is what makes that
         focus move possible, and it is the correct SPA route-change mechanism.
         Guarded by tests/test-live-region.js. -->
    <main id="main-content"
          class="main-content flex-grow-1"
          role="main"
          tabindex="-1">

        <?php /* Without JavaScript the page would spin on "Loading…" forever,
                 so say plainly what's needed instead (the spinner is hidden by
                 the matching <noscript> rule in the <head>). */ ?>
        <noscript>
            <div class="container py-5 text-center">
                <h1 class="h4"><?= htmlspecialchars($app["Application"]["Name"]) ?> needs JavaScript</h1>
                <p class="text-muted mb-0">Please turn JavaScript on in your browser's settings, or try a different browser, to search and read the songs.</p>
            </div>
        </noscript>

        <!-- #2300 W5: "Saving is paused" banner. In the page flow (NOT fixed, so rule #32 does not apply). Empty and hidden until
             js/modules/sync-status.js has a reason to show it; it is filled with its sentence when it appears, so a screen reader
             reads it, and emptied when it goes. -->
        <div class="sync-paused-banner alert alert-info d-none mb-0" role="status" data-sync-paused-banner></div>

        <!-- Loading spinner — shown during initial load and transitions -->
        <div id="page-loader" class="page-loader" role="status" aria-label="Loading content">
            <div class="spinner-container">
                <div class="spinner-border text-primary" role="presentation">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="mt-3 text-muted">Loading <?= htmlspecialchars($app["Application"]["Name"]) ?>...</p>
            </div>
        </div>

        <!-- Page content container — AJAX content injected here -->
        <div id="page-content" class="page-content container-fluid px-3 py-3">
            <!-- Content loaded dynamically via JavaScript -->
        </div>
    </main>

    <!-- ================================================================
         FIXED BOTTOM FOOTER — Always visible at screen bottom.
         Contains navigation buttons and copyright/version info.
         ================================================================ -->
    <footer id="app-footer" class="app-footer" role="contentinfo">

        <!-- Navigation buttons — square app-style buttons -->
        <nav class="footer-nav" aria-label="Primary navigation">
            <div class="footer-nav-items">
                <a href="/"
                   class="footer-nav-item active"
                   data-navigate="home"
                   aria-label="Home"
                   aria-current="page">
                    <i class="fa-solid fa-house" aria-hidden="true"></i>
                    <span>Home</span>
                </a>
                <a href="/search"
                   class="footer-nav-item"
                   data-navigate="search"
                   aria-label="Search songs">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <span>Search</span>
                </a>
                <button type="button"
                   class="footer-nav-item"
                   data-action="open-numpad"
                   aria-label="Search by song number">
                    <i class="fa-solid fa-hashtag" aria-hidden="true"></i>
                    <span>Number</span>
                </button>
                <a href="/songbooks"
                   class="footer-nav-item"
                   data-navigate="songbooks"
                   aria-label="Browse songbooks">
                    <i class="fa-solid fa-book-open" aria-hidden="true"></i>
                    <span>Books</span>
                </a>
                <a href="/favorites"
                   class="footer-nav-item"
                   data-navigate="favorites"
                   aria-label="View favourites">
                    <i class="fa-solid fa-heart" aria-hidden="true"></i>
                    <span>Favourites</span>
                </a>
                <a href="/settings"
                   class="footer-nav-item"
                   data-navigate="settings"
                   aria-label="Settings">
                    <i class="fa-solid fa-gear" aria-hidden="true"></i>
                    <span>Settings</span>
                </a>
            </div>
        </nav>

        <!-- Copyright & Version info -->
        <div class="footer-info" role="group" aria-label="Application information">
            <small>
                <?= $app["Application"]["Copyright"]["Full"] ?>
                &nbsp;|&nbsp;
                <?php
                    /* WS-J #1020: the "● json" data-source indicator is gone —
                       there is no JSON fallback any more (DB-direct only), so
                       it could never light up. #1583: the version text is now
                       a tap-through to /whats-new (same `data-navigate`
                       convention as Terms/Privacy below) — it's the one
                       version indicator every visitor already looks at, so
                       it doubles as the What's New affordance instead of
                       adding a separate footer link. */
                ?>
                <a href="/whats-new" data-navigate="whats-new" class="footer-link" aria-label="What's new — <?= htmlspecialchars($versionDisplay) ?>"><?= htmlspecialchars($versionDisplay) ?></a>
                &nbsp;|&nbsp;
                <a href="/terms" data-navigate="terms" class="footer-link">Terms</a>
                &nbsp;|&nbsp;
                <a href="/privacy" data-navigate="privacy" class="footer-link">Privacy</a>
            </small>
        </div>
    </footer>

    <!-- ================================================================
         NUMERIC KEYPAD MODAL — For searching by song number.
         Provides a touch-friendly number pad on all devices.
         ================================================================ -->
    <div class="modal fade" id="numpad-modal" tabindex="-1" role="dialog" aria-labelledby="numpad-modal-label" aria-hidden="true">
        <?php /* modal-dialog-scrollable: on a phone turned sideways the keypad is taller
                 than the window; this keeps every key reachable. */ ?>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-sm">
            <div class="modal-content numpad-modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="numpad-modal-label">
                        <i class="fa-solid fa-hashtag me-2" aria-hidden="true"></i>
                        Go to Song Number
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="numpad-songbook" class="form-label">Songbook</label>
                        <select class="form-select" id="numpad-songbook" aria-label="Select songbook">
                            <!-- Populated dynamically via JavaScript -->
                        </select>
                    </div>
                    <div class="numpad-display mb-3">
                        <input type="text"
                               class="form-control form-control-lg text-center numpad-input"
                               id="numpad-display"
                               readonly
                               aria-label="Song number"
                               placeholder="Enter number">
                    </div>
                    <div class="numpad-grid" role="group" aria-label="Numeric keypad">
                        <button type="button" class="btn btn-numpad" data-num="1" aria-label="1">1</button>
                        <button type="button" class="btn btn-numpad" data-num="2" aria-label="2">2</button>
                        <button type="button" class="btn btn-numpad" data-num="3" aria-label="3">3</button>
                        <button type="button" class="btn btn-numpad" data-num="4" aria-label="4">4</button>
                        <button type="button" class="btn btn-numpad" data-num="5" aria-label="5">5</button>
                        <button type="button" class="btn btn-numpad" data-num="6" aria-label="6">6</button>
                        <button type="button" class="btn btn-numpad" data-num="7" aria-label="7">7</button>
                        <button type="button" class="btn btn-numpad" data-num="8" aria-label="8">8</button>
                        <button type="button" class="btn btn-numpad" data-num="9" aria-label="9">9</button>
                        <button type="button" class="btn btn-numpad btn-numpad-action" data-num="clear" aria-label="Clear">
                            <i class="fa-solid fa-delete-left" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="btn btn-numpad" data-num="0" aria-label="0">0</button>
                        <button type="button" class="btn btn-numpad btn-numpad-go" data-num="go" aria-label="Go to song">
                            <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="numpad-results" class="numpad-results mt-3" aria-live="polite"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- ================================================================
         SHUFFLE MODAL — Options for random song selection.
         ================================================================ -->
    <div class="modal fade" id="shuffle-modal" tabindex="-1" role="dialog" aria-labelledby="shuffle-modal-label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="shuffle-modal-label">
                        <i class="fa-solid fa-shuffle me-2" aria-hidden="true"></i>
                        Random Song
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted mb-3">Pick a random song from:</p>
                    <div class="d-grid gap-2">
                        <button type="button"
                                class="btn btn-shuffle-option"
                                data-shuffle-book=""
                                aria-label="Random song from all songbooks">
                            <i class="fa-solid fa-globe me-2" aria-hidden="true"></i>
                            All Songbooks
                        </button>
                        <div id="shuffle-songbook-list"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ================================================================
         FIRST-LAUNCH DISCLAIMER MODAL
         Shown on first visit. User must accept to continue.
         Advises that iHymns is designed to assist with worship and
         its use is intended for those who own the songbooks or have
         a valid CCLI licence. Stored in localStorage after acceptance.
         ================================================================ -->
    <div class="modal fade" id="disclaimer-modal" tabindex="-1"
         role="dialog"
         aria-labelledby="disclaimer-modal-label"
         aria-hidden="true"
         data-bs-backdrop="static"
         data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="disclaimer-modal-label">
                        <i class="fa-solid fa-hand-holding-heart me-2" aria-hidden="true"></i>
                        Welcome to <?= htmlspecialchars($app["Application"]["Name"]) ?>
                    </h5>
                </div>
                <div class="modal-body">
                    <p class="lead">
                        <?= htmlspecialchars($app["Application"]["Name"]) ?> is designed to assist with worship wherever you are.
                    </p>
                    <p>
                        The lyrics provided in this application are intended for personal worship
                        and congregational use by those who already own the physical songbooks in
                        question, or who hold a valid
                        <strong>CCLI (Christian Copyright Licensing International)</strong> licence
                        covering the reproduction of song lyrics.
                    </p>
                    <p>
                        By continuing to use <?= htmlspecialchars($app["Application"]["Name"]) ?>, you confirm that:
                    </p>
                    <ul>
                        <li>You own one or more of the songbooks featured, <strong>or</strong></li>
                        <li>You or your organisation holds a valid CCLI licence, <strong>or</strong></li>
                        <li>You are accessing only public domain songs</li>
                    </ul>
                    <p class="text-muted small">
                        For full details, please review our
                        <a href="/terms" data-navigate="terms" data-bs-dismiss="modal">Terms of Use</a>
                        and
                        <a href="/privacy" data-navigate="privacy" data-bs-dismiss="modal">Privacy Policy</a>.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button"
                            class="btn btn-primary btn-lg w-100"
                            id="disclaimer-accept-btn">
                        <i class="fa-solid fa-check me-2" aria-hidden="true"></i>
                        I Understand &amp; Agree
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ================================================================
         SHARE MODAL — For sharing/copying song permalink
         ================================================================ -->
    <div class="modal fade" id="share-modal" tabindex="-1" role="dialog" aria-labelledby="share-modal-label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="share-modal-label">
                        <i class="fa-solid fa-share-nodes me-2" aria-hidden="true"></i>
                        Share Song
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <!-- Song being shared -->
                    <p class="fw-semibold mb-2" id="share-song-title"></p>

                    <!-- Permalink display and copy -->
                    <div class="input-group mb-3">
                        <input type="text"
                               class="form-control"
                               id="share-url-input"
                               readonly
                               aria-label="Song permalink">
                        <button type="button"
                                class="btn btn-outline-primary"
                                id="share-copy-btn"
                                aria-label="Copy link to clipboard">
                            <i class="fa-solid fa-copy" aria-hidden="true"></i>
                        </button>
                    </div>

                    <!-- Share action buttons -->
                    <div class="d-grid gap-2">
                        <button type="button"
                                class="btn btn-primary d-none"
                                id="share-native-btn">
                            <i class="fa-solid fa-share-from-square me-2" aria-hidden="true"></i>
                            Share via...
                        </button>
                        <button type="button"
                                class="btn btn-outline-secondary"
                                id="share-copy-text-btn">
                            <i class="fa-solid fa-quote-left me-2" aria-hidden="true"></i>
                            Copy Song Details
                        </button>
                    </div>

                    <!-- Copy confirmation -->
                    <div id="share-copy-confirm" class="text-success text-center mt-2 d-none">
                        <i class="fa-solid fa-check me-1" aria-hidden="true"></i>
                        Link copied to clipboard!
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ================================================================
         SCROLL-TO-TOP BUTTON (#97)
         ================================================================ -->
    <button type="button" id="scroll-to-top-btn" class="scroll-to-top-btn"
            aria-label="Scroll to top" aria-hidden="true" tabindex="-1">
        <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
    </button>

    <!-- ================================================================
         TOAST NOTIFICATIONS — For non-intrusive user feedback
         a11y audit m7 (2026-08-28): this container used to carry its own
         aria-live="polite" aria-atomic="true" WHILE app.js's showToast()
         also stamps aria-live on each individual toast it appends —
         aria-atomic="true" on the ANCESTOR makes assistive tech re-read
         every currently-open toast whenever a new one lands, on top of
         each toast's own live-region announcement. Per-toast is the
         correct grain (a toast is itself a discrete status message), so
         only the container-level pair is dropped here.
         ================================================================ -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="toast-container">
    </div>

    <!-- ================================================================
         COOKIE / ANALYTICS CONSENT BANNER — GDPR compliance
         Shown when any analytics service is configured and the person has
         not yet answered. Hidden when DNT is active.
         ================================================================ -->
    <?php
        $hasGa4     = !empty(APP_CONFIG['analytics']['google_analytics_id']);
        $hasClarity = !empty(APP_CONFIG['analytics']['clarity_id']);
        $hasPlausible = !empty(APP_CONFIG['analytics']['plausible_domain']);
        /* Who receives the data, in the order the privacy page lists them. Any one of them needs the question. */
        $analyticsNames = array_keys(array_filter([
            'Google Analytics'  => $hasGa4,
            'Microsoft Clarity' => $hasClarity,
            'Plausible'         => $hasPlausible,
            'Matomo'            => !empty(APP_CONFIG['analytics']['matomo_url']) && !empty(APP_CONFIG['analytics']['matomo_site_id']),
            'Fathom'            => !empty(APP_CONFIG['analytics']['fathom_site_id']),
            'our statistics service' => !empty(APP_CONFIG['analytics']['custom_endpoint']),
        ]));
        $needsConsent = $analyticsNames !== [] && !USER_DNT;
    ?>
    <?php if ($needsConsent): ?>
    <?php /* a11y audit m6 (2026-08-28): this is revealed via a class toggle (no
             focus management, nothing traps Tab, nothing prevents interacting
             with the page behind it) — role="dialog" claimed a modal contract
             it never implemented. role="region" matches what this actually is:
             a non-blocking, dismissible strip. settings.js now announces its
             appearance since it's revealed silently, at the end of the DOM,
             with no other signal that it exists. */ ?>
    <div id="analytics-consent-banner" class="analytics-consent-banner d-none" role="region"
         aria-label="Analytics consent"
         data-has-ga4="<?= $hasGa4 ? '1' : '0' ?>"
         data-has-clarity="<?= $hasClarity ? '1' : '0' ?>"
         data-has-plausible="<?= $hasPlausible ? '1' : '0' ?>">
        <div class="d-flex align-items-center justify-content-between gap-3 flex-wrap">
            <p class="mb-0 small">
                <i class="fa-solid fa-chart-simple me-1" aria-hidden="true"></i>
                We use analytics to improve iHymns. If you accept, <?= htmlspecialchars(implode(' and ', $analyticsNames)) ?>
                <?= count($analyticsNames) === 1 ? 'receives' : 'receive' ?>
                your network address, details of your browser and device, and what you do on our pages.
                <a href="/privacy" data-navigate="privacy" class="consent-link">Learn more</a>
            </p>
            <div class="d-flex gap-2 flex-shrink-0">
                <button type="button" class="btn btn-sm btn-outline-light" id="consent-decline">Decline</button>
                <button type="button" class="btn btn-sm btn-light" id="consent-accept">Accept</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================
         SCRIPTS — CDN with local fallback
         ================================================================ -->

    <!-- Bootstrap Bundle (includes Popper.js) -->
    <script src="<?= $libs['bootstrap']['js_cdn'] ?>"
            integrity="<?= $libs['bootstrap']['js_sri'] ?>"
            crossorigin="anonymous"
            id="bootstrap-js"></script>
    <script nonce="<?= $cspNonce ?>">
        /* Fallback: load Bootstrap JS locally if CDN fails or SRI check fails (#117) */
        if (typeof bootstrap === 'undefined') {
            var s = document.createElement('script');
            s.src = '/<?= $libs['bootstrap']['js_local'] ?>';
            s.async = false;
            document.head.appendChild(s);
        }
    </script>

    <!-- ================================================================
         iHymns Application Configuration — PHP to JavaScript bridge

         Hardened (#526) — previously every field was its own inline
         echo json_encode() call, which meant any throw inside one
         corrupted the JS literal mid-output and killed SPA boot (the
         exact root cause of #509). Now the entire config is built
         server-side as a single PHP array, the only DB-touching call
         (getSongbooks) is wrapped in try/catch with a [] fallback,
         and the whole thing is encoded in one json_encode() call.
         A transient DB failure now leaves the SPA bootable in a
         degraded state (empty songbooks list) instead of dying.
         ================================================================ -->
    <?php
        try {
            $iHymnsConfigSongbooks = $songData->getSongbooks();
        } catch (\Throwable $e) {
            error_log('[index.php] iHymnsConfig.songbooks fallback to [] — '
                . $e->getMessage());
            $iHymnsConfigSongbooks = [];
        }

        $iHymnsConfig = [
            'appName'         => $app["Application"]["Name"],
            'version'         => $app["Application"]["Version"]["Number"],
            'versionDisplay'  => $versionDisplay,
            'devStatus'       => $app["Application"]["Version"]["Development"]["Status"],
            'appUrl'          => $app["Application"]["Website"]["URL"],
            'apiUrl'          => '/api',
            /* Slim catalogue index for offline browse/search + the offline-
               download enumerator (WS-I #1017) — replaces the ~5.7 MB
               whole-song corpus. Online reads are always the live API. */
            'dataUrl'         => '/api?action=songs_index',
            'nativeApps'      => [
                /* Always a canonical, template-built store URL (see
                   ihymnsAppStoreCanonicalUrl() in includes/config.php) —
                   never the admin's raw pasted string — so pwa.js can put
                   this straight into a link href with no further parsing. */
                'ios'             => $iosApp['verified'] ? ($iosApp['storeUrl'] ?? null) : null,
                'iosVerified'     => $iosApp['verified'],
                'android'         => $androidApp['verified'] ? ($androidApp['storeUrl'] ?? null) : null,
                'androidVerified' => $androidApp['verified'],
                'amazon'          => $amazonApp['verified'] ? ($amazonApp['storeUrl'] ?? null) : null,
                'amazonVerified'  => $amazonApp['verified'],
            ],
            'features'        => APP_CONFIG['features'],
            'toneJsCdn'       => $libs['tonejs']['js_cdn'],
            'toneJsLocal'     => $libs['tonejs']['js_local'],
            'pdfjsCdn'        => $libs['pdfjs']['js_cdn'],
            'pdfjsWorkerCdn'  => $libs['pdfjs']['worker_cdn'],
            'pdfjsLocal'      => $libs['pdfjs']['js_local'],
            'pdfjsWorkerLocal'=> $libs['pdfjs']['worker_local'],
            'audioBasePath'   => '/data/audio/',
            'musicBasePath'   => '/data/music/',
            'dnt'             => USER_DNT,
            'locale'          => $locale,
            'initialPath'     => $requestPath,
            'songbooks'       => $iHymnsConfigSongbooks,
            /* #2143 — the cross-site settings sync switch for THIS channel. Off by default; the old
               `storageBridgeUrl` (a hidden frame that never connected) is gone. */
            'crossSiteSync'   => ['enabled' => crossSiteSyncEnabledHere(), 'channel' => ihymns_environment()],
            /* Account/profile rewrite PR 2a: true only when this channel's switch is ticked AND the
               new table exists. Off by default, so nothing changes until an admin ticks a channel. */
            'profileSync'     => ['enabled' => profileSyncActiveHere()],
            /* PR 3 H2: true only when this channel's switch is ticked AND the database objects exist. Off by default. */
            'deviceSignin'    => ['enabled' => deviceSigninActiveHere()],
            /* #2300 W10: true only where "delete in 30 days" is switched on AND set up here. js/modules/account-data.js reads it. */
            'accountDeletion' => accountDeletionActiveHere(),
            'analytics'       => [
                'hasGa4'       => !empty(APP_CONFIG['analytics']['google_analytics_id']),
                'hasClarity'   => !empty(APP_CONFIG['analytics']['clarity_id']),
                'hasPlausible' => !empty(APP_CONFIG['analytics']['plausible_domain']),
            ],
            /* #1266 Phase 2 — the per-user song markup vocabulary, straight
               from includes/user_markup.php's USER_MARKUP_KINDS / _COLOURS
               constants (rule #35: ONE registry — js/modules/song-markup.js
               reads these rather than carrying its own hand-typed colour
               list that could silently drift from the server's allow-list). */
            'markupKinds'     => USER_MARKUP_KINDS,
            'markupColours'   => USER_MARKUP_COLOURS,
        ];

        /* Encode once. If encoding itself fails (e.g. invalid UTF-8 in a
           songbook name), fall back to a minimal stub so the SPA still
           boots — better than emitting `window.iHymnsConfig = ;` which
           is invalid JS and would reproduce #509. */
        /* SECURITY: JSON_HEX_TAG|_AMP|_APOS|_QUOT — $iHymnsConfig carries DB
           songbook names; a name containing </script> must not break out of the
           inline <script> below (public stored XSS). JSON_HEX_TAG escapes </>. */
        $iHymnsConfigJson = json_encode($iHymnsConfig, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if ($iHymnsConfigJson === false) {
            error_log('[index.php] json_encode($iHymnsConfig) failed: '
                . json_last_error_msg());
            $iHymnsConfigJson = json_encode([
                'appName'    => 'iHymns',
                'apiUrl'     => '/api',
                'dataUrl'    => '/api?action=songs_index',
                'songbooks'  => [],
                'features'   => [],
                'analytics'  => ['hasGa4' => false, 'hasClarity' => false, 'hasPlausible' => false],
                'devStatus'  => null,
                'dnt'        => false,
                'locale'     => 'en',
                'initialPath'=> '/',
                /* Minimal stub — SPA boots in a degraded state. */
            ]);
        }
    ?>
    <script nonce="<?= $cspNonce ?>">
        /* Single throw-site server-side; single json_encode boundary.
           See the PHP block above for the hardening rationale. */
        window.iHymnsConfig = <?= $iHymnsConfigJson ?>;
    </script>

    <!-- iHymns Application Scripts (ES Modules)

         Cache-buster reuses $assetVersion (marketing version + the
         deploy-injected build number, defined above) so every deploy
         produces a new URL even when the marketing version hasn't bumped —
         one shared mechanism instead of a second commit-date-stamp copy.
         Without it, .htaccess' max-age=3600 holds onto user-auth.js and
         peers for up to an hour after a build-only deploy. -->
    <script src="/js/app.js?v=<?= urlencode($assetVersion) ?>" type="module"></script>

    <!-- Colour Vision Deficiency (CVD) SVG correction filters (#319) -->
    <?php readfile(__DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'cvd-filters.svg'); ?>
</body>
</html>
