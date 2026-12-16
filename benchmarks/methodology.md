# Benchmark methodology

Heavy World benchmarks are evidence about lifecycle and transaction structure, not generic performance claims. A result is publishable only when its protocol, raw artifact and limits are preserved together.

## Protocol rules

Every compared strategy in one experiment must use the same:

- business scenarios and invariants;
- reference-world profile and deterministic input data;
- dependency revisions recorded in `composer.lock`;
- PHP version and runtime configuration;
- PostgreSQL version and service topology;
- worker count and scheduling mode;
- SQL instrumentation.

No strategy may be artificially optimized or simplified to improve its position. Strategy B is retained as negative evidence because it violates isolation; its failures are part of the result, not noise to hide.

## Metrics

Structural counts are the primary evidence:

- world constructions;
- seed SQL statement count;
- test SQL statement count;
- transaction-control SQL statement count;
- connection/worker count;
- failed test count.

Timings are secondary and environment-dependent:

- seed and test SQL duration;
- wall time;
- child CPU time;
- peak per-worker PHP memory.

Final comparative conclusions require repeated runs and report medians plus dispersion. Single-run scale or concurrency probes must be labelled as probes. Arithmetic extrapolations may explain a hypothesis but must not be presented as measured results.

## Instrumentation boundaries

Application SQL is counted through the kaly-db observer path. Transaction-control SQL is counted at the local `MeteredPdo` driver boundary. Schema creation/drop, Composer startup, test-runner discovery and PostgreSQL worker process management are outside seed/test SQL counts.

Direct native PDO calls that bypass the observed application connection are not application-query evidence unless an experiment explicitly instruments them.

## CI policy

CI should enforce structural invariants, such as expected world-build counts and deterministic statement counts, rather than wall-time thresholds. Timing output is useful diagnostics, but machine speed must not decide correctness.

## Artifact policy

Raw JSON artifacts in `benchmarks/results/` are the source of truth. Reports may summarize them, but must identify the artifact, profile, worker count, dependency state, database version and whether each figure is a median, a single run or an extrapolation.

## Cross-process isolation matrix

The cross-process matrix uses a fixed scenario shape for every mutation ratio: three read-only application HTTP requests, with mutating scenarios adding one order-creation request. Ratios are exact because the scenario count is divisible by four. HTTP-level and browser-level artifacts are separate so browser startup and interaction cost cannot obscure database lifecycle cost.

The primary structural counters are world builds, actual restorations, skipped restorations, dirty checks, application HTTP requests, SQL statements and transaction-control statements. Timings include initial construction, snapshot creation, restoration, dirty checks, mutation-tracking overhead, HTTP execution, browser startup/context/interactions, wall time and child-process CPU time where available. Matrix-cell wall time includes world initialization, server startup, measured scenarios and cleanup; scenario-only wall time is recorded separately. Published comparisons use repeated cells and medians, with dispersion retained in raw artifacts.

The SQL assertion gate validates deterministic counters only. It intentionally does not impose wall-time thresholds.


## Transaction-cost matrix (P1)

The transaction-cost matrix compares T1/T2/T3 order workflows and T4 catalogue-import workflows in two environments: shared-world transactional isolation and committed database state. Each measured cell builds a fresh service-seeded schema in the same profile; order variants use identical operation counts, line shapes, cancellation/payment alternation and cycle counts. Import modes use identical row counts and unique deterministic keyspaces per cycle. Batch modes measure both 10-row and 50-row groups because batch size controls the trade-off between commit scope and failure granularity.

Application SQL excludes transaction-control statements. Transaction-control statements are categorized at the driver boundary and attributed to fixture construction, test isolation, top-level business operations or nested operation paths. Explicit transaction duration is measured from `BEGIN` to `COMMIT`/`ROLLBACK` and includes business work; it is not a pure commit-cost measurement. Case-savepoint open/close cost is reported separately from business workload cost. PHP CPU covers the benchmark process only.

Variant and import-mode execution order is deterministically rotated across profile/environment cells and each cell records `executionIndex`. This reduces fixed-order cache bias but does not turn timings into portable constants. Structural assertions validate expected control categories, deterministic counts, equivalent resulting states and idempotent retry behavior rather than timing thresholds.

## Restoration variant matrix (P0)

The R0-R4 restoration matrix measures one committed business-order mutation followed by unconditional restoration. This isolates restoration mechanics rather than varying mutation probability. Variants alternate forward/reverse order by cycle to reduce systematic ordering bias; setup and cleanup are recorded separately from measured cycles.

Primary structural counters are application SQL statements, transaction-control statements, restoration duration, mutation duration and approximate PostgreSQL table-statistic deltas. Sequence restoration uses the declared next-value contract (`ALTER SEQUENCE ... RESTART`) rather than exact internal catalog-state comparison. `pg_stat_user_tables` counters are database statistics snapshots, not wire-protocol round trips, and they do not cover sequence or advisory-lock work. DELETE versus TRUNCATE differences are validated structurally (`rows_deleted` positive versus zero) in addition to elapsed time.

The variant benchmark does not introduce arbitrary wall-time thresholds. Its assertion gate checks deterministic statement counts, transaction-control shape and DELETE/TRUNCATE structure. Small and Standard are the reproducible comparison profiles; Heavy evidence, when present, is a reduced-cycle scaling probe rather than a portable timing constant.
