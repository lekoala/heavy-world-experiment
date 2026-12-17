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

| variant | rate | SQL | treatment | execution | cache IO |
|---|---:|---:|---:|---:|---:|
| r0naive | 0% | 18.8 | 2.3 | **10.3** | 0 |
| r1optimized | 0% | 17.3 | 1.9 | **0.3** | 0 |
| r1optimized | 10% | 20.3 | 2.1 | 0.4 | 0 |
| r2fragmentCache | 0% | 14.4 | 0.3 | 0.05 | **13.9** |
| r2fragmentCache | 10% | 22.7 | 1.3 | 0.1 | **27.0** |
| r4pageCache | 0% | **2.2** | 0.2 | 0.04 | 0.4 |
| r4pageCache | 10% | 18.8 | 2.1 | 0.3 | 1.3 |

1. **Data access dominates the request, not rendering**. SQL costs ~17–20 ms
   per run against ~2 ms of treatment and 0.3 ms of optimized execution. Any
   cache that does not eliminate data access is optimizing the smallest part
   of the request.
2. **The fragment cache saves little and pays much at this fragment cost**:
   at zero mutation it cuts treatment+execution from ~2.2 ms to ~0.35 ms — and
   pays **13.9 ms of cache IO** for it. Cache hits are not free; whether they
   are worth their price depends on fragment cost relative to backend cost,
   not on hit rate. At 10% mutation with correct invalidation, IO inflates to
   27 ms (writes, deletes, re-population) and the fragment cache is **strictly
   worse than the uncached optimized reference** on every axis that matters.
   Honest consequence: do not cache cheap fragments.
3. **Only the page cache eliminates the dominant cost**: SQL drops from ~18 ms
   to **2.2 ms** at zero mutation — queries 16→2 — because a hit skips data
   loading entirely. The fragment cache can never do this: it still needs the
   manifest (ids) to know what to render, and its SQL floor is contracted in
   CI (below the uncached reference, strictly above the page cache).
4. **Coarse invalidation destroys the page cache at any nonzero mutation**:
   one committed product mutation discards the whole page — SQL, fragments and
   treatment return exactly to uncached levels. The C1 finding at the result
   layer.
5. **Execution quality first, again**: the file-include execution phase costs
   10.3 ms where loaded-once render functions cost 0.3 ms — a 30× gap that no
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

## Relationship to The Cache Tax## Relationship to The Cache Tax

A compiled-template cache conserves code; a fragment cache conserves a result —
and a result of business data is a consistency obligation. The measured
hierarchy of this experiment is the Phase III principle in its sharpest form:
**execution quality first** (the naive-to-optimized gap is 4× and costs no
correctness), **then caching** (a further 1.5× at zero mutation, paid for in
invalidation wiring and a correctness contract that must be continuously
verified). And the cache layer re-inherits every scoped-cache guarantee from
C1: keying, mutation discovery, lifetime vs validity.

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
