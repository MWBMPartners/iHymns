<?php

declare(strict_types=1);

/**
 * iHymns — Application Version & Information
 *
 * Copyright © 2026 iHymns. All rights reserved.
 * This software is proprietary. Unauthorized copying, modification, or
 * distribution is strictly prohibited.
 *
 * PURPOSE:
 * Centralised application metadata and version information for the
 * iHymns web application. This file serves as the single point of
 * reference for all application identity, version, vendor, copyright,
 * and licensing information.
 *
 * This file is auto-updated by the CI/CD pipeline:
 * - Version.Number: the committed MARKETING version (MAJOR.MINOR.PATCH —
 *   see the doc-block on the value below). deploy.yml deploys it verbatim
 *   (or the alpha classifier's freshly-minted bump); on alpha a
 *   Conventional-Commit feat/breaking — or an explicit `Release: patch`
 *   footer — edits the committed value and pushes it back (never a tag).
 * - Version.Build.Number: the per-commit BUILD number (git rev-list
 *   --count HEAD), injected at deploy time — a SEPARATE field, never part
 *   of Version.Number.
 * - Build metadata (commit SHA, date, URL) injected by deploy.yml
 *
 * STRUCTURE:
 * Follows the same $app["Application"][...] array convention used
 * across all iHymns applications.
 *
 * USAGE:
 *   require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'infoAppVer.php';
 *   echo $app["Application"]["Name"];
 *   echo $app["Application"]["Version"]["Number"];
 */

/* =========================================================================
 * DIRECT ACCESS PREVENTION
 * This file should only be included via require/include from other PHP files.
 * Deny direct HTTP access by checking that it was not called directly.
 * ========================================================================= */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    /* #1906 — redirect to a FIXED site-root path, never build the Location
       header from the raw request URI. header() already rejects CR/LF, but a
       tainted REQUEST_URI in a redirect is an open-redirect / cache-key smell;
       for every legitimate direct hit dirname('/includes/infoAppVer.php', 2)
       was already '/', so this is behaviour-identical for real traffic. */
    header('Location: /', true, 302);
    exit('<!DOCTYPE html><html><head><meta http-equiv="refresh" content="0;url=/"></head><body>Redirecting to <a href="/">iHymns</a>...</body></html>');
}

/* =========================================================================
 * INITIALISE THE APPLICATION METADATA ARRAY
 * ========================================================================= */

/* Initialise the top-level $app array */
$app = [];

/* =========================================================================
 * APPLICATION IDENTITY
 * ========================================================================= */

/* Shared base application identifier (common across all platforms) */
$app["Application"]["ID_Base"] = "Ltd.MWBMPartners.iHymns";

/* Platform-specific suffix */
$app["Application"]["ID_Platform"] = "PWA";

/* Full unique reverse-domain application identifier */
$app["Application"]["ID"] = $app["Application"]["ID_Base"] . "." . $app["Application"]["ID_Platform"];

/* Short application name (used in titles, manifests, UI) */
$app["Application"]["Name"] = "iHymns";

/* Application website URL (NULL if not yet live) */
$app["Application"]["Website"]["URL"] = "https://ihymns.app";

/* Synopsis: a brief description of the application's purpose.
   It becomes the home page's search snippet, its link-preview text and the
   install-dialog text (deploy copies it into manifest.json). Keep it under
   about 160 characters so previews don't cut it off, keep it free of double
   quotes (the deploy step stops reading at the first one), and leave out
   song or songbook counts: they go out of date. */
$app["Application"]["Description"]["Synopsis"] = "Search and sing from thousands of Christian hymns and worship songs across dozens of songbooks, with favourites, set lists, dark mode and offline use.";

/* Keywords: comma-separated keywords for discoverability and SEO */
$app["Application"]["Description"]["Keywords"] = "hymns, worship, lyrics, songbook, Christian, church, praise, songs, PWA, offline, search, favourites";

/* =========================================================================
 * VERSION INFORMATION
 * ========================================================================= */

/* Semantic MARKETING version (MAJOR.MINOR.PATCH) */
/* *** VERSIONING MODEL — marketing version split from the build number,
   plus a deliberate patch-release mechanism (refines #1965's tag-free
   scheme; full contract: rule #46 in .claude/CLAUDE.md) ***
   iHymns deploys DIRECT via SFTP and cuts NO git tags and NO GitHub
   Releases. THIS committed value IS the marketing version — authoritative
   on every branch, deployed VERBATIM (or the alpha classifier's freshly-
   minted bump, see below). The three digits mean:
     MAJOR — hand-edited product-identity decision (or a breaking-change
             commit: a `!` subject marker / line-anchored BREAKING CHANGE
             footer).
     MINOR — a new-feature release: minted automatically when a `feat:`
             Conventional-Commit lands on alpha.
     PATCH — a DELIBERATE bug-fix release: minted ONLY when a merge
             message body carries a whole line reading `Release: patch`
             (case-insensitive). An ordinary fix:/chore:/docs: with no
             such line moves NOTHING here — only the separate
             Version.Build.Number below. In plain words: the web ships
             continuously, so routine fixes don't churn the visible
             version; a patch number exists for moments a discrete
             "bug-fix release" is meaningful (the native app stores).
   The commit count is NOT part of this string — pre-split deploys wrote it
   into the patch slot (e.g. "1.1.1017"); that shape is retired. See
   Version.Build.Number below for where the commit count actually lives.

   WHO DECIDES A BUMP, AND WHEN: on alpha (never at beta→main promotion),
   deploy.yml's "Classify and bump committed version" step reads every
   commit since THIS line was last hand-changed — a git pickaxe search
   (`git log -G`), not a tag — through a Conventional Commits classifier
   (.github/workflows/scripts/classify-bump.sh,
   https://www.conventionalcommits.org/en/v1.0.0/) and, on a major/minor/
   patch verdict, edits THIS committed value and commits it straight back
   to alpha `[skip ci]` (a normal branch push — never a tag). A structural
   SAFE DEFAULT: anything else (fix/docs/chore/refactor/perf/ci/… with no
   `Release: patch` footer) classifies "none" and moves nothing here, so a
   routine alpha push never inflates the version.

   APPLE PARITY CONSTRAINT (unchanged): appApple/Scripts/sync-version.sh
   reads THIS committed file (never a deployed artifact) and requires three
   plain integers "X.Y.Z" (its regex `"[0-9]+\.[0-9]+\.[0-9]+"`) — never add
   a suffix. Keep api-docs.yaml's info.version + manifest.json's "version"
   in lockstep on any manual edit (tests/php/test-openapi-actions-exist.php
   guards the api-docs pair). Title PRs with a Conventional-Commit prefix or
   the minor silently won't move.

   The old auto-bumper (version-bump.yml) that ballooned the minor to 5250
   is RETIRED — do NOT rely on a "+1 on merge" happening here.

   History:
   - 0.4100.0 -> 0.5050.0 for the #89/#91 consolidated batch (the 214-commit
     `claude/issue-sweep-fixes-89` branch: the #1765 songbook/catalogue epic +
     #93 Publishers, the #1769/#1778 gating program, the #1767 print/PDF
     remainder, #1766 IA-reconcile, #1770/#1792/#1798 Live-Follow, #1791 set-list
     sharing, #1786 public list-sort, #1785 musicians dedup, et al.) — an
     owner-directed significant minor bump reflecting the scope of the batch.
   - 0.5050.0 -> 0.5100.0 for the follow-up round on the same branch (the
     renamed-docroot migration hotfix #1816, three post-merge CI fixes, the
     plain-language What's New rework #1818, and the admin sidebar reorg +
     plain-English relabel of the Manage area #1822) — a modest minor bump for
     a smaller but real amount of further work.
   - 0.5100.0 -> 0.5150.0 for the org-branding round on the same branch (#1830
     per-organisation logos for Print Templates — a brand-asset store, a
     dedicated hardened SVG sanitiser, a public image endpoint, and a print
     `logo` block that also renders in the server PDF — plus the #1829 Missing
     Numbers hidden-held highlight and an owner-directed plain-English +
     minimal-disclosure rewrite of the in-app Help/Guides) — a minor bump sized
     to a real feature plus the docs pass.
   - 0.5150.0 -> 0.5160.0 for the Song-of-the-Day lyric-preview fix (#1841): the
     snippet now joins the opening lines into one "complete thought" phrase
     instead of showing just the first line (which is very often identical to
     the title), displayed single-line and truncated to the viewport with an
     ellipsis. A small, single-feature minor bump.
   - 0.5160.0 -> 0.5200.0 for the #1853 batch (merged to alpha 2026-08-14): the
     musician-profile migration fix (#1824), the v2 Song Editor cluster (#1845
     mobile shell / #1846 manual Save / #1849 IETF language picker / #1850
     single-line sidebar rows / #1847 clearer metadata-save error), the
     editor/shell hardening pass (#1851, ten fold-in fixes), the CSP-safe
     CDN->/vendor fallback (#1832) and the Microsoft Clarity Do-Not-Track
     privacy fix (#1852). A minor bump sized to a large feature + hardening
     batch.
   - 0.5200.0 -> 0.5250.0 for the #1855 transport-routing fix + the Editor2
     confidence pass (2026-08-14): manage/.htaccess 301-redirected `.php` to
     the extensionless URL on EVERY method, so a browser replayed each write
     POST as a body-less GET — v2 editor saves and the whole arrangement
     editor, plus server-PDF / bulk import / activity geo / place upsert, all
     silently lost their request body (#1855, closes #1847). Fixed at both
     layers (a GET/HEAD-only redirect condition + extensionless client URLs)
     with a mutation-proven CI guard and a browser-router mirror. Editor2 also
     regained its admin chrome — navbar/exit, footer, and the shared
     bottom-right toast (#1856) — and a compacted, still-accessible (buttons,
     never drag) arrangement editor (#1857).
   - 1.0.0 -> 1.1.0, retrospective minor for the #1955 dormant-features
     enhancement batch landed since the 2026-08-24 v1.0.0 baseline (#1963).
     Originally shipped with a tag-free VERSIONING MODEL note nested right
     here (#1965) — that explanation now lives at the TOP of this doc-block
     instead (it grew a third, PATCH, level and applies to every entry
     below, not just this one).
   - 1.1.0 -> 1.3.0 for the marketing-version/build-number SPLIT plus the
     deliberate `Release: patch` mechanism described at the top of this
     doc-block — an owner-directed minor bump landed together with the
     split itself, so the very first deploy under the new scheme already
     carries a version-line edit in its own committed history. See rule #46
     in .claude/CLAUDE.md for the full contract. */
/* Note: the old "v1.x = local-JSON phase, v2.x = iLyrics dB phase" scheme is
   dead — reads went DB-direct with epic #1010 (there is no local-JSON phase to
   be in), so the major digit no longer encodes a data-source phase. */
$app["Application"]["Version"]["Number"] = "1.8.0";

/* Build number — the git commit count (`git rev-list --count HEAD`): a
 * monotonic, NEVER-RESETTING per-commit build identifier, fully separate
 * from the marketing Version.Number above (marketing-version/build-number
 * split — see that value's doc-block). This is the CFBundleVersion /
 * versionCode class of number — the cross-platform "which exact build is
 * this?" identity — and every display surface renders it with the literal
 * word "build" (e.g. "v1.3.0 · build 1018"), never folded into the semver
 * (and a `Release: patch` bump never touches it — the two move
 * independently). NULL in source; the deploy pipeline injects the real
 * value via sed at deploy time — the same no-commit-back mechanism as the
 * commit SHA/date below — so it is never bumped by hand and never churns
 * git history. An un-injected checkout (local dev) reads NULL and every
 * consumer degrades gracefully. See deploy.yml, step "Inject build info
 * into infoAppVer.php". */
$app["Application"]["Version"]["Build"]["Number"] = NULL;

/* Version name: human-readable release name (e.g., "Hymnal", NULL if unused) */
$app["Application"]["Version"]["Name"] = NULL;

/**
 * Development status: determined from the server's deployment directory.
 *
 * Since all branches deploy from the same source (appWeb/public_html/),
 * the environment is detected from the server-side DOCUMENT_ROOT or
 * SCRIPT_FILENAME path, which reflects the SFTP destination directory:
 *   - Remote path contains "public_html_dev"  → "Alpha"
 *   - Remote path contains "public_html_beta" → "Beta"
 *   - Otherwise (production public_html/)     → NULL (no label)
 *
 * Fallback: checks for a .env-channel file injected by CI/CD.
 */
$serverPath = $_SERVER['DOCUMENT_ROOT'] ?? $_SERVER['SCRIPT_FILENAME'] ?? __DIR__;
$envChannelFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env-channel';
$app["Application"]["Version"]["Development"]["Status"] = match (true) {
    /* Alpha/dev deployment — server path contains "public_html_dev" */
    str_contains($serverPath, 'public_html_dev') => "Alpha",
    /* Beta deployment — server path contains "public_html_beta" */
    str_contains($serverPath, 'public_html_beta') => "Beta",
    /* CI/CD injected channel file fallback */
    file_exists($envChannelFile) => match (trim(file_get_contents($envChannelFile))) {
        'alpha' => "Alpha",
        'beta'  => "Beta",
        default => null,
    },
    /* Production deployment — no development status label */
    default => null,
};

/* --- Repository / Commit Metadata --- */
/* These fields are populated at deploy time by the GitHub Actions pipeline */
/* They default to NULL in source and are replaced via sed during deployment */

/* Full git commit SHA (40 characters) */
$app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Full"] = NULL;

/* Short git commit SHA (7 characters, for display) */
$app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Short"] = NULL;

/* Commit date/time (ISO 8601 format) */
$app["Application"]["Version"]["Repo"]["Commit"]["Date"] = NULL;

/* GitHub URL to the specific commit */
$app["Application"]["Version"]["Repo"]["Commit"]["URL"] = NULL;

/* =========================================================================
 * VENDOR INFORMATION
 * ========================================================================= */

/* Primary vendor/developer name */
$app["Application"]["Vendor"]["Name"] = "iHymns";

/* Primary vendor website URL */
$app["Application"]["Vendor"]["Website"]["URL"] = "https://ihymns.app";

/* Parent company name */
$app["Application"]["Vendor"]["Parent"]["Name"] = "MWBM Partners Ltd";

/* Parent company website URL */
$app["Application"]["Vendor"]["Parent"]["Website"]["URL"] = NULL;

/* =========================================================================
 * COPYRIGHT
 * ========================================================================= */

/* Year copyright protection began */
$app["Application"]["Copyright"]["Year"]["Start"] = "2026";

/**
 * Dynamically compute the copyright year range for display.
 *
 * If the current year is the same as the start year, show just "2026".
 * Otherwise, show "2026–<current year>" (e.g., "2026–2028").
 * This ensures the copyright notice is always current without manual updates.
 */
$currentYear = date('Y');
$app["Application"]["Copyright"]["UseVendor"] = FALSE;
if ($currentYear > $app["Application"]["Copyright"]["Year"]["Start"]) {
    /* Multi-year range: "2026–2028" */
    $app["Application"]["Copyright"]["Year"]["Display"] = $app["Application"]["Copyright"]["Year"]["Start"] . "–" . $currentYear;
} else {
    /* Single year: "2026" */
    $app["Application"]["Copyright"]["Year"]["Display"] = $app["Application"]["Copyright"]["Year"]["Start"];
}

/* Rights statement */
$app["Application"]["Copyright"]["RightsStatement"] = "All Rights Reserved";

/* Full copyright string for display: "Application © 2026 iHymns. All Rights Reserved" (#230)
 * The "Application" prefix distinguishes the software copyright from song copyrights. */
if (isset($app["Application"]["Copyright"]["UseVendor"]) && $app["Application"]["Copyright"]["UseVendor"]) {
    $app["Application"]["Copyright"]["Full"] = "Application &copy; " . $app["Application"]["Copyright"]["Year"]["Display"] . " " . $app["Application"]["Vendor"]["Name"] . ". " . $app["Application"]["Copyright"]["RightsStatement"];
}
else {
    $app["Application"]["Copyright"]["Full"] = "Application &copy; " . $app["Application"]["Copyright"]["Year"]["Display"] . " " . $app["Application"]["Name"] . ". " . $app["Application"]["Copyright"]["RightsStatement"];
}

/* =========================================================================
 * LICENSING — DEVELOPER
 * ========================================================================= */

/* Developer licence type (e.g., "MIT", "Proprietary", NULL) */
$app["Application"]["License"]["Developer"]["Type"] = "Proprietary";

/* Developer licence cost */
$app["Application"]["License"]["Developer"]["Cost"] = NULL;

/* Developer licence agreement URL */
$app["Application"]["License"]["Developer"]["Agreement"]["URL"] = NULL;

/* Developer terms of service URL */
$app["Application"]["License"]["Developer"]["ToSURL"] = NULL;

/* =========================================================================
 * LICENSING — USER / END-USER
 * ========================================================================= */

/* User licence type */
$app["Application"]["License"]["User"]["Type"] = "Freeware";

/* User licence cost */
$app["Application"]["License"]["User"]["Cost"] = "Free";

/* User licence agreement URL */
$app["Application"]["License"]["User"]["Agreement"]["URL"] = NULL;

/* User terms of service URL */
$app["Application"]["License"]["User"]["ToSURL"] = NULL;

/* =========================================================================
 * REPOSITORY INFORMATION
 * ========================================================================= */

/* GitHub repository URL */
$app["Application"]["Repo"]["URL"] = "https://github.com/MWBMPartners/iHymns";

/* GitHub issues URL */
$app["Application"]["Repo"]["Issues"]["URL"] = "https://github.com/MWBMPartners/iHymns/issues";

/* =========================================================================
 * X-POWERED-BY BRANDING (#1906)
 *
 * ELI5: instead of letting the header quietly announce "PHP/8.x" (which tells
 * a scanner exactly which runtime — and which known runtime bugs — we run), we
 * replace it with our OWN name and MARKETING app version (never the separate
 * build number), e.g. "iHymns/1.3.0". It says who we are, not what we're
 * built on.
 *
 * WHY here / WHY a function: the app version is a PHP value injected at deploy
 * time into $app["Application"]["Version"]["Number"] (deploy.yml, #1899), so the
 * ONLY place that knows the real version at runtime is PHP — a static .htaccess
 * can't read it. This file is that single source of truth, so the emitter lives
 * with it. It is a FUNCTION (not an unconditional side-effect) because
 * infoAppVer.php is also required in header-late contexts (admin-footer),
 * non-HTTP contexts (the setup-database CLI probe) and the service worker; those
 * callers must be able to read $app WITHOUT emitting a header. The two
 * scanner-facing entry points (index.php, api.php) call it explicitly right
 * after they load this file.
 *
 * SECURITY: this is BRANDING, not the leak defence. The actual PHP-version
 * fingerprint is suppressed at the source by `expose_php = Off` in the sibling
 * .user.ini, with a mod_headers `edit ^PHP/` in .htaccess as the belt-and-braces
 * for a mod_php host that ignores .user.ini. Advertising our own app version is
 * a deliberate, low-sensitivity disclosure (it is already public in the footer,
 * the PWA manifest and api-docs.yaml) — never the PHP runtime version.
 *
 * @see https://www.php.net/manual/en/function.header.php
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Powered-By
 */
if (!function_exists('ihymns_emit_powered_by_header')) {
    /**
     * Emit `X-Powered-By: <Name>[/<Version>]` for the current response.
     *
     * @param array $app The application-metadata array built above (Name +
     *                    Version.Number are read; both degrade gracefully).
     */
    function ihymns_emit_powered_by_header(array $app): void
    {
        /* Never over an already-flushed response (would emit a PHP warning and
           do nothing), and never on the CLI SAPI (header() is a no-op there —
           the setup-database probe and test harness load this file). */
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        /* Name is a constant identity; Version.Number is the marketing
           version (MAJOR.MINOR.PATCH — the build number is deliberately NOT
           emitted here; it lives in Version.Build.Number, and this header
           is public branding, not a build probe). If the version is somehow
           absent, fall back to the bare app name — still branded, still no
           runtime fingerprint. */
        $name    = (string) ($app['Application']['Name'] ?? 'iHymns');
        $version = $app['Application']['Version']['Number'] ?? null;
        $value   = ($version !== null && $version !== '')
            ? $name . '/' . (string) $version
            : $name;

        /* header() with an existing name REPLACES it, so this also overrides any
           default X-Powered-By PHP itself set (belt-and-braces with expose_php). */
        header('X-Powered-By: ' . $value);
    }
}
