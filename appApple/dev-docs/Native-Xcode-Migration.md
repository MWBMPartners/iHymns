# Native Xcode migration — 22 October 2026

Base cf003461, alpha. Original checkout's uncommitted agent-guidance changes
are preserved and not included. Isolated branch chore/native-xcode-20261022.

Generated once with XcodeGen 2.45.3, matching the documented 2.45 line; downloaded
release SHA-256 0c90f4d28ca57335f9fa78cf5bf6dabfe20a232036dabe36de2eef79cb7c0878.
The project, generated Info.plists and entitlements are now tracked source at
their existing paths. Their contents match the successful generated baseline.
The former spec is dev-docs/build-history/ihymns-xcodegen.yml, historical only.

All four native targets remain: iHymns (iOS/macOS/visionOS), iHymnsTV, iHymnsWatch
and iHymnsWidgets. Watch/widgets remain embedded only for iOS. Bundle IDs,
associated domains, APNs development entitlement, background modes, shared
xcconfig, OS 26 floors, GRDB pin and all iHymnsKit modules are unchanged. Four
explicit shared schemes replace dependence on local auto-created schemes.
Package tests remain separate; app schemes have no native test bundle.

The generated baseline passed xcodebuild list and unsigned macOS Debug build
in a copied source tree in central Staging. Existing compiler warnings remain.
Clean tracked-checkout parity and package tests are pending. CI and deploy
triggers, provisioning, signing and distribution gates must stay unchanged.
Fastlane validates native inputs rather than regenerating them. No Fastlane
archive/upload, signing, simulator run or cloud build has been performed.
Do not claim platform/archive parity beyond actual checks recorded here.

Claude review remains pending by owner choice; files must stay within Codex.
