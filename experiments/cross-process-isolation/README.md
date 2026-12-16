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

Every mutable table has statement-level `BEFORE INSERT`, `BEFORE UPDATE`, `BEFORE DELETE` and `BEFORE TRUNCATE` triggers. They cover independent connections because the mechanism is PostgreSQL-side rather than HTTP-method or test-annotation inference. The initial published cross-process artifacts used `AFTER` triggers; the P0 consolidation follow-up changed ordinary DML triggers to `BEFORE` so their advisory lock is acquired before row-level write locks. Zero-row writes can therefore create conservative false-positive dirty states, which the contract already allows.

The trigger performs one conditional upsert. Once the marker is already dirty, later writes do not keep updating it. The restoration transaction sets `hw.restoring` locally so its own deletes and inserts do not re-dirty the world. Mutable-write triggers also take a shared transaction-scoped PostgreSQL advisory lock keyed by the schema; dirty checks and restoration take the corresponding exclusive lock. A writer that has already reached its trigger therefore cannot be invisible to a concurrent clean-world check, while independent writers do not block one another.

Because the marker is transactional, rolled-back data writes do not dirty the world. PostgreSQL sequence increments are not transactional and cannot be rolled back or reliably attributed by this marker. The declared contract is therefore:

> Sequence increments caused by rolled-back transactions are outside the isolation contract. Successful restorations restore reference next sequence values, not exact internal sequence catalog state. The initial published cross-process artifacts used the earlier exact-state `setval()` contract; the P0 review follow-up adopts the simpler transactional next-value contract documented below.

False-positive dirty states are accepted; a missing or unreadable marker is a correctness failure and the implementation throws instead of assuming a clean world.

Concurrent or late committed writers are not hidden: once committed, they dirty the next clean-world check. For ordinary INSERT/UPDATE/DELETE writers under the ordered-DELETE restoration variants, the `BEFORE` trigger takes the shared advisory lock before row-level write locks; the exclusive check/restoration lock therefore either waits for an active writer or makes that writer wait for restoration. PostgreSQL `TRUNCATE` uses table-level `ACCESS EXCLUSIVE` locking independently of this ordering, so the experiment does not claim a general deadlock-free concurrent-TRUNCATE contract. This experiment uses one worker and does not claim a multi-writer exclusion primitive. A writer that starts after a clean check, or commits in the middle of a scenario, can affect that scenario's reads; the guarantee is that it cannot silently become the next scenario's reference state. Stronger writer exclusion would require a lease or lock held across the whole scenario and is explicitly out of scope.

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

The dedicated probe in `benchmarks/results/cross-process-dirty-overhead.json` measured the original AFTER-trigger cost separately from lifecycle restoration; the measured trigger path included both the conditional marker upsert and the shared advisory-lock acquisition. On that recorded run (median of five 1,000-statement rounds), the first mutation that transitioned clean-to-dirty cost about 0.085 ms more per statement with triggers, while an already-dirty mutation cost about 0.033 ms more per statement. After the P0 lock-order change, `benchmarks/results/cross-process-dirty-overhead-before-trigger.json` measured the current BEFORE-trigger shape at about 0.016 ms more per first mutation and 0.055 ms per already-dirty mutation. These are small local PostgreSQL measurements with visible round dispersion and should be read as cost magnitude evidence, not portable constants.

## P0 consolidation follow-up — restoration mechanism cost

This follow-up preserves the published E1-E5 artifacts above and asks a narrower question: how much of the remaining E2 restoration cost is inherent to restoring rows, and how much is experimental verification or optional coordination? The default E2 behavior remains `r0`; variants are opt-in through `bin/cross-process.php --variant=...` so the measured reference implementation remains reproducible.

| Variant | Restoration shape |
|---|---|
| R0 | Current E2 reference: dirty/coordination triggers, ordered `DELETE`, exhaustive runtime verification |
| R1 | No dirty-tracking infrastructure, ordered `DELETE`, exhaustive runtime verification |
| R2 | Dirty/coordination triggers, ordered `DELETE`, no repeated runtime content comparison |
| R3 | Dirty/coordination triggers, bounded multi-table `TRUNCATE`, exhaustive runtime verification |
| R4 | Dirty/coordination triggers, bounded multi-table `TRUNCATE`, no repeated runtime content comparison |

R3/R4 use one explicit `TRUNCATE` statement covering exactly the nine declared mutable tables with `RESTART IDENTITY` and without `CASCADE`. All foreign keys in the current schema are inside that perimeter. If a future table outside the perimeter references it, PostgreSQL must fail the restoration rather than silently truncate outside the contract. Reference tables are not truncated.

R4 is the justified combination measured here. It combines TRUNCATE, the large elapsed-time saving, with removal of repeated runtime verification, the large structural read-work saving, while retaining the writer-coordination triggers; its concurrency precondition is analyzed below before the final recommendation. R1 is not part of that combination: removing dirty/coordination infrastructure did not demonstrate a consistent restoration-time saving and gives up the cooperative active-writer guarantee. R2/R4 remove only repeated runtime verification; exhaustive `EXCEPT` equivalence checks remain in `tests/restoration-variant-matrix.php`, so correctness evidence is not removed.

### P0 correctness evidence

- `tests/restoration-variant-matrix.php` verifies all five variants after a real committed order mutation: exact row-content equality in both directions for every mutable table, sequence next-value behavior, stock invariants, reference-table preservation and the expected presence/absence of dirty-trigger infrastructure.
- `tests/restoration-sequence-matrix.php` verifies rollback behavior, injected failures before/after sequence restoration, recovery, `setval()` nontransactionality, `ALTER SEQUENCE ... RESTART` transactionality, cache-size assumptions and independent-connection sequence progression.
- `tests/restoration-concurrency-matrix.php` uses forked PostgreSQL clients and file/backend synchronization rather than timing-only sleeps. It requires the optional `pcntl` extension; without it the general test target reports an explicit skip, while artifact generation fails explicitly. It covers active-writer/restorer overlap for R0 and R4, new-writer blocking during DELETE restoration, the targeted R4 TRUNCATE/new-writer inversion negative control, a manual lock-order inversion control, dirty-marker row contention and DELETE/TRUNCATE lock modes.
- `tests/assert-restoration-variant-benchmark.php` validates deterministic benchmark structure rather than timing thresholds.

Commands:

```sh
make test-restoration-variants
make test-restoration-sequences
make test-restoration-concurrency
make probe-cross-concurrency
make bench-cross-restoration
make bench-cross-restoration-heavy
```

Raw artifacts:

- `benchmarks/results/cross-process-restoration-variants.json`
- `benchmarks/results/cross-process-restoration-variants-heavy.json`
- `benchmarks/results/cross-process-concurrency-probes.json`
- `benchmarks/results/cross-process-dirty-overhead-before-trigger.json`

### P0 measured restoration results

Source artifacts: `benchmarks/results/cross-process-restoration-variants.json` and `benchmarks/results/cross-process-restoration-variants-heavy.json`; PostgreSQL 18.7, PHP 8.4.15, one local disposable PostgreSQL service. Each measurement cycle performed one committed business-order mutation followed by unconditional restoration. Variants alternated forward/reverse order by cycle to reduce ordering bias. Figures are medians of preparation time in milliseconds; setup and cleanup are recorded separately in the raw artifact. PostgreSQL table statistics are approximate snapshots, but their structural differences are large enough to interpret.

| Profile | R0 reference | R1 no dirty infra | R2 no runtime verification | R3 TRUNCATE + verification | R4 TRUNCATE, no runtime verification |
|---|---:|---:|---:|---:|---:|
| Small, 20 cycles | 50.0 | 46.8 | 46.7 | 45.3 | 39.5 |
| Standard, 10 cycles | 286.7 | 290.7 | 279.6 | 168.9 | 149.1 |
| Heavy, 3-cycle scaling probe | 2276.7 | 2412.5 | 2347.8 | 794.9 | 748.3 |

Relative to R0, R4 used 79% of median preparation time on Small, 52% on Standard and 33% on the reduced-cycle Heavy probe. The largest scaling-dependent effect was bounded `TRUNCATE`: R3 was 9% faster than R0 on Small, 41% faster on Standard and 65% faster on Heavy. Removing repeated runtime verification (R3 versus R4, the direct same-TRUNCATE comparison) saved only 5.8 ms on Small, 19.7 ms on Standard and 46.6 ms on Heavy, but removed a large amount of database-side read work. The DELETE-side R0/R1/R2 timing differences were small and not directionally stable at Heavy scale, so they are not treated as a portable wall-time conclusion. Removing dirty infrastructure (R1) did not demonstrate a consistent restoration-time saving because the triggers are suppressed during restoration anyway; its cost is instead paid by writers and concurrent contention. Heavy is a three-cycle scaling probe, not a portable timing constant: each variant still paid roughly 42-60 seconds of service-built setup, recorded separately in the raw artifact.

Total measured mutation+preparation cycles show the same large DELETE-versus-TRUNCATE separation; the smaller R0/R1/R2 differences are not stable enough to rank as portable elapsed-time ordering. Median cycle time in milliseconds was:

| Profile | R0 | R1 | R2 | R3 | R4 |
|---|---:|---:|---:|---:|---:|
| Small | 67.9 | 60.7 | 64.0 | 60.8 | 55.1 |
| Standard | 305.0 | 308.9 | 298.1 | 187.8 | 165.2 |
| Heavy probe | 2293.6 | 2428.4 | 2367.5 | 813.5 | 768.6 |

The mutation is workload rather than fixture preparation, but including it prevents trigger and writer-coordination costs from being hidden outside the total scenario cycle.

Exact observed SQL-count structure per restoration was deterministic:

| Variant | Application SQL statements | Transaction-control statements | PostgreSQL row-delete evidence |
|---|---:|---:|---|
| R0 | 40 | 2 | positive |
| R1 | 38 | 2 | positive |
| R2 | 30 | 2 | positive |
| R3 | 32 | 2 | zero |
| R4 | 22 | 2 | zero |

The 2 transaction-control operations are `BEGIN` and `COMMIT`; no variant changed transaction structure. The PostgreSQL statistics deltas show the same structural difference at scale: on Standard, R0/R1/R2 counted 127,380 row deletes over ten restorations while R3/R4 counted zero because they truncate. Runtime verification also dominated sequential scan row reads: over ten Standard restorations, `seq_tup_read` was about 850,410-858,060 for R0/R1, 316,010 for R2, 661,832 for R3 and 127,432 for R4. Over three Heavy restorations, it was 1,769,013 for R0/R1, 771,693 for R2, 1,231,674 for R3 and 234,354 for R4, while R0/R1/R2 counted 234,339 row deletes and R3/R4 counted zero. Index-fetched rows stayed broadly constant across variants (about 265,158 on Standard and 480,030-486,048 on Heavy), consistent with unchanged insertion/index work; the counters do not prove the exact attribution and are asynchronous PostgreSQL statistics snapshots. These counters include mutations and restoration work inside the measured cycles and are not wire-protocol round trips.

Timing dispersion remains visible. For example Standard R0 ranged from 271.2 to 407.2 ms and R4 from 136.9 to 202.1 ms. The ordering conclusion is supported by the large structural differences and medians, not by treating exact millisecond ratios as portable constants.

### Sequence restoration findings

The sequence probes first confirmed the PostgreSQL semantics suspected before the experiment:

- The identity sequences in this experiment use PostgreSQL cache size 1, so multi-value sequence caches are not part of the measured contract.
- `setval()` is not transactional: a `setval()` executed inside a transaction remained effective after `ROLLBACK`, and an independent connection observed the same sequence state. This distinguishes actual nontransactional behavior from a single-connection catalog-visibility or caching artifact.
- `ALTER SEQUENCE ... RESTART` was transactional in the probe: its effect disappeared after `ROLLBACK`.
- `ALTER SEQUENCE ... RESTART WITH n` records `last_value = n, is_called = false`; it can preserve next-value behavior by choosing the restart value, but it cannot represent every captured `(last_value, is_called)` pair exactly.
- Two independent connections observed shared sequence progression after restoration, as required.

After review, the implementation adopts the simpler **next-value contract** rather than preserving exact PostgreSQL catalog state. During snapshot capture it records `last_value`, `is_called` and `increment_by`, derives the next value that the reference sequence would generate, and stores it as `restart_value`. Restoration executes transactional `ALTER SEQUENCE ... RESTART WITH restart_value` inside the same transaction as row restoration. It deliberately does not guarantee the internal `(last_value, is_called)` representation after restoration; it guarantees the next generated values.

This trades an implementation-detail guarantee for a stronger operational guarantee. In the failure-after-sequence-restoration probe, row work and sequence restoration now roll back together instead of leaving reference-reset sequences beside pre-restoration rows. The same rollback behavior is verified separately for R4, where `TRUNCATE ... RESTART IDENTITY` and the explicit sequence restart are in the same transaction. A subsequent successful restoration recovers the declared next-value behavior. Exact catalog-state restoration would require the nontransactional `setval()` behavior rejected for this contract.

### Concurrent writer findings

The original AFTER-trigger ordering had a real lock-order inversion hazard: a writer could hold a row lock before requesting the shared advisory lock while the restorer held the exclusive advisory lock and waited for the same row. The synchronized manual control reproduced exactly one PostgreSQL `40P01` deadlock. Ordinary DML triggers now run `BEFORE` the statement so the advisory lock is requested before row-level write locks.

The synchronized positive overlap probe now runs for both R0 and R4. A writer already inside a 500 ms open transaction overlapped restoration; the complete restoration request took about 518 ms and restored the reference row counts without deadlock. Already-active writers are therefore handled by the advisory protocol in both mechanisms: they acquired the shared advisory lock before the restorer acquired the exclusive lock, and the restorer waits for them.

The probes separate four guarantees that are easy to conflate:

1. Detecting committed mutations: yes, through transactional dirty-marker writes.
2. Waiting for already-active ordinary DML writers: yes, through shared/exclusive advisory locks, in both DELETE and TRUNCATE variants.
3. Preventing new ordinary DML writers from writing during restoration: yes for the DELETE variants, but **no for R3/R4**. In the DELETE probe, a new writer waited in PostgreSQL with `wait_event_type = Lock`, `wait_event = advisory`; the customer count stayed unchanged while blocked and increased only after the lockholder released its transaction.
4. Preventing writes during the following scenario: no; the lock is released when restoration commits, and the same probe's blocked writer committed immediately after release.

The targeted R4 negative control reproduces the remaining table-lock inversion exactly. A writer that starts after the restorer holds the exclusive advisory lock first obtains its granted `RowExclusiveLock` on the mutable table, then waits for the shared advisory lock (`wait_event = advisory`). When the restorer reaches bounded `TRUNCATE`, it needs `AccessExclusiveLock`, which conflicts with that already-held table lock. PostgreSQL detected exactly one `40P01` deadlock; in the recorded run the writer was the deadlock victim and the restorer completed. This is not a timing artifact: the probe synchronizes on backend state and records the granted/ungranted locks in `benchmarks/results/cross-process-concurrency-probes.json`.

The consequence is architectural rather than merely chronological. PostgreSQL acquires the ordinary write table lock before a `BEFORE` statement trigger executes, so trigger-only advisory coordination cannot prevent this inversion once restoration uses `TRUNCATE`. Correct R3/R4 use therefore requires writers to be quiescent before restoration, or an external scheduler/lease that proves restoration and writers cannot overlap. Without that external guarantee, R0/R2-style ordered DELETE restoration is the appropriate measured mechanism.

The single-row conditional `INSERT ... ON CONFLICT DO UPDATE` is not contention-free. In the synchronized probe, the first writer held the dirty-marker transaction open for 500 ms. A second writer's median completion time was about 490 ms with dirty tracking versus about 2 ms in R1 without that infrastructure. PostgreSQL observability showed the blocked R0 writer active with `wait_event_type = Lock`, `wait_event = transactionid` and an ungranted `ShareLock` on the first writer transaction while already holding its shared advisory lock. This is blocking time, not ordinary CPU cost: it demonstrates that even a conditional upsert can serialize concurrent first writers on the marker row. It also explains why removing dirty tracking is attractive only when an external mechanism already prevents overlapping writers.

Statement lock probes recorded `RowExclusiveLock` for DELETE and `AccessExclusiveLock` plus `ShareLock` for the bounded multi-table TRUNCATE. TRUNCATE restoration is therefore faster but much more restrictive for concurrent readers/writers than ordered DELETE even when no deadlock occurs. It is not a general high-concurrency restoration primitive.

### P0 recommendation

The appropriate restoration mechanism depends on the writer contract, not only on speed:

| Writer/lifecycle contract | Recommended measured variant |
|---|---|
| Controlled fixture lifecycle with writers quiescent before restoration, or an external scheduler that prevents overlap | R4: bounded TRUNCATE, no repeated runtime verification, retained dirty/coordination triggers |
| Same quiescent contract, but continuous post-restoration verification is operationally valuable | R3 |
| Writers may overlap restoration and no external scheduler exists | R2: ordered DELETE, no repeated runtime verification, retained dirty/coordination triggers |
| Conservative reference or maximum runtime validation | R0 |

R4 is therefore **not** a general replacement for R0/R2. It is the simplest appropriate high-performance variant only when the quiescent-writer contract is real. In this environment the R3-to-R4 verification tradeoff is approximately 19.7 ms per Standard restoration, but the much larger choice is DELETE versus TRUNCATE. R1 is not recommended as a general simplification because it did not demonstrate a consistent restoration-time saving and loses active-writer coordination unless an external scheduler already proves that restoration and writers cannot overlap.

No upstream Kaly API change is justified. The evidence supports a documented PostgreSQL restoration recipe and explicit contracts, not a generic snapshot manager, distributed coordination primitive or new fixture library.

## Upstream assessment

The implementation should currently remain application-owned test infrastructure.

It demonstrates a useful PostgreSQL recipe, but not yet a reusable primitive with a proven general contract:

- the mutable table perimeter is hard-coded;
- reference restoration depends on schema-specific foreign-key ordering and identity columns;
- template cloning requires database creation/drop privileges and careful connection ownership;
- the concurrent-writer guarantee is deliberately limited;
- sequence next-value restoration is an application-level isolation decision for ordinary non-cached identity sequences, not a universal default;

A documented PostgreSQL testing recipe is justified once this experiment report is reviewed. Extraction into kaly-db, kaly-tests or kaly-mago is not justified by this evidence alone. In particular, no snapshot manager or fixture library should be added upstream merely because the experiment contains reusable-looking code.

## Limitations

- PostgreSQL superuser/createdb privileges are used by the disposable Docker service; template cloning is not portable to restricted hosted databases.
- One worker is measured. Parallel workers would need independent schemas/databases and would multiply reference construction just as in the first experiment. The Heavy restoration row is a reduced three-cycle scaling probe, not a full repeated Heavy benchmark.
- Browser timings are environment-sensitive and reported separately from HTTP lifecycle timings. Child-process CPU covers only the PHP server child process; benchmark orchestration, initialization CLI and browser-process CPU are outside that counter. Restoration-variant PostgreSQL statistics are approximate cumulative counters, not exact row or wire-protocol measurements.
- Sequence increments after rollback are outside the declared isolation contract. Successful restoration guarantees next generated values through transactional `ALTER SEQUENCE ... RESTART`; it deliberately does not restore exact internal `(last_value, is_called)` catalog state.
- Asynchronous application workers, external queues, files, caches and non-database state are outside the dirty marker and restoration perimeter.
- Dirty triggers cannot prevent a non-cooperative writer from interleaving with a running scenario; they prevent that write from being silently treated as a clean next world.
- E3 database cloning is a whole-database mechanism, unlike E2/E4 schema-local row restoration.
- R0 restoration uses ordered `DELETE`; deletion order is schema-specific and must be updated if foreign keys change. R3/R4 use a bounded multi-table `TRUNCATE`; they require every foreign key to remain inside the declared mutable perimeter, take stronger table locks than DELETE and require quiescent writers or external no-overlap scheduling.
- Reference-table protection covers data-writing statements, not DDL such as dropping or altering the protection objects; the disposable schema remains cooperative test infrastructure.
- The application schema itself has no domain triggers besides the experiment triggers. The restoration suppression mechanism therefore covers dirty-tracking trigger side effects, not arbitrary user-defined trigger behavior.
- The PHP built-in server is adequate for this experiment but is not presented as production server guidance. `pcntl` is optional for general installation and is required only by the synchronized concurrency probes.

## Raw artifacts

- `benchmarks/results/cross-process-http-matrix.json`
- `benchmarks/results/cross-process-browser-matrix.json`
- `benchmarks/results/cross-process-dirty-overhead.json` (original AFTER-trigger measurement)
- `benchmarks/results/cross-process-dirty-overhead-before-trigger.json` (current BEFORE-trigger measurement)
- `benchmarks/results/cross-process-restoration-variants.json`
- `benchmarks/results/cross-process-restoration-variants-heavy.json`
- `benchmarks/results/cross-process-concurrency-probes.json`
- `benchmarks/results/raw/playwright-cross-process.json` when Playwright writes a local report
