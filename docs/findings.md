# Findings

This file is the concise cross-experiment index. Detailed protocol, raw artifacts and limitations live with each experiment.

## Fixture lifecycle — first measured experiment

Source: [../experiments/fixture-lifecycle/README.md](../experiments/fixture-lifecycle/README.md) and `benchmarks/results/matrix-small-w1.json`.

On PostgreSQL 18.7, PHP 8.4.15, small profile and one worker:

- rebuilding the reference world per case passed 50/50 scenarios but required 57 world constructions and 95,874 seed SQL statements;
- sharing the world in a worker-owned transaction with per-case savepoints passed 50/50 scenarios with 1 world construction and 1,682 seed SQL statements;
- the measured wall-time ratio was **36.1×** and the child-CPU ratio **21.9×** in favor of the shared transactional lifecycle;
- per-case savepoint isolation added exactly 195 transaction-control statements compared with the invalid committed shared world in this suite;
- the committed unisolated world was retained as negative evidence and reproducibly failed 12 scenarios.

The decisive result is structural rather than only temporal: execution frequency matches input-change frequency without changing business services, business invariants or database semantics.

## Parallelism — initial measured evidence

Source: `benchmarks/results/benchmark-small-w4.json`.

With four workers, strategy C remained correct but did not become faster in this small suite: every worker built its own reference world, so total seed SQL multiplied by four while the 50 cases were too cheap to amortize that work. Parallelism is correct because schemas and connections are independent; it is not automatically beneficial.

## Transaction cost — initial measured evidence

The shared transactional strategy makes its isolation cost visible in transaction-control SQL rather than hiding it in fixture reconstruction. For the small single-worker matrix, strategy C executed 1,508 transaction statements versus 1,313 for the invalid committed-world counterexample. The difference is the measured cost of correct per-case isolation in this suite.

## Query cost and query plans

No comparative conclusion is published yet for these axes. They are permanent experiment directions, not evidence-free claims.
