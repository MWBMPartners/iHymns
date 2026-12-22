# Apple credentials: what is set up, and how to finish it (checked 2026-12-21)

Two ways to ship the Apple app. **Way A (the main one, D-013): from your Mac.** Way B is a backup on GitHub, off by default.

## What was found on 2026-12-21 (names only; no secret was read)

| Item | Mac | GitHub |
|---|---|---|
| Apple team signed in to Xcode | Yes: MWBM Partners LTD (`Y5XK559SV9`) | n/a |
| Apple Development certificate | Yes | n/a |
| Developer ID Application certificate (Mac DMG outside the store) | Yes | n/a |
| **Apple Distribution certificate** (TestFlight, App Store) | **Not found** | No |
| App Store Connect API key (`.p8` file) | **Not found** (`~/.appstoreconnect/private_keys/` is missing) | **Not found** |
| `~/.config/ihymns/apple-release.env` | **Not found** | n/a |
| Notary profile `MWBMPartners-Notary` | Not checked yet (see step A5) | n/a |

The repository has no Apple secrets at all (only web-hosting ones). The GitHub organisation's secrets could not be read without the `admin:org` permission, so check them in the browser (Way B, step B1).

## Way A: from your Mac

**A1. Create the App Store Connect API key (once).** Open appstoreconnect.apple.com > Users and Access > Integrations > App Store Connect API > Team Keys > "+". Name it `iHymns Mac releases`, access "App Manager". Download the `.p8` file straight away (Apple shows it once). Write down the **Key ID** and the **Issuer ID** shown on that page.

**A2. Put the key in place.** In Terminal:
`mkdir -p ~/.appstoreconnect/private_keys && mv ~/Downloads/AuthKey_<KEYID>.p8 ~/.appstoreconnect/private_keys/ && chmod 600 ~/.appstoreconnect/private_keys/AuthKey_<KEYID>.p8`

**A3. Create the settings file.** `mkdir -p ~/.config/ihymns` then make `~/.config/ihymns/apple-release.env` containing exactly three lines: `APPLE_TEAM_ID=Y5XK559SV9`, `ASC_KEY_ID=<KEYID>`, `ASC_ISSUER_ID=<ISSUER>`. Then `chmod 600 ~/.config/ihymns/apple-release.env`.

**A4. Get the Apple Distribution certificate.** In Xcode: Settings > Accounts > select the team > Manage Certificates > "+" > Apple Distribution.

**A5. Notary profile (Mac DMG only).** Test with `xcrun notarytool history --keychain-profile MWBMPartners-Notary`. If it fails, run `xcrun notarytool store-credentials MWBMPartners-Notary --apple-id <your Apple ID> --team-id Y5XK559SV9` yourself and type the app-specific password when asked. AI tools never type it (rule A16).

**A6. Create the app record.** App Store Connect > Apps > "+" > New App, bundle ID `app.ihymns` (the full steps are in `Provisioning-Runbook.md`, section 1.3, step 2).

**A7. Set up the TestFlight groups (by hand, D-013).**
- *Alpha:* an **internal** group. Add only the Apple accounts you choose (they must be users on your team).
- *Beta* and *Release candidate:* two **external** groups with a **public link** that people use to register. The first build to an external group needs a short Apple beta review.

**A8. Check.** `appApple/Scripts/check.sh doctor` reports what is still missing. It installs nothing.

## Way B: from GitHub (backup, off by default)

**B1.** Repository > Settings > Secrets and variables > Actions. Check these exist (or at the organisation level): `APPLE_CERTIFICATE` (base64 of your Apple Distribution `.p12`), `APPLE_CERTIFICATE_PASSWORD`, `ASC_API_KEY` (the `.p8` text), `ASC_KEY_ID`, `ASC_ISSUER_ID`.
**B2.** Create the variable `APPLE_DEPLOY_ENABLED` = `true` only when you want GitHub to upload. Leave it unset otherwise (today it is unset, so that job is skipped).
**B3.** Prefer Way A. GitHub's Mac machines are slower and cost minutes, which is what we are avoiding.
