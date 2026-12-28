# LLM Standing Rules

**Version:** 3.7.0 · 21 December 2026
**Owner:** Lance (MWBM Partners)

Standing rules for every AI coding tool (Claude Code, Codex, Copilot CLI, Gemini, Grok, Kimi, Qwen Code, opencode, Ollama and any other), applied to every project. Start with `00-core-rules.md`.

---

## What's in this folder

```
LLM Standing Rules/
├── 00-core-rules.md            Always loaded: scope, GIRFT, key terms, Part A rules, indexes
├── README.md                   This file: install steps, master copy, changelog, history
├── standards/                  Part B: read when the standard applies
│   ├── B01-comments.md
│   ├── B02-testing.md
│   ├── B03-web.md
│   ├── B04-security.md
│   ├── B05-privacy.md
│   ├── B06-accessibility.md
│   ├── B07-php.md
│   ├── B08-databases.md
│   ├── B09-swift-apple.md
│   ├── B10-rust.md
│   ├── B11-automated-checks.md
│   ├── B12-releases.md
│   ├── B13-live-safety.md
│   └── B14-licences.md
└── tasks/                      Part C: read when the task is run
    ├── C01-realign-repo.md
    ├── C02-issues-sweep.md
    ├── C03-suggest-work.md
    ├── C04-documentation.md
    ├── C05-branch-consolidation.md
    ├── C06-polish-check.md
    ├── C07-instruction-audit.md
    ├── C08-standards-audit.md
    ├── C09-disk-cleanup.md
    └── C10-promote-release.md
```

Only `00-core-rules.md` is loaded in every session. The other files are read when they're needed, which keeps the always-loaded part small without losing any detail. The one-file-per-standard and one-file-per-task layout is also designed to map directly onto skills and commands when the rules are built into `dev-team-plugins`.

---

## Master copy

The master copy (A13.3) is this folder:

`/Users/lance.manasse/Projects/Coding & Development/_Reuseable prompts/Claude/LLM Standing Rules/`

When the rules are built into `dev-team-plugins`, update this section to say which copy is the master.

---

## Installing

These rules apply in two ways at once (see "Scope" in `00-core-rules.md`), so they are installed in both places.

### Pointer text

Each AI tool's all-projects instructions file holds only this pointer, never a copy of the rules (A9.5):

```markdown
<!-- BEGIN LLM-STANDING-RULES -->
# LLM Standing Rules (all projects)

At the start of every session, before any other work, read and follow:

/Users/lance.manasse/Projects/Coding & Development/_Reuseable prompts/Claude/LLM Standing Rules/00-core-rules.md

That file is the master copy of the rules for every project and every AI tool on this machine. Paths inside it (standards/…, tasks/…) are relative to its folder: read those files from there when the core rules say to. If a project has its own copy in .llm-rules/, follow rule A13.3 to check it matches the master.

Older rule files in "_archive (superseded - do not use)" folders, and any *.pre-llm-rules-*.bak backups, are out of date. Never follow them.
<!-- END LLM-STANDING-RULES -->
```

### 1. Device level (every AI tool on this machine)

| AI tool | All-projects instructions file | Status (25 November 2026) |
|---|---|---|
| Claude Code | `~/.claude/CLAUDE.md` | **Add by hand** (Claude's file access can't reach this folder) |
| Codex | `~/.codex/AGENTS.md` | Installed. Previous file backed up as `AGENTS.md.pre-llm-rules-2026-11-25.bak` |
| GitHub Copilot CLI | `~/.copilot/copilot-instructions.md` | Installed. Previous file backed up as `copilot-instructions.md.pre-llm-rules-2026-11-25.bak` |
| Qwen Code | `~/.qwen/QWEN.md` | Installed (new file) |
| opencode | `~/.config/opencode/AGENTS.md` | Installed (new file). opencode now reads this instead of `~/.claude/CLAUDE.md` |
| Cursor | Cursor Settings → Rules → User Rules | **Add by hand** (stored in the app, not a file) |
| Copilot Chat in VS Code | VS Code's user-level instructions | **Add by hand** (stored in the app's settings) |
| Ollama | none | Models run through the tools above, which carry the rules |
| Grok | `~/.grok/AGENTS.md` | Pointer added 30 November 2026 (new file); not tested in a Grok session |
| Gemini | `~/.gemini/GEMINI.md` | Pointer added 30 November 2026 (new file); not tested in a Gemini session |
| Kimi | its all-projects instructions file | Not installed on this Mac. Add the pointer text when it is. |

**For Claude Code,** also allow it to read the rules folder without asking each time by adding the folder to `permissions.additionalDirectories` in `~/.claude/settings.json`.

**If a setup script writes these files** (for example the workstation pipeline that wrote the previous "Shared development workstation instructions"), update the script's template to the pointer text too, or the next run will overwrite it.

### 2. Repo level (every project)

**This now happens automatically (A13.6).** The first AI session on this Mac that works in a repo without `.llm-rules/` adds it to the repo's WIP branch. Forks of other people's projects, the `SVNarchive_*` repos, `MWlink` and `webSIGNula.com` are excluded unless you ask. To do it by hand instead:

1. Copy this folder into the repo as `.llm-rules/`, keeping the same layout (A13.4).
2. In the repo's instructions file for each AI tool, add one line:
   - **`CLAUDE.md`:** `@.llm-rules/00-core-rules.md`
   - **`AGENTS.md`** (Codex, Copilot CLI, opencode): `At the start of every session, read and follow .llm-rules/00-core-rules.md.`
   - **`QWEN.md`, `GEMINI.md` and others:** the same line.
3. Keep any existing project rules that these don't cover (see "Scope" in the core rules).
4. Move the handoff document out of any tool's folder to `docs/HANDOFF.md`, leaving a pointer behind (A9.1).
5. Commit to the WIP branch. It reaches `alpha` and beyond through the normal promotion path (C10).

---

## Version numbers

Versions follow A13.1: **major** when a rule is removed or its meaning changes, **minor** when a rule is added, and **patch** for wording-only changes. Every copy shows its version at the top of `00-core-rules.md`.

## Changelog

### 3.8.0 (21 December 2026)

**Added**
- A22: Apple native apps are built on the owner's Mac; alpha goes to hand-picked TestFlight accounts, beta and release-candidate to public TestFlight, main to the App Store; store icons, screenshots and text are prepared and checked against App Review Guidelines; commit and update the handoff after every phase.

**Changed**
- A2.2: every question option gets a description, plus a recommendation and the reason for it.

### 3.7.0 (21 December 2026)

- A9.6 and the decision-register paragraph in A21: every owner decision is also recorded on each GitHub issue it relates to, in the same sitting (minor: rule made explicit; set by the owner).

### 3.6.0 (18 December 2026)

**Added**
- A21: the owner's standing rules that were kept only in `~/.claude/CLAUDE.md` (commit-boundary reporting, the decision register, questions define every term, ask well, stop rules, session tiers, always commit and push finished work, one job per record, backticked SQL identifiers, Opus for checks, model tiers, stage and effort, one source of truth, grouped dependency updates) are now in this file word for word, so every AI tool reads them.

**Changed**
- The decision-register rule now says the register is the repository's `docs/decisions/` folder (the old Claude text also said `.claude/DECISIONS.md` first, which contradicted it). `~/.claude/CLAUDE.md` is now a short pointer to this file.

### 3.5.0 (14 December 2026)

**Added**
- A19, one update pull request per target branch: dependency and security updates for a branch are combined, so pull requests do not race to merge.

### 3.4.0 (3 December 2026)

**Added**
- A17, macOS releases: distribute as a DMG; the DMG and the app inside it must both be signed, notarised and stapled; the published files are the DMG and its `.sha256` file only (no ZIP, no notarisation record text); DMG naming; A16.4 approval rules still apply unless a project's own decisions allow more.

### 3.3.0 (2 December 2026)

**Added**
- A16, Apple notarisation: the Keychain profile name `MWBMPartners-Notary` and team ID `Y5XK559SV9` for every Apple app and every AI tool, never handling the credentials, automatic notarisation in release builds, and no publishing without approval.

### 3.2.0 (30 November 2026)

**Added**
- "Ask well: think first, ask once" (new A2.3). Later A2 items moved down by one, and references to the old A2.5 and A2.6 now read A2.6 and A2.7.
- Stop rules against endless loops (A2.3).
- A5: check the session's own model first; planning, design and question drafting never happen below the top tier, and design documents count as planning.

**Changed**
- Review loop (A6.4, A6.5): only serious issues keep it going; smaller findings become issues; the limit is 3 rounds, not 5.

**Also added**
- Guiding principle: every design choice is right first time, flexible, and sensible, realistic and user-friendly; disagree openly before building.

### 3.1.0 (25 November 2026)

**Added**
- Repos get the rules automatically: the first AI session in a repo without `.llm-rules/` adds it to the WIP branch (A13.6). Excludes forks of other people's projects, the `SVNarchive_*` repos, `MWlink` and `webSIGNula.com`.

**Changed**
- The four original prompt files and the v1.1 single file moved to `_archive (superseded - do not use)`.

### 3.0.1 (25 November 2026)

**Fixed**
- Restored "the project brief and project notes" to the sources every task uses (Tasks index). It was dropped by mistake in 3.0.0.

### 3.0.0 (25 November 2026)

Merged in the previous all-projects "Shared development workstation instructions" (from Codex and Copilot CLI), and settled four conflicts between them and version 2.0.0.

**Changed**
- **Disk cleanup is now a proposal:** list first, delete only after approval (A12, C9). Replaces automatic deletion.
- **Handoff document:** one per project, outside any tool's folder (normally `docs/HANDOFF.md`), current state only, about one screen (A9). Replaces `.claude/handoff.md` with a History section.
- **Running out of credits:** never switch tools mid-task. Pause and resume for up to 12 hours, then ask. Switch tools only between tasks, after a safe handoff (A10).
- **Reviews** use the top tier at High effort, never weaker than the build model; a local model is never the only reviewer of risky work (A6.3).
- **C1** only lists stale branches when it runs automatically; it deletes them only when run by hand (C1, A7.4).

**Added**
- Project documents and tracker as one source of truth (A9, from D-214).
- Protecting local work (A14) and the workstation build runtime (A15).
- Approval needed for PRs, merges, tags, release publishing, repository visibility, billing and any deletion (A2.6). Pushing to the WIP branch after each task is a standing approval (A2.5).
- Report what was actually tested; an AI answer is not acceptance (A1.4).
- Effort-setting definition, local-model building, limited context and retries (A5).
- AI tools' own security rules (B4.6), no unsafe self-hosted runners (B11), verified off-device backups (B13.5).

### 2.0.0 (25 November 2026)

**Changed**
- Split the single file into an always-loaded core file, one file per standard (`standards/`) and one file per task (`tasks/`). Nothing was removed.
- Scope: the rules apply both to every AI tool on the device and to each project, with relevance re-checked every session (A3.4).
- On non-Claude tools, planning uses the tool's normal top model, not its most capable (premium) one (A5.5).

**Added**
- Short replies (A1.2), short working documents (A1.5), staying within the task scope (A2.4), start-of-session routine (A3), premium-model consent (A5.6), helper-agent limit (A5.7), keeping the rules up to date (A13).
- Standards: testing (B2), privacy (B5), Swift and Apple (B9), Rust (B10), automated checks (B11), releases (B12), live safety (B13), licences (B14).
- Task C10: promote a release.

### 1.1.0 (25 November 2026)

**Added**
- GIRFT as the guiding principle.
- Standards: code comments, web standards, security, accessibility.
- End-of-run report is never a pause point.
- Local disk cleanup (with `build/release/` always kept).
- Task C8: full standards audit.

**Changed**
- Polish check: "default public version or preview domain" wording.

### 1.0.0 (25 November 2026)

- First consolidation of the four source prompt files.

---

## Where these rules came from

**Merged from** (the four prompt files are now in `../_archive (superseded - do not use)/`):

- `** BRANCH CLEANUP**.md`
- `bulk work prompt.txt`
- `Claude Code cleanup (Opus 5.5).txt`
- `PHP 8.6 and LLM Model priority.txt`
- The previous all-projects "Shared development workstation instructions" in `~/.codex/AGENTS.md` and `~/.copilot/copilot-instructions.md`, including owner decisions D-202 (model tiers, 16 November 2026), D-214 (one source of truth, 17 November 2026) and the stage, model tier and effort rule (18 November 2026, recorded in MeedyaDL `docs/decisions/D-001-stage-model-tier-and-effort.md`). Backups of both files are kept next to them.

**Where the four prompt files disagreed, `PHP 8.6 and LLM Model priority.txt` took priority:**

- Implementation always uses the fast tier (Sonnet or Haiku, Medium effort). This replaces "use Opus if the implementation is complex".
- Planning uses Opus at High effort. This replaces "Ultrathink".

**Decisions made by Lance on 25 November 2026:**

- PHP "full form" means: braces always, no alternative syntax, no shorthand conditionals (B7.2).
- Standard branches, branch protection and the `main` force-push rule (A7.1, A7.2).
- Polish check schedule: before each PR into `alpha`, before each release or deploy, at the end of every work session, and weekly (A11).
- Cross-LLM review is limited to 5 rounds before asking the user (A6.5).
- The end-of-run report is a summary only, never a pause point (A4.3).
- All code is fully commented, with file headers carrying copyright credit that depends on whether the repo has a `LICENSE` file. Comments are reviewed at the end of every queue (B1, A11).
- Comments are stripped from HTML, CSS and JavaScript in all production output (live deploys and installer packages), but kept in the repo (B1.9).
- Web standards and security must be met or beaten (B3, B4). Security follows OWASP ASVS 5.0, at Level 2 for all apps and Level 3 for apps handling sign-in, payments or sensitive personal data (B4.1).
- Accessibility follows WCAG 2.2: Level AA minimum, and AAA wherever achievable (B6).
- GIRFT is the guiding principle for the whole rule set.
- `build/release/` is never cleaned up (C9).
- The rules apply both to every AI tool on the device and to each project, with relevance re-checked every session (Scope, A3.4).
- Premium models need explicit consent, covering one task at a time (A5.6).
- Releases use Semantic Versioning with pre-release tags matching the branches, Conventional Commits and Keep a Changelog (B12).
- Testing: tests for every new or changed behaviour, at least 80% of changed code covered, and bug fixes start with a failing test (B2).
- Apple apps support the current and previous major OS versions by default, and each project may choose to support older versions (B9.1).
- Privacy covers UK and EU GDPR plus the laws of every other region served (B5).
- **Conflicts with the previous workstation instructions (version 3.0.0):**
  - Pushing: commit and push to the WIP branch automatically after each task; PRs, merges, tags and releases still need approval (A2.5, A2.6).
  - Cleanup: list first, delete only after approval. This replaces the earlier same-day decision to delete automatically (A12, C9).
  - Running out of credits: switch tools only between tasks, never mid-task (A10).
  - Handoff: one per project, outside any tool's folder, current state only (A9).
- Repos: the rules go into the 47 active own repos, added automatically at each repo's next session rather than all at once, so they can't clash with sessions already running (A13.6).
- The five old prompt files were moved to the archive, not deleted.
