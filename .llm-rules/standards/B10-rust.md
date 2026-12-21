# B10. Rust

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all Rust code.
**Checked:** by the automated checks (B11) and by cross-LLM review (A6).

1. **Toolchain:** the latest stable Rust, using the 2024 edition.
   - **Per-project override:** a project may set its own minimum supported Rust version. If it does, record it in `Cargo.toml` (`rust-version`) and in the project's README. That record overrides the default for that project.
2. **Formatting:** code is formatted with `rustfmt` (`cargo fmt --check` shows no differences).
3. **Linting:** `cargo clippy --all-targets --all-features -- -D warnings` passes with no warnings.
4. **Avoid `unsafe`.** Use `unsafe` only where it's unavoidable (for example when calling C libraries). Every `unsafe` block has a `// SAFETY:` comment explaining why it's safe, and each new one is listed under **Found** in the end-of-run report.
5. **Errors:** library and production code returns errors (`Result`) instead of crashing. Don't use `unwrap()` or `expect()` outside tests, unless a comment explains why the value can never be missing.
6. **Comments (B1):** `///` documentation comments on every public item and `//!` comments on every module, plus line comments. `cargo doc` builds with no warnings.
7. **Testing (B2):** unit tests, integration tests and documentation tests, run with `cargo test`.
8. **Security and licences (B4, B14):** `cargo audit` shows no known vulnerabilities, and `cargo deny` passes the licence and source checks.
9. **Cross-platform:** builds and tests pass on every platform the project supports (for example macOS, Windows and Linux) in the automated checks (B11).
