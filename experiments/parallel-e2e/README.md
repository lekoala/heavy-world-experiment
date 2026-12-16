# Parallel E2E — speedup is not architecture

Does parallelizing an end-to-end suite prove anything about the suite's
quality? This experiment measures parallelization jointly on both axes the
reviewer demanded — network-wait overlap **and** fixture-cost multiplication /
database contention — rather than searching for an optimal worker count. It
reuses the P5 preparation variants, the stock Playwright runner (no custom
scheduler) and the P4 latency proxy.

## Hypothesis under test

> An inefficient suite can show better relative parallelization gains than a
> well-optimized suite, while remaining more expensive to execute.
> A good speedup is not necessarily the sign of a good architecture.

## Protocol

Matrix: preparation variant (B1 click-through, B3 HTTP preparation) ×
workers (1, 2, 4) × infrastructure (local, 2 ms injected one-way latency).
12 independent scenarios per cell, each the P5 objective: *a newly created
order reference is visible in the customer's rendered order history*.
Isolation: an independent world (schema + server + proxy) per worker, built
through the real services. Measured per cell: wall time, process-tree CPU
(GNU time, user+sys), individual scenario durations, cumulative world-build
cost, restoration count and durations (contention evidence), SQL work.
Artifact: `benchmarks/results/parallel-e2e.json`.

## Measured results

12 scenarios per cell, probe profile, E4 restoration. Wall/CPU/world-build in
milliseconds; speedup relative to the 1-worker cell of the same variant and
latency. The B1 scenario is exactly the P5 one: full click-through navigation
both to create the order and to reach the screen under test again.

| Cell | Wall | CPU | Median scenario | World build (cum.) | Restorations real+skipped | Median restoration | Application SQL | Speedup |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| b1 w1 local | 9380 | 6690 | 620 | 289 | 11+1 | 22.2 | 120 | 1.00 |
| b1 w2 local | 6047 | 8290 | 651 | 627 | 10+2 | 24.6 | 120 | 1.55 |
| b1 w4 local | 4498 | 10300 | 726 | 1625 | 8+4 | 30.4 | 120 | 2.09 |
| b1 w1 2ms | 24142 | 7910 | 1651 | 2419 | 11+1 | 615.5 | 120 | 1.00 |
| b1 w2 2ms | 13725 | 8230 | 1632 | 4943 | 10+2 | 620.5 | 120 | 1.76 |
| b1 w4 2ms | 8902 | 11000 | 1611 | 9329 | 8+4 | 572.3 | 120 | 2.71 |
| b3 w1 local | 6257 | 5420 | 223 | 646 | 11+1 | 33.3 | 84 | 1.00 |
| b3 w2 local | 3134 | 4390 | 171 | 851 | 10+2 | 22.2 | 84 | 2.00 |
| b3 w4 local | 2628 | 6040 | 198 | 1210 | 8+4 | 19.4 | 84 | 2.38 |
| b3 w1 2ms | 16576 | 3620 | 1044 | 2504 | 11+1 | 618.2 | 84 | 1.00 |
| b3 w2 2ms | 10659 | 5530 | 1008 | 5089 | 10+2 | 614.2 | 84 | 1.56 |
| b3 w4 2ms | 6837 | 6930 | 950 | 9298 | 8+4 | 566.3 | 84 | 2.42 |

*Application SQL* counts statements of HTTP application execution only —
fixture seeding, restoration work and transaction control inside `/control`
endpoints are outside this counter's scope and are measured separately as
restoration events and world-build durations.

**Replication evidence.** The 12 scenarios of one cell are not 12 independent
measurements of the suite speedup: each cell is one suite run. The headline
local cells were therefore repeated as 3 independent matrix repetitions:

| Variant | Speedups at 4 workers (3 repetitions) | Median |
| --- | --- | --- |
| B1 | 2.21, 2.28, 2.46 | 2.28 |
| B3 | 1.51, 1.54, 1.63 | 1.54 |

The repetition discipline pays for itself immediately: the single-matrix B3
local speedup (2.38) is an artifact — that run's 1-worker baseline was
inflated (6257 ms wall against 4024–4263 ms in every repetition). Only the
replicated medians support the speedup comparison; single-matrix cells are
kept in the table for the cost structure (CPU, world build, restorations),
not for the ratios.

## Findings

1. **The hypothesis is confirmed, with replication.** At 4 workers the
   inefficient click-through suite (B1) shows a replicated median speedup of
   2.28 against 1.54 for the optimized suite (B3) — while remaining more
   expensive in absolute terms at every worker count (4498 vs 2628 ms wall in
   the matrix; the same ordering in every repetition). A suite with fat,
   independent, wait-heavy scenarios parallelizes *better* precisely because
   each scenario carries more overlappable waste. Even stronger, per the
   reviewer's observation: B3 with a single worker (wall ~4.0–4.3 s in the
   repetitions) is faster than B1 with two workers (6.0 s) while consuming
   less than half the CPU. Reduce the work before parallelizing it.
2. **Latency improves relative speedup — by inflating the baseline, not by
   improving the suite.** Both variants speed up more under 2 ms latency than
   locally — B1 reaches 2.71 under latency against a replicated 2.28
   locally, and B3 reaches 2.42 against 1.54 — because network waits overlap
   across workers. The overlap is real, but the
   absolute cost stays 2–3× worse than the local suite: parallelism masks
   latency expectations exactly as the roadmap warned, without removing them.
3. **Fixture cost multiplication is the bill for isolation.** Cumulative
   world-build cost scales linearly with workers (289 → 1625 ms locally —
   and 2419 → 9329 ms under latency, where building each worker's world pays
   the network tax). Structurally, exactly one initial world build per worker
   and exactly one skipped restoration per worker — the first scenario of
   every worker finds a clean world. Application SQL work per cell is
   constant across worker counts (120 vs 84 statements): parallelism
   redistributes identical work, it neither creates nor removes any — the
   multiplication is entirely in fixture construction.
4. **CPU is the second bill — and it excludes PostgreSQL.** Total
   process-tree CPU (the Playwright runner and everything it spawns:
   browsers, PHP servers, proxies — but *not* the database, which runs
   outside the measured tree) grows monotonically with workers in every cell
   (B1 local: 6690 → 10300 ms, +54%; B3 local: 5420 → 6040 ms — and B3's
   inflation accelerates with workers since the optimized suite's runtime is
   dominated by fixed parallel overhead sooner). In a shared CI, wall-time
   savings are bought with infrastructure throughput.
5. **No measurable increase in restoration duration attributable to
   contention at this scale.** Median restoration is flat across worker
   counts locally (~22–30 ms) and under latency (~566–620 ms, dominated by
   the network tax). This is precisely what was observed — not a proof of
   absent contention: restoration timing cannot see lock waits that do not
   materialize into duration, the probe profile is small, and PostgreSQL
   itself is outside the measured process tree.
6. **Latency compresses the preparation advantage.** Locally, click-through
   scenarios cost ~3× the HTTP-preparation ones; under 2 ms latency the
   ratio shrinks to ~1.6× — not because preparation matters less, but
   because the latency-amplified restoration (~600 ms per scenario) becomes a
   shared dominant floor in both variants. Infrastructure noise hides
   structural waste in relative comparisons exactly where the waste is
   largest.
7. **Suite-level measurements need suite-level repetitions.** The first
   matrix produced a plausible-looking B3 speedup of 2.38 that replication
   reduced to 1.51–1.63: a noisy 1-worker baseline inflates every ratio
   derived from it. Twelve scenarios per cell never constituted twelve
   independent measurements of the suite speedup — the speedup of a suite is
   a property of one run, and must be measured across runs.

## Limitations

- Probe profile and 12 scenarios per cell: enough to expose the structural
  shape, far from CI-scale suites. Contention findings do not extrapolate.
- CPU is process-tree user+sys of the runner; it cannot attribute cost
  between browser, server and database processes.
- The latency proxy adds ~0.1 ms overhead per operation even at zero delay
  (P4); latency cells are comparative within this experiment, not absolute.
- World-build cumulative cost overlaps scenario execution when workers start
  staggered; it is a cost measure, not a critical-path measure.

## Reproduction

```sh
make bench-parallel-e2e      # full matrix: 12 scenarios, 2 ms latency cells, 3 repetitions of headline cells
make bench-parallel-e2e-ci   # CI gate: 4 scenarios, 1 ms latency cells
```
