# Working agreements for this repository

This file is read by coding assistants that look for `AGENTS.md` (Codex among them).
Claude Code reads `.claude/CLAUDE.md`, which carries the same instruction plus the
project's detailed architecture rules. **If you are Claude Code, read `.claude/CLAUDE.md`
as well — it is the fuller document and it governs.**

## LLM Standing Rules

At the start of every session, read and follow `.llm-rules/00-core-rules.md`. Where it clashes with a rule in this file, do not guess: ask the owner, and until it is settled apply the stricter of the two.

## Write in plain, everyday English

Write the way you would explain something to a capable colleague who does not
work on this particular system. This applies to everything: chat replies, code
comments, commit messages, pull request text, issue text, documentation, and
anything shown to a user.

**What this means in practice**

- Use ordinary words. Say "a number that only ever counts upward and never
  resets", not "a monotonically increasing counter". Say "the app checks who you
  are before letting you in", not "the middleware performs principal
  authentication".
- When a technical term is genuinely needed — a file name, a function name, a
  standard like WCAG — use it, then say in ordinary words what it means and why
  it matters.
- Using more words is fine, and better, if it makes the meaning clearer. Do not
  compress an explanation into jargon to save space.
- Prefer short sentences. Break a long one into two.
- Explain the "why", not just the "what". "This runs after the save, because
  before the save the line does not have an identity number yet" is far more
  useful than "ordering constraint".
- Avoid unexplained abbreviations and internal shorthand on first use.
- Avoid filler that sounds impressive and says nothing.

**This does not lower the standard of the work.** The code, the analysis and the
precision stay exactly as rigorous. Only the way it is explained changes.

**When reporting on work done**, be direct about what is finished, what is not,
what was not checked, and what went wrong. Say "I could not test this because
there is no database on this machine" rather than implying it was verified.

## How the work is run (applies to Codex too)

The owner's standing ways of working are in `.claude/standing-directives.md`. They apply to
every AI tool working here, not only Claude. The parts you need most:

- **Pick up from the handoff.** `docs/HANDOFF.md` (older ones are history in `.claude/sessions/`) opens with a "Current
  state" section. Read it first. There is only one handoff, and both Claude and Codex use it.
- **Your own notes are in `.OpenAI/`.** Read `.OpenAI/CONTEXT.md` and `.OpenAI/MEMORY.md` at the
  start. After each task, update them and the handoff.
- **One working branch, no stacked pull requests.** Commit to the one existing working branch.
  Only create one if none exists (`.claude/standing-directives.md` §2 has the command that checks).
- **After each task:** commit and push, update that task's GitHub issue, update the notes in
  `.claude/` and `.OpenAI/`, then update the handoff.
- **Reviews go across tools.** Work Claude builds, Codex reviews. Work Codex builds, Claude
  reviews. Fix what the review finds and review again, until a review finds nothing (§13).
- **If an AI tool stops working** (down, out of credit, at a usage limit), another suitable tool may
  take over, provided the handoff is up to date. Switch back to the main tool (Claude Code) as soon
  as it returns, and have it do a full review of the fallback work. Record every switch in the
  handoff (§14).
- **Progress updates are a table** of EVERY queued item, finished ones included, never only what is running (§12, owner restated 2026-12-30).
- **Polish check.** Before calling user-facing web work done, and as a full pass at least monthly,
  work through `.claude/polish-checklist.md` and say which items you did not check.
  `tests/test-polish-guard.js` checks the mechanical items on every pull request.
- **What's New logs (D-180).** Any change a person can notice updates the log of every product it affects,
  in the same commit: `WHATS-NEW.md` (website), `appApple/WHATS-NEW.md`, `appAndroid/WHATS-NEW.md`. Plain
  words only; leave out what is switched off or for administrators only, or say so plainly. App store
  texts are copied from the app's log. `tests/test-whats-new-logs.js` checks their shape.
- **Only stop to ask** when the owner has to make the decision. Ask everything you can foresee at
  the start, in one go, and carry on with the rest of the work meanwhile (§5, §10).

## Languages, translations and lyrics

**Languages, translations and lyrics — mandatory:** any work touching BCP 47 language tags, languages, translations, transliterations, lyrics, language order or naming, language preferences, or audio/subtitle tracks MUST read and follow `docs/standards/media-language-bcp47-policy.md` (policy `MWBM-MEDIA-LANG`). It is normative and is not repeated here. Its conformance cases must pass (`tests/php/test-media-language-conformance.php`). The copies are checked against the master in MWBMPartners/MeedyaSuite-core by the checker in CI (`tools/media-lang/check_copies.py`); never edit the copies — change the master. In iHymns every language tag goes through `includes/media_language.php`, the one door to the shared rules; `DEV_NOTES.md` → "Languages, translations and language order (#2137)" says how iHymns applies them.

## Before you change anything here

Read `.claude/CLAUDE.md`. It contains fifty-plus numbered rules describing how this
codebase is meant to fit together, and the specific mistakes it has made before. The most
important recurring one, worth knowing up front:

> **Per-line song data is kept with a line by its identity number, never by its position.**
> If you try to carry a note, a chord or a singing part across an edit by remembering "it
> was the third line", it will end up attached to the wrong words as soon as somebody adds
> or moves a line. The save succeeds, the result looks perfectly normal, and nobody ever
> finds it. Wrong information is worse than missing information. If the identity is gone,
> let the data go, keep a copy so it can be recovered, and flag anything that depended on
> it.

> **PHP: 8.4 and 8.5 are supported, 8.6 is being prepared** (rule #53 in `.claude/CLAUDE.md`).
> Where behaviour must differ, check `PHP_VERSION_ID >= 80600` (the new way on 8.6, the old way on
> 8.4/8.5); never use syntax that only 8.6 understands. Do not call `metaphone()` directly: use
> `ihymns_metaphone()`. `tests/php/test-php86-deprecations.php` fails on anything 8.6 deprecates.

## Swift package and native Apple editing policy — 22 October 2026

This applies to Swift package work and to any present or future hybrid Swift
Package Manager (SPM) + Xcode targets; it does not require adding an Xcode project.

- Use VS Code as the primary editor, with the official Swift extension and
  SourceKit-LSP for SPM package code. On the owner's Mac, use Xcode 27.1 and
  official Xcode tooling for Apple builds, debugging, signing and distribution.
  Check toolchain compatibility first; preserve CI's existing toolchain pins
  and any owner-approval gates for selecting Xcode or accepting its licence.
  This records a workflow preference, not a verified installation or build.
- Package code intelligence (completion, navigation and diagnostics) and native
  app/extension target code intelligence are separate contexts. Verify each
  with representative files; success in one does not prove the other works.
- Avoid a root `buildServer.json` wherever it could shadow SPM discovery. Enable
  Build Server Protocol (BSP) only after targeted proof that the required native
  target works and package discovery remains intact, with its workspace isolated
  from the SPM workspace. Record scope and rollback before enabling it.
- For new hybrid designs, consider package/native target ownership, shared code,
  workspace roots and IDE/BSP discovery boundaries at the outset. Explain the
  tradeoffs and test a small example; no mandatory folder layout follows.
  Preserve existing architecture, CI and build conventions. Do not reorganise
  repositories or change working build or backup configuration for editor setup.

## Native Xcode project ownership — 22 October 2026

Decisions: D-004 and D-003 in `docs/decisions/`.

`appApple/iHymns.xcodeproj`, its shared schemes, the required Info.plists,
entitlements and package lock are tracked source. Edit them directly in Xcode.
XcodeGen is no longer used: never regenerate from
`appApple/dev-docs/build-history/ihymns-xcodegen.yml`. Keep the Swift package and
xcconfig boundaries, embedding, bundle IDs, platform floors, signing and release
gates. New Apple apps default to tracked native projects, with recorded
exceptions; standalone Swift packages remain packages. On 2026-11-29 the owner
approved bringing this work onto current `alpha`. Nothing is pushed, and no cloud
build or release is authorised. Details:
`appApple/dev-docs/Native-Xcode-Migration.md`.

## Owner decisions

One file per decision in `docs/decisions/` (index: `docs/decisions/README.md`). Search it before asking the owner
anything; never edit a record, add a new one that names the one it replaces.

## Dependency updates: one pull request per branch

Owner rule (2026-12-14). All dependency updates for one branch (Dependabot version updates, GitHub
Security fixes, lockfile refreshes) go into a **single** pull request. Separate update PRs touch the
same lockfile, so whichever merges first leaves the others conflicted and invites a merge race. The
Dependabot settings group everything per ecosystem and branch; if several PRs already exist, fold them
into one and close the rest with a pointer. Each branch is its own PR. Full text:
`.claude/standing-directives.md` section 15.

## Apple security checkpoint · #2317 and #2318 · 24 December 2026

Read the P0 checklist in `docs/HANDOFF.md` and D-040 before Apple work. Only use `bash appApple/Scripts/swift-test-isolated.sh` on a fixed branch. Use its `--recovery-core` option for synthetic recovery tests. Never run old tests, launch UI tests on personal environments, touch personal credentials or bypass a failed probe. Require explicit absence, verified removal, ownership checks and bounded TLS waits. Keep private diagnostics out of public records.

Standard recovery builds refuse deletion. [#2319](https://github.com/MWBMPartners/iHymns/issues/2319) is disposable VM work only. See `appApple/dev-docs/Keychain-Hardening.md` for tested paths, review history and release gates. A green build alone cannot establish safe runtime behaviour.
