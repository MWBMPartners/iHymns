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
