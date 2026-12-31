# Security Policy

iHymns takes the security of its users, contributors and worship communities
seriously. This document explains how to report a vulnerability and summarises
the security model the codebase is built on.

## Reporting a vulnerability

**Please report security issues privately — do not open a public GitHub issue.**

- **Preferred:** use GitHub's **private vulnerability reporting** — on the
  repository, go to **Security → Report a vulnerability** (GitHub Security
  Advisories). This keeps the report confidential until a fix ships.
- Include: what you found, where (file/endpoint/URL), how to reproduce, the
  impact, and any proof-of-concept. Please give us a reasonable window to fix
  before any public disclosure (we aim to acknowledge within a few days).

We will credit reporters who wish to be credited once a fix is released.

## Scope

In scope: the web/PWA application under `appWeb/public_html/` (PHP 8 + the
vanilla-JS PWA), its API (`api.php`,
`manage/editor/api2.php`), the importers, and the build/deploy tooling. The
native Apple/Android apps under `appApple/` and `appAndroid/` are tracked
separately.

Out of scope: third-party services and CDNs (report to the upstream vendor),
denial-of-service via volumetric traffic, and findings that require a
already-compromised admin account.

## Security model (how the app defends itself)

These are enforced conventions; new code must follow them (see
`.claude/CLAUDE.md` rules #5, #8, #19–#21):

- **SQL** — all values are bound via `mysqli` prepared statements
  (`getDbMysqli()` + `bind_param`). String interpolation into SQL is only ever a
  hardcoded constant or an allow-list-validated identifier. A CI guard
  (`bindParamSafe()`) catches placeholder/value mismatches. **PDO is fully
  removed.**
- **Input** — request data (`$_GET`/`$_POST`/`$_COOKIE`/body) is type-coerced or
  allow-list-validated before use; integer identifiers are cast, vocabularies are
  matched against central maps.
- **Output** — DB/user-derived values are escaped with
  `htmlspecialchars(…, ENT_QUOTES, 'UTF-8')` server-side and an `escapeHtml()`
  helper client-side; no `innerHTML = userInput`. Structured-data blocks
  embedded inside a `<script type="application/ld+json">` tag are additionally
  encoded with `JSON_HEX_TAG` — ordinary HTML escaping does not stop a
  `</script>` breakout inside a `<script>` element, so a plain `json_encode()`
  call on its own is not enough there (a missing `JSON_HEX_TAG` on one such
  block was found and closed on 2026-08-30; a tree-derived test now checks
  every such block in the codebase).
- **Authentication** — Bearer token (`tblApiTokens`, SHA-256-hashed) with a
  `SameSite=Lax`, `HttpOnly`, `Secure` cookie fallback (`ihymns_auth`). The
  `manage/*` admin area adopts the API-token session. **The first account
  is made only by `/manage/setup`.** While there are no accounts, sign-up,
  email sign-in and Apple sign-in refuse with 503 and create nothing; the count
  is taken with `SELECT … FOR UPDATE` in the same transaction as the insert.
  **Brute-force throttles on account creation and email-code entry now actually
  engage** (#1906) — a previously-dead registration throttle was wired in, and
  the magic-link/email-code check, which had been per-IP only, gained a
  per-email bucket so a single IP can no longer grind codes across many accounts.
  A **session-fixation** gap on cross-surface admin sign-in is closed (#1906):
  the session id is regenerated (`session_regenerate_id`) when the API-token
  session is adopted into the `manage/*` PHP session, so a pre-planted session
  id cannot survive authentication.
- **Login brute-force — per-IP AND per-account, on both login doors** (#1027).
  On top of the per-IP failure cap, both login surfaces — the public API
  (`api.php` `auth_login`) and the `/manage` admin form
  (`manage/includes/auth.php` `attemptLogin()`) — count failures **per account**
  (keyed on a hash of the submitted username), so an attacker rotating IPs can
  no longer grind one password below the per-IP radar. Both doors derive the
  bucket key from the ONE shared `authLoginAcctKey()` with an identical
  username fold, so guesses split across `/api` and `/manage` draw down a
  single 20/15-min allowance rather than two. The counter advances inside the
  shared unknown-user/wrong-password branch, so it fills identically for real
  and imaginary accounts (no enumeration oracle), and the 429 is byte-identical
  to the per-IP one. Fail-open on a counter-table blip. The email-login-code
  **request** endpoint additionally gained a per-IP flood cap (#1927) — it had
  none, so one IP could trigger real emails to an unbounded list of addresses.
- **CAPTCHA (bot protection) — opt-in, provider-agnostic, dormant by default**
  (#947/#340, `includes/captcha.php`). An admin can switch a challenge
  (Cloudflare Turnstile / hCaptcha / Google reCAPTCHA v2) onto sign-up,
  sign-in, password-reset, email-login and the song-request forms from
  `/manage/configuration`. Verified **server-side** — the provider secret key
  never reaches a browser and is encrypted at rest (`secretSettingKeys()`); the
  siteverify URL is a constant from source (SSRF-safe). The gate is **fail-open
  on infrastructure** (a provider outage never locks a congregation out —
  the rate limits below stay in force underneath) but **fail-closed on the
  challenge** (a missing/invalid token on a gated form is a `403`
  `reason: captcha_required`). It is **entirely dormant and a verified
  byte-identical no-op until an admin configures a provider + both keys and
  ticks a form** — the CSP, the API responses and every page are unchanged on
  an unconfigured install. The challenge raises an attacker's per-attempt cost;
  it does not replace the per-IP / per-account / per-identifier budgets, which
  stack underneath it.
- **CAPTCHA provider-outage grace window — server-observed only, self-closing**
  (#947/#340 outage fallback). Fail-closed-on-missing-token had an asymmetry
  worth stating plainly: during a provider outage the shipped verify fail-open
  already admitted any request carrying *any* non-empty garbage token, while a
  legitimate user whose widget never rendered had no token to send and was the
  only party actually refused. The window closes that gap. While **this
  server's own outbound probes** confirm the provider is unreachable (or is
  rejecting our secret), non-strict gated forms fall back to the pre-CAPTCHA
  defence floor — rate limits, honeypot and daily caps all still enforced.
  Load-bearing properties:
  - **The allow decision derives exclusively from server-side observations**
    (our probes + the transport results of real siteverify calls). No request
    field, header or client hint reaches it — a client-asserted "the widget
    failed" flag would be a universal bypass the moment a bot copied it. The
    anonymous `captcha_widget_health` hint may only bump a counter and ask the
    server to probe sooner; CI asserts no decision function reads a superglobal
    and that the decision has exactly one call site.
  - **Self-closing.** Freshness is re-checked on every decision, so a stale
    "down" never admits — it forces a re-probe first, and the first healthy
    observation resumes enforcement. Probes are globally rate-limited (1 per
    30 s) with 2 s/3 s timeouts, so the window is not an amplification vector.
  - **Opening it requires making the provider unreachable *from this server*** —
    exactly the capability the pre-existing verify-time fail-open already rests
    on. No new attacker capability is introduced.
  - **Nothing is emitted to clients.** No health or "degraded" field appears in
    `app_status` or any response: telling clients the gate is open would be
    telling bots.
  - **Misconfiguration is detected and reported, not tolerated silently.** A
    provider answering `invalid-input-secret`/`missing-input-secret` means our
    stored secret is wrong — every real user would be refused forever with no
    error anywhere. It fails open (a typo must not brick the site), raises an
    admin banner naming the actual remedy, and is recorded under its own state.
    Response-side error codes (a wrong, expired or replayed token) remain
    fail-closed exactly as before.
  - **Per-form opt-out** via `captcha_outage_strict_forms` (CSV, seeded empty):
    a form listed there keeps today's fail-closed behaviour under every state.
- **CAPTCHA break-glass — `includes/CAPTCHA_DISABLED`.** Ticking both `login`
  and `manage_login` puts every route into an admin session behind the
  challenge; if the challenge itself is broken in a way the grace window cannot
  cover, there is otherwise no way in but hand-editing `tblAppSettings`.
  **Recovery:** create an empty file named `CAPTCHA_DISABLED` in
  `appWeb/public_html*/includes/` over the same SFTP access every deploy uses.
  `captchaConfig()` checks for it *before* reading any setting — deliberately,
  since the failure it rescues is "the stored configuration is the problem" —
  and resolves to null, returning the whole feature to its dormant state
  (gates, CSP, `app_status` emit and server-rendered widget alike). Delete the
  file to restore. Custody notes: the directory is denied by `.htaccess` both as
  a rewrite-phase `[F]` on `^includes/` and as an authz-phase `<FilesMatch>` on
  the filename, so it can be neither read nor probed from the web; the file is
  never committed (CI asserts this — shipping it would disable CAPTCHA
  fleet-wide on deploy); and its presence can only ever *downgrade* to the
  pre-CAPTCHA posture, never enable, widen or bypass anything else. Anyone able
  to write into `includes/` already has RCE-adjacent access and needs no CAPTCHA
  bypass.
- **Authorization** — role hierarchy (`user` < `editor` < `admin` <
  `global_admin`) plus a fine-grained **entitlement** system
  (`includes/entitlements.php`, `userHasEntitlement()`); sensitive routes call
  `requireAdmin()`/`requireEditor()`/`userHasEntitlement()`. **Global Admin
  always bypasses the invite-only channel gate** so it can't lock itself out.
  **Org-scoped reads are structurally isolated, not just entitlement-gated**
  (#1861) — `/manage/my-ccli-report`'s only row source refuses to run without a
  non-empty, `tblOrganisationMembers`-derived org-id list, so an org admin can
  never see another organisation's CCLI usage regardless of the entitlement
  check alone; the system-wide `/manage/ccli-report` stays a separate,
  higher-privileged view.
- **CSRF** — state-changing requests are verified by `validateCsrfRequest()`
  (`manage/includes/auth.php`): it passes when EITHER a valid per-session token is
  present OR the request is provably same-origin — it requires the
  `X-Requested-With` header (which a browser cannot set cross-origin without a
  CORS preflight the app never grants) AND any present `Origin`/`Referer` host
  must match `HTTP_HOST`. **Tightened in #1388**: `X-Requested-With` alone no
  longer passes when both `Origin` and `Referer` are absent — a real browser
  sends `Origin` on every non-GET/HEAD request per the Fetch spec, so absent-both
  means "not a browser POST" and the check now falls back to requiring a valid
  session token; the rejection is logged (method + URI) rather than silent.
  Because it does not rely on a token that can go stale in
  a long-lived tab, it closes the intermittent-failure gap while keeping the
  cross-origin door shut. It gates duplicate-songs merge/delete, places-api,
  musician-duplicates merge/dismiss (#1785), publishers CRUD (#93), licence-types
  CRUD and the tiers/restrictions/entitlements gating pages (#1769), the set-list
  share-link mint/update/revoke (#1791), `live_follow_extend` (#1798), the
  editor API `manage/editor/api2.php` (every POST),
  and (2026-08-30 audit finding L-1) the Database Setup dashboard's `?action=`
  links (Install, Apply-all-migrations, Backup, Restore, and every
  per-migration card) — previously the only defence against a forged
  cross-site GET there was the session cookie's `SameSite=Strict` attribute.
- **Custom print layouts are sanitised** (#1767) — uploaded full-page HTML
  layouts (`tblPrintTemplateCustomLayout`) pass through the allowlist HTML/CSS
  sanitiser (`includes/html_sanitizer.php`) on save AND on the server-PDF render
  path: no `<script>`, no event handlers, no `<iframe>`/forms, no external fetch
  (remote images/stylesheets/fonts) survives.
- **The server-PDF endpoint** (`manage/print-pdf.php`, #1767) requires an
  authenticated session and answers **401 JSON** (not a redirect) when absent;
  it sanitises the POSTed document server-side, re-resolves the CCLI copies count
  server-side, and the GPL rendering engine (mPDF) is vendored **outside every
  web docroot** (`appWeb/private_html/lib/pdf/vendor/`).
- **Set-list edit links are 256-bit capability URLs** (#1791) — a link's power
  lives in the `tblSharedSetlists` row (scope, edit audience, revoked flag), not
  in who holds the URL. Each link is revocable per-link, an org can clamp
  "anyone with the link" to "signed-in required", and the server **re-resolves
  the audience on every write** (a `401 {reason:'signin_required'}` contract),
  never trusting the client's claimed audience.
- **The IA fetch client is SSRF-hardened** (#1766) — `includes/ia_client.php` is
  host-bound to archive.org, size-capped with an aborting write-callback, follows
  no redirects, and keeps SSL verification on (the same house pattern as
  `intapps_client.php` / `cuercode_client.php`).
- **Page pictures of an imported book** (#1766) are served only by `/manage/import-file` to signed-in staff with the import permission, with `nosniff` and a sandboxing content policy, and only while the book is still openly downloadable.
- **Outbound admin-configured service URLs are checked against private/internal
  addresses** (2026-08-30 audit finding L-2) — an admin-typed base URL for
  CueRCode, IntApps or the Internet Archive client used to be treated as safe
  purely for being `https://`, regardless of where it actually resolved. A new
  shared core, `includes/network_guard.php`, resolves the host first and
  refuses one that lands on a private (RFC 1918), loopback, or link-local/
  cloud-metadata address (`169.254.169.254`) — closing the gap where a typo or
  a compromised admin account could point an outbound call back at the server's
  own internal network. All three outbound clients call the one shared check;
  the admin-facing save handlers surface a heads-up immediately if a saved URL
  will now be refused. A follow-up review the same day found the guard could
  still be sidestepped by writing the same private address a different way —
  a bracketed IPv6 literal (`[::1]`) or a numeric-decimal/hex form of an IPv4
  address (`2130706433`, `0x7f000001`) both slipped through unrecognised. The
  check now normalises both shapes before classifying the address, closing
  that gap. The webhook sender (`includes/webhooks.php`), which dials URLs
  that outside partners supply, used to carry its own separate copy of this
  check; it now uses the same shared one (#2111), and still connects only to
  an address that the check approved, so a name that changes its answer
  between the check and the connection cannot redirect it. A standing test
  reads every PHP file in the app and fails if it finds the tell-tale signs of
  another separate copy (it cannot recognise every way of writing one).
  Follow-up (review of #2111): the check also refuses a host with a final
  dot (`127.0.0.1.` reaches loopback through curl), a name it cannot look up
  (it fails closed), and the `fec0::/10` and `192.88.99.0/24` ranges. Every
  outbound call sets no proxy, so a server proxy variable cannot route around
  the checked address. The webhook sender converts international names to
  their plain-letters form before checking and pinning, and refuses the
  delivery if curl connected to an address other than the pinned one.
- **Organisation-logo SVG uploads are sanitised by a dedicated, stricter module**
  (#1830) — `includes/svg_sanitizer.php`, separate from and stricter than the
  print-layout sanitiser above (which correctly keeps blocking `<svg>` outright).
  `DOMDocument::loadXML()` with `LIBXML_NONET`, never `LIBXML_NOENT`, the entity
  loader nulled, a pre-parse `<!DOCTYPE`/`<!ENTITY` byte reject **plus** a
  post-parse doctype check (two independent XXE layers), a 10 000-node/64-level
  render-bomb budget, and a 19-element allow-list that **drops** (never unwraps)
  `<script>`, `<style>`, `<foreignObject>`, `<use>`, `<image>`, `<a>`, every SMIL
  element and every filter/mask/pattern element. The only `url()` shape that
  survives anywhere is a same-document `url(#id)`. Logos are served by the
  standalone `org-logo.php` (`default-src 'none'; sandbox` CSP) and are
  **never inlined** — always a plain `<img src>`, now including the app
  header, the Service-Projection corner bug, and the OG-image share card
  (#1840), each resolving through one shared themed resolver rather than
  forking kind/variant logic. The new org **brand colour** (`tblOrganisations
  .BrandColor`) is a strict `#rrggbb`/`#rrggbbaa` allowlist
  (`ihymnsOrgBrandColourNormalise()`) — anything else is rejected outright,
  never stored, never echoed unescaped, never interpolated into CSS/HTML; the
  branded share card additionally reads logo bytes **directly** via
  `orgLogoFetchServeRow()`, never an HTTP self-request back to `org-logo.php`,
  and carries no `&org=` URL parameter — the org is always derived
  server-side from data already resolved, so branding can never be forged
  onto content it doesn't legitimately belong to.
- **Content access** — gated centrally via
  `includes/content_access.php::checkContentAccess()` against
  `tblContentRestrictions` + access tiers + organisation licences (never queried
  ad-hoc from a page). **Server-side enforcement** of access tiers
  (`includes/content_gating.php`, #1353) strips gated fields (lyric body, media)
  from the `song_detail`/`song_data`/`random` API payload by the requester's tier
  capability, with caps resolved from the live `tblAccessTiers` row via an
  extensible registry (`TIER_CAPS`, #1352); as of **#1388** the same strip also
  applies per-song to `songbook_export` (previously entity-gated only — the
  widest lyric leak in the API once gating goes live), and a **second gate**,
  `contentGatingMediaAllowed()`, protects the media **bytes** themselves —
  `/song-media/<id>` (403 on denial) and the offline `bulk_audio` manifest —
  since stripping a media link from a payload hides the affordance but does not
  protect the file, which stays a bookmarkable, guessable-by-id URL. Service-Mode's
  presence-token CCLI unlock now also requires a **live heartbeat** within the
  freshness window, not just an operator-set `IsActive` flag (#1388) — an
  operator's device going offline without a clean session end previously left a
  standing content unlock live for every congregant who had ever joined. It is
  **fail-open and STRICT-safe** (an un-migrated/edge env returns
  data unchanged rather than throwing) and **entirely dormant** — a verified
  no-op — unless `tblAppSettings.content_gating_enabled='1'`. **#1906** closes a
  matching leak on the social share-image endpoint (`og-image.php`), which could
  render copyrighted lyric text onto a share card even while content-locking is
  on.
- **Read rate limiting** — the heaviest sessionless public reads (`song_detail`,
  `search`, `songs_index`, `related_songs`, bulk) carry a fixed-window
  per-requester limit (`includes/read_rate_limit.php`, #1354) — keyed per session
  token where present, else per IP, so a NAT-shared set of devices isn't
  collectively penalised — emitting `429` + `Retry-After`. Window boundaries are
  computed SQL-side (no per-node clock drift). It is **fail-open** (any error or
  an un-migrated `tblReadRateLimit` table allows the request) so it can never take
  the site down, and blunts scraping/volumetric abuse without affecting real
  clients. **#1906** brings further heavy public endpoints under the same
  fixed-window limiter — `og-image`, `random`, `song_of_the_day` and the media
  reads.
- **File / XML handling** — uploaded XML (MusicXML, PPTX, OpenSong, OpenLyrics,
  TTML) is parsed with `LIBXML_NONET` and no entity expansion (XXE/SSRF-safe on
  PHP 8); ZIP imports are read in-memory (no `extractTo`), validate entry names
  against `..`/absolute-path traversal, and enforce per-entry + cumulative
  uncompressed-size caps (decompression-bomb defence). Media uploads MIME-sniff
  the bytes (not the client type) against an allow-list and store by SHA-256.
- **Secrets** — DB credentials, keys and tokens live outside the web root
  (`appWeb/.auth/`, `appWeb/private_html/`) and are never committed. CI scans for
  committed secrets. **Application-runtime secrets stored in the database**
  (e.g. the Sign-in-with-Apple `.p8` key, email-provider credentials) go through
  a dedicated **encrypt-at-rest** engine (`includes/secret_crypto.php`, #1466) —
  each flagged value is stored as a self-describing
  `enc:v1:<alg>:<keyid>:<nonce>:<ciphertext+tag>` envelope (libsodium
  `crypto_secretbox`, AES-256-GCM fallback), with the master key held on the
  filesystem outside every docroot (never in the database itself), so
  disclosure needs **two** separate primitives — a DB read *and* a filesystem
  read. The engine and its readers are **readers-first** and roll out in
  phases; a secret stays legacy plaintext (a verified no-op) until an operator
  provisions the master key on all three docroots and runs the one-shot
  encrypt-in-place migration — see `DEV_NOTES.md`'s operator runbook.
- **CI/CD workflow hardening** — GitHub Actions `run:` steps never interpolate
  attacker-controllable text (e.g. a commit message) via `${{ }}` directly into
  the shell script body, since that pastes the raw text into the script before
  the shell parses anything — a crafted commit message can break out of the
  intended token and run arbitrary commands on a runner holding
  `contents: write` (#1622). Such values are passed through an environment
  variable instead, which the process receives verbatim and the shell never
  re-parses. Workflow YAML itself is linted by `actionlint` in CI.
- **Session hygiene on shared devices** — logging out clears the per-user
  Cache Storage buckets the service worker owns and keys by URL alone (#1388),
  so a subsequent user of a shared/kiosk device isn't served page fragments
  fetched under the previous session. Deliberately spares the offline-download
  and media caches, which represent a deliberate save-for-offline choice by
  the user, not session state.
- **CSP** — the public app sends an enforcing per-request-nonce Content-Security-Policy
  (`script-src 'self' 'nonce-…'`, no `'unsafe-inline'`); SPA fragments must never
  carry executable inline scripts, since a shared-cache fragment cannot carry a
  per-request nonce (CI guard `tests/php/test-fragment-inline-scripts.php`).
  **#1906** extends header coverage to the `manage/*` admin area and the
  social-card endpoint (`og-image.php`), which previously shipped no CSP or
  hardening headers of their own.
- **HTTP-layer hardening** (#1905 / #1906) — an unknown route (a `/wp-admin/`
  scanner probe, any made-up path) now returns a real **404** rather than a soft
  HTTP-200 app shell; the valid-route allow-list is **derived** from the app's
  own pages and CI-locked in step with the client router (#1905). Security
  response headers are emitted **on error responses too** (`Header always set`),
  not just on `200`s. `X-Powered-By` now advertises the app's own
  `iHymns/<version>` identity while the PHP runtime version is suppressed at
  source (`expose_php=Off`), so the stack no longer volunteers its component
  versions to a scanner. An owner/host-gated remainder (`Options -Indexes`,
  `ServerSignature Off`) is still pending an alpha check.
- **Client error telemetry** — uncaught browser errors are beaconed
  (`?action=client_error_report`) to the existing activity log, not a new store.
  Reports are privacy-scrubbed on both the client and the server (bearer tokens,
  64-hex-char strings, and query-string secrets are stripped; stack frames are
  reduced to `pathname:line`), and the beacon is throttled by three independent
  layers — no new PII surface.

## Database backups

Encryption of backup files is **available but off until a global administrator turns it on** (#2521). When on, files are encrypted with libsodium's secretstream in pieces, so a changed, shortened or lengthened file is refused before anything is restored. The key is derived (HKDF-SHA256) from the server's master key file, outside the web folder; a recovery key, shown only after re-entering a password and never stored or logged, opens backups without it. With encryption on and no usable key, no backup is made rather than an unencrypted one. It does not cover the hosting company's own database copies, files already downloaded, or other files on the server.

## Security review cadence

- A **standing pre-PR security review** runs before any PR (input handling,
  bound-param SQL, output escaping, CSRF, authZ, secrets, dangerous functions,
  dependencies, logging).
- Periodic **adversarial multi-agent security audits** sweep the codebase and
  verify each finding before a fix lands (e.g. the 2026-06 audit fixed a critical
  SQL-injection in the EasyWorship importer and a `.mxl` path-traversal). The
  **2026-08-30 audit** covered the whole codebase in two passes. The first
  closed two Low-severity findings (the CSRF gate and the outbound SSRF guard
  described above) plus a batch of accessibility fixes across the favourites,
  link-editor, compare and guided-wizard surfaces, and a coordinated
  colour-contrast pass that fixed five failures affecting admin-area text and
  buttons in Light/System-light mode (dark theme was already unaffected). A
  second, deeper pass the same day closed a stored-XSS gap in a structured-data
  block (described above), widened the SSRF guard to two address forms it had
  missed (also described above), fixed a licence-expiry check that had only
  been enforced on one of two code paths (so an **expired** legacy
  organisation licence could still grant paid-tier access), and completed a
  whole-app WCAG 2.1 AA accessibility review (epic #2027 — 0 Critical, 2 High,
  8 Medium, 10 Low findings, all fixed): raised colour contrast further across
  admin buttons/badges and small text, gave four more pop-up panels a proper
  keyboard focus trap, added real per-record browser-tab titles, added an
  underline to the opt-in "Emphasise Links" accessibility mode so it clears
  text-contrast requirements in both themes, and filled in dozens of smaller
  labelling gaps across the admin area and the classic song editor.

## Dependencies

Third-party libraries and their licences are listed in
[`LICENSING.md`](LICENSING.md). CDN-loaded libraries are pinned to specific
versions with Subresource Integrity where applicable. Dependency updates are
checked against published CVEs.
