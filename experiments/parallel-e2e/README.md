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
latency.

| Cell | Wall | CPU | Median scenario | World build (cum.) | Restorations real+skipped | Median restoration | SQL | Speedup |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| b1 w1 local | 7283 | 5220 | 451 | 283 | 11+1 | 23.0 | 108 | 1.00 |
| b1 w2 local | 4393 | 6150 | 422 | 540 | 10+2 | 23.0 | 108 | 1.66 |
| b1 w4 local | 3368 | 7850 | 486 | 1236 | 8+4 | 23.1 | 108 | 2.16 |
| b1 w1 2ms | 20352 | 5480 | 1387 | 2377 | 11+1 | 612.3 | 108 | 1.00 |
| b1 w2 2ms | 11573 | 6250 | 1288 | 4654 | 10+2 | 577.7 | 108 | 1.76 |
| b1 w4 2ms | 7571 | 7990 | 1309 | 8860 | 8+4 | 560.0 | 108 | 2.69 |
| b3 w1 local | 3759 | 2980 | 163 | 270 | 11+1 | 21.9 | 84 | 1.00 |
| b3 w2 local | 2913 | 4190 | 176 | 633 | 10+2 | 23.8 | 84 | 1.29 |
| b3 w4 local | 2540 | 6080 | 223 | 1156 | 8+4 | 21.3 | 84 | 1.48 |
| b3 w1 2ms | 15562 | 3090 | 1005 | 2215 | 11+1 | 618.5 | 84 | 1.00 |
| b3 w2 2ms | 9596 | 4210 | 1000 | 4598 | 10+2 | 609.9 | 84 | 1.62 |
| b3 w4 2ms | 6710 | 6820 | 953 | 9046 | 8+4 | 567.6 | 84 | 2.32 |

## Findings

1. **The hypothesis is confirmed.** At 4 workers the inefficient click-through
   suite (B1) shows *better* speedups than the optimized suite (B3) — 2.16 vs
   1.48 locally, 2.69 vs 2.32 under latency — while remaining more expensive
   in absolute terms at every worker count (3368 vs 2540 ms locally, 7571 vs
   6710 ms under latency). A suite with fat, independent, wait-heavy scenarios
   parallelizes *better* precisely because each scenario carries more
   overlappable waste. Speedup alone would crown the worse suite.
2. **Latency improves relative speedup — by inflating the baseline, not by
   improving the suite.** Both variants speed up more under 2 ms latency than
   locally (B1: 2.69 vs 2.16; B3: 2.32 vs 1.48) because network waits overlap
   across workers. The overlap is real, but the absolute cost stays 2–3×
   worse than the local suite: parallelism masks latency expectations exactly
   as the roadmap warned, without removing them.
3. **Fixture cost multiplication is the bill for isolation.** Cumulative
   world-build cost scales linearly with workers (283 → 1236 ms locally —
   and 2377 → 8860 ms under latency, where building each worker's world pays
   the network tax). The skipped-restoration pattern confirms the shape:
   exactly one skipped restoration per worker — the first scenario of every
   worker finds a clean world. SQL work per cell is constant (108 vs 84
   statements) regardless of worker count: parallelism redistributes
   identical work, it does not create or remove any — the multiplication is
   entirely in fixture construction.
4. **CPU is the second bill.** Total process-tree CPU grows monotonically
   with workers in every cell (B1 local: 5220 → 7850 ms) — browser contexts
   and server processes duplicate. Parallel efficiency at 4 workers is
   0.54–0.67 even in the best cells; the loss is fixture duplication plus CPU
   duplication, not scheduling.
5. **No measurable PostgreSQL contention at this scale.** Median restoration
   time is flat across worker counts locally (23 ms) and under latency
   (~570–620 ms, dominated by the network tax). At 4 workers and probe
   scale, the database is not the bottleneck — the contention dimension of
   the joint measurement is real but empty here; it would first appear in
   world-build queuing at larger profiles or worker counts.
6. **Latency compresses the preparation advantage.** Locally, click-through
   scenarios cost 2.1–2.8× the HTTP-preparation ones; under 2 ms latency the
   ratio shrinks to 1.3–1.4× — not because preparation matters less, but
   because the latency-amplified restoration (~600 ms per scenario) becomes a
   shared dominant floor in both variants. The absolute saving per scenario
   actually *grows* (288 → 382 ms): infrastructure noise hides structural
   waste in relative comparisons exactly where the waste is largest.
7. **Individual scenarios barely degrade.** Median scenario duration is
   essentially flat across worker counts — parallel workers do not slow each
   other's scenarios measurably at this scale. What degrades is the invisible
   cumulative cost, not the visible per-test time: exactly why fixture cost
   must be measured rather than assumed.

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
make bench-parallel-e2e      # full matrix: 12 scenarios, 2 ms latency cells
make bench-parallel-e2e-ci   # CI gate: 4 scenarios, 1 ms latency cells
```
