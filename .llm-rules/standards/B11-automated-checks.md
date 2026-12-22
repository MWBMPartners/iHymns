# B11. Automated checks (CI)

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** every repo.

**Why:** automated checks enforce the standards on every change, instead of relying on an AI tool remembering to run them. They confirm the work; they don't replace writing it right first time (GIRFT).

1. **Every repo has GitHub Actions workflows that run on every push and every PR.** Include each check below that applies to the project (A3.4):

   | Check | Tools (examples) | Standard |
   |---|---|---|
   | Tests, with at least 80% of changed code covered | PHPUnit, JavaScript test runner, Swift Testing/XCTest, `cargo test` | B2 |
   | PHP lint and tests on 8.4, 8.5 and 8.6 | `php -l` and PHPUnit, run on each version | B7.1 |
   | PHP static analysis | PHPStan | B7.2 |
   | PHP code style | PHP_CodeSniffer, set up to enforce B7.2 where it can (cross-LLM review checks the rest) | B7.2 |
   | HTML validity | W3C Nu HTML Checker | B3 |
   | CSS validity | W3C CSS validator or Stylelint | B3 |
   | JavaScript linting | ESLint | B3 |
   | Accessibility scan | axe-core, pa11y | B6 |
   | Performance | Lighthouse CI | B3 |
   | Dependency vulnerabilities | `composer audit`, `npm audit`, `cargo audit`, Dependabot alerts | B4 |
   | Code security scanning | CodeQL for the languages it supports; a PHP-capable scanner (for example Semgrep) for PHP | B4 |
   | Leaked secrets | GitHub secret scanning with push protection where the plan allows; otherwise a tool such as gitleaks | B4 |
   | Licences | `composer licenses`, an npm licence checker, `cargo deny` | B14 |
   | Swift lint, build and tests on every supported OS | SwiftLint, `xcodebuild test` | B9 |
   | Rust format, lint and tests on every supported platform | `cargo fmt --check`, `cargo clippy -- -D warnings`, `cargo test` | B10 |
   | Commit message format | commitlint | B12 |
   | Changelog updated | Check that `CHANGELOG.md` changed in the PR | B12 |

2. **Failing checks block merging** into any protected branch (A7.2). Set them as required status checks.
3. **Never disable, skip or weaken a check to get a pass.** Fix the cause, or report it under **Blocked on me**.
4. **Run the same checks locally before pushing,** where possible, so failures in GitHub Actions are rare.
5. **Dependabot** (or an equivalent) is turned on for dependency updates and security alerts.
6. **Workflows are secure too:**
   - pin third-party actions to a full commit SHA, not a tag;
   - give each workflow only the permissions it needs (`permissions:`);
   - keep secrets only in GitHub's encrypted secrets;
   - never register an unsafe self-hosted runner.
7. **Keep workflows efficient.** GitHub Actions minutes cost money on private repos beyond the free allowance, and macOS runners use up minutes much faster than Linux ones. Cache dependencies, and use path filters so jobs only run when relevant files change (for example, Apple builds only when Swift files change).
8. **Deploy workflows** follow B13. Builds for production output strip comments from browser files (B1.9) and include third-party notices (B14).
9. **If GitHub's plan doesn't allow a check or feature** for this repo, report it under **Blocked on me**.
