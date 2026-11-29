# Native Xcode migration — 22 October 2026

## Current state

The native project, workspace lock, four shared schemes, app/widget Info.plists
and app entitlements are canonical tracked source. The former specification is
archived in build-history/ihymns-xcodegen.yml. Bootstrap and Fastlane validate
native inputs; Apple CI, DMG and deploy workflows no longer install or invoke
XcodeGen. Their event triggers, platform/toolchain pins, signing, upload gates
and release behaviour are otherwise preserved. No cloud/release run occurred.

Base cf003461 on alpha; work isolated on chore/native-xcode-20261022. Original
checkout and uncommitted hybrid guidance remain untouched. Apart from the platform-specific glass API repair below, no app source,
module boundary, dependency revision, bundle ID, entitlement, xcconfig, OS floor
or Watch/widget embedding was changed. Required generated project/plist files
matched the original 2.45.3 baseline byte-for-byte; only shared schemes and the
workspace lock were added to make the native checkout portable.

## Baseline repair authorised by the owner

The old colour assertion compared unresolved Color providers. Asset values
0.349/0.549/0.949 and original literals 0.35/0.55/0.95 round to the same eight-bit
sRGB values, as intended by the original test. The repaired test resolves each
appearance, compares all four eight-bit components and checks light and dark.
No colour asset was changed for this test repair. A disposable mutation changed the
asset's red channel; the test failed. After restoring it, the full package suite
passed: 1,072 tests, zero failures. The earlier unmodified baseline had one
failure; that prior gated state is superseded by this owner-authorised repair.

## Checks and limits

Original generated baseline list and unsigned macOS Debug build passed.
Corrected native clean-checkout list/macOS/tvOS Simulator builds passed. The
first hand-authored shared schemes caused Xcode stack recursion; schemes emitted
by XcodeGen 2.45.3 replaced them and passed those checks. New clean-checkout
validation after final cutover is recorded in the continuation report.

The existing generic secret scan has 13 matches confined to unchanged package
test fixtures; no new native input matched. No values were printed. Separate
Codex review previously caught the intermediate missing-spec/unchanged-CI issue;
its final cutover review is required. Claude transmission was declined by the
owner, so cross-provider review remains pending. No signing, notarisation,
upload, simulator interaction or remote CI/cloud verification is claimed here.

## visionOS baseline compatibility repair

The final native visionOS build exposed glassEffect as explicitly unavailable
on visionOS. The shared glass card now uses visionOS glassBackgroundEffect
inside a compile-time platform branch, preserving the existing Liquid Glass
and solid-fallback paths on other platforms. The repaired visionOS build passed.
Final clean checks passed macOS Debug/Release, tvOS Simulator, iOS and watchOS;
all 1,072 package tests passed before this visionOS-only repair. Targeted
follow-up checks and final review are recorded in the continuation report.

## Final clean verification after the visionOS repair

A new clean clone of a539087e passed the native visionOS build and all 1,072
package tests, with empty checkout status afterwards. Combined with the earlier
final native checks, macOS Debug/Release, tvOS Simulator, iOS, watchOS and visionOS
builds have passed. Changed-source SwiftLint and changed-file Gitleaks passed.
Separate Codex review found no actionable migration or visionOS repair issue.
YAML, native input validation and Fastfile syntax passed. Existing compiler
warnings remain; no zero-warning or signed/distributed verification is claimed.
The 13 older full-scan matches are unchanged test fixtures, outside the changed
file scan. Claude review and remote CI/distribution checks remain pending.
Original alpha checkout, its uncommitted guidance and all other worktrees are
preserved. No merge, push, cloud build or release was performed.

## 2026-11-29: brought onto current alpha

The six commits of this migration were replayed onto `alpha` at `78306ced`. The
GRDB version pinned by the app project was moved to 7.12.0 to match the package
(test: `tests/test-apple-package-pins.js`). `Scripts/check.sh` was updated for
the tracked project and newer Xcode (#2217). On Xcode 27.2, `check.sh all`
passed: 1,218 package tests, plus unsigned macOS, iOS Simulator (with the Watch
app), tvOS Simulator, and iOS and watchOS package builds. Device, release,
signing, visionOS and remote CI were not run.

## Dependency updates

The app project has its own `Package.resolved` (inside `iHymns.xcodeproj/project.xcworkspace/xcshareddata/swiftpm/`).
The weekly automatic update (Dependabot) changes the package's own files (`Package.swift` and its
`Package.resolved`) but not the app's, so its pull
request will fail `tests/test-apple-package-pins.js` until the app's file is brought in step: run
`appApple/Scripts/check.sh build` on the update branch (Xcode rewrites the app's file) and commit that file.

## Adding or removing a file in an app folder

Add it to the target in Xcode. A file under `Apps/<target>/Sources` that the project does not list is not
compiled; `tests/test-apple-project-membership.js` fails when that happens.
