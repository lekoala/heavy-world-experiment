# Heavy World report

Date: 2026-12-14  
Local evidence environment: PHP 8.4.15, PostgreSQL 14.25 on Ubuntu 22.04, x86-64, OPcache CLI disabled, Xdebug absent.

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

PR: <https://github.com/lekoala/kaly-db/pull/13>  
Evidence commit at report time: `c29cde16ca1f2ae73634da3375a2449ee20e38bd`

The PR adds `Kaly\Db\TransactionManager`: an explicit opt-in owner for nested transaction scopes. It preserves `Database::transactional()` as the strict non-nesting API while allowing application services to compose inside either production transactions or test-owned outer transactions.

Heavy World needs this primitive because `OrderService` calls `Inventory`, and both services correctly use transactional boundaries. Without owned nested scopes, the same services cannot run unchanged inside a shared test transaction.

The implementation deliberately remains small:

- strict LIFO ownership;
- generated nested savepoints for callbacks;
- manual savepoint primitives for resource lifecycles;
- driver-specific identifier quoting;
- case-insensitive duplicate rejection;
- PostgreSQL aborted-transaction recovery through `ROLLBACK TO SAVEPOINT`;
- explicit failure/poisoning behavior rather than hidden retries.

### kaly-mago

PR: <https://github.com/lekoala/kaly-mago/pull/15>  
Evidence commit at report time: `5bf8277c88535093bd4e81a59c169a2dc6ed6315`

The PR adds the opt-in `FixtureScopeRule` analyzer plugin and diagnostic `kaly/fixture-scope`. A consumer configures expensive shared-fixture operations explicitly; the rule reports direct calls owned by PHPUnit `setUp()` or by a kaly-tests `Scope::Test` resource factory/release closure.

The implementation uses Mago's resolved method targets, full analyzed syntax tree, semantic receiver types, resolved names and class ancestry. Unsupported indirect or dynamic cases are documented false negatives rather than guessed.

Heavy World configures `WorldSeeder::seed` and carries a permanent analyzed probe in `static/fixture-scope-probe.php`. The probe is intentionally wrong and suppressed with `@mago-expect`; if the diagnostic stops firing there, the unfulfilled expectation fails `make analyze` because warnings are fatal in that gate.

### kaly-tests and kaly core

No upstream modification is currently justified.

The existing Worker/Test resource model expresses the lifecycle directly. Heavy World does not need a fixture framework, new hooks, a suite scope or SQL awareness in the runner. Parallel measurements do expose a scheduler-locality cost, but they do not yet justify a new public API: the correct design constraint is already visible in application-owned metrics.

## Correctness evidence

Commands run locally against PostgreSQL 14.25:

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
| A — rebuild per case | 50/50 passed | 23,854.8 ms | 8,256.2 ms | 57 | 95,874 | 322 | 66,633 |
| B — committed, unisolated | 12 failures | 1,011.9 ms | 472.5 ms | 1 | 1,682 | 321 | 1,313 |
| C — shared + savepoints | 50/50 passed | 811.9 ms | 431.3 ms | 1 | 1,682 | 322 | 1,508 |

Additional medians:

| Strategy | Seed SQL time | Test SQL time | Peak worker memory |
|---|---:|---:|---:|
| A | 15,779.6 ms | 68.1 ms | 4,194,304 bytes |
| B | 292.6 ms | 55.5 ms | 4,194,304 bytes |
| C | 287.1 ms | 50.0 ms | 4,194,304 bytes |

Interpretation:

- A versus C wall-time ratio: **29.4×**.
- A versus C child-CPU ratio: **19.1×**.
- A executes exactly **57×** the seed statements of C, matching world-build count.
- C adds 195 transaction statements over B in this suite. That is the visible cost of per-case savepoint isolation.
- B is not a valid faster alternative: it fails isolation-sensitive scenarios and has one fewer test statement because failed scenarios stop part-way.
- Wall medians for B/C vary by about 22–25% across only three iterations, but the structural counters are exact and the A/C difference is far larger than run noise.

## Scale probes

Source: `benchmarks/results/scale-c.json`. These are single-run strategy-C scale probes, not medians.

| Profile | World shape | Verdict | Runner time | Seed SQL | Seed SQL time | Test SQL time | Transaction SQL |
|---|---|---:|---:|---:|---:|---:|---:|
| standard | 30 categories, 500 products, 5 warehouses, 200 customers, 1,000 orders | 50/50 | 4,501.7 ms | 19,735 | 2,839.9 ms | 59.0 ms | 14,814 |
| heavy | 100 categories, 2,000 products, 10 warehouses, 1,000 customers, 5,000 orders | 50/50 | 25,959.0 ms | 113,110 | 17,009.4 ms | 119.6 ms | 86,564 |

The heavy profile is the important lifecycle result: after one expensive, explicitly owned build, the 50 shared-world scenarios still execute only 119.6 ms of test SQL. Rebuilding that world per case would multiply the 17-second seed cost by 57 case lifecycles and was not presented as a measured result.

## Parallelism and locality

Source: `benchmarks/results/benchmark-small-w4.json`, one comparative run with four workers.

| Strategy | Workers | Wall | Child CPU | World builds | Seed SQL | Worker case distribution |
|---|---:|---:|---:|---:|---:|---|
| A | 4 | 6,916.6 ms | 9,441.0 ms | 57 total | 95,874 | 13/12/13/12 |
| C | 4 | 914.2 ms | 1,668.2 ms | 4 total | 6,728 | 4/21/17/8 |

Interpretation:

- Parallelism is correct: each worker owns a separate schema, connection and outer transaction.
- Strategy A benefits in wall time because world construction is duplicated per case anyway.
- Strategy C does not benefit here: four workers duplicate a world whose inputs did not change, while the 50 cases are too cheap to amortize four seeds.
- The uneven distribution is expected from file/batch scheduling, not a correctness violation.
- This is evidence for documenting scheduler locality. It is not yet evidence for a new kaly-tests scope or scheduling API.

## Instrumentation boundaries

`SqlMetrics` counts application SQL observed through kaly-db and transaction statements at the `MeteredPdo` driver boundary. Schema creation/drop and PostgreSQL worker process management are outside seed/test SQL counts. Wall time and child CPU time are measured by `bin/benchmark.php`; peak memory is per-worker PHP peak memory and the benchmark keeps the maximum.

Transaction SQL counting is intentionally local to Heavy World. It is instrumentation, not a proposed kaly-db observer semantic.

## Remaining limitations

1. Local evidence uses PostgreSQL 14.25 because the Docker registry rate-limited the PostgreSQL 18 image pull during environment setup. `compose.yaml` still documents the intended disposable Docker path; Docker-specific evidence remains unverified in this environment.
2. Standard and heavy profiles are single-run scale probes, not repeated medians.
3. Strategy A on standard/heavy was not run end-to-end; extrapolating it would be arithmetic, not measurement, and is therefore not presented as a result.
4. The experiment uses temporary branch dependencies for kaly-db and kaly-mago until their PRs are merged and released.
5. The lifecycle analyzer intentionally does not follow indirect calls, dynamic scopes, argument unpacking or helper-mediated construction. Those are documented conservative false negatives.
6. No application cache is used, so these numbers do not measure cache masking; they isolate actual database work.

## Conclusion

The minimal upstream surface is sufficient:

- one explicit nested transaction owner in kaly-db;
- one opt-in static lifecycle rule in kaly-mago;
- no kaly-tests or kaly-core change.

The decisive result is not merely that strategy C is faster. It is that its cost shape matches the input-change frequency: one expensive world build per worker, cheap isolated cases, deterministic structural counters and no order-dependent correctness compromise.
