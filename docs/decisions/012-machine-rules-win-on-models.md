# D-012 · The machine rules decide which model builds

**Date:** 2026-12-21

**Question:** The repo said complex building goes to Opus and Fable may be the fallback; the machine rules say building is always Sonnet or Haiku and premium models need consent each time. Which wins?

**Answer:** The machine rules win. Planning and reviews on Opus, building on Sonnet or Haiku however complex, premium models only with the owner's consent for one task.

**Rules out:** "Complex implementation → Opus" and a silent Fable fallback.

**Where:** `.claude/standing-directives.md` §1; `.llm-rules/00-core-rules.md` A5.

**Supersedes:** The model lines in `standing-directives.md` §1 (not a register entry).
