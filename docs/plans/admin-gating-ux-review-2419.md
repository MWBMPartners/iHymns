# Access control and the admin area: review and plan (#2419)

**Date:** 2026-12-28 · **Status:** waiting for the owner's answers in section 6. Nothing here is built.
**Written by:** Claude Opus 5.6 (planning tier), from the code on `chore/llm-rules-v3.8.0` at `b170d912`.

**How it was checked.** By reading the code. The live sites, the real database, a real phone and a screen reader were **not** used. Click counts are read from the pages, not timed with a person. Section 7 lists everything not checked.

**The short version.** The machinery underneath was already tidied into one set of decision-makers in #1769. What is still confusing is the surface: six menu pages plus controls on four others, several controls that do nothing, two separate switches that both decide who sees copyrighted lyrics, and no page that answers "what will this person see?". The plan is one Access area, a "Check a person" page, groups that really do something, and an honest label on (or removal of) every control that has no effect.

---

## 1. How it works today

### 1.1 The parts

Two different questions get mixed together. **Reader access:** which songs and files may this person see? **Staff permissions:** which admin jobs may this person do?

| # | Part | What it decides | Where it is set |
|---|---|---|---|
| 1 | **Content locking switch** (`content_gating_enabled`) | Whether membership levels and special rules are enforced. Off by default. One value shared by all three sites. If it cannot be read, nothing is locked. | Content Access wizard (with checks), **and** Settings (no checks) |
| 2 | **Public-domain rule** (`pd_scope_channels`) | On a ticked site, anyone without a licence sees only songs confirmed as public domain. Works **even when switch 1 is off**. On an error it hides, not shows. Store apps ask for it themselves. | Settings, and Public-domain review for confirming songs |
| 3 | **Membership levels** (`tblAccessTiers`, abilities listed once in `TIER_CAPS`) | Public, Free, CCLI, Premium, Pro. Each has ticks: lyrics, copyrighted lyrics, audio, MIDI, PDF, offline, video, needs CCLI. | Membership Tiers; a person's own level on Users |
| 4 | **Licences** (`tblLicenceTypes`) | What a church's or person's licence covers, and which membership level it brings. A person gets the highest of their own level and those from their churches. | Licence Types, Organisations, My Organisations |
| 5 | **Special rules** (`tblContentRestrictions`) | Exceptions for one song, person, church, platform or licence. | Content Restrictions |
| 6 | **Live service pass** | Someone who joins a licensed church's live service with the displayed code sees what the licence covers until it ends. | Automatic; needs a venue and a licence |
| 7 | **Admin-made abilities and rules** | Extra on/off abilities. The page itself says they affect only some app replies, not the song page. | Feature Access |
| 8 | **Staff permissions** | 56 permissions for 4 roles (224 tick boxes). | Role Permissions |
| 9 | **User groups** | Meant for early-site access. In practice only the "may reorder cards" value has an effect, and the page has no control for it. One group per person. | User Groups |
| 10 | **Per-site switches** | About ten settings, each with its own list of sites. | Settings, as separate tick lists; one is a comma-separated text box |

### 1.2 The clicks for one outcome

```
"Church X sees copyrighted lyrics"                       8 pages, 15+ clicks, nothing confirms it
  Licence Types ─ does it cover lyrics? which level does it bring?
  Organisations ─ add licence, number, expiry, active
  Organisations / My Organisations ─ is the person a member?
  Users ─ what level do they hold?
  Membership Tiers ─ does that level include copyrighted lyrics?
  Content Restrictions ─ is anything stricter in the way?
  Settings ─ is the public-domain rule on for this site?
  Content Access ─ is content locking on?
```

| Outcome wanted | Pages | Clicks (about) | Result today |
|---|---|---|---|
| Church X sees copyrighted lyrics | 8 | 15+ | Possible, never confirmed |
| Free members see only public-domain songs | 4–5, in 4 menu groups | 10+ | Possible |
| Tester Y can take screenshots (D-129) | – | – | **Not possible.** No setting, and nothing tells the apps |
| Only invited people reach the alpha site | 2 pages, 3 kinds of control | 8+ | **No effect** (see P1) |
| One song needs a CCLI licence | 1–2 | 6 | Possible as a special rule; the songbook's "default rights" field looks like the way but does nothing |
| Why can't this person see this song? | none | – | **No page answers it** |

---

## 2. Pain points, with evidence

**Serious** = an admin would reasonably believe something that is not true, or cannot do the job.

| # | Severity | What the admin meets | Evidence |
|---|---|---|---|
| P1 | **Serious** | The "invite-only access" switch for the alpha and beta sites can be turned on, but it is not connected at present. The site ticks on User Groups are not connected either. | `includes/channel_gate.php` returns early, marked temporary; the group ticks are read only by the `user_access` reply, which no app or web code found calls |
| P2 | **Serious** | Content Access says that with the switch off "everything here is inactive and people see songs exactly as they do now". Not true when the public-domain rule is on. That page never mentions the public-domain rule. | `manage/gating.php`; `includes/pd_scope.php` |
| P3 | **Serious** | Two doors to the same switch. One has seven steps and a typed confirmation; the other, on Settings, saves at once with no check. | `gatingWizardSetFlag`; `save_feature_gating` in `manage/configuration.php` |
| P4 | **Serious** | Nothing explains what one person will see. The wizard's test uses four fixed levels (not Pro, not custom ones) and leaves out groups, the church's level, the public-domain rule and live services. | `manage/gating.php`, song test |
| P5 | **Serious** | Content locking turns on for all three sites at once. It cannot be tried on alpha first. | one shared setting; `contentGatingEnabled()` |
| P6 | **Serious** | Help and the built-in levels disagree. Help says Free has no copyrighted lyrics and Premium lacks offline; the built-in values give both. | `manage/help.php`, tiers section; seed rows in `appWeb/.sql/schema.sql` |
| P7 | Medium | Songbook "Default rights" can be filled in and applied to songs, but nothing reads the result. | Songbooks page; `LyricsRightsLicenceKey` is not read by the song page or the API |
| P8 | Medium | The "Needs CCLI" tick works only for the level literally named `ccli`. | #1773 |
| P9 | Medium | Special rules offer songbooks and features, which are not really consulted. | #1779 |
| P10 | Medium | "Raw switch (Configuration)" goes to `#gating`; the card is `#feature-gating`, so the jump fails. | `manage/gating.php` |
| P11 | Medium | One idea, many names: tier, membership level, plan; content gating, content locking, Content Access, enforcement; site, channel, environment. | menu, page titles, Settings, Help |
| P12 | Medium | Developer wording for admins: "Byte-identical no-op proven on this env", "rule #28", links to tracker issues as homework. | `manage/gating.php`, Settings |
| P13 | Medium | A person can be in only one group, so "tester" and "choir" cannot both apply. | `tblUsers.GroupId` |
| P14 | Medium | No single page for a person: level on Users, group on User Groups, licence on Organisations. | those pages |
| P15 | Medium | Saving Role Permissions stores the whole table, so later improvements to the built-in defaults never arrive. No search, nothing marks what was changed. | `saveEntitlementOverrides` |
| P16 | Medium | No way to say "Developer". D-129 names developers; the four roles do not. | `includes/entitlements.php` |
| P17 | Medium | Settings: 22 cards, about 125 fields, 24 save buttons, no index or search. After saving, the message is at the top of the page, far from the card used. | `manage/configuration.php` |
| P18 | Medium | High-impact settings (maintenance, pausing account saving) sit beside minor ones and look the same. The two public-domain cards are 15 cards apart. | same |
| P19 | Low | The dashboard is a separate hand-typed list of 17 cards, with names that differ from the menu, and it leaves out Content Access and Settings. | `manage/index.php` |
| P20 | Low | Web page and app reply differ on what a live service unlocks. D-097 now gives the answer (only what the licence covers). | #1774, #1777 |

Before content locking is **first** switched on, these must also be closed: #1774, #1775, #1776, #1777.

**What already works well, and stays:** one menu list; page and menu use the same permission check; one place for abilities; secret keys never shown again; unsaved-changes warnings; shared dialogs; skip link; light and dark themes; the guided wizards; and an unconditional emergency "off".

---

## 3. The proposed model

### 3.1 One Access area

One menu entry, **Access**, grown from today's Content Access page. Old addresses keep working and open the right tab.

| Tab | What it shows | Replaces |
|---|---|---|
| **Overview** | Plain sentences per site: "On the live site, visitors who are not signed in see: public-domain songs only." Both switches side by side, with warnings such as "2 licences expire this month". | Content Access; the two Settings cards |
| **Who sees what** | One grid: membership levels down, abilities across. Under it, what each licence covers and the level it brings. | Membership Tiers, Licence Types, Feature Access (under "Advanced", shown only if used) |
| **Groups and testers** | Each group's members and what it allows: screenshots, early sites. | User Groups |
| **Special rules** | Each rule as a sentence: "*Song A* needs a CCLI licence, for everyone". Choices that do nothing are hidden. | Content Restrictions |
| **Check a person** | See 3.2. | the wizard's song test |

**Permissions stay as they are.** Today, ordinary admins can open membership levels and user groups, while Content Access is for global admins only. Each tab keeps its page's current permission, for viewing and for saving, and a person sees only the tabs they may use. Merging the pages gives nobody new powers.

Role Permissions stays separate, renamed **Staff permissions**, because it answers a different question.

### 3.2 "What would this person see?"

Choose a person (or "a visitor", or a level), a song, a site, web or app, and "in a live service of church X" or not. The answer is in plain words, with the reason and a link to the control responsible:

> **Lyrics: hidden.** The public-domain rule is on for the live site, this song is not confirmed as public domain, and no licence covers this person. *Church X's CCLI licence ended on 3 November.*
> **Screenshots: allowed on alpha**, because they are in *Internal testers*.

- It asks the **same** code that decides for real readers (`accessViewerContext`, `accessApplySong`, `accessMediaAllowed`, `pdScopeDecide`, `checkContentAccess`). There is never a second copy of the rules.
- It never shows the lyrics themselves, and it changes nothing.
- It can also answer "what if": the same question with a switch on or off, before anyone turns it.

### 3.3 Ready-made choices

| Choice | What readers get |
|---|---|
| **Open** | Everyone sees everything (content locking off, public-domain rule off) |
| **Public domain for visitors** | People without a licence see confirmed public-domain songs; licensed churches see everything their licence covers |
| **Licensed and by level** | The above, plus membership levels decide audio, downloads and offline |

Choosing one shows what would change ("3 settings, on alpha only") and a sample of people before and after. Applying needs the same typed confirmation as today. The previous values are kept, for one-click undo. Turning everything off in an emergency never needs a check. A mixture that matches none of them reads "Custom".

### 3.4 Groups, testers and the screenshot exception (D-127, D-129)

- **One list of group abilities** in one PHP file (`GROUP_CAPS`, same idea as `TIER_CAPS`), with values in one added JSON column on `tblUserGroups`. A new ability is one line, not a new column.
- **First ability:** `CanCaptureProtected`, shown as "May take screenshots of copyrighted lyrics and sheet music", with the sites it applies on and an optional end date.
- **Two new groups**, *Internal testers* and *Developers*, recognised by a fixed key so they can be renamed. They start empty, so nobody gains anything until a global admin adds them.
- **Only global admins** can change the exception **or the membership of a group that has it**. Ordinary admins can manage groups today, so without this second rule an admin could grant the exception by adding a member. The page and the API both enforce it, through a new `manage_capture_exceptions` permission. Every change is logged.
- **If anything fails** (table missing, value unreadable, app too old) the answer is "not allowed". This is the opposite of content locking, on purpose: it is an exception to a protection.
- **What the apps receive:** a yes/no on the signed-in person's reply, plus a yes/no per song saying whether it is protected. The apps hold no names or group lists. The blocking itself belongs to #2418.
- **Offline:** the app keeps the last answer only until its end date, and for a short limit set in the #2418 plan.

### 3.5 Storage and safety rules kept

Abilities stay in one list each. Growing word lists are `VARCHAR`, never `ENUM`. Every database change only adds, can be run twice, is mirrored in `schema.sql` and has a real "has this run?" check. All three sites share one database, so nothing is removed until all three run the new code; `tblUsers.GroupId` stays filled as the person's first group. New behaviour starts off.

### 3.6 Settled from existing rules and decisions, not asked

1. A control that does nothing is labelled or hidden, its stored values kept (P7, P9). #1779 already recommends this.
2. The Settings switch gets the same checks as the wizard (P3).
3. "Needs CCLI" is made to do what it says for any level (P8). Built-in levels behave the same; custom levels are listed first.
4. Live services unlock only what the church's licence covers, on web and app alike (D-097, P20).
5. MRL and custom licences bring no membership level by themselves, as now; a tick shows it (#1772).
6. The Free level's limit remains a tick on the page, never fixed in code (D-020).
7. "Check a person" needs the same permission as viewing Users.
8. Words: **site** (never channel, environment or docroot), **licence**, **special rule**, **staff permission**. The name for tiers is question 8.
9. Approved already and scheduled here, not re-asked: Needs-attention list, menu counts, long-list search and paging, Ctrl+K, plain error messages (D-027, #2294), dashboard sections (D-030, #2297).

---

## 4. Audit of every admin page

Made from the file tree: 56 pages in `manage/`, plus the three editor pages. The menu has 50 entries in 7 named groups (Songs 8, Song Library 12, Live Services 3, People 5, Access & Permissions 6, System & Reports 13, Help 2) and the Dashboard.

### 4.1 Faults shared by many pages

| Code | Issue | Pages | Severity | Fix | Effort |
|---|---|---|---|---|---|
| **M** | A second "main content" landmark inside the first; confuses screen readers | 15 | Medium | Use a plain container | S |
| **W** | Different page width from the rest | 10 | Low | One width, with a "wide" option from the shared header | S |
| **A** | Success and error messages not announced to screen readers | about 40 | **Serious** (accessibility) | One shared message partial | M |
| **P** | Table asks for phone layout but does not say which columns may hide, so nothing changes | 20 tables, 15 pages | Medium | Mark column priorities | M |
| **T** | Table has no phone layout | about 22 tables | Medium | Opt in, or a scroll box | M |
| **E** | Raw server error text can reach the page | about 100 places | Medium | #2294 (approved) | M |
| **J** | Developer wording: table names, issue numbers, "migration" | about 20 pages | Medium | Rewrite to the house style | M |
| **S** | Long list with no search | 5 main lists | Medium | #2294 (approved) | M |
| **H** | Seven page-heading styles | most | Low | One shared page header | S |
| **N** | Name differs between menu, dashboard and page | at least 6 | Low | Take names from the menu list | S |

Also shared: on a computer, the remembered "closed" state of a menu section can hide the section you are in (Medium, S). Some icons are used twice (Low, S).

### 4.2 Page by page

Codes are from 4.1; a number is how many places a text scan found (approximate). Effort: S = under half a day of build work, M = about a day, L = several days. "Phase" is in section 5.

| Page | Shared faults | Its own issue and suggested fix | Severity | Effort | Phase |
|---|---|---|---|---|---|
| Dashboard (`index`) | T3 N | Hand-typed cards miss key pages; build from the menu list in D-030's sections | Medium | M | 7 |
| **Songs** | | | | | |
| Song editor (`editor/editor2`) | A2 | Has its own top bar (with a back button) instead of the admin menu; deliberate, keep | Low | S | 7 |
| Classic editor (`editor/index`) | W | Two editors confuse; label this one "Classic" everywhere | Low | S | 7 |
| Import (`editor/import2`) | W | None beyond shared | Low | S | 7 |
| Song requests (`requests`) | A2 P1 | None beyond shared | Low | S | 7 |
| Duplicate songs | M W A1 E4 | None beyond shared | Low | S | 7 |
| Missing numbers | A2 T1 | None beyond shared | Low | S | 7 |
| Edit history (`revisions`) | P1 N | Called "Revisions Audit" on the dashboard | Low | S | 0 |
| Deleted songs | M A2 | None beyond shared | Low | S | 7 |
| Public-domain review | M A1 | Not linked from the access pages although it feeds the public-domain rule; link from Overview | Medium | S | 3 |
| Voice-part suggestions (`vocal-parts-review`) | M A2 E8 | Shares its icon with Users | Low | S | 7 |
| **Song library** | | | | | |
| Songbooks | A3 T1 E4 J S N | Very large form; "Default rights" does nothing (P7) | Medium | M | 0, 7 |
| Songbook series | A2 T1 E2 J | None beyond shared | Low | S | 7 |
| Collections (`catalogues`) | M W A3 P1 E2 | Button says "Create catalogue"; say "collection" | Low | S | 0 |
| Musicians | A14 E4 | Most unannounced messages of any page | Medium | M | 7 |
| Musician duplicates | M W A3 E5 | Reached only from Musicians; add to menu | Medium | S | 7 |
| Musicians bulk promote | A2 E2 | Reached only from Musicians; add a labelled link | Low | S | 7 |
| Tunes | A4 E1 S | None beyond shared | Low | S | 7 |
| Works | A2 T2 E1 J S | Shows a table name when not set up | Low | S | 7 |
| Publishers | A2 E1 J S | Shares its icon with Organisations | Low | S | 7 |
| Tags and themes (`tags`) | M W A1 P2 E1 | None beyond shared | Low | S | 7 |
| Languages | M W P2 J | None beyond shared | Low | S | 7 |
| Link types (`external-link-types`) | A2 E2 J | None beyond shared | Low | S | 7 |
| Print templates | A2 | None beyond shared | Low | S | 7 |
| Scan import (`ia-reconcile`) | A2 T1 | None beyond shared | Low | S | 7 |
| **Live services** | | | | | |
| Venues | A5 E1 | Church admins cannot open it; already planned in #2386 | Medium | – | #2386 |
| Projector screen (`service-projection`) | A4 T1 N | Lead page still calls it "Service Projection" | Low | S | 0 |
| Lead a service (`service-lead`) | A1 N | As above | Low | S | 0 |
| **People** | | | | | |
| Users | A4 P1 E3 S | Up to 11 icon-only buttons a row; an erase box always on show; level shown as its raw name; no group column. One "Manage" button to a person page | **Serious** (easy to mis-click) | L | 6 |
| User groups | A2 P1 | Promises early-site access it does not give (P1); becomes Groups and testers | **Serious** | M | 0, 2 |
| Organisations | A3 P3 E3 | Licence, coverage and members are far apart; add "What members can see" | Medium | M | 6 |
| My Organisations | A3 P2 T1 E2 | Dark table in the light theme | Medium | S | 7 |
| My CCLI report | A2 | None beyond shared | Low | S | 7 |
| **Access & permissions** | | | | | |
| Content Access (`gating`) | T1 J | Untrue sentence, broken jump, fixed test levels (P2, P4, P10) | **Serious** | L | 0, 1, 3, 4 |
| Content Restrictions | A3 P1 E2 | Dead choices; priority numbers hard to follow; show sentences | Medium | M | 0, 3 |
| Membership Tiers | A2 P1 E2 N | Descriptions can contradict the ticks; derive the summary from the ticks | Medium | S | 3 |
| Licence Types | A3 E2 | Says nothing of the effect on people already covered; show "affects N churches" | Medium | S | 3 |
| Feature Access | A3 E2 J | Most admins never need it; move under Advanced, delete nothing | Medium | S | 3 |
| Role Permissions (`entitlements`) | A2 T1 J N | 224 ticks, no search; issue numbers in labels; unconnected switch (P1, P15) | **Serious** | M | 0, 6 |
| **System & reports** | | | | | |
| Settings (`configuration`) | M W A4 E23 J N | 22 cards, no index or search (P17, P18) | **Serious** (hard to use safely) | L | 5 |
| Database setup | M A13 T2 E12 J | Most technical page; dark tables in light theme; put the "nothing to do / N updates waiting" line first | Medium | M | 7 |
| Database structure check (`schema-audit`) | A2 T1 E1 J N | Called "Schema Audit" on the dashboard | Low | S | 0 |
| Data health | A3 P1 E1 J | None beyond shared | Low | S | 7 |
| Database query tool (`diagnostics`) | A3 T1 E1 | None beyond shared | Low | S | 7 |
| Content lock safety check (`gating-noop-verify`) | A5 E2 J | Belongs in Access, Advanced | Low | S | 3 |
| Activity log | P1 | Clean-up settings have no edit screen (#2401) | Medium | S | 5 |
| Notifications | M W A3 P1 E1 | None beyond shared | Low | S | 7 |
| Analytics | T3 J | Footer lists database tables | Low | S | 0 |
| API keys | M W A1 P2 E1 | Shares its icon with Role Permissions | Low | S | 7 |
| Webhooks | M W J | Its switch is on Settings, not here; add a status line and link | Medium | S | 5 |
| Connected apps (`intapps-status`) | A6 T1 | None beyond shared | Low | S | 7 |
| CCLI report | A2 E1 | None beyond shared | Low | S | 7 |
| **Help and start** | | | | | |
| Help | M A6 J | Wrong facts about membership levels (P6) | **Serious** | S | 0 |
| API docs | M W | None beyond shared | Low | S | 7 |
| Sign in (`login`) | – | None found | – | – | – |
| First-time setup (`setup`) | E1 | None beyond shared | Low | S | 7 |
| **No screen of their own** | | | | | |
| `credit-people`, `credit-people-bulk-promote`, `song-link-suggestions` | – | Redirects from old addresses; keep | – | – | – |
| `logout`, `places-api`, `print-pdf` | – | Services; keep | – | – | – |

**Wizards.** Eight exist and share one stepper. There is none for groups, membership levels or users. Phase 2 needs a short one for "Add a tester"; the others do not need one.

### 4.3 Settings, regrouped

One page, one address, with an index on the left (a drop-down on phones), a search box, and a state badge per card ("On: alpha", "Not set up").

| Section | Cards |
|---|---|
| Sites and visibility | Search engines; settings that follow visitors; one shared "Which sites?" control everywhere |
| Accounts and sign-in | New accounts; sign-in per device; account deletion; admin sign-in length (D-105) |
| Songs and editors | Auto-save; public-domain suggestion; languages |
| Live services | Live Follow |
| Email | Email service and its setup steps |
| Connected services | IntAppsAPI; CueRCode; CAPTCHA; webhooks |
| Apps | Apple app; app stores |
| Logs and reports | Room for D-113, D-115 to D-117 and #2401 |
| Safety | Maintenance; pausing account saving (visually separate) |

Reader-access cards move to Access, leaving a link. Saving stays per card, with the result shown **at that card**. Existing jump links keep working. The code that saves is unchanged.

---

## 5. Build plan

**Who does what.** Opus plans and reviews. Sonnet builds at medium effort; Haiku does wording and other mechanical edits. Each new automatic check finds its targets from the tree and is proved by breaking the thing on purpose. Codex reviews once, at the end of the queue (D-100).

**Live data.** No phase turns on content locking or the public-domain rule, or changes a level's ticks, a licence or anyone's role. Those stay the owner's own acts.

| Phase | What ships | Built by | Live data | Checks | Waits for |
|---|---|---|---|---|---|
| **0. Honest labels** | Unconnected controls say so; broken jump; untrue sentences; Help facts; dead choices hidden; names from the menu list; menu section fix | Haiku, Sonnet for the menu | None touched | Every `#jump` link in `manage/` finds its target; dashboard names match the menu | Nothing |
| **1. Check a person** | 3.2, read only | Sonnet | Reads only | Uses the real decision code; never outputs lyrics; covers every level in the table, not a typed list | Nothing |
| **2a. Groups: storage** | Many groups per person; `GROUP_CAPS`; the two empty groups | Sonnet | Adds one table and columns; copies current group membership; removes nothing | Schema checks; running twice changes nothing | Q1 |
| **2b. Screenshot exception** | The setting, its global-admin-only rule, "Add a tester" steps, the API answer | Sonnet | Starts with nobody allowed | Page **and** API refuse an ordinary admin; any error means "not allowed" | Q2–Q4 |
| **Review** | Opus, security focus, on 2a and 2b | Opus | – | – | 2b |
| **3. Access area** | Tabs, redirects, sentences for rules, one safe switch | Sonnet | None changed | Every old address still lands correctly; each tab, its saving code and the menu use the same permission as before | Q6, Q8 |
| **4. Ready-made choices** | Preview, apply, undo; per-site content locking; close #1774, #1775, #1776, #1777 | Sonnet | New setting starts equal to today's value | Off = identical replies on every site; undo restores exact values | Q7, Q11 |
| **Review** | Opus, on 3 and 4 | Opus | – | – | 4 |
| **5. Settings** | 4.3 | Sonnet | None changed | Every save action still has a card; every setting appears in search | Q9 |
| **6. People and staff permissions** | Person page; permission search; only differences stored | Sonnet | Saved permissions converted; old copy kept; result compared box by box before use | Same yes/no for all 56 × 4 before and after | Q10 |
| **6b. Invite-only sites** | As answered in Q5 | Sonnet | Starts off | Global admins can never be locked out; the live site is never affected | Q5, 2a |
| **7. Consistency sweep** | Codes M W A P T J H, with #2294 and #2297 | Haiku, Sonnet | None touched | One check per code, listing pages from the tree | Nothing |
| **8. Finish** | Help, API description, What's New, wiki, decisions, issues; Opus review; Codex at queue end | Haiku, Opus | None | Full test suite | All |

**Order.** 0, 1 and 7 can start now. 2 comes next because #2418 waits for it. 3 to 6 follow.

**Two-step rule for shared storage.** Reading the new form ships to all three sites before anything stops writing the old one (2a, 4 and 6).

---

## 6. Owner decisions

Eleven questions, in three rounds. None repeats a recorded decision.

### Round 1: testers and screenshots

**Q1. Can one person be in more than one user group?**
*Why:* today each person has only one group, so making someone a tester would remove them from any group they are already in.
- **A. Yes, several groups (recommended).** Someone can be both "Choir" and "Internal testers". They get everything any of their groups allows.
- **B. No, one group only, as now.** Less to build, but adding someone to testers takes them out of their other group.

*Recommendation:* A, because the tester groups should add something without taking anything away.
*Blocks:* phase 2, and so the screenshot work (#2418).

**Q2. Who counts as a developer for the screenshot permission?**
*Why:* you said developers need it, but iHymns has no "developer" role. The nearest is global admin, the highest staff role.
- **A. A "Developers" group (recommended).** Only people a global admin puts in the group may take screenshots of copyrighted lyrics. Global admins add themselves once.
- **B. Every global admin, automatically.** Nothing to set up, but someone made global admin for another reason gets it too.
- **C. Both.** Global admins automatically, plus the group for developers who are not global admins.

*Recommendation:* A, because one visible list shows exactly who has the exception, as your decision D-129 (exceptions by group) intends.
*Blocks:* phase 2b.

**Q3. On which iHymns sites and app versions should the testers' screenshot permission work to begin with?**
*Why:* there are three: alpha (early testing), beta (public testing) and live. It can be changed later for each group.
- **A. Testers on alpha only; developers on all three (recommended).** Testers can report problems in alpha. In beta and the live app they are treated like everyone else.
- **B. Testers on alpha and beta; developers on all three.** Testers can also report from beta, with more places where copyrighted lyrics can be captured.
- **C. Both groups on all three.** Simplest to explain, widest exception.

*Recommendation:* A, because you described these people as internal alpha testers, and widening it later is one tick.
*Blocks:* only the starting value in phase 2b.

**Q4. Should a person's screenshot permission end by itself?**
*Why:* testers come and go, and a forgotten permission stays for ever.
- **A. No automatic end, but a date can be set (recommended).** The page lists everyone who has it and since when.
- **B. Always ends after 90 days unless renewed.** Safer if forgotten, but testers will lose it mid-test and need renewing.
- **C. No end date at all.** Simplest; relies on someone remembering.

*Recommendation:* A, because the visible list solves most of the forgetting without interrupting testers.
*Blocks:* phase 2b.

### Round 2: who can see what

**Q5. Should the alpha and beta websites be open only to invited people?**
*Why:* the admin area has a switch for this, but it was disconnected during early setup and never reconnected. This is about the websites; Apple test apps have their own invitations.
- **A. Reconnect it, by user group, and leave it off (recommended).** You choose when to turn it on, and for which site. Global admins can always get in.
- **B. Reconnect it and turn it on for alpha straight away.** Anyone not in an allowed group sees a sign-in page on alpha as soon as it ships.
- **C. Remove the switch.** Alpha and beta stay open to anyone with the address, and the admin area stops suggesting otherwise.

*Recommendation:* A, because it makes the switch do what it says without locking anyone out by surprise.
*Blocks:* phase 6b only. Until then the switch will be labelled "not connected".

**Q6. Should the separate access pages become one "Access" page with tabs?**
*Why:* answering one question about who sees a song can take eight pages today.
- **A. One Access page with five tabs; old addresses still work (recommended).** Overview, Who sees what, Groups and testers, Special rules, Check a person. Admins relearn one place.
- **B. Keep the pages, with better links and names.** Nothing moves, but the answer stays spread out.
- **C. Keep the pages and only add "Check a person".** Quickest; explains the result but does not make changing it easier.

*Recommendation:* A, because the spread is the main reason it feels convoluted.
*Blocks:* phase 3.

**Q7. Should there be ready-made access choices you pick from, instead of setting each switch?**
*Why:* two separate switches both affect who sees copyrighted lyrics, and it is easy to set one and forget the other.
- **A. Yes: three choices, with a preview and an undo, and single settings still available (recommended).** "Open", "Public domain for visitors", "Licensed and by level". Nothing changes until you pick one.
- **B. Yes, but only the three choices.** Simplest, but no fine-tuning.
- **C. No, keep separate switches, shown side by side.** Full control, but you must know how they combine.

*Recommendation:* A, because it is simple for most days and still flexible.
*Blocks:* phase 4.

**Q8. What should we call Free, CCLI, Premium and Pro everywhere?**
*Why:* the site now says "tier", "membership level" and "plan" for the same thing.
- **A. "Membership level" (recommended).** Fits levels that are free, bought, or given by a church's licence.
- **B. "Plan".** Short and familiar from other apps, but sounds paid, and CCLI is not something people buy from us.
- **C. "Tier".** Least change, but the least friendly word.

*Recommendation:* A, because it is true of all of them. Only the wording changes; stored names and the apps' connections stay the same.
*Blocks:* the wording in phase 3.

### Round 3: settings, staff and switching on

**Q9. How should the long Settings page be split up?**
*Why:* it has 22 blocks and about 125 boxes, with no index or search.
- **A. One page with sections, an index and a search box (recommended).** Existing links keep working, and you can find a setting by typing its name.
- **B. Several separate pages.** Each is short, but you must know which one to open.
- **C. Leave it as it is and add only a search box.** Quickest, but still a very long page.

*Recommendation:* A, because it handles the extra settings you have already approved.
*Blocks:* phase 5.

**Q10. Should you be able to give one staff member a single extra permission?**
*Why:* staff permissions go by role today (editor, admin, global admin). To let one editor manage venues, you must let all editors do it, or make that person an admin.
- **A. Not yet: keep roles only, but make the page easier to use (recommended).** Search, and marks showing what you changed.
- **B. Yes, through user groups.** A group could also carry staff permissions. Flexible, but there are then two places to check why someone can do something.
- **C. Yes, person by person.** Most exact, and the hardest to keep track of.

*Recommendation:* A, because this review is about making access simpler. B can be added later without undoing anything.
*Blocks:* nothing; without an answer we build A.

**Q11. Should content locking be switched on one site at a time?**
*Why:* content locking makes membership levels and special rules count. One switch now covers alpha, beta and live together, so it cannot be tried safely first.
- **A. One switch per site (recommended).** Try it on alpha, then beta, then live. If it is off everywhere now, it stays off everywhere.
- **B. Keep one switch for all.** Nothing to build, but the first real test happens on the live site.

*Recommendation:* A, because a mistake would then be seen by testers, not by congregations.
*Blocks:* phase 4, and the first time content locking is switched on.

---

## 7. Not checked (NOT RUN)

- The live, beta and alpha sites, in any browser, and any real phone or tablet.
- A screen reader, keyboard-only use, or measured colour contrast on the pages.
- The real database: which switches are on, and which levels, licences, groups and special rules exist. In particular, whether any custom level has "Needs CCLI" ticked, whether anyone relies on the group ticks, and whether special rules exist for songbooks or features.
- Real people doing the tasks in 1.2; clicks were counted from the code.
- What Apple and Android really allow for blocking screenshots (#2418).
- The full test suite. Six related checks were run and passed (admin page and menu permissions, access wizard, "off changes nothing", API coverage, access page permissions, narrow layout). They do not cover the faults listed here.
- The insides of the song editor's tabs in depth.
- Counts in 4.2 come from a text scan and are approximate.
