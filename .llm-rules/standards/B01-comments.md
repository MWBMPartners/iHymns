# B1. Code comments and annotation

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all code in every language, including PHP, HTML, JavaScript, SQL, CSS, Swift and Rust.
**Checked:** at the end of every queue, before the final push and before any PR (A11).

**Why:** comments make code easier to maintain and debug later, and they turn the codebase into a learning reference.

1. **File header block.** Every file starts with a comment block that explains:
   - what the file is for and how it fits into the project;
   - copyright and ownership:
     - if the repo has **no** `LICENSE` file: `Copyright © [year] MWBM Partners. All rights reserved.`
     - if the repo **has** a `LICENSE` file: `Copyright © [year] MWBM Partners. Licensed under [licence name] — see LICENSE.`
   - `[year]` is the year the file was created. When the file is changed in a later year, extend it to a range, e.g. `2025–2026`.

   ```php
   <?php
   /**
    * User sign-in handler.
    *
    * Checks a visitor's email and password against the users table and,
    * if they match, starts a signed-in session.
    *
    * Copyright © 2026 MWBM Partners. All rights reserved.
    */
   ```

2. **Block comments.** Put a comment block before every function, class, method and significant section. It explains what the code does and why, its inputs, its outputs, any errors it can raise, and anything else it changes. Use the language's standard documentation-comment format:
   - PHP and JavaScript: DocBlock / JSDoc (`/** … */` with `@param`, `@return` and similar tags);
   - Swift: DocC (`///`), see B9;
   - Rust: `///` for items and `//!` for modules, see B10.
3. **Line comments.** Every line that does something gets its own comment explaining what that particular line does. Blank lines, and lines that only close a block (such as a lone `}`), don't need one.
4. **Detailed and educational.** Write comments so that someone learning the language can follow them. Explain *why* as well as *what*, and name the language feature being used (e.g. "prepared statement", "arrow function").
5. **Link to documentation.** Include URLs to supporting documentation in comments. Use official sources first (php.net, MDN Web Docs, W3C/WHATWG, MySQL/MariaDB documentation, OWASP, Apple Developer, the Rust documentation). If no official source exists, use a well-established, widely trusted one. Only link to pages you have confirmed exist.
6. **Credit third-party code.** Any code adapted from elsewhere carries a comment giving its source URL and licence (B14).
7. **Keep comments accurate.** When code changes, update its comments in the same change. A comment that no longer matches its code counts as a bug.
8. **No secrets or personal data in comments.** Never put passwords, keys, tokens, personal data (B5) or private internal details in a comment.
9. **Strip comments from production output, but never from the repo.**
   - The repo always keeps the fully commented source.
   - HTML, CSS and JavaScript sent to browsers have their comments stripped (and are minified) in **all production output**: deploys straight to the web (for example by GitHub Actions), and downloadable installer packages (for example ZIP files).
   - Stripping happens only in the deploy or packaging step. Never strip comments by editing the source files.
   - Every stripped file keeps a one-line copyright notice.
   - In PHP templates, write comments as PHP comments (inside `<?php … ?>`), not HTML comments (`<!-- … -->`). PHP comments are never sent to the browser.
