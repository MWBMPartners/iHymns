# "What's New" house style

The in-app **What's New** page (`/whats-new`) is written for **worshippers and
worship leaders**, not developers. Its source is the hand-written **`WHATS-NEW.md`**
at the repo root — the deploy turns the top few releases into
`appWeb/public_html/data/whats-new.md` and `includes/pages/whats-new.php` renders
it. (There is no other source: if the file is missing, the page shows an empty card.)

Owner directive (2026-08-11): the What's New page must be **plain "average-Joe"
language with no technical inside information**. This is both a UX concern (users
don't care about internals) and a **security** one — a public changelog that names
files, endpoints, tables and mechanisms hands a would-be attacker a map of how the
system is built. So the rule is not "simplify the wording", it is **"the how never
appears in the source at all."**

## Every entry MUST

- Describe what a user can now **do**, or what got **better/faster/clearer** for
  them — the benefit, not the implementation.
- Read like an app-store "What's New" note: short, warm, concrete.
- Use the same structure the app parses: a `## <version> — <date>` heading and
  `- ` bullets. Bold the feature name (`- **Print and PDF** — …`).

## Every entry MUST NOT contain

- File or path names (`includes/…`, `js/…`, `manage/…`), function/class names.
- Commit SHAs, issue/PR numbers (`#1767`), branch names.
- Database tables/columns (`tblSongbooks`, `SongbookAbbr`), API endpoints/actions,
  config keys, settings flags, migration names.
- Framework/library/version internals, CSP/CSRF/auth mechanics, "dormant behind a
  flag", "gated", "resolver", "registry", and similar engineering vocabulary.
- Anything that reveals *how* a feature is implemented or *where* it lives.

## Writing a new release

1. Add a new `## <version> — <friendly date>` section at the TOP of `WHATS-NEW.md`.
2. Summarise only the **user-visible** changes from that release's `CHANGELOG.md`
   section — most technical/internal/dormant items collapse to nothing here.
3. Keep it to a handful of bullets. Every release is shown on the page
   (D-182), so never remove older releases.

**The limits.** The deploy step copies at most **60** releases, **40** bullets
from each one, **500** bullets in total and **128 KB** — whichever it hits first
(the four `WHATS_NEW_…` settings in the "Extract What's New for the app" step of
`.github/workflows/deploy.yml`). Anything over a limit is left off the page with
no error, so merge related bullets rather than going past 40. Put new bullets at
the TOP of a release. `tests/test-whats-new-logs.js` and
`tests/test-whats-new-extraction.js` fail if anything would be left off.

If in doubt whether a line is too technical: if a person who has never seen the
codebase couldn't picture what it means, cut it or rewrite it as a plain benefit.
