# Cross-process isolation experiment

## Hypotheses

This experiment investigates committed reference worlds when application operations cross process, HTTP-request and PostgreSQL-connection boundaries:

1. restoring a reference database state is cheaper than reconstructing it through business services;
2. restoring an unchanged reference state is unnecessary work.

The experiment does not assume either hypothesis before measurement. Strategy E5 is intentionally invalid negative evidence, not a candidate lifecycle.

## P0 capability audit

The existing experiment already provided the necessary domain and measurement foundation:

- one deterministic commerce schema (`schema.sql`);
- real business services with production transaction boundaries;
- deterministic `WorldSeeder` profiles;
- `MeteredPdo` transaction-control counting and kaly-db SQL observation;
- benchmark artifacts separating structural counters from environment-dependent timings;
- `CommittedWorld` evidence that independent connections require committed data rather than the worker-owned uncommitted transaction used by strategy C.

No second application or fixture framework was created. The new code is application-owned experiment infrastructure in `src/CrossProcess/`, `bin/server.php` and `bin/cross-process.php`.

Kaly packages were not modified.

## Strategies

| Strategy | Lifecycle | Expected role |
|---|---|---|
| E1 | Delete mutable data and rebuild through business services before every scenario | Correct baseline |
| E2 | Build once, copy committed rows into server-side reference tables, restore with `INSERT ... SELECT` before every scenario | Restoration baseline |
| E3 | Build once in a PostgreSQL template database and clone that database before every scenario | Native database snapshot baseline |
| E4 | Use exactly the E2 restoration implementation, but only when the dirty marker reports committed mutable writes | Conditional restoration candidate |
| E5 | Share the committed world without restoration | Intentionally invalid negative control |

All valid strategies execute the same scenario shape and the same business services. E2 and E4 use the same `restoreReferenceRows()` implementation; only the decision to invoke it differs. E4 keeps the exclusive advisory lock across its dirty check and conditional restoration instead of opening a second transaction.

## HTTP application and process boundaries

`bin/server.php` exposes the existing services through a minimal actual HTTP application bound to `127.0.0.1` by the fixtures and harnesses:

- product catalogue: `GET /api/products`;
- customer order history: `GET /api/customer-orders?customerId=1`;
- stock availability: `GET /api/stock?productId=1&warehouseId=1`;
- order creation: `POST /api/orders` or the HTML form;
- order cancellation: `POST /api/orders/cancel` or the HTML form;
- intentional mutation through GET: `GET /api/get-mutation`.

The server runs as a separate PHP process. Application connections are independent PostgreSQL connections outside the test runner's transactions. `POST /api/independent-mutation` additionally performs an order mutation on a separate connection rather than through the catalogue request handler path.

The root HTML page is intentionally minimal: links plus create/cancel forms sufficient for browser-driven scenarios. No frontend framework or application shell is part of the measured perimeter.

## SQL restoration design

The mutable perimeter is explicit and fixed:

`categories`, `products`, `warehouses`, `stock_levels`, `customers`, `orders`, `order_lines`, `stock_movements`, `payments`.

The implementation is not a generic backup system. It handles only this schema:

- reference rows are copied into `ref_<table>` tables after the service-built world commits;
- restoration deletes mutable rows in dependency-safe child-to-parent order;
- parent-to-parent-independent order is not assumed for inserts: rows are restored parent-to-child with `INSERT ... OVERRIDING SYSTEM VALUE SELECT` so generated identity values remain the reference values;
- sequence `last_value`/`is_called` state is captured in `world_reference_sequences` and reset by successful restoration;
- `world_reference_sequences` is metadata outside the mutable perimeter;
- reference tables and sequence metadata have statement-level protection triggers;
- restoration runs in one transaction and verifies full row-content equality with `EXCEPT` in both directions plus stock invariants before clearing the dirty marker;
- any restoration failure rolls the transaction back, leaves the marker dirty and fails the clean-world request instead of silently accepting a partially restored world.

`world_dirty` is deliberately outside the snapshot perimeter. A clean marker is written only after successful restoration and verification inside the same atomic transaction.

## Dirty tracking design

Every mutable table has statement-level `AFTER INSERT`, `AFTER UPDATE`, `AFTER DELETE` and `AFTER TRUNCATE` triggers. They cover independent connections because the mechanism is PostgreSQL-side rather than HTTP-method or test-annotation inference.

The trigger performs one conditional upsert. Once the marker is already dirty, later writes do not keep updating it. The restoration transaction sets `hw.restoring` locally so its own deletes and inserts do not re-dirty the world. Mutable-write triggers also take a shared transaction-scoped PostgreSQL advisory lock keyed by the schema; dirty checks and restoration take the corresponding exclusive lock. A writer that has already reached its trigger therefore cannot be invisible to a concurrent clean-world check, while independent writers do not block one another.

Because the marker is transactional, rolled-back data writes do not dirty the world. PostgreSQL sequence increments are not transactional and cannot be rolled back or reliably attributed by this marker. The declared contract is therefore:

> Sequence increments caused by rolled-back transactions are outside the isolation contract. Successful restorations still reset sequence state to the reference values.

False-positive dirty states are accepted; a missing or unreadable marker is a correctness failure and the implementation throws instead of assuming a clean world.

Concurrent or late writers are not hidden: once committed, they dirty the next clean-world check, and a writer already inside a mutable-write trigger blocks the exclusive check/restoration lock until commit or rollback. This experiment uses one worker and does not claim a multi-writer exclusion primitive. A writer that starts after a clean check, or commits in the middle of a scenario, can affect that scenario's reads; the guarantee is that it cannot silently become the next scenario's reference state. Stronger writer exclusion would require a lease or lock held across the whole scenario and is explicitly out of scope.

## Playwright integration

`tests/browser/fixtures.mjs` uses native Playwright fixtures:

- a worker-scoped fixture owns runtime initialization, the committed reference world or template, snapshot creation, the PHP server process and final database cleanup;
- an automatic test-scoped fixture issues `POST /control/ensure-clean` before each scenario;
- native Playwright browser contexts provide browser isolation between scenarios;
- the default configuration uses one worker.

Playwright is optional. `make check` remains a PHP-only gate and does not install or require Node.js, Playwright or Chromium. Browser validation is a separate `make check-cross` target after `make setup-js`.

## Correctness evidence

The correctness suite covers:

- consecutive read-only scenarios without redundant E4 restoration;
- a successful mutation followed by an isolated read;
- multiple HTTP requests in one scenario;
- mutations through an independent connection;
- a mutation performed by GET;
- transaction rollback and the declared PostgreSQL sequence contract;
- a simulated failed scenario after committed mutations;
- injected failed restoration followed by explicit successful recovery;
- late/concurrent writers becoming dirty evidence rather than silent contamination, including a synchronized held writer overlapping reference-table restoration;
- explicit mutable/reference/metadata perimeter verification;
- browser-driven creation through the minimal HTML interface;
- retry behavior with an intentionally flaky first attempt;
- shuffled execution through Playwright's `--shuffle` option;
- E5 contamination as negative control evidence.

The browser correctness specification was run against E1, E2, E3 and E4 with strategy-specific assertions skipped only when the mechanism does not exist (for example E4-only dirty-skip accounting or reference-table restoration failure). `tests/cross-process-dirty-matrix.php` additionally verifies all four trigger operations (`INSERT`, `UPDATE`, `DELETE`, `TRUNCATE`), rolled-back writes, reference-table protection and the explicit mutable perimeter.

Commands:

```sh
make test-cross-dirty
make test-cross-browser
make test-cross-browser-strategies
make test-cross-browser-shuffle
make test-cross-negative
make test-cross-retry
make test-cross-ordering
```

## Benchmark methodology

The HTTP matrix uses the small profile, one server process per matrix cell, 12 scenarios per cell and mutation ratios of 0%, 25%, 50%, 75% and 100%. Every scenario performs the same three reads; mutating scenarios add one order creation. Mutating scenarios run first in a cell, followed by read-only scenarios; this deterministic ordering is part of the protocol and makes the mutation ratio exact. Cell wall time includes world initialization, HTTP server startup, measured scenarios and cleanup; initial world construction, snapshot creation, restoration and scenario-only wall time are also recorded separately. The published matrix uses three iterations per cell and reports medians.

E2 and E4 both carry the dirty triggers and advisory-lock instrumentation so concurrent-writer semantics are identical across the two reference-table strategies. Their matrix difference therefore isolates conditional restoration skipping plus dirty-check cost; the incremental cost imposed on mutations is measured separately in the dirty-overhead probe and must be included when interpreting E4 adoption.

The browser matrix is separate. It uses isolated Chromium contexts and browser navigations/forms so browser startup, context creation and interaction costs do not obscure database lifecycle costs.

Commands:

```sh
make bench-cross-http     # writes benchmarks/results/cross-process-http-matrix.json
php tests/assert-cross-benchmark.php benchmarks/results/cross-process-http-matrix.json
make bench-cross-browser  # writes benchmarks/results/cross-process-browser-matrix.json
make bench-cross-dirty    # writes benchmarks/results/cross-process-dirty-overhead.json
```

Structural assertions validate world-build counts, actual restorations, skipped restorations and HTTP request counts. No arbitrary wall-time threshold is enforced.

## Measured findings

Source artifact: `benchmarks/results/cross-process-http-matrix.json`; PostgreSQL 18.7, PHP 8.4.15, Node 24.11.1, Playwright 1.66.0, kaly-db 0.3.0 (`a73a1dc`), kaly-tests 0.14.0 (`c9897e5`), small profile, one worker/server process, 12 scenarios per cell, three iterations per cell. Figures below are median total cell wall times in milliseconds, including world initialization, server startup, measured scenarios and cleanup. E5 is shown only as invalid negative evidence.

| Mutating scenarios | E1 rebuild | E2 `INSERT SELECT` | E3 template clone | E4 dirty-only | E5 invalid shared |
|---:|---:|---:|---:|---:|---:|
| 0% | 6,915 | 2,489 | 3,929 | 2,201 | 2,008 |
| 25% | 7,010 | 2,708 | 4,047 | 2,445 | 1,917 |
| 50% | 6,530 | 2,510 | 4,000 | 2,486 | 1,991 |
| 75% | 6,878 | 2,818 | 4,156 | 2,558 | 2,136 |
| 100% | 6,954 | 2,878 | 4,134 | 2,875 | 2,283 |

Structural counters are deterministic and validated by `tests/assert-cross-benchmark.php`:

- E1 rebuilt the world 12 times per cell, versus once for E2/E3/E4/E5;
- E2 and E3 restored 12 times per cell;
- E4 restored 0/3/6/9/11 times and skipped 12/9/6/3/1 times at the five ratios (the all-mutating cell has no following scenario after its final mutation);
- E1 executed about 20.2k observed SQL statements per cell versus about 1.8k-2.3k for the snapshot strategies;
- observed SQL count is not a cost ranking for E3 because database cloning moves most work into PostgreSQL file/copy operations outside application SQL.

The first hypothesis is supported for this workload. Median service reconstruction in E1 cost 5.18-5.63 s of world-build time per cell, while E2 reference-table restoration cost 0.556-0.651 s: restoration was 8.4×-9.6× cheaper at the lifecycle mechanism level. Total cell wall compresses that ratio because fixture setup, HTTP execution and server orchestration are included: E2 total wall was 36%-41% of E1, and scenario-only wall was 19%-26% of E1.

E3 was also faster than E1 in total wall, but whole-database cloning was much more expensive than schema-local row restoration: median E3 restoration time was 1.89-1.99 s per cell, 2.9×-3.5× the E2 restoration time. Total wall showed a smaller 1.44×-1.59× E3/E2 ratio because the fixed initial service-built world and HTTP workload are included in both strategies.

The second hypothesis is supported mainly for read-mostly workloads, but the benefit is narrower once full suite setup is included. Comparing E4 dirty checks plus actual restoration time with E2 restoration time gives 21% at 0% mutations, 44% at 25%, 63% at 50%, 85% at 75% and 87% at 100%. Total cell wall ratios were instead 88%, 90%, 99%, 91% and 100%; scenario-only wall ratios were 69%, 84%, 83%, 94% and 92%. These wall ratios are less monotonic because several cells had large machine-level dispersion, so the structural lifecycle timers are the stronger evidence. At mutation-heavy workloads, dirty-only restoration is not a meaningful performance win: it pays dirty checks and trigger overhead while almost always restoring. It remains correct, but E2 is simpler when restoration is expected nearly every scenario.

Median child-process CPU does not show a portable E4 win: E4/E2 CPU ratios were 102%, 114%, 97%, 103% and 100% across the five mutation ratios. Wall-time savings come mostly from avoided database round trips and restoration work, not from eliminating all lifecycle overhead.

Iteration dispersion was visible. For example E4 0% total walls were 1.91/2.20/3.50 s and E4 75% walls were 2.54/2.54/4.59 s; those outliers are retained in the raw artifact. Conclusions use medians plus deterministic structural counters rather than treating exact ratios as portable constants.

E5 was generally fastest because it performs no isolation. Its negative-control suite demonstrates contamination: a committed order created in one scenario remains visible in the next. It is not a valid lifecycle despite the timing.

## Browser-level probe

Source artifact: `benchmarks/results/cross-process-browser-matrix.json`; probe profile, three iterations and four scenarios per cell. It remains a probe-level browser measurement because browser timing is highly environment-dependent; the repeated HTTP matrix is the lifecycle-conclusion evidence.

Browser startup cost about 27.6-28.6 ms per matrix cell, each isolated context cost about 21-23 ms and median browser interaction time rose from about 57-64 ms per read-only scenario to about 117-123 ms at 50% mutations and 174-182 ms at 100% mutations. At 50% mutations, median total cell wall was 1.421 s for E1, 1.519 s for E2, 2.119 s for E3, 1.588 s for E4 and 1.474 s for invalid E5. E4 did not show a meaningful browser-level advantage over E2 at this probe scale because browser and HTTP round-trip costs dominate the smaller probe-world lifecycle operations. E3 remained visibly slower: its four template restorations cost 632-670 ms per cell, compared with 101-120 ms for four E2 row restorations.

The browser probe therefore validates the separation required by the methodology: browser execution is measured, but database lifecycle conclusions come from the repeated HTTP-level matrix.

## Dirty-tracking overhead

The dedicated probe in `benchmarks/results/cross-process-dirty-overhead.json` measures the trigger cost separately from lifecycle restoration; the measured trigger path includes both the conditional marker upsert and the shared advisory-lock acquisition. On the recorded run (median of five 1,000-statement rounds), the first mutation that transitions clean-to-dirty cost about 0.085 ms more per statement with triggers, while an already-dirty mutation cost about 0.033 ms more per statement. These are small local PostgreSQL measurements with visible round dispersion; they are not portable constants.

## Upstream assessment

The implementation should currently remain application-owned test infrastructure.

It demonstrates a useful PostgreSQL recipe, but not yet a reusable primitive with a proven general contract:

- the mutable table perimeter is hard-coded;
- reference restoration depends on schema-specific foreign-key ordering and identity columns;
- template cloning requires database creation/drop privileges and careful connection ownership;
- the concurrent-writer guarantee is deliberately limited;
- sequence semantics are an application-level isolation decision, not a universal default.

A documented PostgreSQL testing recipe is justified once this experiment report is reviewed. Extraction into kaly-db, kaly-tests or kaly-mago is not justified by this evidence alone. In particular, no snapshot manager or fixture library should be added upstream merely because the experiment contains reusable-looking code.

## Limitations

- PostgreSQL superuser/createdb privileges are used by the disposable Docker service; template cloning is not portable to restricted hosted databases.
- One worker is measured. Parallel workers would need independent schemas/databases and would multiply reference construction just as in the first experiment.
- Browser timings are environment-sensitive and reported separately from HTTP lifecycle timings. Child-process CPU covers only the PHP server child process; benchmark orchestration, initialization CLI and browser-process CPU are outside that counter.
- Sequence increments after rollback are outside the declared isolation contract.
- Asynchronous application workers, external queues, files, caches and non-database state are outside the dirty marker and restoration perimeter.
- Dirty triggers cannot prevent a non-cooperative writer from interleaving with a running scenario; they prevent that write from being silently treated as a clean next world.
- E3 database cloning is a whole-database mechanism, unlike E2/E4 schema-local row restoration.
- `TRUNCATE` in restoration is not used; deletion order is schema-specific and must be updated if foreign keys change.
- Reference-table protection covers data-writing statements, not DDL such as dropping or altering the protection objects; the disposable schema remains cooperative test infrastructure.
- The application schema itself has no domain triggers besides the experiment triggers. The restoration suppression mechanism therefore covers dirty-tracking trigger side effects, not arbitrary user-defined trigger behavior.
- The PHP built-in server is adequate for this experiment but is not presented as production server guidance.

## Raw artifacts

- `benchmarks/results/cross-process-http-matrix.json`
- `benchmarks/results/cross-process-browser-matrix.json`
- `benchmarks/results/cross-process-dirty-overhead.json`
- `benchmarks/results/raw/playwright-cross-process.json` when Playwright writes a local report
