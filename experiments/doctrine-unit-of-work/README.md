# Doctrine unit of work — transaction structure experiment

This experiment measures what Doctrine ORM's unit of work already guarantees,
and what explicit transaction control layered above it actually buys. Heavy
World previously studied a direct-SQL layer (`experiments/transaction-cost`);
this experiment repeats the question on an ORM that already aggregates writes.

Doctrine ORM and DBAL are development-only dependencies of the laboratory
(`require-dev`). Nothing in this experiment modifies the upstream Kaly packages
or the direct-SQL baseline.

## Question

In many Doctrine projects, transactional policy is reimplemented on top of an
ORM that already provides the atomicity being sought. Is the extra control —
`wrapInTransaction`, per-service nested transactions, explicit
`Connection::transactional` wrappers — redundant, and what does it cost in
transaction control statements, transaction lifetime and operational semantics?

## Variants

| Variant | Structure | Transaction during business code | EM closed on failure |
| --- | --- | --- | --- |
| d1 | Pure unit of work, one final `flush()` | No | Only on flush failure |
| d2 | Everything inside `EntityManager::wrapInTransaction()` | Yes | Yes |
| d3 | Nested transactional services: per-service `wrapInTransaction` inside the order wrapper | Yes | Yes |
| d4 | Mixed immediate conditional DBAL stock writes plus one flush inside an explicit enclosing transaction | Yes | Only on flush failure |
| d5 | `UowBoundary`: automatic flush and close-on-error, no SQL transaction wrapper | No | Yes |
| d6 | Negative control: mixed immediate writes **without** an enclosing transaction | No | Only on flush failure |

d6 is invalid by construction: the immediate writes commit independently. It
exists to prove that the measured control-shape economy of d4 comes from the
correct structure and not merely from writing less SQL.

Entities map the existing Heavy World schema with plain foreign-key scalars,
except `OrderLine::order`, which must be an association so the unit of work can
order inserts and propagate the generated key. This experiment measures
transaction structure, not mapping ergonomics.

## Measured facts

Instrumentation is a DBAL driver middleware (`ControlMeter`) that counts the
transaction-control statements reaching the driver, the application statements
executed, and the wall-clock lifetime of explicit transactions
(driver-level `BEGIN` → `COMMIT`/`ROLLBACK`). All correctness facts below come
from `benchmarks/results/doctrine-uow-correctness.json` on the probe world; benchmark
facts from `benchmarks/results/doctrine-uow-benchmark.json` on the committed small and
standard worlds, 5 cycles per variant.

### Workflow equivalence

The full workflow (place → cancel → place → pay) reaches the **identical state
digest** under every corrective variant d1–d5: same orders, order lines,
payments, stock movements, reserved totals and order totals. The variants are
structurally different but semantically equivalent on success paths.

### Control shape per two-line order placement

| Variant | Control statements per order | Application statements |
| --- | --- | --- |
| d1 | `BEGIN` + `COMMIT` (2) | 11 |
| d2 | + one savepoint pair (4) | 13 |
| d3 | + five savepoint pairs (12) | 22 |
| d4 | + one savepoint pair (4) | 11 |
| d5 | `BEGIN` + `COMMIT` (2) | 11 |
| d6 | `BEGIN` + `COMMIT` (2) | 9 |

Structural findings:

1. **A single flush is already atomic.** d1 issues exactly `BEGIN`/`COMMIT`;
   the unit of work aggregates every insert and update into one transaction
   with no explicit transaction control at all.
2. **`wrapInTransaction` around a single flush is pure overhead.** d2 adds
   exactly one `SAVEPOINT`/`RELEASE SAVEPOINT` pair for zero additional
   atomicity — DBAL 4 nests with savepoints unconditionally (the DBAL 3
   opt-out no longer exists). This is the Doctrine analog of the kaly-db T1
   nesting tax measured in `experiments/transaction-cost`.
3. **Nested transactional services multiply the tax.** Each nested
   `wrapInTransaction` costs its own savepoint, and its automatic flush costs a
   second one because the flush itself begins a nested transaction. Two nested
   service calls plus the final flush produce five savepoint pairs and double
   the application statement count (22 vs 11) — the intermediate flushes write
   the same rows in pieces. A flush inside a nested service also persists
   *every* pending unit-of-work change, not only the service's own writes.
4. **Flush without changes opens no transaction at all** — verified by direct
   measurement, not only by reading the source.
5. **d2 and d4 have identical control shapes** (one savepoint pair each) but
   different semantics: control counts alone cannot distinguish "redundant
   wrapper" from "mixed writes correctly enclosed". Shape analysis must be
   paired with semantic review.

### Failure semantics

Business validation failure on the second line of a placement:

| Variant | Reservation undone | EM state after failure | Control emitted |
| --- | --- | --- | --- |
| d1 | Yes — never written (validation precedes the flush) | **Open and dirty** (pending insertions remain) | none |
| d2 | Yes — rollback | Closed | `BEGIN`+`ROLLBACK` |
| d3 | Yes — rollback | Closed | + savepoints |
| d4 | Yes — rollback of the immediate writes | **Open and dirty** | `BEGIN`+`ROLLBACK` |
| d5 | Yes — never written | **Closed** | none |
| d6 | **No — the immediate write commits independently** | Open and dirty | none |

Flush-time failure (duplicate order reference):

- d1/d2/d4/d5 roll back completely and lose no stock; the EntityManager is
  closed in every variant (unit-of-work failure always closes it).
- d6 **leaks the reserved stock**: the flush rollback covers only ORM writes;
  the immediate conditional write was already committed in autocommit. Control
  count does not capture autocommit writes — d6 shows the same `BEGIN`+`COMMIT`
  shape as d1 while being incorrect.

Two operational facts stand out:

1. **d1 leaves a dirty unit of work.** A business exception before the flush
   does not close the EntityManager; pending insertions stay scheduled in
   memory. If the application catches the exception and keeps using the same
   EntityManager, a later flush will silently write the abandoned order. This
   is exactly the hazard the original question raised.
2. **d5 fixes this without a transaction.** The `UowBoundary` closes the
   EntityManager on *any* exception — validation or flush — while emitting
   exactly the minimal d1 control shape. It combines d1's cost with d2's
   operational discipline, at the price of requiring a fresh EntityManager for
   recovery, as the container/registry naturally provides per request.

### Concurrency

The deterministic serialized race probe (two independent EntityManagers):

- Naive read-modify-write reservations: both EntityManagers report success,
  but only one unit is accounted in `stock_levels.reserved` — a silent lost
  update. PostgreSQL's `CHECK (reserved <= on_hand)` does **not** catch it
  because both writers compute the same final value.
- Conditional guarded writes (`UPDATE ... WHERE on_hand - reserved >= ?`):
  every successful unit is accounted.

Pure unit-of-work reservation logic is therefore correct only when the
availability check does not need protection against concurrent placement —
which is exactly the case the mixed d4 structure addresses, at the cost of one
savepoint pair per flush inside the enclosing transaction.

### Benchmark (committed environment, medians)

Measurement per order placement: wall time, CPU time, control-statement count,
application-statement count and explicit transaction lifetime. Numbers are
environment-dependent timings on this laboratory host; the control and
statement counts are structural invariants.

The probe-scale shape (identical structure, small sample):

| Variant | Median wall ms/order | Control stmts | App stmts | Median explicit transaction ms |
| --- | --- | --- | --- | --- |
| d1 | 3.01 | 2 | 11 | 2.17 |
| d2 | 2.82 | 4 | 13 | 2.76 |
| d3 | 3.54 | 12 | 22 | 3.47 |
| d4 | 2.43 | 4 | 11 | 2.37 |
| d5 | 2.26 | 2 | 11 | 1.59 |
| d6 | 2.43 | 2 | 9 | 0.87 |

Transaction lifetime is the lock-hold-time proxy: d2/d3 hold the transaction
(and its write locks) across all business reads and validation; d1/d5 open it
only for the flush itself. See the full benchmark artifact for small/standard
distributions.

## Interpretation

- For the single-flush case — multiple entities, multiple aggregates, multiple
  services sharing one EntityManager — explicit transaction control buys
  nothing measurable except savepoint overhead and longer lock hold time. The
  unit of work already provides the atomicity these wrappers reimplement.
- Explicit transactions remain necessary exactly where the document attached to
  this experiment predicted: several flushes atomic together, mixed ORM + DBAL
  writes atomic together, pessimistic locking, or isolation requirements.
  Heavy World's mixed stock-reservation workflow (d4) is the canonical example.
- The realistic risk in pure unit-of-work code is not atomicity but **unit of
  work abandonment**: forgetting that a failed operation leaves the
  EntityManager open and dirty. d5 demonstrates that this operational guarantee
  does not require a SQL transaction at all — closing the EntityManager is a
  memory concern, not a database concern.
- The comparison with the kaly-db T1/T2 transaction tax is direct: Doctrine
  users who wrap every service in `wrapInTransaction` pay the same nesting tax
  as nested kaly savepoints, with the additional hidden cost of premature
  intermediate flushes in the d3 nested-service shape.

## Limitations

- PostgreSQL only; no isolation-level variations; no true multi-process
  concurrency in this experiment (the race probe is deterministic
  serialization — sufficient to prove the lost update, not to measure
  contention).
- Lock hold time is proxied by explicit transaction lifetime, not measured via
  `pg_locks` sampling.
- Entities use scalar foreign keys and no collection mappings; results do not
  extend to lazy-loading or cascade-heavy object graphs.
- d5's recovery path (fresh EntityManager from the container) is asserted as a
  lifecycle requirement, not implemented as a registry.
- Wall-clock medians on a single laboratory host; structural counts are the
  stable evidence.

## Reproduction

```sh
php bin/doctrine-uow.php            # correctness matrix → benchmarks/results/doctrine-uow-correctness.json
php bin/doctrine-uow-bench.php      # benchmark → benchmarks/results/doctrine-uow-benchmark.json
php tests/assert-doctrine-uow.php   # structural assertions
make bench-doctrine-uow             # all of the above
make bench-doctrine-uow-ci          # reduced probe gate used by CI
```
