# Owner tasks still open: step-by-step (written 2026-12-22)

Only you can do these. Each section stands alone. Nothing here needs a password typed to an AI tool.

## 1. Check the 17 demo hymns are public domain

1. Open `/manage/diagnostics` on the alpha site and sign in as an admin.
2. Paste the query from `docs/analysis/demo-hymns-public-domain-check.sql` into the read-only SQL box and run it. It only reads.
3. For each row read: `LyricsPublicDomain` (1 = words are public domain), `MusicPublicDomain`, the two "from year" columns and `Copyright`.
4. A hymn is safe to show in the stores only when you are happy the words (and the tune, if you want it shown) are public domain. The flags came from a text match, so a person must judge them.
5. If a title returns no row, search by a shorter word: `SELECT SongId, Title, SongbookAbbr, LyricsPublicDomain, MusicPublicDomain FROM tblSongs WHERE Title LIKE '%Grace%' LIMIT 20;`
6. Tell me which hymns to keep and which to swap. I then update `DemoContent.swift` and take the Duo screenshots.

## 2. Apple credentials (do in order)

Checked 2026-12-22: this repository has **no** Apple secrets, only web-hosting ones. If you saw Apple items, they are in your **organisation's** secrets (I cannot read those). Check at github.com/organizations/MWBMPartners/settings/secrets/actions. Names to look for: `APPLE_CERTIFICATE`, `APPLE_CERTIFICATE_PASSWORD`, `ASC_API_KEY`, `ASC_KEY_ID`, `ASC_ISSUER_ID`.

If those exist, you can reuse the **Key ID** and **Issuer ID** (not secret) for step 2, but the `.p8` key file itself cannot be read back from GitHub, so you still need the original file from when it was made. If you no longer have it, make a new key (step 1).

1. **API key.** Go to appstoreconnect.apple.com, Users and Access, Integrations, App Store Connect API, Team Keys, "+". Name `iHymns Mac releases`, access "App Manager". Download the `.p8` straight away (Apple shows it once). Note the Key ID and Issuer ID.
2. **Store the key.** In Terminal:
   `mkdir -p ~/.appstoreconnect/private_keys`
   `mv ~/Downloads/AuthKey_<KEYID>.p8 ~/.appstoreconnect/private_keys/`
   `chmod 600 ~/.appstoreconnect/private_keys/AuthKey_<KEYID>.p8`
3. **Settings file.** `mkdir -p ~/.config/ihymns`, then create `~/.config/ihymns/apple-release.env` with exactly: `APPLE_TEAM_ID=Y5XK559SV9`, `ASC_KEY_ID=<KEYID>`, `ASC_ISSUER_ID=<ISSUER>`. Then `chmod 600 ~/.config/ihymns/apple-release.env`.
4. **Distribution certificate.** Xcode, Settings, Accounts, pick the team, Manage Certificates, "+", Apple Distribution.
5. **Notary profile (Mac DMG only).** Run `xcrun notarytool history --keychain-profile MWBMPartners-Notary`. If it errors, run `xcrun notarytool store-credentials MWBMPartners-Notary --apple-id <your Apple ID> --team-id Y5XK559SV9` and type the app-specific password yourself (make one at account.apple.com, Sign-In and Security, App-Specific Passwords).
6. **App record.** App Store Connect, Apps, "+", New App, bundle ID `app.ihymns`.
7. **TestFlight groups.** Alpha: an internal group plus a private external group, add only chosen people. Beta and Release candidate: external groups with a public link. Name them to match the `TESTFLIGHT_*_GROUP` settings.
8. **Check.** Run `appApple/Scripts/check.sh doctor`. It installs nothing and lists what is missing.

GitHub upload (backup only, off by default): leave `APPLE_DEPLOY_ENABLED` unset.

## 3. Create the `release-candidate` branch

1. Open github.com/MWBMPartners/iHymns, click the branch dropdown, type `release-candidate`, choose "Create branch: release-candidate from main".
2. Or in your own Terminal: `git push origin main:refs/heads/release-candidate`.
3. Then Settings, Rules, make sure it is protected from deletion (same as `beta`).

## 4. Set up `rc.ihymns.app` (#2279)

1. In your DNS host add an A or CNAME record for `rc.ihymns.app`, the same target as `beta.ihymns.app`.
2. In the web host, add the domain with a new web root folder (it must end up as the site's `public_html`, never the folder above it).
3. Add the SFTP path secret for it (a new `SFTP_RC_PATH`, name to be confirmed with me) in repository Settings, Secrets.
4. Tell me when done; I wire the deploy and the channel name.

## 5. The App Review account

1. On the alpha site create a normal member account with a new email you control. Do **not** put it in any organisation and give it no licence (it must see public-domain songs only).
2. Make sure the sign-in bot check (Turnstile) lets it in, or exempt it in `/manage/configuration`.
3. In App Store Connect, App Information, App Review, enter the email and password as the demo account, plus a contact name, phone and email.
4. Confirm the Free tier on `/manage/tiers` has "Copyrighted" switched OFF first.

## 6. Check on a real iPhone Duo (Device Hub)

1. Connect the Duo, run the app from Xcode (target iHymns) or TestFlight.
2. Open it closed, open it flat, half-fold it. Check: your place in a songbook survives each change; the bottom player bar is usable; "Show on Screen" appears in the song's More menu; Open in New Window works.
3. Note anything odd with a photo and send it to me.

## 7. Which simulators to erase

1. Run `xcrun simctl list devices | grep -i booted`, and open Xcode, Window, Devices and Simulators.
2. Tell me the names of the ones you do not need. I then give you the exact list to approve before anything is erased.

## 8. Approvals only you give

Pushing the working branch, opening the pull request, tags and GitHub Releases, App Store/TestFlight uploads, and any public release each need your explicit "yes" naming the action.
