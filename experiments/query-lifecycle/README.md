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

| Variant | prepares (100 rows) | executes | live server statements |
|---|---:|---:|---:|
| q1fresh | 100 | 100 | yes |
| q2reused | 1 | 100 | yes |
| q3grouped | 1 | 1 | yes |
| q4kalydb | **100** | 100 | yes |
| q5emulatedReused | 1 | 100 | **0 — never reaches the server** |

The existing abstraction re-prepares on every operation — measured, consistent
with its documented design rule ("no prepared statement cache"). Emulated
prepares are client-side string substitution: `pg_prepared_statements` stays
empty. The artifact distinguishes **live server-side statements** (a snapshot
of connection-local resources) from **cumulative preparation work** (the
client-side prepares counter) — the two measure different things.

### Matched transaction comparison — the reviewer's correction

The original autocommit workload conflated statement, network AND transaction
lifecycle savings: every autocommit insert is its own transaction. The
consolidated matrix runs every variant in both modes. Wall time in ms,
environment-dependent medians on one machine — rows=1000 cells are the stable
scale (rows=100 direct cells show visible machine dispersion, preserved
per-cycle in the artifact):

| rows=1000 | direct autocommit | direct explicit tx | 2 ms autocommit | 2 ms explicit tx |
|---|---:|---:|---:|---:|
| fresh per row | 441 | 247 | 13615 | 14792 |
| reused (1 prepare) | 208 | **89** | 4927 | 4737 |
| grouped | 20 | 19 | 152 | 150 |
| kaly-db | 426 | 353 | 13763 | 13349 |
| emulated reuse | 243 | 140 | 4699 | 4407 |

1. **The transaction lifecycle is a separate cost layer**: at 1000 rows
   direct, explicit transactions save ~44% for fresh-per-row (441→247) and
   ~57% for reuse (208→89) — per-row commit is expensive independent of
   prepare. Under 2 ms latency the transaction dimension becomes invisible:
   round trips dominate everything.
2. **Statement reuse halves repetitive-write cost even inside the same
   transaction mode** (247→89 ms explicit tx, 441→208 autocommit, at 1000 rows
   direct) — prepare is real server work, not only a network flight. Under
   latency the gap is ~3×.
3. **Grouped SQL dominates everything under latency** — ~90× faster than
   fresh-per-row at 1000 rows/2 ms — because it eliminates round trips, not
   because it reuses anything. Classified as a different contract: the failure
   unit becomes the chunk.
4. **The answer to the experiment question remains yes**: explicit statement
   reuse provides meaningful improvement for repetitive writes and fixture
   construction — but grouping dwarfs it wherever the contract permits, and
   transaction batching is a third independent layer. Reuse is the fallback
   when row-granular failure semantics must be preserved.
5. **Emulated prepares are not cheaper than native reuse** — client-side
   substitution still pays per-execution escaping, and the server never sees
   a reusable plan.

### Correctness controls

- **Complete row values verified every cycle**: every stored row compared
  against the generated input (sku, nullable name, price, boolean) — not just
  counts. Per-cycle results preserved in the artifact with CPU and memory
  deltas.
- **Reuse after transaction failure and recovery**: correct, contracted.
- **Connection lifetime, uninstrumented PDO, real backend identifiers**: the
  backend process (verified via `pg_backend_pid()` against `pg_stat_activity`
  from a second connection) **stays alive after the PDO handle is dropped
  while a statement object lives**, and dies once the statement is dropped.
  Statements are connection-local resources that extend connection lifetime —
  contracted in CI.
- **Type fidelity**: `execute(array)` cannot express types — a PHP `false`
  becomes `''`, which PostgreSQL rejects as a boolean. Typed `bindValue`
  binding is the correct usage for reused statements, and it is part of the
  measured work.

### Query compilation (C4.2) — corrected measurements

**The first version of this experiment was itself a cache-correctness bug**:
`ORMSetup` dev mode silently installs in-process ArrayAdapters for metadata
AND query caches, so the supposedly uncached variants were already cached.
The consolidation uses a plain `Configuration` (no caches at all) with
explicit per-variant opt-in, and measures boot in fresh child processes —
in-process reuse is never generalized to cross-request performance.

| Measurement | cost per fresh process |
|---|---:|
| boot + attribute metadata, no cache at all | **24.3 ms** |
| same, filesystem cache cold (construct + write) | 29.4 ms |
| same, filesystem cache warm (retrieve) | **10.2 ms** |
| DQL compilation, truly uncached (`useQueryCache(false)`, zero cache traffic — contracted) | **86 µs** |
| DQL compilation, explicit query cache | 24 µs |
| DQL compilation, reused Query object | 10 µs |

The uncached DQL parse is **4× more expensive than the first version reported**
— the implicit cache was hiding real parse cost. Cross-process metadata
retrieval saves ~58% of uncached boot, not the ~99% that in-process reuse
suggested. Query-cache hit accounting remains exact (hits = repetitions −
distinct shapes) and `useQueryCache(false)` produces zero cache traffic —
both contracted in CI.

### Read side: generic versus custom plans (reviewer extension)

A skewed products table (category 1 = 95% of rows; rare categories a handful
each), SQL-level `PREPARE`/`EXECUTE`/`EXPLAIN EXECUTE` per execution number:

- **rare parameter**: index scan throughout — correct either way.
- **common parameter**: first executions use a seqscan custom plan (right for
  95% selectivity), then the statement switches to the **generic plan — an
  index scan the custom planner never chose for this parameter**. Forcing
  `plan_cache_mode = force_generic_plan` confirms: the generic plan is an
  index scan for both parameters.

The inversion is the finding: once the generic plan wins, a reused statement
plans for the average case while serving the extreme. Statement reuse has a
read-side correctness-relevant cost invisible to write benchmarks — the query
is still correct, but the access strategy is no longer the one the planner
would choose knowing the parameter.

## Relationship to The Cache Tax## Relationship to The Cache Tax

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
- `bin/orm-compile-cost.php` + `bin/orm-boot-probe.php` / `benchmarks/results/orm-compile-cost.json`
- `bin/plan-selectivity.php` / `benchmarks/results/plan-selectivity.json`
- `tests/assert-query-lifecycle.php` — structural contracts: prepare/execute
  counts per variant, per-cycle row-value correctness, rollback-reuse probe,
  backend-pinning probe, emulated zero-live-statement evidence, exact
  query-cache hit accounting, zero cache traffic with `useQueryCache(false)`,
  fresh-process boot coverage, generic/custom plan inversion. No timing
  assertions anywhere in the gate.
- `make bench-query-lifecycle` / `make bench-query-lifecycle-ci`

Versions pinned in the artifacts (`php`, `postgres`, `lekoala/kaly-db`,
`doctrine/orm`, `doctrine/dbal`).

## Validity conditions

- PostgreSQL 18.7 over TCP; the latency proxy adds delay per network flight.
  Direct-connection numbers include real server work but no network latency.
- The workload is INSERT-dominated repetitive writes; the read side is
  covered structurally by the plan-selectivity probe (generic vs custom
  plans), not by timing measurements.
- Small cells (100 rows direct) show visible machine dispersion; per-cycle
  measurements are preserved in the artifact and the conclusions rest on the
  rows=1000 scale and on structural counts.
- Timings are environment-dependent medians of 3 cycles on one machine;
  structural counts are the portable evidence.
