# App Privacy answers (App Store Connect → App Privacy)

Issue #2276 · D-015 ("declare what is sent today"). These match the four `PrivacyInfo.xcprivacy` files in `appApple/Apps/*/Sources/` and finding 8 of `docs/analysis/apple-testflight-readiness-2026-12-21.md`. If code changes what is sent, change the manifests and this file together.

**Tracking:** No. Nothing is used to track people across other companies' apps or sites. `NSPrivacyTracking` is false and `NSPrivacyTrackingDomains` is empty in every manifest. No App Tracking Transparency prompt exists. No third-party ad or analytics SDK was found in the source.

**Do you collect data? Yes.** Four data types:

| Apple data type | Linked to the person? | Used for tracking? | Purpose | What really happens (source) |
|---|---|---|---|---|
| Contact info → Email address | Yes | No | App functionality | Typed at sign-in or account deletion and sent to the iHymns server (`IHAPI/AuthEndpoints.swift`). Only if the person signs in. |
| User content → Other user content | Yes | No | App functionality | Favourites, set lists and display settings sync with the account (`FavoritesEndpoints.swift`, `ProfileSyncEndpoints.swift`). Signed-in people only. |
| Usage data → Product interaction | Yes | No | Analytics; App functionality | Song views: sent with the account when signed in (`ViewHistoryEndpoints.swift`). Usage events only when the person switches on "Share Anonymous Usage Data" (off by default; `IHAnalyticsNetworkSink.swift`). |
| Identifiers → Device ID | No | No | App functionality | A random per-install number (not the advertising ID) used to limit abuse and to identify a signed-out song view; the server does not store it with the view. |

Username and password are also sent at sign-in. Apple's form treats credentials under "Contact info"/"Other"; the closest list entry is **Contact info → Email address** plus, if the form offers it, **Other user content**. **NOT VERIFIED:** whether App Store Connect wants "User ID" ticked for the username (the code sends a username; the manifest does not list it). Recommendation: also tick **Identifiers → User ID** (linked, app functionality) and add it to the manifests in the same change.

**Not collected:** location, contacts, photos, health, financial, browsing history, search history (kept on the device only), purchases, diagnostics sent to us, advertising data.

**Required-reason API (manifest):** UserDefaults, reason CA92.1 (the app's own saved settings). All other categories were checked and found unused (see the comments in `Apps/iHymns/Sources/PrivacyInfo.xcprivacy`).

**Encryption question:** the app uses only Apple's own encryption (HTTPS, TLS, SHA-256); `ITSAppUsesNonExemptEncryption` is NO. Answer the same.

**NOT VERIFIED:** the iPhone, TV, Watch and Widget manifests were read, not run through Xcode's "Privacy Report"; run Product → Archive → Generate Privacy Report on the first archive and compare. The watch binary has to be checked for UserDefaults symbols (audit #14). The privacy policy at https://ihymns.app/privacy was not re-read against these rows in this task; the owner should confirm it names the same four data types.
