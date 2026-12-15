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
