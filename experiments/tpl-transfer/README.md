# Phase IV iteration 2 — kaly-tpl optimization transfer

Does the optimization work shipped in kaly-tpl 0.8.0 transfer to a
representative rendering workload? Same methodology as iteration 1 (PR #22):
strict source pinning, interleaved measurements, per-sample correctness
checks, raw artifacts, optional zendtop profiling — and one additional
control this iteration exists for.

## The attribution problem

0.8.0 ships two kinds of change:

- **transparent library improvements** — reusable variable-name validation
  for consecutive templates with identical keys, skipped shared-data
  collision checks when either data set is empty;
- **new consumer-facing API** — `partial()`/`partials()` conventional
  rendering, which exists to make per-item and per-list rendering granularities
  convenient.

If a measurement compares "0.7.0 per-item" with "0.8.0 per-list", library
improvement and granularity change are confounded. The matrix therefore
crosses library revision with consumer structure, and adds **T-C0 — per-list
partials on 0.7.0**: the granularity change was always possible before 0.8.0.
Nothing in 0.7.0 prevented a consumer from rendering a list in one isolated
scope.

| variant | library | consumer structure | what it isolates |
|---|---|---|---|
| T-A | 0.7.0 | per-item partials (`each()`) | baseline |
| T-B | 0.8.0 | identical per-item partials | library improvement, consumer code frozen |
| T-C0 | 0.7.0 | per-list partials | attribution control |
| T-C | 0.8.0 | per-list partials | library improvement at the new granularity |
| T-D | 0.8.0 | inline loops, no partial scopes | remaining abstraction cost |

The consumer templates are generated text fixtures, byte-identical across
library revisions: the only difference between T-A/T-B or T-C0/T-C is the
engine source tree. Output equivalence is byte-level per render seed,
verified by the parent outside every timed section — every cell of the matrix
produced identical output across all five variants.

## Setup

Same logical page in three granularities: a layout shell, N sections of 10
items each, escaping values (`<`, `&`, quotes, apostrophes) — the C3
workloads, structural (escaping only) and presentation (number/date
formatting per item). Warm renders vary the data so nothing cacheable passes
silently.

- per-item: page `inc()`s each section; sections render items through
  `each()` — 10N item scopes + N section scopes per render
- per-list: page `inc()`s each section; sections foreach their items inline —
  N section scopes per render
- inline: the page foreaches sections and items itself — zero repeating
  scopes per render

Automatic docblock generation is off in both revisions. Templates live in the
global namespace only, so the 0.8.0 namespace-resolution change cannot alter
semantics — equivalent resolution by construction, verified by byte-identical
output.

Matrix: sizes 5/20/50 sections × structural/presentation × OPcache off/on,
**both OPcache states inside the same `php:8.4-cli` docker image** — the
environment never confounds the OPcache dimension. 3 interleaved samples per
cell, variant order rotated per sample round. `benchmarks/results/tpl-transfer-cost.json`
is the raw artifact; `tests/assert-tpl-transfer.php` gates structural
contracts only (exact sample counts, exact matrix completeness, output
equivalence, OPcache honesty) — no timing assertions.

## Measurements

Warm render medians, ms per render (fresh docker processes, medians of 3):

| cell | T-A item/070 | T-B item/080 | T-C0 list/070 | T-C list/080 | T-D inline/080 |
|---|---|---|---|---|---|
| structural, s50, OPcache off | 8.00 | 7.96 | 1.35 | 1.32 | 0.52 |
| structural, s50, OPcache on | 1.82 | 1.82 | 0.59 | 0.62 | 0.47 |
| presentation, s50, OPcache off | 10.01 | 9.66 | 1.90 | 1.82 | 0.85 |
| presentation, s50, OPcache on | 2.41 | 2.30 | 0.94 | 0.92 | 0.74 |

Complete lifecycle (engine init + first render + 5 warm renders) and the
smaller sizes are in the artifact; the ratios hold across the matrix.

**T-A → T-B — the transparent library improvement does not transfer
measurably.** Per-item warm renders are statistically indistinguishable
between revisions in every cell (8.00 vs 7.96 ms OPcache off; overlapping
sample spreads). The same holds at the per-list granularity (T-C0 vs T-C:
1.35 vs 1.32).

**T-B → T-C — the granularity change is the entire story.** Per-list beats
per-item by ~6× OPcache off and ~3× OPcache on, in both revisions alike.

**T-C → T-D — the remaining abstraction cost.** Inline beats per-list by
another ~2.5× OPcache off, compressing to ~1.3× OPcache on.

**OPcache rewrites absolute costs, not the ordering.** It divides per-item
warm renders by ~4.4, per-list by ~2.2, inline by ~1.1 — the more the
workload is scope machinery, the more OPcache recovers; the ordering of the
granularity ladder is unchanged in both states.

## Attribution (zendtop, docker, OPcache off, 20 sections structural)

Profiles explain the unprofiled measurements; they never replace them.
Profiler overhead measured per variant: 19–47% wall inflation on the per-item
variants where the workload is large enough to measure it; the smaller
workloads read up to 68% and are noise-dominated at that size (the profiled
artifact carries `meta.wall_ns` of the same lifecycle the unprofiled child
self-reports; both in the same container). `benchmarks/results/tpl-transfer-profiles/`
holds the raw `.ztp` artifacts.

Classified by responsibility, not merely by function name:

| responsibility | item/070 | item/080 | list/070 | list/080 | inline/080 |
|---|---|---|---|---|---|
| total calls in process | 44570 | 42224 | 13963 | 14148 | 11656 |
| variable validation (calls) | 5082 | 1842 | 282 | 168 | 42 |
| path resolution (calls) | 1404 | 4091 | 201 | 487 | 47 |
| context construction (calls) | 3738 | 3738 | 138 | 138 | 18 |
| scope buffering closure (calls) | 1332 | 1332 | 132 | 132 | 12 |
| scope buffering cumulative allocation | 24.0 MB | 24.0 MB | 2.5 MB | 2.5 MB | 0.2 MB |
| escaping (calls) | 7466 | 7466 | 7466 | 7466 | 7466 |

The structural evidence explains why the library improvement does not
transfer — and it is not because the optimization is fake:

- **The validation reuse is real**: `assertDataNames`/`assertDataName` calls
  drop 5082 → 1842 per process (−64%), their self time 1.3 → 0.4 ms. But that
  saving is ~1 ms inside a ~30 ms profiled process — a few percent of the
  workload,
  invisible against measurement noise in the unprofiled medians.
- **0.8.0 simultaneously adds path-resolution work**: per-`inc`/`each`
  namespace qualification costs `TemplateLocator::resolve`/`splitName` calls
  (1404 → 4091 total path-resolution calls in per-item). The transparent
  savings are partly spent buying the new resolution semantics.
- **The dominant term never moved**: the closure wrapping every isolated
  render — output buffering, inclusion bookkeeping, scope setup — costs the
  same in both revisions, and its weight is purely a function of how many
  isolated scopes the consumer structure creates. 1332 scope renders per
  process in per-item vs 132 in per-list vs 12 in inline; cumulative
  allocation through that machinery 24.0 MB vs 2.5 MB vs 0.2 MB. Cumulative
  allocation volume, not retained memory.
- Escaping cost is invariant across the whole matrix — the payload work is
  the same in every structure, exactly what output equivalence means.

One measurement caution preserved as evidence: in an earlier capture, the
self-time distribution *between* the scope closure and the `{main:*.phtml}`
frames it includes proved unstable under the profiler (template-main self
time read 1.8 ms in item/070 vs 11.0 ms in item/080 for byte-identical
templates). The call counts and allocation volumes are the reliable evidence;
the inclusive/exclusive boundary inside adjacent frames is not.

## Transfer verdict

1. **Local library-level gains exist and are measurable in the profile**
   (validation calls −64%, validation self-time −83% in per-item). They are
   genuine engineering — and they do not transfer to the representative
   workload's measurable cost, because the work they remove is a few percent
   of what the consumer's granularity choice creates.
2. **Nothing was displaced into the consumer**: total lifecycle cost is flat
   across revisions within noise; 0.8.0's additional namespace qualification
   is absorbed inside the same envelope.
3. **The consumer-code improvement dwarfs the library improvement**: changing
   rendering granularity — possible since before 0.7.0, as T-C0 demonstrates —
   is worth ~6× OPcache off where the revision change is worth nothing
   measurable. 0.8.0's contribution to this axis is *convenience*
   (`partial()`/`partials()` make the better granularity ergonomic), not
   speed. That is a real contribution — ergonomics is how structure choices
   actually get made — but it must not be confused with a runtime transfer.
4. **The remaining abstraction cost is scope machinery, not escaping or
   payload**: even at the best granularity, the per-scope closure cost
   dominates the engine's share, and inline rendering shows what zero scopes
   cost.

## Limitations

- Synthetic mixed workload: escaping-only and number/date-formatting items,
  one layout, distinct section templates per section. Applications with
  deeper nesting, heavier payload logic, or real template reuse patterns may
  shift the absolute numbers; the structural counts (scopes per render) are
  the transferable evidence.
- Medians of 3 interleaved samples; cold-lifecycle point estimates are
  machine-load sensitive (same caveat as iteration 1).
- The matrix does not exercise `partial()`/`partials()` themselves — the
  API did not exist in 0.7.0, so no identical-consumer-code comparison can
  include it. What is measured is the granularity the API facilitates.
- zendtop self-time attribution inside adjacent frames is unreliable where
  noted; no conclusion rests on it.
- Profiler artifacts captured with OPcache off; call counts and allocation
  volumes are OPcache-independent, inclusive time distributions are not.

## Reproduction

```bash
php bin/tpl-transfer-setup.php     # fetch the two pinned source trees
make bench-tpl-transfer            # full matrix + structural gate (~1 min)
php bin/tpl-transfer-profile.php   # optional zendtop profiling subset
```

Pinned revisions: 0.7.0 `288ec1d810bdff4620c923be4f6cf061d12579ea`,
0.8.0 `6e718b73a014448fbd6502c0544e52a36de2db40`. The repository lock is
unchanged — kaly-tpl 0.7.0 remains the locked development dependency, the
measured revisions live as parallel pinned source trees.
