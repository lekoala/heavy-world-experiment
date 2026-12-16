# Transaction cost experiment

## Verdict

Nested savepoints are not automatically necessary merely because one service calls another. For the measured order workflows, their failure always propagates to the enclosing use case, so use-case-owned transactions preserve the required invariants with **60% fewer transaction-control statements** in the committed order workload.

That does not make savepoints obsolete. The failure matrix proves the exact case where they are necessary: if an outer operation intentionally catches a PostgreSQL error from an inner operation and then continues in the same transaction, only the savepointed T1 architecture can recover. Without a savepoint, PostgreSQL leaves the outer transaction in the aborted `25P02` state.

For operations already reduced to one atomic SQL statement, explicit per-operation transaction control is redundant when no broader grouping is required. In the committed fixture workload, native single-statement atomicity reduced transaction-control statements by **86.2%** on Standard compared with T1 and application seed SQL by **27.9%** by combining each inventory write with its required stock-movement insert in one data-modifying CTE.

For committed independent catalogue imports, every grouped-transaction mode was faster than individual autocommit at the measured 100/250-row sizes in this run. One transaction per cycle was 19% faster on Small and 39% faster on Standard; the fastest mode was 50-row batches on Small and one transaction per cycle on Standard, while 10-row batches were intermediate. These modes provide different failure semantics. T4 is therefore a workload-contract choice, not a replacement for atomic order creation or stock transfer.

No upstream Kaly API change is currently justified. The experiment needed only local composition around the existing `TransactionManager` behavior.

## Question

How much transactional infrastructure work comes from architectural conventions rather than necessary business guarantees?

The initial experiment showed a large volume of transaction-control operations. Volume alone does not prove runtime cost or redundancy. This experiment therefore separates:

- atomicity, isolation, durability and recoverability;
- top-level business operations from nested service participation;
- application SQL work from transaction-control work;
- shared-world test isolation from committed database behavior;
- correctness guarantees from timing effects.

## Artifacts and reproduction

Measured artifacts:

- [../../benchmarks/results/transaction-cost.json](../../benchmarks/results/transaction-cost.json) — Small and Standard benchmark matrix, five cycles per cell;
- [../../benchmarks/results/transaction-cost-correctness.json](../../benchmarks/results/transaction-cost-correctness.json) — correctness, failure, concurrency and lock-wait matrix;
- [../../benchmarks/results/ci-transaction-cost.json](../../benchmarks/results/ci-transaction-cost.json) — probe-sized CI artifact when the CI gate has run locally.

Reproduce on a disposable PostgreSQL database:

```sh
docker compose up -d --wait
composer install
make test-transaction-cost          # correctness and failure matrix
make probe-transaction-cost         # writes the correctness artifact
make bench-transaction-cost-ci      # probe structural gate
make bench-transaction-cost         # Small+Standard measured matrix
```

The measured artifact was produced with PHP 8.4.15, PostgreSQL 18.7, kaly-db 0.3.0 (`a73a1dc`), kaly-tests 0.14.0 (`c9897e5`), kaly-mago 0.5.0 (`4c1351a`) and Mago 1.66.3 (`022001f`). CPU measurements cover the PHP benchmark process only and exclude the PostgreSQL server process.

## Instrumentation

`MeteredPdo` now breaks driver-level transaction control into:

- `BEGIN`;
- `COMMIT`;
- `ROLLBACK`;
- `SAVEPOINT`;
- `RELEASE SAVEPOINT`;
- `ROLLBACK TO SAVEPOINT`.

`TransactionTaxRecorder` attributes those operations to fixture construction, test isolation or business work. Operation paths distinguish top-level and nested business operations; for example `order.place>inventory.reserveStock` is a nested inventory call, while `order.place` is the owning use case. The recorder also measures control-statement duration, explicit transaction lifetime from `BEGIN` to `COMMIT`/`ROLLBACK`, and savepoint scope lifetime. Explicit transaction lifetime includes business SQL work and must not be interpreted as commit cost alone.

The instrumentation canary proves that the expected structural differences are observed rather than accidentally measuring nothing.

## Business invariants and transaction ownership

| Operation | SQL shape | Partial success acceptable? | Independently callable? | Independent recovery boundary required? | Failure behavior needed in an enclosing operation | Concurrency requirement |
|---|---:|---:|---:|---:|---|---|
| `catalog.createCategory` | one insert | no | yes | no | propagate | unique-key conflict is atomic |
| `catalog.createProduct` | validation plus one insert | no for normal catalog use; yes only for the explicitly tolerant import workflow | yes | no, unless the caller intentionally continues after a database error | propagate in normal use | unique-key conflict is atomic |
| `catalog.deactivateProduct` | one conditional update | no | yes | no | propagate | conditional update is atomic |
| `customers.register` | one insert | no | yes | no | propagate | unique-key conflict is atomic |
| `inventory.createWarehouse` | one insert | no | yes | no | propagate | unique-key conflict is atomic |
| `inventory.receiveStock` | stock upsert plus required movement; one data-modifying CTE in T3 | no | yes | no | propagate | PostgreSQL row/upsert semantics preserve the paired write |
| `inventory.reserveStock` | conditional stock update plus required movement; one data-modifying CTE in T3 | no | yes | no | invalidate the order | concurrent reservations must not oversubscribe available stock |
| `inventory.releaseStock` | conditional stock update plus required movement; one data-modifying CTE in T3 | no | yes | no | invalidate cancellation | concurrent release must not make reservations negative |
| `inventory.transferStock` | several writes and two movements | no | yes | no | invalidate the transfer | source availability must remain correct under concurrency |
| `order.place` | order, product reads, reservations, lines and total update | no | yes | no | invalidate the complete order | reservations must remain atomic with the order |
| `order.cancel` | order read, releases and status update | no | yes | no | invalidate the complete cancellation | releases must remain atomic with the status change |
| `order.confirmPayment` | order read, payment insert and status update | no | yes | no | invalidate the complete payment confirmation | payment uniqueness is protected by the database |
| catalogue import | independent product rows | yes, explicitly in this workflow | yes | no for ordinary propagation; yes only if continuing after an aborted SQL statement inside one outer transaction is part of the contract | row failure may be isolated only because the workflow contract allows it | duplicate keys must not create duplicates |

Atomicity means the required writes succeed or fail together. Isolation and durability are not the same as recoverability: an enclosing transaction can provide atomicity for a use case, but it cannot by itself recover from an aborted PostgreSQL statement and then continue. That narrower recovery capability is what a savepoint adds.

## Variants

| Variant | Rule |
|---|---|
| T1 — transactional services | Reference behavior. Every independently transactional service enters `TransactionManager::transactional()`; nested calls use savepoints. |
| T2 — use-case-owned transactions | The complete atomic business operation owns the transaction. Nested participants join it without savepoints. An operation called at depth zero still starts its own transaction, so independent public entry points keep their atomicity guarantee. |
| T3 — native SQL atomicity | T2 plus direct execution for a narrow whitelist of operations already proven to be one atomic SQL statement. Inventory receive/reserve/release use one data-modifying CTE that performs the stock write and required movement insert together. Multi-statement orders and stock transfers remain transactional. |
| T4 — tolerant/resumable workflow | Independent catalogue imports only: individual operations without explicit transaction control, one enclosing transaction, batches of 10 or 50 rows, and idempotent resumable inserts using `INSERT ... ON CONFLICT DO NOTHING`. |

T3 is deliberately narrow. It does not rewrite multi-statement order placement or stock transfer into sophisticated SQL merely to improve a benchmark. Its operation-name whitelist and the native-SQL flag in `Inventory` are two sides of one experimental assumption; if they ever diverge, the guarantee breaks silently, which is precisely why this design stays local to the experiment.

## Correctness and failure matrix

The full machine-readable evidence is in `transaction-cost-correctness.json`. The matrix passed the following checks on PostgreSQL:

| Probe | Result |
|---|---|
| Successful order workflow equivalence | T1, T2 and T3 produced the same table row-content hashes, counts, stock totals, order totals and payment totals for the same workflow. |
| Failure after successful writes | A two-line order whose second product is invalid wrote no order, no lines, no inventory mutation and no movements in any variant. |
| Failure inside multi-statement transfer | A transfer to a missing warehouse failed after the source update had executed inside the transaction and left all stock state unchanged in every variant. |
| Business validation | Empty orders and non-positive reservations/releases were rejected without state changes. |
| PostgreSQL constraint violation | A duplicate order reference rolled back the duplicate attempt without changing the previously committed state. |
| Inner exception propagating outward | Inventory/product failure propagated and invalidated the enclosing order in every variant. |
| Intentionally caught pre-write business exception | All variants could catch a validation exception thrown before any SQL write and continue the outer operation. |
| Intentionally caught PostgreSQL error | T1 recovered and committed the later product; T2 and T3 hit `25P02` (`current transaction is aborted`) and could not continue. |
| Aborted PostgreSQL transaction | The same `23505` duplicate-key probe therefore proves both the value and the cost of a savepoint recovery boundary. |
| Concurrent stock reservations | With exactly one unit available, each variant had exactly one successful reservation, one insufficient-stock failure and zero remaining availability. |
| Lock wait | A reservation waited behind a conflicting row lock with `wait_event_type=Lock` / `wait_event=transactionid`, then completed cleanly after the holder committed; no deadlock occurred. |
| Idempotent repeat | The first interrupted resumable import wrote 5 rows, retry inserted the missing 3, a second retry inserted 0, and 8 distinct SKUs remained. |
| Interrupted batch followed by retry | The resumable contract recovered without duplicates. Non-idempotent single/batch contracts roll back their enclosing scope instead. |

The import failure-mode matrix deliberately preserves different guarantees rather than pretending they are equivalent:

| Mode with one duplicate among twelve rows | Inserted row count before/without failure | Errors | Visible rows including the pre-existing duplicate |
|---|---:|---:|---:|
| Individual operations, catching per-row failures | 11 | 1 | 12 |
| One enclosing transaction | 0 | 1 | 1 |
| Batches of five rows | 5 | 1 | 6 |
| Idempotent resumable rows | 11 | 0 | 12 |

In the batch case, the first five-row batch remained committed, the batch containing the duplicate was rolled back and later batches were not attempted. That is exactly the intermediate failure granularity of batch processing.

This correctness matrix is stronger evidence than the timing comparison: T2/T3 are valid simplifications only where independent recovery is not part of the contract.

## Baseline: where the transaction control comes from

On the Standard profile, fixture construction through real services executes 19,735 application SQL statements in T1/T2 and 14,235 in T3. In the committed T1 fixture, the largest transaction-control producers are:

| Operation path | Control shape in committed T1 fixture |
|---|---:|
| `inventory.receiveStock` | 2,500 `BEGIN` + 2,500 `COMMIT` |
| `order.place` | 1,000 `BEGIN` + 1,000 `COMMIT` |
| `order.place>inventory.reserveStock` | 3,000 `SAVEPOINT` + 3,000 `RELEASE SAVEPOINT` |
| `catalog.createProduct` | 500 `BEGIN` + 500 `COMMIT` |
| `customers.register` | 200 `BEGIN` + 200 `COMMIT` |

The measured order workload uses 250 two-line order placements per variant; even operations are cancelled and odd operations are paid. In committed T1 this produces:

- 250 `BEGIN`/`COMMIT` pairs for `order.place`;
- 500 nested reserve savepoint/release pairs;
- 125 `BEGIN`/`COMMIT` pairs for cancellation and 250 nested release savepoint/release pairs;
- 125 `BEGIN`/`COMMIT` pairs for payment confirmation.

Thus the workload contains 2,500 transaction-control statements in T1. T2/T3 remove the 750 nested savepoint scopes (1,500 control statements) but keep the 500 use-case transactions (1,000 control statements), a deterministic 60% reduction.

## Measured results

### Order workload, committed database state

Each cell uses five cycles. Wall time is the aggregate repeated business workload; CPU time covers the PHP benchmark process only. Per-operation values are medians across the five cycles. Transaction-control count excludes application SQL and includes both opening and closing control statements.

| Profile | Variant | Application SQL | Transaction control | Control duration (ms) | Workload wall (ms) | Workload CPU (ms) | `placeOrder` median (ms) |
|---|---|---:|---:|---:|---:|---:|---:|
| Small | T1 | 1,500 | 1,000 | 136.3 | 512.1 | 87.5 | 2.93 |
| Small | T2 | 1,500 | 400 | 81.7 | 402.8 | 64.9 | 2.44 |
| Small | T3 | 1,200 | 400 | 84.1 | 407.4 | 69.2 | 2.46 |
| Standard | T1 | 3,750 | 2,500 | 284.1 | 1154.0 | 197.3 | 2.60 |
| Standard | T2 | 3,750 | 1,000 | 237.7 | 1084.3 | 172.1 | 2.48 |
| Standard | T3 | 3,000 | 1,000 | 259.5 | 1100.8 | 177.5 | 2.51 |


Interpretation:

- T2 removes nested savepoints without changing application SQL count.
- T3 keeps the same use-case transaction count as T2 but removes another 20% of application SQL statements because each conditional inventory write and movement insert becomes one statement.
- T2 wall/CPU were lower than T1 in the committed order cells. T3 remained in the same range as T2 despite fewer SQL statements, so these single-machine timings do not justify treating the SQL reduction as a portable performance constant.

### Fixture construction

| Profile | Environment | Variant | Seed SQL | Transaction control | Fixture wall (ms) |
|---|---|---|---:|---:|---:|
| Small | committed | T1 | 1,682 | 1,164 | 553.4 |
| Small | committed | T2 | 1,682 | 564 | 584.0 |
| Small | committed | T3 | 1,282 | 200 | 378.9 |
| Standard | committed | T1 | 19,735 | 14,470 | 6068.2 |
| Standard | committed | T2 | 19,735 | 8,470 | 5660.9 |
| Standard | committed | T3 | 14,235 | 2,000 | 4910.1 |
| Small | shared world | T1 | 1,682 | 1,165 | 755.7 |
| Small | shared world | T2 | 1,682 | 1 | 604.6 |
| Small | shared world | T3 | 1,282 | 1 | 293.2 |
| Standard | shared world | T1 | 19,735 | 14,471 | 5067.2 |
| Standard | shared world | T2 | 19,735 | 1 | 4560.2 |
| Standard | shared world | T3 | 14,235 | 1 | 3345.1 |


The committed fixture result separates two different sources of savings:

1. T2 removes nested savepoints but still starts a top-level transaction for every independently callable service operation.
2. T3 additionally removes explicit transaction control around independent single-statement writes and reduces SQL itself for paired inventory writes.

In the shared-world environment, the worker-owned outer transaction already exists. T2/T3 participants therefore emit almost no transaction control during fixture construction. The remaining fixture-level `BEGIN` is the shared-world transaction itself. Per measured scenario, the test harness still uses one case `SAVEPOINT`, one `ROLLBACK TO SAVEPOINT` and one `RELEASE SAVEPOINT`; those are reported separately as test-isolation costs and are not attributed to business operations.

### Order workload inside shared-world isolation

| Profile | Variant | Application SQL | Business transaction control | Control duration (ms) | Workload wall (ms) | Workload CPU (ms) | `placeOrder` median (ms) |
|---|---|---:|---:|---:|---:|---:|---:|
| Small | T1 | 1,500 | 1,000 | 101.9 | 750.8 | 151.2 | 3.69 |
| Small | T2 | 1,500 | 0 | 0.0 | 460.4 | 90.9 | 2.67 |
| Small | T3 | 1,200 | 0 | 0.0 | 306.2 | 63.9 | 1.98 |
| Standard | T1 | 3,750 | 2,500 | 136.5 | 1019.3 | 230.3 | 2.64 |
| Standard | T2 | 3,750 | 0 | 0.0 | 766.7 | 147.0 | 1.85 |
| Standard | T3 | 3,000 | 0 | 0.0 | 702.6 | 137.6 | 1.66 |


This environment amplifies the architectural difference because every T1 service boundary is already nested inside the shared-world transaction. T2/T3 simply participate in that transaction. This is correct test behavior, but it is not representative of a committed production workload; the committed table above is the relevant production-like comparison.

### T4 catalogue import, committed database state

The import workloads insert 100 rows per Small cycle and 250 rows per Standard cycle, repeated for five cycles. `single` uses one transaction per cycle; `batch10` and `batch50` use one transaction per 10 or 50 rows.

| Profile | Mode | Transactions/control statements | Control duration (ms) | Wall (ms) | CPU (ms) | Median cycle (ms) |
|---|---|---:|---:|---:|---:|---:|
| Small | individual autocommit | 0 | 0.0 | 143.6 | 23.3 | 27.5 |
| Small | one transaction per cycle | 10 | 3.0 | 115.7 | 24.4 | 22.6 |
| Small | batches of 10 | 100 | 22.3 | 122.1 | 21.7 | 23.6 |
| Small | batches of 50 | 20 | 4.6 | 105.1 | 22.8 | 21.3 |
| Small | idempotent resumable | 0 | 0.0 | 212.1 | 30.1 | 35.4 |
| Standard | individual autocommit | 0 | 0.0 | 399.2 | 59.1 | 77.2 |
| Standard | one transaction per cycle | 10 | 5.5 | 245.2 | 49.7 | 47.5 |
| Standard | batches of 10 | 250 | 49.6 | 290.4 | 46.7 | 58.9 |
| Standard | batches of 50 | 50 | 11.2 | 283.8 | 61.2 | 55.5 |
| Standard | idempotent resumable | 0 | 0.0 | 445.4 | 61.8 | 98.1 |


Committed autocommit is already more expensive than grouping at 100 independent rows: one enclosing transaction was about 19% faster on Small and 39% faster on Standard in this run. All grouped modes were faster than individual autocommit. The fastest mode was 50-row batches on Small and one transaction per cycle on Standard, while 10-row batches were intermediate. This is consistent with the durability/grouping trade-off: fewer commit boundaries reduce work, while larger scopes lose more work if a failure occurs.

The idempotent resumable mode cost more than plain autocommit for the initial import in this run; every row uses `ON CONFLICT`. Its measured immediate retry inserted zero duplicates but still performed one probe statement per row: 19.5 ms for 100 rows on Small and 52.5 ms for 250 rows on Standard. Resumability is therefore not free; it purchases recovery and duplicate tolerance with repeated verification work.

In the shared-world environment, even the mode named `autocommit` participates in the ambient outer transaction. Its timing is useful for test-isolation analysis but is not evidence about true database autocommit.

## Answers

### Which existing boundaries provide a necessary guarantee?

- Top-level order operations need an atomic boundary because they coordinate several writes.
- Stock transfer needs an atomic boundary because it coordinates source deduction, destination receipt and two movement records.
- Inventory stock/level plus movement pairs need atomicity, but the measured CTE proves that PostgreSQL can provide that atomicity in one statement for the narrow receive/reserve/release cases.
- Independent public operations still need a boundary at depth zero unless they are proven single-statement operations.
- Test isolation needs its own boundary/savepoint contract; that cost belongs to the harness, not the business architecture.

### Which boundaries are redundant for particular call paths?

Nested inventory savepoints inside order placement/cancellation are redundant when inventory failure must invalidate the whole order. T2 removes them while preserving the same successful state and failure rollback. In committed order workloads this eliminated 60% of transaction-control statements. In the shared-world harness it eliminated all business transaction control because participants join the ambient transaction.

### When do savepoints enable meaningful independent recovery?

They are necessary only when the contract intentionally catches an inner database error and continues in the same outer transaction. The matrix demonstrates that exact distinction: T1 recovered after a duplicate-key error and committed later work; T2/T3 could not because PostgreSQL aborted the outer transaction. A pre-write business validation exception does not need a savepoint because it never aborts the database transaction.

### When does autocommit become more expensive than batching?

In the measured committed catalogue import, individual autocommit was already more expensive at 100 rows per cycle. The fastest mode was 50-row batches on Small and one transaction per cycle on Standard; batches of 10 were intermediate and carried intermediate failure granularity. This is a workload-specific measurement, not a universal row-count or batch-size threshold.

### How much transaction-control work can be eliminated without weakening invariants?

For the committed Standard evidence:

- order workload: 60% fewer transaction-control statements with T2/T3;
- fixture construction: 41.5% fewer with T2 and 86.2% fewer with T3;
- combined with SQL rewriting, T3 also reduced order-workload application SQL by 20% and fixture seed SQL by 27.9%.

The correctness matrix passed with these reductions. They do weaken one specific capability: independent recovery after an inner PostgreSQL error. That capability is not used by the measured order workflows, but it must not be removed silently from APIs whose contract requires it.

### Is any upstream API change justified?

No concrete upstream change is justified yet. The experiment was expressible locally through a small `TransactionBoundary` interface and composition over the existing kaly-db `TransactionManager`. A participating-boundary recipe may be worth documenting upstream later, but this experiment does not demonstrate the need for a new transaction manager, observer API or framework abstraction.

## Limitations

- Measurements come from one local Docker/PostgreSQL topology. Network latency, synchronous-commit settings and production storage may change timing ratios.
- PostgreSQL server CPU is not included; PHP process CPU is reported separately and is not a whole-system cost.
- Variant and import execution order is deterministically rotated and `executionIndex` is recorded, but rotation does not eliminate all cache or machine-state bias. Structural counts are the primary evidence.
- Benchmark order cells are sequential. Lock evidence comes from the dedicated independent-connection correctness probes, not from a high-concurrency benchmark.
- Autocommit transaction lifetime and implicit commit cost cannot be attributed by application-visible `BEGIN`/`COMMIT` instrumentation; only total wall/CPU and SQL work are comparable there.
- Result-state comparison in the benchmark uses counts and sums. Full row-content equivalence is verified on the probe workflow in the correctness matrix.
- PostgreSQL sequences are not transactional business rows; rollback may consume sequence values. They are outside the row-state equivalence contract here.
- The T3 whitelist is local evidence for the listed operations only, and it is coupled by convention to the separate native-SQL configuration of `Inventory`. If an implementation later gains a second statement without the whitelist being updated, the operation would silently lose its atomicity guarantee. This coupling is acceptable in the laboratory because both sides are reviewed together in one small experiment; it would be dangerous as a generic mechanism and must not be turned into an upstream feature. It is not a general rule that any service method should bypass explicit transaction ownership.
- T4 applies only to independent catalogue records. It must not be used as evidence for partial success in order creation, payment confirmation or stock transfer.

## Conclusion

The current transactional-service architecture is correct but more general than the measured order workflows require. Use-case-owned transactions are sufficient when errors propagate and the whole operation is atomic. Savepoints should be reserved for contracts that intentionally recover inside an enclosing transaction. Native statement atomicity is worthwhile only for narrow, proven single-statement operations; it should complement explicit use-case ownership rather than replace it.

For this codebase, the justified direction is T2 for atomic use cases, selective T3 for proven inventory/catalog writes, and T4 only for explicitly tolerant import workflows. No upstream Kaly API change is currently warranted.
