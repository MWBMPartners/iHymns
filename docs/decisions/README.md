# Decisions — one file each

Each record names the GitHub issue it governs. The register was started on
2026-11-29; apart from D-004, earlier decisions have not been copied in yet and are still in the
handoffs under `.claude/sessions/` and on the issues.

Every decision is reachable **both ways**: each record names the issue it
governs, and each open issue a decision governs carries a comment naming the
decision. This folder is the record that travels with the code; the issues are
where it is discussed.

**This file is APPEND-ONLY, and it is SEARCHED BEFORE ANY QUESTION IS PUT TO THE
OWNER.** The rule lives in `~/.claude/CLAUDE.md`, so it binds every project on
this machine.

## How to use it

**Before asking the owner anything, search this folder.** If a decision covers
the question, follow it and say so. Do not ask again.

**A re-ask is legitimate only when a MEASURED fact makes the recorded answer
unworkable.** Then the question must quote the decision, state the fact, and ask
whether it still stands. "I think there might be a problem" is not a measured
fact.

**Never edit a record.** A decision taken again is a NEW file naming the one it
supersedes, so "we decided this twice" is visible rather than hidden.

**What every record carries:** the date, the question in plain words, the
answer, what the answer rules OUT, where it is implemented, and what it
supersedes.

## Maintenance

At every documentation sweep, read the register against the code and against
the instruction files, and realign what has drifted. Three kinds, none
machine-detectable:

- [ ] a decision whose record no longer matches the code
- [ ] a superseded decision still being followed somewhere
- [ ] an instruction file restating a decision instead of pointing at it

## The register

| No. | Date | Decision | Status |
|---|---|---|---|
| [D-001](001-main-required-checks.md) | 2026-11-24 | Remove the two required checks on main that nothing produces | In force |
| [D-002](002-second-branch-local-only.md) | 2026-11-29 | A second working branch from alpha, kept on the owner's Mac | In force |
| [D-003](003-apple-tracked-xcode-project.md) | 2026-11-29 | Bring the October Apple project move up to date | In force |
| [D-004](004-apple-project-is-tracked-source.md) | 2026-10-22 | Apple Xcode project is tracked source | In force |
| [D-005](005-admin-override-for-2215.md) | 2026-11-29 | Admin override for #2215 only | Done |
| [D-006](006-disk-cleanup.md) | 2026-11-29 | Disk cleanup A, B, C, D, H | Done |
| [D-007](007-push-apple-branch.md) | 2026-11-29 | Push the Apple branch and open its pull request | In force |
| [D-008](008-do-not-wait-for-codex.md) | 2026-11-29 | Keep working without waiting for Codex | In force |
| [D-010](010-tag-every-release.md) | 2026-12-21 | Tag every release per the machine rules (replaces rule #46's tag-free design) | In force, not yet built (#2270) |
| [D-011](011-handoff-in-docs.md) | 2026-12-21 | Handoff lives in docs/HANDOFF.md | In force |
| [D-012](012-machine-rules-win-on-models.md) | 2026-12-21 | Machine rules decide which model builds | In force |
| [D-013](013-apple-testflight-channels.md) | 2026-12-21 | Apple builds are local; each branch has its own TestFlight / App Store audience | In force |
| [D-014](014-apple-icon-platforms-category.md) | 2026-12-21 | Icon from web icon; Duo = adaptive layouts; homeOS later; Music/Reference 4+ | In force |
| [D-015](015-apple-release-choices.md) | 2026-12-21 | Apple release choices: date-time build number (exception to A18), Mac both routes, Music category, per-channel server | In force |
| [D-016](016-alpha-testers-both-groups.md) | 2026-12-21 | Alpha TestFlight: internal group plus private external group | In force |
| [D-017](017-store-apps-public-domain-only.md) | 2026-12-21 | Store apps (Apple, Google Play, Fire OS) serve only confirmed public-domain songs | In force, not yet built (#2280) |
| [D-018](018-public-domain-scope-and-rules.md) | 2026-12-21 | Public-domain scope: signed-out and reviewer see PD only; words-only shows words; music-only shows nothing; web and API too | In force, not yet built (#2280) |
| [D-019](019-public-domain-who-is-licensed.md) | 2026-12-22 | Free tier becomes public-domain-only; live-service congregants and bulk confirm allowed; hidden songs show 'not available' | In force, not yet built (#2280) |
| [D-020](020-free-tier-is-database-config.md) | 2026-12-22 | Free-tier change is a database setting edited on /manage/tiers, not code or a migration | In force |
| [D-021](021-iphone-duo-is-a-real-apple-device.md) | 2026-12-22 | iPhone Duo gets full proper support per Apple's SDK (corrects D-014) | In force, built and seen on simulators; real-device check pending (#2283) |
| [D-022](022-iphone-duo-plan-answers.md) | 2026-12-22 | Duo plan answers: Xcode 27 check, one adaptive layout, words plus companion page, projector output, two windows | In force, built; seen on simulators except projector/AirPlay output and a second window, which need a real device (#2283) |
| [D-023](023-duo-keep-place-for-taps.md) | 2026-12-22 | A tapped song is kept across Duo open/close (list-selection design A; forgotten on force-quit) | In force, built and seen on the iPhone Duo and iPad simulators; real restore after a system kill not seen (#2283) |
