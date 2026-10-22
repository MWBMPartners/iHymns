# Native Xcode migration — 22 October 2026

Base cf003461, alpha. Original checkout's uncommitted agent-guidance changes
are preserved and not included. Isolated branch chore/native-xcode-20261022.

Generated once with XcodeGen 2.45.3, matching the documented 2.45 line; downloaded
release SHA-256 0c90f4d28ca57335f9fa78cf5bf6dabfe20a232036dabe36de2eef79cb7c0878.
The project, generated Info.plists and entitlements are tracked migration
candidates at their existing paths. Their contents match the successful generated baseline.
The active spec remains appApple/project.yml until cutover. Its migration
snapshot in dev-docs/build-history/ihymns-xcodegen.yml is not a second editable spec.

All four native targets remain: iHymns (iOS/macOS/visionOS), iHymnsTV, iHymnsWatch
and iHymnsWidgets. Watch/widgets remain embedded only for iOS. Bundle IDs,
associated domains, APNs development entitlement, background modes, shared
xcconfig, OS 26 floors, GRDB pin and all iHymnsKit modules are unchanged. Four
explicit shared schemes replace dependence on local auto-created schemes.
Package tests remain separate; app schemes have no native test bundle.

The generated baseline passed xcodebuild list and unsigned macOS Debug build
in a copied source tree in central Staging. Existing compiler warnings remain.
Clean-checkout destination builds passed as recorded below. CI and deploy
triggers, provisioning, signing and distribution gates must stay unchanged.
Fastlane retains its original generation behaviour until cutover. No Fastlane
archive/upload, signing, simulator run or cloud build has been performed.
Do not claim platform/archive parity beyond actual checks recorded here.

Claude review remains pending by owner choice; files must stay within Codex.

### Validation findings (before cutover)

The first hand-authored shared schemes caused Xcode 27.1 to crash during list,
build and tvOS build (signal 11, stack recursion in macro expansion). Moving
only those schemes aside restored listing. They were replaced with schemes
emitted by XcodeGen 2.45.3 with explicit per-target scheme declarations; listing
then passed. No generated project/plist/entitlement content changed.

Package tests ran 1,072 tests: 1,071 passed and one failed in IHDesignTests,
IHColorTokensTests.swift:28 (accent-token colour equality). The same suite
fails against unchanged baseline source. Do not change product code or weaken
the assertion as part of project migration. A generic secrets scan found 13
matches in unchanged package test fixtures/tests, none in the newly tracked
native files. These matches have not been cleared as real or false positives;
no values are included in the report.

CI cutover remains gated on resolving the existing test failure and completing
native destination checks. Cross-provider review remains pending. Do not push
this intermediate migration branch as an adopted build-policy change.

### Final gated state

A fresh clean clone of 485c800d passed xcodebuild list, macOS Debug build and
tvOS Simulator build, with empty source status afterwards. Package tests:
1,072 total, 1,071 passed, one colour assertion failed. A focused run against
unchanged baseline source reproduced that failure (7 tests, one failure).
No product source or test was edited or weakened.

CI cutover remains gated. appApple/project.yml, bootstrap.sh and Fastfile are
restored byte-identical to cf003461; all Apple CI/deploy workflows are unchanged.
The generator remains authoritative and may overwrite the tracked candidate.
Do not push/adopt this intermediate branch. Resolve the baseline failure,
repeat parity, and remove active generation in one reviewed final cutover.

The separate Codex reviewer identified the missing-spec/unchanged-CI defect;
restoring the baseline inputs fixes it. The reviewer found no other actionable
project/scheme/configuration issue and checked lint, whitespace and ignore rules.
Claude review remains pending by owner choice. No simulator launch,
iOS/watchOS/visionOS app build, signing, archive or upload was performed; those
checks remain before full adoption. All 13 scanner matches are in package
fixture/test files byte-identical to the baseline, with none in new native
inputs. Existing findings are not cleared; no values were printed or changed.
