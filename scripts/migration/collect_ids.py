#!/usr/bin/env python3
"""Collect the audit identifiers defined in docs/migration/*.md into docs/migration/data/ids.csv.

An ID can be defined by a table row, a heading, or a bold lead. When an ID has a table row,
its headings and bold leads are references.
With --check, exit 1 for definitions in different documents or references without a definition.

    python3 scripts/migration/collect_ids.py [--check]
"""

from __future__ import annotations

import csv
import re
import sys
from collections import defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
DOCS = ROOT / "docs" / "migration"
OUT = DOCS / "data" / "ids.csv"

ID_RE = re.compile(
    r"\b(?:(?:BR|LB|Q|TXT)-[A-Z]+-\d{3}|SEC-REQ-\d{3}|(?:DEC|RK)-\d{2,3}|(?:API|RES|SCR|TMA|BOT|BTN|LND|URL|ENT|DEV|CF|GAP|SEC)-\d{3}"
    r"|F-[A-Z]+-\d{3}|KV-[A-Z]+-\d{3})\b"
)
_ID = "(" + ID_RE.pattern + ")"
# A definition is a table row whose first cell is the ID, a heading that starts with it, or a list item that starts
# with the bold ID. A wrapped paragraph line that merely begins with an ID is a reference.
HEAD_RE = re.compile(
    r"^\s*(?:\|\s*`?" + _ID + r"`?\s*\||#{2,6}\s+`?" + _ID + r"|(?:[-*]\s+|\d+\.\s+)?\*\*`?" + _ID + r"`?\*\*)"
)
STATUS_RE = re.compile(r"\b(CONFIRMED|RUNTIME_VERIFIED|DOCUMENTED_ONLY|UNVERIFIED|DEPRECATED_CANDIDATE|PROPOSED|APPROVED)\b")
TAG_RE = re.compile(r"`(bug|decision)`")


def kind_of(ident: str) -> str:
    return ident.split("-")[0] if not ident.startswith(("BR-", "LB-", "Q-", "TXT-", "F-", "KV-", "SEC-REQ-")) else "-".join(ident.split("-")[:2])


def id_sort_key(ident: str) -> tuple[str, int, str]:
    kind, number = ident.rsplit("-", 1)
    return kind, int(number), ident


def block_text(lines: list[str], i: int) -> str:
    """The defining line plus its continuation lines (indented bullet text), without markdown table pipes."""
    first = lines[i]
    parts = [first]
    if not first.lstrip().startswith("|"):
        for nxt in lines[i + 1 : i + 6]:
            if not nxt.strip() or HEAD_RE.match(nxt) or nxt.lstrip().startswith(("|", "#", "- ", "* ")):
                break
            parts.append(nxt)
    text = " ".join(p.strip() for p in parts)
    text = re.sub(r"\s*\|\s*", " | ", text).strip(" |")
    return re.sub(r"\s+", " ", text)


def main() -> int:
    referenced: dict[str, set[str]] = defaultdict(set)
    table_ids: set[str] = set()
    rows = []
    for doc in sorted(DOCS.rglob("*.md")):
        rel = doc.relative_to(DOCS).as_posix()
        if rel == "README.md":
            continue
        lines = doc.read_text(encoding="utf-8").splitlines()
        in_code = False
        for i, line in enumerate(lines):
            if line.lstrip().startswith("```"):
                in_code = not in_code
                continue
            if in_code:
                continue
            head = HEAD_RE.match(line)
            ident = None
            if head:
                ident = next(g for g in head.groups() if g)
                is_table_row = head.group(1) is not None
                if is_table_row:
                    table_ids.add(ident)
                text = block_text(lines, i)
                status = STATUS_RE.search(text)
                tag = TAG_RE.search(text)
                row = {
                    "id": ident,
                    "kind": kind_of(ident),
                    "doc": rel,
                    "line": i + 1,
                    "status": status.group(1) if status else "",
                    "tag": tag.group(1) if tag else "",
                    "text": text[:400],
                }
                rows.append((is_table_row, row))
            for ref in ID_RE.findall(line):
                if ref != ident:
                    referenced[ref].add(rel)

    defined: dict[str, list[tuple[str, int]]] = defaultdict(list)
    unique_rows = []
    for is_table_row, row in rows:
        ident = row["id"]
        # Package specs restate decisions already defined in registry tables.
        if ident in table_ids and not is_table_row:
            referenced[ident].add(row["doc"])
            continue
        if ident not in defined:
            unique_rows.append(row)
        defined[ident].append((row["doc"], row["line"]))

    # The same ID in two places of one document is usually an index or summary table; across documents it is a clash.
    duplicates = {k: v for k, v in defined.items() if len({d for d, _ in v}) > 1}
    undefined = {k: v for k, v in referenced.items() if k not in defined}

    OUT.parent.mkdir(parents=True, exist_ok=True)
    with OUT.open("w", newline="", encoding="utf-8") as fh:
        writer = csv.DictWriter(fh, fieldnames=["id", "kind", "doc", "line", "status", "tag", "text"])
        writer.writeheader()
        writer.writerows(sorted(unique_rows, key=lambda row: id_sort_key(row["id"])))

    by_kind: dict[str, dict[str, int]] = defaultdict(lambda: defaultdict(int))
    for row in unique_rows:
        by_kind[row["kind"]][row["status"] or "-"] += 1
    print(f"{len(unique_rows)} identifiers defined → {OUT.relative_to(ROOT)}")
    for kind in sorted(by_kind):
        counts = ", ".join(f"{s} {n}" for s, n in sorted(by_kind[kind].items()))
        print(f"  {kind:8} {sum(by_kind[kind].values()):5}  ({counts})")
    if duplicates:
        print(f"\nIDs defined in more than one document: {len(duplicates)}")
        for ident in sorted(duplicates, key=id_sort_key)[:40]:
            print(f"  {ident}: " + "; ".join(f"{d}:{n}" for d, n in duplicates[ident]))
    if undefined:
        print(f"\nIDs referenced but never defined: {len(undefined)}")
        for ident in sorted(undefined, key=id_sort_key)[:60]:
            print(f"  {ident}: referenced in {', '.join(sorted(undefined[ident]))}")
    return 1 if ("--check" in sys.argv and (duplicates or undefined)) else 0


if __name__ == "__main__":
    sys.exit(main())
