#!/usr/bin/env python3
"""Scope E verification — structural checks vs the recorded baseline.

Checks per touched file:
  1. Directive-count deltas vs scripts/scope_e_baseline.json, allowing ONLY
     the expected intentional deltas (listed per file below).
  2. Blade directive balance (@if/@endif, @can/@endcan, @foreach, @switch,
     @error, @php).
  3. HTML tag balance for div/section/form/aside/table/label (approximate).
  4. Kit-component resolution: every <x-ui.*> referenced resolves to a file.
  5. Off-brand sweep: zero indigo/blue/purple/teal/orange/slate/green/yellow
     hand-rolled classes left in touched files (emerald allowed ONLY via the
     kit badge variants inside components, which are out of screen scope).
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path("/home/z/my-project/nondon")
BASELINE = json.loads((ROOT / "scripts" / "scope_e_baseline.json").read_text())

# Expected deltas vs baseline: file -> {directive: expected_after - baseline}
EXPECTED = {
    "resources/views/livewire/purchasing/suppliers/edit.blade.php": {
        "wire:click": -1,   # deactivate moved to confirm-yes listener (activate keeps wire:click)
        "onclick": -1,      # native confirm() replaced by kit modal
        "x-data": +1,       # hidden confirm-yes listener
    },
    "resources/views/livewire/purchasing/purchases/edit.blade.php": {
        "wire:click": -2,   # confirm + cancel moved to listeners (other 2 wire:click keep)
        "onclick": -2,
        "x-data": +2,
    },
    "resources/views/livewire/organization/fiscal-years/view.blade.php": {
        "wire:click": -1,
        "wire:confirm": -1,
        "x-data": +1,
    },
    "resources/views/livewire/organization/branches/edit.blade.php": {
        "wire:click": -1,
        "wire:confirm": -1,
        "x-data": +1,
    },
    "resources/views/livewire/identity/users/edit.blade.php": {
        "wire:click": -1,
        "wire:confirm": -1,
        "x-data": +1,
    },
    "resources/views/livewire/customers/edit.blade.php": {
        "wire:click": -1,
        "wire:confirm": -1,
        "x-data": +1,
    },
    "resources/views/livewire/inventory/garments/lookup.blade.php": {
        "@switch": -1,      # hand-rolled badge switch -> @php match (variant mapping)
        "@endswitch": -1,
        "@case": -3,
        "@break": -3,
        "@default": -1,
        "@php": +1,
        "@endphp": +1,
        "x-ui-components": "changed",
    },
    "resources/views/livewire/auth/role-switcher.blade.php": {},
}

WIRE_DIRS = ["wire:click", "wire:confirm", "wire:submit", "wire:model", "wire:loading",
             "wire:target", "wire:key", "wire:navigate", "wire:keydown", "wire:change",
             "wire:ignore", "wire:dirty"]
GATES = [r"@can\b", r"@endcan\b", r"hasRole\(", r"@error\b", r"@enderror\b",
         r"@if\b", r"@endif\b", r"@switch\b", r"@endswitch\b", r"@unless\b",
         r"@endunless\b", r"@foreach\b", r"@endforeach\b", r"@php\b", r"@endphp",
         r"@match\b", r"@case\b", r"@break\b", r"@default\b"]

OFFBRAND = re.compile(r"(?:bg|text|border|ring|from|to|via|focus:ring|focus:border)-(?:indigo|blue|purple|teal|orange|slate|green|yellow)-\d")
PAIRS = [("@if", "@endif"), ("@can", "@endcan"), ("@foreach", "@endforeach"),
         ("@switch", "@endswitch"), ("@error", "@enderror"), ("@php", "@endphp"),
         ("@unless", "@endunless")]
HTML_TAGS = ["div", "form", "aside", "table", "thead", "tbody", "section", "label", "span", "button"]

failures = []


def strip_blade_comments(text):
    """Remove {{-- --}} comment blocks (incl. multi-line) before counting —
    explanatory comments legitimately mention directive names."""
    return re.sub(r"\{\{--.*?--\}\}", "", text, flags=re.S)


def fail(msg):
    failures.append(msg)
    print(f"  FAIL {msg}")


for rel, exp in EXPECTED.items():
    print(f"== {rel}")
    text = strip_blade_comments((ROOT / rel).read_text(encoding="utf-8"))
    base = BASELINE[rel]

    # 1. directive deltas
    for d in WIRE_DIRS:
        now = len(re.findall(re.escape(d) + r'[=".\s>]', text))
        delta = now - base[d]
        allowed = exp.get(d, 0)
        if delta != allowed:
            fail(f"{d}: baseline={base[d]} now={now} delta={delta} expected={allowed}")
        elif delta:
            print(f"  ok   {d}: {base[d]} -> {now} (intentional {delta:+d})")
    for g in GATES:
        now = len(re.findall(g, text))
        delta = now - base[g]
        allowed = exp.get(g.lstrip("@").rstrip("\\b").replace("\\b", ""), 0)
        if g == r"hasRole\\(":
            gkey = "hasRole"
        else:
            gkey = g.replace("\\b", "")
        allowed = exp.get(gkey, exp.get(g, 0))
        if delta != allowed:
            fail(f"gate {g}: baseline={base[g]} now={now} delta={delta} expected={allowed}")
        elif delta:
            print(f"  ok   {g}: {base[g]} -> {now} (intentional {delta:+d})")
    now_onclick = len(re.findall(r"onclick=", text))
    d_onclick = now_onclick - base["onclick"]
    if d_onclick != exp.get("onclick", 0):
        fail(f"onclick: baseline={base['onclick']} now={now_onclick} expected delta={exp.get('onclick', 0)}")
    now_xd = len(re.findall(r"x-data[=\s>]", text))
    d_xd = now_xd - base["x-data"]
    if d_xd != exp.get("x-data", 0):
        fail(f"x-data: baseline={base['x-data']} now={now_xd} expected delta={exp.get('x-data', 0)}")

    # 2. blade balance
    for opener, closer in PAIRS:
        no, nc = len(re.findall(re.escape(opener) + r"\b", text)), len(re.findall(re.escape(closer) + r"\b", text))
        if no != nc:
            fail(f"blade balance {opener}={no} vs {closer}={nc}")

    # 3. html balance (self-closing tolerant)
    for tag in HTML_TAGS:
        no = len(re.findall(rf"<{tag}[\s>]", text))
        nc = len(re.findall(rf"</{tag}>", text) + re.findall(rf"<{tag}[^>]*/>", text))
        if no != nc:
            fail(f"html balance <{tag}>: open={no} close={nc}")

    # 4. kit resolution
    for comp in set(re.findall(r"<x-ui\.[a-z0-9.\-]+", text)):
        name = comp[1:].replace("x-ui.", "")
        path = ROOT / "resources/views/components/ui" / (name.replace(".", "/") + ".blade.php")
        if not path.exists():
            fail(f"kit component not found: {comp} -> {path}")

    # 5. off-brand sweep
    hits = OFFBRAND.findall(text)
    if hits:
        fail(f"off-brand leftovers ({len(hits)}): {sorted(set(hits))}")
    if not failures or all(not f.startswith("FAIL") for f in []):
        pass

print()
print("=== kit confirm.blade.php tone-enhancement sanity ===")
kit = (ROOT / "resources/views/components/ui/confirm.blade.php").read_text(encoding="utf-8")
if "(ctx.tone ?? @js($tone)) === 'brand'" not in kit:
    fail("kit confirm: per-event tone override missing")
for cls in ["bg-brand-600 hover:bg-brand-700", "bg-red-600 hover:bg-red-700"]:
    if cls not in kit:
        fail(f"kit confirm: compiled-class branch missing: {cls}")
if not failures:
    print("ALL STRUCTURAL CHECKS PASSED")
    sys.exit(0)
print(f"\n{len(failures)} FAILURES")
sys.exit(1)
