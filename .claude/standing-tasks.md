# Standing tasks — keep everything consistent, always

> **Non-negotiable.** GitHub Issues are this project's **point of truth**. Code,
> documentation, the Wiki, Milestones, the Project board and the Claude `.claude/`
> docs must all stay consistent with reality so that when work is progressed the
> issue tracker (and everything around it) can be relied upon. These tasks run
> **after every substantive piece of work** — ideally before a commit is
> considered "done", and always before a session ends — so nothing drifts.
>
> Loaded as project policy via `.claude/CLAUDE.md` (§ "Standing consistency
> tasks"). Last updated: 2026-09-23 (added §7, Codex's `.OpenAI/` notes).
> How the work is *run* — model choice, the Codex review loop, progress tables, AI fallback — lives in
> `.claude/standing-directives.md`; this file is the paper-trail checklist.

## The after-work checklist

Run this whole list after any feature, fix, refactor, audit, or design decision.
"Done" means the work **and** its paper-trail are consistent.

### 1. Code annotations (every new/changed file)
Annotate to the project standard (see [§ Annotation standard](#annotation-standard)
below): a **file/section doc-block** explaining purpose + how it fits, and
**inline line-by-line annotations** on non-obvious logic — both an **ELI5** plain
explanation and the **detailed** "why", with links to official documentation
where a reader would benefit (MDN, PHP manual, WCAG, the library's docs, the
relevant `#issue`). New code is annotated as it is written; touched code is
brought up to standard opportunistically. A retroactive backfill of legacy files
is tracked as its own program (see the open "code-annotation backfill" issue) —
never mass-rewrite comments across the whole tree in one unreviewed sweep.

### 2. GitHub Issues — the point of truth
- Every user-reported bug / feature / decision has a tracking issue **before** the
  commit that addresses it (so the timeline reads sensibly).

#### 2a. EVERY identified task gets an issue — including ones found mid-investigation

**File the issue at the moment of discovery, not at the end of the work.** If an
investigation turns up five things worth doing, that is five issues, not one
paragraph in a report and a hope that somebody remembers.

- **Findings from an audit/analysis become issues immediately** — one per
  actionable item, each with the `file:line` evidence that established it. A
  finding recorded only in a session report, a handoff, or a chat reply is
  effectively lost: the next session reads the tracker, not the transcript.
- **Group related findings under an Epic** (a parent issue that states the goal
  and the ordering constraint), with one child issue per unit of work. The Epic
  carries the "why now" and the sequencing; the children carry the doing.
  Worked example: **#1601** (make the v2 editor the default) with children
  **#1606–#1610**, each a single verified parity gap.
- **Work already done without an issue → file it retrospectively.** State plainly
  that it is retrospective and name the commit. #1602 is the pattern: the finding
  (three importer suites were never referenced by CI at all) mattered more than
  the fix, and would otherwise have survived only in a commit message.
- **A verification task is still a task.** "Confirm X replaces Y and does not
  re-materialise the corpus" is a legitimate issue (#1610) — the answer might be
  "already fine, close it", and knowing that is worth the issue.
- **Do not file an issue per symptom when one cause explains them all**, and do
  not file for a rename. Verify first: of 34 apparent v1→v2 API differences, 19
  were renames and 8 collapsed into one generic handler, leaving 6 real gaps.
  Filing 34 issues would have been worse than filing none.
- Unactioned suggestions and owner decisions → `for consideration`.
- Update issues to reflect reality: comment what landed (with the **commit SHA**),
  tick checklists, close completed issues **with evidence**, reopen ones that
  regressed, and split/relabel as scope changes.
- Unactioned suggestions → `for consideration`-labelled issues (global rule).
- Keep schema/state issues accurate at all times so state is reconstructable if
  local work is lost.

#### 2b. A "codebase sweep" is TWO different jobs — do not confuse them

The owner has asked several times for a "full codebase sweep", and each time real
bugs survived it. The reason is not effort; it is that two different questions
were being conflated, and only one was ever being asked.

| | **Issue-verification sweep** | **Behaviour audit** |
|---|---|---|
| Asks | "Are our filed issues still accurate?" | "Does the code do what it claims?" |
| Bounded by | What someone already noticed | Nothing |
| Method | Read issue → check code | Trace behaviour end to end |
| Finds | Stale issues, fixed-but-open, wrong descriptions | Unfiled bugs |
| **Cannot** find | **Anything nobody has filed** | — |

**An issue sweep structurally cannot find an unfiled bug.** If the only sweep run
is issue-verification, the tracker gets tidier and the software does not get
better. Both are needed; say which one is being run.

#### The failure signature these audits exist to catch

Every bug that survived the sweeps shares one shape: **the code looks complete.**

- The editor's Translations panel (#1626) had a UI, fully-implemented endpoints,
  and a success toast — and **wrote nothing**. Grep saw a healthy feature.
- Join codes (#1621) had a `UNIQUE` key that looked right and enforced something
  narrower than the feature assumed.
- `/manage/revisions` (#1623) emitted `?open=`; the editor read `?song=`. Silently
  ignored — the page loaded and nothing happened.
- `npm run dev` (#1631) recreated the exact legacy file `/manage/data-health`
  exists to help you remove.

None is visible to a grep, because none of them *look* wrong. They are **silent
no-ops**: the surrounding feature still works, so it fails only on use.

#### The five lenses

Run these as separate passes with separate agents — each is a different question,
and one agent asked to "find bugs" defaults to whichever lens it thought of first.

1. **Write-path integrity.** For every action that claims to persist something:
   does an INSERT/UPDATE actually execute, is the success message shown *before*
   the write is confirmed, is the data read back, is any submitted field silently
   dropped? *(finds #1626)*
2. **Orphan detection.** Endpoints with zero callers; UI posting to nothing;
   tables with no writer or no reader; settings written but never read; events
   dispatched but never heard. *(finds #1626, #1609)*
3. **Constraint vs intent.** For each table: does the UNIQUE/FK/NOT NULL actually
   enforce what the feature believes? Is uniqueness enforced only in PHP where a
   race defeats it? *(finds #1621)*
4. **Cross-surface consistency.** Every internal link — does the target read the
   params the source emits? Do PWA/Apple/Android agree? Do public and admin apply
   the same access rules? *(finds #1623, #1388)*
5. **Unreachable / self-defeating code.** Guards that can never be true; code
   after an unconditional exit; one part of the system undoing what another
   exists to achieve. *(finds #1631)*

#### Rules for running one

- **Evidence or it didn't happen.** Every finding carries `file:line`, or is
  explicitly labelled unconfirmed with what would settle it.
- **Exclude what this branch already fixed** — give the agent
  `git log --oneline origin/alpha..HEAD`. Re-reporting known fixes wastes the run
  and buries the new findings.
- **Ban style findings.** Formatting and naming crowd out the real ones.
- **Rank by user impact**: silent data loss → silent no-op → dead weight.
- **A short honest list beats a long padded one.** "This lens found nothing" is a
  useful result; a padded list is not.

### 3. GitHub Milestones + Project board

One milestone for each stage (D-207); the board is [organisation project 18](https://github.com/orgs/MWBMPartners/projects/18).
Plan: `docs/plans/roadmap-milestones-and-project.md`.

| When | Do |
|---|---|
| Issue filed | `gh issue create ... --milestone "<stage>"`, then set Priority and Area. Unapproved ideas go to milestone 8 |
| Work starts | Status: In Progress |
| Code committed on the working branch | Status: Built |
| Needs the owner / something else | Status: Waiting on owner / Blocked, with a comment saying what is needed |
| Finished (today's rules: on alpha, checked) | Close the issue with the commit. The board sets Done |
| Owner approves an idea, or changes the order | Change the milestone in the same sitting as the decision record |
| End of each session, and before a pull request | `python3 tools/roadmap-sync.py check` lists what is out of step; fix it |
| A stage has no open issues left | Check it against "Done means", ask the owner, then close the milestone |

Never set a card's Status to **Done** by hand or by script: the board then closes the issue.
If a milestone's scope changes, update its description (in the script too).

### 4. GitHub Wiki (`iHymns.wiki/`)
- Update the affected Wiki page(s) when behaviour, architecture, API, schema,
  setup or deployment changes (e.g. `API-Reference.md`, `Architecture.md`,
  `Database-&-Migrations.md`, `Getting-Started.md`).
- The Wiki is a separate nested clone — commit + push it on its own.

### 5. Markdown docs (repo)
- `README.md` (version badge, features, structure, links), `CHANGELOG.md`
  (per `appWeb/CHANGELOG.md` + the platform changelogs), `DEV_NOTES.md`,
  `PROJECT_STATUS.md`, `Project_Plan.md`.
- **`WHATS-NEW.md`** — the plain-language, user-facing release notes that feed
  the in-app `/whats-new` page (house style: `.claude/whats-new-style.md`).
  **Every push/PR that adds or changes something a *user* can see or do MUST add
  a `- **Feature** — plain benefit` bullet** under the current
  `## <MAJOR.MINOR> — <date>` heading (add a new heading when the version bumps —
  rule #46). NO internals ever (file/table/endpoint names, issue numbers,
  mechanisms) — that's a security requirement, not just style; those live in
  `CHANGELOG.md`. Purely internal/dormant/refactor work collapses to nothing
  here. This is the ONE user-facing doc that goes stale silently, so treat it as
  part of shipping, not an afterthought.
- **Every product has its own What's New log (D-180):** `WHATS-NEW.md` (website), `appApple/WHATS-NEW.md`,
  `appAndroid/WHATS-NEW.md`. Any change a person can notice updates the log of every product it affects,
  **in the same commit**, and app store texts are copied from the app's log. Checked (shape only) by
  `tests/test-whats-new-logs.js`.
- `SECURITY.md` (disclosure policy + security model) and `LICENSING.md`
  (proprietary licence + third-party dependency licences) when security posture
  or dependencies change.

### 6. Claude `.claude/` docs
- **Memory** — per-user auto-memory (`~/.claude/projects/.../memory/`): add/refresh
  the session-handoff memory + `MEMORY.md` pointer; supersede stale resume points.
- **Context** — `.claude/ProjectBrief.md` (current state) + `.claude/CLAUDE.md`
  (rules/conventions): add a dated continuation note; codify any new convention.
- **History** — `docs/HANDOFF.md` (history: `.claude/sessions/`): what landed (commit SHAs),
  issues touched, next steps, standing constraints.
- `.claude/project-rules.md` for permanent expansions of conventions.

### 7. Codex / OpenAI `.OpenAI/` notes (added 2026-09-23)
- **Memory** — `.OpenAI/MEMORY.md`: the same kind of facts as `.claude/MEMORY.md`, written for Codex.
- **Context** — `.OpenAI/CONTEXT.md` (and `AGENTS.md` at the repo root if a rule changed).
- **History** — do NOT copy the handoff here. Both tools read the one handoff in
  `.claude/sessions/`, so there is nothing to drift.

### 8. Polish check (added 2026-10-05, #2142)
- For any change a visitor can see, work through `.claude/polish-checklist.md` before calling it
  done; do a full pass of the whole site at least once a month.
- Report which items were not checked and why. `tests/test-polish-guard.js` already enforces the
  mechanical items on every pull request, so this step is about what needs eyes.

## Annotation standard

Comments serve **maintenance, learning, and debugging** — write for a future
maintainer who is smart but new to this file.

- **File/section doc-block** — what this file/class does, where it sits in the
  architecture, the load-bearing decisions, and the `#issue`(s) that shaped it.
- **Inline, two registers** where logic isn't self-evident:
  - **ELI5** — a plain-language sentence: *what* this does and *why it matters*.
  - **Detailed** — the precise "why": the edge case, the gotcha, the spec rule,
    the perf/security reason, the historical regression it prevents.
- **Link official docs** when they help: MDN (web APIs/CSS/JS), the PHP manual,
  WCAG success criteria, the library's own docs, OWASP, the IETF RFC, etc.
- **Match the surrounding style** — comment density and idiom should fit the file.
- **Don't narrate the obvious** (`$i++; // increment i`) — annotate intent, edges,
  and "why", not syntax. Over-commenting is as harmful as under-commenting.

## When this runs
- **Per piece of work** — items 1–2 minimum before a commit is "done".
- **Before a PR** — the full list, plus the pre-PR security review.
- **End of session** — the full list, so the next session resumes from truth.

If any item can't be completed (e.g. Wiki push needs network, a milestone needs
an owner decision), **say so explicitly** in the session handoff and leave a
tracked task — never silently skip and never claim it was done.
