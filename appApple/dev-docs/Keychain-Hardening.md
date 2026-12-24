# Apple Keychain and LAN Remote security review · 24 December 2026

## Current decision

Keep the fixes together on the working branch. Release and physical device approval remain outstanding. [D-040](../../docs/decisions/040-tests-never-touch-the-keychain.md) governs the work. [Local testing](Local-Builds.md#running-the-package-tests) and the [recovery guide](../../tools/keychain-recovery/README.md) describe the supported entry points.

The original TV identity code repeatedly persisted certificates, keys and records. Cleanup could fail silently. A fresh runner could finish before any cumulative damage appeared. Some Apple jobs were optional or completed after merging, and network tests required an explicit opt-in. Serialising tests could hide symptoms. It did not establish who owned each persistent item or how many were left behind.

The connection to the earlier incident is probable, unproven. Preserve the original observations on [#1558](https://github.com/MWBMPartners/iHymns/issues/1558). See the transport history in #1521 and #1522 and the TV design and bridge changes in #1421, #1529 and #1532.

## Implementation and regression map

| Finding | Confirmed behaviour and change | Evidence |
|---|---|---|
| A · High | A legacy production key can lack its usual tag. RecoveryCore compares full public key points, protects matching private and public components, blocks ambiguous inventories and leaves all pairing passwords and orphan keys untouched. | PlannerTests, including temporary-looking labels and 1,000 orphan keys |
| B · Medium | The inventory could change during confirmation. Plan version 2 expires after one hour and rejects future dates. It binds the file, inventory and exact report. Recheck after confirmation and before and after each target. Stop on the first discrepancy. | ExecutionTests, including substitution, partial completion and false success |
| C · Medium | A malformed successful read could masquerade as absence. Only an explicit missing result permits creation. Invalid arrays, certificate data, competing pins and ambiguous matches halt the load. | LANRemoteIdentityStoreTests |
| D · Medium | Disconnecting a socket could leave a valid token. Store denials separately, scrub the old credential, verify deletion, disconnect pending and active sessions, and keep retries visible even without a row. Never promote a pairing until its credential reads back. A missing sign-out notebook differs from one that cannot be read. | KeychainPairingAuthorityTests, KeychainPairedTVStoreTests, KeychainTokenStoreTests, DeviceCustodyTests, SessionControllerDeviceFailureTests and failedRegistrationDropsConnection |
| E · Medium | Waiting and cancelled connections could strand callers. Bound listener startup, handshake and frame waits. Check the absolute authentication deadline after suspended verification. Keep TLS 1.3 and SHA-256 pinning. | LANRemoteLoopbackTests, RemoteControlSessionLoopbackTests and LANRemoteDeadlineLoopbackTests |
| F · Lifecycle | Serialise loads in process, reuse matching legacy keys and restore missing records only from unique evidence. Write the replacement record before its key so a crash leaves a recoverable state. Check exact rollback references. Renew expiry with the existing key and show re-pair guidance. | 100 sequential loads, 50 simultaneous callers, interrupted saves, missing references, failed rollback, expiry, repair and reset tests |

The old accumulation mechanism is absent in these paths. Test identities are in memory. The app stores one tagged private key and a public certificate record, with no certificate-item insert. On restart an uncertain match stops repair. The process lock provides no cross-process transaction. A failed removal remains a failure even if the socket closed. If both the independent preferences store and Keychain refuse persistence, denial can only be guaranteed for the current process. Retry before restart.

## Review and verification

Baseline b07bdfeb. Local checkpoints 10182e7a, b858cfb9 and 98bac7c2, followed by the review fixes. Use `git diff --name-status b07bdfeb HEAD` for the exact file manifest.

- Independent Codex review found seven serious gaps. Standard recovery builds now refuse execution, pairing metadata cannot authorise cleanup, full inventories are compared before deletion, credential denial survives a failed update and delete, unreadable sign-out state stops restoration, interrupted replacement remains readable, and pings cannot extend authentication indefinitely.
- Round two found three additional gaps. Synchronise and verify denial flags in the exact application preferences domain, enumerate retry entries without a Keychain row, and recheck the absolute deadline immediately before granting control. Round three found no serious issue in those fixes. These were source reviews. The first reviewer reached a usage limit and a fresh reviewer continued. Claude Code review remains required before sign-off.
- **PASS** · macOS Swift 6.4.4, Xcode 27.3. The isolated full serial run with TLS loopback enabled passed 1,374 individual tests across 11 bundles. One opt-in live server test was skipped. A further focused run after test-file lint edits passed 32 tests. All three reported #2318 rejections passed. Test counts from overlapping runs must not be added together.
- **PASS** · 20 synthetic recovery tests, repeated in two concurrent runner invocations. The disposable adapter type-checked with five deprecated file-Keychain API warnings. The executable was never launched.
- **PASS** · 12 selected JavaScript guards, 275 passing checks. Changed Apple Swift files passed SwiftLint. ShellCheck, actionlint, the privacy manifest check, file length check and Git whitespace check passed.
- **PASS** · IHFeatures and its dependencies compiled against tvOS, iOS and watchOS simulator SDKs. Existing warnings include concurrency diagnostics in keep-awake, scanner, live-sync and device helpers, a redundant await and a newer network error case in LANConnectivityProbe. No app was signed or launched.
- **FAIL during development, corrected** · The first launcher could not nest sandboxes. SwiftPM now compiles with its own manifest sandbox and Keychain integration disabled. The OS sandbox wraps each test bundle. An early helper invocation returned zero without running tests, so the runner now requires positive test evidence. Compiler errors, two sign-out guard violations, file length violations and an obsolete expectation that corrupt sign-out data read as empty were corrected and rerun.
- **NOT RUN** · live API, hosted CI, simulator runtime and physical TV. No percentage coverage claim. No device backup, migration or UI result is inferred from compilation.
- **BLOCKED** · [disposable VM validation #2319](https://github.com/MWBMPartners/iHymns/issues/2319), including an independently restored disposable backup, and the cross-tool review without personal Keychain authentication. No personal credentials were inspected, modified or removed. The isolation probe required denied service lookups and denied directory access. No host inventory comparison was performed.

## Integration gates

[Issue #2317](https://github.com/MWBMPartners/iHymns/issues/2317) tracks the security work and [#2318](https://github.com/MWBMPartners/iHymns/issues/2318) tracks transport. GitHub tips matched the inspected snapshots. Each of alpha f099fed1, beta e11bc061, release-candidate 2250a49d and main 430f0b81 contains the original unsafe test writes. Do not run them. Check the remote tips again before integration.

1. Obtain the remaining review. After owner approval publish the complete working branch and open one PR to alpha. Do not cherry-pick tests without their central client, in-memory support, launch markers, runner and guards.
2. Require positive Apple results. A skipped hosted Mac job or missing SDK is not evidence. Keep the current cost and deployment gates. Validate the full app and UI child processes only in a disposable environment.
3. Upgrade an already paired physical Apple TV with disposable credentials. Verify the same pin and reconnect across restart and upgrade, correct recovery messages, wrong-code disconnect, rejection of an old token after removal and successful retry after interruption. Keep diagnostics private.
4. Promote through beta, release-candidate and main with approval and fresh checks at each stage. If a release branch needs an emergency fix, backport the complete safety boundary and validate in isolation before enabling any tests.

For other repositories, inventory persistent side effects, inject storage into tests, deny access independently of the test framework, count resources across repeated runs and require proof of the intended result after sensitive writes. No changes to other repositories are part of this work.
