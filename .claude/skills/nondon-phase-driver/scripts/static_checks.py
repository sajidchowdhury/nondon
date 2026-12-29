#!/usr/bin/env python3
"""
static_checks.py — what can be proven WITHOUT a PHP runtime, plus the guards that
must hold in EVERY environment before a commit.

Why this exists: agent sandboxes often have no PHP/PostgreSQL, and CLAUDE.md's
iron rule 8 says "never claim green without evidence". These checks do not
replace the suite. They catch the mechanical classes of mistake a no-PHP session
can still catch on its own:

  secrets staged · debug leftovers · weakened or deleted tests · SQLite in tests
  unbalanced Blade directives / HTML tags / PHP delimiters · count()+1 serials
  duplicate advisory-lock offsets or migration numbers · DB-clock timestamps in
  migrations · new @deferred notes without a roadmap touch · unrecorded ADR cites

usage:
  static_checks.py                      staged files; if none → worktree vs HEAD (+ untracked)
  static_checks.py --range A..B         a commit range (reviewing a past session)
  static_checks.py --files PATH ...     explicit files (each treated as fully added)
  static_checks.py --global             only the whole-repo guards (advisory offsets, migration numbers)
  static_checks.py --all                whole repo: the guards + Blade/PHP delimiter balance of EVERY tracked
                                        view and PHP file (slow-ish; proves HEAD is balanced without PHP)

exit 0 = no FAIL · 1 = at least one FAIL. WARN/INFO never change the exit code,
but every WARN must be fixed or answered in the commit message.
Run as:  python3 -I static_checks.py   (the repo is untrusted input).
"""
import os
import re
import subprocess
import sys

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
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

FAIL, WARN, INFO = "FAIL", "WARN", "INFO"
findings = []


def add(level, where, msg):
    findings.append((level, where, msg))


def run_git(*args):
    r = subprocess.run(["git", "-C", ROOT] + list(args), capture_output=True, text=True, errors="replace")
    return r.returncode, r.stdout


# --------------------------------------------------------------------------- change collection
class Change:
    def __init__(self, path, status):
        self.path, self.status = path, status
        self.added, self.removed = [], []   # (line_no, text)
        self.text = None                     # new content when available

    def exists_now(self):
        return self.status != "D"


def parse_unified(diff, change):
    """Fill change.added / change.removed from `git diff -U0` output for ONE file."""
    new_line = 0
    in_hunk = False
    for raw in diff.split("\n"):
        if raw.startswith("@@"):
            m = re.search(r"\+(\d+)(?:,(\d+))?", raw)
            new_line = int(m.group(1)) if m else 0
            in_hunk = True
            if raw.rstrip().endswith(" 0 @@") or re.search(r"\+\d+,0 @@", raw):
                pass
            continue
        if not in_hunk:
            continue
        if raw.startswith("+"):
            change.added.append((new_line, raw[1:]))
            new_line += 1
        elif raw.startswith("-"):
            change.removed.append((None, raw[1:]))
        elif raw.startswith("\\"):
            continue
        else:
            new_line += 1


def content_of(path, status):
    """New content: staged blob first, else the file on disk."""
    if status == "D":
        return None
    if status == "A" or status == "M":
        rc, out = run_git("show", ":" + path)
        if rc == 0:
            return out
    p = os.path.join(ROOT, path)
    if os.path.isfile(p):
        with open(p, encoding="utf-8", errors="replace") as fh:
            return fh.read()
    return None


def collect(argv):
    if "--all" in argv:
        out = []
        rc, files = run_git("ls-files", "resources/views", "app", "routes", "database", "config", "tests")
        for f in files.split():
            if not (f.endswith(".blade.php") or f.endswith(".php")):
                continue
            c = Change(f, "M")
            c.text = content_of(f, "M") or ""
            out.append(c)
        return out
    if "--files" in argv:
        i = argv.index("--files")
        files = argv[i + 1:]
        out = []
        for f in files:
            c = Change(f, "A")
            c.text = content_of(f, "M") or ""
            c.added = [(n + 1, l) for n, l in enumerate(c.text.split("\n"))]
            out.append(c)
        return out
    if "--range" in argv:
        i = argv.index("--range")
        rng = argv[i + 1]
        rc, names = run_git("diff", "--name-status", "--no-renames", rng)
        out = []
        for line in names.splitlines():
            if not line.strip():
                continue
            st, path = line.split("\t", 1)
            c = Change(path, st[0])
            rc, diff = run_git("diff", "-U0", "--no-color", rng, "--", path)
            parse_unified(diff, c)
            if st != "D":
                rc, show = run_git("show", f"{rng.split('..')[-1]}:{path}")
                c.text = show if rc == 0 else None
            out.append(c)
        return out
    if "--global" in argv:
        return []
    rc, staged = run_git("diff", "--cached", "--name-status", "--no-renames")
    if staged.strip():
        out = []
        for line in staged.splitlines():
            st, path = line.split("\t", 1)
            c = Change(path, st[0])
            rc, diff = run_git("diff", "--cached", "-U0", "--no-color", "--", path)
            parse_unified(diff, c)
            c.text = content_of(path, c.status)
            out.append(c)
        return out
    rc, dirty = run_git("diff", "--name-status", "--no-renames", "HEAD")
    rc2, untracked = run_git("ls-files", "--others", "--exclude-standard")
    out = []
    for line in dirty.splitlines():
        st, path = line.split("\t", 1)
        c = Change(path, st[0])
        rc, diff = run_git("diff", "-U0", "--no-color", "HEAD", "--", path)
        parse_unified(diff, c)
        c.text = content_of(path, c.status)
        out.append(c)
    for path in untracked.splitlines():
        if not path.strip():
            continue
        c = Change(path, "A")
        c.text = content_of(path, "M") or ""
        c.added = [(n + 1, l) for n, l in enumerate(c.text.split("\n"))]
        out.append(c)
    return out


# --------------------------------------------------------------------------- lexers
def strip_blade_comments(src):
    return re.sub(r"\{\{--.*?--\}\}", lambda m: "\n" * m.group(0).count("\n"), src, flags=re.S)


BLADE_OPENERS = {
    "if": ("endif",), "hasSection": ("endif",), "sectionMissing": ("endif",),
    "unless": ("endunless",), "while": ("endwhile",), "for": ("endfor",),
    "foreach": ("endforeach",), "forelse": ("endforelse",), "switch": ("endswitch",),
    "section": ("endsection", "show", "overwrite"), "push": ("endpush",), "prepend": ("endprepend",),
    "once": ("endonce",), "can": ("endcan",), "cannot": ("endcannot",), "auth": ("endauth",),
    "guest": ("endguest",), "isset": ("endisset",), "is": ("endis",), "env": ("endenv",),
    "production": ("endproduction",), "error": ("enderror",), "fragment": ("endfragment",),
    "verbatim": ("endverbatim",), "php": ("endphp",), "component": ("endcomponent",),
    "slot": ("endslot",), "alert": ("endalert",),
}
CLOSERS = {c: o for o, cs in BLADE_OPENERS.items() for c in cs}
INLINE_WITH_COMMA = {"section", "slot"}   # @section('t', 'v') / @slot('x', $default) close themselves
DIRECTIVE_RE = re.compile(r"(?<![@\w])@([A-Za-z_]\w*)(\()?")


def args_of(src, i):
    """src[i] is '(' → (args_text, index_after_closing_paren); quote-aware."""
    depth, q, j = 0, None, i
    n = len(src)
    while j < n:
        ch = src[j]
        if q:
            if ch == "\\":
                j += 2
                continue
            if ch == q:
                q = None
        elif ch in "\"'":
            q = ch
        elif ch == "(":
            depth += 1
        elif ch == ")":
            depth -= 1
            if depth == 0:
                return src[i + 1:j], j + 1
        j += 1
    return src[i + 1:], n


def top_level_comma(args):
    depth, q = 0, None
    for ch in args:
        if q:
            if ch == q:
                q = None
        elif ch in "\"'":
            q = ch
        elif ch in "([{" :
            depth += 1
        elif ch in ")]}":
            depth -= 1
        elif ch == "," and depth == 0:
            return True
    return False


IF_FAMILY = ("if", "unless", "hasSection", "sectionMissing", "can", "cannot", "auth", "guest",
             "isset", "is", "env", "production", "error")            # every one compiles to `if (...):`
DISTINCT_CLOSER = {"unless": "endunless", "can": "endcan", "cannot": "endcannot", "auth": "endauth",
                   "guest": "endguest", "isset": "endisset", "is": "endis", "env": "endenv",
                   "production": "endproduction", "error": "enderror"}
IF_CLOSERS = ("endif", "endunless", "endcan", "endcannot", "endauth", "endguest",
              "endisset", "endis", "endenv", "endproduction", "enderror")   # every one compiles to `endif;`


def blade_balance(src):
    """Returns (hard, style). hard = a compile-level imbalance; style = valid Blade with mixed closers."""
    src = strip_blade_comments(src)
    opens = {k: 0 for k in BLADE_OPENERS}
    closes = {k: 0 for k in CLOSERS}
    for m in DIRECTIVE_RE.finditer(src):
        name, paren = m.group(1), m.group(2)
        if name in BLADE_OPENERS:
            if paren:
                args, _ = args_of(src, m.end() - 1)
                if name in INLINE_WITH_COMMA and top_level_comma(args):
                    continue                         # inline form — no closer
                if name == "php":
                    continue                         # @php(expr) — inline, no @endphp
            opens[name] += 1
        elif name in CLOSERS:
            closes[name] += 1
    hard, style = [], []
    fam_open = sum(opens[k] for k in IF_FAMILY)
    fam_close = sum(closes[k] for k in IF_CLOSERS)
    if fam_open != fam_close:
        closers_txt = " + ".join(f"@{x} ×{closes[x]}" for x in IF_CLOSERS if closes[x]) or "no closer (×0)"
        hard.append("if-family " + " + ".join(f"@{k} ×{opens[k]}" for k in IF_FAMILY if opens[k]) + " vs " + closers_txt)
    else:
        # only openers with a DISTINCT closer can be "mixed": @can … @endif is valid but inconsistent
        style = [f"@{k} ×{opens[k]} vs @{c} ×{closes[c]} — a block opened with @{k} is closed by another if-family closer"
                 for k, c in DISTINCT_CLOSER.items() if opens[k] != closes[c]]
        if style:
            style = ["closers mixed inside the if-family (" + "; ".join(style) +
                     ") — valid Blade (each compiles to if/endif); keep each opener with its own closer"]

    for name, cs in BLADE_OPENERS.items():
        if name in IF_FAMILY:
            continue
        o, c = opens[name], sum(closes[x] for x in cs)
        if (o or c) and o != c:
            hard.append(f"@{name} ×{o} vs " + " + ".join(f"@{x} ×{closes[x]}" for x in cs))
    return hard, style


VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"}


def html_tag_balance(src):
    """Heuristic: returns [(line, msg)]. Blade `{{ }}` bodies are blanked first."""
    src = strip_blade_comments(src)
    src = re.sub(r"\{\{.*?\}\}", lambda m: " " * len(m.group(0)), src, flags=re.S)
    out, stack, i, line, n = [], [], 0, 1, len(src)
    while i < n:
        c = src[i]
        if c == "\n":
            line += 1
        if src.startswith("<!--", i):
            j = src.find("-->", i)
            end = n if j < 0 else j + 3
            line += src.count("\n", i, end)
            i = end
            continue
        if c == "<" and i + 1 < n and (src[i + 1].isalpha() or src[i + 1] == "/"):
            j = i + 1
            closing = src[j] == "/"
            if closing:
                j += 1
            m = re.match(r"[A-Za-z][\w:.\-]*", src[j:])
            if not m:
                i += 1
                continue
            name = m.group(0)
            j += len(name)
            q = None
            while j < n:
                ch = src[j]
                if q:
                    if ch == "\\":
                        j += 2
                        continue
                    if ch == q:
                        q = None
                elif ch in "\"'":
                    q = ch
                elif ch == ">":
                    break
                if ch == "\n":
                    line += 1
                j += 1
            attrs = src[i + 1 + len(name) + (1 if closing else 0):j]
            selfclose = attrs.rstrip().endswith("/")
            if not closing and not selfclose and name.lower() in ("script", "style"):
                # raw-text element: its body is JS/CSS, not markup — jump to the matching close tag
                close_m = re.compile(r"</" + name.lower() + r"\s*>", re.I).search(src, j + 1)
                end = n if not close_m else close_m.end()
                line += src.count("\n", i, end)
                i = end
                continue
            if closing:
                if stack and stack[-1][0].lower() == name.lower():
                    stack.pop()
                else:
                    hits = [k for k, (nm, _) in enumerate(stack) if nm.lower() == name.lower()]
                    if hits:
                        out.append((line, f"</{name}> closes <{stack[hits[-1]][0]}> opened at line {stack[hits[-1]][1]} while inner tags are still open"))
                        del stack[hits[-1]:]
                    else:
                        out.append((line, f"stray </{name}>"))
            elif not selfclose and name.lower() not in VOID:
                stack.append((name, line))
            i = j + 1
            continue
        i += 1
    for name, l in stack:
        out.append((l, f"<{name}> never closed"))
    return out


def php_balance(src):
    """Strings, comments, heredocs and attributes skipped; returns [(line, msg)]."""
    pairs = {"}": "{", ")": "(", "]": "["}
    stack, errs, i, line, n = [], [], 0, 1, len(src)
    heredoc = re.compile(r"<<<[ \t]*(?:'(?P<now>[A-Za-z_]\w*)'|\"(?P<her>[A-Za-z_]\w*)\"|(?P<bid>[A-Za-z_]\w*))[ \t]*\r?\n")
    while i < n:
        c = src[i]
        if c == "\n":
            line += 1
        if c == "#" and i + 1 < n and src[i + 1] == "[":          # PHP 8 attribute #[...] — skip the whole bracket
            depth, q, j = 0, None, i + 1
            while j < n:
                ch = src[j]
                if q:
                    if ch == "\\":
                        j += 2
                        continue
                    if ch == q:
                        q = None
                elif ch in "\"'":
                    q = ch
                elif ch == "[":
                    depth += 1
                elif ch == "]":
                    depth -= 1
                    if depth == 0:
                        break
                elif ch == "\n":
                    line += 1
                j += 1
            i = j + 1
            continue
        if src.startswith("//", i) or c == "#":
            j = src.find("\n", i)
            i = n if j < 0 else j
            continue
        if src.startswith("/*", i):
            j = src.find("*/", i + 2)
            end = n if j < 0 else j + 2
            line += src.count("\n", i, end)
            i = end
            continue
        m = heredoc.match(src, i)
        if m:
            marker = m.group("now") or m.group("her") or m.group("bid")
            endm = re.search(r"(?m)^[ \t]*" + re.escape(marker) + r"\b", src[m.end():])
            end = n if not endm else m.end() + endm.end()
            line += src.count("\n", i, end)
            i = end
            continue
        if c == "'" or c == '"':
            q = c
            j = i + 1
            while j < n and src[j] != q:
                if src[j] == "\\":
                    j += 1
                j += 1
            line += src.count("\n", i, j + 1)
            i = j + 1
            continue
        if c == "`":
            j = src.find("`", i + 1)
            end = n if j < 0 else j + 1
            line += src.count("\n", i, end)
            i = end
            continue
        if c in "{([":
            stack.append((c, line))
        elif c in "})]":
            if stack and stack[-1][0] == pairs[c]:
                stack.pop()
            else:
                errs.append((line, f"unmatched '{c}'"))
        i += 1
    for ch, l in stack:
        errs.append((l, f"unclosed '{ch}'"))
    return errs


# --------------------------------------------------------------------------- checks
SECRET_ENV = re.compile(r"(^|/)\.env(\.[\w]+)?$")
SECRET_LINE = [
    re.compile(r"APP_KEY=base64:[A-Za-z0-9+/=]{16,}"),
    re.compile(r"-----BEGIN (RSA |OPENSSH |EC |DSA )?PRIVATE KEY-----"),
    re.compile(r"\b(ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{22,})\b"),
    re.compile(r"\bAKIA[0-9A-Z]{16}\b"),
]
DEBUG = re.compile(r"\b(dd|dump|ray|var_dump|ld)\s*\(|\bdie\s*\(|\bexit\s*\(")
COMMENT = re.compile(r"^\s*(//|\*|#|/\*|--|<!--|\{\{--)")
TEST_REMOVED = re.compile(r"\b(it|test|expect|describe|beforeEach|afterEach|beforeEach)\s*\(|->assert\w*\s*\(")
TEST_WEAKENED = re.compile(r"->skip\s*\(|markTestSkipped|expectNotToPerformAssertions|->todo\s*\(")
SQLITE = re.compile(r"sqlite|:memory:", re.I)
COUNT_PLUS_ONE = re.compile(r"->count\(\)\s*\+\s*1\b")
OFFBRAND = re.compile(r"\b(?:bg|text|border|ring|from|to|via|fill|stroke|divide|outline|shadow|accent|caret|decoration)-"
                     r"(?:indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]{2,3}\b")   # = the repo's own structural-guard definition
INLINE_JS = re.compile(r"\s(on(click|change|submit|input|load|error|key(down|up|press))=|wire:confirm\b)")
DEFERRED = re.compile(r"@deferred\(([^)]*)\)")
ADR_REF = re.compile(r"ADR-(\d{3})")
MIGRATION_NUM = re.compile(r"^(\d{4}_\d{2}_\d{2})_(\d{6})_[a-z0-9_]+\.php$")
DB_CLOCK = re.compile(r"->useCurrent\(\)|CURRENT_TIMESTAMP|DB::raw\(\s*'NOW\(\)|DEFAULT now\(\)", re.I)
LOCK_OFFSET = re.compile(r"LOCK_OFFSET\s*=\s*(\d{6,})|pg_advisory_xact_lock\(\s*(\d{6,})")


def under(path, *prefixes):
    return any(path == p or path.startswith(p + "/") for p in prefixes)


def recorded_adrs():
    p = os.path.join(ROOT, "docs/10-architecture-decisions.md")
    try:
        with open(p, encoding="utf-8", errors="replace") as fh:
            return set(re.findall(r"^## ADR-(\d{3})", fh.read(), flags=re.M))
    except OSError:
        return set()


def global_guards():
    # duplicate advisory-lock offsets — two number services on one offset = serial collisions
    offsets = {}
    rc, files = run_git("ls-files", "app")
    for f in files.split():
        if not f.endswith(".php"):
            continue
        try:
            with open(os.path.join(ROOT, f), encoding="utf-8", errors="replace") as fh:
                for m in LOCK_OFFSET.finditer(fh.read()):
                    offsets.setdefault(m.group(1) or m.group(2), set()).add(f)
        except OSError:
            pass
    for num, fs in sorted(offsets.items()):
        if len(fs) > 1:
            add(FAIL, "app", f"advisory-lock offset {num} is declared by more than one service: {sorted(fs)} — each number service owns ONE offset (never count()+1)")
    # duplicate / misnumbered module migrations
    rc, files = run_git("ls-files", "app/Modules")
    nums = {}
    for f in files.split():
        if "/Database/Migrations/" not in f or not f.endswith(".php"):
            continue
        m = MIGRATION_NUM.match(os.path.basename(f))
        if not m:
            add(WARN, f, "migration file name does not match 2025_01_01_NNNNNN_snake_case.php")
            continue
        nums.setdefault(m.group(2), []).append(f)
    for num, fs in sorted(nums.items()):
        if len(fs) > 1:
            add(FAIL, "migrations", f"migration number {num} used by {len(fs)} files: {fs}")
    add(INFO, "migrations", f"highest module migration number: {max(nums) if nums else 'none'}")


def check(change, adrs, touched_paths):
    p = change.path
    if SECRET_ENV.search(p) and not p.endswith((".env.example", ".env.testing")):
        add(FAIL, p, "an .env file is being committed — secrets never enter the repo")
    added = change.added
    for ln, text in added:
        for rx in SECRET_LINE:
            if rx.search(text):
                add(FAIL, f"{p}:{ln}", "secret-looking material (APP_KEY / private key / token) in an added line — never commit it; rotate if real")
                break
    code_lines = [(ln, t) for ln, t in added if not COMMENT.search(t)]
    if under(p, "app", "resources", "routes", "database"):
        for ln, text in code_lines:
            if DEBUG.search(text):
                add(FAIL, f"{p}:{ln}", f"debug leftover: {text.strip()[:80]}")
    if under(p, "resources/js"):
        for ln, text in code_lines:
            if "console.log(" in text:
                add(WARN, f"{p}:{ln}", "console.log left in JS — remove or make it intentional")
    # ---- tests (iron rule 7 / session rule 7)
    if under(p, "tests"):
        if change.status == "D":
            add(FAIL, p, "a test file is deleted — tests are never deleted; superseded behavior gets a replacement with a rationale")
        removed_tests = [t for _, t in change.removed if TEST_REMOVED.search(t)]
        if removed_tests:
            add(WARN, p, f"{len(removed_tests)} test/assertion lines removed — rule 7: every removal must be a documented replacement; say so in the commit message")
        for ln, text in code_lines:
            if TEST_WEAKENED.search(text):
                add(WARN, f"{p}:{ln}", f"possible test weakening: {text.strip()[:80]} — needs a written rationale")
            if SQLITE.search(text):
                hard = re.search(r"(DB_CONNECTION|connection|:memory:)", text, re.I)
                add(FAIL if hard else WARN, f"{p}:{ln}", f"SQLite reference in a test ({text.strip()[:60]}) — the suite runs on PostgreSQL only (iron rule 7)")
    for _, t in change.removed:
        if "lockForUpdate()" in t:
            add(WARN, p, "a lockForUpdate() call was removed — ADR-020: every mutated garment row is locked; confirm the lock moved, not vanished")
        if "afterCommit" in t or "afterCommit()" in t:
            add(WARN, p, "an after-commit dispatch marker was removed — ADR-021: domain events fire after commit only")
    if under(p, "app") or under(p, "resources") or under(p, "routes") or under(p, "database"):
        for ln, text in code_lines:
            if COUNT_PLUS_ONE.search(text):
                add(FAIL, f"{p}:{ln}", "count()+1 serial — serials come from pg_advisory_xact_lock offsets (FY 9000000, Sale 9000001, …); count()+1 races")
    dispatch_sites = [(ln, t.strip()[:70]) for ln, t in code_lines if re.search(r"\b(dispatch|event)\s*\(", t)]
    if dispatch_sites and under(p, "app"):
        add(INFO, p, f"{len(dispatch_sites)} dispatch()/event() call(s) added — ADR-021: each must fire AFTER commit, never inside the transaction")
    # ---- Blade
    if p.endswith(".blade.php") and change.text:
        hard, style = blade_balance(change.text)
        for msg in hard:
            add(FAIL, p, f"Blade directive imbalance: {msg}")
        for msg in style:
            add(WARN, p, f"Blade pairing style: {msg}")
        for ln, msg in html_tag_balance(change.text)[:6]:
            add(WARN, f"{p}:{ln}", f"HTML tag balance (heuristic): {msg}")
        for ln, text in code_lines:
            if INLINE_JS.search(text):
                add(WARN, f"{p}:{ln}", "inline JS handler / wire:confirm — the kit convention is x-ui.confirm and Alpine state")
        brand = [ln for ln, t in added if OFFBRAND.search(t)]
        if len(brand) >= 3:
            add(WARN, p, f"{len(brand)} off-brand color utilities added (lines {brand[:6]}) — use the kit's token classes; ignore only if deliberate")
    # ---- PHP delimiter balance (not for Blade, which mixes HTML)
    if p.endswith(".php") and change.text and not under(p, "resources/views", "public"):
        for ln, msg in php_balance(change.text)[:6]:
            add(FAIL, f"{p}:{ln}", f"PHP delimiter imbalance: {msg}")
    # ---- migrations
    if "/Database/Migrations/" in p and p.endswith(".php"):
        for ln, text in code_lines:
            if DB_CLOCK.search(text):
                add(WARN, f"{p}:{ln}", "DB-clock timestamp in a migration — Nondon stamps app-side now() (ADR-018 timezone discipline); useCurrent() is banned by precedent")
        if change.status == "A":
            m = MIGRATION_NUM.match(os.path.basename(p))
            rc, files = run_git("ls-files", "app/Modules")
            others = [int(mm.group(2)) for f in files.split() if "/Database/Migrations/" in f and f != p
                      for mm in [MIGRATION_NUM.match(os.path.basename(f))] if mm]
            if m and others and int(m.group(2)) <= max(others):
                add(FAIL, p, f"new migration numbered {m.group(2)} sorts at/below the existing maximum {max(others):06d} — new migrations must sort last")
    # ---- routes / components
    if under(p, "routes") and p.endswith(".php"):
        n_routes = sum(1 for _, t in code_lines if re.search(r"Route::(get|post|put|patch|delete|resource|apiResource)\(", t))
        if n_routes:
            add(INFO, p, f"{n_routes} route line(s) added — every new route needs a Policy + the five-role matrix (200 vs 403) test in the SAME session (rule 8)")
    if change.status == "A" and "/Http/Livewire/" in p:
        add(INFO, p, "new Livewire component — zero business logic in the component, kit components + token classes only, structural guard test, ADR-018 today-pin for operational lists")
    # ---- anchors and ADRs
    is_code = under(p, "app", "routes", "resources", "database", "config", "tests")   # docs may TALK about anchors; code carries them
    new_def = DEFERRED.findall("\n".join(t for _, t in added)) if is_code else []
    if new_def:
        lvl = INFO if any(n.startswith("docs/11") for n in touched_paths) else WARN
        add(lvl, p, f"@deferred note(s) added: {new_def} — rule 10: the matching roadmap anchor in docs/11 lands in the SAME commit")
    for ln, text in (added if is_code else []):
        for num in ADR_REF.findall(text):
            if num not in adrs:
                add(WARN, f"{p}:{ln}", f"ADR-{num} cited but not recorded in docs/10 — 'a decision without an ADR is a lost decision' (rule 15)")
                break


# --------------------------------------------------------------------------- main
def main(argv):
    if "--global" in argv:
        changes = []
    else:
        changes = collect(argv)
    whole_repo = ("--all" in argv) or ("--global" in argv)
    global_guards()
    adrs = recorded_adrs()
    touched = sorted({c.path for c in changes})
    # ADR cites in docs/10 additions are fine; everything else is checked
    for c in changes:
        if c.path.startswith("docs/10"):
            continue
        check(c, adrs, touched)
    # docs/10 itself: only secrets matter
    for c in changes:
        if c.path.startswith("docs/10"):
            for ln, text in c.added:
                for rx in SECRET_LINE:
                    if rx.search(text):
                        add(FAIL, f"{c.path}:{ln}", "secret-looking material in docs")
    order = {FAIL: 0, WARN: 1, INFO: 2}
    for level, where, msg in sorted(findings, key=lambda f: (order[f[0]], f[1])):
        print(f"[{level}] {where} — {msg}")
    counts = {k: sum(1 for f in findings if f[0] == k) for k in order}
    if "--all" in argv:
        n_blade = sum(1 for c in changes if c.path.endswith(".blade.php"))
        print(f"\nwhole-repo scan: {n_blade} Blade views + {len(changes) - n_blade} PHP files checked for delimiter balance "
              f"· {counts[FAIL]} FAIL · {counts[WARN]} WARN · {counts[INFO]} INFO")
    elif "--global" in argv:
        offs = [f for f in findings if "offset" in f[2]]
        print(f"\nwhole-repo guards only: advisory-lock offsets + migration numbers "
              f"({counts[FAIL]} FAIL · {counts[WARN]} WARN · {counts[INFO]} INFO) — use --all for the balance scan, or no flag for changed files")
    else:
        print(f"\nchecked {len(touched)} changed path(s) · {counts[FAIL]} FAIL · {counts[WARN]} WARN · {counts[INFO]} INFO")
    print("NOT CHECKED here (needs PHP): syntax, static analysis, the Pest suite, Pint, route boot, migration execution.")
    print("Static checks are necessary, never sufficient: a clean result is NOT a green suite.")
    return 1 if counts[FAIL] else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
