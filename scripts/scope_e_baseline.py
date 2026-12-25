#!/usr/bin/env python3
"""Scope E baseline manifest — record per-file directive counts BEFORE any edit.

Mirrors the scope D discipline: verification after edits compares against this
manifest with an explicit expected-delta table (intentional conversions only).
"""
import json
import re
import hashlib
from pathlib import Path

ROOT = Path("/home/z/my-project/nondon")

TARGETS = [
    "resources/views/livewire/purchasing/suppliers/edit.blade.php",
    "resources/views/livewire/purchasing/purchases/edit.blade.php",
    "resources/views/livewire/organization/fiscal-years/view.blade.php",
    "resources/views/livewire/organization/branches/edit.blade.php",
    "resources/views/livewire/identity/users/edit.blade.php",
    "resources/views/livewire/customers/edit.blade.php",
    "resources/views/livewire/inventory/garments/lookup.blade.php",
    "resources/views/livewire/auth/role-switcher.blade.php",
]

WIRE_DIRS = [
    "wire:click", "wire:confirm", "wire:submit", "wire:model", "wire:loading",
    "wire:target", "wire:key", "wire:navigate", "wire:keydown", "wire:change",
    "wire:ignore", "wire:dirty",
]
GATES = [r"@can\b", r"@endcan\b", r"hasRole\(", r"@error\b", r"@enderror\b",
         r"@if\b", r"@endif\b", r"@switch\b", r"@endswitch\b", r"@unless\b",
         r"@endunless\b", r"@foreach\b", r"@endforeach\b", r"@php\b", r"@endphp",
         r"@match\b", r"@case\b", r"@break\b", r"@default\b"]


def count(pattern, text):
    return len(re.findall(pattern, text))


manifest = {}
for rel in TARGETS:
    p = ROOT / rel
    text = p.read_text(encoding="utf-8")
    entry = {"sha256": hashlib.sha256(text.encode()).hexdigest()[:12]}
    for d in WIRE_DIRS:
        entry[d] = count(re.escape(d) + r'[=".\s>]', text)
    for g in GATES:
        entry[g] = count(g, text)
    entry["onclick"] = count(r"onclick=", text)
    entry["x-data"] = count(r"x-data=", text)
    entry["x-ui-components"] = sorted(set(re.findall(r"<x-ui\.[a-z0-9.\-]+", text)))
    manifest[rel] = entry

out = ROOT / "scripts" / "scope_e_baseline.json"
out.write_text(json.dumps(manifest, indent=2), encoding="utf-8")
for rel, e in manifest.items():
    name = rel.split("/")[-1]
    print(f"{name:22} wire:click={e['wire:click']} wire:confirm={e['wire:confirm']} "
          f"wire:model={e['wire:model']} wire:loading={e['wire:loading']} wire:target={e['wire:target']} "
          f"onclick={e['onclick']} @can={e[chr(64)+'can'+chr(92)+'b']} @error={e[chr(64)+'error'+chr(92)+'b']} @switch={e[chr(64)+'switch'+chr(92)+'b']} x-data={e['x-data']}")
print(f"\nmanifest written: {out}")
