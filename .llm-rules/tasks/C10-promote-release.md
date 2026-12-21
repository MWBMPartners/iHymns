# C10. Promote a release

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** only when the user asks to move work up a stage (for example "open the PR into alpha", "promote beta to release-candidate" or "release 1.4.0").
**Follows:** all of Part A, and B12 (releases) and B13 (live safety).

**Approvals:** the user's request covers opening the PR. Merging it, creating tags, and uploading or publishing a release each need explicit approval (A2.7), unless the request already said to do them. Merging into `main` always needs explicit approval (A7.2).

1. **Confirm the step and the version number:** which branch is moving to which (WIP → `alpha`, `alpha` → `beta`, `beta` → `release-candidate`, or `release-candidate` → `main`), and the new version number (B12.1). Never skip a stage, except for hotfixes (B12.5).
2. **Run the quality checks** (A11) and confirm that all automated checks (B11) pass on the source branch.
3. **Update the changelog** (B12.3). For a release to `main`, move the "Unreleased" entries under the new version heading with today's date.
4. **Open one PR** from the source branch into the next branch.
5. **Merge it** once approved.
6. **After merging, with approval:**
   - tag the release and create a GitHub Release with notes from the changelog (B12.6);
   - build installer packages through GitHub Actions (B12.6);
   - test and staging environments may deploy automatically (B13.3);
   - deploy to live only with approval and following B13.
7. **Update the project documents and tracker** (A9), and report under the end-of-run headings (A4.2).

**Done when:** the PR is merged, the release is tagged and has notes, any packages are built, and any deploys are complete (or listed under **Blocked on me**).
