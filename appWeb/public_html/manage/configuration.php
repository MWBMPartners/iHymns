<?php

declare(strict_types=1);

/**
 * iHymns — Admin: System Configuration (#768)
 *
 * Global Admin only. v1 ships the Email service section; the page is
 * scaffolded so future system-config sections (CAPTCHA provider,
 * MOTD, ads_enabled, registration_mode, …) can each become an
 * additional accordion without rebuilding form / save / audit
 * plumbing.
 *
 * Settings persist as rows in tblAppSettings (key/value). Each save
 * emits a `app_setting.update` activity-log row with a key list
 * (values redacted for secrets — only the change-set key names are
 * recorded so the audit trail shows "an admin changed SMTP creds at
 * timestamp X" without writing the password into the log).
 *
 * Real send-mechanism landed in #898 via includes/EmailService.php
 * (SendGrid / Mailgun / SES drivers). feature C adds a working SMTP-AUTH
 * driver with provider presets (Microsoft 365 priority, Google Workspace)
 * and DELEGATE / "send-as" support — the From / Sender mailbox can differ
 * from the SMTP login when the provider has granted Send-As. OAuth2 /
 * MailerMatt is the eventual path; today it is SMTP-AUTH + app password.
 * The "Send test email" button posts to test_email and renders the
 * EmailSendResult inline so admins can verify provider config without
 * triggering a real auth flow.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php'; /* #2290 shared <time> element, viewer-local via js/utils/datetime.js */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'environment.php'; // #1233 per-env maintenance
/* #1466 — load the secret-encryption engine (secret_crypto.php) and getAppSetting()
   (maintenance.php) BEFORE the POST handlers run. $saveSetting's encrypt-on-save and
   its `secret_encryption_active` cutover-flag read both depend on these; without the
   top-level load they were dead code (the gate short-circuited on function_exists and
   silently stored secrets as plaintext once encryption is active — #1466 review). The
   engine is required HARD here on purpose: this admin page's save path must fail CLOSED
   (throw), never silently write a cleartext secret. maintenance.php loads it defensively
   for the public read path; this page needs the stronger guarantee. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'secret_crypto.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'content_lock_sites.php'; /* #2419 per-site locking */
/* #1470 W1 — needed for the IHYMNS_SIWA_CLIENT_ID constant (the save_apple
   handler below rejects a pasted Services ID that matches the native App
   ID) and for the two new appleWebLoginEnabledForChannel()-adjacent
   settings this card now manages. No DB/network side effect at require
   time — see that file's own top-of-file docblock. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'apple_siwa.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('manage_configuration', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('manage_configuration');
}
$activePage = 'configuration';

/* #2419 D-133 — the Settings hub. One list of topics (includes/settings-hub.php);
   each topic is a short page showing only its own blocks. The saves, the
   permission check above and the CSRF checks are untouched: a form still posts
   back to this same address (topic included), so a save lands on its own topic. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'settings-hub.php';
$_hubReq = settingsHubResolve($_GET);
/* A save posted to the hub, or to the wrong topic (a stale tab), still has to
   draw its result and any one-time key on the block it belongs to, so the topic
   comes from the posted action when it is known. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $_hubPostTopic = settingsHubTopicForAction((string)($_POST['action'] ?? ''));
    if ($_hubPostTopic !== null) {
        $_hubReq['topic'] = $_hubPostTopic;
        $_hubReq['unknownTopic'] = false;
    }
}
settingsHubSetCurrent($_hubReq['topic']);
$_hubTopic = $_hubReq['topic'] !== null ? SETTINGS_HUB_TOPICS[$_hubReq['topic']] : null;

$db   = getDbMysqli();
$csrf = csrfToken();

/* ----------------------------------------------------------------------
 * Settings model. The list is kept in one place so the form, the
 * save handler, and the audit-log redaction list all stay in sync.
 *
 * `secret` => true: don't echo the current value to the rendered HTML
 * (still saveable; the field shows a placeholder); also redacted from
 * the activity-log details. The on-the-wire POST still carries it
 * (over HTTPS) when the admin actually changes it.
 *
 * #2004 — the four vocabulary arrays that used to be typed HERE now live in
 * `includes/email_options.php` as plain functions, so the "Connect a
 * service" guided wizard's registry (`includes/integration_registry.php`)
 * can build its own Email step from the SAME source instead of typing a
 * second copy (rule #22). This re-point is BYTE-IDENTICAL for every
 * downstream reader on this page: `ihymnsEmailSettingsModel()`'s rows carry
 * a 5th `authShow` element the `save_email` loop below never reads (PHP's
 * `[$label, $type, $secret, $providers]` destructure simply ignores it —
 * see that file's own doc-block for why that's safe), and the three option
 * maps are returned exactly as they were declared inline here.
 * ---------------------------------------------------------------------- */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'email_options.php';
$EMAIL_SETTINGS            = ihymnsEmailSettingsModel();
$EMAIL_AUTH_METHOD_OPTIONS = ihymnsEmailAuthMethodOptions();
$EMAIL_SERVICE_OPTIONS     = ihymnsEmailServiceOptions();
$SMTP_SECURE_OPTIONS       = ihymnsSmtpSecureOptions();

/* ----------------------------------------------------------------------
 * feature C — SMTP provider presets. Selecting one pre-fills host / port /
 * encryption in the UI (client-side JS, below). 'custom' leaves the manual
 * fields as-is. The value is stored only as a hint for the next page load;
 * the authoritative connection details are the host/port/secure fields.
 *
 * The host/port/secure here are also the SINGLE source of truth the JS
 * reads, so adding a provider is a one-line change. (Microsoft 365 is the
 * priority target; Google Workspace second.)
 * ---------------------------------------------------------------------- */
/* #1309 — the preset map now lives in the shared includes/smtp_presets.php so
   EmailService.php reads the SAME host/port/secure when an office365 / gmail
   provider is sent server-side (no drift between UI and sender). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'smtp_presets.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'network_guard.php';
$SMTP_PRESETS = ihymns_smtp_presets();

/* ----------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */
$loadSettings = function (mysqli $db, array $keys): array {
    if (empty($keys)) return [];
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare(
        "SELECT SettingKey, SettingValue FROM tblAppSettings WHERE SettingKey IN ({$placeholders})"
    );
    $stmt->bind_param(str_repeat('s', count($keys)), ...$keys);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $out = [];
    foreach ($rows as $r) {
        $rawVal = (string)$r['SettingValue'];
        /* Decrypt secret-flagged values (#1466) so the form's set/not-set state
           and any non-secret prefill are correct whether the DB holds plaintext
           (pre-cutover) or an enc:v1 envelope (post). Passthrough for plaintext;
           an undecryptable envelope → '' (renders as "not set"). Secret VALUES
           are still never echoed back into the form. */
        if (secretIsEncrypted($rawVal)) {
            $out[$r['SettingKey']] = secretDecrypt($rawVal) ?? '';
        } else {
            $out[$r['SettingKey']] = $rawVal;
        }
    }
    return $out;
};

/* #2006 — one-line delegate to the ALREADY-SHARED setAppSetting() core
   (includes/maintenance.php, added by #1671 F6 for manage/notifications.php's
   VAPID-key write). This closure used to carry its OWN inline copy of the
   encrypt-at-rest decision + the INSERT … ON DUPLICATE KEY UPDATE — a
   second copy of the exact same logic setAppSetting() already implements
   (its own doc-block even anticipated this: "configuration.php now
   delegates here too, so there is ONE rule" — a claim that was NOT yet
   true until this change, rule #26's stale-comment lesson). Discovered
   while wiring the content-gating activation wizard's flip
   (gatingWizardSetFlag(), includes/gating_wizard.php) onto a shared write
   core: rather than adding a THIRD near-identical function, this closure
   now calls the one that already existed (rule #22 — "extract first, use
   second" applies just as much to "another function already does this" as
   to "this page already does this"). Every save_* handler below calls
   $saveSetting exactly as before, so this page's behaviour is
   byte-identical; setAppSetting() itself is unchanged. */
$saveSetting = static function (mysqli $db, string $key, string $value): void {
    setAppSetting($db, $key, $value);
};

/* ----------------------------------------------------------------------
 * POST handlers
 * ---------------------------------------------------------------------- */
$saveSuccess = '';
$keepPreview = null;   /* #2522 — a shorter log keep time waiting for "yes" */
$saveError   = '';
$saveWarning = '';     /* #1304 — non-blocking SSRF heads-up (private/reserved SMTP host) */
$webhookNewDrainKey = null;   /* #1909 — one-shot: a freshly regenerated drain key, shown ONCE */
$langRefreshNewKey  = null;   /* BCP 47 registry plan §3.4 — one-shot: a freshly generated refresh key, shown ONCE */
$testResult  = null;   /* ['ok' => bool, 'message' => string]|null */
/* #2003 — set alongside $saveError inside the CSRF-fail branch below so the
   additive respond=json envelope (§6.3) can tell "CSRF failed" (403) apart
   from "the handler ran and rejected the input" (422) without regex-matching
   $saveError's prose (rule #35 — branch on a status/flag, never a sentence). */
$csrfFailed  = false;
/* #2418 review — set when a handler refuses because the person lacks the permission it needs (the screenshot pause),
   so the respond=json envelope answers 403 and not 422 (rule #35: the status says the KIND of failure). */
$entitlementDenied = false;

/* #1304 — defence-in-depth: does an SMTP host resolve to a private/reserved
   network address? Used to WARN (never block) on save — an admin pointing the
   "Send test email" connect at an internal host (e.g. 127.0.0.1, 169.254.169.254,
   10.x) is a low-risk SSRF surface (admin-gated, SMTP-not-HTTP), so we surface a
   heads-up rather than reject. Returns false for unresolvable hosts (don't warn on
   a typo) and for the public provider endpoints (office365/gmail), so the common
   case never trips. */
/* The yes/no itself is the ONE shared check (rule #49, #2111): this page used to carry its own weaker copy. */
$smtpHostIsPrivate = static fn(string $host): bool => ihymnsHostResolvesPrivate($host);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    /* #2003 — "Connect a service" wizard: live-test branch. An early,
       self-contained JSON-in/JSON-out branch (the external-link-types.php
       `wizard_create_type` shape, #1992) that runs BEFORE the classic
       dispatch below and gates on validateCsrfRequest() (rule #29) rather
       than the baked-token validateCsrf() the classic dispatch still uses —
       the wizard modal can sit open for a while before an admin clicks
       "Test connection", and a long-open page must not sporadically 403 on
       a rotated/GC'd session token. validateCsrfRequest() requires the
       X-Requested-With header (a browser cannot set it cross-origin without
       a CORS preflight this server never grants) OR a still-valid session
       token — a classic form POST from this page never sends that header,
       so its own validateCsrf()-gated path below is completely unaffected
       by this branch existing.
       The response carries STRUCTURAL status keys + numbers ONLY — never a
       secret, never provider prose the client would regex-match (rule #35).
       Mapped 'web_only:configuration-secrets' in
       tests/php/test-manage-action-api-coverage.php — a live-connectivity
       diagnostic for the server's OWN saved credentials has no native-app
       use, the same reasoning already covers captcha_probe/test_email. */
    if ((string)($_POST['action'] ?? '') === 'integration_test') {
        header('Content-Type: application/json; charset=UTF-8');
        if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            echo json_encode(['error' => 'CSRF check failed — please retry.']);
            exit;
        }
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'integration_registry.php';
        $integrationKey = (string)($_POST['integration'] ?? '');
        if (!in_array($integrationKey, array_keys(integrationRegistry()), true)) {
            http_response_code(422);
            echo json_encode(['error' => 'Unknown integration.']);
            exit;
        }
        try {
            $result = integrationTestDispatch($integrationKey, $db);
            /* configState read-back (rule #35/#40): re-resolve via the SAME
               resolvers the cards use, so the wizard's confirm step can
               never disagree with actual runtime behaviour. */
            $result['configState'] = integrationConfigState($integrationKey);
            echo activityLogJsonEncode($result);
        } catch (\Throwable $e) {
            error_log('[manage configuration integration_test] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Test failed unexpectedly.']);
        }
        exit;
    }

    /* #2003 rule #29 — widened from the bare validateCsrf() to
       validateCsrfRequest(): a STRICT superset (still accepts a valid
       session token — a classic form submit from this page carries no
       X-Requested-With header, so its behaviour is byte-identical) that
       also accepts a same-origin AJAX request (X-Requested-With present +
       any Origin/Referer host matching this one). The wizard's SAVE step
       (§6.3's respond=json envelope) is the reason this needed widening:
       without it, a long-open wizard modal would inherit the exact
       sporadic-403-on-a-stale-baked-token failure mode rule #29 exists to
       fix. */
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        $csrfFailed = true;
        $saveError  = 'CSRF token invalid — refresh the page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save_email') {
            $changedKeys = [];
            try {
                foreach ($EMAIL_SETTINGS as $key => [$label, $type, $secret, $providers]) {
                    if (!array_key_exists($key, $_POST)) continue;
                    $value = trim((string)$_POST[$key]);
                    /* Service is constrained to the option list. */
                    if ($key === 'email_service' && !isset($EMAIL_SERVICE_OPTIONS[$value])) {
                        $value = 'none';
                    }
                    if ($key === 'email_smtp_secure' && !isset($SMTP_SECURE_OPTIONS[$value])) {
                        $value = 'tls';
                    }
                    /* feature C — preset constrained to the known keys;
                       anything else (incl. a tampered POST) → 'custom'. */
                    if ($key === 'email_smtp_preset' && !isset($SMTP_PRESETS[$value])) {
                        $value = 'custom';
                    }
                    /* #1311 — auth method constrained to the option list. */
                    if ($key === 'email_auth_method' && !isset($EMAIL_AUTH_METHOD_OPTIONS[$value])) {
                        $value = 'smtp';
                    }
                    /* #1311 — service-account JSON must be valid + carry the
                       fields the Gmail-API driver needs (client_email +
                       private_key) before it can reach EmailService. Empty is
                       allowed (secret blank-skip below keeps the existing key). */
                    if ($key === 'email_gmail_sa_json' && $value !== '') {
                        $sa = json_decode($value, true);
                        if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) {
                            throw new \RuntimeException('Service-account JSON is not valid — it must be the downloaded key file containing "client_email" and "private_key".');
                        }
                    }
                    /* feature C — delegate / send-as address. Empty is
                       allowed (means "no delegate, use the generic From");
                       a non-empty value MUST be a syntactically valid email
                       or the save is rejected, so a bad address can never
                       reach the From / MAIL FROM in EmailService. */
                    if ($key === 'email_smtp_from_address' && $value !== ''
                        && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                        throw new \RuntimeException('Send-as / From address is not a valid email address.');
                    }
                    /* Empty password fields mean "leave existing value"
                       (the form doesn't echo current secrets back, so
                       a blank submission is the user not editing). */
                    if ($secret && $value === '') continue;
                    $saveSetting($db, $key, $value);
                    $changedKeys[] = $key;
                }
                if (function_exists('logActivity')) {
                    logActivity(
                        'app_setting.update',
                        'app_setting',
                        'email_service',
                        ['keys' => $changedKeys],
                        'success'
                    );
                }
                $saveSuccess = 'Email configuration saved (' . count($changedKeys) . ' field' . (count($changedKeys) === 1 ? '' : 's') . ' updated).';
                /* #1304 — SSRF heads-up (never blocks): if the EFFECTIVE SMTP host
                   (posted host, or the preset default for office365/gmail) resolves
                   to a private/reserved range, flag it. Public provider endpoints
                   never trip this; only a custom internal host does. Plain text —
                   the render escapes it. */
                $svc = (string)($_POST['email_service'] ?? '');
                if (in_array($svc, ['smtp', 'office365', 'gmail'], true)) {
                    $effHost = trim((string)($_POST['email_smtp_host'] ?? ''));
                    if ($effHost === '' && isset($SMTP_PRESETS[$svc])) {
                        $effHost = (string)$SMTP_PRESETS[$svc]['host'];
                    }
                    if ($effHost !== '' && $smtpHostIsPrivate($effHost)) {
                        $saveWarning = 'Heads-up: the SMTP host “' . $effHost . '” resolves to a '
                            . 'private/reserved network address. That is allowed, but if it is not a '
                            . 'deliberate internal relay, double-check it — “Send test email” will connect to it.';
                    }
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_email] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'test_email') {
            /* Real send (#898) — replaces the previous stub. #2004 moved
               this branch's body into the reusable
               EmailService::deliveryTest()/deliveryTestMessage() pair (rule
               #22/#35 — a single core, never a second copy) so the "Connect
               a service" wizard's own email test
               (integrationTestEmail(), includes/integration_registry.php)
               calls the SAME send, never a forked one. deliveryTest() opens
               with EmailService::resetCache() (the save_email branch above
               may have just changed the provider config in this same
               request) and reproduces the exact three gates + real send
               this branch always ran; deliveryTestMessage() reproduces the
               four possible sentences byte-for-byte. The EmailSendResult is
               still mirrored into this page's alert, and
               EmailService::send() still writes the structured email.send
               row into tblActivityLog — nothing about WHAT happens changed,
               only where the logic lives. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'EmailService.php';
            $r = EmailService::deliveryTest(trim((string)($currentUser['email'] ?? '')));
            $testResult = ['ok' => $r['ok'], 'message' => EmailService::deliveryTestMessage($r)];
        } elseif ($action === 'save_maintenance') {
            /* System maintenance mode (WS-K #1021). Toggles the public site
               into a 503 maintenance landing page; /manage stays reachable
               (separate entry point) so this can always be turned back off. */
            try {
                /* #1233 — per-environment maintenance. The shared DB means each
                   env keys its own flags; this form toggles the CURRENT env only.
                   Manage another env from its own /manage. */
                $env      = ihymns_environment();
                $mmVal    = ((string)($_POST['maintenance_mode'] ?? '0')) === '1' ? '1' : '0';
                $msgVal   = mb_substr(trim((string)($_POST['maintenance_message'] ?? '')), 0, 500);
                $allowVal = ((string)($_POST['maintenance_allow_admins'] ?? '0')) === '1' ? '1' : '0';
                /* Auto-refresh interval for the maintenance 503 page (#1276
                   feature A). Coerce to int and clamp to the same [30, 3600]
                   range maintenanceRefreshSeconds() enforces on read, so a
                   hand-edited or out-of-range POST can never store a value the
                   page would have to defend against again. */
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';
                $refreshIn  = filter_var((string)($_POST['maintenance_refresh_seconds'] ?? ''), FILTER_VALIDATE_INT);
                $refreshVal = $refreshIn === false
                    ? MAINTENANCE_REFRESH_DEFAULT
                    : max(MAINTENANCE_REFRESH_MIN, min(MAINTENANCE_REFRESH_MAX, (int)$refreshIn));
                $saveSetting($db, 'maintenance_mode_' . $env, $mmVal);
                $saveSetting($db, 'maintenance_message_' . $env, $msgVal);
                $saveSetting($db, 'maintenance_allow_admins_' . $env, $allowVal);
                $saveSetting($db, 'maintenance_refresh_seconds_' . $env, (string)$refreshVal);
                if (function_exists('logActivity')) {
                    logActivity(
                        'app_setting.update',
                        'app_setting',
                        'maintenance_mode_' . $env,
                        ['keys' => ['maintenance_mode_' . $env, 'maintenance_message_' . $env, 'maintenance_allow_admins_' . $env, 'maintenance_refresh_seconds_' . $env], 'enabled' => $mmVal === '1'],
                        'success'
                    );
                }
                $saveSuccess = $mmVal === '1'
                    ? ('Maintenance mode is now ON for ' . $env . ' — that environment\'s public site shows a maintenance page; /manage stays open so you can turn it off.')
                    : ('Maintenance mode is now OFF for ' . $env . ' — its public site is live again.');
            } catch (\Throwable $e) {
                error_log('[manage configuration save_maintenance] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_apple') {
            /* Apple native app — Team ID (#1401) + Sign in with Apple Key ID
               and .p8 private key (#1402). Three tblAppSettings rows, no
               schema change:
                 - apple_team_id           (#1401, existing) — the AASA
                   responder (.well-known/apple-app-site-association.php)
                   reads it via getAppSetting('apple_team_id', null) and
                   falls back to an obviously-fake 'TEAMID' placeholder when
                   unset.
                 - apple_siwa_key_id       (#1402, NEW) — the SIWA key's Key
                   ID, used as the ES256 client_secret's `kid` header
                   (includes/apple_siwa.php::appleSiwaBuildClientSecret()).
                 - apple_siwa_private_key  (#1402, NEW, SECRET) — the
                   downloaded .p8's raw contents. auth_apple's RS256
                   identity-token VERIFY needs NONE of these three (Apple's
                   JWKS is public) — only the best-effort refresh-token
                   exchange (auth_apple) and Apple-side revoke
                   (account_delete) need the trio, and both degrade
                   gracefully (skip the step) while it is unset, so sign-in
                   and deletion both keep working the moment this card is
                   saved with just the Team ID, or before it is saved at all.
               This is the ONE place the owner sets any of them — never
               hard-code an Apple credential in source. */
            try {
                /* Apple Team IDs / Key IDs are exactly 10 uppercase
                   alphanumeric characters (e.g. "ABCDE12345") — validate the
                   shape so a pasted mistake (extra whitespace, a bundle id
                   instead of the Team ID, etc.) is caught here rather than
                   silently producing a broken AASA appID / client_secret.
                   Empty clears the setting back to the "unset" state. */
                $teamIdVal = strtoupper(trim((string)($_POST['apple_team_id'] ?? '')));
                if ($teamIdVal !== '' && !preg_match('/^[A-Z0-9]{10}$/', $teamIdVal)) {
                    throw new \RuntimeException('Apple Team ID must be exactly 10 letters/digits (e.g. "ABCDE12345"), or left blank.');
                }

                $keyIdVal = strtoupper(trim((string)($_POST['apple_siwa_key_id'] ?? '')));
                if ($keyIdVal !== '' && !preg_match('/^[A-Z0-9]{10}$/', $keyIdVal)) {
                    throw new \RuntimeException('SIWA Key ID must be exactly 10 letters/digits (e.g. "ABCDE12345"), or left blank.');
                }

                /* Secret field — a BLANK submission means "leave the
                   existing value alone" (the form never echoes the current
                   key back), mirroring the email_gmail_sa_json convention
                   elsewhere on this page. A NON-blank value must parse as a
                   PKCS#8 EC PRIVATE KEY on the P-256 curve — that is exactly
                   the shape Apple issues a "Sign in with Apple" key as;
                   anything else (an RSA key, a public key, the DIFFERENT
                   App Store Connect API deploy key, garbage) is rejected
                   with a specific message so a paste mistake is caught here
                   rather than surfacing later as a silent
                   skipped_no_key/"could not build client secret" on
                   production. */
                $privateKeyRaw = (string)($_POST['apple_siwa_private_key'] ?? '');
                $privateKeyVal = null; /* null = "don't touch the stored value" */
                if (trim($privateKeyRaw) !== '') {
                    $candidate = trim($privateKeyRaw);
                    if (!str_starts_with($candidate, '-----BEGIN PRIVATE KEY-----')) {
                        throw new \RuntimeException('SIWA private key must be the raw .p8 file contents, starting with "-----BEGIN PRIVATE KEY-----" (paste the ENTIRE downloaded file, including the BEGIN/END lines).');
                    }
                    $parsedKey = @openssl_pkey_get_private($candidate);
                    if ($parsedKey === false) {
                        throw new \RuntimeException('SIWA private key could not be parsed — check you pasted the complete, unmodified .p8 file contents.');
                    }
                    $keyDetails = @openssl_pkey_get_details($parsedKey);
                    $curveName  = is_array($keyDetails) ? ($keyDetails['ec']['curve_name'] ?? null) : null;
                    $isEcP256   = is_array($keyDetails)
                        && ($keyDetails['type'] ?? null) === OPENSSL_KEYTYPE_EC
                        && ($curveName === 'prime256v1' || $curveName === 'secp256r1');
                    if (!$isEcP256) {
                        throw new \RuntimeException('SIWA private key must be an EC P-256 key (the .p8 Apple issues for a "Sign in with Apple" key) — this parsed as a different key type. Do NOT paste the App Store Connect API deploy key (APPLE_ASC_KEY_P8) here; that is a separate, unrelated key.');
                    }
                    $privateKeyVal = $candidate;
                }

                /* #1470 W1 — Sign in with Apple for WEB. Two NON-secret
                   companion settings: the Services ID is public-by-definition
                   (same visibility class as the native bundle id above), and
                   the channel allow-list is just a rollout dial — neither
                   needs the secret=true / blank-means-keep convention the
                   private key above uses; both are safe to echo back into
                   the form and are saved every submit (never "leave blank to
                   keep"), matching apple_team_id/apple_siwa_key_id's own
                   always-overwrite behaviour just above. */
                $servicesIdVal = trim((string)($_POST['apple_siwa_services_id'] ?? ''));
                if ($servicesIdVal !== '') {
                    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-]{0,254}$/', $servicesIdVal)) {
                        throw new \RuntimeException('Apple Services ID doesn\'t look like a valid identifier (letters/digits/dot/hyphen, starting with a letter or digit, e.g. "app.ihymns.web").');
                    }
                    if ($servicesIdVal === IHYMNS_SIWA_CLIENT_ID) {
                        throw new \RuntimeException('That is the NATIVE App ID ("' . IHYMNS_SIWA_CLIENT_ID . '") — Sign in with Apple for web needs a SEPARATE Services ID (e.g. "app.ihymns.web"), not the App ID reused here.');
                    }
                }

                /* Channel allow-list — each comma-separated token must be one
                   of the three canonical channels (ihymns_environment()'s
                   return values) or the single literal "all". Anything else
                   (a typo, a stray docroot hostname pasted here by mistake)
                   is rejected outright rather than silently ignored, since a
                   token that never matches would look "saved" but do nothing. */
                $webLoginEnabledVal = trim((string)($_POST['apple_web_login_enabled'] ?? ''));
                if ($webLoginEnabledVal !== '') {
                    $validChannelTokens = ['alpha', 'beta', 'production', 'all'];
                    $webChannelTokens = array_values(array_filter(array_map('trim', explode(',', $webLoginEnabledVal)), static fn(string $t): bool => $t !== ''));
                    foreach ($webChannelTokens as $tok) {
                        if (!in_array(strtolower($tok), $validChannelTokens, true)) {
                            throw new \RuntimeException('Web login channel allow-list must be a comma-separated list of "alpha", "beta", "production", or "all" — "' . $tok . '" is none of those.');
                        }
                    }
                    /* Normalise to lowercase for storage — appleWebLoginEnabledForChannel()'s
                       PURE core already lowercases on read, but storing it
                       normalised keeps the admin-echoed value and the raw
                       tblAppSettings row identical (no surprise casing on
                       the next page load). */
                    $webLoginEnabledVal = implode(',', array_map('strtolower', $webChannelTokens));
                }

                /* #1429 C4 — APNs Auth Key (Live Activities push bridge,
                   #1410/#1429). A THIRD, SEPARATE Apple key from the SIWA
                   one above (same Apple Developer Team, different purpose:
                   this one signs APNs provider-authentication JWTs, not
                   Sign-in-with-Apple client_secrets) — validated with the
                   IDENTICAL "must parse as EC P-256" guard, and the
                   IDENTICAL blank-means-keep secret convention, as the SIWA
                   private key just above. Reusing apple_team_id (no second
                   Team ID setting — see includes/apns.php::apnsCredentials()'s
                   own docblock for why). Entirely dormant until BOTH this
                   Key ID and this .p8 are saved (apnsConfigured() stays
                   false otherwise, so apnsSend() keeps returning
                   'not_configured' regardless of anything else). */
                $apnsKeyIdVal = strtoupper(trim((string)($_POST['apple_apns_key_id'] ?? '')));
                if ($apnsKeyIdVal !== '' && !preg_match('/^[A-Z0-9]{10}$/', $apnsKeyIdVal)) {
                    throw new \RuntimeException('APNs Key ID must be exactly 10 letters/digits (e.g. "ABCDE12345"), or left blank.');
                }

                $apnsPrivateKeyRaw = (string)($_POST['apple_apns_private_key'] ?? '');
                $apnsPrivateKeyVal = null; /* null = "don't touch the stored value" */
                if (trim($apnsPrivateKeyRaw) !== '') {
                    $apnsCandidate = trim($apnsPrivateKeyRaw);
                    if (!str_starts_with($apnsCandidate, '-----BEGIN PRIVATE KEY-----')) {
                        throw new \RuntimeException('APNs private key must be the raw .p8 file contents, starting with "-----BEGIN PRIVATE KEY-----" (paste the ENTIRE downloaded file, including the BEGIN/END lines).');
                    }
                    $apnsParsedKey = @openssl_pkey_get_private($apnsCandidate);
                    if ($apnsParsedKey === false) {
                        throw new \RuntimeException('APNs private key could not be parsed — check you pasted the complete, unmodified .p8 file contents.');
                    }
                    $apnsKeyDetails = @openssl_pkey_get_details($apnsParsedKey);
                    $apnsCurveName  = is_array($apnsKeyDetails) ? ($apnsKeyDetails['ec']['curve_name'] ?? null) : null;
                    $apnsIsEcP256   = is_array($apnsKeyDetails)
                        && ($apnsKeyDetails['type'] ?? null) === OPENSSL_KEYTYPE_EC
                        && ($apnsCurveName === 'prime256v1' || $apnsCurveName === 'secp256r1');
                    if (!$apnsIsEcP256) {
                        throw new \RuntimeException('APNs private key must be an EC P-256 key (an "Apple Push Notifications service (APNs)" key) — this parsed as a different key type. Do NOT paste the SIWA key or the App Store Connect API deploy key here; those are separate, unrelated keys.');
                    }
                    $apnsPrivateKeyVal = $apnsCandidate;
                }

                $changedKeys = ['apple_team_id', 'apple_siwa_key_id'];
                $saveSetting($db, 'apple_team_id', $teamIdVal);
                $saveSetting($db, 'apple_siwa_key_id', $keyIdVal);
                if ($privateKeyVal !== null) {
                    $changedKeys[] = 'apple_siwa_private_key';
                    $saveSetting($db, 'apple_siwa_private_key', $privateKeyVal);
                }
                $changedKeys[] = 'apple_siwa_services_id';
                $saveSetting($db, 'apple_siwa_services_id', $servicesIdVal);
                $changedKeys[] = 'apple_web_login_enabled';
                $saveSetting($db, 'apple_web_login_enabled', $webLoginEnabledVal);
                $changedKeys[] = 'apple_apns_key_id';
                $saveSetting($db, 'apple_apns_key_id', $apnsKeyIdVal);
                if ($apnsPrivateKeyVal !== null) {
                    $changedKeys[] = 'apple_apns_private_key';
                    $saveSetting($db, 'apple_apns_private_key', $apnsPrivateKeyVal);
                }

                if (function_exists('logActivity')) {
                    logActivity(
                        'app_setting.update',
                        'app_setting',
                        'apple_team_id',
                        ['keys' => $changedKeys], /* key NAMES only — the private key value is never logged */
                        'success'
                    );
                }
                $saveSuccess = 'Apple native app settings saved.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_apple] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_native_apps') {
            /* Native app store IDs (#1403/#1462) — Apple App Store /
               Google Play / Amazon Appstore. Moves this OUT of the
               APP_CONFIG['native_apps'] code constant into tblAppSettings
               so the owner can set/change store IDs without a deploy.
               index.php reads these three keys FIRST via getAppSetting(),
               falling back to the constant only when unset.

               Each field accepts either a bare ID/package/ASIN or a full
               store URL — ihymnsParseAppStoreId() (includes/config.php) is
               the SAME parser verifyAppStoreApp() uses to resolve the
               saved value later, so what's accepted here can never
               disagree with what the public site does with it. Only the
               parsed, CANONICAL id is ever stored — never the admin's raw
               pasted string — and a value that doesn't match the
               platform's expected shape at all is rejected outright
               (nothing free-form ever reaches tblAppSettings). Blank
               clears the setting back to "unset" (falls back to the
               APP_CONFIG constant, or hides that platform's banner). */
            try {
                $NATIVE_APP_FIELDS = [
                    'native_app_ios'     => ['ios',     'Apple App Store'],
                    'native_app_android' => ['android', 'Google Play'],
                    'native_app_amazon'  => ['amazon',  'Amazon Appstore'],
                ];
                $parsedValues = [];
                foreach ($NATIVE_APP_FIELDS as $settingKey => [$platform, $label]) {
                    if (!array_key_exists($settingKey, $_POST)) continue;
                    $raw = trim((string)$_POST[$settingKey]);
                    if ($raw === '') {
                        $parsedValues[$settingKey] = '';
                        continue;
                    }
                    $appId = ihymnsParseAppStoreId($platform, $raw);
                    if ($appId === null) {
                        throw new \RuntimeException(
                            $label . ' value doesn\'t look like a valid ID/package/ASIN or store URL — check it and try again.'
                        );
                    }
                    $parsedValues[$settingKey] = $appId;
                }

                $changedKeys = [];
                foreach ($parsedValues as $settingKey => $val) {
                    $saveSetting($db, $settingKey, $val);
                    $changedKeys[] = $settingKey;
                }

                if (function_exists('logActivity')) {
                    logActivity(
                        'app_setting.update',
                        'app_setting',
                        'native_app_ios',
                        ['keys' => $changedKeys],
                        'success'
                    );
                }
                $saveSuccess = 'Native app store settings saved.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_native_apps] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_feature_gating') {
            /* #1481 — the two-flag nested topology for server-side content
               gating. `content_gating_enabled` previously had NO admin-UI
               control anywhere (it could only be flipped directly in
               tblAppSettings or via a raw SQL statement — see the hint text
               on /manage/restrictions); P2 gives it one here, alongside the
               NEW `feature_gating_rules_enabled` flag that gates the
               composable enforcement-rules loop (includes/gating_rules.php's
               gatingRulesApply(), called from contentGatingApply()).
               Rules only ever fire when BOTH flags are '1' — this form can
               flip either independently, so an admin can turn content gating
               on for the built-in seven caps while keeping the newer rules
               engine off, or vice versa (though the rules engine is itself
               a no-op without content_gating_enabled='1' too). */
            try {
                /* hidden 0 before each checkbox so an unchecked box still posts a value */
                /* #2419 (D-132): content locking is ONE tick per SITE now. Writing goes
                   through the one core (it keeps the old single value as a safe mirror). */
                $cgSitesPosted = $_POST['content_gating_sites'] ?? [];
                $cgSites = contentLockSetSites($db, is_array($cgSitesPosted) ? $cgSitesPosted : []);
                $cgVal = $cgSites !== [] ? '1' : '0';
                $frVal = ((string)($_POST['feature_gating_rules_enabled'] ?? '0')) === '1' ? '1' : '0';
                $saveSetting($db, 'feature_gating_rules_enabled', $frVal);
                if (function_exists('logActivity')) {
                    logActivity(
                        'app_setting.update',
                        'app_setting',
                        'content_gating_enabled',
                        [
                            'keys'                          => ['content_gating_channels', 'feature_gating_rules_enabled'],
                            'content_gating_sites'          => $cgSites,
                            'content_gating_enabled'        => $cgVal === '1',
                            'feature_gating_rules_enabled'  => $frVal === '1',
                        ],
                        'success'
                    );
                }
                $saveSuccess = 'Feature-gating flags saved — content locking is '
                    . ($cgSites === [] ? 'OFF on every site' : 'ON for: ' . implode(', ', array_map(static fn(string $s): string => CONTENT_LOCK_SITE_LABELS[$s], $cgSites)))
                    . ', enforcement rules are '
                    . ($frVal === '1' ? 'ON' : 'OFF') . '.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_feature_gating] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_import_approval') {
            /* #1766, D-185 — who may approve a correction that book import proposes. Global Admins only,
               whatever manage_configuration has been given to. Read and applied through the one function
               in lyrics_review_queue.php (rule #35). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'lyrics_review_queue.php';
            $posted = (string)($_POST['import_approval_rule'] ?? '');
            if (($currentUser['role'] ?? '') !== 'global_admin') {
                $saveError = 'Only a Global Admin can change who may approve corrections.';
            } elseif (!in_array($posted, IMPORT_APPROVAL_RULES, true)) {
                $saveError = 'Choose who may approve corrections.';
            } else {
                try {
                    $saveSetting($db, IMPORT_APPROVAL_SETTING_KEY, $posted);
                    if (function_exists('logActivity')) {
                        logActivity('app_setting.update', 'app_setting', IMPORT_APPROVAL_SETTING_KEY, ['rule' => $posted], 'success');
                    }
                    $saveSuccess = 'Saved. An imported correction may be approved by '
                        . ($posted === 'one_admin' ? 'one administrator, who may be the sender.' : 'a second administrator, never the sender.');
                } catch (\Throwable $e) {
                    error_log('[manage configuration save_import_approval] ' . $e->getMessage());
                    $saveError = 'Save failed: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'save_editor_autosave') {
            /* #2287 (D-024) — per-channel switch for editor auto-save, plus the wait.
               Same house shape as save_cross_site_sync: the ticked subset of
               {alpha,beta,production} stored as CSV, 'none' (never '') when nothing is
               ticked. Off by default. The wait is shared by all channels and clamped
               10..120. The page's CSRF check and manage_configuration entitlement above
               already cover this action. Keys come from editor_save_policy.php (rule #35). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'editor_save_policy.php';
            try {
                /* Posted name deliberately differs from the settings-key literal. */
                $postedAsChans = (array)($_POST['editor_autosave_ch'] ?? []);
                $validAsChans  = ['alpha', 'beta', 'production'];
                $asChansOut    = [];
                foreach ($postedAsChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validAsChans, true) && !in_array($c, $asChansOut, true)) {
                        $asChansOut[] = $c;
                    }
                }
                $asCsv   = $asChansOut === [] ? 'none' : implode(',', $asChansOut);
                $asDelay = editorAutosaveDelayClamp((string)($_POST['editor_autosave_delay'] ?? ''));
                $saveSetting($db, EDITOR_AUTOSAVE_SETTING_KEY, $asCsv);
                $saveSetting($db, EDITOR_AUTOSAVE_DELAY_KEY, (string)$asDelay);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', EDITOR_AUTOSAVE_SETTING_KEY,
                        ['channels' => $asCsv, 'delaySeconds' => $asDelay], 'success');
                }
                $asNameFor = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                $saveSuccess = 'Saved. Auto-save is on for: '
                    . ($asChansOut === [] ? 'none' : implode(', ', array_map($asNameFor, $asChansOut)))
                    . '. Other channels save only when someone presses Save. It waits '
                    . $asDelay . ' seconds after the last change.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_editor_autosave] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_intappsapi') {
            /* #1725/#1728/#1732 — MWBM-IntAppsAPI gateway credentials + the
               per-channel enablement allow-list. Requires intapps_client.php
               for the setting-key constants (rule #35 — one source of truth
               for the literal key names) and for the post-save
               intappsEnabled()/intappsConfig() re-read that drives the
               stress-test remedy 8 warning below. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'intapps_client.php';
            try {
                /* Channel allow-list — IDENTICAL validation to
                   apple_web_login_enabled above (same token set, same
                   normalise-to-lowercase-on-save), because it is the SAME
                   per-channel-canary mechanism (stress-test remedy 2): a
                   typo'd token would look "saved" but silently never match
                   any real channel. */
                $enabledChannelsVal = trim((string)($_POST[INTAPPS_SETTING_ENABLED_CHANNELS] ?? ''));
                if ($enabledChannelsVal !== '') {
                    $validChannelTokens = ['alpha', 'beta', 'production', 'all'];
                    $intappsChannelTokens = array_values(array_filter(array_map('trim', explode(',', $enabledChannelsVal)), static fn(string $t): bool => $t !== ''));
                    foreach ($intappsChannelTokens as $tok) {
                        if (!in_array(strtolower($tok), $validChannelTokens, true)) {
                            throw new \RuntimeException('IntAppsAPI enabled channels must be a comma-separated list of "alpha", "beta", "production", or "all" — "' . $tok . '" is none of those.');
                        }
                    }
                    $enabledChannelsVal = implode(',', array_map('strtolower', $intappsChannelTokens));
                }

                /* base_url — https:// ONLY from this admin form (stress-test
                   remedy 10). The http://127.0.0.1 loopback carve-out that
                   makes the local stub-gateway fixture testable is a
                   SEPARATE tblAppSettings row (intappsapi_allow_loopback)
                   that this page deliberately never exposes a control for —
                   it is set directly by the test fixture / a local operator
                   via SQL, never a checkbox a production admin could tick by
                   mistake. */
                $baseUrlVal = trim((string)($_POST[INTAPPS_SETTING_BASE_URL] ?? ''));
                if ($baseUrlVal === '') {
                    $baseUrlVal = INTAPPS_DEFAULT_BASE_URL;
                }
                if (!str_starts_with($baseUrlVal, 'https://')) {
                    throw new \RuntimeException('IntAppsAPI base URL must start with "https://" (this form never accepts http://).');
                }

                $appSlugVal = trim((string)($_POST[INTAPPS_SETTING_APP_SLUG] ?? ''));
                if ($appSlugVal === '') {
                    $appSlugVal = INTAPPS_DEFAULT_APP_SLUG;
                }
                if (!preg_match('/^[A-Za-z0-9_-]{1,50}$/', $appSlugVal)) {
                    throw new \RuntimeException('IntAppsAPI app slug must be 1-50 letters/digits/hyphen/underscore.');
                }

                $appUuidVal = trim((string)($_POST[INTAPPS_SETTING_APP_UUID] ?? ''));
                if ($appUuidVal !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $appUuidVal)) {
                    throw new \RuntimeException('IntAppsAPI app UUID must be a standard UUID (e.g. "11111111-2222-3333-4444-555555555555"), or left blank.');
                }

                /* Secrets — blank means "leave the existing value alone",
                   the SAME convention every other secret field on this page
                   uses (SMTP password, SIWA/APNs private keys, ...). */
                $apiKeyRaw = trim((string)($_POST[INTAPPS_SETTING_API_KEY] ?? ''));
                $hmacSecretRaw = trim((string)($_POST[INTAPPS_SETTING_HMAC_SECRET] ?? ''));

                $changedKeys = [INTAPPS_SETTING_ENABLED_CHANNELS, INTAPPS_SETTING_BASE_URL, INTAPPS_SETTING_APP_SLUG, INTAPPS_SETTING_APP_UUID];
                $saveSetting($db, INTAPPS_SETTING_ENABLED_CHANNELS, $enabledChannelsVal);
                $saveSetting($db, INTAPPS_SETTING_BASE_URL, $baseUrlVal);
                $saveSetting($db, INTAPPS_SETTING_APP_SLUG, $appSlugVal);
                $saveSetting($db, INTAPPS_SETTING_APP_UUID, $appUuidVal);
                if ($apiKeyRaw !== '') {
                    $changedKeys[] = INTAPPS_SETTING_API_KEY;
                    $saveSetting($db, INTAPPS_SETTING_API_KEY, $apiKeyRaw);
                }
                if ($hmacSecretRaw !== '') {
                    $changedKeys[] = INTAPPS_SETTING_HMAC_SECRET;
                    $saveSetting($db, INTAPPS_SETTING_HMAC_SECRET, $hmacSecretRaw);
                }

                if (function_exists('logActivity')) {
                    logActivity(
                        'app_setting.update',
                        'app_setting',
                        INTAPPS_SETTING_ENABLED_CHANNELS,
                        ['keys' => $changedKeys], /* key NAMES only — secret VALUES never logged */
                        'success'
                    );
                }
                $saveSuccess = 'IntAppsAPI gateway settings saved.';

                /* Stress-test remedy 8 — an admin who lists a channel but
                   leaves a required field blank (or whose secret save fails
                   closed) must NOT be told "saved" with no further signal:
                   the module then LOOKS enabled but every consumer behaves
                   disabled. This re-reads via the SAME intappsEnabled()/
                   intappsConfig() every consumer calls, so the warning can
                   never disagree with actual runtime behaviour. */
                if ($enabledChannelsVal !== '' && intappsConfig() === null) {
                    $missing = [];
                    if ($appUuidVal === '') { $missing[] = 'App UUID'; }
                    if ($apiKeyRaw === '' && ((string)(getAppSetting(INTAPPS_SETTING_API_KEY, '') ?? '')) === '') { $missing[] = 'API key'; }
                    if ($hmacSecretRaw === '' && ((string)(getAppSetting(INTAPPS_SETTING_HMAC_SECRET, '') ?? '')) === '') { $missing[] = 'HMAC secret'; }
                    $saveWarning = 'A channel is listed in the enabled-channels field, but the'
                        . ' credential set is still incomplete (' . implode(', ', $missing !== [] ? $missing : ['unknown field'])
                        . ') — the integration will behave EXACTLY as if it were still disabled'
                        . ' until every field is set. This is not an error; it is the documented'
                        . ' fail-open default.';
                }

                /* L-2 security-audit finding (2026-08-30) — SSRF heads-up on
                   save (never blocks), mirroring save_email's own
                   $smtpHostIsPrivate() warning above. The resolver
                   (_intappsResolveUrl(), just tightened by this same audit
                   pass) now REFUSES to actually dial a base URL that
                   resolves to a private/reserved address, so surfacing WHY
                   here — at save time — turns a later, confusing "Test
                   connection failed" into an immediate, explained heads-up
                   instead. Appended to (not replacing) the credential-
                   completeness warning above — both can be true at once. */
                $intappsHostVal = (string)(parse_url($baseUrlVal, PHP_URL_HOST) ?? '');
                if ($intappsHostVal !== '' && ihymnsHostResolvesPrivate($intappsHostVal)) {
                    $intappsPrivateHostWarning = 'Heads-up: the IntAppsAPI base URL host "' . $intappsHostVal . '" resolves'
                        . ' to a private/reserved network address, so this server will refuse to actually call it'
                        . ' (the connectivity test below will report it as unconfigured). If this is not a deliberate'
                        . ' internal test target, double-check it.';
                    $saveWarning = $saveWarning !== '' ? ($saveWarning . ' ' . $intappsPrivateHostWarning) : $intappsPrivateHostWarning;
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_intappsapi] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_cuercode') {
            /* CueRCode QR-generation gateway (owner directive 2026-08-05). Base
               URL (https-only) + the secret API key (blank = leave the stored
               value alone, the same convention every secret field here uses).
               Requires cuercode_client.php for the setting-key constants (rule
               #35 — one source of truth for the literal key names). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'cuercode_client.php';
            try {
                $cuercodeBaseUrlIn = trim((string)($_POST[CUERCODE_SETTING_BASE_URL] ?? ''));
                if ($cuercodeBaseUrlIn === '') {
                    $cuercodeBaseUrlIn = CUERCODE_DEFAULT_BASE_URL;
                }
                if (!str_starts_with($cuercodeBaseUrlIn, 'https://')) {
                    throw new \RuntimeException('CueRCode base URL must start with "https://".');
                }
                $cuercodeApiKeyIn = trim((string)($_POST[CUERCODE_SETTING_API_KEY] ?? ''));

                $changedKeys = [CUERCODE_SETTING_BASE_URL];
                $saveSetting($db, CUERCODE_SETTING_BASE_URL, $cuercodeBaseUrlIn);
                if ($cuercodeApiKeyIn !== '') {
                    $changedKeys[] = CUERCODE_SETTING_API_KEY;
                    $saveSetting($db, CUERCODE_SETTING_API_KEY, $cuercodeApiKeyIn);
                }
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', CUERCODE_SETTING_BASE_URL,
                        ['keys' => $changedKeys], 'success'); /* key NAMES only — the secret VALUE is never logged */
                }
                $saveSuccess = 'CueRCode QR settings saved.';

                /* L-2 security-audit finding (2026-08-30) — SSRF heads-up on
                   save (never blocks), same shape as save_intappsapi's own
                   heads-up just above and save_email's $smtpHostIsPrivate()
                   warning. _cuercodeResolveUrl() (tightened by this same
                   audit pass) now REFUSES to actually dial a base URL that
                   resolves to a private/reserved address — surfacing WHY
                   here turns a later, confusing "Test connection failed"
                   into an immediate, explained heads-up instead. */
                $cuercodeHostVal = (string)(parse_url($cuercodeBaseUrlIn, PHP_URL_HOST) ?? '');
                if ($cuercodeHostVal !== '' && ihymnsHostResolvesPrivate($cuercodeHostVal)) {
                    $saveWarning = 'Heads-up: the CueRCode base URL host "' . $cuercodeHostVal . '" resolves to a'
                        . ' private/reserved network address, so this server will refuse to actually call it (QR'
                        . ' generation will fall back to plain URL/code text). If this is not a deliberate internal'
                        . ' test target, double-check it.';
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_cuercode] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_captcha') {
            /* CAPTCHA provider (#947/#340). Provider must be a SELECTABLE
               registry key (or 'none' = off); the public site key is stored
               plain; the secret key follows the blank-=-keep idiom every secret
               field here uses (encrypted at rest via $saveSetting because
               captcha_secret_key is in secretSettingKeys()); the enabled forms
               are the ticked subset of captchaFormKeys(), stored as CSV (rule
               #20 — a growable vocabulary as a CSV, never an ENUM/SET column, so
               NO DDL). Requires captcha.php for the constants + the registry
               (rule #35 — one source of truth for the provider/form vocab). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'captcha.php';
            try {
                $provIn    = trim((string)($_POST[CAPTCHA_SETTING_PROVIDER] ?? 'none'));
                $providers = captchaProviders();
                if ($provIn !== 'none' && (!isset($providers[$provIn]) || empty($providers[$provIn]['selectable']))) {
                    throw new \RuntimeException('Unknown or non-selectable CAPTCHA provider.');
                }
                $siteIn   = trim((string)($_POST[CAPTCHA_SETTING_SITE_KEY] ?? ''));
                $secretIn = trim((string)($_POST[CAPTCHA_SETTING_SECRET_KEY] ?? ''));

                /* Checkbox array → validated CSV (⊆ captchaFormKeys()). An
                   unknown key is dropped, never fatal — fail closed-to-disabled. */
                $postedForms = (array)($_POST['captcha_forms'] ?? []);
                $validForms  = captchaFormKeys();
                $formsOut    = [];
                foreach ($postedForms as $f) {
                    $f = trim((string)$f);
                    if (in_array($f, $validForms, true) && !in_array($f, $formsOut, true)) {
                        $formsOut[] = $f;
                    }
                }
                $formsCsv = implode(',', $formsOut);

                /* The outage-strict opt-out (owner decision D-F1 = A: the
                   default is that EVERYTHING degrades open, so this list ships
                   and stays empty until an admin deliberately seals a form).
                   Validated exactly like the enabled list — ⊆ captchaFormKeys(),
                   unknown keys dropped rather than fatal — and stored as CSV
                   (rule #20: a growable vocabulary is never an ENUM, so opting a
                   form in later is a tick, not a schema change).
                   Deliberately NOT intersected with $formsOut: leaving a
                   strict mark on a form that is currently un-ticked is
                   harmless (it is only ever read for a form being gated) and
                   means un-ticking and re-ticking a form does not silently
                   discard the admin's stricter choice. */
                $postedStrict = (array)($_POST['captcha_strict_forms'] ?? []);
                $strictOut    = [];
                foreach ($postedStrict as $f) {
                    $f = trim((string)$f);
                    if (in_array($f, $validForms, true) && !in_array($f, $strictOut, true)) {
                        $strictOut[] = $f;
                    }
                }
                $strictCsv = implode(',', $strictOut);

                $changedKeys = [CAPTCHA_SETTING_PROVIDER, CAPTCHA_SETTING_SITE_KEY, CAPTCHA_SETTING_FORMS, CAPTCHA_SETTING_STRICT_FORMS];
                $saveSetting($db, CAPTCHA_SETTING_PROVIDER, $provIn);
                $saveSetting($db, CAPTCHA_SETTING_SITE_KEY, $siteIn);
                $saveSetting($db, CAPTCHA_SETTING_FORMS, $formsCsv);
                $saveSetting($db, CAPTCHA_SETTING_STRICT_FORMS, $strictCsv);
                if ($secretIn !== '') {
                    $changedKeys[] = CAPTCHA_SETTING_SECRET_KEY;
                    $saveSetting($db, CAPTCHA_SETTING_SECRET_KEY, $secretIn);
                }
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', CAPTCHA_SETTING_PROVIDER,
                        ['keys' => $changedKeys, 'forms' => $formsCsv], 'success'); /* key NAMES + form list only — never the secret VALUE */
                }
                $saveSuccess = 'CAPTCHA settings saved.';

                /* THE BOTH-DOORS WARNING (a heads-up, never a block). Ticking
                   BOTH the public sign-in and the /manage sign-in means every
                   route into an admin session runs through the challenge — so
                   if the widget cannot load AND the grace window cannot open
                   (the form is in the strict list, or the provider is up but
                   rejecting our secret in a way we have not yet observed),
                   nobody can sign in to undo it. Blocking the combination would
                   be paternalistic: the grace window plus the break-glass file
                   make it survivable, and an admin may have good reason. So we
                   name the recovery instead. */
                if (in_array('login', $formsOut, true) && in_array('manage_login', $formsOut, true)) {
                    $saveWarning = 'Both sign-in doors are now challenge-gated. If the provider fails, '
                        . 'the outage grace window normally lets people back in automatically — but if '
                        . 'you have also marked those forms strict, or the provider is rejecting the '
                        . 'secret key, the only way back in is the CAPTCHA_DISABLED break-glass file '
                        . '(drop an empty file of that name into the private includes/ folder over SFTP). '
                        . 'See the note under "If you are ever locked out" below.';
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_captcha] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'captcha_probe') {
            /* "Check provider now" — the health strip's manual probe.
               THE HONESTY RULE (the intappsForceRefresh() precedent,
               includes/intapps_client.php): a diagnostic button must never
               silently do nothing. This bypasses the every-30-seconds interval
               floor deliberately — an operator on this page is trying to find
               out what is wrong, and a backoff clause quietly matching is at its
               most useless there — and it ALWAYS reports either a verdict or an
               explicit "could not check". */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'captcha.php';
            try {
                $probeCfg = captchaConfig();
                if ($probeCfg === null) {
                    $saveError = 'CAPTCHA is not configured (or the CAPTCHA_DISABLED break-glass file is present), so there is nothing to check.';
                } else {
                    $probeRes = captchaForceProbe($probeCfg);
                    if ($probeRes === null) {
                        $saveError = 'Could not check the provider: this server has no usable outbound HTTP client. Nothing was recorded.';
                    } elseif ($probeRes['status'] === 'up') {
                        $saveSuccess = 'Provider checked just now — reachable and answering. Normal enforcement.';
                    } elseif ($probeRes['status'] === 'misconfig') {
                        $saveError = 'The provider answered, and REJECTED our secret key. Paste the correct secret key above — this is a configuration error, not an outage.';
                    } else {
                        $saveWarning = 'Provider checked just now — NOT reachable from this server (curl errno '
                            . (int)$probeRes['errno'] . ', HTTP ' . (int)$probeRes['httpStatus'] . '). '
                            . 'Gated forms will fall back to the ordinary rate limits until it answers again.';
                    }
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration captcha_probe] ' . $e->getMessage());
                $saveError = 'Provider check failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_webhooks') {
            /* Outbound partner-webhooks platform (#1909). Three settings + an
               optional drain-key regeneration:
                 - webhooks_enabled_channels: the ticked subset of {alpha,beta,
                   production}, stored as CSV (rule #20 — a growable vocabulary as
                   a CSV, never an ENUM; a channel allow-list, not a boolean, so
                   the shared tblAppSettings can drive an alpha-only soak).
                 - webhook_allow_loopback: a '1'/'0' test knob (http://127.0.0.1
                   receivers in local testing only).
                 - webhook_drain_key: a tblAppSettings SECRET (encrypted at rest via
                   $saveSetting — it is in secretSettingKeys()). Regenerated on
                   demand and shown ONCE; never echoed again.
               Requires webhooks.php for the setting-key constants (rule #35). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'webhooks.php';
            try {
                /* Channels → validated CSV (⊆ {alpha,beta,production}); unknown
                   dropped, never fatal — fail closed-to-dormant. */
                $postedChans = (array)($_POST['webhooks_channels'] ?? []);
                $validChans  = ['alpha', 'beta', 'production'];
                $chansOut    = [];
                foreach ($postedChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validChans, true) && !in_array($c, $chansOut, true)) {
                        $chansOut[] = $c;
                    }
                }
                $chansCsv = implode(',', $chansOut);

                $loopbackOut = !empty($_POST['webhook_allow_loopback']) ? '1' : '0';

                $changedKeys = [WEBHOOK_SETTING_ENABLED_CHANNELS, WEBHOOK_SETTING_ALLOW_LOOPBACK];
                $saveSetting($db, WEBHOOK_SETTING_ENABLED_CHANNELS, $chansCsv);
                $saveSetting($db, WEBHOOK_SETTING_ALLOW_LOOPBACK, $loopbackOut);

                /* Regenerate the drain key on demand (192-bit). Shown ONCE below. */
                if (!empty($_POST['webhook_regenerate_drain_key'])) {
                    $newDrainKey = bin2hex(random_bytes(24));
                    $saveSetting($db, WEBHOOK_SETTING_DRAIN_KEY, $newDrainKey);
                    $changedKeys[] = WEBHOOK_SETTING_DRAIN_KEY;
                    $webhookNewDrainKey = $newDrainKey; /* one-shot render var — never persisted */
                }
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', WEBHOOK_SETTING_ENABLED_CHANNELS,
                        ['keys' => $changedKeys, 'channels' => $chansCsv], 'success'); /* key NAMES only — the drain-key VALUE is never logged */
                }
                $saveSuccess = 'Webhook settings saved.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_webhooks] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_language_registry_refresh') {
            /* BCP 47 registry plan §3.4 — the ONLY setting this card manages is
               the refresh key itself (a tblAppSettings SECRET, encrypted at rest
               via $saveSetting() — registered in secretSettingKeys()).
               Mirrors save_webhooks' drain-key regenerate-on-demand pattern
               exactly: a fresh 192-bit key, shown ONCE, never echoed again. */
            try {
                if (!empty($_POST['language_registry_refresh_regenerate_key'])) {
                    $newRefreshKey = bin2hex(random_bytes(24));
                    $saveSetting($db, 'language_registry_refresh_key', $newRefreshKey);
                    $langRefreshNewKey = $newRefreshKey; /* one-shot render var — never persisted */
                    if (function_exists('logActivity')) {
                        logActivity('app_setting.update', 'app_setting', 'language_registry_refresh_key',
                            ['keys' => ['language_registry_refresh_key']], 'success'); /* key NAME only — the VALUE is never logged */
                    }
                    $saveSuccess = 'Language registry refresh key regenerated.';
                } else {
                    $saveSuccess = 'Nothing to save — tick "Regenerate" to issue a new key.';
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_language_registry_refresh] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_live_follow_idle') {
            /* #1770 §4.7 — the APP layer of the leader-idle precedence chain
               (includes/service_mode.php's serviceMode_resolveIdleTimeoutMins()).
               A freeform tblAppSettings key (the SERVICE_MODE_POLL_MS_* / #1406
               precedent) — no migration needed to add or read it. Clamped to the
               SAME [5, 240] band the resolver itself clamps to (mirrors the
               maintenance_refresh_seconds pattern immediately above): a
               hand-edited or out-of-range POST can never store a value the
               resolver would have to re-defend against on every read. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'service_mode.php';
            try {
                $idleIn  = filter_var((string)($_POST['live_follow_idle_timeout_minutes'] ?? ''), FILTER_VALIDATE_INT);
                $idleVal = $idleIn === false
                    ? LIVE_FOLLOW_IDLE_TIMEOUT_DEFAULT_MINUTES
                    : max(LIVE_FOLLOW_IDLE_TIMEOUT_MIN_MINUTES, min(LIVE_FOLLOW_IDLE_TIMEOUT_MAX_MINUTES, (int)$idleIn));
                $saveSetting($db, LIVE_FOLLOW_IDLE_TIMEOUT_APP_SETTING_KEY, (string)$idleVal);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', LIVE_FOLLOW_IDLE_TIMEOUT_APP_SETTING_KEY,
                        ['keys' => [LIVE_FOLLOW_IDLE_TIMEOUT_APP_SETTING_KEY], 'value' => $idleVal], 'success');
                }
                $saveSuccess = 'Go Live idle-timeout default saved (' . $idleVal . ' minutes).';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_live_follow_idle] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_activity_log_keep' || $action === 'undo_activity_log_keep') {
            /* #2522, D-215 — how long activity-log lines are kept. Global Admins only, whatever
               manage_configuration has been given to. All rules live in activity_log_keep.php. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log_keep.php';
            if (($currentUser['role'] ?? '') !== 'global_admin') {
                $entitlementDenied = true;
                http_response_code(403);
                $saveError = 'Only a Global Admin can change how long the activity log is kept.';
            } else {
                try {
                    $byId = (int)($currentUser['Id'] ?? $currentUser['id'] ?? 0);
                    $keepBefore = activityLogKeepRead($db);
                    if ($action === 'undo_activity_log_keep') {
                        if (activityLogKeepUndo($db, $byId)) {
                            logActivity('app_setting.update', 'app_setting', ACTIVITY_LOG_KEEP_KEY,
                                ['undo' => true, 'days' => $keepBefore['prev'], 'previous_days' => $keepBefore['days']], 'success');
                            $saveSuccess = 'Undone. The earlier choice is back.';
                        } else {
                            $saveError = 'There is nothing waiting to undo.';
                        }
                    } else {
                        $picked = (string)($_POST['activity_log_keep_choice'] ?? '');
                        $days = filter_var($picked === 'own' ? ($_POST['activity_log_keep_days'] ?? '') : $picked, FILTER_VALIDATE_INT);
                        if ($days === false || !activityLogKeepValidDays($days)
                            || ($picked !== 'own' && !isset(ACTIVITY_LOG_KEEP_CHOICES[$days]))) {
                            $saveError = 'Choose a period, or your own number of days from ' . ACTIVITY_LOG_KEEP_MIN_DAYS . ' to ' . ACTIVITY_LOG_KEEP_MAX_DAYS . '.';
                        } else {
                            if (activityLogKeepIsShorter($days, activityLogKeepInForce($keepBefore))
                                && (string)($_POST['activity_log_keep_confirm'] ?? '') !== (string)$days) {
                                /* Nothing is saved yet: show what would go and ask. */
                                $keepPreview = ['days' => $days] + activityLogKeepCount($db, $days);
                            } else {
                                $from = activityLogKeepChoose($db, $days, $byId);
                                logActivity('app_setting.update', 'app_setting', ACTIVITY_LOG_KEEP_KEY, 
                                    /* The choice before this one; null when nobody had chosen. */
                                    ['days' => $days, 'previous_days' => in_array($keepBefore['state'], ['period', 'forever'], true) ? $keepBefore['days'] : null, 'start' => $from], 'success');
                                $saveSuccess = $days === 0 ? 'Saved. Activity-log lines are kept for ever.'
                                    : 'Saved. Activity-log lines are kept for ' . activityLogKeepWords($days) . '.';
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('[manage configuration save_activity_log_keep] ' . $e->getMessage());
                    $saveError = 'Save failed: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'save_admin_idle') {
            /* D-105 / #2395 — how long the admin area may sit unused before the
               password is asked for again. Stored as MINUTES in the plain
               tblAppSettings key (no migration). The UI offers minutes / hours /
               days; anything outside 5 minutes .. 30 days is refused, never
               silently clamped, so what an admin sees is what is stored. 30 days
               is the longest that means anything: the sign-in itself lasts 30. */
            try {
                $idleN    = filter_var((string)($_POST['admin_idle_amount'] ?? ''), FILTER_VALIDATE_INT);
                $idleUnit = (string)($_POST['admin_idle_unit'] ?? 'days');
                $mult     = ['minutes' => 1, 'hours' => 60, 'days' => 1440][$idleUnit] ?? null;
                if ($idleN === false || $mult === null || $idleN < 1
                    || adminIdleLimitFromSetting((string)($idleN * $mult)) !== $idleN * $mult * 60) {
                    $saveError = 'Choose a time between 5 minutes and 30 days.';
                } else {
                    $saveSetting($db, ADMIN_IDLE_SETTING_KEY, (string)($idleN * $mult));
                    if (function_exists('logActivity')) {
                        logActivity('app_setting.update', 'app_setting', ADMIN_IDLE_SETTING_KEY,
                            ['minutes' => $idleN * $mult], 'success');
                    }
                    $saveSuccess = 'Saved. People are asked for their password again after ' . $idleN . ' ' . $idleUnit . ' of not using the admin area.';
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_admin_idle] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_pd_publication_threshold') {
            /* #1862 (epic #1863) — decision D3: the publication-year fallback
               threshold the public-domain suggestion falls back to when a
               part's death-basis year can't be concluded. A plain
               tblAppSettings key (no migration needed), mirroring the
               live_follow_idle pattern immediately above. Clamped to the SAME
               [500, 2100] band FirstPublishedYear itself validates against
               (api2.php's metadata_field_update — SMALLINT UNSIGNED, not
               MySQL YEAR, since hymns predate 1901) so a hand-edited or
               out-of-range POST can never store a threshold FirstPublishedYear
               itself could never carry. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_suggest.php';
            try {
                $pdThresholdIn  = filter_var((string)($_POST['pd_publication_year_threshold'] ?? ''), FILTER_VALIDATE_INT);
                $pdThresholdVal = $pdThresholdIn === false
                    ? IHYMNS_PD_PUBLICATION_THRESHOLD_DEFAULT
                    : max(500, min(2100, (int)$pdThresholdIn));
                $saveSetting($db, IHYMNS_PD_PUBLICATION_THRESHOLD_SETTING_KEY, (string)$pdThresholdVal);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', IHYMNS_PD_PUBLICATION_THRESHOLD_SETTING_KEY,
                        ['keys' => [IHYMNS_PD_PUBLICATION_THRESHOLD_SETTING_KEY], 'value' => $pdThresholdVal], 'success');
                }
                $saveSuccess = 'Public-domain publication-year threshold saved (' . $pdThresholdVal . ').';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_pd_publication_threshold] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_search_visibility') {
            /* Per-channel search-engine visibility (#2024/#2025). ONE setting:
               the ticked subset of {alpha,beta,production} that search
               engines may list, stored as CSV (the webhooks_enabled_channels /
               intappsapi_enabled_channels precedent — rule #20's "growable
               vocabulary as CSV, never ENUM" applied to a channel allow-list).
               Unlike those two dormancy gates, an EMPTY tick-set here is a
               real, meaningful state ("hide every channel"), so it is stored
               as the literal 'none' rather than '' — setAppSetting()'s own
               convention reads '' as "unset", and 'none' is self-describing
               (see includes/search_visibility.php's doc-block for the full
               reasoning). Requires search_visibility.php for the setting-key
               constant (rule #35 — never retype the key literal). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'search_visibility.php';
            try {
                /* Posted field name is deliberately DIFFERENT from the
                   settings-key literal itself (the webhooks_channels[] vs
                   webhooks_enabled_channels precedent) — so a tree-wide scan
                   for the quoted settings-key string (tests/php/test-search-
                   visibility.php PASS 2) finds it in exactly one file. */
                $postedChans = (array)($_POST['search_engine_channels'] ?? []);
                $validChans  = ['alpha', 'beta', 'production'];
                $chansOut    = [];
                foreach ($postedChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validChans, true) && !in_array($c, $chansOut, true)) {
                        $chansOut[] = $c;
                    }
                }
                $csv = $chansOut === [] ? 'none' : implode(',', $chansOut);
                $saveSetting($db, SEARCH_VISIBILITY_SETTING_KEY, $csv);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', SEARCH_VISIBILITY_SETTING_KEY,
                        ['channels' => $csv], 'success');
                }
                /* Plain-language confirmation naming what's now listed/hidden —
                   and a reminder that search engines take time to react, so an
                   admin doesn't expect an instant change in search results. */
                $friendlyChanName = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                $listedNames = array_map($friendlyChanName, $chansOut);
                $hiddenNames = array_map($friendlyChanName, array_diff($validChans, $chansOut));
                $saveSuccess = 'Saved. Listed in search engines: '
                    . ($listedNames === [] ? 'none' : implode(', ', $listedNames))
                    . '. Hidden: ' . ($hiddenNames === [] ? 'none' : implode(', ', $hiddenNames))
                    . '. Changes reach search results gradually as pages are re-crawled.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_search_visibility] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_pd_scope') {
            /* Per-channel public-domain rule (#2280, D-018): the ticked subset of
               {alpha,beta,production} on which EVERY visitor follows the rule. Same shape as
               search visibility above: CSV in one tblAppSettings row, 'none' = nothing ticked
               (never ''). Store builds apply the rule through a request header regardless of
               this setting; this only widens it to the web. Never turns anything off for them. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_scope.php';
            try {
                $pdChansOut = [];
                foreach ((array)($_POST['pd_scope_channel_list'] ?? []) as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, ['alpha', 'beta', 'production'], true) && !in_array($c, $pdChansOut, true)) {
                        $pdChansOut[] = $c;
                    }
                }
                /* #2419: written through the ONE writer the Access ready-made choices also use. */
                $pdChansOut = pdScopeSetSites($db, $pdChansOut);
                $pdCsv = $pdChansOut === [] ? 'none' : implode(',', $pdChansOut);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', PD_SCOPE_SETTING_KEY, ['channels' => $pdCsv], 'success');
                }
                $saveSuccess = 'Saved. Public-domain-only rule applies on: ' . ($pdChansOut === [] ? 'no site (store apps still follow it)' : implode(', ', $pdChansOut)) . '.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_pd_scope] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_capture_pause') {
            /* Emergency pause of screenshot protection per site (#2418, plan section 5). Global admins only
               (manage_capture_exceptions), because pausing hides a protection. ONE setting, the ticked subset of
               {alpha,beta,production} where protection is PAUSED, CSV like the other per-site switches, 'none' =
               nothing paused (the default, never ''). Not a way to give people exceptions. Web-only. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'capture_protection.php';
            try {
                if (!userHasEntitlement('manage_capture_exceptions', $currentUser['role'] ?? null)) {
                    http_response_code(403);
                    $entitlementDenied = true;
                    $saveError = 'Only a global admin can pause screenshot protection.';
                } else {
                    $cpOut = [];
                    foreach ((array)($_POST['capture_pause_ch'] ?? []) as $c) {
                        $c = trim((string)$c);
                        if (in_array($c, ['alpha', 'beta', 'production'], true) && !in_array($c, $cpOut, true)) {
                            $cpOut[] = $c;
                        }
                    }
                    $cpCsv = $cpOut === [] ? 'none' : implode(',', $cpOut);
                    $saveSetting($db, CAPTURE_PAUSE_SETTING_KEY, $cpCsv);
                    if (function_exists('logActivity')) {
                        logActivity('app_setting.update', 'app_setting', CAPTURE_PAUSE_SETTING_KEY, ['channels' => $cpCsv], 'success');
                    }
                    $saveSuccess = 'Saved. Screenshot protection is paused on: ' . ($cpOut === [] ? 'no site' : implode(', ', $cpOut)) . '.';
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_capture_pause] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_cross_site_sync') {
            /* Per-channel switch for the cross-site settings sync (#2143). ONE
               setting: the ticked subset of {alpha,beta,production} it is ON for,
               stored as CSV exactly like search visibility above (same house
               shape, rule #22). Off by default: no row means 'none'. An empty
               tick-set stores the literal 'none' (never ''), because
               setAppSetting() reads '' as "unset". The page's CSRF check and the
               manage_configuration entitlement above already cover this action.
               Requires cross_site_sync.php for the setting-key constant (rule #35). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'cross_site_sync.php';
            try {
                /* Posted field name is deliberately DIFFERENT from the settings-key
                   literal, so a tree-wide scan for that quoted key finds it in exactly
                   one file (tests/php/test-cross-site-sync-switch.php). */
                $postedSyncChans = (array)($_POST['cross_site_sync_ch'] ?? []);
                $validSyncChans  = ['alpha', 'beta', 'production'];
                $syncChansOut    = [];
                foreach ($postedSyncChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validSyncChans, true) && !in_array($c, $syncChansOut, true)) {
                        $syncChansOut[] = $c;
                    }
                }
                $syncCsv = $syncChansOut === [] ? 'none' : implode(',', $syncChansOut);
                $saveSetting($db, CROSS_SITE_SYNC_SETTING_KEY, $syncCsv);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', CROSS_SITE_SYNC_SETTING_KEY,
                        ['channels' => $syncCsv], 'success');
                }
                $syncNameFor = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                $syncOnNames  = array_map($syncNameFor, $syncChansOut);
                $syncOffNames = array_map($syncNameFor, array_diff($validSyncChans, $syncChansOut));
                $saveSuccess = 'Saved. Settings follow visitors on: '
                    . ($syncOnNames === [] ? 'none' : implode(', ', $syncOnNames))
                    . '. Off: ' . ($syncOffNames === [] ? 'none' : implode(', ', $syncOffNames))
                    . '. A visitor\'s browser picks the change up the next time a page loads.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_cross_site_sync] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_profile_sync') {
            /* Per-channel switch for the NEW account behaviour (account/profile rewrite
               PR 2a): favourites that stay removed on every device, view counts that only
               count real views, push registrations tied to a sign-in. ONE setting, the
               ticked subset of {alpha,beta,production} it is ON for, stored as CSV like
               the cards above (shared shape, rule #22). OFF by default: no row means
               'none', so deploying changes nothing. An empty tick-set stores the literal
               'none' (never ''), because setAppSetting() reads '' as "unset". The page's
               CSRF check and the manage_configuration entitlement above already cover
               this action. Requires profile_sync_gate.php for the key (rule #35). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'profile_sync_gate.php';
            try {
                /* Posted field name is deliberately DIFFERENT from the settings-key literal,
                   so a tree-wide scan for that quoted key finds it in exactly one file. */
                $postedPsChans = (array)($_POST['profile_sync_ch'] ?? []);
                $validPsChans  = ['alpha', 'beta', 'production'];
                $psChansOut    = [];
                foreach ($postedPsChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validPsChans, true) && !in_array($c, $psChansOut, true)) {
                        $psChansOut[] = $c;
                    }
                }
                $psCsv = $psChansOut === [] ? 'none' : implode(',', $psChansOut);
                $saveSetting($db, PROFILE_SYNC_SETTING_KEY, $psCsv);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', PROFILE_SYNC_SETTING_KEY,
                        ['channels' => $psCsv], 'success');
                }
                $psNameFor = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                $psOnNames  = array_map($psNameFor, $psChansOut);
                $psOffNames = array_map($psNameFor, array_diff($validPsChans, $psChansOut));
                $saveSuccess = 'Saved. The new account behaviour is on for: '
                    . ($psOnNames === [] ? 'none' : implode(', ', $psOnNames))
                    . '. Off: ' . ($psOffNames === [] ? 'none' : implode(', ', $psOffNames))
                    . '. A site that is off carries on exactly as before.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_profile_sync] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_church_service_extras') {
            /* Per-site switch for the church service extras (#2423, D-135): words on the church's big screen,
               and running a service from a set list. ONE setting, the ticked subset of {alpha,beta,production}
               it is ON for, stored as CSV like the cards above. OFF by default: no row means 'none'. An empty
               tick-set stores the literal 'none' (never ''), because setAppSetting() reads '' as "unset". The
               page's CSRF check and the manage_configuration entitlement above already cover this action. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'church_service_extras_gate.php';
            try {
                /* Posted field name is deliberately DIFFERENT from the settings-key literal. */
                $postedCsChans = (array)($_POST['church_service_extras_ch'] ?? []);
                $validCsChans  = ['alpha', 'beta', 'production'];
                $csChansOut    = [];
                foreach ($postedCsChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validCsChans, true) && !in_array($c, $csChansOut, true)) {
                        $csChansOut[] = $c;
                    }
                }
                $csCsv = $csChansOut === [] ? 'none' : implode(',', $csChansOut);
                $saveSetting($db, CHURCH_SERVICE_EXTRAS_SETTING_KEY, $csCsv);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', CHURCH_SERVICE_EXTRAS_SETTING_KEY,
                        ['channels' => $csCsv], 'success');
                }
                $csNameFor = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                $csOnNames  = array_map($csNameFor, $csChansOut);
                $csOffNames = array_map($csNameFor, array_diff($validCsChans, $csChansOut));
                $saveSuccess = 'Saved. The church service extras are on for: '
                    . ($csOnNames === [] ? 'none' : implode(', ', $csOnNames))
                    . '. Off: ' . ($csOffNames === [] ? 'none' : implode(', ', $csOffNames))
                    . '. A site that is off carries on exactly as before.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_church_service_extras] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_device_signin') {
            /* Per-channel switch for ONE SIGN-IN PER DEVICE (account/profile rewrite PR 3, H2):
               each Apple device swaps the shared sign-in for its own, can be signed out alone, and
               may keep an automatic sign-in key in iCloud Keychain. ONE setting, the ticked subset of
               {alpha,beta,production} it is ON for, stored as CSV like the cards above (shared shape,
               rule #22). OFF by default: no row means 'none', so deploying changes nothing. An empty
               tick-set stores the literal 'none' (never ''), because setAppSetting() reads '' as
               "unset". The page's CSRF check and the manage_configuration entitlement above already
               cover this action. Requires device_signin_gate.php for the key (rule #35). */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'device_signin_gate.php';
            try {
                /* Posted field name is deliberately DIFFERENT from the settings-key literal,
                   so a tree-wide scan for that quoted key finds it in exactly one file. */
                $postedDsChans = (array)($_POST['device_signin_ch'] ?? []);
                $validDsChans  = ['alpha', 'beta', 'production'];
                $dsChansOut    = [];
                foreach ($postedDsChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validDsChans, true) && !in_array($c, $dsChansOut, true)) {
                        $dsChansOut[] = $c;
                    }
                }
                $dsCsv = $dsChansOut === [] ? 'none' : implode(',', $dsChansOut);
                $saveSetting($db, DEVICE_SIGNIN_SETTING_KEY, $dsCsv);
                if (function_exists('logActivity')) {
                    logActivity('app_setting.update', 'app_setting', DEVICE_SIGNIN_SETTING_KEY,
                        ['channels' => $dsCsv], 'success');
                }
                $dsNameFor = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                $dsOnNames  = array_map($dsNameFor, $dsChansOut);
                $dsOffNames = array_map($dsNameFor, array_diff($validDsChans, $dsChansOut));
                $saveSuccess = 'Saved. A sign-in for each device is on for: '
                    . ($dsOnNames === [] ? 'none' : implode(', ', $dsOnNames))
                    . '. Off: ' . ($dsOffNames === [] ? 'none' : implode(', ', $dsOffNames))
                    . '. A site that is off carries on exactly as before.';
            } catch (\Throwable $e) {
                error_log('[manage configuration save_device_signin] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_account_deletion') {
            /* The 30-day account deletion card (#2300). Three buttons share this one action:
               "Generate key" (a fresh 192-bit key, shown ONCE), "Save" (which sites offer the 30-day
               option; the ticks are refused until a daily run has succeeded, so a site can never offer a
               promise nothing is keeping), and "Move all waiting deletions back by 30 days" (for after a
               database backup is restored). Unticking only stops NEW requests; waiting ones carry on. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion_gate.php';
            try {
                $adDo = (string)($_POST['account_deletion_do'] ?? 'save');
                if ($adDo === 'generate_key') {
                    $adKey = bin2hex(random_bytes(24));
                    $saveSetting($db, ACCOUNT_DELETION_RUNNER_KEY, $adKey);
                    $accountDeletionNewKey = $adKey; /* one-shot render variable, never stored in the page */
                    if (function_exists('logActivity')) {
                        logActivity('app_setting.update', 'app_setting', ACCOUNT_DELETION_RUNNER_KEY, ['keys' => [ACCOUNT_DELETION_RUNNER_KEY]], 'success');
                    }
                    $saveSuccess = 'A new key was made. Copy it now: it is shown only once.';
                } elseif ($adDo === 'push_back') {
                    $adDone = accountDeletionPushBackByHand($db);   /* also lifts a restore's hold (#2375) */
                    $adMoved = $adDone['moved'];
                    if (function_exists('logActivity')) {
                        logActivity('account.deletion_push_back', 'app_setting', ACCOUNT_DELETION_SETTING_KEY, ['count' => $adMoved], 'success');
                    }
                    if ($adDone['lifted']) {
                        $saveSuccess = $adDone['message'];
                    } else {
                        $saveError = $adDone['message'];
                    }
                } else {
                    $adValid = ['alpha', 'beta', 'production'];
                    $adOut = [];
                    foreach ((array)($_POST['account_deletion_ch'] ?? []) as $c) {
                        $c = trim((string)$c);
                        if (in_array($c, $adValid, true) && !in_array($c, $adOut, true)) {
                            $adOut[] = $c;
                        }
                    }
                    $adReady = accountDeletionLastRunTs() !== null;
                    if ($adOut !== [] && !$adReady) {
                        $saveError = 'Not saved. Run the daily job once by hand first: the 30-day option stays locked until a run has worked.';
                    } else {
                        $adCsv = $adOut === [] ? 'none' : implode(',', $adOut);
                        $saveSetting($db, ACCOUNT_DELETION_SETTING_KEY, $adCsv);
                        if (function_exists('logActivity')) {
                            logActivity('app_setting.update', 'app_setting', ACCOUNT_DELETION_SETTING_KEY, ['channels' => $adCsv], 'success');
                        }
                        $saveSuccess = 'Saved. The 30-day option is offered on: ' . ($adOut === [] ? 'no site' : implode(', ', $adOut)) . '. Deletions already waiting are not changed.';
                    }
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_account_deletion] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        } elseif ($action === 'save_account_writes') {
            /* Per-channel switch for WRITING into real accounts (account/profile
               rewrite C1, decision O3): the emergency brake that stops a test
               copy of the site changing real people's saved data. ONE setting,
               the ticked subset of {alpha,beta,production}, stored as CSV like
               the two cards above (shared shape, includes/channel_switch.php).
               No row means all three, so deploying changes nothing. An empty
               tick-set stores the literal 'none'. Turning PRODUCTION off needs a
               typed confirmation, because it stops every real person's changes
               being saved. The page's CSRF check and the manage_configuration
               entitlement above already cover this action. */
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_write_gate.php';
            try {
                /* Posted field name is deliberately DIFFERENT from the settings-key
                   literal, so a tree-wide scan for that quoted key finds it in
                   exactly one file (tests/php/test-account-write-gate.php). */
                $postedAwChans = (array)($_POST['account_writes_ch'] ?? []);
                $validAwChans  = ['alpha', 'beta', 'production'];
                $awChansOut    = [];
                foreach ($postedAwChans as $c) {
                    $c = trim((string)$c);
                    if (in_array($c, $validAwChans, true) && !in_array($c, $awChansOut, true)) {
                        $awChansOut[] = $c;
                    }
                }
                $awWasOn = ihymns_parse_channels_csv(
                    (string)(getAppSetting(ACCOUNT_WRITES_SETTING_KEY, ACCOUNT_WRITES_DEFAULT) ?? ACCOUNT_WRITES_DEFAULT)
                );
                $awTurningProductionOff = in_array('production', $awWasOn, true) && !in_array('production', $awChansOut, true);
                $awTyped = strtolower(trim((string)($_POST['account_writes_confirm'] ?? '')));
                if ($awTurningProductionOff && $awTyped !== ACCOUNT_WRITES_PRODUCTION_OFF_PHRASE) {
                    /* Refused, nothing stored. The card shows the old state. */
                    $saveError = 'Not saved. Switching Production off stops every real person\'s changes being saved. '
                        . 'To do it on purpose, type "' . ACCOUNT_WRITES_PRODUCTION_OFF_PHRASE . '" in the confirmation box and save again.';
                } else {
                    $awCsv = $awChansOut === [] ? 'none' : implode(',', $awChansOut);
                    $saveSetting($db, ACCOUNT_WRITES_SETTING_KEY, $awCsv);
                    if (function_exists('logActivity')) {
                        logActivity('app_setting.update', 'app_setting', ACCOUNT_WRITES_SETTING_KEY,
                            ['channels' => $awCsv], 'success');
                    }
                    $awNameFor = static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c);
                    $awOnNames  = array_map($awNameFor, $awChansOut);
                    $awOffNames = array_map($awNameFor, array_diff($validAwChans, $awChansOut));
                    $saveSuccess = 'Saved. These sites may save changes to accounts: '
                        . ($awOnNames === [] ? 'none' : implode(', ', $awOnNames))
                        . '. Paused: ' . ($awOffNames === [] ? 'none' : implode(', ', $awOffNames))
                        . '. A paused site still lets people read, sign in and sign out.';
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration save_account_writes] ' . $e->getMessage());
                $saveError = 'Save failed: ' . $e->getMessage();
            }
        }
    }
}

/* #2003 — additive AJAX envelope for the "Connect a service" wizard's SAVE
   step. A classic full-page form submit NEVER sends respond=json, so it
   renders the page exactly as before this existed — this block is placed
   AFTER every existing action case runs (never inside one), so it can only
   ever observe the SAME $saveSuccess/$saveError/$saveWarning/$csrfFailed
   the page was already going to render, never change what happened above.
   The wizard posts the EXISTING save_intappsapi/save_cuercode/save_captcha
   actions (§D3 of the plan) plus this one extra field, so the handler that
   actually runs is byte-for-byte the one the manual form runs — no forked
   write path (rule #22).
   `ok` is STRUCTURAL, never a prose match (rule #35): the client branches
   on `result.ok` and the HTTP status (403 = CSRF, 422 = the handler's own
   validation error), never on the wording of `error`/`success`/`warning`.
   `warning` matters beyond a courtesy: it carries the intapps "channel
   listed but credentials incomplete" fail-open notice and captcha's
   both-doors lockout warning into the wizard verbatim — one source of
   prose, never a second copy of either message. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['respond'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=UTF-8');
    if ($csrfFailed || $entitlementDenied) {
        http_response_code(403);
    } elseif ($saveError !== '') {
        http_response_code(422);
    }
    echo activityLogJsonEncode([
        'ok'      => !$csrfFailed && $saveError === '',
        'success' => $saveSuccess !== '' ? $saveSuccess : null,
        'error'   => $saveError   !== '' ? $saveError   : null,
        'warning' => $saveWarning !== '' ? $saveWarning : null,
        /* #2004 — additive: null on every action except a save_webhooks that
           just regenerated the drain key. The wizard's webhooks entry reads
           this to show the show-once key (§ the driver's runSaveAndTest()) —
           the key was minted by THIS save, so whether the admin ever sees it
           must never depend on the SUBSEQUENT connection test's verdict. */
        'drainKey' => $webhookNewDrainKey,
    ]);
    exit;
}

/* ----------------------------------------------------------------------
 * Read current settings (after any save)
 * ---------------------------------------------------------------------- */
$currentSettings    = $loadSettings($db, array_keys($EMAIL_SETTINGS));
$currentService     = $currentSettings['email_service'] ?? 'none';
$envCurrent          = ihymns_environment();   // #1233 — per-env maintenance keys

/* Search-engine visibility (#2024/#2025) — read through the SAME constant
   + parse the runtime itself uses (require_once is idempotent; this page
   may not have loaded search_visibility.php yet if no save action ran),
   so this card can never disagree with actual behaviour — the same
   no-drift discipline maintenanceRefreshSeconds() follows just above. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'search_visibility.php';
$searchVisChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(SEARCH_VISIBILITY_SETTING_KEY, SEARCH_VISIBILITY_DEFAULT_CSV) ?? SEARCH_VISIBILITY_DEFAULT_CSV)
);

/* Public-domain rule per channel (#2280) — read through the SAME constant the runtime uses. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_scope.php';
$pdScopeChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(PD_SCOPE_SETTING_KEY, PD_SCOPE_DEFAULT_CSV) ?? PD_SCOPE_DEFAULT_CSV)
);

/* Screenshot protection pause (#2418) — read through the SAME constant the runtime uses. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'capture_protection.php';
$capturePausedChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(CAPTURE_PAUSE_SETTING_KEY, 'none') ?? 'none')
);
$canCapturePause = userHasEntitlement('manage_capture_exceptions', $currentUser['role'] ?? null);

/* Cross-site settings sync (#2143) — read through the SAME constant and parse the
   runtime uses, so this card can never disagree with what actually happens. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'cross_site_sync.php';
$crossSyncChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(CROSS_SITE_SYNC_SETTING_KEY, CROSS_SITE_SYNC_DEFAULT) ?? CROSS_SITE_SYNC_DEFAULT)
);

/* Who may approve imported corrections (#1766, D-185) — read through the same function the review list uses. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'lyrics_review_queue.php';
$importApprovalRule = importCorrectionApprovalRule($db);
$canSetImportApproval = ($currentUser['role'] ?? '') === 'global_admin';

/* Editor auto-save (#2287) — read through the SAME constants and parse the runtime
   uses, so this card can never disagree with what actually happens. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'editor_save_policy.php';
$editorAutosaveChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(EDITOR_AUTOSAVE_SETTING_KEY, EDITOR_AUTOSAVE_DEFAULT) ?? EDITOR_AUTOSAVE_DEFAULT)
);
$editorAutosaveDelay = editorAutosaveDelayClamp((string)(getAppSetting(EDITOR_AUTOSAVE_DELAY_KEY, (string)EDITOR_AUTOSAVE_DELAY_DEFAULT) ?? ''));

/* New account behaviour (account/profile rewrite PR 2a) — read through the SAME constant and parse the
   runtime switch uses, so this card can never disagree with what actually happens. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'profile_sync_gate.php';
$profileSyncChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(PROFILE_SYNC_SETTING_KEY, PROFILE_SYNC_DEFAULT) ?? PROFILE_SYNC_DEFAULT)
);

/* One sign-in per device (account/profile rewrite PR 3 H2) — read through the SAME constant and parse the
   runtime switch uses, so this card can never disagree with what actually happens. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'device_signin_gate.php';
$deviceSigninChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(DEVICE_SIGNIN_SETTING_KEY, DEVICE_SIGNIN_DEFAULT) ?? DEVICE_SIGNIN_DEFAULT)
);

/* Church service extras (#2423): read through the SAME constant the pages use. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'church_service_extras_gate.php';
$churchServiceExtrasChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(CHURCH_SERVICE_EXTRAS_SETTING_KEY, CHURCH_SERVICE_EXTRAS_DEFAULT) ?? CHURCH_SERVICE_EXTRAS_DEFAULT)
);

/* The 30-day account deletion card (#2300): read through the same constants the runtime uses. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion_gate.php';
$accountDeletionChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(ACCOUNT_DELETION_SETTING_KEY, ACCOUNT_DELETION_DEFAULT) ?? ACCOUNT_DELETION_DEFAULT)
);
$accountDeletionLastRun = null;
try { $accountDeletionLastRun = accountDeletionLastRunTs(); } catch (\Throwable $e) { $accountDeletionLastRun = null; }
$accountDeletionKeySet = (string)(getAppSetting(ACCOUNT_DELETION_RUNNER_KEY, '') ?? '') !== '';
$accountDeletionNewKey = $accountDeletionNewKey ?? null;
$accountDeletionHeld = false;
try { $accountDeletionHeld = accountDeletionRestoreHeld($db); } catch (\Throwable $e) { error_log('[manage configuration account deletion] ' . $e->getMessage()); }

/* Account writes (account/profile rewrite C1) — read through the SAME constant and parse the
   runtime gate uses, so this card can never disagree with what actually happens. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_write_gate.php';
$accountWritesChannels = ihymns_parse_channels_csv(
    (string)(getAppSetting(ACCOUNT_WRITES_SETTING_KEY, ACCOUNT_WRITES_DEFAULT) ?? ACCOUNT_WRITES_DEFAULT)
);

$maintenanceSettings = $loadSettings($db, [
    'maintenance_mode_' . $envCurrent,
    'maintenance_message_' . $envCurrent,
    'maintenance_allow_admins_' . $envCurrent,
    'maintenance_refresh_seconds_' . $envCurrent,
]);
$maintenanceOn       = ($maintenanceSettings['maintenance_mode_' . $envCurrent] ?? '0') === '1';
$maintenanceMsg      = (string)($maintenanceSettings['maintenance_message_' . $envCurrent] ?? '');
$maintenanceAllowAdm = ($maintenanceSettings['maintenance_allow_admins_' . $envCurrent] ?? '0') === '1';
/* Auto-refresh interval (#1276). Reuse maintenanceRefreshSeconds() so the
   form's displayed value is the SAME clamped value the 503 page would use —
   no drift between what the admin sees and what visitors get.
   (maintenance.php is already required at the top of this page — #1466.) */
$maintenanceRefresh  = maintenanceRefreshSeconds();

/* Apple native app Team ID (#1401) — read via the same shared, DB-safe
   getAppSetting() the AASA responder itself uses, so this admin page can
   never disagree with what the AASA file actually emits. */
$appleTeamId = (string)(getAppSetting('apple_team_id', '') ?? '');

/* Sign in with Apple Key ID + .p8 private key (#1402) — same getAppSetting()
   read path includes/apple_siwa.php's callers use. The private key's VALUE
   is deliberately never read into a form-echoable variable — only whether
   it is set is needed for the status badge (secret convention, mirrors
   email_gmail_sa_json above). */
$appleSiwaKeyId = (string)(getAppSetting('apple_siwa_key_id', '') ?? '');
$appleSiwaPrivateKeySet = ((string)(getAppSetting('apple_siwa_private_key', '') ?? '')) !== '';

/* Sign in with Apple for WEB (#1470 W1) — both NON-secret, echoed back as-is
   (no "leave blank to keep" convention). appleWebLoginEnabledForChannel()
   itself is not called here — this page shows the RAW saved setting values,
   not a resolved per-channel boolean (an admin editing this form needs to
   see exactly what is stored, on whichever docroot they happen to be
   viewing it from). */
$appleSiwaServicesId = (string)(getAppSetting('apple_siwa_services_id', '') ?? '');
$appleWebLoginEnabledSetting = (string)(getAppSetting('apple_web_login_enabled', '') ?? '');

/* APNs Auth Key (#1429 C4) — Live Activities push bridge (#1410/#1429).
   Same getAppSetting()/secret-status convention as the SIWA pair above;
   the private key's VALUE is likewise never read into a form-echoable
   variable. */
$appleApnsKeyId = (string)(getAppSetting('apple_apns_key_id', '') ?? '');
$appleApnsPrivateKeySet = ((string)(getAppSetting('apple_apns_private_key', '') ?? '')) !== '';

/* Native app store IDs (#1403/#1462) — the values echoed back are the
   CANONICAL, parsed IDs saved by save_native_apps above (never a raw
   pasted URL), read via the same getAppSetting() index.php resolves
   against, so this admin page can never disagree with what the public
   site actually shows. */
$nativeAppIos     = (string)(getAppSetting('native_app_ios', '') ?? '');
$nativeAppAndroid = (string)(getAppSetting('native_app_android', '') ?? '');
$nativeAppAmazon  = (string)(getAppSetting('native_app_amazon', '') ?? '');

/* #1481 — feature-gating two-flag topology. Read via the SAME getAppSetting()
   contentGatingApply()/gatingRulesApply() themselves call, so this admin page
   can never disagree with what enforcement actually reads. */
$contentGatingEnabledVal       = contentLockEnabledHere();
$contentLockSitesOn            = contentLockSitesNow();
$featureGatingRulesEnabledVal  = getAppSetting('feature_gating_rules_enabled', '0') === '1';

/* #1725/#1732 — MWBM-IntAppsAPI gateway. Non-secret fields are echoed back
   as-typed (matches the Apple Services ID / channel-allow-list convention
   above — an admin editing this form needs to see exactly what is stored).
   Secret VALUES are never read into a form-echoable variable, only whether
   each is SET, for the status badge. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'intapps_client.php';
$intappsEnabledChannelsVal = (string)(getAppSetting(INTAPPS_SETTING_ENABLED_CHANNELS, '') ?? '');
$intappsBaseUrlVal         = (string)(getAppSetting(INTAPPS_SETTING_BASE_URL, INTAPPS_DEFAULT_BASE_URL) ?? INTAPPS_DEFAULT_BASE_URL);
$intappsAppSlugVal         = (string)(getAppSetting(INTAPPS_SETTING_APP_SLUG, INTAPPS_DEFAULT_APP_SLUG) ?? INTAPPS_DEFAULT_APP_SLUG);
$intappsAppUuidVal         = (string)(getAppSetting(INTAPPS_SETTING_APP_UUID, '') ?? '');
$intappsApiKeySet          = ((string)(getAppSetting(INTAPPS_SETTING_API_KEY, '') ?? '')) !== '';
$intappsHmacSecretSet      = ((string)(getAppSetting(INTAPPS_SETTING_HMAC_SECRET, '') ?? '')) !== '';
/* Resolved runtime state — the SAME function every consumer calls, so this
   badge can never disagree with actual behaviour (rule #35). */
$intappsResolvedEnabled    = intappsEnabled();

/* CueRCode QR-generation gateway (owner directive 2026-08-05 — QR via CueRCode).
   Same secret convention: the base URL is echoed as-typed; the API-key VALUE is
   never read into a form var, only whether it is SET (for the badge). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'cuercode_client.php';
$cuercodeBaseUrlVal = (string)(getAppSetting(CUERCODE_SETTING_BASE_URL, CUERCODE_DEFAULT_BASE_URL) ?? CUERCODE_DEFAULT_BASE_URL);
$cuercodeApiKeySet  = ((string)(getAppSetting(CUERCODE_SETTING_API_KEY, '') ?? '')) !== '';
$cuercodeConfigured = cuercodeConfigured();

/* CAPTCHA provider (#947/#340) — dormant until a provider + BOTH keys are set
   AND a form is ticked. Same secret convention: the site key echoes as-typed;
   the secret VALUE is never read into a form var, only whether it is SET. The
   provider list + form list come from the registry (rule #35 — one source). */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'captcha.php';
$captchaProviderVal   = (string)(getAppSetting(CAPTCHA_SETTING_PROVIDER, 'none') ?? 'none');
$captchaSiteKeyVal    = (string)(getAppSetting(CAPTCHA_SETTING_SITE_KEY, '') ?? '');
$captchaSecretSet     = ((string)(getAppSetting(CAPTCHA_SETTING_SECRET_KEY, '') ?? '')) !== '';
$captchaEnabledFormsV = captchaEnabledFormsList();
$captchaConfiguredNow = captchaConfigured();
$captchaProvidersReg  = captchaProviders();

/* Outage-fallback render prep (#947/#340 outage fallback). BOTH reads are
   passive — getAppSetting() only, no probe, no outbound call from a page
   render, ever. The only thing on this page that talks to the provider is the
   explicit "Check provider now" button. */
$captchaStrictFormsV  = captchaOutageStrictForms();
$captchaHealthV       = captchaHealthState();
$captchaHealthChecked = (int)($captchaHealthV['checkedAt'] ?? 0);
$captchaHealthStatusV = (string)($captchaHealthV['status'] ?? 'up');
/* "Is the grace window open RIGHT NOW?" answered by the SAME pure function the
   gate uses (rule #35 — the card can never disagree with enforcement, because
   there is only one implementation of the verdict). */
$captchaWindowOpen    = captchaOutageDecision($captchaHealthV, time()) === 'admit';

/* #1909 — outbound-webhooks card render prep. webhook_admin.php pulls in the
   engine (constants + gates + webhookDrainHealth()). All reads are gate/schema
   tolerant, so an un-migrated env renders "dormant" rather than throwing. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'webhook_admin.php';
$webhookChannelsV   = webhookEnabledChannels();                    /* subset of {alpha,beta,production} */
$webhookLoopbackV   = ((string)(getAppSetting(WEBHOOK_SETTING_ALLOW_LOOPBACK, '0') ?? '0')) === '1';
$webhookDrainKeySet = ((string)(getAppSetting(WEBHOOK_SETTING_DRAIN_KEY, '') ?? '')) !== '';
$webhookEnabledHere = webhooksEnabled();
$webhookThisChannel = ihymns_environment();
try {
    $webhookHealthV = webhookDrainHealth($db);
} catch (\Throwable $_e) {
    $webhookHealthV = ['due_now' => 0, 'oldest_due_age_secs' => null, 'last_drain_at' => null, 'active_subs' => 0];
}

/* BCP 47 registry plan §3.4 — render prep for the language-registry-refresh
   card. languageRegistrySchemaReady() answers whether the ONE-TIME #738
   card has ever been pressed on this shared DB (the dormancy gate the
   endpoint itself also checks) — surfaced here so the admin sees the SAME
   "why is this dormant?" reason the endpoint's own 503 represents, rather
   than guessing. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'language_registry_refresh.php';
$langRefreshKeySet      = ((string)(getAppSetting('language_registry_refresh_key', '') ?? '')) !== '';
$langRefreshSchemaReady = languageRegistrySchemaReady($db);

/* Per-form native-impact captions (the D3 warning made permanent UI). Keyed by
   captchaFormKeys() value; a key without an entry falls back to a generic
   caption, so the card can never silently drop a newly-added form.
   #2003 (owner sub-decision O3, plan §5.1) — this map now lives in
   includes/integration_registry.php::integrationCaptchaFormMeta() so the
   "Connect a service" wizard's CAPTCHA checkbox step can show the SAME
   labels/captions without a second, driftable copy (rule #35). This is an
   OUTPUT-IDENTICAL extract-first (rule #22): the array below is unchanged,
   word for word — only where it is DEFINED moved. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'integration_registry.php';
$captchaFormMeta = integrationCaptchaFormMeta();

/* #1770 §4.7 — the APP-DEFAULT layer of the leader-idle precedence chain;
   read via the SAME resolver-adjacent constants service_mode.php declares
   (rule #35 — one source of truth for the key name + the min/max/default
   literals) so this admin field can never disagree with what
   serviceMode_resolveIdleTimeoutMins() actually falls back to. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'service_mode.php';
$liveFollowIdleTimeoutVal = (int)(getAppSetting(LIVE_FOLLOW_IDLE_TIMEOUT_APP_SETTING_KEY, (string)LIVE_FOLLOW_IDLE_TIMEOUT_DEFAULT_MINUTES) ?? LIVE_FOLLOW_IDLE_TIMEOUT_DEFAULT_MINUTES);
if ($liveFollowIdleTimeoutVal <= 0) { $liveFollowIdleTimeoutVal = LIVE_FOLLOW_IDLE_TIMEOUT_DEFAULT_MINUTES; }

/* #1862 (epic #1863) — decision D3's publication-year fallback threshold,
   read via the SAME constants (rule #35 — one source of truth for the key
   name + default) editor2.php's window._iHymnsPdSuggest emit uses, so this
   admin field can never disagree with what the PD-suggestion hint actually
   falls back to. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_suggest.php';
$pdPublicationThresholdVal = (int)(getAppSetting(IHYMNS_PD_PUBLICATION_THRESHOLD_SETTING_KEY, (string)IHYMNS_PD_PUBLICATION_THRESHOLD_DEFAULT) ?? IHYMNS_PD_PUBLICATION_THRESHOLD_DEFAULT);
if ($pdPublicationThresholdVal <= 0) { $pdPublicationThresholdVal = IHYMNS_PD_PUBLICATION_THRESHOLD_DEFAULT; }

require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $_hubTopic !== null ? htmlspecialchars($_hubTopic['label'], ENT_QUOTES, 'UTF-8') . ' — ' : '' ?>Settings — iHymns Admin</title>
    <?php /* #965 — use the shared head bundler. Loads admin-theme-init.php
             so the page obeys the user's theme preference (was light-only),
             and syncs Bootstrap + Bootstrap-Icons versions with the rest
             of the admin area via APP_CONFIG['libraries']['bootstrap']. */ ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <style>
        /* A link such as #captcha must not leave the card heading under the fixed top bar. */
        .card[id] { scroll-margin-top: 5rem; }
    </style>
</head>
<body>
<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-start mb-3">
        <div>
            <?php if ($_hubTopic !== null): ?>
                <nav aria-label="Breadcrumb" class="small mb-1">
                    <a href="<?= htmlspecialchars(settingsHubUrl(), ENT_QUOTES, 'UTF-8') ?>"><i aria-hidden="true" class="bi bi-chevron-left"></i> All settings</a>
                </nav>
            <?php endif; ?>
            <h1 class="h3 mb-1">
                <i aria-hidden="true" class="bi <?= $_hubTopic !== null ? htmlspecialchars($_hubTopic['icon'], ENT_QUOTES, 'UTF-8') : 'bi-sliders' ?> me-2"></i><?= $_hubTopic !== null ? htmlspecialchars($_hubTopic['label'], ENT_QUOTES, 'UTF-8') : 'Settings' ?>
                <?= entitlementLockChipHtml('manage_configuration') ?>
            </h1>
            <p class="text-secondary small mb-0">
                <?= $_hubTopic !== null
                    ? htmlspecialchars($_hubTopic['blurb'], ENT_QUOTES, 'UTF-8') . ' '
                    : 'Site-wide settings for iHymns, including email delivery and connections to other services. ' ?>Changes take effect immediately.
                <span class="badge bg-danger text-light ms-1" style="font-size: 0.7rem; font-weight: 600;">
                    <i class="bi bi-lock-fill me-1" aria-hidden="true"></i>Global Admin only
                </span>
            </p>
        </div>
    </div>

    <?php if ($saveSuccess !== ''): ?>
        <div class="alert alert-success" role="status">
            <i aria-hidden="true" class="bi bi-check-circle me-1"></i><?= htmlspecialchars($saveSuccess, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
    <?php if ($saveError !== ''): ?>
        <div class="alert alert-danger" role="alert">
            <i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i><?= htmlspecialchars($saveError, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
    <?php if ($saveWarning !== ''): /* #1304 — non-blocking SSRF heads-up; host value escaped here */ ?>
        <div class="alert alert-warning" role="alert">
            <i aria-hidden="true" class="bi bi-shield-exclamation me-1"></i><?= htmlspecialchars($saveWarning, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="get" action="/manage/configuration" role="search" class="mb-4" style="max-width: 36rem;">
        <label for="settings-search" class="form-label">Find a setting</label>
        <div class="input-group">
            <input type="search" class="form-control" id="settings-search" name="q" maxlength="100"
                   value="<?= htmlspecialchars($_hubReq['query'], ENT_QUOTES, 'UTF-8') ?>"
                   placeholder="e.g. email, captcha, maintenance, google" autocomplete="off">
            <button type="submit" class="btn btn-primary"><i aria-hidden="true" class="bi bi-search me-1"></i>Search</button>
        </div>
        <div class="form-text">Type what you want to change, in your own words.</div>
    </form>
    <?php if ($_hubReq['query'] !== ''): $_hubHits = settingsHubSearch($_hubReq['query']); ?>
        <section aria-labelledby="settings-results" class="mb-4">
            <h2 class="h5" id="settings-results">Results for &ldquo;<?= htmlspecialchars($_hubReq['query'], ENT_QUOTES, 'UTF-8') ?>&rdquo;</h2>
            <?php if ($_hubHits === []): ?>
                <p class="text-secondary">Nothing matched. Try a shorter or simpler word, or pick a topic below.</p>
            <?php else: ?>
                <ul class="list-group">
                    <?php foreach ($_hubHits as $hit): ?>
                        <li class="list-group-item">
                            <a href="<?= htmlspecialchars(settingsHubUrl($hit['topic'], $hit['anchor']), ENT_QUOTES, 'UTF-8') ?>" class="fw-semibold"><?= htmlspecialchars($hit['label'], ENT_QUOTES, 'UTF-8') ?></a>
                            <span class="text-secondary small d-block"><?= htmlspecialchars($hit['topicLabel'], ENT_QUOTES, 'UTF-8') ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($_hubTopic === null): /* the hub front page: search + topic list */ ?>
        <?php if ($_hubReq['unknownTopic']): ?>
            <div class="alert alert-warning" role="alert">That settings topic does not exist. Pick one below.</div>
        <?php endif; ?>
        <div class="row g-3 mb-4" id="settings-topics">
            <?php foreach (SETTINGS_HUB_TOPICS as $_tk => $_tp): ?>
                <div class="col-12 col-md-6 col-xl-4">
                    <a href="<?= htmlspecialchars(settingsHubUrl($_tk), ENT_QUOTES, 'UTF-8') ?>"
                       class="card bg-body-tertiary border-secondary h-100 text-decoration-none">
                        <div class="card-body">
                            <h2 class="h6 mb-1 text-body"><i aria-hidden="true" class="bi <?= htmlspecialchars($_tp['icon'], ENT_QUOTES, 'UTF-8') ?> me-2"></i><?= htmlspecialchars($_tp['label'], ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="small text-secondary mb-0"><?= htmlspecialchars($_tp['blurb'], ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="small text-secondary">
            Who can see which songs: <a href="/manage/access">Access</a>.
            Which admin jobs each role may do: <a href="/manage/entitlements">Staff permissions</a>.
        </p>
        <script>
        /* Old links such as /manage/configuration#captcha still work: jump to the topic that now holds that block. */
        (function () {
            var map = <?= json_encode(settingsHubAnchorMap(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            function jump() {
                var h = '';
                try { h = decodeURIComponent((location.hash || '').replace(/^#/, '')); } catch (e) { return; } /* a broken address is ignored */
                if (h && Object.prototype.hasOwnProperty.call(map, h)) {
                    location.replace('/manage/configuration?topic=' + encodeURIComponent(map[h][0]) + '#' + encodeURIComponent(map[h][1]));
                }
            }
            jump();
            window.addEventListener('hashchange', jump);
        })();
        </script>
    <?php endif; ?>

    <!-- ===========================
         SYSTEM MAINTENANCE SECTION (WS-K #1021)
         =========================== -->
<?php if (settingsHubShow('maintenance')): /* settings-card:maintenance */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-maintenance">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-cone-striped me-2"></i>System maintenance
                <span class="badge bg-secondary ms-1 text-uppercase"><?= htmlspecialchars($envCurrent, ENT_QUOTES, 'UTF-8') ?></span>
            </h2>
            <span class="badge <?= $maintenanceOn ? 'bg-danger' : 'bg-success' ?>">
                <?= $maintenanceOn ? 'ON — public site in maintenance' : 'OFF — site is live' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                When ON, the public site and API return a 503 maintenance page to
                visitors. This admin area (<code>/manage</code>) and sign-in stay
                available so you can turn it back off. Returning app users keep
                their cached offline experience and see a maintenance banner.
            </p>
            <p class="small text-secondary mb-3">
                <i aria-hidden="true" class="bi bi-hdd-network me-1"></i><strong>Per-environment.</strong>
                The three environments share one database, but each has its own flag —
                this toggles <strong><?= htmlspecialchars($envCurrent, ENT_QUOTES, 'UTF-8') ?></strong>
                only. Manage another environment from <em>its own</em> <code>/manage</code>.
                <strong>Global admins</strong> always keep access to the live site while
                maintenance is on; you can optionally extend that to regular admins below.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_maintenance">
                <!-- hidden 0 before the checkbox so an unchecked box still posts a value -->
                <input type="hidden" name="maintenance_mode" value="0">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch"
                           id="maintenance_mode" name="maintenance_mode" value="1" <?= $maintenanceOn ? 'checked' : '' ?>>
                    <label class="form-check-label" for="maintenance_mode">Enable maintenance mode</label>
                </div>
                <div class="mb-3">
                    <label for="maintenance_message" class="form-label">Message shown to visitors (optional)</label>
                    <textarea name="maintenance_message" id="maintenance_message" class="form-control" rows="2"
                              maxlength="500"
                              placeholder="We&rsquo;ll be back shortly &mdash; scheduled maintenance in progress."><?= htmlspecialchars($maintenanceMsg, ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="mb-3">
                    <label for="maintenance_refresh_seconds" class="form-label">
                        Auto-refresh interval (seconds)
                    </label>
                    <input type="number" name="maintenance_refresh_seconds" id="maintenance_refresh_seconds"
                           class="form-control" style="max-width: 12rem;"
                           min="<?= MAINTENANCE_REFRESH_MIN ?>" max="<?= MAINTENANCE_REFRESH_MAX ?>" step="1"
                           value="<?= (int)$maintenanceRefresh ?>">
                    <div class="form-text">
                        How often the maintenance page reloads itself to check if the site is back
                        (a corner countdown shows the time remaining). Clamped to
                        <?= MAINTENANCE_REFRESH_MIN ?>&ndash;<?= MAINTENANCE_REFRESH_MAX ?> seconds; default
                        <?= MAINTENANCE_REFRESH_DEFAULT ?>.
                    </div>
                </div>
                <!-- hidden 0 so an unchecked box still posts a value -->
                <input type="hidden" name="maintenance_allow_admins" value="0">
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="maintenance_allow_admins"
                           name="maintenance_allow_admins" value="1" <?= $maintenanceAllowAdm ? 'checked' : '' ?>>
                    <label class="form-check-label" for="maintenance_allow_admins">
                        Also let <strong>regular admins</strong> bypass maintenance on this environment
                        <span class="text-secondary">(global admins always can)</span>
                    </label>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save maintenance settings
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:maintenance */ ?>

    <!-- ===========================
         SEARCH ENGINE VISIBILITY SECTION (#2024/#2025)
         =========================== -->
<?php if (settingsHubShow('search-visibility')): /* settings-card:search-visibility */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="search-visibility">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-search me-2"></i>Search engine visibility
            </h2>
            <span class="badge <?= in_array('production', $searchVisChannels, true) ? 'bg-success' : 'bg-warning text-dark' ?>">
                <?= in_array('production', $searchVisChannels, true) ? 'Production listed' : 'Production hidden' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                Controls whether each of the three iHymns sites &mdash; the live site, the beta
                preview, and the dev site &mdash; is listed by search engines like Google.
            </p>
            <p class="small text-secondary mb-3">
                Switching a site off tells search engines not to list any of its pages (every page
                carries a &ldquo;do not index&rdquo; signal), takes away its sitemap, and stops
                <code>robots.txt</code> advertising it. The site keeps working normally for
                everyone &mdash; this only changes whether it shows up in search results, and
                pages disappear from those results gradually as search engines revisit them
                (days to weeks, not instantly).
            </p>
            <p class="small mb-3">
                <i aria-hidden="true" class="bi bi-geo-alt me-1"></i>
                You are viewing this admin page on: <strong class="text-uppercase"><?= htmlspecialchars($envCurrent, ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
            <p class="small text-secondary mb-3">
                <i aria-hidden="true" class="bi bi-hdd-network me-1"></i><strong>All three at once, from anywhere.</strong>
                Unlike System maintenance above (which only manages the environment you're currently
                signed in to), this card edits the ONE shared setting behind all three sites &mdash;
                because beta and dev may not always have an admin signed in on them, seeing all
                three together IS the control.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_search_visibility">
                <div class="mb-2">
                    <label class="form-label mb-1" id="search-vis-channels-label">Listed in search engines</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="search-vis-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $chOpt => $chLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="search_engine_channels[]"
                                       value="<?= $chOpt ?>" id="sv_ch_<?= $chOpt ?>"<?= in_array($chOpt, $searchVisChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="sv_ch_<?= $chOpt ?>">
                                    <?= $chLabel /* fixed, safe strings from the loop above — no user input */ ?>
                                    <?php if ($chOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                                <?php if ($chOpt === 'production'): ?>
                                    <div class="form-text text-warning-emphasis">
                                        <i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i>Turning Production off removes
                                        the live site from search results over the following weeks &mdash; only do this deliberately.
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save search engine visibility
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:search-visibility */ ?>

    <!-- ===========================
         PUBLIC-DOMAIN-ONLY RULE (#2280, D-018)
         =========================== -->
<?php if (settingsHubShow('pd-scope')): /* settings-card:pd-scope */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="pd-scope">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0"><i aria-hidden="true" class="bi bi-book me-2"></i>Public-domain songs only</h2>
            <span class="badge <?= $pdScopeChannels === [] ? 'bg-secondary' : 'bg-warning text-dark' ?>">
                <?= $pdScopeChannels === [] ? 'Off for the web' : 'On for ' . count($pdScopeChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                Where this is on, anyone who is not signed in &mdash; and anyone signed in without the right to see copyrighted
                songs &mdash; sees only songs a person has <strong>confirmed</strong> are public domain
                (<a href="/manage/public-domain-review">review page</a>). Songs whose words are confirmed but whose music is not show
                their words only. Signed-in people with the right keep seeing everything.
            </p>
            <p class="small text-secondary mb-3">
                The store apps follow this rule on every site whatever you tick here. Ticking <strong>Production</strong> also hides
                copyrighted songs from signed-out web visitors and search engines.
                Whether an account can see copyrighted songs is set per tier on <a href="/manage/tiers">/manage/tiers</a>
                (&ldquo;Copyrighted&rdquo;); set it <strong>off</strong> for the Free tier on each site.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_pd_scope">
                <div class="d-flex flex-column gap-2 mb-3" role="group" aria-label="Sites where the public-domain-only rule applies to everyone">
                    <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $pdOpt => $pdLabel): ?>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="pd_scope_channel_list[]"
                                   value="<?= $pdOpt ?>" id="pds_ch_<?= $pdOpt ?>"<?= in_array($pdOpt, $pdScopeChannels, true) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="pds_ch_<?= $pdOpt ?>"><?= $pdLabel /* fixed strings */ ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary"><i aria-hidden="true" class="bi bi-save me-1"></i>Save</button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:pd-scope */ ?>

    <!-- ===========================
         SCREENSHOT PROTECTION: EMERGENCY PAUSE (#2418, plan section 5)
         =========================== -->
<?php if (settingsHubShow('capture-pause')): /* settings-card:capture-pause */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="capture-pause">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0"><i aria-hidden="true" class="bi bi-camera-video-off me-2"></i>Pause screenshot protection</h2>
            <span class="badge <?= $capturePausedChannels === [] ? 'bg-success' : 'bg-warning text-dark' ?>">
                <?= $capturePausedChannels === [] ? 'Not paused' : 'Paused on ' . count($capturePausedChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                The apps hide copyrighted words and sheet music from screenshots and recordings. If a system update makes
                that misbehave and readers cannot see the words, tick a site here: its apps stop hiding anything at their
                next contact with the server. This is the emergency brake for faults. It is <strong>not</strong> a way to give
                people exceptions (use <a href="/manage/access?tab=groups">Access, Groups and testers</a> for that).
            </p>
            <?php if (!$canCapturePause): ?>
                <p class="small mb-0">Only a global admin can change this.</p>
            <?php else: ?>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_capture_pause">
                <div class="d-flex flex-column gap-2 mb-3" role="group" aria-label="Sites where screenshot protection is paused">
                    <?php foreach (['production' => 'Live (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $cpOpt => $cpLabel): ?>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="capture_pause_ch[]"
                                   value="<?= $cpOpt ?>" id="cp_ch_<?= $cpOpt ?>"<?= in_array($cpOpt, $capturePausedChannels, true) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="cp_ch_<?= $cpOpt ?>">Paused on <?= $cpLabel /* fixed strings */ ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary"><i aria-hidden="true" class="bi bi-save me-1"></i>Save</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; /* /settings-card:capture-pause */ ?>

    <!-- ===========================
         CROSS-SITE SETTINGS SYNC (#2143)
         =========================== -->
<?php if (settingsHubShow('cross-site-sync')): /* settings-card:cross-site-sync */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="cross-site-sync">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-arrow-left-right me-2"></i>Settings that follow visitors between iHymns sites
            </h2>
            <span class="badge <?= $crossSyncChannels === [] ? 'bg-secondary' : 'bg-success' ?>">
                <?= $crossSyncChannels === [] ? 'Off everywhere' : 'On for ' . count($crossSyncChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                When this is on, a visitor&rsquo;s display choices &mdash; theme, text size, motion,
                colour-blindness filter and a few more &mdash; follow them from one iHymns site to the
                others, using a small cookie shared by all the sites. Newest change wins, setting by
                setting, and a reset is passed on too.
            </p>
            <p class="small text-secondary mb-3">
                <strong>Nothing private travels.</strong> Favourites, set lists, history, sign-in
                details and consent choices never go into the cookie. Signed-in people already get all
                of that from their account; this is mainly for visitors who are not signed in. A
                visitor&rsquo;s browser picks up a change the next time a page loads. While a site is
                switched off here, it keeps using the older, simpler shared cookie exactly as before.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_cross_site_sync">
                <div class="mb-2">
                    <label class="form-label mb-1" id="cross-sync-channels-label">Switched on for</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="cross-sync-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $syncOpt => $syncLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="cross_site_sync_ch[]"
                                       value="<?= $syncOpt ?>" id="css_ch_<?= $syncOpt ?>"<?= in_array($syncOpt, $crossSyncChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="css_ch_<?= $syncOpt ?>">
                                    <?= $syncLabel /* fixed, safe strings from the loop above: no user input */ ?>
                                    <?php if ($syncOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text">
                        Suggested order: switch on dev and beta first, check it on a real phone and
                        computer, then Production. Switching a site off again takes effect on the next page load.
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save settings sync
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:cross-site-sync */ ?>

    <!-- ===========================
         NEW ACCOUNT BEHAVIOUR — per-channel switch (account/profile rewrite PR 2a)
         =========================== -->
<?php if (settingsHubShow('profile-sync')): /* settings-card:profile-sync */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="profile-sync">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-person-check me-2"></i>New account behaviour
            </h2>
            <span class="badge <?= $profileSyncChannels === [] ? 'bg-secondary' : 'bg-success' ?>">
                <?= $profileSyncChannels === [] ? 'Off everywhere' : 'On for ' . count($profileSyncChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                When this is on for a site, that site uses the newer account rules: a favourite
                removed on one device stays removed on the others, only real song views are counted
                towards &ldquo;most popular&rdquo;, and a phone&rsquo;s push notifications are tied to
                the one sign-in that set them up.
            </p>
            <p class="small text-secondary mb-3">
                All three sites share one set of accounts, so please run the
                <strong>Account and profile foundation</strong> card on the database page first.
                Until it has been run, ticking a site here changes nothing. Un-ticking a site puts
                the older behaviour back on that site straight away. Off by default.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_profile_sync">
                <div class="mb-2">
                    <label class="form-label mb-1" id="profile-sync-channels-label">Switched on for</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="profile-sync-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $psOpt => $psLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="profile_sync_ch[]"
                                       value="<?= $psOpt ?>" id="ps_ch_<?= $psOpt ?>"<?= in_array($psOpt, $profileSyncChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="ps_ch_<?= $psOpt ?>">
                                    <?= $psLabel /* fixed, safe strings from the loop above: no user input */ ?>
                                    <?php if ($psOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text">
                        Suggested order: dev, then beta, check it on a real phone and computer, then Production last.
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save account behaviour switch
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:profile-sync */ ?>

    <!-- ===========================
         ONE SIGN-IN PER DEVICE — per-channel switch (account/profile rewrite PR 3 H2)
         =========================== -->
<?php if (settingsHubShow('device-signin')): /* settings-card:device-signin */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="device-signin">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-phone me-2"></i>A sign-in for each device
            </h2>
            <span class="badge <?= $deviceSigninChannels === [] ? 'bg-secondary' : 'bg-success' ?>">
                <?= $deviceSigninChannels === [] ? 'Off everywhere' : 'On for ' . count($deviceSigninChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                When this is on for a site, each Apple device a person uses gets its own sign-in in place of
                the one they all shared. One device can then be signed out without touching the others, and
                the web gets a &ldquo;Sign out everywhere&rdquo; button. A person can also let their other Apple
                devices sign in by themselves, using a key kept in their iCloud Keychain; they can turn that off.
            </p>
            <p class="small text-secondary mb-3">
                All three sites share one set of accounts, so please run the
                <strong>Account and profile foundation</strong> card on the database page first.
                Until it has been run, ticking a site here changes nothing. Un-ticking a site stops new
                device sign-ins and keys on that site straight away; apps simply carry on with the sign-in
                they already have. <strong>Tick Production before the first TestFlight or App Store upload</strong>
                (App Review uses Production). Off by default.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_device_signin">
                <div class="mb-2">
                    <label class="form-label mb-1" id="device-signin-channels-label">Switched on for</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="device-signin-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $dsOpt => $dsLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="device_signin_ch[]"
                                       value="<?= $dsOpt ?>" id="ds_ch_<?= $dsOpt ?>"<?= in_array($dsOpt, $deviceSigninChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="ds_ch_<?= $dsOpt ?>">
                                    <?= $dsLabel /* fixed, safe strings from the loop above: no user input */ ?>
                                    <?php if ($dsOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text">
                        Suggested order: dev, then beta, test with a real Apple device, then Production last.
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save device sign-in switch
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:device-signin */ ?>

    <!-- ===========================
         ACCOUNT DELETION — daily job, key and per-channel switch (#2300)
         =========================== -->
<?php if (settingsHubShow('account-deletion')): /* settings-card:account-deletion */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="account-deletion">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0"><i aria-hidden="true" class="bi bi-person-x me-2"></i>Account deletion</h2>
            <span class="badge <?= $accountDeletionChannels === [] ? 'bg-secondary' : 'bg-success' ?>">
                <?= $accountDeletionChannels === [] ? 'Off everywhere' : 'On for ' . count($accountDeletionChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                When this is on for a site, a person can choose &ldquo;Delete in 30 days&rdquo;. Their account
                is kept for 30 days, then erased by one daily scheduled job. Signing in again cancels it, and
                a reminder email goes out 3 days before. &ldquo;Delete now&rdquo; stays available, except for 7 days after a password reset or an email address change, when only &ldquo;Delete in 30 days&rdquo; is offered.
            </p>
            <p class="small text-secondary mb-3">
                Set up once, after this version is live on all three sites (they share one database):
                press <strong>Generate key</strong>, then in the hosting panel add ONE daily job on the
                production address only, for example at 03:15:
                <code>curl -fsS -X POST -H "X-Account-Deletion-Key: &lt;key&gt;" "https://&lt;production address&gt;/account-deletion-run"</code>.
                Run it once by hand. The ticks below stay locked until a run has worked.
            </p>
            <?php if ($accountDeletionNewKey !== null): ?>
                <div class="alert alert-warning small" role="alert">
                    New key (shown once, copy it now): <code><?= htmlspecialchars((string)$accountDeletionNewKey, ENT_QUOTES, 'UTF-8') ?></code>
                </div>
            <?php endif; ?>
            <p class="small mb-3">
                Key: <strong><?= $accountDeletionKeySet ? 'set' : 'not set' ?></strong> &middot;
                Last run: <strong><?= $accountDeletionLastRun === null ? 'never' : ihymnsTimeHtmlEpoch($accountDeletionLastRun) ?></strong>
                <?php if ($accountDeletionLastRun !== null && (time() - $accountDeletionLastRun) > 48 * 3600): ?>
                    <span class="badge bg-danger ms-1">The daily job looks stopped: the last run was over 48 hours ago.</span>
                <?php endif; ?>
            </p>
            <form data-unsaved method="post" class="mb-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_account_deletion">
                <div class="d-flex flex-column gap-2 mb-2" role="group" aria-label="Sites that offer the 30-day option">
                    <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $adOpt => $adLabel): ?>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="account_deletion_ch[]"
                                   value="<?= $adOpt ?>" id="ad_ch_<?= $adOpt ?>"<?= in_array($adOpt, $accountDeletionChannels, true) ? ' checked' : '' ?><?= $accountDeletionLastRun === null ? ' disabled' : '' ?>>
                            <label class="form-check-label" for="ad_ch_<?= $adOpt ?>"><?= $adLabel /* fixed strings */ ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-text mb-2">Unticking stops new requests only. Deletions already waiting still finish, or can be cancelled.</div>
                <button type="submit" name="account_deletion_do" value="save" class="btn btn-primary"<?= $accountDeletionLastRun === null ? ' disabled' : '' ?>>
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save account deletion switch
                </button>
                <button type="submit" name="account_deletion_do" value="generate_key" class="btn btn-outline-secondary ms-2">
                    <i aria-hidden="true" class="bi bi-key me-1"></i>Generate key
                </button>
            </form>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_account_deletion">
                <?php if ($accountDeletionHeld): ?>
                    <p class="small text-danger mb-2">A database restore left a note, so the daily job is doing nothing. If the restore failed, restore again; otherwise press the button below (if this line stays, remove the table <code>tblRestoreInProgress</code> in your database tool).</p>
                <?php endif; ?>
                <p class="small text-secondary mb-2">
                    After restoring a database backup: pause the daily job first, press this, then start the job again.
                </p>
                <button type="submit" name="account_deletion_do" value="push_back" class="btn btn-outline-danger">
                    Move all waiting deletions back by 30 days
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:account-deletion */ ?>

    <!-- ===========================
         ACCOUNT WRITES — per-channel emergency brake (account/profile rewrite C1)
         =========================== -->
<?php if (settingsHubShow('account-writes')): /* settings-card:account-writes */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="account-writes">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-person-lock me-2"></i>Saving changes to people&rsquo;s accounts
            </h2>
            <span class="badge <?= count($accountWritesChannels) === 3 ? 'bg-success' : 'bg-warning text-dark' ?>">
                <?= count($accountWritesChannels) === 3 ? 'On for all 3 sites' : 'Paused on ' . (3 - count($accountWritesChannels)) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                All three iHymns sites share one set of accounts, so a person&rsquo;s favourites, set
                lists and settings are the same on each. This is the emergency brake: if a test site
                misbehaves, untick it here and that site stops changing real people&rsquo;s saved data.
            </p>
            <p class="small text-secondary mb-3">
                A paused site still lets people read their data, sign in and sign out. Someone signing
                in on a new device there still sees their favourites, set lists and tags (pulled down,
                nothing saved). Changes they make are kept on their own device until the site is
                switched back on. Everything is switched on by default.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_account_writes">
                <div class="mb-3">
                    <label class="form-label mb-1" id="account-writes-channels-label">May save changes to accounts</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="account-writes-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $awOpt => $awLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="account_writes_ch[]"
                                       value="<?= $awOpt ?>" id="aw_ch_<?= $awOpt ?>"<?= in_array($awOpt, $accountWritesChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="aw_ch_<?= $awOpt ?>">
                                    <?= $awLabel /* fixed, safe strings from the loop above: no user input */ ?>
                                    <?php if ($awOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                                <?php if ($awOpt === 'production'): ?>
                                    <div class="form-text text-warning-emphasis">
                                        <i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i>Switching Production off
                                        stops every real person&rsquo;s changes being saved. You will be asked to type a confirmation.
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label mb-1" for="account-writes-confirm">Confirmation (only needed to switch Production off)</label>
                    <input type="text" class="form-control" id="account-writes-confirm" name="account_writes_confirm"
                           autocomplete="off" placeholder="<?= htmlspecialchars(ACCOUNT_WRITES_PRODUCTION_OFF_PHRASE, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Type <strong><?= htmlspecialchars(ACCOUNT_WRITES_PRODUCTION_OFF_PHRASE, ENT_QUOTES, 'UTF-8') ?></strong> to confirm.</div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save account switch
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:account-writes */ ?>

    <!-- ===========================
         FEATURE GATING SECTION (#1481 — two-flag nested topology)
         =========================== -->
<?php if (settingsHubShow('feature-gating')): /* settings-card:feature-gating */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="feature-gating">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-shield-lock me-2"></i>Feature gating
            </h2>
            <span class="badge <?= ($contentGatingEnabledVal && $featureGatingRulesEnabledVal) ? 'bg-success' : 'bg-secondary' ?>">
                <?= $contentGatingEnabledVal
                    ? ($featureGatingRulesEnabledVal ? 'Content gating + rules ON' : 'Content gating ON — rules OFF')
                    : 'OFF (verified no-op)' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                <strong>Two independent, nested switches.</strong> Content locking (one tick per site)
                turns on server-side enforcement of the built-in seven Access-Tier capabilities
                (Lyrics / Copyrighted / Audio / MIDI / PDF / Offline / Needs&nbsp;CCLI) plus any
                admin-defined capability. <code>feature_gating_rules_enabled</code> additionally
                turns on the <a href="/manage/feature-gating" class="alert-link">Enforcement rules</a>
                you've defined there — it has no effect unless content gating is ALSO on. Both default
                OFF; with either OFF, the API emits full song data exactly as it does today (a verified
                byte-identical no-op — see <code>tests/php/test-gating-noop.php</code> and the
                <a href="/manage/gating-noop-verify" class="alert-link">No-Op Verifier</a>).
            </p>
            <p class="small text-secondary mb-3">
                <i aria-hidden="true" class="bi bi-info-circle me-1"></i>
                Also see <a href="/manage/restrictions" class="alert-link">Content Restrictions</a>
                (per-song/songbook/feature rules — inert while content gating is off) and
                <a href="/manage/tiers" class="alert-link">Access Tiers</a> (per-tier capability values).
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_feature_gating">
                <fieldset class="mb-3">
                    <legend class="h6">Content locking, site by site</legend>
                    <p class="small text-secondary mb-2">
                        Tick the sites where membership levels and special rules should count.
                        Try it on Alpha first, then Beta, then the live site. Nothing ticked means
                        nobody is locked out of anything. This copy of the site is
                        <strong><?= htmlspecialchars(CONTENT_LOCK_SITE_LABELS[ihymns_environment()] ?? ihymns_environment(), ENT_QUOTES, 'UTF-8') ?></strong>.
                    </p>
                    <?php foreach (CONTENT_LOCK_ALL_SITES as $_clSite): ?>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch"
                                   id="content_gating_site_<?= $_clSite ?>" name="content_gating_sites[]" value="<?= $_clSite ?>"
                                   <?= in_array($_clSite, $contentLockSitesOn, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="content_gating_site_<?= $_clSite ?>">
                                <?= htmlspecialchars(CONTENT_LOCK_SITE_LABELS[$_clSite], ENT_QUOTES, 'UTF-8') ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </fieldset>
                <!-- hidden 0 before the checkbox so an unchecked box still posts a value -->
                <input type="hidden" name="feature_gating_rules_enabled" value="0">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch"
                           id="feature_gating_rules_enabled" name="feature_gating_rules_enabled" value="1"
                           <?= $featureGatingRulesEnabledVal ? 'checked' : '' ?>>
                    <label class="form-check-label" for="feature_gating_rules_enabled">
                        Enable admin-defined enforcement rules
                        <span class="text-secondary">(needs content gating above ON too)</span>
                    </label>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save feature-gating flags
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:feature-gating */ ?>

    <!-- ===========================
         BOOK IMPORT — who may approve a proposed correction (#1766, D-185)
         =========================== -->
<?php if (settingsHubShow('import-approval')): /* settings-card:import-approval */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="import-approval">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-person-check me-2"></i>Who may approve imported corrections
            </h2>
        </div>
        <div class="card-body">
            <p class="small text-secondary">
                Book import can propose a correction to a song already in a songbook. The song changes only
                when an Admin or Global Admin approves it. Who sent it and who approved it are both recorded.
                This setting is shared by all three sites, and only a Global Admin can change it.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_import_approval">
                <fieldset class="mb-3"<?= $canSetImportApproval ? '' : ' disabled' ?>>
                    <legend class="form-label fs-6">A correction may be approved by</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="import_approval_rule" value="one_admin" id="iar_one"<?= $importApprovalRule === 'one_admin' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="iar_one">One administrator, who may be the person who sent it</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="import_approval_rule" value="second_admin" id="iar_two"<?= $importApprovalRule === 'second_admin' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="iar_two">A second administrator, never the person who sent it</label>
                    </div>
                </fieldset>
                <button type="submit" class="btn btn-primary"<?= $canSetImportApproval ? '' : ' disabled' ?>>
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:import-approval */ ?>

    <!-- ===========================
         SONG EDITOR SECTION (auto-save)
         =========================== -->
<?php if (settingsHubShow('editor')): /* settings-card:editor */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-editor">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-pencil-square me-2"></i>Song Editor
            </h2>
            <span class="badge <?= $editorAutosaveChannels === [] ? 'bg-secondary' : 'bg-success' ?> ms-auto">
                <?= $editorAutosaveChannels === [] ? 'Auto-save: off everywhere' : 'Auto-save on for: ' . htmlspecialchars(implode(', ', array_map(static fn(string $c): string => $c === 'alpha' ? 'Alpha (dev)' : ucfirst($c), $editorAutosaveChannels)), ENT_QUOTES, 'UTF-8') ?>
            </span>
        </div>
        <div class="card-body">
            <h3 class="h6">Auto-save</h3>
            <p class="small text-secondary">
                Editors save only when someone presses Save (or Ctrl/Cmd+S). Tick a site below to let its
                editors also save by themselves a short while after the last change. Even then, a new song,
                tune, publisher or work is only created when someone presses Save. Auto-save is off on every
                site until you tick it. Settings are shared between the three sites, so ticking Production
                changes the live site.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_editor_autosave">
                <div class="mb-3">
                    <label class="form-label mb-1" id="editor-autosave-channels-label">Auto-save on</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="editor-autosave-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $asOpt => $asLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="editor_autosave_ch[]"
                                       value="<?= $asOpt ?>" id="eas_ch_<?= $asOpt ?>"<?= in_array($asOpt, $editorAutosaveChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="eas_ch_<?= $asOpt ?>">
                                    <?= $asLabel /* fixed, safe strings from the loop above: no user input */ ?>
                                    <?php if ($asOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="mb-3" style="max-width: 22rem;">
                    <label class="form-label" for="editor_autosave_delay">Wait this many seconds after the last change</label>
                    <input type="number" class="form-control" id="editor_autosave_delay" name="editor_autosave_delay"
                           min="<?= EDITOR_AUTOSAVE_DELAY_MIN ?>" max="<?= EDITOR_AUTOSAVE_DELAY_MAX ?>" step="1"
                           value="<?= (int)$editorAutosaveDelay ?>">
                    <div class="form-text"><?= EDITOR_AUTOSAVE_DELAY_MIN ?> to <?= EDITOR_AUTOSAVE_DELAY_MAX ?> seconds; usual wait <?= EDITOR_AUTOSAVE_DELAY_DEFAULT ?>. It applies the next time an editor page loads.</div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save auto-save setting
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:editor */ ?>

    <!-- ===========================
         INTAPPSAPI GATEWAY SECTION (#1725/#1732) — dormant by design
         =========================== -->
<?php if (settingsHubShow('intappsapi')): /* settings-card:intappsapi */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-intappsapi">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-broadcast-pin me-2"></i>IntAppsAPI Gateway
            </h2>
            <span class="d-flex align-items-center gap-2">
                <?php /* #2003 — "Connect a service" wizard launcher. Additive: opens the
                         ONE shared modal (§6.5) with data-integration naming this card;
                         the badge beside it is untouched. type="button" is load-bearing
                         (the #1999 lesson) — this page has no surrounding <form> today,
                         but a bare <button> with no explicit type still defaults to
                         type="submit" and would otherwise submit whichever form the
                         browser deems nearest. */ ?>
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal"
                        data-bs-target="#integrationConnectModal" data-integration="intapps">
                    <i aria-hidden="true" class="bi bi-magic me-1"></i>Set up with a guide
                </button>
                <span class="badge <?= $intappsResolvedEnabled ? 'bg-success' : 'bg-secondary' ?>">
                    <?= $intappsResolvedEnabled ? 'Active' : 'Dormant' ?>
                </span>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                Credentials + per-channel enablement for the MWBM-IntAppsAPI gateway — a
                server-proxied, cache-first, fail-open feature-flag kill switch (never a source
                of content-access decisions; those stay entirely local). <strong>Dormant by
                design</strong> — with no channel listed below, this integration performs zero
                HTTP calls and zero database reads beyond this page, byte-identical to a build
                with no gateway integration at all. Full status + snapshot viewer:
                <a href="/manage/intapps-status">IntApps Gateway status</a>.
            </p>
            <?php if (!$intappsAppUuidVal && !$intappsApiKeySet && !$intappsHmacSecretSet): ?>
                <p class="small text-body-secondary border-start border-secondary border-3 ps-2 mb-3">
                    <i aria-hidden="true" class="bi bi-info-circle me-1"></i><strong>Dormant — awaiting gateway
                    registration (#1726).</strong> Nothing below is an error; it is the expected
                    state until the owner-only gateway-registration prerequisite closes and
                    real credentials are pasted here.
                </p>
            <?php endif; ?>
            <form data-unsaved method="post" class="row g-3 admin-form-row mb-2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_intappsapi">
                <div class="col-md-6">
                    <label for="intappsapi_enabled_channels" class="form-label">Enabled channels</label>
                    <input type="text" name="intappsapi_enabled_channels" id="intappsapi_enabled_channels"
                           class="form-control" placeholder="e.g. alpha  (leave blank to stay fully dormant)"
                           value="<?= htmlspecialchars($intappsEnabledChannelsVal, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Comma-separated: <code>alpha</code>, <code>beta</code>,
                        <code>production</code>, or <code>all</code>. Empty = dormant everywhere
                        (the shipped default). Canary on <code>alpha</code> first — this is the
                        <strong>only</strong> per-environment brake, since all three docroots share
                        one database.</div>
                </div>
                <div class="col-md-6">
                    <label for="intappsapi_base_url" class="form-label">Gateway base URL</label>
                    <input type="text" name="intappsapi_base_url" id="intappsapi_base_url"
                           class="form-control" placeholder="<?= htmlspecialchars(INTAPPS_DEFAULT_BASE_URL, ENT_QUOTES, 'UTF-8') ?>"
                           value="<?= htmlspecialchars($intappsBaseUrlVal, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Must start with <code>https://</code>.</div>
                </div>
                <div class="col-md-4">
                    <label for="intappsapi_app_slug" class="form-label">App slug</label>
                    <input type="text" name="intappsapi_app_slug" id="intappsapi_app_slug"
                           class="form-control" placeholder="<?= htmlspecialchars(INTAPPS_DEFAULT_APP_SLUG, ENT_QUOTES, 'UTF-8') ?>"
                           value="<?= htmlspecialchars($intappsAppSlugVal, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-8">
                    <label for="intappsapi_app_uuid" class="form-label">App UUID</label>
                    <input type="text" name="intappsapi_app_uuid" id="intappsapi_app_uuid"
                           class="form-control" placeholder="11111111-2222-3333-4444-555555555555"
                           value="<?= htmlspecialchars($intappsAppUuidVal, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-6">
                    <label for="intappsapi_api_key" class="form-label">
                        API key <?= $intappsApiKeySet ? '<span class="badge bg-success">set</span>' : '<span class="badge bg-secondary">not set</span>' ?>
                    </label>
                    <input type="password" name="intappsapi_api_key" id="intappsapi_api_key"
                           class="form-control" autocomplete="off"
                           placeholder="<?= $intappsApiKeySet ? '(unchanged — leave blank to keep)' : '' ?>">
                </div>
                <div class="col-md-6">
                    <label for="intappsapi_hmac_secret" class="form-label">
                        HMAC secret <?= $intappsHmacSecretSet ? '<span class="badge bg-success">set</span>' : '<span class="badge bg-secondary">not set</span>' ?>
                    </label>
                    <input type="password" name="intappsapi_hmac_secret" id="intappsapi_hmac_secret"
                           class="form-control" autocomplete="off"
                           placeholder="<?= $intappsHmacSecretSet ? '(unchanged — leave blank to keep)' : '' ?>">
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save IntAppsAPI settings
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:intappsapi */ ?>

    <!-- ===========================
         CUERCODE QR SECTION (owner directive 2026-08-05) — dormant until keyed
         =========================== -->
<?php if (settingsHubShow('cuercode')): /* settings-card:cuercode */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-cuercode">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-qr-code me-2"></i>CueRCode QR Generator
            </h2>
            <span class="d-flex align-items-center gap-2">
                <?php /* #2003 — "Connect a service" wizard launcher (see the IntAppsAPI
                         card above for the full rationale comment). */ ?>
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal"
                        data-bs-target="#integrationConnectModal" data-integration="cuercode">
                    <i aria-hidden="true" class="bi bi-magic me-1"></i>Set up with a guide
                </button>
                <span class="badge <?= $cuercodeConfigured ? 'bg-success' : 'bg-secondary' ?>">
                    <?= $cuercodeConfigured ? 'Active' : 'Dormant' ?>
                </span>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                Credentials for the <a href="https://cuercode.net" target="_blank" rel="noopener">CueRCode</a>
                service, which generates every QR code in iHymns (the print-template QR block and the
                Service-Projection join QR) via its API — server-side, so the secret key never reaches a
                browser. <strong>Dormant until keyed</strong>: with no API key saved, the <code>/qr</code>
                endpoint answers 503 and each QR surface falls back to the plain URL/code text.
            </p>
            <?php if (!$cuercodeApiKeySet): ?>
                <p class="small text-body-secondary border-start border-secondary border-3 ps-2 mb-3">
                    <i aria-hidden="true" class="bi bi-info-circle me-1"></i><strong>Dormant — awaiting an API key.</strong>
                    Generate a key in the CueRCode admin panel and paste it below; QR codes light up the
                    moment it is saved.
                </p>
            <?php endif; ?>
            <form data-unsaved method="post" class="row g-3 admin-form-row mb-2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_cuercode">
                <div class="col-md-6">
                    <label for="cuercode_base_url" class="form-label">Base URL</label>
                    <input type="text" name="cuercode_base_url" id="cuercode_base_url"
                           class="form-control" placeholder="<?= htmlspecialchars(CUERCODE_DEFAULT_BASE_URL, ENT_QUOTES, 'UTF-8') ?>"
                           value="<?= htmlspecialchars($cuercodeBaseUrlVal, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Must start with <code>https://</code>. Default is the production CueRCode service.</div>
                </div>
                <div class="col-md-6">
                    <label for="cuercode_api_key" class="form-label">
                        API key <?= $cuercodeApiKeySet ? '<span class="badge bg-success">set</span>' : '<span class="badge bg-secondary">not set</span>' ?>
                    </label>
                    <input type="password" name="cuercode_api_key" id="cuercode_api_key"
                           class="form-control" autocomplete="off"
                           placeholder="<?= $cuercodeApiKeySet ? '(unchanged — leave blank to keep)' : 'cuercode_…' ?>">
                    <div class="form-text">Generated in the CueRCode admin panel. Encrypted at rest.</div>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save CueRCode settings
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:cuercode */ ?>

    <!-- ===========================
         CAPTCHA SECTION (#947/#340) — dormant until a provider + both keys + a form
         The id is the deep-link target for the dashboard's provider-health
         banner (manage/index.php) — rule #33: a link another page emits is a
         contract, so the anchor lives here rather than being assumed.
         =========================== -->
<?php if (settingsHubShow('captcha')): /* settings-card:captcha */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="captcha">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-shield-check me-2"></i>CAPTCHA (bot protection)
            </h2>
            <span class="d-flex align-items-center gap-2">
                <?php /* #2003 — "Connect a service" wizard launcher (see the IntAppsAPI
                         card above for the full rationale comment). */ ?>
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal"
                        data-bs-target="#integrationConnectModal" data-integration="captcha">
                    <i aria-hidden="true" class="bi bi-magic me-1"></i>Set up with a guide
                </button>
                <span class="badge <?= $captchaConfiguredNow ? 'bg-success' : 'bg-secondary' ?>">
                    <?= $captchaConfiguredNow ? 'Active' : 'Dormant' ?>
                </span>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                A "prove you're human" challenge on the forms you tick below. Verified server-side; the
                secret key never reaches a browser. <strong>Dormant until keyed</strong>: with no provider
                and both keys saved — and at least one form ticked — nothing changes. The per-IP,
                per-account and per-identifier rate limits stay in force underneath regardless.
            </p>
            <?php if (!$captchaConfiguredNow): ?>
                <p class="small text-body-secondary border-start border-secondary border-3 ps-2 mb-3">
                    <i aria-hidden="true" class="bi bi-info-circle me-1"></i><strong>Dormant.</strong>
                    Pick a provider, paste its site key + secret key (create an account with the provider
                    first), then tick the forms to guard. The challenge goes live the moment all three are set.
                </p>
            <?php else: ?>
                <?php
                /* PROVIDER HEALTH STRIP. Rendered only when configured, and
                   built entirely from the stored state — this page never
                   probes on render (an admin loading Settings must not trigger
                   an outbound call). The badge wording deliberately names the
                   REMEDY, not the symptom: "secret rejected" and "unreachable"
                   need completely different actions from an operator. */
                $hsBadgeClass = 'bg-success';
                $hsBadgeText  = 'Provider healthy';
                $hsIcon       = 'bi-check-circle';
                if ($captchaHealthChecked === 0) {
                    $hsBadgeClass = 'bg-secondary';
                    $hsBadgeText  = 'Not yet checked';
                    $hsIcon       = 'bi-question-circle';
                } elseif ($captchaHealthStatusV === 'misconfig') {
                    $hsBadgeClass = 'bg-danger';
                    $hsBadgeText  = 'Secret key rejected by the provider';
                    $hsIcon       = 'bi-key';
                } elseif ($captchaHealthStatusV === 'down') {
                    $hsBadgeClass = 'bg-warning text-dark';
                    $hsBadgeText  = 'Provider unreachable from this server';
                    $hsIcon       = 'bi-exclamation-triangle';
                }
                ?>
                <div class="border-start border-3 <?= $captchaHealthStatusV === 'up' ? 'border-success' : 'border-warning' ?> ps-2 mb-3">
                    <p class="small mb-1">
                        <span class="badge <?= $hsBadgeClass ?>"><i aria-hidden="true" class="bi <?= $hsIcon ?> me-1"></i><?= htmlspecialchars($hsBadgeText, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if ($captchaWindowOpen): ?>
                            <span class="badge bg-warning text-dark ms-1">Grace window OPEN</span>
                        <?php endif; ?>
                        <span class="text-secondary ms-2">
                            <?= $captchaHealthChecked > 0
                                ? 'Last checked ' . ihymnsTimeHtmlEpoch((int)$captchaHealthChecked)
                                : 'No check has run yet — one runs automatically the first time a challenge is refused.' ?>
                        </span>
                    </p>
                    <?php if ($captchaWindowOpen): ?>
                        <p class="small mb-1">
                            Gated forms are currently letting requests through <strong>without</strong> a challenge,
                            <?php if (!empty($captchaHealthV['downSince'])): ?>
                                since <?= ihymnsTimeHtmlEpoch((int)$captchaHealthV['downSince']) ?>,
                            <?php endif; ?>
                            because this server has confirmed the provider is not answering. The per-IP,
                            per-account and per-identifier rate limits, the honeypot and the daily caps
                            are all still enforced underneath — this is the protection level these forms
                            had before the challenge was added, not "no protection". It closes by itself
                            the moment the provider answers again.
                        </p>
                    <?php elseif ($captchaHealthStatusV === 'misconfig'): ?>
                        <p class="small mb-1">
                            The provider is perfectly healthy and is telling us the <strong>secret key</strong>
                            above is wrong. This is not an outage — no amount of waiting will fix it.
                            Paste the correct secret key and save.
                        </p>
                    <?php endif; ?>
                    <p class="small text-secondary mb-1">
                        Requests admitted since this status began: <strong><?= (int)($captchaHealthV['admitCount'] ?? 0) ?></strong>.
                        Browsers reporting the widget would not load: <strong><?= (int)($captchaHealthV['hintCount'] ?? 0) ?></strong>.
                        <?php if ((int)($captchaHealthV['consecutiveFailures'] ?? 0) > 0): ?>
                            Consecutive failed checks: <strong><?= (int)$captchaHealthV['consecutiveFailures'] ?></strong>.
                        <?php endif; ?>
                    </p>
                    <p class="small text-secondary mb-2">
                        <i aria-hidden="true" class="bi bi-info-circle me-1"></i>This answers &ldquo;can <em>this server</em> reach the
                        provider?&rdquo; If the provider is up for us but blocked for some visitors (an ad-blocker, a
                        corporate filter, a regional outage), the status stays healthy and those visitors are still
                        refused &mdash; the &ldquo;widget would not load&rdquo; count above is the only sign of it.
                    </p>
                    <form data-unsaved="off" data-unsaved-reason="Button-only action: nothing is typed into this form, so nothing can be lost" method="post" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="captcha_probe">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                            <i aria-hidden="true" class="bi bi-arrow-repeat me-1"></i>Check provider now
                        </button>
                    </form>
                </div>
            <?php endif; ?>
            <form data-unsaved method="post" class="row g-3 admin-form-row mb-2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_captcha">
                <div class="col-md-4">
                    <label for="captcha_provider" class="form-label">Provider</label>
                    <select name="captcha_provider" id="captcha_provider" class="form-select">
                        <option value="none"<?= $captchaProviderVal === 'none' ? ' selected' : '' ?>>None (off)</option>
                        <?php foreach ($captchaProvidersReg as $pKey => $pEntry): ?>
                            <?php if (empty($pEntry['selectable'])) { continue; } ?>
                            <option value="<?= htmlspecialchars((string)$pKey, ENT_QUOTES, 'UTF-8') ?>"<?= $captchaProviderVal === $pKey ? ' selected' : '' ?>>
                                <?= htmlspecialchars((string)($pEntry['label'] ?? $pKey), ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Turnstile, hCaptcha and reCAPTCHA v2 are supported.</div>
                </div>
                <div class="col-md-4">
                    <label for="captcha_site_key" class="form-label">Site key</label>
                    <input type="text" name="captcha_site_key" id="captcha_site_key"
                           class="form-control" autocomplete="off"
                           value="<?= htmlspecialchars($captchaSiteKeyVal, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Public — sent to browsers to draw the widget.</div>
                </div>
                <div class="col-md-4">
                    <label for="captcha_secret_key" class="form-label">
                        Secret key <?= $captchaSecretSet ? '<span class="badge bg-success">set</span>' : '<span class="badge bg-secondary">not set</span>' ?>
                    </label>
                    <input type="password" name="captcha_secret_key" id="captcha_secret_key"
                           class="form-control" autocomplete="off"
                           placeholder="<?= $captchaSecretSet ? '(unchanged — leave blank to keep)' : 'provider secret key' ?>">
                    <div class="form-text">Server-side only. Encrypted at rest; never sent to a browser.</div>
                </div>
                <div class="col-12">
                    <label class="form-label mb-1" id="captcha-guard-forms-label">Guard these forms</label>
                    <p class="form-text small mt-0 mb-2">
                        If the provider ever goes down, a guarded form normally falls back to the ordinary
                        rate limits rather than locking people out &mdash; automatically, and only while
                        <em>this server</em> has confirmed the provider is not answering. Tick
                        &ldquo;keep strict&rdquo; on a form you would rather see fail than let through
                        during such an outage.
                    </p>
                    <div class="row g-2" role="group" aria-labelledby="captcha-guard-forms-label">
                        <?php foreach (captchaFormKeys() as $fKey): ?>
                            <?php
                            $fMeta   = $captchaFormMeta[$fKey] ?? ['label' => $fKey, 'caption' => ''];
                            $fId     = 'captcha_form_' . preg_replace('/[^a-z0-9_]/', '', (string)$fKey);
                            $fStrId  = 'captcha_strict_' . preg_replace('/[^a-z0-9_]/', '', (string)$fKey);
                            $fOn     = in_array($fKey, $captchaEnabledFormsV, true);
                            $fStrict = in_array($fKey, $captchaStrictFormsV, true);
                            ?>
                            <div class="col-md-6">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="captcha_forms[]"
                                           value="<?= htmlspecialchars((string)$fKey, ENT_QUOTES, 'UTF-8') ?>"
                                           id="<?= htmlspecialchars($fId, ENT_QUOTES, 'UTF-8') ?>"<?= $fOn ? ' checked' : '' ?>>
                                    <label class="form-check-label" for="<?= htmlspecialchars($fId, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars((string)$fMeta['label'], ENT_QUOTES, 'UTF-8') ?>
                                    </label>
                                    <?php if (($fMeta['caption'] ?? '') !== ''): ?>
                                        <div class="form-text small"><?= htmlspecialchars((string)$fMeta['caption'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                    <div class="form-check form-check-inline mt-1 ms-1">
                                        <input class="form-check-input" type="checkbox" name="captcha_strict_forms[]"
                                               value="<?= htmlspecialchars((string)$fKey, ENT_QUOTES, 'UTF-8') ?>"
                                               id="<?= htmlspecialchars($fStrId, ENT_QUOTES, 'UTF-8') ?>"<?= $fStrict ? ' checked' : '' ?>>
                                        <label class="form-check-label small text-secondary" for="<?= htmlspecialchars($fStrId, ENT_QUOTES, 'UTF-8') ?>">
                                            Keep strict during a provider outage
                                        </label>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save CAPTCHA settings
                    </button>
                </div>
            </form>

            <details class="small mt-3">
                <summary class="text-secondary">If you are ever locked out &mdash; the emergency switch</summary>
                <div class="mt-2">
                    <p class="mb-2">
                        Guarding <strong>both</strong> sign-in forms (Login and Admin login) means every way into an
                        admin session goes through the challenge. Normally that is safe: if the provider goes down,
                        the fallback above lets people back in on their own. But if the challenge is broken in a way
                        the fallback cannot cover &mdash; a wrong secret key you have not noticed yet, or forms you
                        have marked &ldquo;keep strict&rdquo; &mdash; nobody can sign in to undo it.
                    </p>
                    <p class="mb-2">
                        The way back in needs no database and no working login:
                    </p>
                    <ol class="mb-2">
                        <li>Connect over SFTP with the same credentials the site is deployed with.</li>
                        <li>Create an <strong>empty</strong> file called <code>CAPTCHA_DISABLED</code> inside the
                            private <code>includes/</code> folder, next to <code>captcha.php</code>.</li>
                        <li>CAPTCHA switches off completely and instantly &mdash; every form goes back to how it
                            behaved before the challenge was added. Nothing else changes, and no other setting is
                            touched.</li>
                        <li>Sign in, fix the problem here, then delete the file to switch the challenge back on.</li>
                    </ol>
                    <p class="mb-0 text-secondary">
                        That folder is not reachable from the web, so the file cannot be created or read by a
                        visitor. Its presence can only ever <em>disable</em> the challenge &mdash; it can never
                        enable or bypass anything else.
                    </p>
                </div>
            </details>
        </div>
    </div>
<?php endif; /* /settings-card:captcha */ ?>

    <!-- ===========================
         OUTBOUND WEBHOOKS SECTION (#1909)
         =========================== -->
<?php if (settingsHubShow('webhooks')): /* settings-card:webhooks */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-webhooks">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-broadcast me-2"></i>Partner webhooks
            </h2>
            <span class="d-flex align-items-center gap-2">
                <?php /* #2004 — "Connect a service" wizard launcher (see the IntAppsAPI
                         card's own rationale comment near the top of this page). */ ?>
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal"
                        data-bs-target="#integrationConnectModal" data-integration="webhooks">
                    <i aria-hidden="true" class="bi bi-magic me-1"></i>Set up with a guide
                </button>
                <a href="/manage/webhooks" class="btn btn-sm btn-outline-light">
                    <i aria-hidden="true" class="bi bi-list-ul me-1"></i>Manage subscriptions
                </a>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                Outbound event delivery (#1909): external systems subscribe on
                <a href="/manage/webhooks">Webhooks</a> and receive signed HTTP callbacks
                when songs / songbooks change, a set-list is shared, or a service goes live. This card is the
                <strong>master switch</strong> and the drain-key custody — the tables do nothing until a channel
                is ticked below.
            </p>
            <?php if ($webhookNewDrainKey !== null): ?>
                <div class="alert alert-warning" role="alert">
                    <strong>New drain key — copy it now, it is shown only once:</strong>
                    <code class="user-select-all d-block mt-1"><?= htmlspecialchars($webhookNewDrainKey, ENT_QUOTES, 'UTF-8') ?></code>
                    <span class="small">Use it as <code>?key=…</code> on the drain endpoint (below).</span>
                </div>
            <?php endif; ?>
            <form data-unsaved method="post" class="mb-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_webhooks">
                <div class="mb-3">
                    <label class="form-label mb-1" id="webhook-channels-label">Enabled channels</label>
                    <div class="d-flex flex-wrap gap-3" role="group" aria-labelledby="webhook-channels-label">
                        <?php foreach (['alpha', 'beta', 'production'] as $chOpt): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="webhooks_channels[]"
                                       value="<?= $chOpt ?>" id="wh_ch_<?= $chOpt ?>"<?= in_array($chOpt, $webhookChannelsV, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="wh_ch_<?= $chOpt ?>">
                                    <?= ucfirst($chOpt) ?>
                                    <?php if ($chOpt === $webhookThisChannel): ?><span class="badge bg-info text-dark ms-1">this env</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text">
                        Empty = fully dormant (no delivery on any channel). Ticking a channel activates delivery
                        there — the three docroots share one database, so this is per-environment.
                    </div>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" name="webhook_allow_loopback"
                           value="1" id="wh_loopback"<?= $webhookLoopbackV ? ' checked' : '' ?>>
                    <label class="form-check-label" for="wh_loopback">
                        Allow <code>http://127.0.0.1</code> targets (local testing only)
                    </label>
                </div>
                <div class="mb-3" role="group" aria-labelledby="webhook-drain-key-label">
                    <label class="form-label mb-1" id="webhook-drain-key-label">
                        Drain key
                        <?= $webhookDrainKeySet ? '<span class="badge bg-success">set</span>' : '<span class="badge bg-secondary">not set</span>' ?>
                    </label>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="webhook_regenerate_drain_key"
                               value="1" id="wh_regen">
                        <label class="form-check-label" for="wh_regen">
                            Regenerate the drain key on save (shown once)
                        </label>
                    </div>
                    <div class="form-text">
                        Authorises the drain endpoint a cron / uptime monitor pokes to progress retries:<br>
                        <?php /* "/webhook-drain", never "/webhook-drain.php" (routing-bug fix, rules
                                 #33/#38/#42) — this is a real command an admin copy-pastes into a
                                 crontab, so the URL shown here must be the one .htaccess actually
                                 routes; see .htaccess and webhook-drain.php's own doc-block. */ ?>
                        <code>curl -fsS "https://<?= htmlspecialchars($webhookThisChannel === 'production' ? 'ihymns.app' : ($webhookThisChannel === 'beta' ? 'beta.ihymns.app' : 'dev.ihymns.app'), ENT_QUOTES, 'UTF-8') ?>/webhook-drain?key=&lt;drain key&gt;"</code>
                        every minute. Server-side secret, encrypted at rest.
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save webhook settings
                </button>
            </form>
            <hr class="border-secondary">
            <div class="small">
                <div class="mb-1">
                    <strong>Status on this environment (<?= htmlspecialchars($webhookThisChannel, ENT_QUOTES, 'UTF-8') ?>):</strong>
                    <?php if ($webhookEnabledHere): ?>
                        <span class="badge bg-success">enabled</span>
                    <?php else: ?>
                        <span class="badge bg-secondary">dormant</span>
                    <?php endif; ?>
                </div>
                <div>Active subscriptions: <strong><?= (int)$webhookHealthV['active_subs'] ?></strong></div>
                <div>Deliveries due now: <strong><?= (int)$webhookHealthV['due_now'] ?></strong>
                    <?php if ($webhookHealthV['oldest_due_age_secs'] !== null): ?>
                        (oldest waiting <?= (int)round($webhookHealthV['oldest_due_age_secs'] / 60) ?> min)
                    <?php endif; ?>
                </div>
                <div>Last drain: <strong><?= $webhookHealthV['last_drain_at'] !== null ? htmlspecialchars((string)$webhookHealthV['last_drain_at'], ENT_QUOTES, 'UTF-8') . ' UTC' : 'never — cron not wired' ?></strong></div>
            </div>
        </div>
    </div>
<?php endif; /* /settings-card:webhooks */ ?>

    <!-- ===========================
         LANGUAGE REGISTRY REFRESH SECTION (BCP 47 registry plan §3, M1)
         =========================== -->
<?php if (settingsHubShow('language-registry')): /* settings-card:language-registry */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-language-registry">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-translate me-2"></i>Language registry refresh
            </h2>
            <a href="/manage/languages" class="btn btn-sm btn-outline-light">
                <i aria-hidden="true" class="bi bi-list-ul me-1"></i>Manage languages
            </a>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                Keeps the IETF BCP 47 / IANA Language Subtag Registry + CLDR display names (#738) current
                automatically — a monthly GitHub Action pokes the endpoint below so nobody has to remember to
                click "Refresh from IANA + CLDR" on
                <a href="/manage/setup-database">Setup / Database</a> by hand. This card is the
                key custody only; the refresh itself runs server-side against the SAME core the manual button uses.
            </p>
            <?php if (!$langRefreshSchemaReady): ?>
                <div class="alert alert-warning small mb-3" role="alert">
                    <strong>Dormant:</strong> the #738 reference-data schema hasn't been applied on this shared
                    database yet. Press "Run IANA + CLDR Import" on
                    <a href="/manage/setup-database" class="alert-link">Setup / Database</a> once — after that this
                    endpoint (and every scheduled refresh) works with no further schema changes, ever.
                </div>
            <?php endif; ?>
            <?php if ($langRefreshNewKey !== null): ?>
                <div class="alert alert-warning" role="alert">
                    <strong>New refresh key — copy it now, it is shown only once:</strong>
                    <code class="user-select-all d-block mt-1"><?= htmlspecialchars($langRefreshNewKey, ENT_QUOTES, 'UTF-8') ?></code>
                    <span class="small">Paste it as the <code>IHYMNS_LANG_REFRESH_KEY</code> repository secret (or use it as <code>X-Refresh-Key</code> on the endpoint below).</span>
                </div>
            <?php endif; ?>
            <form data-unsaved method="post" class="mb-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_language_registry_refresh">
                <div class="mb-3" role="group" aria-labelledby="lang-refresh-key-label">
                    <label class="form-label mb-1" id="lang-refresh-key-label">
                        Refresh key
                        <?= $langRefreshKeySet ? '<span class="badge bg-success">set</span>' : '<span class="badge bg-secondary">not set</span>' ?>
                    </label>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="language_registry_refresh_regenerate_key"
                               value="1" id="lrr_regen">
                        <label class="form-check-label" for="lrr_regen">
                            Regenerate the refresh key on save (shown once)
                        </label>
                    </div>
                    <div class="form-text">
                        Authorises the endpoint a GitHub Action (or any cron / uptime monitor) pokes monthly to
                        silently re-check IANA + CLDR and update this shared database:<br>
                        <?php /* "/language-registry-refresh", never "/language-registry-refresh.php" — this
                                 is a real command an operator copy-pastes into a repository secret / crontab,
                                 so the URL shown here must be the one .htaccess actually routes (rules
                                 #33/#38/#41/#42; see .htaccess + language-registry-refresh.php's own
                                 doc-block). Host resolution mirrors the webhook drain card immediately
                                 above. */ ?>
                        <code>curl -fsS -X POST "https://<?= htmlspecialchars($webhookThisChannel === 'production' ? 'ihymns.app' : ($webhookThisChannel === 'beta' ? 'beta.ihymns.app' : 'dev.ihymns.app'), ENT_QUOTES, 'UTF-8') ?>/language-registry-refresh" -H "X-Refresh-Key: &lt;refresh key&gt;"</code>
                        every month (or on demand). Server-side secret, encrypted at rest. Stays 503-dormant until
                        both this key AND the #738 schema (above) are in place.
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:language-registry */ ?>

    <!-- ===========================
         LIVE FOLLOW SECTION (#1770 §4.7 — app-default idle timeout)
         =========================== -->
<?php if (settingsHubShow('live-follow-idle')): /* settings-card:live-follow-idle */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-live-follow-idle">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-broadcast-pin me-2"></i>Go Live
            </h2>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                A worship leader's "Go Live" session auto-closes after this many minutes with no
                genuine leader interaction (opening the app doesn't count — reading, navigating,
                or driving a section does). This is the site-wide DEFAULT — a leader's own
                <a href="/settings">Settings</a> can shorten or lengthen it,
                and an organisation can override or lock it on
                <a href="/manage/organisations">Organisations</a>
                (site admin) or <a href="/manage/my-organisations">My organisations</a>
                (org admin).
            </p>
            <form data-unsaved method="post" class="row g-3 admin-form-row">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_live_follow_idle">
                <div class="col-auto">
                    <label for="live_follow_idle_timeout_minutes" class="form-label">Idle-timeout default (minutes)</label>
                    <input type="number" name="live_follow_idle_timeout_minutes" id="live_follow_idle_timeout_minutes"
                           class="form-control" style="max-width: 10rem;"
                           min="<?= LIVE_FOLLOW_IDLE_TIMEOUT_MIN_MINUTES ?>" max="<?= LIVE_FOLLOW_IDLE_TIMEOUT_MAX_MINUTES ?>" step="1"
                           value="<?= (int)$liveFollowIdleTimeoutVal ?>">
                    <div class="form-text">
                        <?= LIVE_FOLLOW_IDLE_TIMEOUT_MIN_MINUTES ?>&ndash;<?= LIVE_FOLLOW_IDLE_TIMEOUT_MAX_MINUTES ?> minutes; default
                        <?= LIVE_FOLLOW_IDLE_TIMEOUT_DEFAULT_MINUTES ?>. Only affects sessions started AFTER this is saved —
                        already-running sessions keep the value they were started with.
                    </div>
                </div>
                <div class="col-auto">
                    <span class="form-label admin-label-spacer" aria-hidden="true"></span>
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:live-follow-idle */ ?>

<?php if (settingsHubShow('church-service-extras')): /* settings-card:church-service-extras */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-church-service-extras">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-projector me-2"></i>Church service extras
            </h2>
            <span class="badge <?= $churchServiceExtrasChannels === [] ? 'bg-secondary' : 'bg-success' ?>">
                <?= $churchServiceExtrasChannels === [] ? 'Off everywhere' : 'On for ' . count($churchServiceExtrasChannels) . ' of 3 sites' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-2">
                Two extras for church services. (1) The church service screen can show the words of the song,
                with a small joining code in the corner, instead of the code only. (2) The leader can pick one of
                their set lists and run the service from it with Previous song and Next song, and people following
                see &ldquo;Song 3 of 7&rdquo;.
            </p>
            <p class="small text-secondary mb-3">
                While a site is off, church services work exactly as they did before. Off by default.
            </p>
            <form data-unsaved method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_church_service_extras">
                <div class="mb-2">
                    <label class="form-label mb-1" id="church-service-extras-channels-label">Switched on for</label>
                    <div class="d-flex flex-column gap-2" role="group" aria-labelledby="church-service-extras-channels-label">
                        <?php foreach (['production' => 'Production (ihymns.app)', 'beta' => 'Beta (beta.ihymns.app)', 'alpha' => 'Alpha &mdash; dev (dev.ihymns.app)'] as $csOpt => $csLabel): ?>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="church_service_extras_ch[]"
                                       value="<?= $csOpt ?>" id="cse_ch_<?= $csOpt ?>"<?= in_array($csOpt, $churchServiceExtrasChannels, true) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="cse_ch_<?= $csOpt ?>">
                                    <?= $csLabel /* fixed, safe strings from the loop above: no user input */ ?>
                                    <?php if ($csOpt === $envCurrent): ?><span class="badge bg-info text-dark ms-1">this site</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i aria-hidden="true" class="bi bi-save me-1"></i>Save church service extras switch
                </button>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:church-service-extras */ ?>

    <!-- ===========================
         ADMIN SIGN-IN LENGTH (D-105, #2395)
         =========================== -->
    <?php
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';
        $adminIdleMin = (int)(adminIdleLimitFromSetting(getAppSetting(ADMIN_IDLE_SETTING_KEY, null)) / 60);
        [$adminIdleAmt, $adminIdleUnit] = $adminIdleMin % 1440 === 0 ? [intdiv($adminIdleMin, 1440), 'days']
            : ($adminIdleMin % 60 === 0 ? [intdiv($adminIdleMin, 60), 'hours'] : [$adminIdleMin, 'minutes']);
    ?>
<?php if (settingsHubShow('activity-log-keep')): /* settings-card:activity-log-keep */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="activity-log-keep">
        <div class="card-header admin-card-header">
            <h2 class="h5 mb-0"><i aria-hidden="true" class="bi bi-calendar-x me-2"></i>Activity log: how long it is kept</h2>
        </div>
        <div class="card-body">
        <?php if (($currentUser['role'] ?? '') !== 'global_admin'): ?>
            <p class="small text-secondary mb-0">Only a Global Admin can see and change this.</p>
        <?php else:
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log_keep.php';
            $keep = activityLogKeepRead($db);
            $keepShown = $keepPreview['days'] ?? $keep['days'];
            $keepOwn = !isset(ACTIVITY_LOG_KEEP_CHOICES[$keepShown]);
            $keepLast = activityLogKeepLastRun($db);
            $keepRemaining = null;
            $keepBlockedWhy = null;
            try {
                $keepBlockedWhy = activityLogKeepBlocked($db);
                if ($keep['state'] === 'period' && !$keep['pending']) {
                    $keepRemaining = activityLogKeepCount($db, $keep['days'])['remove'];
                }
            } catch (\Throwable $e) {
                error_log('[manage configuration activity-log-keep] ' . $e->getMessage());
            }
        ?>
            <p class="small text-secondary mb-3">
                The activity log records what happens on the site, including internet addresses. Choose how long
                lines are kept. Until you choose, nothing is deleted. A shorter period starts 24 hours after you
                save it, so a mistake can be undone. Licence-usage records for CCLI reports are stored separately
                and are not affected. Lines that are the only copy of song information are kept, with the person's
                account, internet address and browser details removed at the chosen age. Backups hold older lines
                until those backups are removed.
            </p>
            <?php if ($keep['state'] === 'unreadable'): ?>
                <p class="alert alert-warning small" role="alert">The setting could not be read, so nothing is being deleted.</p>
            <?php elseif ($keep['state'] === 'damaged'): ?>
                <p class="alert alert-warning small" role="alert">The saved setting is damaged, so nothing is being deleted. Choose again and save.</p>
            <?php elseif ($keep['state'] === 'never'): ?>
                <p class="mb-2"><strong>Now:</strong> not chosen yet. Nothing is deleted.</p>
                <?php if ($keep['old'] !== null && activityLogKeepValidDays((int)$keep['old']) && (int)$keep['old'] > 0): ?>
                    <p class="small text-secondary">An older setting said <?= (int)$keep['old'] ?> days. It is not used until you choose it here.</p>
                <?php endif; ?>
            <?php elseif ($keep['pending']): ?>
                <p class="mb-2"><strong>Chosen:</strong> <?= htmlspecialchars(activityLogKeepWords($keep['days']), ENT_QUOTES, 'UTF-8') ?>.
                    Nothing is deleted before <?= ihymnsTimeHtml($keep['start']) ?>.</p>
                <?php if ($keep['prev'] !== $keep['days']): ?>
                    <form data-unsaved method="post" class="mb-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="undo_activity_log_keep">
                        <button type="submit" class="btn btn-sm btn-outline-warning"><i aria-hidden="true" class="bi bi-arrow-counterclockwise me-1"></i>Undo</button>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <p class="mb-2"><strong>Now:</strong> <?= htmlspecialchars(activityLogKeepWords($keep['days']), ENT_QUOTES, 'UTF-8') ?>.</p>
            <?php endif; ?>
            <?php if ($keepBlockedWhy === 'no_record_table'): ?>
                <p class="alert alert-warning small" role="alert">Nothing can be deleted until the &ldquo;Activity-log clean-up record&rdquo; update has been run on the Database Setup page.</p>
            <?php elseif ($keepBlockedWhy === 'restore'): ?>
                <p class="alert alert-warning small" role="alert">A database restore left a note, so nothing is being deleted.</p>
            <?php endif; ?>
            <p class="small text-secondary">
                <?php if ($keepLast !== null): ?>Last clean-up: <?= ihymnsTimeHtml($keepLast['at']) ?>, <?= number_format($keepLast['lines']) ?> line(s) removed.<?php else: ?>No clean-up has removed anything yet.<?php endif; ?>
                <?php if ($keepRemaining !== null): ?> Lines waiting to be removed: <?= number_format($keepRemaining) ?>.<?php endif; ?>
            </p>

            <?php if ($keepPreview !== null): ?>
                <div class="alert alert-warning" role="alert">
                    <p class="mb-2">Keeping lines for <strong><?= htmlspecialchars(activityLogKeepWords($keepPreview['days']), ENT_QUOTES, 'UTF-8') ?></strong>
                        would remove <strong><?= number_format($keepPreview['remove']) ?></strong> line(s) as things are now,
                        and keep those from <?= htmlspecialchars($keepPreview['keptFrom'], ENT_QUOTES, 'UTF-8') ?> (UTC) onwards.
                        <?php if ($keepPreview['blank'] > 0): ?><?= number_format($keepPreview['blank']) ?> older line(s) holding song information would be kept, without personal details.<?php endif; ?>
                        Nothing is removed for 24 hours. Removed lines cannot be brought back, except from a backup.</p>
                    <form data-unsaved method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="save_activity_log_keep">
                        <input type="hidden" name="activity_log_keep_choice" value="own">
                        <input type="hidden" name="activity_log_keep_days" value="<?= (int)$keepPreview['days'] ?>">
                        <input type="hidden" name="activity_log_keep_confirm" value="<?= (int)$keepPreview['days'] ?>">
                        <button type="submit" class="btn btn-warning btn-sm">Yes, keep for <?= htmlspecialchars(activityLogKeepWords($keepPreview['days']), ENT_QUOTES, 'UTF-8') ?></button>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= htmlspecialchars(settingsHubUrl('security', 'activity-log-keep'), ENT_QUOTES, 'UTF-8') ?>">Cancel</a>
                    </form>
                </div>
            <?php endif; ?>

            <form data-unsaved method="post" class="row g-3 admin-form-row">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_activity_log_keep">
                <div class="col-auto">
                    <label for="activity_log_keep_choice" class="form-label">Keep lines for</label>
                    <select name="activity_log_keep_choice" id="activity_log_keep_choice" class="form-select">
                        <?php foreach (ACTIVITY_LOG_KEEP_CHOICES as $d => $words): ?>
                            <option value="<?= $d ?>"<?= !$keepOwn && $d === $keepShown ? ' selected' : '' ?>><?= htmlspecialchars($words, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                        <option value="own"<?= $keepOwn ? ' selected' : '' ?>>My own number of days</option>
                    </select>
                </div>
                <div class="col-auto">
                    <label for="activity_log_keep_days" class="form-label">Own number of days</label>
                    <input type="number" name="activity_log_keep_days" id="activity_log_keep_days" class="form-control" style="max-width: 8rem;"
                           min="<?= ACTIVITY_LOG_KEEP_MIN_DAYS ?>" max="<?= ACTIVITY_LOG_KEEP_MAX_DAYS ?>" step="1" value="<?= $keepOwn ? (int)$keepShown : '' ?>">
                </div>
                <div class="col-auto">
                    <span class="form-label admin-label-spacer" aria-hidden="true"></span>
                    <button type="submit" class="btn btn-primary"><i aria-hidden="true" class="bi bi-save me-1"></i>Save</button>
                </div>
            </form>
        <?php endif; ?>
        </div>
    </div>
<?php endif; /* /settings-card:activity-log-keep */ ?>

<?php if (settingsHubShow('admin-idle')): /* settings-card:admin-idle */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="admin-idle">
        <div class="card-header admin-card-header">
            <h2 class="h5 mb-0"><i aria-hidden="true" class="bi bi-hourglass-split me-2"></i>Admin sign-in length</h2>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                How long someone may leave the admin area unused before they must type their
                password again. The default is 30 days, the same as the long sign-in cookie,
                and 30 days is the longest you can choose. A shorter time does not log anyone
                out of the public app. A changed time reaches a person the next time their
                admin session starts (their next sign-in or return after being away).
                It only takes full effect once the &ldquo;Admin sign-in last-used time&rdquo;
                update has been run on the Database Setup page.
            </p>
            <p class="small text-secondary mb-3">
                <strong>What it covers:</strong> the admin pages under /manage only. The admin
                actions of the app&rsquo;s own API (used by native apps and scripts) follow the
                ordinary 30-day sign-in and ignore this setting for now.
            </p>
            <form data-unsaved method="post" class="row g-3 admin-form-row">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_admin_idle">
                <div class="col-auto">
                    <label for="admin_idle_amount" class="form-label">Unused for</label>
                    <input type="number" name="admin_idle_amount" id="admin_idle_amount" class="form-control"
                           style="max-width: 8rem;" min="<?= $adminIdleUnit === 'minutes' ? 5 : 1 ?>" max="<?= ['minutes' => 43200, 'hours' => 720, 'days' => 30][$adminIdleUnit] ?>" step="1" value="<?= (int)$adminIdleAmt ?>">
                </div>
                <div class="col-auto">
                    <label for="admin_idle_unit" class="form-label">Unit</label>
                    <select name="admin_idle_unit" id="admin_idle_unit" class="form-select">
                        <?php foreach (['minutes', 'hours', 'days'] as $u): ?>
                            <option value="<?= $u ?>"<?= $u === $adminIdleUnit ? ' selected' : '' ?>><?= ucfirst($u) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <span class="form-label admin-label-spacer" aria-hidden="true"></span>
                    <button type="submit" class="btn btn-primary"><i aria-hidden="true" class="bi bi-save me-1"></i>Save</button>
                </div>
            </form>
            <script>
            (function () {
                /* Re-check finding 17: the number box follows the unit (30 days = 720 hours = 43200 minutes). */
                var unit = document.getElementById('admin_idle_unit'), amt = document.getElementById('admin_idle_amount');
                if (!unit || !amt) { return; }
                var limits = { minutes: [5, 43200], hours: [1, 720], days: [1, 30] };
                unit.addEventListener('change', function () {
                    var l = limits[unit.value] || limits.days;
                    amt.min = String(l[0]); amt.max = String(l[1]);
                });
            })();
            </script>
        </div>
    </div>
<?php endif; /* /settings-card:admin-idle */ ?>

    <!-- ===========================
         PUBLIC-DOMAIN SUGGESTION SECTION (#1862, epic #1863)
         =========================== -->
<?php if (settingsHubShow('pd-threshold')): /* settings-card:pd-threshold */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-pd-threshold">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-shield-check me-2"></i>Public-domain suggestion
            </h2>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                The Editor2 metadata tab hints "this looks public domain" from a credited
                contributor's death date (life + 70 years — a code constant, not configurable
                here). When no death date is on record, it falls back to assuming a song
                published before this year is public domain. This is a SUGGESTION only —
                curators still tick the Public Domain box themselves; nothing here auto-sets it.
            </p>
            <form data-unsaved method="post" class="row g-3 admin-form-row">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_pd_publication_threshold">
                <div class="col-auto">
                    <label for="pd_publication_year_threshold" class="form-label">Publication-year fallback threshold</label>
                    <input type="number" name="pd_publication_year_threshold" id="pd_publication_year_threshold"
                           class="form-control" style="max-width: 10rem;"
                           min="500" max="2100" step="1"
                           value="<?= (int)$pdPublicationThresholdVal ?>">
                    <div class="form-text">
                        500&ndash;2100; default <?= IHYMNS_PD_PUBLICATION_THRESHOLD_DEFAULT ?>. A song
                        first published before this year is suggested public domain when no
                        death-date basis is available.
                    </div>
                </div>
                <div class="col-auto">
                    <span class="form-label admin-label-spacer" aria-hidden="true"></span>
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:pd-threshold */ ?>

    <!-- ===========================
         APPLE NATIVE APP SECTION (#1401 Team ID + #1402 Sign in with Apple)
         =========================== -->
<?php if (settingsHubShow('apple')): /* settings-card:apple */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-apple">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-apple me-2"></i>Apple native app
            </h2>
            <span class="d-flex align-items-center gap-2">
                <?php /* #2004 — "Connect a service" wizard launcher (see the IntAppsAPI
                         card's own rationale comment near the top of this page). The
                         wizard's scope is Sign in with Apple (+ the Team ID it rides
                         on) — NOT the separate APNs Auth Key section further down this
                         card, which stays a classic-only field group. */ ?>
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal"
                        data-bs-target="#integrationConnectModal" data-integration="siwa">
                    <i aria-hidden="true" class="bi bi-magic me-1"></i>Set up with a guide
                </button>
                <span class="badge <?= $appleTeamId === '' ? 'bg-secondary' : 'bg-success' ?>">
                    <?= $appleTeamId === '' ? 'Team ID not set (AASA uses placeholder)' : 'Team ID set' ?>
                </span>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                The Apple Developer <strong>Team ID</strong> for the <code>app.ihymns</code> bundle
                (developer.apple.com &rarr; Membership — a single fixed value for your Apple account,
                <em>not</em> a secret). This field is the <strong>runtime</strong> source: it is
                embedded into <code>/.well-known/apple-app-site-association</code> so Universal Links
                can open the native app instead of Safari. Left blank, that file still serves valid
                JSON with an obviously-fake <code>TEAMID</code> placeholder — safe, but Universal
                Links won't resolve until a real value is saved here.
            </p>
            <p class="small text-warning-emphasis border-start border-warning border-3 ps-2 mb-3">
                <i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i><strong>This field and the
                <code>APPLE_TEAM_ID</code> GitHub secret are two independent copies that must be
                identical — neither overrides the other.</strong> They are read by <em>different</em>
                systems: the GitHub secret signs the app <strong>at build time</strong> (baked into
                the <code>.ipa</code> via the Apple deploy pipeline), while this field is what the
                server publishes <strong>at runtime</strong> in the AASA file (PHP cannot read GitHub
                secrets, and the web deploy never injects this value). If the two differ, the AASA
                advertises a Team ID the installed app was <em>not</em> signed with, so Universal
                Links silently fail (links open in Safari instead of the app). Paste the same value
                in both places.
            </p>
            <form data-unsaved method="post" class="row g-3 mb-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_apple">
                <div class="col-md-4">
                    <label for="apple_team_id" class="form-label">Apple Team ID</label>
                    <input type="text" name="apple_team_id" id="apple_team_id" class="form-control"
                           style="text-transform: uppercase;" maxlength="10" pattern="[A-Za-z0-9]{10}"
                           placeholder="ABCDE12345"
                           value="<?= htmlspecialchars($appleTeamId, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Exactly 10 letters/digits. Leave blank to clear.</div>
                </div>

                <div class="col-12"><hr class="text-secondary my-2"></div>

                <div class="col-12">
                    <h3 class="h6 mb-1">
                        <i aria-hidden="true" class="bi bi-key me-1"></i>Sign in with Apple (#1402)
                        <span class="badge <?= $appleSiwaKeyId === '' ? 'bg-secondary' : 'bg-success' ?> ms-1" style="font-size: 0.65rem;">
                            <?= $appleSiwaKeyId === '' ? 'Key ID not set' : 'Key ID set' ?>
                        </span>
                        <span class="badge <?= $appleSiwaPrivateKeySet ? 'bg-success' : 'bg-secondary' ?> ms-1" style="font-size: 0.65rem;">
                            <?= $appleSiwaPrivateKeySet ? '.p8 key set' : '.p8 key not set' ?>
                        </span>
                    </h3>
                    <p class="small text-secondary mb-3">
                        Only needed for the best-effort Apple refresh-token exchange (on sign-in) and the
                        Apple-side <code>/auth/revoke</code> call (on account deletion) — verifying an
                        Apple identity token at sign-in needs NEITHER of these (Apple's public key set is
                        fetched directly), so <code>?action=auth_apple</code> works before this section is
                        filled in. developer.apple.com &rarr; Certificates, Identifiers &amp; Profiles
                        &rarr; Keys &rarr; create a key with the <strong>Sign in with Apple</strong>
                        capability enabled for <code>app.ihymns</code> &rarr; download the <code>.p8</code>
                        (one-time download) and note its 10-character Key ID.
                    </p>
                </div>
                <div class="col-md-4">
                    <label for="apple_siwa_key_id" class="form-label">SIWA Key ID</label>
                    <input type="text" name="apple_siwa_key_id" id="apple_siwa_key_id" class="form-control"
                           style="text-transform: uppercase;" maxlength="10" pattern="[A-Za-z0-9]{10}"
                           placeholder="ABCDE12345" autocomplete="off"
                           value="<?= htmlspecialchars($appleSiwaKeyId, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Exactly 10 letters/digits. Leave blank to clear.</div>
                </div>
                <div class="col-md-8">
                    <label for="apple_siwa_private_key" class="form-label">
                        SIWA private key (.p8)
                        <?php if ($appleSiwaPrivateKeySet): ?>
                            <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                        <?php endif; ?>
                    </label>
                    <textarea name="apple_siwa_private_key" id="apple_siwa_private_key" class="form-control font-monospace"
                              rows="4" autocomplete="off" spellcheck="false"
                              placeholder="<?= $appleSiwaPrivateKeySet ? '•••••••• (saved — paste a new .p8 to replace)' : "-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----" ?>"></textarea>
                    <div class="form-text">
                        Paste the ENTIRE downloaded <code>.p8</code> file contents, including the
                        <code>-----BEGIN/END PRIVATE KEY-----</code> lines. Stored in
                        <code>tblAppSettings</code>; never echoed back to this form. This is
                        <strong>not</strong> the App Store Connect API deploy key
                        (<code>APPLE_ASC_KEY_P8</code>) — that is a different key, used only by the
                        release pipeline.
                    </div>
                </div>

                <div class="col-12"><hr class="text-secondary my-2"></div>

                <div class="col-12">
                    <h3 class="h6 mb-1">
                        <i aria-hidden="true" class="bi bi-globe me-1"></i>Sign in with Apple — Web (#1470)
                        <span class="badge <?= $appleSiwaServicesId === '' ? 'bg-secondary' : 'bg-success' ?> ms-1" style="font-size: 0.65rem;">
                            <?= $appleSiwaServicesId === '' ? 'Services ID not set' : 'Services ID set' ?>
                        </span>
                        <span class="badge <?= $appleWebLoginEnabledSetting === '' ? 'bg-secondary' : 'bg-success' ?> ms-1" style="font-size: 0.65rem;">
                            <?= $appleWebLoginEnabledSetting === '' ? 'Disabled on every channel' : ('Enabled: ' . htmlspecialchars($appleWebLoginEnabledSetting, ENT_QUOTES, 'UTF-8')) ?>
                        </span>
                    </h3>
                    <p class="small text-secondary mb-3">
                        Web/PWA Sign in with Apple uses a SEPARATE <strong>Services ID</strong>
                        (developer.apple.com &rarr; Identifiers &rarr; "+" &rarr; Services IDs — grouped
                        under the <code>app.ihymns</code> App ID, same Apple Developer Team as the
                        native app above), <strong>not</strong> the App ID itself. Register the return
                        URL <code>https://&lt;each docroot host&gt;/</code> against that Services ID for
                        EVERY docroot this app is deployed to (e.g. <code>https://ihymns.app/</code>,
                        <code>https://beta.ihymns.app/</code>, <code>https://dev.ihymns.app/</code>) —
                        it must match exactly what the web sign-in button sends, or Apple's code
                        exchange fails. Both fields below are dormant: web sign-in stays entirely
                        unavailable (a clean 503, identical to today) until BOTH a Services ID is
                        saved here AND the current channel is included in the allow-list below.
                    </p>
                </div>
                <div class="col-md-6">
                    <label for="apple_siwa_services_id" class="form-label">Services ID</label>
                    <input type="text" name="apple_siwa_services_id" id="apple_siwa_services_id" class="form-control"
                           maxlength="255" placeholder="app.ihymns.web" autocomplete="off"
                           value="<?= htmlspecialchars($appleSiwaServicesId, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">
                        Not a secret (same visibility class as the native app's bundle id) — but must
                        NOT be <code>app.ihymns</code> (that's the App ID, a different identifier).
                        Leave blank to clear (disables web sign-in on every channel).
                    </div>
                </div>
                <div class="col-md-6">
                    <label for="apple_web_login_enabled" class="form-label">Enabled on channels</label>
                    <input type="text" name="apple_web_login_enabled" id="apple_web_login_enabled" class="form-control"
                           maxlength="60" placeholder="alpha   or   alpha,beta   or   all"
                           value="<?= htmlspecialchars($appleWebLoginEnabledSetting, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">
                        Comma-separated <code>alpha</code> / <code>beta</code> / <code>production</code>,
                        or the single word <code>all</code>. All three docroots share ONE database, so
                        this is a staged-rollout dial for the shared-DB deploy — e.g. start with
                        <code>alpha</code>, widen to <code>alpha,beta</code> once verified, then
                        <code>all</code>. Leave blank to disable on every channel (the safe default).
                    </div>
                </div>

                <div class="col-12"><hr class="text-secondary my-2"></div>

                <div class="col-12">
                    <h3 class="h6 mb-1">
                        <i aria-hidden="true" class="bi bi-bell me-1"></i>APNs Auth Key — Live Activities (#1429)
                        <span class="badge <?= $appleApnsKeyId === '' ? 'bg-secondary' : 'bg-success' ?> ms-1" style="font-size: 0.65rem;">
                            <?= $appleApnsKeyId === '' ? 'Key ID not set' : 'Key ID set' ?>
                        </span>
                        <span class="badge <?= $appleApnsPrivateKeySet ? 'bg-success' : 'bg-secondary' ?> ms-1" style="font-size: 0.65rem;">
                            <?= $appleApnsPrivateKeySet ? '.p8 key set' : '.p8 key not set' ?>
                        </span>
                    </h3>
                    <p class="small text-secondary mb-3">
                        Powers push updates to the Lock Screen / Dynamic Island "Live Activity" card
                        during a Go Live or church service broadcast — entirely dormant (no push is
                        ever attempted) until BOTH fields below are saved. This is a THIRD, SEPARATE
                        Apple key from the Sign in with Apple one above — same Apple Developer Team,
                        different purpose. developer.apple.com &rarr; Certificates, Identifiers &amp;
                        Profiles &rarr; Keys &rarr; create a key with the
                        <strong>Apple Push Notifications service (APNs)</strong> capability enabled
                        &rarr; download the <code>.p8</code> (one-time download) and note its
                        10-character Key ID.
                    </p>
                </div>
                <div class="col-md-4">
                    <label for="apple_apns_key_id" class="form-label">APNs Key ID</label>
                    <input type="text" name="apple_apns_key_id" id="apple_apns_key_id" class="form-control"
                           style="text-transform: uppercase;" maxlength="10" pattern="[A-Za-z0-9]{10}"
                           placeholder="ABCDE12345" autocomplete="off"
                           value="<?= htmlspecialchars($appleApnsKeyId, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Exactly 10 letters/digits. Leave blank to clear.</div>
                </div>
                <div class="col-md-8">
                    <label for="apple_apns_private_key" class="form-label">
                        APNs private key (.p8)
                        <?php if ($appleApnsPrivateKeySet): ?>
                            <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                        <?php endif; ?>
                    </label>
                    <textarea name="apple_apns_private_key" id="apple_apns_private_key" class="form-control font-monospace"
                              rows="4" autocomplete="off" spellcheck="false"
                              placeholder="<?= $appleApnsPrivateKeySet ? '•••••••• (saved — paste a new .p8 to replace)' : "-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----" ?>"></textarea>
                    <div class="form-text">
                        Paste the ENTIRE downloaded <code>.p8</code> file contents, including the
                        <code>-----BEGIN/END PRIVATE KEY-----</code> lines. Stored in
                        <code>tblAppSettings</code>, encrypted at rest; never echoed back to this
                        form. This is <strong>not</strong> the SIWA key above, and <strong>not</strong>
                        the App Store Connect API deploy key (<code>APPLE_ASC_KEY_P8</code>) — those
                        are separate, unrelated keys.
                    </div>
                </div>

                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save Apple settings
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:apple */ ?>

    <!-- ===========================
         NATIVE APP STORES SECTION (#1403/#1462)
         =========================== -->
    <?php $nativeAppsAnySet = ($nativeAppIos !== '' || $nativeAppAndroid !== '' || $nativeAppAmazon !== ''); ?>
<?php if (settingsHubShow('native-apps')): /* settings-card:native-apps */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-native-apps">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-phone me-2"></i>Native app stores
            </h2>
            <span class="badge <?= $nativeAppsAnySet ? 'bg-success' : 'bg-secondary' ?>">
                <?= $nativeAppsAnySet ? 'Configured' : 'Not configured — PWA install prompt only' ?>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3">
                When set, the public site shows a platform-aware <strong>native app download banner</strong>
                (replacing the browser's PWA install prompt on that platform) and emits the matching
                app-store meta tags. Paste either the <strong>full store URL</strong> or the
                <strong>bare ID / package / ASIN</strong> — either is accepted and normalised to the
                canonical value on save. Leave a field blank to clear it (falls back to the PWA install
                prompt, or to the code-level default if one is set).
            </p>
            <!-- Top-aligned grid: labels/inputs line up across all three columns
                 regardless of differing help-text length (the previous
                 `align-items-end` bottom-aligned the columns, producing a ragged
                 staircase because the Apple help text is 3 lines vs 1 for the
                 others). Full-width stacked below lg, 3-across from lg where the
                 long store-URL placeholders have room to breathe. (#1462) -->
            <form data-unsaved method="post" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_native_apps">

                <div class="col-12 col-lg-4">
                    <label for="native_app_ios" class="form-label">
                        <i aria-hidden="true" class="bi bi-apple me-1"></i>Apple App Store
                    </label>
                    <input type="text" name="native_app_ios" id="native_app_ios" class="form-control"
                           placeholder="https://apps.apple.com/app/id1234567890 or 1234567890"
                           value="<?= htmlspecialchars($nativeAppIos, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">
                        Numeric App Store ID, or the full store URL. Covers the universal app
                        (iOS/iPadOS/macOS/tvOS/watchOS/visionOS share one listing).
                    </div>
                </div>

                <div class="col-12 col-lg-4">
                    <label for="native_app_android" class="form-label">
                        <i aria-hidden="true" class="bi bi-google-play me-1"></i>Google Play
                    </label>
                    <input type="text" name="native_app_android" id="native_app_android" class="form-control"
                           placeholder="https://play.google.com/store/apps/details?id=ltd.mwbmpartners.ihymns or ltd.mwbmpartners.ihymns"
                           value="<?= htmlspecialchars($nativeAppAndroid, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">Android package name, or the full Play Store URL.</div>
                </div>

                <div class="col-12 col-lg-4">
                    <label for="native_app_amazon" class="form-label">
                        <i aria-hidden="true" class="bi bi-amazon me-1"></i>Amazon Appstore
                    </label>
                    <input type="text" name="native_app_amazon" id="native_app_amazon" class="form-control"
                           placeholder="https://www.amazon.com/dp/B0XXXXXXXX or B0XXXXXXXX"
                           value="<?= htmlspecialchars($nativeAppAmazon, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-text">10-character ASIN, or the full Amazon Appstore (Fire OS) URL.</div>
                </div>

                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save native app settings
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; /* /settings-card:native-apps */ ?>

    <!-- ===========================
         EMAIL SERVICE SECTION
         =========================== -->
<?php if (settingsHubShow('email')): /* settings-card:email */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-email">
        <div class="card-header d-flex align-items-center justify-content-between admin-card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-envelope-at me-2"></i>Email service
            </h2>
            <span class="d-flex align-items-center gap-2">
                <?php /* #2004 — "Connect a service" wizard launcher (see the IntAppsAPI
                         card's own rationale comment near the top of this page). */ ?>
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal"
                        data-bs-target="#integrationConnectModal" data-integration="email">
                    <i aria-hidden="true" class="bi bi-magic me-1"></i>Set up with a guide
                </button>
                <span class="badge <?= $currentService === 'none' ? 'bg-secondary' : 'bg-success' ?>">
                    <?= $currentService === 'none' ? 'Not configured' : 'Configured: ' . htmlspecialchars($currentService, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </span>
        </div>
        <div class="card-body">
            <p class="small text-secondary">
                Powers password-reset emails, magic-link / one-time-code sign-in
                (#766), and any future transactional notifications. While set to
                <strong>None</strong>, the Sign In modal hides the email-login
                option and falls back to password-only mode (#766 / PR #767).
            </p>

            <?php /* feature C — preset host/port/secure data for the JS,
                     emitted as a JSON island so the script reads ONE source.
                     json_encode with JSON_HEX_* hardens against an XSS via a
                     future preset label containing < or ". */ ?>
            <script type="application/json" data-smtp-presets>
                <?= json_encode($SMTP_PRESETS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
            </script>

            <form data-unsaved method="post" id="email-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_email">

                <!-- Provider selector -->
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="email_service" class="form-label">Provider</label>
                        <select name="email_service" id="email_service" class="form-select" data-email-provider>
                            <?php foreach ($EMAIL_SERVICE_OPTIONS as $val => $label): ?>
                                <option value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>" <?= $currentService === $val ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Common fields (visible when provider != 'none') -->
                <div class="email-fields" data-provider-show="smtp,office365,gmail,sendgrid,mailgun,ses">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_from_address" class="form-label">From address</label>
                            <input type="email" name="email_from_address" id="email_from_address"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_from_address'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="no-reply@yourdomain.com">
                        </div>
                        <div class="col-md-6">
                            <label for="email_from_name" class="form-label">From name</label>
                            <input type="text" name="email_from_name" id="email_from_name"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_from_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="iHymns">
                        </div>
                    </div>
                </div>

                <!-- #1311 — transport selector for the office365 / gmail providers:
                     SMTP-AUTH (host + app password) vs OAuth2 API (Graph / Gmail API). -->
                <div class="email-fields" data-provider-show="office365,gmail">
                    <hr class="text-secondary">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_auth_method" class="form-label">Authentication method</label>
                            <select name="email_auth_method" id="email_auth_method" class="form-select" data-email-auth-method>
                                <?php
                                    $authMethod = $currentSettings['email_auth_method'] ?? 'smtp';
                                    foreach ($EMAIL_AUTH_METHOD_OPTIONS as $amVal => $amLabel):
                                ?>
                                    <option value="<?= htmlspecialchars($amVal, ENT_QUOTES, 'UTF-8') ?>" <?= $authMethod === $amVal ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($amLabel, ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">
                                <strong>SMTP-AUTH</strong> = host + app password (simplest).
                                <strong>OAuth2 API</strong> = Microsoft Graph (M365) / Gmail API (Google) — recommended where Basic-Auth / SMTP-AUTH is disabled on the tenant.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SMTP-specific: custom SMTP, OR the office365/gmail providers when method=SMTP-AUTH (#1309/#1311) -->
                <div class="email-fields" data-provider-show="smtp,office365,gmail" data-auth-show="smtp">
                    <hr class="text-secondary">
                    <h3 class="h6 mb-3"><i aria-hidden="true" class="bi bi-server me-1"></i>SMTP server</h3>

                    <!-- feature C — provider preset. Pre-fills host / port /
                         encryption client-side from $SMTP_PRESETS (see the
                         data-smtp-presets script JSON below). #1309: shown ONLY
                         for the generic "SMTP (custom server)" choice — for the
                         Microsoft 365 / Google Workspace providers the endpoint
                         is implied and auto-filled by the provider-change JS. -->
                    <div class="email-fields" data-provider-show="smtp">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_smtp_preset" class="form-label">Provider preset</label>
                            <select name="email_smtp_preset" id="email_smtp_preset"
                                    class="form-select" data-smtp-preset>
                                <?php
                                    $smtpPreset = $currentSettings['email_smtp_preset'] ?? 'custom';
                                    foreach ($SMTP_PRESETS as $pVal => $pCfg):
                                ?>
                                    <option value="<?= htmlspecialchars($pVal, ENT_QUOTES, 'UTF-8') ?>" <?= $smtpPreset === $pVal ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($pCfg['label'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">
                                Pre-fills host, port and encryption for common providers.
                                Choose <strong>Custom / manual</strong> to enter them yourself.
                            </div>
                        </div>
                    </div>
                    </div><!-- /preset row (custom-SMTP only, #1309) -->

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_smtp_host" class="form-label">SMTP host</label>
                            <input type="text" name="email_smtp_host" id="email_smtp_host"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_smtp_host'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="smtp.example.com">
                        </div>
                        <div class="col-md-3">
                            <label for="email_smtp_port" class="form-label">Port</label>
                            <input type="number" name="email_smtp_port" id="email_smtp_port"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_smtp_port'] ?? '587', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="587" min="1" max="65535">
                        </div>
                        <div class="col-md-3">
                            <label for="email_smtp_secure" class="form-label">Encryption</label>
                            <select name="email_smtp_secure" id="email_smtp_secure" class="form-select">
                                <?php
                                    $smtpSecure = $currentSettings['email_smtp_secure'] ?? 'tls';
                                    foreach ($SMTP_SECURE_OPTIONS as $val => $label):
                                ?>
                                    <option value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>" <?= $smtpSecure === $val ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_smtp_user" class="form-label">Username</label>
                            <input type="text" name="email_smtp_user" id="email_smtp_user"
                                   class="form-control" autocomplete="username"
                                   value="<?= htmlspecialchars($currentSettings['email_smtp_user'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="email_smtp_pass" class="form-label">
                                Password
                                <?php if (!empty($currentSettings['email_smtp_pass'])): ?>
                                    <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                                <?php endif; ?>
                            </label>
                            <input type="password" name="email_smtp_pass" id="email_smtp_pass"
                                   class="form-control" autocomplete="new-password"
                                   placeholder="<?= !empty($currentSettings['email_smtp_pass']) ? '••••••••' : 'Enter password' ?>">
                        </div>
                    </div>

                    <!-- feature C — delegate / send-as. Optional: when set,
                         mail is sent FROM this mailbox while AUTH stays on the
                         username above. Requires Send-As granted on the
                         delegate mailbox in the provider's admin console. -->
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <div class="form-text mb-1">
                                <i aria-hidden="true" class="bi bi-person-badge me-1"></i><strong>Send on behalf of a different mailbox (optional).</strong>
                                Leave blank to send as the username above. To send as a shared / delegate
                                mailbox, the username must be granted <em>Send As</em> on it in your provider's
                                admin console (see the setup guide below).
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label for="email_smtp_from_address" class="form-label">Send-as / From address</label>
                            <input type="email" name="email_smtp_from_address" id="email_smtp_from_address"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_smtp_from_address'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="noreply@yourdomain.com">
                        </div>
                        <div class="col-md-6">
                            <label for="email_smtp_from_name" class="form-label">Send-as display name</label>
                            <input type="text" name="email_smtp_from_name" id="email_smtp_from_name"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_smtp_from_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="iHymns">
                        </div>
                    </div>
                </div>

                <!-- #1311 — Microsoft Graph (OAuth2 app-only); M365 + method=OAuth2 API -->
                <div class="email-fields" data-provider-show="office365" data-auth-show="oauth2">
                    <hr class="text-secondary">
                    <h3 class="h6 mb-3"><i aria-hidden="true" class="bi bi-microsoft me-1"></i>Microsoft Graph (OAuth2)</h3>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_graph_tenant_id" class="form-label">Azure tenant ID</label>
                            <input type="text" name="email_graph_tenant_id" id="email_graph_tenant_id" class="form-control" autocomplete="off"
                                   value="<?= htmlspecialchars($currentSettings['email_graph_tenant_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="00000000-0000-0000-0000-000000000000">
                        </div>
                        <div class="col-md-6">
                            <label for="email_graph_client_id" class="form-label">App (client) ID</label>
                            <input type="text" name="email_graph_client_id" id="email_graph_client_id" class="form-control" autocomplete="off"
                                   value="<?= htmlspecialchars($currentSettings['email_graph_client_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="00000000-0000-0000-0000-000000000000">
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_graph_client_secret" class="form-label">
                                Client secret
                                <?php if (!empty($currentSettings['email_graph_client_secret'])): ?>
                                    <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                                <?php endif; ?>
                            </label>
                            <input type="password" name="email_graph_client_secret" id="email_graph_client_secret" class="form-control" autocomplete="new-password"
                                   placeholder="<?= !empty($currentSettings['email_graph_client_secret']) ? '••••••••' : 'client secret VALUE (not the secret ID)' ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="email_graph_sender" class="form-label">Sender mailbox (UPN)</label>
                            <input type="email" name="email_graph_sender" id="email_graph_sender" class="form-control" autocomplete="off"
                                   value="<?= htmlspecialchars($currentSettings['email_graph_sender'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="noreply@yourtenant.com">
                        </div>
                    </div>
                    <div class="form-text">Sends via the <strong>Mail.Send</strong> application permission (admin-consented). No SMTP, no app password — survives Basic-Auth deprecation. See the setup guide below.</div>
                </div>

                <!-- #1311 — Gmail API (OAuth2 service-account + domain-wide delegation); Google + method=OAuth2 API -->
                <div class="email-fields" data-provider-show="gmail" data-auth-show="oauth2">
                    <hr class="text-secondary">
                    <h3 class="h6 mb-3"><i aria-hidden="true" class="bi bi-google me-1"></i>Gmail API (OAuth2 service account)</h3>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_gmail_sender" class="form-label">Sender mailbox (impersonated)</label>
                            <input type="email" name="email_gmail_sender" id="email_gmail_sender" class="form-control" autocomplete="off"
                                   value="<?= htmlspecialchars($currentSettings['email_gmail_sender'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="noreply@yourdomain.com">
                            <div class="form-text">The Workspace user the service account impersonates (domain-wide delegation).</div>
                        </div>
                        <div class="col-md-6">
                            <label for="email_gmail_sa_json" class="form-label">
                                Service-account JSON key
                                <?php if (!empty($currentSettings['email_gmail_sa_json'])): ?>
                                    <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                                <?php endif; ?>
                            </label>
                            <textarea name="email_gmail_sa_json" id="email_gmail_sa_json" class="form-control font-monospace" rows="4" autocomplete="off" spellcheck="false"
                                      placeholder="<?= !empty($currentSettings['email_gmail_sa_json']) ? '•••••••• (saved — paste a new key to replace)' : 'Paste the downloaded service-account .json key file' ?>"></textarea>
                            <div class="form-text">The downloaded key file (contains <code>client_email</code> + <code>private_key</code>). Stored in <code>tblAppSettings</code>; never echoed back to this form.</div>
                        </div>
                    </div>
                    <div class="form-text">Requires the Gmail API enabled + domain-wide delegation for the <code>gmail.send</code> scope. See the setup guide below.</div>
                </div>

                <!-- SendGrid -->
                <div class="email-fields" data-provider-show="sendgrid">
                    <hr class="text-secondary">
                    <h3 class="h6 mb-3"><i aria-hidden="true" class="bi bi-cloud me-1"></i>SendGrid</h3>
                    <div class="mb-3">
                        <label for="email_sendgrid_api_key" class="form-label">
                            API key
                            <?php if (!empty($currentSettings['email_sendgrid_api_key'])): ?>
                                <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                            <?php endif; ?>
                        </label>
                        <input type="password" name="email_sendgrid_api_key" id="email_sendgrid_api_key"
                               class="form-control" autocomplete="off"
                               placeholder="<?= !empty($currentSettings['email_sendgrid_api_key']) ? '••••••••' : 'SG.xxxxxxxx' ?>">
                    </div>
                </div>

                <!-- Mailgun -->
                <div class="email-fields" data-provider-show="mailgun">
                    <hr class="text-secondary">
                    <h3 class="h6 mb-3"><i aria-hidden="true" class="bi bi-cloud me-1"></i>Mailgun</h3>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="email_mailgun_domain" class="form-label">Sending domain</label>
                            <input type="text" name="email_mailgun_domain" id="email_mailgun_domain"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_mailgun_domain'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="mg.yourdomain.com">
                        </div>
                        <div class="col-md-6">
                            <label for="email_mailgun_api_key" class="form-label">
                                API key
                                <?php if (!empty($currentSettings['email_mailgun_api_key'])): ?>
                                    <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved — leave blank to keep</span>
                                <?php endif; ?>
                            </label>
                            <input type="password" name="email_mailgun_api_key" id="email_mailgun_api_key"
                                   class="form-control" autocomplete="off"
                                   placeholder="<?= !empty($currentSettings['email_mailgun_api_key']) ? '••••••••' : 'key-xxxxxxxx' ?>">
                        </div>
                    </div>
                </div>

                <!-- AWS SES -->
                <div class="email-fields" data-provider-show="ses">
                    <hr class="text-secondary">
                    <h3 class="h6 mb-3"><i aria-hidden="true" class="bi bi-cloud me-1"></i>AWS SES</h3>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label for="email_ses_region" class="form-label">Region</label>
                            <input type="text" name="email_ses_region" id="email_ses_region"
                                   class="form-control"
                                   value="<?= htmlspecialchars($currentSettings['email_ses_region'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="eu-west-1">
                        </div>
                        <div class="col-md-4">
                            <label for="email_ses_access_key" class="form-label">
                                Access key ID
                                <?php if (!empty($currentSettings['email_ses_access_key'])): ?>
                                    <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved</span>
                                <?php endif; ?>
                            </label>
                            <input type="password" name="email_ses_access_key" id="email_ses_access_key"
                                   class="form-control" autocomplete="off"
                                   placeholder="<?= !empty($currentSettings['email_ses_access_key']) ? '••••••••' : 'AKIA…' ?>">
                        </div>
                        <div class="col-md-4">
                            <label for="email_ses_secret_key" class="form-label">
                                Secret access key
                                <?php if (!empty($currentSettings['email_ses_secret_key'])): ?>
                                    <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">saved</span>
                                <?php endif; ?>
                            </label>
                            <input type="password" name="email_ses_secret_key" id="email_ses_secret_key"
                                   class="form-control" autocomplete="off"
                                   placeholder="<?= !empty($currentSettings['email_ses_secret_key']) ? '••••••••' : 'secret' ?>">
                        </div>
                    </div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i aria-hidden="true" class="bi bi-save me-1"></i>Save email configuration
                    </button>
                    <button type="submit" name="action" value="test_email" class="btn btn-outline-info"
                            <?= $currentService === 'none' ? 'disabled title="Configure a provider first"' : '' ?>>
                        <i aria-hidden="true" class="bi bi-send me-1"></i>Send test email
                    </button>
                </div>
            </form>

            <?php if ($testResult !== null): ?>
                <div class="alert <?= $testResult['ok'] ? 'alert-success' : 'alert-warning' ?> mt-3 mb-0">
                    <i aria-hidden="true" class="bi bi-<?= $testResult['ok'] ? 'check-circle' : 'info-circle' ?> me-1"></i>
                    <?= htmlspecialchars($testResult['message'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; /* /settings-card:email */ ?>

    <!-- ===========================
         STEP-BY-STEP INSTRUCTIONS
         =========================== -->
<?php if (settingsHubShow('email-guides')): /* settings-card:email-guides */ ?>
    <div class="card bg-body-tertiary border-secondary mb-4" id="card-email-guides">
        <div class="card-header">
            <h2 class="h5 mb-0">
                <i aria-hidden="true" class="bi bi-book me-2"></i>Step-by-step provider setup
            </h2>
        </div>
        <div class="card-body">
            <div class="accordion" id="email-instructions">
                <!-- #1311 — Microsoft Graph (OAuth2, recommended for M365) -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-graph">
                            <i aria-hidden="true" class="bi bi-microsoft me-2"></i>OAuth2 — Microsoft 365 via Graph (recommended; no SMTP)
                        </button>
                    </h3>
                    <div id="instr-graph" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <p>Pick provider <strong>Microsoft 365</strong>, then <strong>Authentication method → OAuth2 API</strong>. No SMTP host or app password — works even when SMTP AUTH is disabled on the tenant.</p>
                            <ol class="mb-2">
                                <li><strong>Register an app.</strong> <a href="https://entra.microsoft.com" target="_blank" rel="noopener">Microsoft Entra admin centre</a> → <em>Applications → App registrations → New registration</em>. Copy the <strong>Application (client) ID</strong> and <strong>Directory (tenant) ID</strong> into the fields above.</li>
                                <li><strong>Grant the application permission.</strong> <em>API permissions → Add a permission → Microsoft Graph → Application permissions → Mail.Send</em>, then <strong>Grant admin consent</strong>. (Application — <em>not</em> Delegated.)</li>
                                <li><strong>Create a client secret.</strong> <em>Certificates &amp; secrets → New client secret</em>. Copy the secret <strong>Value</strong> (not the Secret ID) into <strong>Client secret</strong> — it's shown only once.</li>
                                <li><strong>Sender mailbox (UPN)</strong> = the mailbox the app sends as (e.g. <code>noreply@yourtenant.com</code>). App-only Mail.Send can reach any mailbox; restrict it with an <a href="https://learn.microsoft.com/graph/auth-limit-mailbox-access" target="_blank" rel="noopener">application access policy</a> if desired.</li>
                                <li><strong>Save</strong>, then <strong>Send test email</strong>.</li>
                            </ol>
                            <p class="text-secondary mb-0"><strong>If it fails:</strong> <em>token_http_401</em> → wrong tenant / client / secret; <em>http_403</em> → admin consent missing or an access policy blocks the sender; <em>http_400</em> → the From differs from the sender mailbox without Send-As.</p>
                        </div>
                    </div>
                </div>

                <!-- #1311 — Gmail API (OAuth2, recommended for Google Workspace) -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-gmail-api">
                            <i aria-hidden="true" class="bi bi-google me-2"></i>OAuth2 — Google Workspace via Gmail API (recommended; no SMTP)
                        </button>
                    </h3>
                    <div id="instr-gmail-api" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <p>Pick provider <strong>Google Workspace / Gmail</strong>, then <strong>Authentication method → OAuth2 API</strong>. Uses a service account with domain-wide delegation — no app password, no per-user OAuth dance.</p>
                            <ol class="mb-2">
                                <li><strong>Create a service account + JSON key.</strong> <a href="https://console.cloud.google.com" target="_blank" rel="noopener">Google Cloud console</a> → a project → <em>IAM &amp; Admin → Service accounts → Create</em>, then <em>Keys → Add key → JSON</em> and download the key file.</li>
                                <li><strong>Enable the Gmail API</strong> on the project (<em>APIs &amp; Services → Enable APIs → Gmail API</em>).</li>
                                <li><strong>Authorise domain-wide delegation.</strong> Copy the service account's <em>Client ID</em>, then in the <a href="https://admin.google.com" target="_blank" rel="noopener">Workspace Admin console</a> → <em>Security → Access and data control → API controls → Domain-wide delegation → Add new</em>, paste the Client ID and the scope <code>https://www.googleapis.com/auth/gmail.send</code>.</li>
                                <li><strong>Paste the JSON key</strong> into <strong>Service-account JSON key</strong> above, and set <strong>Sender mailbox</strong> to the Workspace user to impersonate.</li>
                                <li><strong>Save</strong>, then <strong>Send test email</strong>.</li>
                            </ol>
                            <p class="text-secondary mb-0"><strong>If it fails:</strong> <em>invalid_service_account_json</em> → the pasted key is malformed; <em>token_http_400 / unauthorized_client</em> → domain-wide delegation not authorised for the scope (or wrong Client ID); <em>http_403</em> → Gmail API not enabled, or the sender isn't a real mailbox.</p>
                        </div>
                    </div>
                </div>

                <!-- Microsoft 365 (priority) -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-m365">
                            <i aria-hidden="true" class="bi bi-microsoft me-2"></i>SMTP — Microsoft 365 (recommended)
                        </button>
                    </h3>
                    <div id="instr-m365" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <p>Pick provider <strong>Microsoft 365 (Exchange Online)</strong> — that fills
                               host <code>smtp.office365.com</code>, port <code>587</code>, encryption <code>STARTTLS</code>.</p>
                            <ol class="mb-2">
                                <li><strong>Enable SMTP AUTH on the sending mailbox.</strong> In the
                                    <a href="https://admin.microsoft.com" target="_blank" rel="noopener">Microsoft 365 admin centre</a> →
                                    <em>Users → Active users → (the mailbox) → Mail → Manage email apps</em>, tick
                                    <em>Authenticated SMTP</em>. SMTP AUTH is off by default on most tenants.</li>
                                <li><strong>Create an app password.</strong> M365 requires MFA, and basic SMTP can't do an
                                    interactive MFA prompt, so generate an app password for the mailbox at
                                    <a href="https://mysignins.microsoft.com/security-info" target="_blank" rel="noopener">My Sign-Ins → Security info → Add → App password</a>.
                                    Use that as the SMTP <strong>password</strong> here (your normal password will be rejected).</li>
                                <li><strong>Username</strong> = the mailbox you authenticate as (e.g. <code>automation@yourtenant.com</code>).</li>
                                <li><strong>Send-as a different mailbox (optional).</strong> To send from, say,
                                    <code>noreply@yourtenant.com</code> while authenticating as <code>automation@…</code>,
                                    grant the automation account <em>Send As</em> on the target in the
                                    <a href="https://admin.exchange.microsoft.com" target="_blank" rel="noopener">Exchange admin centre</a> →
                                    <em>Recipients → Mailboxes → (target) → Delegation → Send as</em>, then put the target
                                    address in <strong>Send-as / From address</strong> above.</li>
                                <li><strong>Save</strong>, then <strong>Send test email</strong> to confirm.</li>
                            </ol>
                            <p class="text-secondary mb-0"><strong>If Send test fails:</strong>
                               <em>auth_failed</em> → SMTP AUTH not enabled, or you used the account password instead of an app password.
                               <em>mail_from_rejected</em> / <em>rcpt</em> with a 550 → the Send-as address isn't authorised for the login mailbox.</p>
                        </div>
                    </div>
                </div>

                <!-- Google Workspace -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-gws">
                            <i aria-hidden="true" class="bi bi-google me-2"></i>SMTP — Google Workspace / Gmail
                        </button>
                    </h3>
                    <div id="instr-gws" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <p>Pick provider <strong>Google Workspace / Gmail</strong> — that fills
                               host <code>smtp.gmail.com</code>, port <code>587</code>, encryption <code>STARTTLS</code>.</p>
                            <ol class="mb-2">
                                <li><strong>Turn on 2-Step Verification</strong> on the sending account (required before
                                    you can create an app password).</li>
                                <li><strong>Create an app password</strong> at
                                    <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a>
                                    and use it as the SMTP <strong>password</strong> here. A normal account password is rejected
                                    over SMTP.</li>
                                <li><strong>Username</strong> = the full Google Workspace address (e.g. <code>automation@yourdomain.com</code>).</li>
                                <li><strong>Allow SMTP for the org (if needed).</strong> A Workspace admin can confirm SMTP
                                    sending is permitted in the
                                    <a href="https://admin.google.com" target="_blank" rel="noopener">Google Admin console</a>
                                    (<em>Apps → Google Workspace → Gmail → End User Access</em>); some tenants block app passwords entirely.</li>
                                <li><strong>Send-as a different address (optional).</strong> Gmail can send as an alias or a
                                    delegated address only if it's been added under
                                    <a href="https://mail.google.com/mail/u/0/#settings/accounts" target="_blank" rel="noopener">Gmail Settings → Accounts → Send mail as</a>
                                    (verified), or granted to the account in the Admin console. Put that address in
                                    <strong>Send-as / From address</strong> above; unverified send-as addresses are silently
                                    rewritten by Gmail to the login address.</li>
                                <li><strong>Save</strong>, then <strong>Send test email</strong>.</li>
                            </ol>
                            <p class="text-secondary mb-0"><strong>If Send test fails with</strong> <em>auth_failed</em>:
                               2-Step Verification / app password isn't set up, or the org blocks app passwords.</p>
                        </div>
                    </div>
                </div>

                <!-- Custom SMTP + future-direction note -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-smtp">
                            <i aria-hidden="true" class="bi bi-server me-2"></i>SMTP — any other provider (custom)
                        </button>
                    </h3>
                    <div id="instr-smtp" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <p>SMTP works with any provider that exposes an authenticated relay endpoint. Choose the
                               <strong>Custom / manual</strong> preset and enter the details by hand:</p>
                            <ul class="mb-2">
                                <li><strong>Zoho Mail</strong> — host <code>smtp.zoho.com</code>, port <code>587</code> (STARTTLS) or <code>465</code> (SSL).</li>
                                <li><strong>Fastmail</strong> — host <code>smtp.fastmail.com</code>, port <code>465</code>, <code>SSL/TLS</code>. Use an app-specific password.</li>
                                <li><strong>Mailgun SMTP relay</strong> — host <code>smtp.mailgun.org</code>, port <code>587</code>. Credentials are under <em>Sending → Domain settings → SMTP credentials</em>.</li>
                            </ul>
                            <p class="mb-2">Set the <strong>From address</strong> to a mailbox the provider lets you send from.
                               Use the optional <strong>Send-as / From address</strong> when the message should appear from a
                               delegate mailbox the login account is authorised to send as.</p>
                            <p class="text-secondary mb-2"><strong>Tip:</strong> if Send test fails with <em>auth_failed</em>,
                               the username / password is wrong or the provider hasn't enabled SMTP AUTH. <em>mail_from_rejected</em>
                               / <em>relay denied</em> means the From / Send-as address isn't authorised for that login.</p>
                            <p class="text-info mb-0"><i aria-hidden="true" class="bi bi-info-circle me-1"></i><strong>Future direction:</strong>
                               this uses SMTP AUTH with an app password + delegate today. OAuth2 sign-in (and the planned
                               <em>MailerMatt</em> delivery service) is the eventual path — not built yet; SMTP AUTH is the
                               supported mechanism for now.</p>
                        </div>
                    </div>
                </div>

                <!-- SendGrid -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-sendgrid">
                            <i aria-hidden="true" class="bi bi-cloud me-2"></i>SendGrid — API key
                        </button>
                    </h3>
                    <div id="instr-sendgrid" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <ol class="mb-2">
                                <li>Sign in to <a href="https://app.sendgrid.com" target="_blank" rel="noopener">app.sendgrid.com</a>.</li>
                                <li>Open <strong>Settings → API Keys → Create API Key</strong>.</li>
                                <li>Name it <code>iHymns transactional</code> and grant the <strong>Mail Send</strong> permission only (least privilege).</li>
                                <li>Copy the key (it's shown once). Paste it into <strong>API key</strong> here.</li>
                                <li>Verify your sender domain under <strong>Settings → Sender Authentication</strong> — needed for the From address to pass DMARC.</li>
                                <li>Save configuration; <strong>Send test email</strong>.</li>
                            </ol>
                        </div>
                    </div>
                </div>

                <!-- Mailgun -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-mailgun">
                            <i aria-hidden="true" class="bi bi-cloud me-2"></i>Mailgun — API key + verified domain
                        </button>
                    </h3>
                    <div id="instr-mailgun" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <ol class="mb-2">
                                <li>Sign in to <a href="https://app.mailgun.com" target="_blank" rel="noopener">app.mailgun.com</a> and open <strong>Sending → Domains</strong>.</li>
                                <li>Add and verify a domain (typically a subdomain like <code>mg.yourdomain.com</code>) — set the SPF, DKIM, and MX records Mailgun lists; the verification step polls DNS until it sees them.</li>
                                <li>From <strong>Sending → API Keys</strong>, copy your private API key.</li>
                                <li>Paste the API key + the verified domain into the form here.</li>
                                <li>Save; Send test.</li>
                            </ol>
                            <p class="text-secondary mb-0"><strong>EU vs US region:</strong> Mailgun has separate API endpoints for EU (<code>api.eu.mailgun.net</code>) and US (<code>api.mailgun.net</code>). The sender will infer the right one from your domain's region — no extra field here.</p>
                        </div>
                    </div>
                </div>

                <!-- SES -->
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button class="accordion-button collapsed" type="button"
                                data-bs-toggle="collapse" data-bs-target="#instr-ses">
                            <i aria-hidden="true" class="bi bi-cloud me-2"></i>AWS SES — IAM user + verified identity
                        </button>
                    </h3>
                    <div id="instr-ses" class="accordion-collapse collapse" data-bs-parent="#email-instructions">
                        <div class="accordion-body small">
                            <ol class="mb-2">
                                <li>Sign in to the <a href="https://console.aws.amazon.com/ses/" target="_blank" rel="noopener">SES console</a>.</li>
                                <li>Verify the From address or its domain under <strong>Verified identities</strong>. SES starts in sandbox mode (you can only send to verified addresses); request production access via <strong>Account dashboard → Request production access</strong> when you're ready.</li>
                                <li>In <strong>IAM</strong>, create a new user with programmatic access. Attach a custom policy:
                                    <pre class="mb-0 mt-2"><code>{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Action": [ "ses:SendEmail", "ses:SendRawEmail" ],
    "Resource": "*"
  }]
}</code></pre>
                                </li>
                                <li>Copy the access key ID + secret access key shown at user-creation time (the secret is shown once).</li>
                                <li>Paste them here along with the SES region (e.g. <code>eu-west-1</code>, <code>us-east-1</code>).</li>
                                <li>Save; Send test.</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php endif; /* /settings-card:email-guides */ ?>
</div>

<?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>

<?php
/* #2003 — "Connect a service" guided wizard: the ONE shared modal shell +
   its secret-free JSON projection + the bootstrap that wires it to every
   "Set up with a guide" launcher button rendered on the three cards above.
   integration_registry.php was already require_once'd earlier on this page
   (the $captchaFormMeta extract, and possibly the integration_test POST
   branch) — require_once here is a no-op in that case and the ONLY load on
   a plain GET request. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'integration_registry.php';
$integrationProjection = integrationClientProjection(
    static fn(string $k, ?string $d = null): ?string => getAppSetting($k, $d)
);
$_icwPath = dirname(__DIR__) . '/js/modules/integration-connect-wizard.js';
$icwVer   = is_file($_icwPath) ? (string)filemtime($_icwPath) : '1';
?>
<script type="application/json" data-integration-registry><?= json_encode(
    $integrationProjection,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?></script>

<div class="modal fade" id="integrationConnectModal" tabindex="-1" aria-hidden="true"
     aria-labelledby="integrationConnectModalLabel" data-bs-backdrop="static">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title h5 mb-0" id="integrationConnectModalLabel">Connect a service</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <!-- data-icw-steps wraps the progress trail + the driver-built
             [data-wiz-step] panes as ONE unit, so showDonePane() (in
             integration-connect-wizard.js) can hide both together — the
             manage/venues.php svcwiz-steps-wrap shape. -->
        <div data-icw-steps>
          <div data-wiz-progress class="mb-3"></div>
          <div data-icw-panes></div>
        </div>
        <div data-icw-done hidden>
          <h3 tabindex="-1" data-icw-done-heading class="h6 mb-3">Connected</h3>
          <div data-icw-done-body class="small"></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-wiz-back hidden>Back</button>
        <button type="button" class="btn btn-primary" data-wiz-next>Next</button>
        <button type="button" class="btn btn-primary" data-icw-done-close data-bs-dismiss="modal" hidden>Close</button>
      </div>
    </div>
  </div>
</div>
<script type="module">
/* #2003 — inline module bootstrap on /manage/* (the established, CSP-safe
   house pattern — manage/external-link-types.php's own comment on this
   exact point: this page sends no script-src, so there is no CSP obstacle
   to a plain inline module here). The bulky logic lives in the shared
   js/modules/integration-connect-wizard.js file, keeping this bootstrap a
   few lines so a future hub page (plan §D1 option B, not built in Phase 1)
   could reuse the same module without touching this page. */
import { initIntegrationConnectWizard } from '/js/modules/integration-connect-wizard.js?v=<?= htmlspecialchars($icwVer, ENT_QUOTES) ?>';
initIntegrationConnectWizard({
    modalEl:   document.getElementById('integrationConnectModal'),
    registry:  JSON.parse(document.querySelector('[data-integration-registry]').textContent),
    csrfToken: <?= json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
});
</script>

<script>
(function () {
    'use strict';
    /* Show / hide the per-provider field groups based on the current
       Provider dropdown value. The `data-provider-show` attribute
       carries a comma-separated list of provider keys that the group
       should be visible for; if it includes the current value the
       group renders, otherwise it's hidden. (#768) */
    const providerSel = document.querySelector('[data-email-provider]');
    const groups = document.querySelectorAll('[data-provider-show]');
    if (!providerSel || groups.length === 0) return;
    /* #1311 — second visibility axis: the auth-method selector (SMTP-AUTH vs
       OAuth2 API), which only exists for the office365/gmail providers. A group
       tagged data-auth-show is shown only when its method matches; groups with
       no data-auth-show ignore the axis. For any provider WITHOUT an auth-method
       selector (smtp/sendgrid/…), the method is implicitly 'smtp'. */
    const authSel = document.querySelector('[data-email-auth-method]');

    const apply = () => {
        const current = providerSel.value;
        const hasAuthAxis = (current === 'office365' || current === 'gmail');
        const method = (hasAuthAxis && authSel) ? authSel.value : 'smtp';
        groups.forEach((g) => {
            const allowed = (g.dataset.providerShow || '').split(',').map(s => s.trim());
            let visible = allowed.includes(current);
            if (visible && g.dataset.authShow !== undefined) {
                const authAllowed = (g.dataset.authShow || '').split(',').map(s => s.trim());
                visible = authAllowed.includes(method);
            }
            g.style.display = visible ? '' : 'none';
            /* Disable inputs in hidden groups so the form doesn't
               submit stale values when the admin switches provider /
               method and saves. */
            g.querySelectorAll('input, select, textarea').forEach((inp) => {
                if (visible) {
                    inp.removeAttribute('disabled');
                } else {
                    inp.setAttribute('disabled', 'disabled');
                }
            });
        });
    };
    providerSel.addEventListener('change', apply);
    if (authSel) { authSel.addEventListener('change', apply); }
    apply();
})();

(function () {
    'use strict';
    /* feature C — SMTP provider preset. Selecting Microsoft 365 or Google
       Workspace fills the host / port / encryption fields from the JSON
       island so admins don't memorise endpoints. 'Custom / manual' leaves
       the fields untouched. The fields stay editable after pre-fill — the
       preset is a convenience, not a lock. */
    const presetSel = document.querySelector('[data-smtp-preset]');
    const dataEl    = document.querySelector('[data-smtp-presets]');
    if (!presetSel || !dataEl) return;

    let presets = {};
    try {
        presets = JSON.parse(dataEl.textContent || '{}');
    } catch (e) {
        return; /* malformed JSON — leave manual entry working */
    }

    const hostEl   = document.getElementById('email_smtp_host');
    const portEl   = document.getElementById('email_smtp_port');
    const secureEl = document.getElementById('email_smtp_secure');

    const fill = (cfg) => {
        /* 'custom' (and any unknown key) has empty host/port/secure — skip
           so we never wipe what the admin already typed. */
        if (!cfg || !cfg.host) return;
        if (hostEl)   hostEl.value = cfg.host;
        if (portEl)   portEl.value = cfg.port;
        if (secureEl && cfg.secure) secureEl.value = cfg.secure;
    };
    presetSel.addEventListener('change', () => fill(presets[presetSel.value]));

    /* #1309 — Microsoft 365 / Google Workspace are now first-class PROVIDERS.
       Their email_service value matches a preset key, so when the admin picks
       one we apply the same host/port/encryption pre-fill. Only on an explicit
       change (never on initial load) so a previously-saved host isn't clobbered
       when the page renders with the provider already selected. */
    const providerSel = document.querySelector('[data-email-provider]');
    if (providerSel) {
        providerSel.addEventListener('change', () => fill(presets[providerSel.value]));
    }
})();
</script>
</body>
</html>
