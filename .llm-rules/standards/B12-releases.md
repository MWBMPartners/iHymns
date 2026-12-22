# B12. Releases, versions and commits

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** every repo.

## B12.1 Version numbers

1. **Semantic Versioning 2.0.0** (<https://semver.org/>): `MAJOR.MINOR.PATCH`.
   - **MAJOR** goes up for changes that break compatibility;
   - **MINOR** for new features;
   - **PATCH** for fixes.
2. **Pre-release tags match the branches:**

   | Branch | Version form | Example |
   |---|---|---|
   | `alpha` | `X.Y.Z-alpha.N` | `1.4.0-alpha.3` |
   | `beta` | `X.Y.Z-beta.N` | `1.4.0-beta.1` |
   | `release-candidate` | `X.Y.Z-rc.N` | `1.4.0-rc.2` |
   | `main` | `X.Y.Z` | `1.4.0` |

   `N` starts at 1 and goes up with each new build at that stage.
3. **One source for the version number** in each project (for example `composer.json`, `package.json`, `Cargo.toml` or the Xcode project). Everything else reads it from there.
4. **Apple apps:** version numbers can only contain numbers, so the stage is tracked in the git tag and release notes (B9.10).

## B12.2 Commit messages

1. **Conventional Commits 1.0.0** (<https://www.conventionalcommits.org/en/v1.0.0/>): `type(scope): short summary`, for example `fix(login): stop double sign-in on slow connections`.
   - **Types:** `feat`, `fix`, `docs`, `style`, `refactor`, `perf`, `test`, `build`, `ci`, `chore`, `revert`.
   - **Breaking changes:** add `!` after the type, or a `BREAKING CHANGE:` line at the end of the message.
2. **Summaries are in plain English** (A1.1).
3. **Reference related issues** at the end of the message (for example `Refs #12`). GitHub only closes an issue automatically when work reaches the default branch (`main`), so update issues by hand as part of each task (A8).

## B12.3 Changelog

1. **`CHANGELOG.md`** in the Keep a Changelog 1.1.0 format (<https://keepachangelog.com/en/1.1.0/>).
2. **The "Unreleased" section is updated with every task** (A8), under the headings Added, Changed, Deprecated, Removed, Fixed and Security.
3. **It's written in plain English for users,** not as a list of commits.
4. **On each release,** the "Unreleased" entries move under a new heading with the version number and date.

## B12.4 Promotion path

1. **Work moves up one stage at a time:** WIP branch → `alpha` → `beta` → `release-candidate` → `main`.
2. **Each step is one PR, and happens only when the user asks** (task C10).
3. **Before each step,** all automated checks (B11) and quality checks (A11) must pass.
4. **Never skip a stage,** except for hotfixes (B12.5).
5. **What each stage means:**

   | Stage | Meaning |
   |---|---|
   | `alpha` | New work, tested internally. Features can still change. |
   | `beta` | Features frozen. Wider testing. Fixes only. |
   | `release-candidate` | Ready to release unless a problem is found. Critical fixes only. |
   | `main` | Released and live. |

## B12.5 Hotfixes (urgent fixes to a live release)

1. Create a branch `hotfix/<short-name>` from `main`.
2. Fix the problem, with tests (B2) and review (A6) as usual.
3. Merge it into `main` with a PR (with the user's approval, as `main` is protected: A7.2), and release it as a PATCH version.
4. Then merge the same fix down into `release-candidate`, `beta` and `alpha`, so it isn't lost.

## B12.6 Releases

1. **Every release at every stage** is tagged `vX.Y.Z` (with its stage suffix if it's a pre-release) and has a GitHub Release with notes taken from the changelog.
2. **Installer packages** (for example ZIP files) are built by GitHub Actions from the tagged commit. Comments are stripped from browser files (B1.9), and third-party notices are included (B14).
3. **Live deploys** follow B13.
