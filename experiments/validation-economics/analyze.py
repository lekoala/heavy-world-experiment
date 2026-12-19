#!/usr/bin/env python3
"""Validation economics artifact analysis.

Attribution is signature-based, never verdict-based: with overlapping live
defects, a failing checkpoint proves nothing about WHICH defect caused it.
A defect is evidenced at a checkpoint when the failed tests intersect the
defect's introduction signature measured during qualification. Signatures
are family-specific (phpunit test ids differ from kaly test ids).
"""
import json
import sys
import glob
from pathlib import Path


def load(path):
    return json.loads(Path(path).read_text())


def analyze(path):
    data = load(path)
    workflow = data["workflow"]
    matrix = data["detectionMatrix"]
    runs = [r for r in data["runs"] if r.get("checkpoint") == "editing"]
    integration = [r for r in data["runs"] if r.get("checkpoint") == "integration"]

    order = []
    for r in runs:
        if r["commit"] not in order:
            order.append(r["commit"])

    print(f"workflow {workflow} — {len(runs)} editing validations, "
          f"{sum(r['testsExecuted'] or 0 for r in runs)} test executions, "
          f"wall {sum(r['wallMs'] for r in runs) / 1000:.1f}s")
    ttfvs = sorted(r["ttfvMs"] for r in runs if r.get("ttfvMs"))
    ttffs = sorted(r["ttffMs"] for r in runs if r.get("ttffMs"))
    if ttfvs:
        print(f"  ttfv median {ttfvs[len(ttfvs)//2]:.0f}ms  ttff median {ttffs[len(ttffs)//2]:.0f}ms")
    prep = [r["preparation"] for r in runs if r.get("preparation")]
    if prep:
        builds = sum(p["worldBuilds"] for p in prep)
        print(f"  world builds in editing loop: {builds}")

    rows = []
    for defect, entry in matrix.items():
        intro, fix = entry["introducedAt"], entry["fixedAt"]
        family = "kaly" if workflow == "C" else "phpunit"
        signature = set(entry["suites"].get(family, {}).get("signature") or [])
        try:
            i0, i1 = order.index(intro), order.index(fix)
        except ValueError:
            continue
        evidenced_at = None
        for r in runs:
            if r["commit"] not in order[i0:i1]:
                continue
            failed = set(r.get("failedTests") or [])
            if failed & signature:
                evidenced_at = r["commit"]
                break
        latency = None
        if evidenced_at:
            latency = order.index(evidenced_at) - i0
        rows.append((defect, intro, fix, evidenced_at, latency, len(signature)))

    print(f"  {'defect':24s} {'intro':5s} {'fix':5s} {'evidenced':9s} {'latency':7s} sig")
    for defect, intro, fix, evidenced, latency, siglen in rows:
        print(f"  {defect:24s} {intro:5s} {fix:5s} {str(evidenced):9s} "
              f"{'+' + str(latency) + ' commits' if latency is not None else 'MISSED':15s} {siglen}")

    for r in integration:
        print(f"  integration: {r['category']} ({r['testsExecuted']} tests, wall {r['wallMs']/1000:.1f}s)")
    print()


if __name__ == "__main__":
    paths = sys.argv[1:] or sorted(glob.glob("results/measure-*.json"))
    for path in paths:
        analyze(path)
