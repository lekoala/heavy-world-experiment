# Query and statement lifecycle (C4)

How much database work can be reused without caching business data? This
experiment measures the statement lifecycle directly: client-side prepare and
execute counts, server-side prepared statements as protocol evidence, wall time
direct and under controlled network latency — plus, separately, ORM query
compilation (never confused with PostgreSQL execution planning or cached query
results).

## What is measured

**C4.1 — Statement reuse** on a repetitive-write workload: a catalogue import
(the fixture-construction case) inserting rows with changing values AND types
(nullable text, integers, booleans, unicode). Transaction boundaries are
identical across variants; every cell re-counts inserted rows and verifies
value fidelity.

| Variant | Meaning |
|---|---|
| q1fresh | fresh `prepare()` + execute for every row |
| q2reused | one explicit `prepare()`, reused on the same connection |
| q3grouped | chunked multi-row INSERT — **a different failure contract** (a chunk fails or succeeds atomically), classified separately, never blended with row-granular variants |
| q4kalydb | the existing abstraction-layer behavior (`Table::insert`) |
| q5emulatedReused | reuse with `PDO::ATTR_EMULATE_PREPARES=true` — client-side substitution |

**C4.2 — Query compilation** (Doctrine ORM): EntityManager boot with attribute
metadata construction, uncached versus metadata-cached; DQL-to-SQL compilation
of K distinct query shapes repeated N times, with no query cache, with a PSR-6
query cache, and with a reused Query object.

## Results (PHP 8.4.28, PostgreSQL 18.7, medians of 3 cycles)

### Statement lifecycle — structural counts

| Variant | prepares (100 rows) | executes | server statements |
|---|---:|---:|---:|
| q1fresh | 100 | 100 | yes |
| q2reused | 1 | 100 | yes |
| q3grouped | 1 | 1 | yes |
| q4kalydb | **100** | 100 | yes |
| q5emulatedReused | 1 | 100 | **0 — never reaches the server** |

The existing abstraction re-prepares on every operation — measured, consistent
with its documented design rule ("no prepared statement cache"). Emulated
prepares are client-side string substitution: `pg_prepared_statements` stays
empty, the protocol evidence contracted in CI.

### Wall time — direct connection vs 2 ms latency per network flight

| rows | variant | direct | 2 ms latency | latency amplification |
|---:|---|---:|---:|---:|
| 100 | q1fresh | 36.2 ms | 1421 ms | 39× |
| 100 | q2reused | 18.2 ms | 452 ms | 25× |
| 100 | q3grouped | 2.8 ms | **11.0 ms** | 4× |
| 100 | q4kalydb | 41.1 ms | 1331 ms | 32× |
| 1000 | q1fresh | 353 ms | 14587 ms | 41× |
| 1000 | q2reused | 191 ms | 4614 ms | 24× |
| 1000 | q3grouped | 20.0 ms | **146 ms** | 7× |

Environment-dependent timings; the structural counts above are the stable
evidence. Ratios at this scale, on this harness:

1. **Explicit statement reuse halves repetitive-write cost even with zero
   network latency** (36→18 ms at 100 rows) — prepare is real work on the
   server, not only a network flight. Under 2 ms latency the gap becomes 3.1×.
2. **Grouped SQL dominates everything under latency** — 129× faster than
   fresh-per-row at 100 rows/2 ms — because it eliminates round trips, not
   because it reuses anything. It is classified as a different contract: the
   failure unit becomes the chunk.
3. **The answer to the experiment question is yes**: explicit statement reuse
   provides meaningful improvement for repetitive writes and fixture
   construction — but grouping dwarfs it wherever the contract permits. Reuse
   is the fallback when row-granular failure semantics must be preserved.
4. **Emulated prepares are not cheaper than native reuse** (24 vs 18 ms direct
   at 100 rows; slightly worse at 1000 rows) — client-side substitution still
   pays per-execution escaping, and the server never sees a reusable plan.
   There is no lazy middle ground where emulation wins.

### Correctness controls

- **Reuse after transaction failure and recovery**: a statement object reused
  after its transaction rolls back (including a constraint violation inside
  the transaction) executes correctly — the rolled-back rows are absent, the
  post-rollback write lands. Contracted in CI.
- **Connection replacement**: a `PDOStatement` pins its connection internally —
  dropping the `PDO` handle does not close the connection while a statement
  object lives. Statements are connection-local resources; they cannot migrate,
  and they quietly extend connection lifetime.
- **Type fidelity**: `execute(array)` cannot express types — a PHP `false`
  becomes `''`, which PostgreSQL rejects as a boolean. Typed `bindValue`
  binding is the correct usage for reused statements, and it is part of the
  measured work. Nulls, booleans and integers round-trip correctly through
  both native and emulated prepares once typed.

### Query compilation (C4.2)

| Measurement | cost |
|---|---:|
| EntityManager boot + attribute metadata for 9 entities, uncached | **12.6 ms** |
| same, metadata cache warm | **0.09 ms** (~145× less) |
| DQL compilation, no query cache, fresh Query per repetition | 21 µs |
| DQL compilation, PSR-6 query cache | 14 µs — hits exactly repetitions−shapes (190/200), contracted |
| DQL compilation, reused Query object | 15 µs |

ORM query compilation is small per query but pure repetition; the metadata
cache is the dominant artifact (two orders of magnitude at boot), not the DQL
parse cache. This is compilation caching — the artifact is the parsed query
plan, not a result and not a PostgreSQL execution plan.

## Relationship to The Cache Tax

A prepared-statement pool *is* a cache: its entries are connection-local
resources with a correctness contract (connection affinity, transaction
state interaction, type binding) — not just a hit rate. And the measured
hierarchy of this experiment is the Phase III principle again: **reduce before
caching** — grouping eliminates work; reuse caches the preparation of work
that remains necessary; emulation hides the preparation from the server
without eliminating it.

An automatic prepared-statement cache was **not** implemented in the database
abstraction, per the experiment scope. What the evidence supports is narrower:
where an application knows a statement is repetitive (fixture construction,
imports, batch writes), explicit reuse or explicit grouping is a local
decision with a measured payoff and no new global guarantee to maintain.

## Artifacts

- `bin/query-lifecycle.php` / `benchmarks/results/query-lifecycle.json`
- `bin/orm-compile-cost.php` / `benchmarks/results/orm-compile-cost.json`
- `tests/assert-query-lifecycle.php` — structural contracts: prepare/execute
  counts per variant, correctness per cell, rollback-reuse probe, emulated
  zero-server-statement evidence, query-cache hit accounting.
- `make bench-query-lifecycle` / `make bench-query-lifecycle-ci`

Versions pinned in the artifacts (`php`, `postgres`, `lekoala/kaly-db`,
`doctrine/orm`, `doctrine/dbal`).

## Validity conditions

- PostgreSQL 18.7 over TCP; the latency proxy adds delay per network flight.
  Direct-connection numbers include real server work but no network latency.
- The workload is INSERT-dominated repetitive writes; read-heavy reuse
  patterns (same statement, varying selectivity) were not measured — generic
  vs custom server-side plans are a separate question the plan explicitly
  reserves.
- Timings are environment-dependent medians of 3 cycles on one machine;
  structural counts are the portable evidence.
