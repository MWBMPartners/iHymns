# B14. Third-party code and licences

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** every dependency, and any code, fonts, images, icons, sounds or other material from outside the project.
**Checked:** by the automated checks (B11) and the end-of-queue standards check (A11).

1. **Check the licence before adding anything from outside the project.**
   - **Approved, no need to ask:** permissive licences, namely MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0, ISC, zlib, Unlicense and CC0-1.0. For Apache-2.0, keep any NOTICE file.
   - **Needs the user's approval:** every other licence, for example GPL, AGPL, LGPL, MPL, EPL, CC BY-SA or a custom licence. Ask with a Claude Question, explaining in plain English what the licence would require.
   - **No licence at all** means there's no permission to use it. Don't use it.
2. **Copied code.** Only copy code (from documentation, forums, other repos and so on) if its licence allows it under point 1. Credit the source URL and licence in a comment (B1.6).
   - Code from Q&A sites such as Stack Overflow is usually licensed CC BY-SA, so it needs approval. Prefer writing your own version based on official documentation.
3. **Third-party notices.** Each repo keeps a `THIRD-PARTY-NOTICES.md` file listing every third-party component, with its version, licence and copyright holder.
   - It's included in installer packages (B12.6).
   - Apps show it on an About or Acknowledgements screen where a licence requires it.
4. **Our own copyright** follows the file headers in B1.1. If the repo has a `LICENSE` file, everything must be compatible with it.
5. **Automated licence checks** run on every push and PR (B11).
