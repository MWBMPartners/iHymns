# B2. Testing

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all code.
**Checked:** before every push (A8), by the automated checks (B11), and in the end-of-queue standards check (A11).

**Why:** tests prove the work is right the first time (GIRFT), and stop later changes from quietly breaking it.

1. **Every new or changed behaviour gets automated tests,** written in the same change as the code.
2. **Bug fixes start with a test that reproduces the bug.** The test must fail before the fix and pass after it.
3. **Coverage: at least 80% of changed code** is exercised by tests. This is measured on the code changed in the task.
4. **All tests pass before every push,** on every version the project supports (for example PHP 8.4, 8.5 and 8.6 under B7, and the OS versions under B9).
5. **Use the right kind of test:**
   - **unit tests** for logic;
   - **integration tests** for database, API and file work;
   - **end-to-end / UI tests** for the key user journeys (for example sign-in, checkout and the app's main flows), including automated accessibility checks (B6) where the tools allow.
6. **Tools:** use the project's existing test tools first. Otherwise, use the standard one for the language, for example:
   - PHP: PHPUnit;
   - JavaScript: the project's test runner, plus a browser-testing tool for UI tests;
   - Swift: Swift Testing or XCTest;
   - Rust: `cargo test`.
7. **If a project has no test setup,** set one up as part of the first task that needs it, and note it under **Changed**.
8. **Tests must be meaningful.** They check real outcomes, not just that the code runs without crashing. Never weaken, skip or delete a test to make it pass. If a test looks wrong, report it under **Blocked on me**.
9. **Test data is always made up.** Never use real personal data in tests (B5).
10. **Tests are code,** so they follow every other standard, including comments (B1).
11. **Anything you couldn't test** is marked **NOT RUN**.
