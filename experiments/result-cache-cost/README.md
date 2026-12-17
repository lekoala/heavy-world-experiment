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

## Results (PHP 8.4.28, 200 products × 10 requests, medians of 3 cycles)

Total wall time per run, ms — environment-dependent; the structural counters
below are the portable evidence:

| variant | mutation 0% | 1% | 10% | correct | fragment executions (10%) |
|---|---:|---:|---:|---|---:|
| r0naive | 30.6 | 30.7 | 29.8 | yes | 2000 |
| r1optimized | 7.7 | 8.1 | 7.9 | yes | 2000 |
| r2fragmentCache | 5.3 | 5.4 | 5.8 | yes | 380 |
| r3noInvalidation | 5.3 | 5.3 | 5.5 | **no — stale** | 200 |
| r4pageCache | 5.0 | 7.8 | 7.9 | yes | 2000 |

1. **The fragment cache beats the optimized reference by only ~1.5×, even at
   zero mutation** — and the margin shrinks as mutation rises. Against the
   naive pipeline the same cache looks like a 5.7× improvement. *What a result
   cache is worth depends entirely on what it is compared against*: most of
   the dramatic gain belongs to execution quality, not to caching. This is the
   C3 lesson one level up, and the reviewer's hypothesis measured: the biggest
   potential was never in the cache — it is in the amount of work the pipeline
   is asked to perform.
2. **The optimized uncached reference is flat across mutation rates** (7.7–8.1
   ms) — it has no correctness surface at all. Every cache pays for its
   margin in invalidation machinery and correctness obligations.
3. **Coarse invalidation destroys the page cache entirely under mutation**:
   at any nonzero mutation rate r4 re-executes every fragment of every
   request (2000 executions — identical to no cache) because one changed
   product discards the whole page. At zero mutation it is the fastest
   variant. The C1 targeted-vs-coarse finding reproduced at the rendering
   level, one layer up.
4. **Correct invalidation has a measured price**: at 10% mutation the fragment
   cache re-executes 380 fragments (200 floor + invalidation-driven misses)
   and still wins — narrowly — because hits dominate. The break-even is a
   function of mutation rate and fragment cost, not a universal truth.
5. **The negative control proves the probes**: without invalidation the cache
   serves stale output after every mutated round (correctEveryRequest=false,
   staleObserved=true) — contracted in CI, so "correct" for the other variants
   is evidence rather than blindness.

## Relationship to The Cache Tax

A compiled-template cache conserves code; a fragment cache conserves a result —
and a result of business data is a consistency obligation. The measured
hierarchy of this experiment is the Phase III principle in its sharpest form:
**execution quality first** (the naive-to-optimized gap is 4× and costs no
correctness), **then caching** (a further 1.5× at zero mutation, paid for in
invalidation wiring and a correctness contract that must be continuously
verified). And the cache layer re-inherits every scoped-cache guarantee from
C1: keying, mutation discovery, lifetime vs validity.

## Artifacts

- `bin/result-cache-cost.php` / `benchmarks/results/result-cache-cost.json`
- `tests/assert-result-cache.php` — structural contracts: correctness per
  variant per rate, staleness of the negative control, exact fragment
  execution counts, invalidation accounting, coarse-invalidation cost. No
  timing assertions.
- `make bench-result-cache` / `make bench-result-cache-ci`

## Validity conditions

- In-process harness: the "requests" are sequential renders in one process,
  which models a shared in-memory fragment cache (APCu-like). A cross-process
  cache backend (Redis, filesystem) adds transport costs not measured here;
  the structural counts still apply.
- One fragment per product per page: repetition is across requests, not within
  a page. Pages repeating the same fragment many times per request would
  shift value toward caching inside a single render.
- Mutation is deterministic and version-tracked; invalidation is wired to
  perfect mutation evidence — real applications must discover mutations, the
  cost C1 measured.
- Timings are environment-dependent medians on one machine; counters and
  correctness outcomes are the portable evidence.
