#!/usr/bin/env python3
"""
docs_lint.py — do the trackers TELL THE TRUTH about the git history?

The repo's own trail shows the failure mode this guards against
(`03906fb` "the previous docs commit shipped before the status script applied"):
a tracker row marked COMPLETE with a hash that does not exist, was never pushed,
or sits in the wrong order; a session "complete" with unticked acceptance boxes;
the board saying DONE while a tracker row is still PENDING. Each of those makes
the next session start from a lie. Run this before every docs commit and after a
phase close.

usage:
  docs_lint.py                 the active phase (first board row that is not DONE)
  docs_lint.py --phase N       a specific phase (e.g. to re-verify a closed phase)
  docs_lint.py --all           every phase that has a breakdown doc (INFO hidden unless --verbose;
                               expect four legacy FAILs in closed phases: hash-less 1.12/3.12, unticked 5.3/5.9)

exit 0 = no FAIL · 1 = at least one FAIL. WARN = something to fix or consciously accept.
Run as:  python3 -I docs_lint.py
"""
import glob
import os
import re
import subprocess
import sys

FAIL, WARN, INFO = "FAIL", "WARN", "INFO"
findings = []


def find_root():
    """Repo root: $NONDON_REPO, else walk up from the script dir / the PWD checking each dir and its nondon/ child."""
    def is_repo(d):
        return os.path.isfile(os.path.join(d, "docs", "CURRENT-STATUS.md")) and os.path.isfile(os.path.join(d, "composer.json"))
    if os.environ.get("NONDON_REPO") and is_repo(os.environ["NONDON_REPO"]):
        return os.environ["NONDON_REPO"]
    for start in (os.path.dirname(os.path.abspath(__file__)), os.getcwd()):
        d = start
        while True:
            if is_repo(d):
                return d
            if is_repo(os.path.join(d, "nondon")):      # a clone in a nondon/ child (z.ai project layout)
                return os.path.join(d, "nondon")
            parent = os.path.dirname(d)
            if parent == d:
                break
            d = parent
    return os.path.join(os.getcwd(), "nondon")


ROOT = find_root()


def add(level, where, msg):
    findings.append((level, where, msg))


def git(*args):
    r = subprocess.run(["git", "-C", ROOT] + list(args), capture_output=True, text=True, errors="replace")
    return r.returncode, r.stdout.strip()


def read(path):
    with open(os.path.join(ROOT, path), encoding="utf-8", errors="replace") as fh:
        return fh.read()


def lines_of(path):
    return read(path).split("\n")


def active_phases():
    """[(phase_number, breakdown_path_or_None, gate_path_or_None)] for the requested scope."""
    if "--all" in sys.argv:
        nums = sorted({int(m.group(1)) for p in glob.glob(os.path.join(ROOT, "docs", "*-phase-*-session-breakdown.md"))
                       for m in [re.search(r"-phase-(\d+)-session-breakdown", p)] if m})
    elif "--phase" in sys.argv:
        nums = [int(sys.argv[sys.argv.index("--phase") + 1])]
    else:
        text = read("docs/CURRENT-STATUS.md")
        board = re.search(r"^## ERP phase board\n(.*?)(?=^## )", text, flags=re.S | re.M)
        nums = []
        if board:
            for row in board.group(1).split("\n"):
                cells = [c.strip() for c in row.split("|")]
                if len(cells) > 4 and cells[1].isdigit() and not re.search(r"\bDONE\b", cells[3]):
                    nums = [int(cells[1])]
                    break
    out = []
    for n in nums:
        bd = glob.glob(os.path.join(ROOT, "docs", f"*-phase-{n}-session-breakdown.md"))
        gate = glob.glob(os.path.join(ROOT, "docs", f"*-phase-{n}-pre-implementation-safety-review.md"))
        out.append((n, os.path.relpath(bd[0], ROOT) if bd else None, os.path.relpath(gate[0], ROOT) if gate else None))
    return out


def tracker_rows(bd):
    """[(session_id, title, status, commit, line_no)] — ONLY rows inside the `## Progress Tracker` section
    (the §3 overview tables look row-shaped too; never read outside the tracker)."""
    rows, inside = [], False
    for i, line in enumerate(lines_of(bd)):
        if line.startswith("## "):
            inside = line.startswith("## Progress Tracker")
            continue
        if not inside or not line.startswith("|"):
            continue
        m = re.match(r"^\|\s*(\d+\.\d+)\s+(.*?)\s*\|\s*([^|]+?)\s*\|\s*([^|]*?)\s*\|", line)
        if m:
            rows.append((m.group(1), m.group(2), m.group(3), m.group(4), i + 1))
    return rows


def section_range(bd, sid):
    """(start_line, end_line) 0-based, half-open, of `## Session <sid>:` or None."""
    ls = lines_of(bd)
    start = next((i for i, l in enumerate(ls) if re.match(rf"^## Session {re.escape(sid)}:", l)), None)
    if start is None:
        return None
    end = next((i for i in range(start + 1, len(ls)) if ls[i].startswith("## ")), len(ls))
    return start, end


def hash_exists(h):
    rc, _ = git("rev-parse", "--verify", "-q", h + "^{commit}")
    return rc == 0


def check_phase(n, bd, gate):
    status_text = read("docs/CURRENT-STATUS.md")
    row = re.search(rf"^\|\s*{n}\s*\|.*$", status_text, flags=re.M)
    closed = bool(row and re.search(r"\bDONE\b", row.group(0)))
    style = INFO if closed else WARN     # style drift in a CLOSED phase is history, not a to-do
    legacy = " (closed phase — legacy drift; report it, do not silently rewrite a closed phase's docs)" if closed else ""
    if not bd:
        if gate:
            add(FAIL, gate, f"Phase {n} has a gate doc but no session breakdown doc")
        return
    rows = tracker_rows(bd)
    if not rows:
        add(FAIL, bd, "no Progress Tracker rows found (expected `| N.M title | STATUS | hash |`)")
        return
    complete = [r for r in rows if r[2].upper() == "COMPLETE"]
    open_ = [r for r in rows if r[2].upper() != "COMPLETE"]
    header = next((l for l in lines_of(bd) if l.startswith("**Status:**")), "")
    # ---- statuses / order / hashes
    seen_complete = False
    for sid, title, status, commit, line in rows:
        if status.upper() not in ("COMPLETE", "PENDING", "AUTHORED (NOT RUN)", "IN PROGRESS"):
            add(style, f"{bd}:{line}", f"unknown tracker status '{status}' — use COMPLETE | PENDING | IN PROGRESS | AUTHORED (NOT RUN)")
        if status.upper() != "COMPLETE":
            if seen_complete:
                add(FAIL, f"{bd}:{line}", f"Session {sid} is {status} but an earlier row is already COMPLETE — sessions run in order")
            continue
        seen_complete = True
        m = re.search(r"\b[0-9a-f]{7,40}\b", commit)
        if not m:
            add(FAIL, f"{bd}:{line}", f"Session {sid} marked COMPLETE without a commit hash")
            continue
        h = m.group(0)
        if not hash_exists(h):
            add(FAIL, f"{bd}:{line}", f"Session {sid} commit {h} does not exist in this repository (typo, or never committed here)")
            continue
        rc, _ = git("merge-base", "--is-ancestor", h, "HEAD")
        if rc != 0:
            add(FAIL, f"{bd}:{line}", f"Session {sid} commit {h} is not an ancestor of HEAD (unmerged branch or rewritten history)")
        rc, remote = git("branch", "-r", "--contains", h)
        if not remote:
            add(WARN, f"{bd}:{line}", f"Session {sid} commit {h} is on no remote branch — NOT pushed")
        elif "origin/main" not in remote:
            add(WARN, f"{bd}:{line}", f"Session {sid} commit {h} is not on origin/main (on: {remote.replace(chr(10), ', ')})")
        # ---- acceptance criteria must all be ticked
        rng = section_range(bd, sid)
        if not rng:
            add(FAIL, bd, f"tracker row {sid} is COMPLETE but the doc has no `## Session {sid}:` section")
            continue
        ls = lines_of(bd)[rng[0]:rng[1]]
        try:
            ci = next(i for i, l in enumerate(ls) if l.startswith("### Acceptance criteria"))
        except StopIteration:
            add(style, f"{bd}:{rng[0] + 1}", f"Session {sid} has no `### Acceptance criteria — Session {sid}` block")
            ci = None
        if ci is not None:
            cj = next((i for i in range(ci + 1, len(ls)) if ls[i].startswith("### ")), len(ls))
            crit = ls[ci:cj]
            unticked = [rng[0] + ci + 1 + k for k, l in enumerate(crit) if l.startswith("- [ ]")]
            if unticked:
                add(FAIL, f"{bd}:{unticked[0]}", f"Session {sid} is COMPLETE but {len(unticked)} acceptance box(es) unticked (line(s) {unticked[:5]}) — tick only what is proven; otherwise the row is not COMPLETE{legacy}")
            if not any(l.startswith("- [") for l in crit):
                add(style, f"{bd}:{rng[0] + ci + 1}", f"Session {sid} acceptance criteria has no checklist items")
        if not any(l.startswith("### Execution notes") for l in ls):
            add(style, f"{bd}:{rng[0] + 1}", f"Session {sid} is COMPLETE without `### Execution notes` (the precedent: record what the implementation taught)")
    # ---- header / board / roadmap consistency
    if not complete:
        pass
    elif open_:
        if re.search(r"COMPLETE", header) and not re.search(r"PLANNING|PENDING|IN PROGRESS", header):
            add(style, bd, "header Status says COMPLETE but tracker rows are still open")
    else:
        if not re.search(r"\bCOMPLETE\b", header):
            add(style, bd, "every tracker row is COMPLETE but the header Status line does not say so")
        if gate and not re.search(r"GATE VERDICT", read(gate)):
            add(style, gate, "no `GATE VERDICT` line in the gate document")
        board_row = re.search(rf"^\|\s*{n}\s*\|.*$", status_text, flags=re.M)
        if board_row and not re.search(r"\bDONE\b", board_row.group(0)):
            add(WARN, "docs/CURRENT-STATUS.md", f"Phase {n}: every tracker row COMPLETE but the phase-board row is not DONE — closure pending (board → DONE, next actions → next planning gate)")
        roadmap = read("docs/11-development-roadmap.md")
        if not re.search(rf"PHASE {n} IMPLEMENTATION COMPLETE", roadmap):
            add(style, "docs/11-development-roadmap.md", f"every tracker row COMPLETE but no 'PHASE {n} IMPLEMENTATION COMPLETE' line — closure pending")
    if open_ and complete:
        board_row = re.search(rf"^\|\s*{n}\s*\|.*$", status_text, flags=re.M)
        if board_row and re.search(r"\bDONE\b", board_row.group(0)):
            add(FAIL, "docs/CURRENT-STATUS.md", f"Phase {n} board row says DONE but {len(open_)} tracker row(s) are still open: {[r[0] for r in open_][:6]}")
    # ---- gate row vs gate doc
    gate_rows = [r for r in rows if r[0].endswith(".0")]
    if gate_rows:
        g = gate_rows[0]
        if g[2].upper() == "COMPLETE" and not gate:
            add(FAIL, f"{bd}:{g[4]}", "the GATE row is COMPLETE but no pre-implementation safety review doc exists")
        if g[2].upper() != "COMPLETE" and gate:
            add(style, f"{bd}:{g[4]}", f"gate doc {gate} exists but the gate row is {g[2]}")
    # ---- required skeleton sections
    for h in ("## 1. Purpose", "## 2. Session Execution Rules", "## 3. Session Overview", "### 3.7", "### 3.8", "## Appendix A", "## Appendix B"):
        if h not in read(bd):
            add(style, bd, f"missing section `{h}` (the docs/12–27 breakdown pattern)")
    for sid, title, status, commit, line in rows:
        rng = section_range(bd, sid)
        if not rng:
            add(FAIL, f"{bd}:{line}", f"tracker row {sid} has no `## Session {sid}:` section")
            continue
        ls = lines_of(bd)[rng[0]:rng[1]]
        for h in ("### Deliverables", f"### Acceptance criteria — Session {sid}"):
            if not any(l.startswith(h) for l in ls):
                add(style, f"{bd}:{rng[0] + 1}", f"Session {sid}: missing `{h}`")
    # ---- CURRENT-STATUS hash sanity (typo'd hashes are the classic silent failure)
    hashes = set(re.findall(r"`([0-9a-f]{7,40})`", status_text))
    for h in sorted(hashes):
        if not hash_exists(h):
            add(WARN, "docs/CURRENT-STATUS.md", f"mentions commit {h} which does not exist in this repository (shallow clone, typo, or unpushed)")
    # ---- reserved numbers
    reserved = sorted(set(re.findall(r"docs/(\d\d)-phase-%d-pre-implementation-safety-review" % n, read(bd))))
    for num in reserved:
        if not gate:
            add(INFO, bd, f"gate doc reserved as docs/{num} (file not yet written)")
    adrs_recorded = set(re.findall(r"^## ADR-(\d{3})", read("docs/10-architecture-decisions.md"), flags=re.M))
    reserved_adrs = sorted(set(re.findall(r"ADR-(\d{3})", read(bd))) - adrs_recorded)
    if reserved_adrs:
        add(INFO, bd, f"ADRs cited by the plan but not yet recorded in docs/10: {['ADR-' + a for a in reserved_adrs]}")



def main():
    targets = active_phases()
    if not targets:
        print("no phase to lint (every board row reads DONE, or no breakdown doc exists)")
        return 0
    for n, bd, gate in targets:
        check_phase(n, bd, gate)
    order = {FAIL: 0, WARN: 1, INFO: 2}
    verbose = "--verbose" in sys.argv
    show_info = verbose or "--all" not in sys.argv     # --all over CLOSED phases would drown the signal in INFO
    for level, where, msg in sorted(findings, key=lambda f: (order[f[0]], f[1])):
        if level == INFO and not show_info:
            continue
        print(f"[{level}] {where} — {msg}")
    counts = {k: sum(1 for f in findings if f[0] == k) for k in order}
    scope = ", ".join(f"Phase {n}" for n, _, _ in targets)
    print(f"\n{scope}: {counts[FAIL]} FAIL · {counts[WARN]} WARN · {counts[INFO]} INFO")
    return 1 if counts[FAIL] else 0


if __name__ == "__main__":
    sys.exit(main())
