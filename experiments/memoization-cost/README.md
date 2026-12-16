# C0 — Memoization versus architecture

Status: complete, evidence frozen for the published artifact.  
Experiment family: compilation/metadata reuse — no; **scoped memoization** — yes. This experiment does not study persistent result caching, compiled containers or template compilation; those belong to other families of the Phase III taxonomy and must not be conflated with it.

## Question and hypothesis

Can memoization make an inefficient architecture appear equivalent to an efficient one when observing only downstream work?

The hypothesis is yes: two implementations executing the same four SQL queries can differ by a factor of twenty-five in logical read demand, and SQL-level instrumentation alone cannot see the difference. The expected evidence goes further: demand-level instrumentation is cheap, structural and sufficient to expose it.

## Protocol

The workload is the P2 customer order-history read, unchanged: same fixture construction through the real services, same scales (1, 10, 25, 50, 100 orders), same correctness contract — every implementation returns the identical observable structure for the same customer.

Six implementations are compared:

| Variant | Implementation | Memoization |
|---|---|---|
| M0 | Efficient reference (the P2 Q0 shape) | none |
| M1 | Redundant reads (the P2 Q2 shape: a defensive ownership guard re-reads the customer row per order) | none |
| M2 | The exact redundant logic of M1 | scoped, at the customer gateway |
| M3 | Explicit reuse: the already-available customer row satisfies the ownership contract | none — no redundant demand exists |
| M4 plain | Three independent consumers (header, ownership audit, contact label), each legitimately needing the customer row under its own contract | none |
| M4 memo | The same composition, unmodified consumers | scoped, at the shared gateway |

All variants verify the same real ownership invariant — every returned order must belong to the customer — consuming the iterated order. The redundant implementations satisfy it by re-reading the customer row per order; that re-read is the redundancy under study, not a synthetic probe. M4's consumers carry real observable responsibilities: the audit verifies per-order ownership, and the contact label is an input to a cross-consumer consistency check that fails if two independent reads ever disagree — the check a stale cache would break.

M4 matters because memoization must not be evaluated exclusively against artificially inefficient implementations. Independent consumers may legitimately require the same information without being aware of each other; no consumer in M4 is inefficient, and the redundant demand emerges from composition itself.

The memoization scope is one measurement cell. Each cell contains two sequential invocations of the same operation: the first call is the cold scope, the second exposes repetition inside one scope. Entries never outlive the scope object; there is no invalidation machinery.

## Instrumentation: the smallest extension

Observing logical read demand independently from SQL execution required exactly two experiment-local pieces, neither of which is a shared abstraction:

- `DemandRecorder` — a counter. Every logical read request is recorded by operation (`customer`, `orders`, `lines`, `payments`) whether or not it reaches the database.
- `ScopedMemoizer` — a lookup table whose lifetime is the scope object, with hit/miss accounting.

Customer reads pass through a `CustomerGateway` which records demand before consulting the optional memoizer. Nothing else changed: same `Database`, same `QueryRecorder`, same SQL. The memoizer does not change results — correctness is verified by identical JSON encoding across all variants at every scale.

## Measured results

Source artifact: `benchmarks/results/memoization-cost.json`; PostgreSQL 18.7 Docker service, PHP 8.4.15, kaly-db 0.3.0. Counts are exact structural facts; wall times are indicative single-capture values at this small scale.

Cold-scope counts at scale 100 (one invocation of the history read):

| Variant | Logical demand | SQL executed | Memo hits | Entries retained |
|---|---:|---:|---:|---:|
| M0 efficient | 4 | 4 | — | 0 |
| M1 redundant | 104 | 104 | — | 0 |
| M2 redundant + memoization | **104** | **4** | 100 | 1 |
| M3 explicit reuse | 4 | 4 | — | 0 |
| M4 plain composition | 6 | 6 | — | 0 |
| M4 memoized composition | 6 | 4 | 2 | 1 |

Repeated invocation inside the same scope:

| Variant | SQL executed |
|---|---:|
| M0 | 4 |
| M1 | 104 |
| M2 | **3** |
| M3 | 4 |
| M4 memo | **3** |

## Findings

1. **SQL-level instrumentation cannot distinguish an efficient architecture from an inefficient but successfully memoized one.** M0, M2 and M3 all execute exactly 4 queries at every scale. Their logical demand is 4, 104 and 4. The demand gap equals the order count exactly, at every scale. Observing only the database, the memoized redundant implementation is indistinguishable from the efficient reference — the cache does not reduce the demand, it conceals it.

2. **Memoization makes performance scope-dependent.** The second invocation inside the M2 scope executes 3 queries instead of 4; M0 and M3 execute 4 again, M1 executes 104 again. A measurement of the memoized implementation is a measurement of its warmth, not only of its architecture. This is the scoped-preview of the cold-start question C6 generalizes.

3. **The demand signal is structural, not temporal.** Demand counts are exact integers stable across runs, growth shape is linear for the redundant implementations and constant for the efficient ones, and the hit/miss conservation law (lookups = hits + misses) is verifiable. None of this requires a timing threshold.

4. **Entries are bounded by key cardinality, not demand volume.** M2 retains 1 entry while absorbing 100 redundant demands. The cardinality probe confirms the scaling dimension directly: reading the 5 distinct scale customers twice each in one memoized scope retains exactly 5 entries (10 reads, 5 hits, 5 misses). Memory cost scales with distinct keys, not with the redundancy hidden — a favorable property that says nothing about whether the demand should exist.

5. **A high hit rate may reward redundancy rather than architecture.** M2 shows a 99.0% hit rate (100 hits, 1 miss) at scale 100 — excellent by naive cache metrics — precisely because the demand it absorbs is the redundancy we want to eliminate. M4, the legitimate composition, shows 66.7% (2 hits, 1 miss). This is the C0 mirror of the P6 paradox: a good speedup can reward parallelizable waste; a good hit rate can reward memoizable waste. *A high cache hit rate may tell you more about the redundancy of your application than about the quality of your cache.*

6. **Legitimate composition benefits without artificial coupling.** In M4, three independent consumers each read the same row under their own contracts: 6 demands, 6 queries. Memoization at the shared gateway drops execution to 4 with the consumers unmodified and unaware of each other. Here the cache eliminates genuinely unavoidable redundancy — the demand cannot be restructured away without coupling the consumers. This is the case where scoped memoization is honest optimization rather than concealment.

7. **M3 dominates M2 in the conditions studied here.** Same 4 queries, same correctness, zero entries, zero hit/miss machinery, no scope lifetime to reason about, no warmth dependence. This dominance is architectural, not temporal: the experiment does not demonstrate a general performance superiority — inside a warm scope, M2's repeated invocation even executes one fewer query than M3's constant count (3 vs 4), because memoization crosses operation boundaries within its scope while explicit reuse does not. What M3 never has is a cache lifetime to reason about; what M2 always has is warmth-dependent behavior. Where restructuring is possible, reduce before caching — where it is not, as in M4, scoped memoization is the honest tool.

## What this experiment does not show

- **Correctness.** Every memoized read here is inside one scope with a read-only workload: stale data cannot exist. Scope consistency, mutation invalidation, rollback and cross-scope leakage are the subject of C1 and deliberately absent here.
- **Timing and memory significance.** Wall times at this scale are dominated by fixed costs; they are recorded but support no conclusion. Per-variant memory is deliberately not reported: PHP exposes only process-cumulative peak usage, which cannot be attributed to a single variant — an earlier version of this artifact exported it and the figure was removed rather than misinterpreted. The demand/origin distinction is structural and needs neither timing nor memory.
- **Generality of the gateway.** `CustomerGateway` is experiment-local. Whether production code should expose demand this way is an open question this experiment deliberately does not answer.

## Assertion contract

`tests/assert-memoization-cost.php` enforces count-based invariants only: matrix completeness, correctness evidence required at every scale, warm-invocation result identity, m1/m2 demand equality (same shape), m2/m0/m3 cold SQL equality **and shape/multiplicity signature equality** (concealment), demand gaps equal to the order count, memo conservation, warm/cold repetition behavior, entries bounded by cardinality with a multi-customer probe, and M4 composition honesty. No wall-clock thresholds.

## Where this layer sits

C0 adds a measurement layer above everything Phase II built, and each layer sees what the next one cannot:

| Layer | Established in | What it observes |
|---|---|---|
| Application demand | C0 | Logical read requests |
| Cache boundary | C0–C1 | Lookups, hits, misses, invalidations |
| SQL execution | P2 | Statements and query shapes |
| Database execution | P3 | Plans, rows filtered, buffers, sorts |
| Infrastructure | P4 | Network exchanges and latency |

Whether production application code should expose demand this way — at repositories, gateways or services — is deliberately left open. The following experiments should reveal real needs before any API is designed.

## Reproduction

```sh
make bench-memoization-cost      # full scales 1,10,25,50,100
make bench-memoization-cost-ci   # CI scales 1,25,50
```
