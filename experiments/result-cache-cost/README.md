# Result caching (C5)

When does caching rendered output beat re-executing the rendering pipeline —
measured against a properly optimized uncached reference, not a strawman.
A fragment cache conserves a **result**; unlike a compiled-template cache
(which conserves code), it must answer for the correctness and invalidation
of business data.

## Model

K sequential requests render the same catalogue page of N product fragments.
Each fragment needs **data treatment** (price/date formatting, escaping — the
presentation cost level) plus **template execution**. Between requests a
controlled mutation rate updates products; invalidation is wired per variant
and measured. Ground truth is recomputed independently per request, and the
canonicalized output of every variant is compared against it on every request.

| Variant | Meaning |
|---|---|
| r0naive | file-include execution per fragment — the common unoptimized pipeline whose cost C3 measured |
| r1optimized | **the honest reference**: loaded-once render functions (C3's fastest), prepared view model, zero redundancy — no cache |
| r2fragmentCache | fragment cache keyed by product, correct targeted invalidation |
| r3noInvalidation | fragment cache never invalidated — **negative control** |
| r4pageCache | full-page cache; any mutation invalidates everything |

## Results — cross-process edition (PHP 8.4.28, PostgreSQL 18.7, 100 products × 8 requests, medians of 3 cycles)

**Model**: every request is a fresh child PHP process; the cache backend is a
shared filesystem directory; mutations are committed PostgreSQL writes. A hit
here is a real cross-process hit. Total process wall is dominated by per-request
process boot (~160 ms/child) — itself consistent with the C2/C3 lesson that what
the process cannot retain is repaid per request — so the analysis rests on the
**in-request phase measurements** (SQL / treatment / execution / cache IO) and
the structural counters.

### Structural counters per run (8 requests)

| variant | rate | SQL queries | fragment executions | cache hits |
|---|---:|---:|---:|---:|
| r0naive / r1optimized | any | 16 | 808 | 0 |
| r2fragmentCache | 0% | 10 | 101 | 707 |
| r2fragmentCache | 10% | 24 | 178 | 630 |
| r3noInvalidation | 10% | 10 | 101 | 707 — **stale** |
| r4pageCache | 0% | **2** | 101 | 7 |
| r4pageCache | ≥1% | 16 | 808 | 0 |

### In-request phase costs per run (ms, sums over 8 requests)

| variant | rate | SQL | treatment | execution | cache IO | phase sum |
|---|---:|---:|---:|---:|---:|---:|
| r0naive | 0% | 26.4 | 2.0 | **8.2** | 0 | 36.7 |
| r1optimized | 0% | 24.2 | 1.8 | **0.3** | 0 | 26.3 |
| r1optimized | 10% | 30.1 | 1.8 | 0.3 | 0 | 32.8 |
| r2fragmentCache | 0% | 19.6 | 0.3 | 0.04 | **10.5** | 30.0 |
| r2fragmentCache | 10% | 32.7 | 1.1 | 0.1 | **12.4** | 47.7 |
| r4pageCache | 0% | **4.5** | 0.3 | 0.04 | 0.4 | **5.3** |
| r4pageCache | 10% | 21.3 | 1.7 | 0.3 | 1.1 | 24.3 |

Phase totals are medians over cycles of per-run phase sums (per-cycle
measurements preserved in the artifact), not the last cycle's snapshot.
Absolute timings vary across machines; the structural counts and the
ordering of the variants are the stable evidence.

1. **Data access dominates the request, not rendering**. SQL costs ~17–20 ms
   per run against ~2 ms of treatment and 0.3 ms of optimized execution. Any
   cache that does not eliminate data access is optimizing the smallest part
   of the request.
2. **The fragment cache saves little and pays much at this fragment cost**:
   at zero mutation it cuts treatment+execution from ~2.1 ms to ~0.35 ms — and
   pays **10.5 ms of cache IO** for it, more than five times the work avoided.
   Even counting the SQL it saves, the fragment cache is net-negative at zero
   mutation in this environment (30.0 vs 26.3 ms instrumented). Cache hits are
   not free; whether they are worth their price depends on fragment cost
   relative to backend cost, not on hit rate. At 10% mutation with correct
   invalidation the fragment cache is **strictly worse than the uncached
   optimized reference** on every axis that matters (47.7 vs 32.8 ms) — and
   even executes more SQL queries than the uncached reference (24 vs 16),
   because it must read the manifest, load the missing products and rebuild
   the sidebar on every request. Honest consequence: do not cache cheap
   fragments.
3. **Only the page cache eliminates the dominant cost**: SQL drops from ~24 ms
   to **4.5 ms** at zero mutation — queries 16→2 — because a hit skips data
   loading entirely. The fragment cache can never do this: it still needs the
   manifest (ids) to know what to render, and its SQL floor is contracted in
   CI (below the uncached reference, strictly above the page cache).
4. **Coarse invalidation destroys the page cache at any nonzero mutation**:
   one committed product mutation discards the whole page — SQL, fragments and
   treatment return exactly to uncached levels. The C1 finding at the result
   layer.
5. **Execution quality first, again**: the file-include execution phase costs
   8.2 ms where loaded-once render functions cost 0.3 ms — a ~27× gap that no
   result cache can ever exceed, because a cache hit is at best a zero-cost
   execution.
6. **The negative control proves the measurement**: without invalidation the
   cache serves byte-identical stale fragments after committed mutations
   (correctEveryRequest=false, staleObserved=true, both contracted) — the
   correctness of every other variant is evidence, not blindness.
7. **Correct invalidation must follow data dependencies**: the sidebar
   aggregates stock across products — every mutation invalidates it, not only
   mutations of its current members. Targeted invalidation is as wide as the
   fragment's data dependencies, not as narrow as the row that changed.

## Relationship to The Cache Tax

A compiled-template cache conserves code; a fragment cache conserves a result —
and a result of business data is a consistency obligation. The measured
hierarchy of this experiment is the Phase III principle in its sharpest form:
**execution quality first** (naive-to-optimized costs no correctness), **then
caching only what is expensive enough to be worth its IO** — here the page as
a whole, not its cheap fragments. The fragment cache is net-negative even at
zero mutation in this environment; the page cache divides the instrumented
cost by five at zero mutation and falls back exactly to the uncached cost at
any nonzero mutation rate. And the cache layer re-inherits every scoped-cache
guarantee from C1: keying, mutation discovery, lifetime vs validity.

## Artifacts

- `bin/result-cache-cost.php` (orchestrator) + `bin/result-cache-request.php`
  (fresh child per request) / `benchmarks/results/result-cache-cost.json`
- `tests/assert-result-cache.php` — structural contracts: correctness per
  variant per rate, staleness of the negative control, exact execution counts,
  invalidation accounting, coarse-invalidation cost, the fragment-cache SQL
  floor. No timing assertions.
- `make bench-result-cache` / `make bench-result-cache-ci`

## Validity conditions

- Fresh child process per request; shared filesystem cache backend. A network
  cache backend (Redis) would add latency per operation; an in-memory local
  backend (APCu) would reduce IO cost. The structural counts are
  backend-independent; the IO timing ratio is not.
- Fragment cost here is realistic-but-modest presentation work. Expensive
  fragments (heavy treatment, nested rendering) shift the break-even toward
  fragment caching — the artifact provides the phase decomposition needed to
  evaluate any given case.
- Invalidation is wired to perfect mutation evidence (the mutation process
  writes the events); real applications must discover mutations — the cost C1
  measured.
- Total process wall is dominated by process boot; conclusions rest on phase
  measurements and counters, not wall ratios.
- Environment: PHP 8.4.28 static build (no OPcache), PostgreSQL 18.7 local
  socket-free TCP, single machine, no parallelism — sequential requests.
