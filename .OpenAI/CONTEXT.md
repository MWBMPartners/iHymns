# iHymns — context for Codex

_Last updated: 2026-11-23._

## What iHymns is

A hymn and worship-song app. There is a website that also works as an installable, offline-capable
web app (PHP, plain JavaScript modules, Bootstrap 5, MySQL). There are also native Apple apps (iOS,
iPadOS, tvOS, in Swift) and an Android app (which also covers Amazon Fire devices, in Kotlin).

| Folder | What is in it |
| --- | --- |
| `appWeb/` | The website and web app |
| `appApple/` | The Apple apps |
| `appAndroid/` | The Android app |
| `tests/` | Automated checks. Many are "guards" that fail the build if a known mistake comes back |
| `tools/` | Build and data-preparation scripts |
| `wiki/` | The project wiki, kept inside this repository |
| `.claude/` | Claude's rules, plans and handoffs. Most of it is useful to Codex too |

**Owner decisions** are one file each in `docs/decisions/`. Search them before asking the owner anything.

## Read these first, in this order

1. **`docs/HANDOFF.md`** (older ones are history in `.claude/sessions/`) → its "Current state" section. It covers where the
   work has got to, what is waiting on the owner, and what comes next.
2. **`AGENTS.md`** (repo root) → writing in plain English, and how the work is run.
3. **`.claude/standing-directives.md`** → the owner's standing ways of working, in full.
4. **`.claude/CLAUDE.md`** → about fifty numbered architecture rules. Each one records a mistake this
   codebase has made before. Check it before touching the area a rule covers.
5. **`.OpenAI/MEMORY.md`** → short pitfalls.

## Languages, translations and lyrics

**Languages, translations and lyrics — mandatory:** any work touching BCP 47 language tags, languages, translations, transliterations, lyrics, language order or naming, language preferences, or audio/subtitle tracks MUST read and follow `docs/standards/media-language-bcp47-policy.md` (policy `MWBM-MEDIA-LANG`). It is normative and is not repeated here. Its conformance cases must pass (`tests/php/test-media-language-conformance.php`). The copies are checked against the master in MWBMPartners/MeedyaSuite-core by the checker in CI (`tools/media-lang/check_copies.py`); never edit the copies — change the master. In iHymns every language tag goes through `includes/media_language.php`, the one door to the shared rules; `DEV_NOTES.md` → "Languages, translations and language order (#2137)" says how iHymns applies them.

## PHP versions

PHP 8.4 and 8.5 are supported; 8.6 is prepared and checked as advisory in CI (rule #53 in
`.claude/CLAUDE.md`, plan `.claude/php86-readiness-plan.md`).

## Where things stand (2026-11-24)

Version 1.4.1. Cross-site settings sync was rebuilt and is off by default (rule #52). PHP 8.6 is
prepared with an advisory CI check (rule #53). The account and profile rewrite (epic #2180) has part 1
and parts 2a (#2197), 2b (#2201), 2c (#2204), 3a (#2205, rule #55) and 3b (#2206, the Apple app, rule #56) merged, all still switched off. The Apple code was compiled and tested in macOS CI but has not been tried on a real device. The layout audit fixes (#2203, #2209) are merged. The handoff has the details and the owner's decisions.

## The channels

The code is deployed straight to the web host. There are no release tags.

- Pushing to `alpha` deploys the development site.
- `beta` and `main` deploy the test and live sites.

Work goes on **one** working branch, which is merged into `alpha` through a single pull request.

## Your usual role here

The main tool for this project is **Claude Code**. Codex is usually the **reviewer**: it reviews each
change, the fixes are made, and it reviews again until it finds nothing (standing-directives §13).
Codex is also the **first fallback** if Claude is unavailable (§14). If you take over, record that in
the handoff, and keep the handoff up to date as you go.

## Apple security checkpoint · #2317 and #2318 · 24 December 2026

Read the P0 checklist in `docs/HANDOFF.md` and D-040 before Apple work. Only use `bash appApple/Scripts/swift-test-isolated.sh` on a fixed branch. Use its `--recovery-core` option for synthetic recovery tests. Never run old tests, launch UI tests on personal environments, touch personal credentials or bypass a failed probe. Require explicit absence, verified removal, ownership checks and bounded TLS waits. Keep private diagnostics out of public records.

Standard recovery builds refuse deletion. [#2319](https://github.com/MWBMPartners/iHymns/issues/2319) is disposable VM work only. See `appApple/dev-docs/Keychain-Hardening.md` for tested paths, review history and release gates. A green build alone cannot establish safe runtime behaviour.
