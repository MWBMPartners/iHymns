# C4. Thorough documentation update

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** when asked. (Correcting documentation as part of each change is a standing rule in A9.7. This task is the full sweep.)
**Follows:** all of Part A. Uses the sources listed under "Sources every task uses" in `../00-core-rules.md`.

1. Update all `.md` documentation files, including `CHANGELOG.md` (B12.3) and `THIRD-PARTY-NOTICES.md` (B14).
2. Update the project documents: handoff, goals, requirements and prerequisites, and plans (A9).
3. Update in-app help, guides, user documentation and the repo's wiki where one is used.
4. Update the memory & context folders' pointers to the project documents (A9.5).
5. **If the project offers an API:** update its OpenAPI/Swagger documentation, and add an automated check that the description matches the code where one can be written (A9.8).
6. **If the project offers an API, has web-based parts, and doesn't include Swagger UI** (a browsable web page for the API documentation): add Swagger UI.
   - It must run on ordinary shared hosting as plain files, with no Docker or other special server setup.
   - It may be restricted to API users. If it's public, that must be the user's stated choice; ask if it hasn't been decided.
7. **If the project handles personal data:** check the privacy notice and data inventory are current (B5). **If it's a web app:** check the accessibility statement is current (B6).
