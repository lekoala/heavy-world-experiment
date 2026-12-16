# Query plans — structural access-strategy contracts

Can tests detect inefficient database access strategies without fragile
execution-time thresholds? Query counts alone are insufficient — one query can
perform more work than a hundred selective indexed queries. This experiment
complements P2 (how much work the application asks for) with the planner
dimension (how much work the database must do to answer).

## Protocol

Representative application SQL, executed and explained through the **same
constants** (`CustomerOrderQueries::HISTORY_SQL`, `STATUS_AGGREGATE_SQL`) — no
separate copy is maintained for plan inspection:

- paginated customer order history: equality predicates on customer and
  status, descending creation ordering, `LIMIT 20`;
- per-status aggregate for one customer: no ordering, no limit — the whole
  matching fraction must be read.

Data profile: a narrow plan-specific volume profile — 100k bulk-generated
orders with controlled skew (customer 1: exactly 5 orders, high selectivity;
customer 2: ~40% of the table, low selectivity; 498 other customers share the
rest) and unique `created_at` values. **Deviation explicitly documented**: the
volume rows are bulk-generated rather than service-built because planner
distinctions require table sizes that service-level generation cannot reach in
practical experiment time. This is the narrowly scoped plan data profile
sanctioned by roadmap P3.2 — it is not the reference world, and the general
fixture world is untouched. Foreign keys are satisfied and `ANALYZE` runs
after generation and after every index-configuration change.

Index configurations per cell: intended composite
`(customer_id, status, created_at)`; dropped; inadequate simple
`(customer_id)` only. Plan inspection uses the released kaly-db
`PostgresTableFactory::explain()` / `QueryPlan` helpers — non-executing
`EXPLAIN (FORMAT JSON)` under the normal planner configuration.

## Measured results

Artifact: `benchmarks/results/query-plans.json` (PostgreSQL 18.7, PHP 8.4.15,
100k orders). Costs are planner estimates reported as facts, never asserted.

| Cell | Plan nodes | Sort | Seq scan | Cost |
| --- | --- | --- | --- | --- |
| history selective, intended index | Limit → Index Scan (composite) | no | no | 79 |
| history selective, index dropped | Limit → Sort → **Seq Scan** | yes | yes | 2533 |
| history selective, inadequate `(customer_id)` | Limit → Sort → Bitmap Heap Scan | yes | no | 351 |
| history non-selective, intended | Limit → Index Scan | no | no | 4 |
| aggregate selective, intended | Bitmap Heap Scan over composite | — | no | 348 |
| aggregate **non-selective**, intended | **Seq Scan — chosen with the perfect index present** | — | yes | 2578 |
| categories (10 rows), pkey available | Seq Scan | — | yes | 1 |

Findings:

1. **The intended invariant is structurally assertable**: selective paginated
   history uses the composite index, never scans `orders` sequentially, never
   sorts explicitly. Dropping the index surfaces both the sequential scan and
   the sort — the contract detects the regression without any timing
   measurement.
2. **The inadequate middle ground is its own pathology**: a `(customer_id)`
   index eliminates the plain sequential scan but cannot satisfy the ordering,
   so the expensive sort remains. Contracts must check sort avoidance
   separately, not only scan type.
3. **A sequential scan can be perfectly legitimate** — the first required
   counter-example: the identical aggregate SQL reads through the index for
   the selective customer and scans sequentially for the customer holding 40%
   of the table. Both plans are correct. The planner-override diagnostic
   quantifies it: forcing the index-driven alternative (`enable_seqscan=off`,
   reported separately and never as evidence of a natural decision) costs
   2949 versus 2582 for the natural sequential scan — the scan wins by the
   planner's own cost model. This comparison reveals the planner's cost-model
   preference only; it does not by itself prove the natural plan is faster in
   actual execution. Any universal sequential-scan prohibition would
   false-positive on exactly this cell.
4. **An index scan is not inherently efficient** — the second required
   counter-example: the planner ignores the available primary-key index on the
   10-row categories table and scans it sequentially, correctly.
5. **Parameterized `EXPLAIN` through the kaly helper reflects selectivity** —
   verified by an executable probe in the protocol itself: the same access
   pattern explained with bound parameters and with inline literals produces
   identical node types and index usage, so plan contracts can inspect the
   application's own parameterized SQL without rewriting it.
6. **Functional results are invariant across index configurations** — verified
   per configuration, not only after the plan cells: digests of the selective
   history, non-selective history and aggregate are identical under intended,
   dropped and inadequate configurations. The index changes the access
   strategy, never the result.
7. **The ordering shape matters more than expected**: an early probe variant
   ordering by `id DESC` made the primary-key backward scan attractive in
   nearly every configuration, hiding the distinctions. The experiment
   documentation records this because access-pattern choice is part of what a
   plan contract must pin down.
8. **EXPLAIN ANALYZE correlation** (P3.4, separate controlled probe on trusted
   read-only experimental SQL): the selective intended execution reads 5
   actual rows in one loop with 2 hit + 3 read blocks at the scan node and
   zero rows removed by filter, while the same query without the index scans
   the full relation — 100 000 rows removed by filter over 1031 hit blocks at
   the scan node. Scan-node metrics (including rows removed by filter) are
   exported alongside the root-node numbers; structure and actual work
   correlate as expected. Application SQL is never automatically executed
   through EXPLAIN ANALYZE.

## Useful contracts and their limits

Assertable structural contracts for a specified selective access pattern on a
large relation:

- no sequential scan of the specified large relation;
- use of the suitable index where that is a meaningful invariant;
- avoidance of an explicit expensive sort.

And their explicit limits, demonstrated by the counter-examples:

- never a universal sequential-scan prohibition — legitimacy is
  distribution-dependent, so contracts must name the access pattern **and**
  the data distribution they apply to;
- never exact plan trees, exact costs or exact row estimates — node types and
  index usage for a specified relation are the stable assertions;
- planner-override settings are diagnostic-only, reported separately, and are
  never evidence of natural planner behavior;
- contracts are PostgreSQL-version- and statistics-sensitive: validate them
  after upgrades and keep `ANALYZE` part of the protocol.

## Limitations

- Single PostgreSQL version (18.7); cost values are illustrative.
- The skewed distribution is synthetic and bimodal by design; real
  distributions may sit in planner-insecure regions near the boundary.
- No concurrency, no cache-state control beyond buffer counts in the separate
  probe.
- The deviation from service-built fixtures is accepted for volume rows only
  and documented above.

## Reproduction

```sh
php bin/query-plans.php             # → benchmarks/results/query-plans.json
php tests/assert-query-plans.php    # structural contracts
make bench-query-plans              # both
make bench-query-plans-ci           # CI gate (identical protocol; generation is cheap)
```
