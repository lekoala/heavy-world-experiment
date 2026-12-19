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
| structural, s50, OPcache off | 7.97 | 8.32 | 1.25 | 1.30 | 0.49 |
| structural, s50, OPcache on | 1.85 | 1.73 | 0.57 | 0.56 | 0.43 |
| presentation, s50, OPcache off | 10.03 | 10.42 | 2.68 | 1.82 | 0.81 |
| presentation, s50, OPcache on | 2.43 | 2.24 | 0.88 | 0.93 | 1.21 |

These are pure rendering timings: fixture data preparation is timed
separately (`dataPrepMs`, ~1.5 ms for the 6 seeds at 50 sections) and
correctness hashing is excluded from every render and lifecycle measure
(reported as its own field). The artifact carries both the pure render
lifecycle (`pureRenderLifecycleMs` = init + first + warm) and the combined
`lifecycleMs` that adds data preparation — the decomposition is verified per
sample by the gate. One consequence worth recording: at the finer
granularities, application-side data construction (~1.5 ms) is no longer
negligible next to the rendering itself (1.3 ms warm total for per-list) —
the smaller the engine cost, the larger the share of everything else.
`harnessTotalMs` remains the complete harness measurement. Child PHP version
(8.4.28) and the effective OPcache configuration are recorded per sample in
the artifact. Complete lifecycle and the smaller sizes are in the artifact;
the ratios hold across the matrix.

**T-A → T-B — no transparent library improvement is measurable at this
precision.** Per-item warm render medians sit within each other's noise
across the matrix (7.97 vs 8.32 ms OPcache off — the wrong direction and
within the spread of three interleaved samples). Three samples cannot
establish statistical equivalence and this report does not claim one: the
narrow statement is that no revision difference separates from measurement
noise anywhere in the matrix, while the profile shows the optimized work is
a few percent of the total. The same holds at the per-list granularity
(T-C0 vs T-C).

**T-B → T-C — the granularity change is the entire story.** Per-list beats
per-item by ~6× OPcache off and ~3× OPcache on, in both revisions alike.

**T-C → T-D — the remaining abstraction cost, with a counterexample.**
Inline beats per-list by 1.9–2.6× OPcache off across the matrix, compressing
to 1.1–1.35× OPcache on — **except one cell**: the regenerated 50-section
presentation workload with OPcache on measures inline *slower* than per-list
(1.21 vs 0.93 ms). Three samples cannot distinguish a real inversion from
noise at that magnitude, and the artifact preserves the observation rather
than hiding it. The robust conclusion is the cost of repeated isolation —
the scope-count axis — not a universal ranking of template structures at
every size and workload.

**OPcache rewrites absolute costs, not the ordering.** It divides per-item
warm renders by ~4.4, per-list by ~2.2, inline by ~1.1 — the more the
workload is scope machinery, the more OPcache recovers; the ordering of the
granularity ladder is unchanged in both states.

## Attribution (zendtop, docker, OPcache off, 20 sections structural, 6 renders per process)

Every call count and allocation figure below belongs to exactly that
profiling workload — 20 sections × 10 items, structural, one cold plus five
warm renders — not to rendering in general; they scale with scope counts and
render counts. Profiles are captured with OPcache off; a separate focused
item/080 OPcache-on control is preserved in
`benchmarks/results/tpl-transfer-profiles-opcache-on/` only to identify
cache-sensitive attribution, not to generalize the distribution. Profiles
explain the unprofiled measurements; they never replace them.
Profiler overhead is measured per variant against the identical unprofiled
child in the same container (the profiled artifact carries `meta.wall_ns` of
the same lifecycle the unprofiled child self-reports). The measurement remains
noise-dominated at these sizes, even with median-of-three profile capture
selection. What the evidence supports is that profiler overhead is material
and highly variable — sometimes even negative point estimates under load —
which is exactly why no performance conclusion in this report comes from a
profile.
`benchmarks/results/tpl-transfer-profiles/` holds the raw `.ztp` artifacts.
The current artifacts use zendtop 0.2.2 with
`--internals=ob_start,ob_get_clean`; their metadata records
`internals_mode=custom` and `unobserved_internals_attribution=caller_self`.
Output buffering is therefore measured directly instead of using the surrounding
closure as its proxy.

Classified by responsibility, not merely by function name:

| responsibility | item/070 | item/080 | list/070 | list/080 | inline/080 |
|---|---|---|---|---|---|
| total calls in process | 47241 | 44895 | 14234 | 14419 | 11687 |
| variable validation (calls) | 5082 | 1842 | 282 | 168 | 42 |
| path resolution (calls) | 1404 | 4091 | 201 | 487 | 47 |
| context construction (calls) | 3738 | 3738 | 138 | 138 | 18 |
| isolated-render closure (calls) | 1332 | 1332 | 132 | 132 | 12 |
| output-buffering internals (calls) | 2664 | 2664 | 264 | 264 | 24 |
| output-buffering cumulative allocation | 22.0 MB | 22.0 MB | 2.2 MB | 2.2 MB | 0.2 MB |
| isolated-render closure cumulative allocation | 2.1 MB | 2.1 MB | 0.3 MB | 0.3 MB | 0.02 MB |
| combined scope-machinery cumulative allocation | 24.1 MB | 24.1 MB | 2.5 MB | 2.5 MB | 0.2 MB |
| escaping (calls) | 7466 | 7466 | 7466 | 7466 | 7466 |

The total call counts include the explicitly instrumented buffering internals
(two calls per isolated render scope); they are therefore not comparable with
the totals published before the zendtop 0.2.2 refresh. The responsibility
counts within each row remain directly comparable across the matrix.

The structural evidence explains why the library improvement does not
transfer — and it is not because the optimization is fake:

- **The validation reuse is real**: `assertDataNames`/`assertDataName` calls
  drop 5082 → 1842 per process (−64%), their classified self time 1.4 →
  0.4 ms in the current captures. But that saving is ~1 ms inside a ~30 ms
  profiled process — a few percent of the workload, invisible against
  measurement noise in the unprofiled medians.
- **0.8.0 simultaneously adds path-resolution work**: per-`inc`/`each`
  namespace qualification costs `TemplateLocator::resolve`/`splitName` calls
  (1404 → 4091 total path-resolution calls in per-item). The transparent
  savings are partly spent buying the new resolution semantics.
- **The dominant structural term never moved**: the isolated-render closure
  and its output-buffering machinery scale purely with how many isolated
  scopes the consumer structure creates. 1332 scope renders per process in
  per-item vs 132 in per-list vs 12 in inline; cumulative allocation through
  that machinery 24.1 MB vs 2.5 MB vs 0.2 MB. Cumulative allocation volume,
  not retained memory. zendtop 0.2.2 now separates the attribution: 22.0 MB /
  2.2 MB / 0.2 MB of that volume is attributed to output buffering itself,
  while 2.1 MB / 0.3 MB / 0.02 MB is attributed to the surrounding closure.
- Escaping cost is invariant across the whole matrix — the payload work is
  the same in every structure, exactly what output equivalence means.

The earlier self-time anomaly was already absent from the zendtop 0.2.1
artifacts (`{main:item.phtml}` self time 0.856 ms in item/070 vs 0.844 ms in
item/080). The zendtop 0.2.2 refresh preserves that reconciliation — 0.853 ms
vs 0.811 ms in the median OPcache-off captures — and the call-tree arithmetic
reconciles exactly (`inclusive = self + children`; maximum discrepancy 0 ns).
That reconciliation is accounting consistency only: it does not prove that
every internal event was observed or that its time was attributed to the
semantically correct function. What 0.2.2 adds is direct buffer attribution:
the explicitly instrumented `ob_start` / `ob_get_clean` pair contributes only
0.448 ms / 0.382 ms of self time in the same two captures, while receiving the
large buffer allocation attribution above. Remaining uninstrumented internal
time still rolls into caller self time, as recorded by
`unobserved_internals_attribution=caller_self`.

A focused OPcache-on control shows a strong sensitivity of the closure's self
time to OPcache: for item/080, closure self time falls from 13.3 ms to 1.6 ms
and closure allocation from 2.1 MB to 0.55 MB, while output-buffering
allocation remains 22.0 MB. This gap is consistent with substantial
inclusion/compilation boundary cost in the OPcache-off frame, but it is not a
complete causal decomposition among compilation, loading and other
OPcache-sensitive costs. The control's unprofiled measurements are themselves
noisy (25.52 ms OPcache off vs 32.31 ms OPcache on), so it supports no global
performance conclusion. It only sharpens the interpretation of the structural
scope-count evidence.

## Transfer verdict

1. **Local library-level gains exist and are measurable in the profile**
   (validation calls −64%, classified validation self-time roughly −74% in
   per-item). They are genuine engineering — and they do not transfer to the
   representative workload's measurable cost, because the work they remove is
   a few percent of what the consumer's granularity choice creates.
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
   payload**: the per-scope isolation, inclusion and buffering machinery
   dominates the engine's share, and inline rendering shows what zero scopes
   cost — in most cells. One cell
   (50-section presentation, OPcache on) measures inline slower than per-list;
   the artifact preserves it and no universal ranking is claimed.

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
- zendtop self-time remains environment-sensitive at these sub-millisecond
  sizes, and uninstrumented internal time still rolls into the caller. The
  conclusions rest on structural counts, allocation attribution, output
  equivalence and the reconciled call-tree arithmetic, not on wall-time
  ranking inside profiles.
- Profiler artifacts are captured in one fixed workload (20 sections,
  6 renders per process). Call counts describe the work the engine performs
  in that workload. Apart from the focused item/080 OPcache-on control, no
  evidence is offered about how the distribution shifts under OPcache or at
  other sizes.

## Reproduction

```bash
php bin/tpl-transfer-setup.php     # fetch the two pinned source trees
make bench-tpl-transfer            # full matrix + structural gate (~1 min)
php bin/tpl-transfer-profile.php   # optional zendtop profiling subset
php bin/tpl-transfer-profile.php --out=benchmarks/results/tpl-transfer-profiles-opcache-on --opcache=1 --variants=item080
```

The profiling script expects zendtop 0.2.2 built in `/tmp/zendtop-build/zendtop`:

```bash
git clone --branch v0.2.2 --depth 1 https://github.com/prateekbhujel/zendtop.git /tmp/zendtop-build/zendtop
docker run --rm --user "$(id -u):$(id -g)" -v /tmp/zendtop-build/zendtop:/tmp/zendtop-build/zendtop -w /tmp/zendtop-build/zendtop php:8.4-cli sh scripts/build-ext.sh
```

Pinned revisions: 0.7.0 `288ec1d810bdff4620c923be4f6cf061d12579ea`,
0.8.0 `6e718b73a014448fbd6502c0544e52a36de2db40`. The repository lock is
unchanged — kaly-tpl 0.7.0 remains the locked development dependency, the
measured revisions live as parallel pinned source trees.
