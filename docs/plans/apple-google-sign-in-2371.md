# Plan: Sign in with Apple and Sign in with Google (#2371)
Written 2026-12-27 by an Opus planning agent from the real code, the live public status pages and the providers' own documentation. Status: **design, not built.**
Decisions followed: D-069 (Apple can confirm a known address), D-066, D-067, D-068, D-076. Rules #22, #35, #48, #54, #55 and #56 apply.
Tiers: Sonnet, medium effort, builds. Haiku, medium effort, does documents. Opus, high effort, reviews. Codex reviews once, at the end of the queue (D-100).

**Words used.** *Provider*: Apple or Google. *Identity token*: a signed note from the provider saying who somebody is. *Subject*: the provider's permanent number for a person; the only thing we match on after the first time. *Relay address*: the made-up address Apple gives when somebody picks "Hide My Email". *Confirmed*: `EmailVerified = 1`. *Link*: join a provider to an iHymns account. *Nonce*: a random one-use value that stops an old token being used again. *Audience*: which app or site a token was made for. *Proof*: showing again that it is you.
## 1. What exists today
| Part | State | Where |
|---|---|---|
| Apple on the server | Built: signature, issuer, audience, expiry and nonce checks; one-use nonces; links, creates, signs in through `apiTokenMint()` | `api.php` (`auth_apple`, `_authAppleMapAccount*`), `includes/apple_siwa.php` |
| Apple on the website | **Built** (the issue did not know this): sign-in button, "Connected accounts" card, link, unlink | `js/modules/apple-signin.js`, `auth-window.js`, `user-auth.js`, `settings.js`, `includes/pages/settings.php` |
| Is it on? | `dev.ihymns.app`: yes, Services ID `app.ihymns.web`. `beta` and `ihymns.app`: off. An empty test request to dev was answered 400, not 503, so the table exists in the shared database | live `app_status`, 2026-12-27 |
| Apple in the Apple apps | None: no button, no entitlement. Sending an Apple token as proof for deletion is modelled but never used | `AccountEndpoints.swift`; `Apps/iHymns/Generated/*.entitlements` |
| Google | None anywhere. The tables already allow it | `tblUserAuthProviders`, `tblAuthNonces` in `schema.sql` |
| Unlink | Refuses to remove the last way in; asks Apple to withdraw permission | `auth_provider_unlink`, `_authProviderUnlinkSurvives()` |
| Email service | **Off on all three live sites** (`emailLoginEnabled: false`), so no one can confirm an address, get a reset link or sign in by emailed code today | live `app_status` |

**Faults found in what is built. Step 1 fixes them.**
1. **The website's Apple window may never answer.** Every page sends `Cross-Origin-Opener-Policy: same-origin`, which cuts a pop-up off from the page that opened it. Google documents this for its own pop-up; developers report the same for Apple. NOT VERIFIED in a browser.
2. **Deleting an account made on the website does not withdraw Apple's permission.** `apple_revoke.php` and `account_reauth.php` only know the app's identifier, not the website's. An Apple-only person also cannot delete on the website at all.
3. **"Link Apple" can switch accounts.** If that Apple Account already belongs to another iHymns account, the person is signed in to that other one instead of being told.
4. **Somebody with no password cannot set one** in Settings: `auth_change_password` always wants the old one. D-069 removes passwords, and reset emails are off, so this must exist first.
5. D-069 is not built: an unconfirmed match gets a second account.
6. The web button uses an icon-font apple. Apple's rules allow only its own logo file, and black must not sit on a dark background.
## 2. What each provider gives
| | Apple | Google |
|---|---|---|
| Subject | Same for the app and website, within one Apple team | Same everywhere. Up to 255 characters; our column holds 128. Real ones are about 21 digits. **Refuse longer, never cut** |
| Email | In every token, if shared. May be a relay address, or missing for some work and school accounts | Always, with our request |
| "Confirmed" mark | `email_verified`, true or the text "true" | `email_verified`, but Google says it only truly vouches for `@gmail.com` addresses and for organisations it hosts (marked `hd`) |
| Name | **First time only**, beside the token, not signed. Save it at once | In every token. We ignore the photo |
| Key we must hold | A `.p8` key, only to withdraw permission. Sign-in needs none | A client secret for the website. None for the app |

**Apple's rules, read on 2026-12-27.** Guideline 4.8: an app offering Google must also offer a login that limits data to name and email, lets people hide their email, and does not track for adverts without consent. Sign in with Apple meets that. 5.1.1(v): deletion inside the app, a way to disconnect a social login inside the app, and no social login tokens kept off the device. Apple's account-deletion page: apps with Sign in with Apple should withdraw its tokens on deletion.
## 3. Design
- **3.1 One shared core.** Move the matching code out of `api.php` into `includes/provider_sign_in.php`, for both providers. Move the token check into `includes/oidc_id_token.php`; `apple_siwa.php` keeps its function names as thin wrappers, so its tests still pass. New `includes/google_signin.php` holds Google's addresses, audiences and key cache. Checks for both: RS256 only, signature against the provider's published keys (kept 24 hours, fetched again for an unknown key), exact issuer, **exactly one** audience chosen from `platform`, expiry with 60 seconds' slack, nonce matched and used once. Compare the subject byte for byte after the lookup, because the column ignores capitals.
- **3.2 Who gets which account.** In this order, in one transaction:

| Situation | What happens |
|---|---|
| Subject already linked | Sign in. Email is not looked at. A switched-off account is refused |
| Signed in and pressed "Link" | Ask for proof first, as changing your email does. Then link only: nothing else about the account changes. If the subject belongs to another account: 409, stay where you are |
| Provider vouches for the address; exactly one account has it, confirmed | Link and sign in. Password kept. Say so on screen |
| Same, but that account is **unconfirmed** | **D-069**, section 3.3. Google: question 1. Whether to ask first: question 2 |
| Address shared, or that account is switched off or already has a different Apple or Google identity | Link nothing, create nothing: 409 `email_in_use` (the word #2370 uses), "Sign in to your account first, then link it in Settings" |
| Address in use, but the provider does not vouch for it | The same 409 |
| No match, relay address, or no address | New account (question 3). Name from the provider. Confirmed only if vouched for |

- **3.3 Taking over an unconfirmed account (D-069).** All in one transaction, with the account row locked and checked again: mark confirmed; blank the password; end every sign-in; delete any *other* provider link and every waiting reset, confirm and code link (`accountProfileCancelWaitingLinks()`), since whoever made the account could hold those too; write the 7-day marker a password reset writes (D-049); add the link. Only then make the new sign-in.
  **Trap:** `apiTokenRevokeAllForUser()` opens its own transaction, which would silently save ours half done. Split it in the same file into an inner part that uses the caller's transaction and today's wrapper, so there is still one place that ends sign-ins (rule #55).
- **3.4 Asking first.** Where questions 2 and 3 say ask, the server changes nothing and answers 409 `choice_take_over` or `choice_create`. The app shows a page, then sends the same token again with `decision`. The nonce is used up only when something is done. If Apple's 5-minute code has run out by then, sign-in still works and only the withdrawal token is missing; the next Apple sign-in collects it. The age check in #2361 belongs on the create page when it is built.
- **3.5 Unlinking.** Keep today's refusal to remove the last way in, and count another provider only if it is **switched on here**. The answer gains `last_sign_in_method`, and the screen offers "Set a password". Apple: withdraw permission. Google: we keep no Google token, so there is nothing to withdraw; show where to remove iHymns in the person's Google Account.
- **3.6 Proof, passwords and deletion.** `account_reauth.php` accepts an Apple or Google token from the app or the website. That one change lets provider-only people delete, change their email and set a first password on both. `auth_change_password` accepts proof instead of the old password only when there is no password. Never *require* a password of an Apple user (Apple's design guidance). Its "type DELETE" shortcut for accounts with nothing to prove must check for any provider, not only Apple.
  **Withdrawing Apple's permission:** merge the two copies into `apple_revoke.php` and save which identifier (app or website) each token was made for, in `IdentityJson`. Trying one after the other is not safe: Apple also answers "success" for a token it does not consider valid. Encrypt the stored Apple token with `secretEncrypt()` when the site's encryption key is set up.
- **3.7 Google on the website: no Google script.** Our own button sends the person to Google and back to `/login/google`. The page checks `state`, removes the code from the address bar before anything else runs, and calls a new action `auth_google_exchange`. The server swaps the code using the secret and hands back only the identity token; from there the website behaves exactly like the app. One-use values wait in `sessionStorage`. Rejected: Google's ready-made button. It loads Google's code and frames for everyone who opens the sign-in window, and needs four new security-policy exceptions.
- **3.8 Google in the Apple apps: Apple's own web sign-in sheet, not Google's kit.** `ASWebAuthenticationSession` opens Google's page; the app swaps the code itself with PKCE (a one-time proof that the same app started the request), so no secret is needed. No third-party code, no licence to track. Google's kit is Apache-2.0, which is allowed, but brings four further packages for one button. Android: decide then.
- **3.9 Per-device sign-in.** Both routes send the usual device details and end in `apiTokenMint()`, with `google` added to `API_TOKEN_ISSUED_VIA` (the column is free text; no migration). In the app they go through `SessionController`'s existing sign-in path, so the offer to move device favourites into the account (D-076) and unsent-change handling (D-061) work unchanged.
- **3.10 Switches.** Through `channel_switch.php`, off by default and off on any error: `google_signin_channels`, and new `apple_app_login_channels` for the apps (`apple_web_login_enabled` stays for the website). `app_status` gains `appleAppSignin`, `googleSignin`, `googleWebClientId` and `googleIosClientId`. A button shows only when its switch is on. Unlink always works.
- **3.11 Answers (rule #35).** 400 `invalid_request`; 401 `invalid_identity_token`, `reauth_failed`; 403 `account_disabled`; 409 `email_in_use`, `identity_linked_elsewhere`, `account_has_other_identity`, `choice_take_over`, `choice_create`, `last_sign_in_method`; 429 `rate_limited`; 503 `not_available_here`, `provider_unavailable`. Limits: 10 failures in 15 minutes per internet address, counted separately for Google; choices are not failures. `auth_google_exchange`: 30 tries. The log holds a reason word only, never a token, subject or address.
- **3.12 Screens.** Website: both buttons at the top of Sign in and Create account, same size, Apple first; white in dark mode; the logo files each provider supplies. Allowed words: "Sign in with…" or "Continue with…"; use "Continue with…" for linking too. Settings: "Ways to sign in" lists password, Apple and Google. Apps (iPhone, iPad, Mac, Vision): Apple's own `SignInWithAppleButton`, visible without scrolling; the same list in Account; provider proof on the delete screen. Closing the sheet shows no error. TV and Watch keep the code from a phone.
  **Mac downloaded from our site:** Apple's capability table does not tick Sign in with Apple for Developer ID apps (those given out outside the App Store). That build needs an entitlements file without it, and hides the button with "Use your password". File an issue.
- **3.13 How it fits the other plans.** #2367 first, then #2370, then this: all three edit the same functions. This plan does not touch password sign-in. It replaces #2370's "refuse" for the one case D-069 now allows (that plan's section 10 question is answered by D-069) and keeps its refusal for the rest. Password filling from saved website passwords (`webcredentials`) stays in #2367, which edits the same entitlements files. SIGNula.id (#309) can still be added later as another provider.
- **3.14 Privacy.** Privacy page: what Google gives (identifier, email, name), that we keep no Google token and load no Google sign-in script, and the corrected Apple deletion wording. Store answers and the app's `PrivacyInfo.xcprivacy`: add **Name** and **User ID** (linked to the person, not tracking, app functionality). Update the 4.8 row in `compliance-checklist.md`, `review-notes.md` and the runbook, which say no outside login exists. The reviewer keeps an ordinary test account.
## 4. Build steps
| Step | Work | Tier |
|---|---|---|
| 1 | Faults 1 to 4 and 6. Opener policy becomes `same-origin-allow-popups` on public pages, `/manage` unchanged | Sonnet |
| 2 | Shared core, D-069, choices, reason words, `api-docs.yaml` | Sonnet |
| 3 | Website screens for step 2 | Sonnet |
| 4 | Apple apps: `IHAPI` calls, `SessionController+Provider.swift`, button, account list, delete proof, entitlement in both files, separate file for the downloaded Mac app | Sonnet |
| 5 | Google on the server and website, admin card (secret added to `secretSettingKeys()`) | Sonnet |
| 6 | Google in the Apple apps (when: question 4) | Sonnet |
| 7 | Privacy, help, wiki, store answers, runbook, `CHANGELOG`, `WHATS-NEW` | Haiku |
| 8 | Full test runs, Opus review; Codex at the end of the queue | Opus |

Write the failing test first. Commit and push after each step, marked "not yet reviewed". Two tries at a failing step, then stop and report. Before steps 4 and 6 check that nobody else has uncommitted Apple work; the project file has some now. File an issue for Apple's "this person deleted their Apple Account" notices to our server: Apple recommends them, and requires them only of developers based in South Korea.

**Tests.** Each must be seen to fail with the change shown, then be put back. Database tests: `docker start ihymns-test-mariadb`, then `IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass="`, own scratch database, loud SKIP.

| Test | Proves | Change that must turn it red |
|---|---|---|
| **New** `test-provider-sign-in-core.php` (real database) | Every row of 3.2, for both providers; takeover ends all sign-ins and keys, blanks the password, removes other links; a failure part-way leaves everything as it was; linking an identity used elsewhere never signs in or moves it; a choice answer writes nothing | Drop the vouched-for check; allow two matches; call the self-committing version; restore today's link order; use the nonce early |
| **New** `test-google-id-token.php` (keys made in the test) | Wrong issuer, audience, nonce, algorithm or expiry, and an over-long subject, are refused; app and website tokens are not swappable | Remove each check in turn |
| **New** `test-provider-proof.php`, `test-provider-revoke.php` (real database) | App and website tokens prove identity for delete and first password; another person's token does not; a password holder cannot skip the old one; each Apple token is withdrawn with the identifier it was made for | Fix the audience to the app's; skip the subject match |
| **New** `tests/test-provider-buttons.js` (reads the tree) | Words, order, own logo files, no Google script, code removed from the address bar, opener policy | Put `same-origin` back |
| **New** `tests/test-apple-provider-signin.js` (reads the tree) | Entitlement in the store files and not the download file; wherever Google is offered Apple is too; reason words match PHP | Delete the entitlement |
| Swift, `swift-test-isolated.sh --filter ProviderSignIn` | Nonce hashing, Google address and PKCE, each reason to its message, cancel is silent | Send the raw nonce |
| Update | `test-apple-siwa-*`, `test-auth-provider-unlink`, `test-token-revoke-one-door`, `test-single-token-mint`, `test-web-signin-platform.js`, `test-privacy-page-promises`, `test-account-export-core`, `test-openapi-actions-exist` | |

**On real devices (NOT RUN; needs a signed build and the owner's setup).** iPhone and Mac: first sign-in with the real address, and with Hide My Email; sign in again; cancel; link; unlink; delete, then check iHymns has gone from Settings > your name > Sign in with Apple. Same person on phone and website gets one account. Website in Safari, Chrome, and added to an iPhone Home Screen (leaving for Google and coming back is the risk). VoiceOver on both buttons.
## 5. Set-up only you can do
**Never send a key or secret in chat, an issue or the code.** They go only in `/manage/configuration` on the website. **Apple** (developer.apple.com/account > Certificates, Identifiers & Profiles). Some of this looks done already; check it.
1. **Identifiers** > `app.ihymns` > tick **Sign in with Apple** > Edit > "Enable as a primary App ID" > Save.
2. **Identifiers** > switch the list to **Services IDs** > `app.ihymns.web` > Sign in with Apple > **Configure**. Primary App ID `app.ihymns`. Domains: `ihymns.app`, `www.ihymns.app`, `beta.ihymns.app`, `dev.ihymns.app`. Return URLs: the same four, each written like `https://ihymns.app/` **with the last slash**. Save.
3. **Keys** > **+** > name it, tick **Sign in with Apple** > Configure > `app.ihymns` > Register > **Download**. It downloads once; keep it in your password manager. Note the 10-character Key ID.
4. `/manage/configuration` > the Apple card: paste the Team ID, Key ID, the whole key file and the Services ID.
5. **Services** > **Sign in with Apple for Email Communication** > Configure: add `ihymns.app` and the address we send from. Without this, mail to Hide My Email addresses is lost. Needed once the email service is on.
6. Let Xcode renew the signing profiles after step 4 of the build.

**Google** (console.cloud.google.com; menu names may differ slightly). Before build step 5:
1. Project picker > **New project** > "iHymns". Then **Google Auth Platform** > **Get started**: app name iHymns, your support email, audience **External**.
2. **Branding**: home page `https://ihymns.app`, privacy page `https://ihymns.app/privacy`, authorised domain `ihymns.app`, logo.
3. **Clients** > **Create client** > **Web application**. Authorised redirect URIs: `https://ihymns.app/login/google`, and the same for `www`, `beta` and `dev`. Copy the client ID and secret.
4. **Create client** > **iOS** > bundle ID `app.ihymns`, Team ID as above. Copy the client ID (it has no secret).
5. **Audience** > **Publish app**, or only listed testers can sign in. We ask only for name and email.
6. `/manage/configuration` > the Google card (built in step 5): paste both IDs and the secret, tick `alpha` first.
## 6. Questions for the owner
Step 1 can start without answers. Questions 1 to 3 are needed before step 2 is finished; question 4 before step 6.

**Q1. Should Google also be trusted to confirm an address we hold but never confirmed?** Your decision D-069 covers Apple only. Google itself says it can only vouch for Gmail addresses and for organisations that use Google for their email; for other addresses the owner may have changed since.
- **A. Yes, for those two kinds only (recommended).** They get the same treatment as Apple. Someone with, say, an Outlook address is asked to sign in to their account first and then link Google. This follows Google's own advice and closes the risk of reaching a stranger's account.
- **B. Yes, for every address Google marks confirmed.** Fewer people take the extra step, but a former owner of an address could get into the present owner's account.
- **C. No, never.** Safest and simplest, but Gmail users who never confirmed must sign in with their password first.

**Q2. Should we warn people before D-069 removes their old password?** Email is switched off on the live sites, so nobody can confirm an address at present. Many existing people with an email address may therefore meet this the first time they press the Apple button. (How many was not counted.)
- **A. Yes, ask once (recommended).** "You already have an iHymns account with this address. Continue, and we will sign out its other devices and remove its old password. Or sign in with your password and link Apple in Settings, which changes neither." One extra tap, no nasty surprise, and the protection you chose stays.
- **B. No, do it and tell them afterwards.** One tap faster, but some will find their password gone and their tablet signed out just before a service.

**Q3. When no account matches, should we ask before making a new one?** Someone who picks Hide My Email can never be matched by address, so they would get an empty second account and think their set lists were lost.
- **A. Yes, ask (recommended).** "Create a new account" or "I already have one: sign in and link it". Apple advises asking this. One extra tap, once only.
- **B. No, create it straight away, as the website does now.** Fastest for new people, but some will end up with two accounts and their songs in the wrong one.

**Q4. When should the Google button reach the Apple apps?** (Either answer also agrees to use Google's logo file under Google's own branding rules, which are not one of your pre-approved licences.)
- **A. Apple button first, everywhere. Google on the website next, and in the Apple apps in an update after the first App Store approval (recommended).** The first review has less to go wrong, and most people with an iPhone can use Apple. Until then, someone who only uses Google needs a password in the app.
- **B. Both from the first App Store version.** Nobody is left out, but it adds build work and one more thing for Apple to check before anything is released.
## 7. Settled from your principles, not asked
Linking needs proof first, because it adds a lasting way in (same as changing your email). No Google script on our pages and no Google kit in the app. No Google photo. Provider tokens are never logged. Linking from Settings changes no password, sign-in or address status. Everything starts switched off, `dev` first.

**NOT VERIFIED:** the Apple window in a real browser; what is set up in Apple's site; Apple's rules through Xcode's documentation tool (it needed approval, so the public web pages were read instead); how Google's console looks today; whether Google asks for a branding check; how many accounts are unconfirmed.
