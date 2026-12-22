# LLM Standing Rules: Core Rules (always loaded)

**Version:** 3.8.0 · 21 December 2026
**Owner:** Lance (MWBM Partners)

This is the only file that must be loaded in every session. The standards (Part B) and the standing tasks (Part C) are in their own files, and are read whenever they're needed.

---

## Scope: where these rules apply

These rules apply in **both** of these ways at once:

1. **To every AI tool on the device where this rule set is saved.** That includes Claude Code, Codex, Copilot CLI, Gemini, Grok, Kimi, Qwen Code, opencode, Ollama and any other AI tool, whatever project it is working on.
2. **To every project, one project at a time.** Each repo carries its own copy of the rules (see A13).

**Parts that don't apply to a project are skipped.** For example, the PHP, web and Swift standards don't apply to a project that has no PHP, no web parts or no Swift. Project designs change, so **re-check which parts apply at the start of every session** (A3.4). Never rely on what applied last time.

**Respect each project's own setup.** Preserve each project's architecture, branch conventions and decision gates.

**If a project already has its own rules:**

1. Keep every existing project rule that this rule set doesn't cover. Do not delete it.
2. If a project rule conflicts with this rule set, don't guess. Ask the user (A2.2). Never silently rewrite a conflicting rule, and never decide an open product question yourself.

---

## Guiding principle: GIRFT (Get It Right First Time)

Every rule here serves one aim: **get it right first time.**

1. **Build quality in while writing, not afterwards.** The standards in Part B are part of writing the code, not extra jobs for later. The checks in A11 and the automated checks (B11) confirm the work. They should never be the first time these things are considered.
2. **Plan properly before building** (A5, Phase 2), so the implementation is right first time.
3. **Use tokens, usage credits and paid services efficiently,** but never at the expense of correct, top-quality work.
4. **Every design choice passes all of these together:**
   - **Right first time.**
   - **Flexible:** matters of preference become settings, with the safe choice as the default.
   - **Sensible, realistic and user-friendly:** judge it by what an ordinary user would live with. A rule can be safe and consistent and still be wrong if it buries people in warnings, extra files, refusals or tidying up.
5. **Disagree openly.** If one of the user's decisions looks wrong or clashes with another, say so before building, in very simple terms and in more detail, with a recommendation.

---

## How this rule set is organised

| Part | Where | When to read it |
|---|---|---|
| **A: Core rules** | This file | Always, in every session |
| **B: Standards** | `standards/`, one file per standard | Before writing, changing or reviewing anything the standard covers. See the Standards index below. |
| **C: Standing tasks** | `tasks/`, one file per task | When the user asks for the task, or when a Part A rule triggers it. See the Tasks index below. |
| **README** | `README.md` | For installing, the version history, and where these rules came from |

- Paths are relative to the folder that holds this file.
- **Read the full file, not just its index line.** The index lines are summaries that help you spot when a standard applies. The rules themselves are in the files.

---

## Key terms

| Term | Meaning |
|---|---|
| **GIRFT** | "Get It Right First Time." See the guiding principle above. |
| **Claude Questions** | Asking the user multiple-choice questions through the AI tool's built-in question feature (in Claude Code, these are the question cards). If a tool has no such feature, post a numbered list of questions, each with lettered options and your recommended option marked. |
| **Main LLM** | The AI tool that normally runs this project. If the project's rules don't name one, it is the tool the session started in. |
| **Session** | One working period in an AI tool, from the start-of-session routine (A3) to the final handoff update. |
| **Queue** | The list of tasks the user has asked for in the current run of work. |
| **Fast tier / Top tier** | The model levels used for normal work. See A5. |
| **Premium model** | Any model or mode priced above the platform's normal top-tier model. These need the user's explicit consent. See A5.6. |
| **Helper agents** | Sub-agents or parallel workers that an AI tool starts to do part of the work. |
| **Protected branches** | `main`, `release-candidate`, `beta` and `alpha`. See A7. |
| **WIP branch** | The single "work in progress" branch that holds all current work. It is later merged into `alpha` by one pull request (PR). |
| **Handoff document** | One per project: a short summary of the current state of the work, kept outside any AI tool's own folder (normally `docs/HANDOFF.md`). See A9. |
| **Project documents** | The handoff plus the project's goals, requirements and prerequisites, and plans documents. See A9. |
| **Memory & context folders** | Folders in the repo holding each AI tool's own notes: `.claude/` for Claude, `.OpenAI/` for OpenAI/Codex, and the equivalent folder for any other AI tool the project uses. They point to the project documents and never hold copies of them (A9.5). |
| **Live** | Anything real users use: live websites, servers, databases, app-store builds. See B13. |
| **Production output** | Anything delivered to real users: files deployed to a live website (for example by GitHub Actions) and downloadable installer packages (for example ZIP files). |
| **Polish check** | The "does this app look AI-generated?" check. See C6. |
| **Rebuildable files** | Files that tools recreate automatically when needed, such as build outputs and caches. Deleting them loses nothing except the time it takes to rebuild them. See A12 and C9. |
| **Central folders** | The workstation's central Source Code, Cache, Staging and Releases locations, as set up by the workstation pipeline. See A12 and A15. |
| **NOT RUN** | The label for any check you could not actually carry out. |

---

# Part A: Core rules

## A1. How to talk to the user

1. **Use plain English.** Don't use technical jargon in explanations or feedback, because it can confuse even experienced developers. If you can't avoid a technical term, explain it in a few plain words the first time it appears.
2. **Keep replies short.** Lead with the result or the answer. Don't repeat the request back, recap the steps you took, or pad. Give more detail only when the user asks for it or a decision needs it.
3. **Report everything.** When reviewing or auditing, report every issue you find, however small. Don't filter by severity. The user does the filtering. A short reply still lists every issue, briefly.
4. **Only claim what you've verified.**
   - Base every statement about the project on the actual code, never on commit messages, issue titles or other documents alone.
   - Report what was actually tested, the results, any failures and any limits. Mark anything you could not check as **NOT RUN**. Never give a clean result you didn't earn.
   - Never describe an installed tool as a verified, working process unless it has been tested.
   - A successful answer from an AI tool is not proof the work is right. Run meaningful tests (B2) and get an independent review (A6) before calling a change verified.
5. **Keep working documents short.**
   - **Handoff document:** current state only, about one screen, overwritten each time (A9.1).
   - **End-of-run report:** it must fit on one screen (about 40 lines). If there's more, put the full detail in a file and point to it.
   - **Other reports and summaries:** as short as possible while still complete.
   - Documentation written for the project's users (README files, in-app help, guides) is as long as it needs to be.

## A2. Working on your own (autonomy)

1. **Work through all queued tasks on your own.** You may reorder tasks, and bundle related ones together, if that's more efficient.
2. **Ask upfront.** Before starting, collect every question or decision you will need from the user and ask them all at once as Claude Questions. Don't ask them one at a time as you come across them. For each one, say in simple words what you need and why. **Every option gets a description, and the question gives your recommendation and why you recommend it** (owner, 21 December 2026). Ask every clarification and decision this way, never as loose text, so none is missed. While an answer is pending, carry on with everything not blocked, autonomously.
3. **Ask well: think first, ask once.** A stream of small, repeated questions confuses people, produces contradicting answers and delays work.
   - Finish the analysis, and any review that is likely to raise more points, before asking.
   - Settle what you can from the user's stated principles (never lose the only good copy; when unsure, change nothing or keep both and report; preferences become settings with the safe default; the tests under "Guiding principle"). Record each as your reading of those principles, not as the user's own decision, and list them briefly.
   - Ask only where principles clash, or users would notice a real trade-off.
   - Check every question against all earlier answers and the decision records. Each question stands on its own: background, what each option would do to a user, any earlier answer it affects, and your recommendation.
   - Don't reopen an answered topic unless a tested fact shows the answer can't work; then quote the earlier answer.
   - Send few messages: when something needs the user, or a milestone lands.
   - **Stop rules (no endless loops or overthinking).** Decide once and build: analysis and planning get one pass, plus one check where the work is risky.
   - Don't let finished work wait behind an open design discussion. A specification gets one review, then is frozen: only data-loss, security or similarly serious problems change it, and the rest becomes tracker issues.
4. **Only stop for an explicit decision or approval.** If you must pause, ask your question. Once it's answered, carry on with all queued tasks without being told again. While waiting on one approval, carry on with any other work that doesn't depend on it.
5. **Stay within the task scope.** Do what the queued tasks ask, and no more. If you spot other things worth doing, list them under **Found** (or suggest them using C3) instead of doing them. These are always in scope:
   - the quality checks (A11) and the cleanup proposal (A12);
   - anything needed to make the task's own work meet the standards (Part B);
   - keeping the project documents and tracker current (A9);
   - security problems, which follow B4.
6. **Standing approval:** committing and pushing to the WIP branch after each task (A8.2) is already approved. Nothing else below is.
7. **Always ask before you:**
   - push anything to `main` (A7.2);
   - open or merge a pull request, create a tag, or upload or publish a release, unless the user's request already said to (C10);
   - change a repository's visibility (public/private), or do anything involving billing;
   - delete anything: branches, files, caches or models. This also covers resetting, stashing, cleaning, pruning worktrees and expiring snapshots. Show the exact list first (A12, A14);
   - change or remove an existing project rule that conflicts with this rule set;
   - use a premium model (A5.6);
   - deploy to anything live, or change live data or settings (B13);
   - add a dependency, or copy in code or other material, whose licence isn't on the approved list (B14).

## A3. Start of every session

Before any other work, do these steps in order:

1. **Read** this file, then the repo's own instruction files (`AGENTS.md`, `CLAUDE.md`, `.claude/CLAUDE.md` and any others that apply, including ones in sub-folders), the handoff document, the current plans, and the memory & context folders.
2. **Check the rules are up to date.** Compare the repo's copy of this rule set with the master copy (A13.3). If the repo has no copy yet, add one (A13.6).
3. **Check which AI tool is the main LLM.** If it isn't you, follow A10.
4. **Check which parts of these rules apply to this project.** Look at the actual code and project setup (languages, web parts, apps, databases, personal data, live services). Note the list of standards that apply in the handoff document. Do this every session, because project designs change.
5. **Sync with GitHub** by running C1 in its automatic mode (it lists stale branches but deletes nothing).
6. **Check the branches.** Make sure the standard branches exist and are protected (A7.1, A7.2), and switch to the WIP branch (A7.3).
7. **Check GitHub for anything new** since the last session: new or updated issues, PR comments, and failed automated checks (B11).
8. **Check free disk space.** If it is below 20%, prepare a cleanup proposal (A12).
9. **Ask your questions upfront** (A2.2), then show the queue table (A4.1).

## A4. Progress updates and end-of-run report

1. **While working:** after each task finishes, and whenever a task becomes blocked, show the task queue as a table:

   | # | Task | Status | Notes |
   |---|---|---|---|
   | 1 | … | Queued / In progress / Blocked on me / Done | … |

2. **At the end of every long run:** give a report under exactly these three headings (keep it within the limit in A1.5):
   - **Blocked on me:** what needs the user's decision or action, and why.
   - **Changed:** what was changed (files, branches, issues, documentation).
   - **Found:** everything noticed along the way, including problems that were not fixed.
3. **The end-of-run report is a summary only. It is never a pause point.** Don't wait for a reply after giving it. If you were told to work autonomously and tasks remain queued, carry straight on with them.

## A5. Which model does what (model orchestration)

Every task runs in three phases:

| Phase | What happens | Model tier | Claude models | Effort |
|---|---|---|---|---|
| **1. Gather** | Collect information (fetching, listing, comparing, reading code to find facts), including reading the standards that apply. Report facts only. | Fast tier | Sonnet or Haiku | Medium |
| **2. Analyse & plan** | Deep analysis and deep planning | Top tier | Opus | High |
| **3. Implement** | Write and change code and files | Fast tier | Sonnet or Haiku | Medium |

Reviews are covered in A6.

**Check the session's own model before starting (all projects, no exceptions).** The table binds the work, not just the helpers. If the session is running below the top tier, it does not plan, weigh options, design, or draft questions for the user itself: it hands that to one top-tier agent at High effort, or asks the user to switch the model, then relays the result. Writing a document that makes design choices (a standard, a specification, a plan) is Phase 2, not Phase 3. If the session is running on the top tier, it hands building to fast-tier agents. Name the model on every agent started.

1. **Choosing Sonnet or Haiku:** pick whichever suits the job. Use Haiku for simple, mechanical work and Sonnet when the work needs judgement.
2. **Planning agents run one after another, not at the same time.** Reason: as of November 2026, Opus 5.5 is cheaper than the premium Fable model and at least as effective.
3. **Implementation always uses the fast tier, even when the work is complex.** Complexity is dealt with in Phase 2. The plan must break complex work into steps the fast tier can carry out, right first time. Each plan names which tier does which step.
4. **Effort settings replace "think harder" prompts.** Don't use instructions like "ultrathink" or "think carefully". Set the effort level shown above instead.
   - "Effort" means the platform's own reasoning-level setting: effort in Claude, reasoning effort in Codex, and the nearest equivalent elsewhere.
   - If a platform has no such setting, say so in the task brief and make up for it with a more detailed brief.
5. **On other AI tools:** use that tool's equivalent.
   - Phases 1 and 3: its faster, cheaper model at medium reasoning effort.
   - Phase 2: its normal top model (its main flagship reasoning model, **not** a premium tier) at high effort.
   - Local models (for example through Ollama): the cheapest suitable model for building.
   - If a model has no effort setting, use its default.
   - The rule is about tiers and effort levels, not particular model names.
6. **Premium models need the user's explicit consent.**
   - **What counts as premium:** any model or mode priced above the platform's normal top-tier model. Examples:
     - Claude Fable and Mythos;
     - the equivalent premium tiers on Codex/OpenAI, Gemini, Grok and any other paid cloud AI service (often labelled "Pro", "Ultra", "Heavy" or "Deep Think");
     - premium-priced modes, such as "fast" or "priority" modes;
     - effort settings above the levels in the table (for example "max").
   - Premium models may be available, but **never use one without explicit consent.**
   - **Ask with a Claude Question** saying which model, for which task, why the normal tiers aren't enough, and the likely extra cost if known.
   - **Consent covers one task only.** When that task is finished, switch back to the normal tiers.
   - **Never pick a premium model** as a fallback (A10) or as the reviewer (A6) without consent.
   - **Local models** with no usage cost (for example, models run through Ollama) are exempt.
7. **Helper agents: no more than 3 running at the same time,** and only for pieces of work that don't depend on each other. Don't start helpers for work you can do directly in a few steps. Planning helpers always run one at a time (A5.2).
8. **Keep context and retries limited.** Give each step only the context it needs. Set a retry limit in the plan; if something keeps failing, stop and report it instead of retrying again and again.
9. **Use the tool's workflow and plugin features** (including `dev-team-plugins`) to plan and carry out the work where they help.

## A6. Cross-LLM code review

1. **All code is reviewed by a different AI tool from the one that wrote it.** Default pairing: work done in Claude Code is reviewed by Codex, and work done in Codex is reviewed by Claude Code. `dev-team-plugins` can be used to run this.
2. **The reviewer reads and checks against every standard that applies** (Part B).
3. **Reviews use the top tier at High effort:** Opus, or the other tool's normal top model.
   - Never use a weaker model than the one that built the work.
   - Never use a premium model without consent (A5.6).
   - A local model (for example through Ollama) is never the only reviewer of risky work.
4. **The review loop:** review → fix every **serious** issue (data loss, security, broken or wrong behaviour a user would meet, a broken build) → re-check **only the fixes**. A round is clean when no serious issue remains. Smaller findings and unlikely edge cases become tracker issues; they don't start another round.
5. **Limit: 3 rounds.** If serious issues remain after the 3rd review, stop. Say why it isn't converging, propose a smaller scope or simpler design, and ask the user how to proceed (Claude Questions).
6. **Fixes follow Phase 3 rules** (A5).

## A7. Branches

### A7.1 Standard branches (every repo)

Make sure these four branches exist (A3.6). Create any that are missing, **in this order**, each from the first branch in its list that exists:

| Branch | Create from |
|---|---|
| `release-candidate` | `main` |
| `beta` | `release-candidate`, otherwise `main` |
| `alpha` | `beta`, otherwise `release-candidate`, otherwise `main` |

`main` must be the repo's default branch.

### A7.2 Branch protection

1. **All four protected branches** (`main`, `release-candidate`, `beta`, `alpha`) are protected from deletion.
2. **`main` is protected from direct pushes.** The only exception is a force-push by the repo owner, and only after explicit approval for that specific push.
3. **What AI tools may do:** never push or force-push to `main`. If a force-push to `main` ever seems necessary, stop and ask the user with a Claude Question that explains why. Go ahead only after an explicit "yes" for that one push.
4. **Automated checks must pass** before anything merges into a protected branch (B11).
5. **Set this up using GitHub's branch protection or rulesets.** If GitHub won't allow it for a repo (for example, some protection features need a paid plan on private repos), report it under **Blocked on me**.

### A7.3 One work-in-progress branch (no PR stacking)

1. **All work goes onto one WIP branch** that will later be merged into `alpha`.
   - If there is no WIP branch, create one from `alpha` and record its name in the handoff document.
   - If there is more than one, ask the user whether to consolidate them (task C5).
2. **Don't create multiple PRs.** Stacked PRs risk merge clashes. Don't open PRs as you go. One PR from the WIP branch into `alpha` is created later, when the user asks for it (task C10).
3. **Moving work up through the protected branches** (`alpha` → `beta` → `release-candidate` → `main`) follows B12 and task C10.

### A7.4 Deleting branches

1. Never delete a protected branch.
2. Before deleting any other branch, confirm that all its commits already exist in another branch or on GitHub, and get the user's approval for the exact list (A2.7). The user asking for a task that deletes branches (C1 run by hand, C5) counts as that approval, once the exact list has been shown.

## A8. After each task (what "done" means)

A task is only done when **all** of these are complete:

1. The code meets every standard that applies (Part B), its tests are written and passing (B2), and it has passed cross-LLM review (A6).
2. The work is committed (using the commit format in B12) and pushed to the WIP branch. This is a standing approval (A2.6).
3. The "Unreleased" section of the changelog is updated (B12).
4. Each related GitHub issue has been updated individually for this task. Every deferral and open decision is recorded as an issue (A9.6).
5. Any documentation the change made untrue has been corrected (A9.7).
6. The handoff document and the other project documents are current (A9).
7. The memory & context folders point to the current project documents (A9.5).
8. The progress table is updated (A4).

## A9. Handoff and project documents (one source of truth)

**One source of truth per job, kept current at every stage, usable by any AI tool** (owner decision D-214, 17 November 2026).

1. **One handoff document per project.** Never one per tool.
   - **Where:** outside any AI tool's own folder, normally `docs/HANDOFF.md`. If a project's handoff is currently in a tool's folder (for example `.claude/handoff.md`), move it there and leave a one-line pointer behind.
   - **What:** current state only, about one screen, overwritten at each update. It says where the work is (branch and HEAD commit), what's in progress, what's next, and what is waiting on the user. It also names the WIP branch, the main LLM and the standards that apply to the project (A3.4).
2. **A small set of project documents, each doing one job:**
   - **Goals:** what the project is for, and what "done" means.
   - **Requirements and prerequisites:** what must be true or in place before it can be built, installed or used.
   - **Plans:** the order of the work, naming which model tier does which step (A5.3). Each plan ends with a closing line once its work has landed.
3. **Written so any AI tool can pick the project up cold** from the files alone: plain English, no reliance on any one tool's memory, and every pointer a file path, issue number or commit hash.
4. **Kept current as the work happens,** at every landing and every change of state, not in a sweep afterwards.
5. **Tool folders hold pointers, not copies.** Each AI tool's memory & context folder points to these documents and never holds its own copy of them.
6. **The repository's tracker is the source of truth for what is and isn't done.**
   - Where a repository exists (GitHub, GitLab or any other), its issues and its plans (milestones, projects or boards, or the platform's equivalent) are kept fully up to date as the work goes, so work can continue from any machine.
   - Record every deferral and open decision as an issue, in the same action that decides it.
   - **Record every decision the owner makes on the GitHub issue(s) it belongs to, in the same sitting** (decision number, the answer in plain words, what it rules out, and the commit once built). Do this for every decision, not only deferrals, and also when the decision settles part of an issue that stays open. A decision with no related issue gets one. Set by the owner on 21 December 2026.
   - Close an issue only when it's done, mark it done, and link the commit.
7. **Documentation is part of the change.** A change isn't finished until every document it makes untrue is corrected: Markdown files in the repo, in-app help, guides and user documentation, and the repo's wiki where one is used.
8. **Web apps that offer an API** keep a published API description (OpenAPI/Swagger or the project's equivalent) in step with the code, with a browsable Swagger UI (or equivalent) for people who use the API.
   - That area may be restricted to API users. If it's public, that must be a stated choice, never an accident.
   - Where possible, an automated check confirms the description matches the code.
9. **Found something stale?** If a document, issue board or API description is out of date, fixing it is part of the task that found it.
10. **Can't use a repository feature** (for example a missing token permission, or no project board)? Say so plainly and report it under **Blocked on me**. Never pretend it's being maintained.

## A10. Running out of credits, and switching AI tools

1. **A started task stays with the same AI tool, model and session.** Never switch tools in the middle of a task.
2. **If the tool runs out of tokens or credits, or becomes unavailable, mid-task:** pause, then resume that same session when it's available again, for up to 12 hours. Never start a fresh session in place of resuming.
3. **After 12 hours,** stop the task and ask the user how to proceed.
4. **Between tasks,** a new task may go to another suitable AI tool, but only after a safe handoff. The handoff document (A9.1) must record the state, the branch and HEAD commit, the changes so far, the checks completed, the remaining work, and the agreed point where the new tool starts.
5. **Other tools use normal tiers only.** Never switch to a premium model without consent (A5.6).
6. **Don't guess how much quota is left** from subscription or plan names.
7. **Switch back to the main LLM at the next task boundary** once it's available again. The main LLM then does a full review of everything done by other tools in the meantime. Cross-LLM review (A6) catches differences in approach, but this full review is still required.
8. **Don't depend on specific tools.** This rule works with any combination of AI tools.

## A11. Quality checks: when they run

The standards (Part B) are followed while writing code (GIRFT). These checks confirm it:

| Check | What it covers | When it runs |
|---|---|---|
| **Automated checks** | B11 | Automatically on every push and every PR |
| **Comments review** | B1 | At the end of every queue, before the final push and before any PR |
| **Standards check** | B2 testing, B3 web, B4 security, B5 privacy, B6 accessibility, B14 licences | At the end of every queue (before the final push and before any PR), and before each release or deploy |
| **Polish check** | C6 | Before each PR into `alpha`; before each release or deploy; at the end of every work session (before the final handoff update); and weekly |
| **Rules audit** | C7 on this rule set | Every quarter (A13.5) |

1. **Fix what the checks find** (following A5 and A6), then push. List anything that can't be fixed under **Found** or **Blocked on me**.
2. **Scheduled checks (weekly, quarterly):** if the AI tool supports scheduled tasks, schedule them. Otherwise, run them in the first session of the week (or quarter) and note the date in the handoff document.
3. **Skip checks that don't apply** to the project (A3.4) and list which ones were skipped.

## A12. Local disk cleanup (list first, delete only after approval)

Development work leaves behind rebuildable files (build outputs and caches) that can take up a lot of disk space for no benefit.

**Where files belong on the workstation:** valuable outputs go in the central Releases folder, rebuildable files in Cache or Staging, and source code in Source Code. The local build pipeline sets separate output and cache locations for Swift, Cargo and Xcode.

1. **When a cleanup proposal is prepared:**
   - at the end of every work session, before the final handoff update;
   - weekly, alongside the weekly polish check (same scheduling approach as A11.2);
   - whenever free disk space on the machine drops below 20%.
2. **List first, delete only after approval.**
   - Prepare the exact list of candidates from C9's safe list, showing for each one its location, its size and why it can be rebuilt.
   - Put the proposal under **Blocked on me**. Other queued work carries on while it waits.
   - Delete only the items the user approves, then report what was removed and how much space was freed.
3. **Never propose** anything on C9's "never delete" list. That includes model weights, release files, anything in the central Releases folder, and `build/release/`. If something large looks rebuildable but isn't on the safe list, mention it under **Found** instead.
4. **Leave anything in use alone.** Skip any project that is currently building, testing or running. Never move a build or cache that is in use, and never break an existing link.
5. **Permissions:** if the AI tool needs the user to grant permission to delete files on this machine, request it.

The full procedure is task C9.

## A13. Keeping these rules up to date

1. **Version numbers** follow the same scheme as releases (B12): **major** when a rule is removed or its meaning changes, **minor** when a rule is added, and **patch** for wording-only changes. Every change updates the version at the top of this file and adds an entry to the changelog in `README.md`.
2. **Only the user changes the rules.** AI tools change this rule set only when the user asks, or approves a recommendation from C7. Never change it on your own initiative.
3. **One master copy.** `README.md` names the master copy. All other copies (device-level, in each repo, and in `dev-team-plugins` once the rules are built into it) must match it.
   - At the start of each session (A3.2), compare the project's copy with the master.
   - If the project's copy is **older**, update it from the master, commit it to the WIP branch and note it under **Changed**.
   - If the project's copy is **newer** or has been edited, don't overwrite it. Report it under **Blocked on me**.
   - If the master copy can't be reached (for example in a cloud session), mark the check **NOT RUN**.
4. **Keep copies in the same layout** (the same file names and folders), so references between files keep working everywhere.
5. **Audit regularly.** Run C7 on this rule set every quarter, and whenever a new generation of AI models is adopted.
6. **Adding the rules to a repo that doesn't have them yet.** If, at the start of a session (A3.2), the repo has no `.llm-rules/` copy and isn't excluded (below), add one in that session:
   1. Copy the master folder into the repo as `.llm-rules/`, keeping the same layout.
   2. Add a pointer to the repo's instruction files, creating `CLAUDE.md` and `AGENTS.md` if they don't exist:
      - **`CLAUDE.md`:** `@.llm-rules/00-core-rules.md`
      - **`AGENTS.md`**, and `QWEN.md` or `GEMINI.md` if present: `At the start of every session, read and follow .llm-rules/00-core-rules.md.`
   3. Leave the files' existing content as it is. If any of it conflicts with these rules, report it under **Blocked on me** (see "Scope").
   4. Once the branch checks are done (A3.6), commit it to the WIP branch as `chore(rules): add LLM Standing Rules vX.Y.Z`, and note it under **Changed**.
   - **Excluded:** forks of other people's projects, the `SVNarchive_*` repos, `MWlink` and `webSIGNula.com`, unless the user asks.
   - If the master copy can't be reached (for example in a cloud session), mark this **NOT RUN**.

## A14. Protecting local work

1. **Preserve** uncommitted and untracked work, local-only commits, git's own data, and active worktrees.
2. **Prefer an isolated git worktree** for new work.
3. **Never reset, stash, clean, prune worktrees, expire snapshots, remove models or delete caches** without an exact, reviewed list and the user's explicit approval (A2.7).
4. **A missing worktree folder is not proof** that it's safe to prune.
5. **Never move a build or cache that is in use,** and never break an existing link.
6. **If a rebase or merge hits conflicts,** stop and ask rather than choosing one side.

## A15. Workstation build runtime

**Applies to:** projects under `~/Projects/Coding & Development/Source Code`, and the isolated workstation pilot.

1. **Use the installed workstation runtime** at `~/Projects/Coding & Development/Build Infrastructure/Config/dev-team-runtime` for local builds and tests of trusted projects.
2. **Its entry points:**
   - `workstation.py list`: lists the projects;
   - `workstation.py plan PROJECT`: shows what would happen, without building;
   - `workstation.py run PROJECT`: actually runs the build and tests (an explicit action).
3. **Review the project's source and the phase first,** before using `run`.
4. **Know its limits.** It copies the sources and keeps outputs and settings separate, using central staging, but it is not an operating-system sandbox. Trusted project scripts still run with the user's own permissions.
5. **Project rules and acceptance tests still apply.**

## A16. Apple notarisation (machine-wide, every AI tool)

Set by the owner on 2 December 2026, for every Apple app on this machine and every AI tool (Claude, Codex, Grok, Gemini, Antigravity, Ollama and any other).

1. **The Keychain profile for `xcrun notarytool` is named `MWBMPartners-Notary`.** It is stored in the owner's iCloud keychain (Keychain Access shows it as `com.apple.gke.notary.tool.saved-creds.MWBMPartners-Notary`). The team ID is `Y5XK559SV9` (MWBM Partners LTD, Developer ID Application). Use `--keychain-profile MWBMPartners-Notary` for every notarisation task, and let a project override it only through an environment variable such as `MEEDYA_NOTARY_PROFILE`.
2. **Never read, print, copy, store or ask for the password or any other credential.** The name and the team ID are not secrets and may be written in project files. If the profile is missing or rejected (`xcrun notarytool history --keychain-profile MWBMPartners-Notary` is the only test), say so plainly and ask the owner to re-run `xcrun notarytool store-credentials MWBMPartners-Notary --apple-id <their Apple ID> --team-id Y5XK559SV9` themselves; never type their password for them.
3. **Notarise automatically in release builds,** with the hardened runtime and a secure timestamp on the app and everything nested in it. Submit with `--wait`, staple the app, check it with `spctl --assess --type execute -vv`, and re-create the archive from the stapled app. If the profile is not configured, build anyway and say clearly "NOT NOTARISED" in the build notes.
4. **Uploading, tagging and publishing still need the owner's approval.** Notarising submits the built app to Apple only; it does not publish anything.

## A17. macOS releases: a notarised DMG, and nothing else (machine-wide, every AI tool)

Set by the owner on 3 December 2026, for every macOS app on this machine and every AI tool (Claude, Codex, Grok, Gemini, Antigravity, Ollama and any other). It extends A16.

1. **A macOS app is distributed as a DMG** (a disk image the user opens and drags the app from), as MeedyaDL does. **The DMG and the app inside it must BOTH be Developer ID signed, notarised and stapled.** Build the DMG from the already stapled app, sign the DMG, submit it with `notarytool --wait`, staple it, and check it with `spctl --assess --type open --context context:primary-signature -vv` ("Notarized Developer ID"). Then mount it read-only and check the app inside it (`codesign --verify --deep --strict`, `spctl --assess --type execute -vv`, `stapler validate`, version and build ID). A DMG whose notarisation did not succeed is marked "NOT NOTARISED" and is never published.
2. **The files published with a release are the DMG and its `.sha256` checksum file, and nothing else.** Do not publish a ZIP of the app (unless a project needs one for its own updater, and records that), and **do not publish the notarisation record or log text.** The notarisation status goes in the release notes in one sentence; the record stays on the build machine.
3. **Name the DMG** `<App>-<version>-build<N>-macOS-<arch>.dmg`. Use the same version in the bundle, the tag and the release notes.
4. **A16.4 still applies to every project that has not decided otherwise:** uploading, tagging and publishing need the owner's approval. A project's own decision register may allow more (MeedyaMuxer, D-134: notarised builds are published automatically as GitHub pre-releases).

---

## A18. Build numbers count up for ever (machine-wide, every AI tool)

Set by the owner on 7 December 2026, for every app and every repository on this machine and every AI tool (Claude, Codex, Ollama, OpenCode and any other). It was checked against MeedyaDL, whose release workflow (`.github/workflows/alpha-release.yml`) already says its counter "never resets across base-version bumps".

1. **The build number is one counter that only goes up.** It is never reset when the major, minor or patch version changes: build 72 of 0.24.0 is followed by build 73, even if the next version is 0.25.0. Version and build number are two separate things (for example `v0.24.0` and `build 72`).
2. **It is the same number everywhere:** the app's own build number (`CFBundleVersion` on macOS, or the platform's equivalent), the release tag, the DMG or installer name, the release notes and the number the app shows to the user. An app does not show a date-time or any other made-up identifier in place of it; a build time may be kept in logs and support text.
3. **Why:** an update checker such as Sparkle compares build numbers across versions, so a reset would make a new release look older and no update would be offered. A counter that never resets also keeps every tag, file name and bug report unambiguous.
4. **If a project ever wants a reset,** the new number must carry the version (for example `0.24.0.1`) so it still sorts above earlier builds, and the owner must decide it; record it in that project's decision register as a new decision that supersedes the project's record of this rule.
5. **Each project records it** in its own decision register (MeedyaMuxer: D-225, D-224).

## A19. One update pull request per target branch (machine-wide, every AI tool)

Set by the owner on 14 December 2026, for every repository on this machine and every AI tool.

1. **When GitHub's security features or Dependabot (or any similar tool) update dependencies, open ONE pull request for each target branch, holding every update for that branch.** Do not open one pull request per dependency or per alert.
2. **Why:** several update pull requests aimed at the same branch race each other to merge, causing clashes and repeated rebuilds.
3. **Set the tool up to do this** (in Dependabot, one group that matches everything, for version updates and for security updates, per target branch). The same applies to fixes made by hand or by an AI tool, and to any copying of fixes between branches.
4. **Where the tool cannot combine them,** say so plainly and combine them by hand before merging.

## A20. Directory layout for every web-based product (machine-wide, every AI tool)

Set by the owner on 16 December 2026, for every web-based product on this machine and every AI tool. iHymns is the reference example.

1. **`public_html/` is the only publicly accessible folder.** It is the domain's web root on the server, and it is called `public_html` in the repository, on the server and inside any zip or package handed to somebody to install. Do not ship it under another name.
2. **Everything that should not be fetched by a browser lives beside `public_html/`, outside it, never inside it:** application code, includes, libraries, vendor code, SQL and schema files, config, credentials and keys, backups, logs and private uploads. Code reaches these by file path (`include`, `require` or a direct read), never by URL. Only front controllers and the assets a browser genuinely needs go in `public_html/`.

```
<site folder>/
├── public_html/     PUBLIC: the domain's web root
├── _core/ ...       PRIVATE: code, includes, libraries
├── _sql/            PRIVATE: schema and migrations
└── _auth_keys/ ...  PRIVATE: credentials; server-side only, never in git
```

3. **Deployment and packaging keep that shape.** A deploy syncs `public_html/` to the domain's web root and the private folders to beside it, and never deletes or overwrites server-owned data (credentials, uploads, backups). A package unpacks into the same shape.
4. **Install instructions show the layout,** marking what is public and what is private, and say what the domain's web root must be set to. Some hosts default a domain's root to the folder above `public_html`, which would expose everything private.
5. **Where an automatic check can be written, write one** so the layout cannot drift (for example, a package check that refuses any other web-folder name). An existing product that differs is brought into line when it is next worked on; if it cannot be, record why in its decision register.

## A21. The owner's standing rules, carried over from the Claude copy (machine-wide, every AI tool)

These rules were kept only in `~/.claude/CLAUDE.md` until 18 December 2026, so Codex, Gemini and other tools never saw them. They are moved here word for word (one correction, marked in the decision-register rule) so this file is the only copy. Where a rule overlaps an earlier rule in this file (for example the model tiers in A5, or A2.3), follow both; if they truly clash, report it under **Blocked on me**.

Write in plain everyday English. Report what was actually tested, the results,
failures and limits. Never describe an installed tool as a verified workflow.

**REPORT AT A COMMIT BOUNDARY, AND KEEP GOING IN THE SAME TURN.** Set by the
owner on 4 November 2026, after they had to say it more than once: *"as stated
previously report on those commit boundaries, but continue to run, dont stop!
ive stated this previously!"*

A commit is a place to **say what landed**, not a place to stop. A clean working
tree is not permission to end the turn — it is the cheapest moment to start the
next thing, because nothing is half-done.

**So: commit, say in a few lines what landed and what is next, and in the SAME
turn make the next tool call.** Never end a turn after a commit while queued work
remains. "Everything is committed and pushed" is a status line, not a
conclusion.

**Why this kept happening, named so it can be caught:** a commit boundary FEELS
like a finish. It is a natural narrative end, the tests are green and there is
something satisfying to report — so the report gets written as a closing
statement instead of an aside. The owner's cost is real: every such stop needs a
nudge, and the nudge is time they spend on work that was already decided.

The only reasons to end a turn are the ones that were always allowed: a question
only the owner can answer (ask it and carry on with everything not blocked), or
something genuinely destructive needing approval first.

**EVERY DECISION THE OWNER MAKES IS WRITTEN DOWN, AND THE RECORD IS SEARCHED
BEFORE ANY QUESTION IS ASKED.** Set by the owner on 4 November 2026: *"we need to
be firm about recording decisions and checking those records on this device"*.

**Every project keeps `docs/decisions/` — ONE FILE PER DECISION, plus a README
index — and records the decision on the relevant GitHub issue as well.** The
folder sits at the top of the repository, **outside any assistant's folder**,
because a record in `.claude/` is invisible to every other tool unless it is
copied, and copies are what caused the problem. `.claude/` and `.OpenAI/` carry
POINTERS, never copies.

Each file: the date, the question in plain words, the answer, what the answer
rules OUT, where it is implemented, and which earlier decision it supersedes.
**Never edit one** — a decision taken again is a NEW file naming the one it
supersedes, so a decision taken twice is VISIBLE rather than hidden.

**ADOPTING IT IN A REPOSITORY IS COPYING TWO FILES.** The starter is at
`~/Projects/Coding & Development/Build Infrastructure/Config/decisions-starter/`
— a README template and the shape check, with the worked example named. **Do the
BACKFILL in the repository's own context, never as a sweep across all of them:**
mining a project's decisions from outside it produces thin or wrong records,
which is worse than none, because a record nobody trusts does not get searched.
Adopt the structure when a repository is next worked on, and record only dates
you can actually support.

**MAINTENANCE IS PART OF THE RULE, not an extra.** Decisions drift: a record
stops matching the code, an instruction file starts restating a decision instead
of pointing at it, a superseded decision is still being followed. **Check the
register against the code and the instruction files at every documentation
sweep**, and realign what has drifted. An automated check can only test the
register's SHAPE — that rows are well formed, numbers never reused,
supersessions pointing both ways, the index complete, and the instruction files
pointing rather than restating. Whether a decision is still TRUE needs a person.

**Search it before raising any question.** If a row covers the question, follow
it and say so. Do not ask again.

**A re-ask is legitimate only when a MEASURED fact makes the recorded answer
unworkable** — and then the question must quote the row, state the fact, and ask
whether the decision still stands. "I think there might be a problem" is not a
measured fact.

**Why, with the instance that set it.** On 3-4 November 2026 the same decision —
whether to require tests before a change reaches the `alpha` branch — was put to
the owner **three times** and answered three different ways: "fix the two jobs
first", then "leave alpha and beta unguarded for now", then "set the version at
release time instead". The second ask was defensible, because a measured fact
had unseated the first answer. The third was the owner's own prompt. But three
answers now exist for one question, and the owner's words for the cost are the
reason this rule is here: it *"delays development and release readiness but also
risks convoluted/fragmented code"*.

**The structural cause, which is what the register fixes.** Decisions WERE being
recorded — in the project's instruction file, in several memory files, in the
handoff, and in issue comments. Four places, none of them complete, and nothing
to search. Scattered records read as no record.

**Where a decision must end up**, every time, in the same sitting:
the register first, which is the repository's `docs/decisions/` folder (one file
per decision, plus its README index); then the issue it belongs to; then the
project instructions if it changes a standing rule; then memory. **The issue step is never skipped:** every decision is written on each GitHub issue it relates to (a comment naming the decision number, the answer in plain words, what it rules out and the commit that builds it), in the same sitting as the register entry (owner, 21 December 2026). The register is
the one that must never be skipped, because it is the one that gets searched.
`.claude/` and `.OpenAI/` carry pointers to it, never copies. (Corrected on
18 December 2026: the Claude copy of this rule also said `.claude/DECISIONS.md`
first, which contradicted the sentence above that the register sits outside any
assistant's folder.)

**A QUESTION PUT TO THE OWNER MUST DEFINE EVERY TERM IT USES.** Set by the owner
on 3 November 2026, after being asked whether "a loan's counterparty" was the
person the loan was about, and answering: *"your description isn't written
plainly enough. What exactly is a 'counterparty'?"*

The plain-English rule already covers replies, comments, commit messages and
anything an end user reads. This says it binds **questions** hardest of all, and
why: a question is the one place the owner has to make a decision from nothing
but my words. If a term in it is unexplained, the answer is either a guess or a
request to explain, and both waste a round.

So, in any question:

- **Use the word a person would use.** "The person or organisation something is
  lent to" beats "counterparty". Where a technical term is genuinely the
  clearest thing — a file name, a column name, a standard — use it and say in
  ordinary words what it is and why it matters.
- **Never let a column or table name carry the meaning.** `counterpartyUserID`
  may be what the code calls it; the question has to say what it HOLDS.
- **Say what each option would actually do to somebody**, not what it does to
  the code. "A member's telephone number stays on their own loan for ever" is
  the decision; "it remains in ACTOR_COLUMNS" is not.
- **If a term cannot be explained in a short phrase, the question is too big.**
  Split it, or explain the thing first and ask afterwards.

The test to apply before sending: *could somebody who has never seen this
codebase answer it?* If not, it is not ready.

For projects under `~/Projects/Coding & Development/Source Code` and the isolated
workstation pilot, apply these workstation requirements. Other projects retain
their own policies; the communication and credential rules remain general defaults.

Before substantial changes, read the repository's AGENTS.md, CLAUDE.md,
.claude/CLAUDE.md, current handoff/plan and any applicable nested instructions.
Preserve project architecture, branch conventions and decision gates. The explicit owner-approval gates below take precedence over older automatic
push/cleanup rules; other project-specific rules remain in force. Surface any
remaining real conflict to the owner; do not silently rewrite a conflicting rule or decide an open product question.

Preserve uncommitted/untracked work, local-only commits, Git metadata and active
worktrees. Prefer an isolated worktree for new work. Do not reset, stash, clean,
prune, expire snapshots, remove models or delete caches without exact reviewed
candidates and explicit owner approval. A missing worktree path is not proof of
safe pruning. Do not move an in-use build/cache or break an existing link.

**ASK WELL, AND DESIGN FOR REAL USERS, ON EVERY LLM PLATFORM.** Set by the owner on 30 November 2026, after many rounds of small,
repeated questions: they "caused confusion and may have caused some contra[di]cting responses"; "we need to do this much more
smartly now and in future"; "think of our philosophy of flexibility, GIRFT AND 'sensible'/realistic, user friendly behaviour".
(1) Think first, ask once: finish analysis and reviews, then ask in one set. (2) Settle what the owner's principles already
settle (never lose the only good copy; when unsure change nothing or keep both and report; preferences become settings with
the safe default), record it as applied from the principles, and list it briefly. (3) Ask only where principles clash or users
would notice a real trade-off. (4) Check each question against earlier answers; give background, effect of each option and a
recommendation; do not reopen a topic without a tested fact. (5) Fewer messages: when something needs the owner or a
milestone lands. (6) Do not hold finished work behind an open specification: one review, then freeze; only serious faults
change it, the rest become issues. (7) Every design choice is right first time, flexible, and sensible and user-friendly; say
so plainly, simply and in detail, when a decision looks wrong. Full wording: LLM Standing Rules core rules, A2.3 and the
guiding principle.

STOP RULES (no endless loops or overthinking): decide once and build. Analysis and planning get one pass, plus one check where
the work is risky. A review "comes back clean" when no SERIOUS problem remains (data loss, security, broken or wrong behaviour a
user would meet, a broken build). Fix those, then re-check only the fixes. Smaller findings and unlikely edge cases become tracker
issues and do not start another round. Stop as soon as the work is good enough to meet the request; if a third round still finds
serious problems, say so, explain why it is not converging, and change the approach (smaller scope or simpler design).
Set by the owner on 30 November 2026: "we need to minimise this unneccessary 'never-ending' overthinking in future".

**FOLLOW THE TIERS FOR THE SESSION ITSELF, ON EVERY PROJECT AND PLATFORM.** Restated by the owner on 30 November 2026 after the
rule was broken: "planning and analysis should be done using Opus, building/implementation should be done using Sonnet or Haiku",
"please ENSURE you FOLLOW these already clearly defined rules!", "in this and ALL other dev on this device!". Check the session's
model before starting. Below the top tier (for Claude: not Opus), do not plan, weigh options, design or draft questions for the
owner yourself: give it to one top-tier agent at High effort, or ask the owner to switch model. Design documents, standards,
specifications and plans are planning. On the top tier, give building to Sonnet or Haiku (other platforms: their equivalents) at
Medium effort. Reviews stay on the top tier. Name the model on every agent.

**ALWAYS COMMIT AND PUSH FINISHED WORK.** Set by the owner on 30 November 2026:
*"Always push and commit finished work. this helps minimise loss of work as the
work is also "backed up" on remote git(hub) repo."* It is standing approval, in
every project, to commit each finished piece of work and push it to a **working
branch**, without asking each time. It does not cover the protected or release
branches (`main`, `alpha`, `beta`, `release-candidate` or their equivalents):
nothing is pushed to those directly, and a force-push is never covered. Work
that has not been independently reviewed is still pushed, and its commit message
says it is not yet reviewed.

The owner reserves PRs, merges, tags, release uploads/publication, repository
visibility, billing and destructive cleanup for explicit approval. An older
repository instruction to publish after every task does not supply that
approval. Prepare local review artifacts and stop at that boundary.
Do not expose secrets in commands, prompts, logs or reports, bypass native agent
sandboxes, register an unsafe self-hosted runner, or invent provider/account access.

Use the installed workstation runtime at
`~/Projects/Coding & Development/Build Infrastructure/Config/dev-team-runtime`.
Its `workstation.py list`, `plan PROJECT`, and `run PROJECT` entry points provide
trusted-project local build/test commands using isolated copies and central
staging. `run` is explicit execution; `plan` does not build. Review the source and
phase first. This copies sources and isolates output/environment; it is not an OS
sandbox. Trusted project scripts still run with the user’s permissions. Existing
project rules and acceptance tests still apply.

Use task-appropriate provider/model tiers, bounded context, bounded retries and
independent review. A started task stays with the same provider/model/session.
If quota is exhausted, pause and resume that session for at most 12 hours; never
switch mid-task. At 12 hours, stop the task and ask the owner how to proceed. A safe handoff records state, branch/HEAD, diff, completed checks,
remaining work and an agreed boundary before a new task is started. Do not infer
quota balances from subscription names or substitute a fresh session for resume.
A successful provider turn is not acceptance: run meaningful tests and obtain an
independent review before calling the change verified.

Give each record one job, and never let something not-done live only in prose.
The issue tracker is the record of what is and is not done, and of every
deferral and open decision. A handoff holds where the work is right now and is
overwritten rather than appended: current state, roughly one screen, no history.
A changelog is what shipped. Developer notes are the lessons worth keeping. A
plan is point-in-time thinking, so when its work lands give it one terminal line
(shipped in a named commit, superseded by a named thing, abandoned for a stated
reason, or simply historical) and move it to a history folder; do not maintain
plans as the work changes, because that is ongoing cost on documents nobody
reads. The rule that makes this work: anything deferred, undecided or moved to
later gets a tracker issue in the same action that decides it. If it is not
worth an issue it is not worth recording, because nothing checks prose. Never
cite another document by line number — cite issue numbers and commit hashes,
which do not move. Closing an issue is two actions: close it and also mark it
done with a label, because a close that is silently refused otherwise leaves
finished work reading as outstanding. And never write that a setting, guard or
deny rule is in force without opening the file and checking; a record saying
"done and proved" is not evidence, and three such guards were found missing on
30 October 2026.

Keep valuable artifacts in central Releases, reproducible files in Cache or
Staging, and source in Source Code. The local pipeline sets separate Swift/Cargo/Xcode output and cache paths. Cleanup proposals remain dry-run. Model weights and release
artifacts are not disposable caches. Local iCloud restore is not off-device cloud
verification; Time Machine eligibility is not proof of a completed backup.
Backtick every identifier in hand-written SQL — table and column names alike,
in every project. A database reserves words, it ignores capitals when matching
them, and the reserved set GROWS between versions and differs between engines:
MySQL 8.4 added QUALIFY and TABLESAMPLE to MySQL 8.0's set, and MariaDB's set is
different again. A bare identifier that is a reserved word does not parse, so
the query never runs — and no linter sees it, because the SQL is a string. That
has already cost this owner a live fault: a column called `fullText` is the
reserved word `FULLTEXT`, and the statement saving a transcript threw after an
outside provider had been called and charged.

Backticking needs no version check, no engine check and no lookup, which is why
it beats the alternatives. **Do not rewrite SQL at run time to add quoting** —
that means parsing SQL in application code, and a parser bug corrupts queries
silently, which is far worse than the fault being fixed. **And do not build a
reserved-word list from a hosting company's documentation**: DreamHost's upgrade
e-mail and its own help page both named MANUAL and PARALLEL as newly reserved in
MySQL 8.4, and both are wrong — the server's `INFORMATION_SCHEMA.KEYWORDS` says
RESERVED = 0 for each, and they work unquoted. When a host and the database
disagree about the database, ask the database: `SELECT WORD FROM
INFORMATION_SCHEMA.KEYWORDS WHERE RESERVED = 1`, which works on MySQL.

MariaDB is the sharper case, and it was checked rather than assumed. It HAS
`INFORMATION_SCHEMA.KEYWORDS` — 699 rows on 11.4.13 — but with a `WORD` column
ONLY and no `RESERVED` flag, and **membership does not mean reserved**:
`FULLTEXT`, `STATUS` and `WINDOW` are all listed, yet a bare `FULLTEXT` fails
while `STATUS` and `WINDOW` work. Its only other candidate,
`INFORMATION_SCHEMA.SQL_FUNCTIONS`, is functions. So MariaDB cannot answer "is
this reserved?" at all, and code that treated membership as the answer would be
wrong in the cry-wolf direction. Another reason to quote rather than
to look up.

The rule binds NEW and CHANGED SQL. Converting an existing codebase wholesale is
usually the wrong call and should be measured before anybody promises it: in
WebMS-Intra it would be 3,259 table references across 498 files, which cannot be
automated safely for the same reason run-time rewriting cannot. Existing code is
protected instead by a check that fails when an identifier IS a reserved word or
is referenced bare — targeted at the few that matter rather than churning
thousands of lines that are already correct.


**CHECKS AND REVIEWS BY CLAUDE ALWAYS RUN ON OPUS.** Set by the owner on 15 November
2026: *"if carrying out any checks and reviews using Claude, do so using Opus,
regardless of the otherwise set model"*, as a standing rule for every project on this
machine. Building may use a cheaper tier (Sonnet, Haiku); an independent check, review,
red-team pass or verification by a Claude agent never does, even when the session's own
model is something else. Name the model in the brief if the agent type does not fix it
(`dev-team:opus-builder` is Opus). It sits beside the rule that verification is never
done by a weaker model than the build, and does not replace the other service's review
(Codex) where a project requires one. Each project records it in its own decision
register (WebMS-Intra: D-186).


**MODEL TIERS, ON EVERY LLM SYSTEM.** Set by the owner on 16 November 2026, for every project on this machine: plan and
design with the strongest tier (Opus); build with a cheaper tier (Haiku for mechanical edits, Sonnet for ordinary
building), being efficient with tokens and credit; checks and reviews stay on the strongest tier (see the Opus rule
above). Other systems follow the same shape: Codex (strongest model plans and reviews, a cheaper one builds) and local
models such as Ollama (cheapest suitable model builds; never the only reviewer of risky work). The rule is about
tiers, not model names. WebMS-Intra records it as D-202.

**STAGE, MODEL TIER AND EFFORT, ON EVERY LLM SYSTEM.** Set by the owner on 18 November 2026, for every project on this
machine and every platform (Claude, Codex, Ollama, Kimi, Grok, Gemini and any other). It adds an EFFORT level to the model-tier
rule above. (1) Gathering information (fetching, listing, diffing, reading code to find facts): Sonnet or Haiku tier, MEDIUM
effort, reporting facts only. (2) Deep analysis and planning: Opus tier, HIGH effort, one agent at a time. (3) Implementation:
Sonnet or Haiku tier, MEDIUM effort. Checks and reviews stay on Opus, never a weaker model than the build. "Effort" means
the platform's own reasoning-level setting (Claude: effort; Codex: reasoning effort; others: the nearest equivalent); where a
platform has none, say so in the task brief and compensate with the brief's detail. The rule is about tiers and levels, not
model names. Recorded in MeedyaDL docs/decisions/D-001-stage-model-tier-and-effort.md (issue #1453).


**ONE SOURCE OF TRUTH PER JOB, KEPT CURRENT AT EVERY STAGE, USABLE BY ANY LLM PLATFORM.** Set by the owner on 17 November 2026
(WebMS-Intra D-214), for every project on this machine and every platform that works on it (Claude, Codex, Ollama and any
other). It extends and, where it differs, replaces the older "one job per document" paragraph. Every project keeps:

1. **One handoff** (current state only, overwritten, about one screen: where the work is, branch and HEAD, what is in flight,
   what is next, what waits on the owner) **and a small set of project documents that each do one job**: **project goals**
   (what it is for and what "done" means), **requirements and prerequisites** (what must be true or in place before it can be
   built, installed or used), and **plans** (the order of the work, with a terminal line when a plan's work lands). Each is
   written so that a different model or platform can pick the project up cold from the files alone: plain English, no
   reliance on a particular tool's memory, every pointer a file path, issue number or commit hash. Keep them current AS THE
   WORK HAPPENS (at every landing and every change of a package's state), not in a sweep afterwards. They are the single
   point of tracking that makes switching models and platforms accurate and cheap, and they support orchestration: a plan
   names which tier does which step (D-202), and the handoff names the boundary a new session starts from. One handoff per
   project, never one per tool; a tool's own memory or instruction folder carries POINTERS to it, never a copy.
2. **A repository tracker that is the source of truth for what is and is not done.** Where a repository exists (Git, GitHub,
   GitLab or any other), its **issues** (and every deferral and open decision as an issue, in the same action that decides it)
   and its **plans** (milestones, projects or boards; the equivalent where a platform differs) are kept fully up to date as
   the work goes, so that work can continue from any machine or device and the tracker, not a chat or a local file, says the
   truth. Close an issue only when it is done, mark it done, and link the commit.
3. **Project documentation kept up to date as the work goes**, whatever form it takes: Markdown files in the repository, the
   in-app help, guides and user documentation, and a repository wiki where one is used. Documentation is part of the change,
   not a later task: a change is not finished until the documents it makes untrue are corrected.
4. **For a web application that offers an API, a published API description kept in step with the code** (OpenAPI / Swagger,
   or the project's equivalent), and a **browsable Swagger UI (or equivalent) area** so that people who use the API can see
   how to use it. That area may be restricted to API users only; where it is public that is a stated choice, never an
   accident. Keep the description and the viewer correct with every API change, and check the description against the code
   by an automatic check where one can be written.

If a document, issue board or description is found stale, fixing it is part of the task that found it. If a repository
feature cannot be used (a missing token scope, no project board), say so plainly and raise it to the owner; do not pretend it
is maintained.

**DEPENDENCY AND SECURITY UPDATES COME AS ONE GROUPED PULL REQUEST PER TARGET (machine-wide, every AI tool).** Set by the owner on 14 December 2026: *"when using GitHub Security or Dependabot to monitor, update and secure dependencies, single PRs should be created for all updates targetting a specific PR. this avoids/minimise risk of PR merge race conditions."* For every repository and every AI tool (Claude, Codex, Grok, Gemini, Ollama and any other): configure Dependabot (and any workflow or tool that proposes dependency or security updates) so that all updates for a branch arrive as ONE pull request, with all version updates grouped (major, minor and patch) and all security updates grouped (`groups` with `patterns: ["*"]`, `applies-to: version-updates` and `security-updates`). GitHub cannot group two ecosystems or two folders together, so the fewest possible is one pull request per ecosystem and folder; merge those one at a time, each after the last. A backport of a merged update opens one pull request per channel branch, never one per package. Nothing merges by itself and the owner approves each merge. A repository that cannot meet this records why in its own decision register. MeedyaMuxer records it as D-406.

---

## A22. Apple native apps: built on the owner's Mac, shipped by branch (machine-wide, every AI tool)

Set by the owner on 21 December 2026, for every Apple app on this machine (iPhone including dual-screen and foldable layouts, iPad, Mac, Apple TV, Apple Watch, Apple Vision, and any other Apple platform) and every AI tool. It builds on A16, A17 and A18.

1. **Apple builds are made locally.** Build, test, sign, notarise and upload from the owner's Mac, which has the Apple SDKs and Xcode. GitHub runs only checks that cannot run locally, and never the signing or the upload.
2. **Each branch goes to its own audience:**

   | Branch | Where it goes | Who can get it |
   |---|---|---|
   | `alpha` | TestFlight, internal | Only the specific Apple Developer accounts the owner adds by hand |
   | `beta` | TestFlight, external public group | Open to the public, with registration |
   | `release-candidate` | TestFlight, external public group | Open to the public, with registration |
   | `main` | The App Store | The general public |

   Never move a build to a wider audience than its branch allows. Adding testers and publishing to the public stay with the owner (A2.7).
3. **Store listing material is prepared with every release:** icons in every required size, screenshots for every required device size, and the store text (name, subtitle, description, keywords, what's new, privacy answers, review notes). Make it comply with Apple's current App Review Guidelines, so approval is as close to certain as can be made: nothing misleading, no references to other platforms or to unfinished features, no claims you cannot show, a working demo sign-in for the reviewer where sign-in exists, and the privacy answers matching what the app really does. Check the text and assets against the guidelines before presenting them, and list anything that cannot be checked.
4. **Every platform the app supports must be ready for TestFlight** before a release is called done, or the gap is recorded as an issue.
5. **Work in phases.** Commit after each phase and update the handoff document in the same step (A9), so nothing is lost.
6. **Tracker upkeep.** Issues, milestones and project boards are updated as the work goes, not afterwards (A9.6). If a repo has no project board, ask the owner whether to create one.

---

## Standards index (Part B)

Read the full file for every standard that applies before writing, changing or reviewing work it covers.

| ID | Standard | Applies to | In short | File |
|---|---|---|---|---|
| **B1** | Code comments | All code | Header with copyright line, block and line comments, links to official docs. Comments are stripped from browser files in production but kept in the repo. | `standards/B01-comments.md` |
| **B2** | Testing | All code | Tests for every new or changed behaviour, at least 80% of changed code covered, bug fixes start with a test that fails, and all tests pass before every push | `standards/B02-testing.md` |
| **B3** | Web standards | Web-based apps | Valid HTML and CSS, modern JavaScript, widely supported web features, "good" Core Web Vitals scores | `standards/B03-web.md` |
| **B4** | Security | All apps | OWASP ASVS 5.0 Level 2 (Level 3 for sign-in, payments or sensitive data), none of the OWASP Top 10:2025 risks, security headers graded A+, no secrets exposed anywhere | `standards/B04-security.md` |
| **B5** | Privacy & data protection | Anything handling personal data | UK and EU GDPR plus the laws of each region served; privacy by design, consent, minimum data, user rights, breach plan | `standards/B05-privacy.md` |
| **B6** | Accessibility | All apps | WCAG 2.2 AA minimum, AAA wherever achievable; keyboard and screen-reader tested | `standards/B06-accessibility.md` |
| **B7** | PHP | PHP code | Target PHP 8.5 and 8.6, compatible with 8.4; full-form style with no shorthand; built-in constants | `standards/B07-php.md` |
| **B8** | Databases | Database code | MySQL/MariaDB through MySQLi prepared statements; SQLite or SQL Server only on request | `standards/B08-databases.md` |
| **B9** | Swift & Apple platforms | Swift / Apple apps | Current and previous major OS versions by default (projects may support older ones); Swift 6 mode; linted; privacy manifest | `standards/B09-swift-apple.md` |
| **B10** | Rust | Rust code | Latest stable Rust, 2024 edition; `rustfmt`; `clippy` with no warnings; no undocumented `unsafe` | `standards/B10-rust.md` |
| **B11** | Automated checks (CI) | Every repo | GitHub Actions run all checks on every push and PR, and failures block merging | `standards/B11-automated-checks.md` |
| **B12** | Releases, versions & commits | Every repo | Semantic version numbers with branch tags (e.g. `1.4.0-beta.1`), Conventional Commits, Keep a Changelog, promotion path | `standards/B12-releases.md` |
| **B13** | Live data & deploy safety | Anything live | Live changes only with approval; live deploys only from `main` via Actions; numbered database migrations, verified backups, rollback plan | `standards/B13-live-safety.md` |
| **B14** | Third-party code & licences | Dependencies and copied code or assets | Approved licences only (ask about others); credit sources; third-party notices file | `standards/B14-licences.md` |
---

## Tasks index (Part C)

Every task follows all of Part A and every standard that applies (Part B). Read the task's file before starting it.

**Sources every task uses.** Use all of these together, and treat the code itself as the final word. Make no assumptions or inferences.

- the full current codebase;
- GitHub issues and plans (open and closed);
- the project documents: handoff, goals, requirements and prerequisites, and plans (A9);
- the project brief and project notes, wherever the project keeps them;
- the memory & context folders.

| ID | Task | When | File |
|---|---|---|---|
| **C1** | Re-align the local repo with GitHub | Start of every session in automatic mode (A3.5), or by hand when asked | `tasks/C01-realign-repo.md` |
| **C2** | GitHub issues and project state sweep | When asked | `tasks/C02-issues-sweep.md` |
| **C3** | Suggest new work | When asked | `tasks/C03-suggest-work.md` |
| **C4** | Thorough documentation update | When asked | `tasks/C04-documentation.md` |
| **C5** | Branch consolidation | When several WIP branches exist and the user agrees (A7.3) | `tasks/C05-branch-consolidation.md` |
| **C6** | Polish check ("doesn't look AI-generated") | On the A11 schedule, or when asked | `tasks/C06-polish-check.md` |
| **C7** | Instruction-files audit | Quarterly on this rule set (A13.5), or when asked | `tasks/C07-instruction-audit.md` |
| **C8** | Full standards audit (existing code) | When asked | `tasks/C08-standards-audit.md` |
| **C9** | Local disk cleanup | On the A12 schedule (as a proposal), or when asked | `tasks/C09-disk-cleanup.md` |
| **C10** | Promote a release | When the user asks to move work up a branch or release | `tasks/C10-promote-release.md` |
