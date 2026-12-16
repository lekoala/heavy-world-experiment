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


## Cross-process isolation — measured experiment

Source: [../experiments/cross-process-isolation/README.md](../experiments/cross-process-isolation/README.md) and `benchmarks/results/cross-process-http-matrix.json`.

On PostgreSQL 18.7, PHP 8.4.15, small profile, one server process and 12 scenarios per cell (three iterations):

- schema-local reference-table restoration cost 0.556-0.651 s per cell versus 5.18-5.63 s for service reconstruction, making restoration 8.4×-9.6× cheaper at the lifecycle mechanism level;
- total cell wall compresses that difference because initialization, HTTP execution and orchestration are included: E2 total wall was 36%-41% of E1;
- PostgreSQL template-database cloning was correct but its restoration time was 2.9×-3.5× the schema-local `INSERT ... SELECT` restoration time in this topology;
- E4 dirty checks plus actual restoration cost 21% of E2 restoration time at 0% mutations, 44% at 25%, 63% at 50%, 85% at 75% and 87% at 100%;
- full cell-wall benefit is smaller after fixed setup costs and showed visible machine dispersion, so structural timers and counters are the stronger evidence;
- mutation-heavy suites therefore favor simple unconditional restoration or gain little from dirty tracking, while read-mostly suites benefit from skipping restoration;
- the unisolated committed world remained the fastest invalid control and reproducibly contaminated the following scenario.

The appropriate lifecycle is workload-dependent: unconditional SQL restoration is the simple default when mutation is frequent; dirty-only restoration is useful when many consecutive scenarios are read-only and its false-positive/negative contract is acceptable.

The P0 restoration consolidation adds mechanism-level evidence:

- removing repeated runtime content verification reduced SQL count by 10 statements per restoration and sharply reduced database-side rows read; its direct wall-time saving was small to moderate (about 5.8 ms on Small, 19.7 ms on Standard and 46.6 ms on the reduced-cycle Heavy probe when comparing R3 with R4);
- bounded multi-table `TRUNCATE` was the largest scaling-dependent restoration win: median preparation fell from 287 ms (R0) to 169 ms (R3) on Standard and from 2277 ms to 795 ms on the reduced-cycle Heavy probe; R4 reached 149 ms on Standard and 748 ms on Heavy by also removing repeated runtime verification;
- dirty/coordination trigger removal (R1) did not demonstrate a consistent restoration-time saving and loses active-writer coordination and marker semantics;
- ordinary DML triggers now run BEFORE statements to avoid the reproduced row-lock/advisory-lock inversion; conditional dirty-marker upserts can still serialize concurrent first writers on the marker row;
- the targeted R4 control reproduced the remaining TRUNCATE/new-writer inversion as exactly one PostgreSQL `40P01` deadlock: the writer held granted `RowExclusiveLock` while waiting for the shared advisory lock, and TRUNCATE then needed conflicting `AccessExclusiveLock`;
- `setval()` is confirmed nontransactional, while `ALTER SEQUENCE ... RESTART` is transactional. The final contract restores next-value behavior transactionally and deliberately does not restore exact internal `(last_value, is_called)` catalog state.

P0 recommendation: use R4 for the controlled single-worker high-performance lifecycle only when writers are quiescent or an external scheduler prevents overlap; use R3 under the same precondition when continuous post-restoration verification is worth its cost; use R2 when writers may overlap restoration; keep R0 as the conservative reference/default. No upstream API change is justified.

## Query cost and query plans

No comparative conclusion is published yet for these axes. They are permanent experiment directions, not evidence-free claims.
