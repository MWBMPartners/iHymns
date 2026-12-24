# Apple native-feel audit, December 2026

Plan phase A7 of #2305 (D-037). Standard: `docs/standards/native-feel-apple.md`. Guard:
`tests/test-native-feel-apple.js`. Epic: #2320. **Method:** read all Swift under `appApple/` (not tests) as
text; nothing was run on a device, in the simulator or with VoiceOver. Everything under "by eye" is NOT RUN.

## Machine-checked rules (370 Swift files scanned)

| Rule | Result | Notes |
|---|---|---|
| A1 fixed font size | 4 hits: 1 allowed (hidden 1 pt shortcut host), 2 allowed (projector, TV pairing code), 1 gap | Gap: Onboarding icons, #2322 |
| A2 icon-only button without label | none | |
| A3 button under 44 pt | none | |
| A4 animation without Reduce Motion | 4 files; `SongPagerView` fixed in this commit; 3 remain | #2321 (Live Following, Onboarding, projector) |
| A5 hard colours | `Color(red:)` only in `IHColorTokens`; hard white/black allowed on projector, TV scrim, Live Activity tint, badges | TV notice text was `.white` on a glass card; changed to `.primary` in this commit. Banner contrast to check: #2323 |
| A6 service features kept | all five present | |

Fixes made because the guard demanded them: `SongPagerView.swift` now reads Reduce Motion (fade instead of
slide, no spring-back); `TVServiceFollowView.swift` notice text uses `.primary`.

## Gaps found (each has an issue, none fixed)

| Issue | Gap |
|---|---|
| #2321 | Reduce Motion unread in 3 files; the in-app Reduce Motion and Reduce Transparency settings in `profile-schema.json` are read by no Swift |
| #2322 | Onboarding icons fixed at 56 pt |
| #2323 | Live status banner white text on a tint, contrast unchecked |
| #2324 | No String Catalog; code-built strings (e.g. the VoiceOver label in `ServicePagerBar`) not marked localisable |
| #2325 | No hover or pointer support anywhere |
| #2326 | Only a Live Activity; no Home Screen / Lock Screen widget or Control Center control |
| #2327 | Haptics only in the service pager and Watch |
| #2328 | Only the service bar adapts to accessibility text sizes; fixed-size cards in `HomeActivityCard`, `SongbookTileView`, `RelatedSongsShelfView` |
| #2329 | VoiceOver headings are marked in about ten places, few rotors; lyric sections and set-list rows need a device pass |
| #2330 | Device pass: Split View, Stage Manager, Mac, Watch always-on, tvOS focus, contrast, Handoff, Vision |

## Already good (from source)

Service bar: 44 pt targets, stacked layout at accessibility sizes, arrow-key shortcuts, titles in VoiceOver
labels. Pager: haptics, a setting for swiping. Watch service view: always-on dimming, 56 pt buttons. TV follow
view: focusable. Colour tokens follow the contrast setting. Place restored per window (`SceneStorage`).
Multiple scenes declared. Handoff, Siri and Shortcuts exist (A5, A6 of #2305).

## NOT RUN

Real devices, simulator, VoiceOver, Dynamic Type at the largest size, Stage Manager, Watch always-on, tvOS focus,
Swift compile of the two small edits (`swift-test-isolated.sh` not run in this phase).
