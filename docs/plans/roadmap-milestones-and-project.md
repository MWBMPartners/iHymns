# Roadmap: GitHub milestones and project board

**Date:** 2026-12-30 · **Status:** applied 2026-12-30; turning on "Auto-add to project" is owed by hand · **Decisions:** D-199, D-028, D-202, D-207 to D-211 · **Issues:** #2299, #410, #1159, #1881
**Who does what:** Sonnet (medium effort) applies it; Opus checks the result. Every issue's place is in `roadmap-assignments.tsv` beside this file.

## 1. Milestones

One milestone for each stage. No dates: no decision gives any. Full text is in the script (section 7). Counts are open issues on 2026-12-30, 572 in all.

| Milestone | Issues | Done means |
|---|---|---|
| 1. Backend | 155 | No known fault that loses data, exposes data or gives wrong results is open; every action and API call is logged (D-203); backup and restore are proved. |
| 2. Web app and admin | 96 | Old Song Editor gone everywhere; approved website and admin work live; live site on the same version as the test sites. |
| 3. Apple app up to standard | 126 | Approved app work built and checked; everyday tasks work without the website. |
| 4. Real-use testing and TestFlight | 19 | A TestFlight build used in a real service; serious faults found are fixed. |
| 5. Full launch | 20 | Website announced and the app on the App Store, with the owner's approval. |
| 6. Android and Fire OS | 30 | On Google Play, serving only confirmed public-domain songs to people without a licence (D-017). |
| 7. Other platforms | 9 | Each platform released, or dropped by the owner. |
| 8. After launch: ideas and improvements | 117 | Never closes. An issue moves to a stage only when the owner approves it. |

The owner has not yet confirmed which ideas belong in milestone 8 and will review them first (D-209); the list is `roadmap-ideas-for-review.md`. Opening songs by being at church (#2386), the full usage-statistics programme (#2398) stay before launch (D-210). Timed lyrics (#1082, with #1117 and #1127) are after launch, confirmed by the owner (D-211).

**The five old milestones** (1 to 5) keep their closed issues as history. Their 103 open issues move to a stage, then they are closed, not deleted.

## 2. How issues were placed

1. An issue goes in the **earliest stage that still has work to do for it**.
2. Faults, security, data safety, half-finished work and anything a decision approves go in stages 1 to 7.
3. New ideas with no owner decision go in milestone 8, including most marked `for consideration`. Follow-ups to current work stay with that work.
4. Server, database, API, import/export and tools are stage 1. What people see in a browser is stage 2. Apple code is stage 3. Needs a device, TestFlight or a review still owed: stage 4. Store listing and final sweeps: stage 5.
5. Android (and what is left once the Apple half is done) is stage 6, with Fire OS (D-202). Other TVs are stage 7.

The file's columns: `issue`, `milestone`, `reason_if_unsure`, `status`, `priority`, `area`, `add_parent`, `proposed_close`. 66 rows carry a reason because they were a judgement call. Priority and area came from rules plus hand corrections; expect a few to need changing on the board.

## 3. Issues that look finished or repeated (propose only; close nothing)

They still get a milestone. Before closing any, someone checks the code and links the commit (rule A9.6).

**Finished or duplicate, evidence found**
- **#2282** Done: fix 9c9fcfe7 is on alpha and beta
- **#2281** Done: fix a2f4852c is on alpha and beta, with a guard
- **#2274** Done: b353c45a on alpha; later icon art follows the new brand (#2298)
- **#2272** Done apart from optional Kotlin clean-up: tools/local-check.sh on alpha (ac311ba1, 4e53126c)
- **#2271** Done: .llm-rules/ is in the repo and matches the machine version 3.8.0
- **#2224** Done, or needs one look at a built app: WKCompanionAppBundleIdentifier is set in the Xcode project on alpha
- **#2202** Done: 951cbe9e on alpha
- **#2187** Done as a record; the optional owner step (required check) could move to #2212
- **#2185** Done: #2205 and #2206 merged; device checks sit in stage 4
- **#2184** Done: #2197 and #2201 merged
- **#2183** Done: title says shipped; a look-back record
- **#2177** Decided and merged in #2201
- **#2145** Done: on alpha in f3937ed8 (#2284)
- **#2125** Done: on alpha in f3937ed8 (#2284)
- **#2100** Done: icons for every Apple platform are on alpha (b353c45a); same work as #2274
- **#2089** Done: 3f980473 on alpha, whose message says "Closes #2089"
- **#1923** Duplicate of #1683 (Apple, done) and #1684 (Android, open)
- **#1881** Done for milestones and board when this plan is applied; the wiki part remains
- **#1683** Done: the Apple app sends "deleted" and "since" on alpha (SetlistsEndpoints.swift)
- **#1663** Done for set lists (same code); check favourites, then close
- **#1371** Duplicate of #2212 (the comment on #2212 says so). Keep #2212

**Probably overtaken, or finished when something else happens**
- **#2447** Goes when the live site is promoted; the old editor is then gone
- **#2375** Probably done: #2498, #2499 and #2500 merged on 2026-12-30; left-overs are #2496 and #2491
- **#2227** Probably settled by rule A10 of the machine rules; owner to confirm
- **#2176** Built and merged in #2201; the last comment waits for a live check
- **#2175** Built and merged in #2197; the last comment waits for a live check
- **#2137** Main work finished on 2026-10-05; remaining parts have their own issues
- **#2121** Probably overtaken by #2283 (built)
- **#2118** Probably fixed by #2283 (keeps your place when folding); needs a device check
- **#2038** Goes when 1.9.0 ships: the old editor is removed on the working branch (D-173)
- **#2036** Goes when 1.9.0 ships: the old editor is removed on the working branch (D-173)
- **#1809** Goes when 1.9.0 ships: the old editor API file is removed on the working branch
- **#1794** Old ranked list; overtaken by the milestones
- **#1787** All four sub-issues are closed; check the text for left-overs
- **#1769** Overlaps #2419, the newer programme
- **#1721** Look-back record of finished work; an earlier sweep declined to close it, so check why first
- **#1642** Probably out of date: the missing script was fixed in #1762; needs one run of "Apply all" on the test site
- **#1545** Overlaps #1876; keep one
- **#1159** Mostly overtaken by this plan and #1878
- **#1032** Probably overtaken by the account sync rewrite (#2180)
- **#945** Overlaps #2398, the newer programme
- **#410** Done when this plan is applied (it asks for the project board)
- **#190** Text says ALL COMPLETE for the old app, which was restarted in #895; overtaken
- **#182** Text says ALL COMPLETE for the old app, which was restarted in #895; overtaken
- **#181** Text describes the old app, restarted in #895; probably overtaken, check
- **#180** Text says ALL COMPLETE for the old app, which was restarted in #895; overtaken

**Not finished, despite its age: #2097.** The live site's code is still 0.5250.0 plus small urgent fixes; alpha and beta are 1.8.0. #2399, #2112, #2023, #2108 and #2447 wait on the same move. The owner will do that move by pull request once testing in each lower environment is satisfactory (D-208); we do not schedule or open it.

## 4. Parent issues (epics)

GitHub's own sub-issue links replace typed lists. 232 open issues gain a parent (column `add_parent`); the 32 that have one are left alone. Main parents: #1766 book import, #2441 linked songs, #2439 export rule, #2296 export, #2375 backups, #2419 access, #2398 reports, #2423 live services, #2286 editor safety, #1601 old editor, #2307 web feel, #2300 accounts, #2382 Apple screens, #2331 Apple TV, #2320 Apple feel, #2117 iPhone Duo, #2105 TestFlight, #895 Apple app, #2293 and #258 Android, #1066 and #1090 older programmes. A child may sit in a later stage than its parent.

## 5. The board: reshape #18, do not make a new one

#18 is linked to the repo and already holds 333 of the 572 open issues. It has no fields of its own and one plain view, so nothing is lost by reshaping it. It stays private to the organisation.

- **Stage = the built-in Milestone field.** No separate Stage field, because two copies would drift apart.
- **Status:** Todo, In Progress, Blocked, Waiting on owner, Built (code exists, not yet checked or released), Done.
- **Priority:** Urgent, High, Normal, Low. **Area:** 12 choices, listed in the script.
- **Views:** Roadmap by stage, Now (stages 1 and 2 as columns by status), Waiting on owner, Built, Apple, By area, Needs sorting.

**Warning:** the board has "Auto-close issue" switched on, so setting **Done closes the issue**. The script never sets Done. Close the issue instead; the board then moves it to Done by itself.

| Can be done by command | Only by hand on the website |
|---|---|
| Milestones, assigning, sub-issues, fields and choices, adding issues, values, new views with filter and grouping | Switching on "Auto-add to project" (GitHub has no command to create or edit these built-in workflows); hiding or reordering views; charts |

By hand, once: open board 18, menu, Workflows, **Auto-add to project**, repository `iHymns`, filter `is:issue is:open`, save and turn on. It affects new and updated issues only; the script adds the existing ones.

## 6. Keeping it up to date

| When | Do |
|---|---|
| Issue filed | `gh issue create ... --milestone "<stage>"`, then set Priority and Area. Unapproved ideas go to milestone 8 |
| Work starts | Status: In Progress |
| Code committed on the working branch | Status: Built |
| Needs the owner / something else | Status: Waiting on owner / Blocked, with a comment saying what is needed |
| Finished (today's rules: on alpha, checked) | Close the issue with the commit. The board sets Done |
| Owner approves an idea, or changes the order | Change the milestone in the same sitting as the decision record |
| End of each session, and before a pull request | `python3 tools/roadmap-sync.py check` lists what is out of step; fix it |
| A stage has no open issues left | Check it against "Done means", ask the owner, then close the milestone |

After set-up, GitHub is the truth. The TSV is the record of the first sort and is not maintained.

## 7. Steps for Sonnet

1. Copy the script out of this file and look without changing anything:
   ```bash
   awk '/^<!-- script -->/{f=1;next} /^<!-- end script -->/{f=0} f && !/^```/' docs/plans/roadmap-milestones-and-project.md > tools/roadmap-sync.py
   python3 tools/roadmap-sync.py check
   ```
2. Issues opened since 2026-12-30 are missing from the TSV: add a row for each (section 2), and check rows whose issue has moved on.
3. Run each step without `--apply` first, read it, then with `--apply`, in this order:
   ```bash
   # order: milestones, assign, close-old, board, items, seed, parents, views
   python3 tools/roadmap-sync.py milestones            # look
   python3 tools/roadmap-sync.py milestones --apply    # do; then the next step, one at a time
   ```
4. For `assign`, `items`, `seed` and `parents`, use `--apply --limit 3` first and look at the result on the website. After `board`, check that existing cards kept their status.
5. `check` must end with every count at 0.
6. If a view is refused, make it by hand from the list in the script.
7. Record the design as a decision, add section 6 to `.claude/standing-tasks.md` part 3, link the board in `README.md`, replace the typed lists in #2299 with a link to the board, update `docs/HANDOFF.md`, and comment on #410, #1159 and #1881.

**Safe to run again:** each step reads GitHub first and changes only what is missing. A stage picked by hand is never overwritten. Exception: do not repeat `seed` later, because it moves a card back out of Todo.
**Limits:** GitHub allows about 80 changes a minute and 500 an hour per person through ordinary calls. The script groups 10 changes into one call and waits 8 seconds (20 at a time timed out on 2026-12-30). If GitHub refuses for speed, wait an hour and run the same step again.

**Applied** on 2026-12-30: every step ran with `--apply` and `check` ended with every count at 0 (576 open issues). The counts in section 1 are those of the first sort; issues opened since have rows in the TSV. **NOT RUN:** looking at the views on the website.

<!-- script -->
```python
#!/usr/bin/env python3
"""iHymns: keep GitHub milestones and project board 18 in step with the plan.
Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.

ELI5: "check" only looks and lists what is out of step. The other steps change
GitHub, and only when --apply is given. Every step reads what is there first
and changes only what is missing, so it can be run again after a stop.
Plan: docs/plans/roadmap-milestones-and-project.md

Usage: python3 tools/roadmap-sync.py STEP [--apply] [--limit N]
STEP:  check | milestones | assign | close-old | board | items | seed | parents | views
"""
import csv, json, pathlib, subprocess, sys, time

ORG, REPO, NUM = "MWBMPartners", "iHymns", 18
TSV = pathlib.Path(__file__).resolve().parent.parent / "docs/plans/roadmap-assignments.tsv"
APPLY = "--apply" in sys.argv
LIMIT = int(sys.argv[sys.argv.index("--limit") + 1]) if "--limit" in sys.argv else None
# Title -> description. "Done means" is part of the text people see on GitHub.
STAGES = {
    "1. Backend": "Server, database, API, import and export, security, and the tools that check and release the code (D-199). Done means: no known fault that loses data, exposes data or gives wrong results is open; every action and API call is logged (D-203); backup and restore are proved.",
    "2. Web app and admin": "Faults and gaps in the website, the installable web app and the admin pages (D-199). Done means: the old Song Editor is gone everywhere, approved website and admin improvements are live, and the live site runs the same version as the test sites.",
    "3. Apple app up to standard": "iPhone, iPad, Mac, Apple TV, Watch and Vision apps (D-199). Done means: approved app work is built and checked, and a person can use the app without the website for everyday tasks.",
    "4. Real-use testing and TestFlight": "Real people on real devices, Apple's test-app service (TestFlight), the two-device church service test and the reviews still owed (D-199). Done means: a TestFlight build is installed and used in a real service, and serious faults found are fixed.",
    "5. Full launch": "App Store listing, final checks, help and documents, tagged release (D-199). Done means: the website is announced and the Apple app is on the App Store, with the owner's approval.",
    "6. Android and Fire OS": "Android app, based on the Apple app; Fire OS stays part of Android (D-028, D-199, D-202). Starts after the Apple launch. Done means: on Google Play, serving only confirmed public-domain songs to people without a licence (D-017).",
    "7. Other platforms": "Roku, Samsung Tizen, LG webOS, Amazon Vega, TiVo, Titan and other TVs (D-199). Starts after Android. Done means: each platform is released, or the owner has decided not to do it.",
    "8. After launch: ideas and improvements": "Not needed for launch and not scheduled. An issue moves to a stage only when the owner approves it. The owner has not yet reviewed what is listed here. This one stays open.",
}
OLD = {"Pre-release hardening & compliance", "Multi-format & lyrics platform (v0.550)",
       "Home & UI modernisation", "Access-control & gating rethink", "Apple v1.0"}
STATUS = [("Todo", "GRAY", "Not started"), ("In Progress", "YELLOW", "Being worked on now"),
          ("Blocked", "RED", "Waiting for other work or an outside party"),
          ("Waiting on owner", "ORANGE", "Needs the owner's decision or action"),
          ("Built", "BLUE", "Code exists; not yet checked, or not yet released"),
          ("Done", "GREEN", "Finished. Setting this closes the issue")]
FIELDS = {
    "Priority": [("Urgent", "RED", "Live fault, data loss or security"), ("High", "ORANGE", "Approved, or blocks the stage"),
                 ("Normal", "YELLOW", "Part of the stage"), ("Low", "GRAY", "Small, or can wait")],
    "Area": [(a, "BLUE", "") for a in (
        "Songs and editor", "Import and export", "Accounts and sign-in", "Access and licences",
        "Live services and set lists", "Admin and reports", "Design and accessibility", "App features",
        "Security", "Database and backups", "Build, release and tests", "Docs and tracker")],
}

def gh(*args, body=None):
    r = subprocess.run(["gh", *args], input=json.dumps(body) if body is not None else None,
                       capture_output=True, text=True)
    if r.returncode:
        sys.exit(f"gh failed: {(r.stderr or r.stdout)[:800]}")   # stop; re-run carries on
    return json.loads(r.stdout) if r.stdout.strip() else {}

def gql(query, **v):
    out = gh("api", "graphql", "--input", "-", body={"query": query, "variables": v})
    if out.get("errors"):
        sys.exit("GraphQL: " + json.dumps(out["errors"])[:800])
    return out["data"]

def pages(query, path):
    cur, rows = None, []
    while True:
        d = gql(query, c=cur)
        for k in path:
            d = d[k]
        rows += d["nodes"]
        if not d["pageInfo"]["hasNextPage"]:
            return rows
        cur = d["pageInfo"]["endCursor"]

def batch(muts, label):
    """Send mutations 10 at a time with a pause, to stay inside GitHub's limits (20 timed out)."""
    muts = muts[:LIMIT]
    print(f"{label}: {len(muts)} change(s)" + ("" if APPLY else "  (dry run)"))
    for i in range(0, len(muts) if APPLY else 0, 10):
        gql("mutation{" + " ".join(f"m{j}:{m}" for j, m in enumerate(muts[i:i + 10])) + "}")
        print(f"  {min(i + 10, len(muts))}/{len(muts)}", flush=True)
        time.sleep(8)

def plan():
    with TSV.open(encoding="utf-8") as f:
        return {int(r["issue"]): r for r in csv.DictReader(f, delimiter="\t", quoting=csv.QUOTE_NONE)}

def issues():
    return {i["number"]: i for i in pages(
        'query($c:String){repository(owner:"%s",name:"%s"){issues(first:100,states:OPEN,after:$c){pageInfo{hasNextPage endCursor} nodes{id number title milestone{title} parent{number}}}}}' % (ORG, REPO),
        ["repository", "issues"])}

def milestones():
    return {m["title"]: m for m in gh("api", f"repos/{ORG}/{REPO}/milestones?state=all&per_page=100")}

def board():
    p = gql('{organization(login:"%s"){projectV2(number:%d){id fields(first:50){nodes{... on ProjectV2SingleSelectField{id name options{id name color description}}}} views(first:50){nodes{id name}}}}}' % (ORG, NUM))["organization"]["projectV2"]
    p["fields"] = {f["name"]: f for f in p["fields"]["nodes"] if f}
    return p

def items():
    q = 'query($c:String){organization(login:"%s"){projectV2(number:%d){items(first:100,after:$c){pageInfo{hasNextPage endCursor} nodes{id content{... on Issue{number state repository{name}}} ' % (ORG, NUM)
    q += " ".join('%s:fieldValueByName(name:"%s"){... on ProjectV2ItemFieldSingleSelectValue{name}}' % (n.lower(), n) for n in ("Status", "Priority", "Area"))
    rows = pages(q + "}}}}}", ["organization", "projectV2", "items"])
    return {r["content"]["number"]: r for r in rows if (r["content"] or {}).get("repository", {}).get("name") == REPO}

def opts(rows, have=()):
    ids = {o["name"]: o["id"] for o in have}
    extra = [(o["name"], o["color"], o["description"] or "") for o in have if o["name"] not in {r[0] for r in rows}]
    return [dict({"name": n, "color": c, "description": d}, **({"id": ids[n]} if n in ids else {})) for n, c, d in [*rows, *extra]]

def step_milestones():
    have = milestones()
    for t, d in STAGES.items():
        if t not in have:
            print("create", t)
            if APPLY: gh("api", "-X", "POST", f"repos/{ORG}/{REPO}/milestones", "-f", f"title={t}", "-f", f"description={d}")
        elif have[t]["description"] != d:
            print("update text of", t)
            if APPLY: gh("api", "-X", "PATCH", f"repos/{ORG}/{REPO}/milestones/{have[t]['number']}", "-f", f"description={d}")

def step_assign():
    """Only fills a gap or replaces an OLD milestone; a stage chosen by hand is kept."""
    ms, pl, muts = milestones(), plan(), []
    for n, i in issues().items():
        now = (i["milestone"] or {}).get("title")
        if n in pl and now not in STAGES:
            mid = ms.get(pl[n]["milestone"], {}).get("node_id")
            if APPLY and not mid: sys.exit("run the milestones step first")
            muts.append('updateIssue(input:{id:"%s",milestoneId:"%s"}){issue{number}}' % (i["id"], mid))
    batch(muts, "milestone on issue")

def step_close_old():
    for t, m in milestones().items():
        if t in OLD and m["state"] == "open":
            print(("close " if not m["open_issues"] else "SKIP, still has open issues: ") + t)
            if APPLY and not m["open_issues"]:
                gh("api", "-X", "PATCH", f"repos/{ORG}/{REPO}/milestones/{m['number']}", "-f", "state=closed")

def step_board():
    p = board()
    want = opts(STATUS, p["fields"]["Status"]["options"])       # ids kept, so no card loses its status
    if [o["name"] for o in want] != [o["name"] for o in p["fields"]["Status"]["options"]]:
        print("Status choices ->", [o["name"] for o in want])
        if APPLY: gql("mutation($f:ID!,$o:[ProjectV2SingleSelectFieldOptionInput!]){updateProjectV2Field(input:{fieldId:$f,singleSelectOptions:$o}){clientMutationId}}", f=p["fields"]["Status"]["id"], o=want)
    for name, rows in FIELDS.items():
        if name not in p["fields"]:
            print("create field", name)
            if APPLY: gql("mutation($p:ID!,$n:String!,$o:[ProjectV2SingleSelectFieldOptionInput!]){createProjectV2Field(input:{projectId:$p,dataType:SINGLE_SELECT,name:$n,singleSelectOptions:$o}){clientMutationId}}", p=p["id"], n=name, o=opts(rows))

def step_items():
    pid, on = board()["id"], items()
    batch(['addProjectV2ItemById(input:{projectId:"%s",contentId:"%s"}){item{id}}' % (pid, i["id"])
           for n, i in issues().items() if n not in on], "add to board")

def step_seed():
    """First fill of Status, Priority and Area. Priority/Area: blanks only. Status: only
    from blank or Todo, and never to Done (Done closes the issue). Run once, at set-up."""
    p, pl, muts = board(), plan(), []
    if APPLY and not set(FIELDS) <= set(p["fields"]): sys.exit("run the board step first")
    for n, it in items().items():
        if n not in pl or it["content"]["state"] != "OPEN": continue
        for f in ("Status", "Priority", "Area"):
            now, want = (it[f.lower()] or {}).get("name"), pl[n][f.lower()]
            if want == now or want == "Done" or now not in ((None, "Todo") if f == "Status" else (None,)): continue
            fld = p["fields"].get(f, {"id": "?", "options": []})
            oid = {o["name"]: o["id"] for o in fld["options"]}.get(want)
            if APPLY and not oid: sys.exit(f"no choice {want!r} in {f}")
            muts.append('updateProjectV2ItemFieldValue(input:{projectId:"%s",itemId:"%s",fieldId:"%s",value:{singleSelectOptionId:"%s"}}){clientMutationId}' % (p["id"], it["id"], fld["id"], oid))
    batch(muts, "board values")

def step_parents():
    iss, pl = issues(), plan()
    batch(['addSubIssue(input:{issueId:"%s",subIssueId:"%s"}){clientMutationId}' % (iss[int(r["add_parent"])]["id"], iss[n]["id"])
           for n, r in pl.items() if r["add_parent"] and n in iss and int(r["add_parent"]) in iss and not iss[n]["parent"]], "sub-issue links")

def step_views():
    have = {v["name"] for v in board()["views"]["nodes"]}
    hdr = ["-H", "X-GitHub-Api-Version: 2026-03-10"]
    ids = {f["name"]: f["id"] for f in gh("api", *hdr, f"orgs/{ORG}/projectsV2/{NUM}/fields?per_page=100")}
    cols = [ids[c] for c in ("Title", "Status", "Priority", "Area", "Milestone", "Parent issue", "Sub-issues progress") if c in ids]
    first = 'milestone:"1. Backend","2. Web app and admin"'
    views = [("Roadmap by stage", "table", "is:open", "Milestone", None), ("Now", "board", f"is:open {first}", None, "Status"),
             ("Waiting on owner", "table", 'is:open status:"Waiting on owner"', "Milestone", None),
             ("Built, to check or release", "table", "is:open status:Built", "Milestone", None),
             ("Apple", "board", 'is:open milestone:"3. Apple app up to standard","4. Real-use testing and TestFlight"', None, "Status"),
             ("By area", "table", "is:open", "Area", None),
             ("Needs sorting", "table", "is:open no:milestone", None, None)]
    for name, layout, flt, group, column in views:
        if name in have: continue
        print("create view", name)
        b = {"name": name, "layout": layout, "filter": flt, "visible_fields": cols}
        if group: b["group_by"] = [ids[group]] if group in ids else []
        if column: b["vertical_group_by"] = [ids[column]]
        if APPLY: gh("api", *hdr, "-X", "POST", f"orgs/{ORG}/projectsV2/{NUM}/views", "--input", "-", body=b)

def step_check():
    iss, on, bad = issues(), items(), 0
    def show(what, ns):
        nonlocal bad
        bad += len(ns)
        print(f"{len(ns):4} {what}" + (": " + " ".join(f"#{n}" for n in sorted(ns)[:40]) if ns else ""))
    show("open issues without a stage", [n for n, i in iss.items() if (i["milestone"] or {}).get("title") not in STAGES])
    show("open issues not on the board", [n for n in iss if n not in on])
    show("open issues without Priority or Area", [n for n in iss if n in on and not (on[n]["priority"] and on[n]["area"])])
    show("open issues marked Done", [n for n in iss if n in on and (on[n]["status"] or {}).get("name") == "Done"])
    show("closed issues not marked Done", [n for n, r in on.items() if r["content"]["state"] == "CLOSED" and (r["status"] or {}).get("name") != "Done"])
    sys.exit(1 if bad else 0)

if __name__ == "__main__":
    step = globals().get("step_" + (sys.argv[1] if len(sys.argv) > 1 else "").replace("-", "_"))
    step() if step else sys.exit(__doc__)
```
<!-- end script -->
