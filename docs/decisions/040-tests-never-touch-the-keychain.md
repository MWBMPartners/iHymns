# D-040 · Development and tests never write to the computer's Keychain

**Date:** 2026-12-23

**Question:** The Apple tests had been adding certificates and private keys to the developer's Keychain (the macOS password store) on every run, badly slowing the whole machine (#2317). What rule follows?

**Answer:** Development and test identities must not pile up in the login, System or iCloud Keychains. Fix the cause, confirm the fix thoroughly, and mark the fault and its cause in the project records and on GitHub. Public records describe the software fault only, never details of anybody's computer or accounts. Nothing on a developer's Keychain is deleted automatically.

**Rules out:** A test that reaches a real Keychain; a bare `swift test` in scripts, CI or instructions; storing certificate items for the TV identity; a cleanup that deletes on a name alone or without the owner asking.

**Where:** #2317; `appApple/Packages/iHymnsKit/Sources/IHKeychain/`, `LANRemoteIdentityStore.swift`, `appApple/Scripts/swift-test-isolated.sh`, `tests/test-apple-keychain-isolation.js`, `tools/keychain-recovery/`; rule 60 in `.claude/CLAUDE.md`.

**Supersedes:** Nothing.

## Implementation clarification · 24 December 2026 · #2317 and #2318

This extends the existing decision. Keep production credentials separate from every test, including UI child apps. Require in-memory clients and an operating system refusal check. Treat missing test evidence as a failed gate. Check repeated and concurrent resource counts even on disposable runners. Every temporary resource needs an owner and a bounded lifetime.

Only an explicit not-found response establishes absence. Check every security-sensitive result and verify deletion. Preserve uncertain identities, including keys matched by public key despite legacy labels. Block reconnect on a pending revocation and tell the user when to retry or pair again.

A recovery plan needs proven ownership, file identity, freshness, explicit approval and a verified recoverable backup. A typed statement or certificate export cannot establish recoverability. Recheck after confirmation and at each deletion. Test destructive operations only in a disposable environment with disposable credentials. Never lower TLS or authentication requirements to pass a test.

### Review safeguards

Standard recovery builds are read-only. Require a named target and never propose deleting pairing entries from naming evidence. Only an isolated VM test build may exercise the deletion adapter (#2319). Recheck the full inventory before and after every target. The OS offers no transaction spanning those checks.

Do not grant control until the saved pairing reads back. A separate local denial flag backs up the Keychain removal marker. Neither the absence of a flag nor unreadable sign-out state establishes trust. Use an absolute authentication deadline even when a peer keeps sending pings. Leave interrupted replacement in a state that can be reopened without guessing which key to delete.

For each denial, synchronise its independent store and check the result. Keep the retry visible even when the Keychain item disappears. Check the authentication deadline again after waiting for a credential lookup. See the [implementation and verification record](../../appApple/dev-docs/Keychain-Hardening.md).
