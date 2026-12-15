# Heavy World Experiment report

Date: 2026-12-15  
Local evidence environment: PHP 8.4.15, PostgreSQL 18.7 in the repository Docker Compose service on Ubuntu 22.04, x86-64, OPcache CLI disabled, Xdebug absent.

## Verdict

The experiment validates the central lifecycle hypothesis on a real PostgreSQL database:

- 50 meaningful integration scenarios run against real services and real constraints;
- no repository mocks or SQLite substitution are used;
- the reference world is built through the same transactional domain services used by the scenarios;
- strategy C builds that world once per worker, keeps it uncommitted in an outer transaction and isolates each case with a savepoint;
- strategy C passes all 50 scenarios while strategy B, the unisolated committed-world counterexample, reproducibly fails 12 of them;
- measured structural work is deterministic: for the small benchmark, strategy A builds 57 worlds while strategy C builds 1.

Strategy A has 57 rather than 50 world builds because seven order-independent isolation scenarios deliberately open a second independent case inside the same test. Each opened case is a real case lifecycle and is counted honestly.

## Upstream outcome

### kaly-db

PR: <https://github.com/lekoala/kaly-db/pull/13> (merged)  
Release used by the reproducible artifact: `0.3.0` at `a73a1dc687462bdb09287c4a533b183c1b5fcf6b`

The PR adds `Kaly\Db\TransactionManager`: an explicit opt-in owner for nested transaction scopes. It preserves `Database::transactional()` as the strict non-nesting API while allowing application services to compose inside either production transactions or test-owned outer transactions.

Heavy World Experiment needs this primitive because `OrderService` calls `Inventory`, and both services correctly use transactional boundaries. Without owned nested scopes, the same services cannot run unchanged inside a shared test transaction.

The implementation deliberately remains small:

- strict LIFO ownership;
- generated nested savepoints for callbacks;
- manual savepoint primitives for resource lifecycles;
- driver-specific identifier quoting;
- case-insensitive duplicate rejection;
- PostgreSQL aborted-transaction recovery through `ROLLBACK TO SAVEPOINT`;
- explicit failure/poisoning behavior rather than hidden retries.

### kaly-mago

PR: <https://github.com/lekoala/kaly-mago/pull/15> (merged)  
Release used by the reproducible artifact: `0.5.0` at `4c1351ab933124d15d513be96950f80a6fc32ff2`

The PR adds the opt-in `FixtureScopeRule` analyzer plugin and diagnostic `kaly/fixture-scope`. A consumer configures expensive shared-fixture operations explicitly; the rule reports direct calls owned by PHPUnit `setUp()` or by a kaly-tests `Scope::Test` resource factory/release closure.

The implementation uses Mago's resolved method targets, full analyzed syntax tree, semantic receiver types, resolved names and class ancestry. Unsupported indirect or dynamic cases are documented false negatives rather than guessed.

Heavy World Experiment configures `WorldSeeder::seed` and carries a permanent analyzed probe in `static/fixture-scope-probe.php`. The probe is intentionally wrong and suppressed with `@mago-expect`; if the diagnostic stops firing there, the unfulfilled expectation fails `make analyze` because warnings are fatal in that gate.

### kaly-tests and kaly core

No upstream modification is currently justified.

The existing Worker/Test resource model expresses the lifecycle directly. Heavy World Experiment does not need a fixture framework, new hooks, a suite scope or SQL awareness in the runner. Parallel measurements do expose a scheduler-locality cost, but they do not yet justify a new public API: the correct design constraint is already visible in application-owned metrics.

## Correctness evidence

Commands run locally against Docker Compose PostgreSQL 18.7:

| Gate | Result |
|---|---|
| `make test-c` | 50/50 passed |
| `make test-a` | 50/50 passed |
| `make test-b` | 38 passed, 12 failed — expected invalid counterexample |
| `make test-committed` | 2/2 passed |
| `make test-failure-matrix` | 6/6 passed |
| `make analyze` | no issues with warnings fatal |
| parallel strategy C, 2 workers | 50/50 passed |
| parallel benchmark strategy C, 4 workers | 50/50 passed |

The committed probes prove two different things from the transactional suite:

1. a world committed outside the shared test transaction is visible on an independent connection;
2. rows in that committed world participate in real multi-connection PostgreSQL locking.

The failure matrix covers duplicate schema setup failure, seed failure, duplicate seed rollback, SQL-error recovery inside a nested case, double case teardown rejection and final schema-cleanup failure surfacing. Driver crash/rollback failure injection remains upstream contract coverage in kaly-db rather than application evidence.

## Small benchmark, three iterations, one worker

Source: `benchmarks/results/matrix-small-w1.json`. The same 50 scenarios, small profile, dependency revisions, PHP, PostgreSQL, worker count and instrumentation were used for every strategy. Wall/CPU figures are medians of three runs; structural counters were stable across all three runs unless noted.

| Strategy | Verdict | Median wall | Median child CPU | World builds | Seed SQL | Test SQL | Transaction SQL |
|---|---:|---:|---:|---:|---:|---:|---:|
| A — rebuild per case | 50/50 passed | 38,813.0 ms | 6,246.4 ms | 57 | 95,874 | 322 | 66,633 |
| B — committed, unisolated | 12 failures | 1,600.0 ms | 330.6 ms | 1 | 1,682 | 321 | 1,313 |
| C — shared + savepoints | 50/50 passed | 1,074.0 ms | 285.0 ms | 1 | 1,682 | 322 | 1,508 |

Additional medians:

| Strategy | Seed SQL time | Test SQL time | Peak worker memory |
|---|---:|---:|---:|
| A | 23,608.0 ms | 87.4 ms | 4,194,304 bytes |
| B | 601.5 ms | 177.1 ms | 4,194,304 bytes |
| C | 405.4 ms | 121.8 ms | 4,194,304 bytes |

Interpretation:

- A versus C wall-time ratio: **36.1×**.
- A versus C child-CPU ratio: **21.9×**.
- A executes exactly **57×** the seed statements of C, matching world-build count.
- C adds 195 transaction statements over B in this suite. That is the visible cost of per-case savepoint isolation.
- B is not a valid faster alternative: it fails isolation-sensitive scenarios and has one fewer test statement because failed scenarios stop part-way.
- Wall times are environment-dependent: strategy A spread reaches 24.7% across three Docker runs, while C spread is 17.9%. Structural counters are exact and the A/C difference is far larger than run noise.

## Scale probes

Sources: `benchmarks/results/scale-standard-c.json` and `benchmarks/results/scale-heavy-c.json`. These are single-run strategy-C scale probes, not medians.

| Profile | World shape | Verdict | Wall time | Seed SQL | Seed SQL time | Test SQL time | Transaction SQL |
|---|---|---:|---:|---:|---:|---:|---:|
| standard | 30 categories, 500 products, 5 warehouses, 200 customers, 1,000 orders | 50/50 | 8,117.0 ms | 19,735 | 4,633.5 ms | 148.2 ms | 14,814 |
| heavy | 100 categories, 2,000 products, 10 warehouses, 1,000 customers, 5,000 orders | 50/50 | 45,605.5 ms | 113,110 | 27,282.5 ms | 177.6 ms | 86,564 |

The heavy profile is the important lifecycle result: after one expensive, explicitly owned build, the 50 shared-world scenarios still execute only 177.6 ms of test SQL. Rebuilding that world per case would multiply the 27.3-second seed cost by 57 case lifecycles and was not presented as a measured result.

## Parallelism and locality

Source: `benchmarks/results/benchmark-small-w4.json`, one comparative run with four workers.

| Strategy | Workers | Wall | Child CPU | World builds | Seed SQL | Worker case distribution |
|---|---:|---:|---:|---:|---:|---|
| A | 4 | 12,142.2 ms | 8,795.3 ms | 57 total | 95,874 | 12/12/13/13 |
| C | 4 | 908.9 ms | 1,230.8 ms | 4 total | 6,728 | 12/13/13/12 |

Interpretation:

- Parallelism is correct: each worker owns a separate schema, connection and outer transaction.
- Strategy A benefits in wall time because world construction is duplicated per case anyway.
- Strategy C does not benefit here: four workers duplicate a world whose inputs did not change, while the 50 cases are too cheap to amortize four seeds.
- The uneven distribution is expected from file/batch scheduling, not a correctness violation.
- This is evidence for documenting scheduler locality. It is not yet evidence for a new kaly-tests scope or scheduling API.

## Instrumentation boundaries

`SqlMetrics` counts application SQL observed through kaly-db and transaction statements at the `MeteredPdo` driver boundary. Schema creation/drop and PostgreSQL worker process management are outside seed/test SQL counts. Wall time and child CPU time are measured by `bin/benchmark.php`; peak memory is per-worker PHP peak memory and the benchmark keeps the maximum.

Transaction SQL counting is intentionally local to Heavy World Experiment. It is instrumentation, not a proposed kaly-db observer semantic.

## Remaining limitations

1. Earlier exploratory runs used native PostgreSQL 14.25; final reported benchmark and correctness evidence uses Docker Compose PostgreSQL 18.7.
2. Standard and heavy profiles are single-run scale probes, not repeated medians.
3. Strategy A on standard/heavy was not run end-to-end; extrapolating it would be arithmetic, not measurement, and is therefore not presented as a result.
4. The final reproducible artifact uses released dependencies (`kaly-db` 0.3.0 and `kaly-mago` 0.5.0). The kaly-db release also contains independent query-cost and query-plan primitives that this first experiment does not use.
5. The lifecycle analyzer intentionally does not follow indirect calls, dynamic scopes, argument unpacking or helper-mediated construction. Those are documented conservative false negatives.
6. No application cache is used, so these numbers do not measure cache masking; they isolate actual database work.

## Conclusion

The minimal upstream surface is sufficient:

- one explicit nested transaction owner in kaly-db;
- one opt-in static lifecycle rule in kaly-mago;
- no kaly-tests or kaly-core change.

The decisive result is not merely that strategy C is faster. It is that its cost shape matches the input-change frequency: one expensive world build per worker, cheap isolated cases, deterministic structural counters and no order-dependent correctness compromise.
