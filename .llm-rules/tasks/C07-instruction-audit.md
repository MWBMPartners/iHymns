# C7. Instruction-files audit

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** every quarter on this rule set (A13.5), whenever a new generation of AI models is adopted, or when asked. Can be run on any instruction files, such as `CLAUDE.md`, `AGENTS.md`, skills, saved prompts and this rule set.
**Follows:** all of Part A.

**Important:** change nothing until the user has seen and approved the recommendations (A13.2).

**Step 1: Fetch the live guidance first.** Read Anthropic's current prompting best-practices page and the page for the exact model in use. Use what is published today, never what you remember. Also read:

- <https://claude.dev/blog/getting-the-most-out-of-opus-5-5/>
- <https://claude.dev/blog/building-with-claude-sonnet-5-5/>
- <https://claude.dev/blog/how-we-made-claude-ai-faster/>

For non-Claude tools, use that vendor's current official guidance for the model in use.

**Step 2: Go line by line.** Give one verdict per instruction (DELETE, KEEP or REWRITE) with the reason in plain English.

**Step 3: Quote your source.** Every DELETE must quote the sentence from the guidance that justifies it. If you can't find one, the verdict is KEEP. Never invent a source.

**Step 4: Flag these problems.** For each one, quote the original instruction, explain its impact, and give the smallest change that fixes it.

| Problem | What it looks like | Why it's a problem |
|---|---|---|
| "Think harder" pushes | "think carefully", "take a deep breath", "ultrathink" | Effort settings now do this job (A5.4). |
| "Don't overthink" rules | "don't overthink", "keep thinking brief" | Rules against thinking make the model's internal reasoning tags leak into its answers. Cut them. |
| Verify-twice rules | "always verify your work", "double-check before answering" | The model already self-corrects. These make it do the work twice, and the user pays for both. |
| Severity filters | "only flag the big issues" | Taken literally, the user gets told less than they wanted. Replace with: "report everything; I do the filtering". |
| Step-by-step handouts | Rules or prompts that hand out a task one step at a time, or never say what "done" looks like | The model works best with the whole task and a clear finish line. |
| Needless confirmation stops | Rules that make the model stop for confirmation when it doesn't need to | They stall autonomous work (see A2). |
| Role padding | "You are an expert with 20 years of experience" | Now optional. Keep a role only where it genuinely changes the output. |
| Stale examples | Examples written for older models | They teach old habits. One current example beats ten stale ones. |

**Step 5: Never touch a truth rule.** Rules like "only claim what you verified" stop made-up facts. They are not severity filters, and they stay whatever else goes.

**Step 6: Safety rules go to the user.** List every approval rule involving safety, permissions or destructive actions separately, for the user to decide.

**Step 7: Say what's missing.** Check for the five instructions that newer models need:

1. keep answers short (A1.2);
2. cap document length (A1.5);
3. say how to update the user while working (A4);
4. hold the task scope (A2.5);
5. limit the helpers (sub-agents) spawned (A5.7).

Also check that the end-of-run report rule (A4.2) is present.

**Output:**

1. A table with one row per instruction: the original line, the verdict, why, Anthropic's supporting line, and the smallest change (for REWRITE).
2. The exact wording to paste in for each missing instruction.
3. The honest count, e.g. "305 lines in. 6 deletes, 8 rewrites, 5 additions."
4. Everything you couldn't check, marked **NOT RUN**.

**Be honest:** if most of the file should go, say so plainly. The scaffolding the user is proudest of is the likeliest casualty.
