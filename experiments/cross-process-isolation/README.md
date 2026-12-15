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

All valid strategies execute the same scenario shape and the same business services. E2 and E4 call the same `restoreFromReference()` implementation; only the decision to invoke it differs.

## HTTP application and process boundaries

`bin/server.php` exposes the existing services through a minimal actual HTTP application:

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

The trigger performs one conditional upsert. Once the marker is already dirty, later writes do not keep updating it. The restoration transaction sets `hw.restoring` locally so its own deletes and inserts do not re-dirty the world.

Because the marker is transactional, rolled-back data writes do not dirty the world. PostgreSQL sequence increments are not transactional and cannot be rolled back or reliably attributed by this marker. The declared contract is therefore:

> Sequence increments caused by rolled-back transactions are outside the isolation contract. Successful restorations still reset sequence state to the reference values.

False-positive dirty states are accepted; a missing or unreadable marker is a correctness failure and the implementation throws instead of assuming a clean world.

Concurrent or late writers are not hidden: once committed, they dirty the next clean-world check. This experiment uses one worker and does not claim a multi-writer exclusion primitive. A writer that commits in the middle of a scenario can affect that scenario's reads; the guarantee is that it cannot silently become the next scenario's reference state. Stronger writer exclusion would require a lease or lock held across the whole scenario and is explicitly out of scope.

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
- late/concurrent writers becoming dirty evidence rather than silent contamination;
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

The HTTP matrix uses the small profile, one server process per matrix cell, 12 scenarios per cell and mutation ratios of 0%, 25%, 50%, 75% and 100%. Every scenario performs the same three reads; mutating scenarios add one order creation. Mutating scenarios run first in a cell, followed by read-only scenarios; this deterministic ordering is part of the protocol and makes the mutation ratio exact. The published matrix uses three iterations per cell and reports medians.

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

Source artifact: `benchmarks/results/cross-process-http-matrix.json`; PostgreSQL 18.7, PHP 8.4.15, Node 24.11.1, Playwright 1.66.0, kaly-db 0.3.0 (`a73a1dc`), kaly-tests 0.14.0 (`c9897e5`), small profile, one worker/server process, 12 scenarios per cell, three iterations per cell. Figures below are median wall times in milliseconds. E5 is shown only as invalid negative evidence.

| Mutating scenarios | E1 rebuild | E2 `INSERT SELECT` | E3 template clone | E4 dirty-only | E5 invalid shared |
|---:|---:|---:|---:|---:|---:|
| 0% | 6,306 | 1,162 | 2,627 | 732 | 598 |
| 25% | 5,818 | 1,216 | 2,575 | 909 | 656 |
| 50% | 6,121 | 1,335 | 2,661 | 1,201 | 700 |
| 75% | 6,120 | 1,542 | 2,817 | 1,361 | 753 |
| 100% | 6,208 | 1,546 | 3,329 | 1,492 | 833 |

Structural counters are deterministic and validated by `tests/assert-cross-benchmark.php`:

- E1 rebuilt the world 12 times per cell, versus once for E2/E3/E4/E5;
- E2 and E3 restored 12 times per cell;
- E4 restored 0/3/6/9/11 times and skipped 12/9/6/3/1 times at the five ratios (the all-mutating cell has no following scenario after its final mutation);
- E1 executed about 20.2k observed SQL statements per cell versus about 1.8k-2.3k for the snapshot strategies;
- observed SQL count is not a cost ranking for E3 because database cloning moves most work into PostgreSQL file/copy operations outside application SQL.

The first hypothesis is supported for this workload: E2 restoration was 4.0×-5.4× faster in wall time than E1 service reconstruction while preserving the same business services and invariants. E3 was also faster than E1 but roughly 1.8×-2.3× slower than schema-local E2 restoration because whole-database cloning dominated the lifecycle.

The second hypothesis is supported mainly for read-mostly workloads: E4 cost 63% of E2 wall time at 0% mutations, 75% at 25%, 90% at 50%, 88% at 75% and 97% at 100%. The benefit therefore decreases as mutations increase. At mutation-heavy workloads, dirty-only restoration is not a meaningful performance win: it pays dirty checks and trigger overhead while almost always restoring. It remains correct, but E2 is simpler when restoration is expected nearly every scenario.

Median child-process CPU tells the same boundary more conservatively: E4 and E2 are nearly equal at 0% mutations (500 ms versus 510 ms in this environment), and E4 is slightly worse at 100% (680 ms versus 670 ms). Wall-time savings come mostly from avoided database round trips and restoration work, not from eliminating all lifecycle overhead.

Iteration dispersion was visible. Most cells were stable, but one E1 75% iteration took 10.36 s versus a 6.12 s median; this is retained in the raw artifact. Conclusions use medians and structural counters rather than that single outlier.

E5 was fastest because it performs no isolation. Its negative-control suite demonstrates contamination: a committed order created in one scenario remains visible in the next. It is not a valid lifecycle despite the timing.

## Browser-level probe

Source artifact: `benchmarks/results/cross-process-browser-matrix.json`; probe profile, one iteration and four scenarios per cell. This is a single-run probe, not the repeated comparative evidence used for the lifecycle conclusion.

Browser startup cost about 27-40 ms per matrix cell, each isolated context cost about 22 ms and browser interactions cost about 56-190 ms per scenario depending on whether the HTML mutation form was used. Those costs explain why HTTP lifecycle differences become less visible in a browser suite: at 50% mutations, median interaction time alone was about 120-137 ms per scenario for E1/E2/E4/E5. E3 remained visibly slower because each database-template restoration cost roughly 163-188 ms in this environment.

The browser probe therefore validates the separation required by the methodology: browser execution is measured, but database lifecycle conclusions come from the repeated HTTP-level matrix.

## Dirty-tracking overhead

The dedicated probe in `benchmarks/results/cross-process-dirty-overhead.json` measures the trigger cost separately from lifecycle restoration. On the recorded run, the first mutation that transitions clean-to-dirty cost about 0.035 ms more per statement with triggers, while an already-dirty mutation cost about 0.013 ms more per statement. These are small local PostgreSQL measurements, not portable constants.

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
- Browser timings are environment-sensitive and reported separately from HTTP lifecycle timings. Browser-process CPU is not included in the browser child-CPU counter; that counter covers the PHP server child process.
- Sequence increments after rollback are outside the declared isolation contract.
- Asynchronous application workers, external queues, files, caches and non-database state are outside the dirty marker and restoration perimeter.
- Dirty triggers cannot prevent a non-cooperative writer from interleaving with a running scenario; they prevent that write from being silently treated as a clean next world.
- E3 database cloning is a whole-database mechanism, unlike E2/E4 schema-local row restoration.
- `TRUNCATE` in restoration is not used; deletion order is schema-specific and must be updated if foreign keys change.
- The application schema itself has no domain triggers besides the experiment triggers. The restoration suppression mechanism therefore covers dirty-tracking trigger side effects, not arbitrary user-defined trigger behavior.
- The PHP built-in server is adequate for this experiment but is not presented as production server guidance.

## Raw artifacts

- `benchmarks/results/cross-process-http-matrix.json`
- `benchmarks/results/cross-process-browser-matrix.json`
- `benchmarks/results/cross-process-dirty-overhead.json`
- `benchmarks/results/raw/playwright-cross-process.json` when Playwright writes a local report
