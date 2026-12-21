# C9. Local disk cleanup

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** on the schedule in A12 (as a proposal), or whenever asked.
**Approval:** **list first, delete only after approval.** Nothing is deleted until the user approves the exact list (A12.2, A14.3).

## Safe list: may be proposed for deletion

Paths below are macOS defaults. **The workstation's build pipeline may put Swift, Cargo and Xcode outputs and caches in the central Cache or Staging folders instead**, so use the actual configured locations. On other systems, use the equivalent location. Where a tool has its own clean command, use it instead of deleting folders by hand.

| Category | What can be proposed | How (once approved) |
|---|---|---|
| **Project build outputs and caches** (inside project folders, or their configured central Cache/Staging locations) | Build output folders (e.g. `build/`, `dist/`, `out/`, `.build/`, Rust `target/`) and cache folders/files (e.g. `.cache/`, test, lint and formatter caches such as `.phpunit.cache/` and `.eslintcache`). **Exception:** `build/release/` and everything in it is kept, so empty `build/` of everything else rather than deleting the whole folder. | The project's own clean command where one exists (e.g. `cargo clean`, `swift package clean`), provided it leaves `build/release/` alone; otherwise delete the folder. Only items that git ignores **and** that aren't tracked by git. |
| **Global tool caches** | Xcode DerivedData | Delete `~/Library/Developer/Xcode/DerivedData` (or its configured location) |
| | npm download cache | `npm cache clean --force` |
| | Composer download cache | `composer clear-cache` |
| | Cargo (Rust) download cache | Delete `~/.cargo/registry/cache` |
| | Homebrew downloads and old versions | `brew cleanup` |
| | Other package managers' download caches | That tool's own cache-clean command |
| **Old simulators and device-support files** | iOS simulators that are no longer available | `xcrun simctl delete unavailable` |
| | Old iOS / watchOS DeviceSupport folders (rebuilt automatically when a device connects) | In `~/Library/Developer/Xcode/iOS DeviceSupport` (and the watchOS equivalent), keep the folder for the newest version and delete the rest |

## Never delete or propose, even if it is large or ignored by git

- Source code, or anything tracked by git.
- Uncommitted or unpushed work, local-only commits, git's own data and active worktrees (A14).
- `.env` files, and any file holding secrets, keys, certificates or configuration.
- Local databases and their data (e.g. SQLite files, MySQL/MariaDB data folders).
- User uploads and other content.
- **Model weights** (for example Ollama models). They are not disposable caches.
- **Release files**, including anything in the central Releases folder and `build/release/` in any project.
- Xcode Archives (`~/Library/Developer/Xcode/Archives`). They are needed to read crash reports from released apps.
- Dependency folders (`node_modules/`, `vendor/`).
- Anything currently in use by a build, test or running app, and anything whose removal would break an existing link.
- Anything not on the safe list.

**Never use `git clean -X` or `git clean -x` for this.** They delete *every* git-ignored file, which includes `.env` files and local databases.

## Steps

1. Note the free disk space.
2. **Prepare the proposal:** list every safe-list item present, with its location, its size and why it can be rebuilt, plus the total space that would be freed. Skip any project that is currently building, testing or running.
3. **Put the proposal under Blocked on me** and carry on with other queued work while it waits.
4. **Once the user approves,** delete exactly the approved items, and nothing else.
5. Note the free disk space again.
6. **Report under Changed:** what was removed, the space freed for each item, and the total. List under **Found** any large items that look rebuildable but aren't on the safe list.

**Done when:** the proposal has been given, and any approved items have been deleted and reported.
