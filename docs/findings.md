# Findings

This file is the concise cross-experiment index and the verified-conclusion knowledge base of the laboratory. Detailed protocol, raw artifacts and limitations live with each experiment.

## Conclusions index

Directly consumable verified conclusions. Before proposing a new measurement for one of these questions, check the conclusion, verify that your application satisfies the essential validity conditions, and read the linked report for evidence, limitations and the exact reproduction commands. A conclusion applies only inside its stated conditions; transposing it beyond them requires new evidence.

| Question | Verified conclusion | Essential validity condition | Evidence |
| --- | --- | --- | --- |
| Must fixtures be rebuilt before every test? | No — transaction-scoped sharing or committed-state restoration preserves isolation at a small fraction of the reconstruction cost | Controlled isolation perimeter; restoration equivalence verified by exhaustive comparison | [fixture-lifecycle](../experiments/fixture-lifecycle/README.md), [cross-process](../experiments/cross-process-isolation/README.md) |
| Should tests be parallelized systematically? | No — duplicating expensive fixture construction per worker can cancel the parallelism gain | High per-worker preparation cost relative to case cost | [parallelism section](#parallelism--initial-measured-evidence) |
| Is conditional (dirty-tracked) restoration worth it? | Workload-dependent — read-mostly suites benefit; mutation-heavy suites favor simple unconditional restoration | Mutation rate and false-positive contract measured for the suite | [cross-process](../experiments/cross-process-isolation/README.md) |
| Is PostgreSQL template-database cloning a cheap restoration mechanism? | Correct but 2.9×–3.5× the cost of schema-local restoration in the measured topology | Same-host single-database topology | [cross-process](../experiments/cross-process-isolation/README.md) |
| Is bounded TRUNCATE the fastest correct restoration? | Yes in the measured lifecycle, but only for quiescent writers or an external scheduler; otherwise use the lock-ordered DELETE variant | Writers quiesced during restoration; sequence contract explicit | [cross-process](../experiments/cross-process-isolation/README.md) |
| Should every service own a savepoint/scoped transaction? | No — use-case-owned transactions preserve the measured invariants with 60% less transaction control | No requirement for independent recovery of partially failed work inside an enclosing transaction (the exact measured boundary: catching an inner PostgreSQL error and continuing requires a savepoint, `25P02` otherwise) | [transaction-cost](../experiments/transaction-cost/README.md) |
| Is autocommit more economical than explicit transactions? | Not necessarily — grouped writes reduce commit cost and are faster at the measured import sizes; per-row resumability trades probes for duplicate avoidance | Committed independent operations | [transaction-cost](../experiments/transaction-cost/README.md) |
| Must a Doctrine flush be wrapped in an explicit transaction? | Not for atomicity alone — a single flush is already atomic, and the wrapper only adds a savepoint pair plus a longer transaction lifetime — a proxy for, not a direct measurement of, lock hold time | Writes exclusively deferred through the ORM unit of work | [doctrine-unit-of-work](../experiments/doctrine-unit-of-work/README.md) |
| Are nested transactional services harmless in Doctrine? | No — each nesting level multiplies savepoints, and intermediate flushes fragment the unit of work's writes | Same ORM version family (DBAL 4 unconditional savepoint nesting) | [doctrine-unit-of-work](../experiments/doctrine-unit-of-work/README.md) |
| Is a business exception before `flush()` harmless? | No — the EntityManager stays open and dirty; a later flush would silently write the abandoned work. Close it (the d5 boundary) or discard it | Pure unit-of-work style without an enclosing boundary | [doctrine-unit-of-work](../experiments/doctrine-unit-of-work/README.md) |
| Does a `CHECK` constraint protect against lost updates? | No — a read followed by an absolute-value write stays vulnerable when both writers compute the same final value; use conditional guarded writes | Concurrent writers on the same row | [doctrine-unit-of-work](../experiments/doctrine-unit-of-work/README.md) |
| How much of an E2E scenario is preparation rather than the behavior under test? | Even the cheapest browser variant spends 2–5× its execution time on preparation; full click-through navigation is the most expensive shape and removing it is the largest single saving, HTTP preparation the second, and restoration is a shared floor rather than a differentiator | Small server-rendered application, E4 restoration, medians of 5 | [e2e-preparation](../experiments/e2e-preparation/README.md) |
| Does a good parallelization speedup prove a good suite architecture? | No — the inefficient click-through suite showed better replicated speedups at 4 workers than the optimized suite (median 2.28 vs 1.54 over 3 independent repetitions) while remaining more expensive in absolute terms at every worker count; latency inflates speedups by inflating the baseline, fixture cost multiplies linearly with workers, and total CPU grows monotonically. Suite speedups are properties of one run and must be replicated across runs | Probe profile, 12 scenarios per cell, 3 repetitions of headline cells, independent world per worker, stock Playwright runner | [parallel-e2e](../experiments/parallel-e2e/README.md) |
| Does infrastructure latency merely scale all architectures equally? | No — latency amplifies round-trip-heavy shapes disproportionately: the N+1/constant-count wall-time ratio widened from 7.6× locally to 36–42× under a few milliseconds of added latency; batched loading stays in the constant-count sensitivity class (0.8–1.9× of q0) at every level | Comparative sensitivity, PostgreSQL wire over TCP loopback proxy; absolute values environment-dependent | [infra-sensitivity](../experiments/infra-sensitivity/README.md) |
| Is one SQL statement one network round trip? | No — a reused prepared statement costs ~3× less per execution under latency than a fresh prepare or simple-protocol query; protocol round trips must be measured, not derived from statement counts | PDO pgsql, measured through controlled-latency proxy | [infra-sensitivity](../experiments/infra-sensitivity/README.md) |
| Is a sequential scan always a defect? | No — the same aggregate SQL correctly scans through the index for a selective customer and sequentially for a customer holding 40% of the table; the forced index alternative costs more by the planner's own cost model. Structural contracts must name the access pattern and distribution, never ban sequential scans universally | PostgreSQL statistics analyzed; distribution validated | [query-plans](../experiments/query-plans/README.md) |
| Is any index sufficient for a selective paginated access pattern? | No — a partial index eliminates the plain sequential scan but leaves the expensive sort; contracts must check sort avoidance separately from scan type | Ordering supported by the index columns | [query-plans](../experiments/query-plans/README.md) |
| Can structural contracts detect inefficient reads that stay functionally correct? | Yes — growth classification (constant/linear/stepwise) plus repeated-read and duplicate-read diagnostics separate all measured variants while allowing legitimate batched loading; but exact-SQL shape aggregation is defeated by per-execution SQL annotations, and the recorder sees neither transaction control nor native PDO traffic | Parameter fingerprints enabled; no per-execution SQL comments; exemptions local, explicit and visible | [query-cost](../experiments/query-cost/README.md) |
| Do transaction-control counts prove atomicity? | No — autocommit writes are invisible to them (demonstrated by negative control); pair shape analysis with semantic review | Mixed immediate and deferred writes | [doctrine-unit-of-work](../experiments/doctrine-unit-of-work/README.md) |
| Does SQL-level observation measure the cost of a read architecture? | No — a redundant implementation memoized at scope level executes exactly the efficient query count (4 vs 104 logical demands at scale 100) and is indistinguishable from efficient code at the database; logical demand, memo conservation and warmth-dependent repetition are structural signals, and explicit reuse dominates memoization whenever restructuring is possible | Scoped memoization, read-only workload, correctness identity verified | [memoization-cost](../experiments/memoization-cost/README.md) |

| Does limiting a cache to a request or execution scope provide sufficient consistency guarantees? | Only with invalidation wired to both mutation and transaction boundaries — every committed-mutation scenario fails without invalidation (negative control), targeted and coarse invalidation still serve rolled-back transactional state after rollback or savepoint recovery, coarse invalidation destroys unaffected entries for the same correctness, invalidation must follow semantic data dependencies (alias read paths) rather than the keys of the writing method, and the Doctrine identity map shares exactly one behavior with a non-invalidated scoped cache: staleness toward external writes | PostgreSQL read-committed; scope owns its cache exclusively; correctness per scenario verified against uncached ground truth | [scoped-cache-correctness](../experiments/scoped-cache-correctness/README.md) |

| Does a dynamic DI container with metadata memoization approximate a compiled container? | Per fresh process the answer inverts: cold resolution is dominated by class loading (manual = 11 ms at 500 services, immune to every container strategy), PHP-DI compiled is *slower* than its dynamic mode per request without OPcache (8.9 ms to load a 327 kB artifact), and Symfony compiled stays ahead only because static elimination keeps its artifact small (79 kB); kaly-di's definition cost is assertion-mode-dependent (34.7 ms dev vs 1.3 ms prod at 500+1000 declarations), and PHP-DI 7 has no transient semantics at all — factory products are shared | Fresh independent PHP processes, PHP 8.4.15 static build without OPcache (pessimistic bound), synthetic width-5 tree graphs with 2N unused declarations; timings machine-local medians | [di-resolution-cost](../experiments/di-resolution-cost/README.md) |

| Do library-level optimizations transfer to application workloads? | Bounded by what the library does not control: kaly-di 0.8.0 eliminates 27% of all function calls process-wide (native reflection re-derivation eliminated entirely, identifier normalization -45%, instance location -44% in responsibility-based profiled call counts) yet the cold first lifecycle improves only ~15% in the dev configuration (39.2 to 33.1 ms at 500 services with 2N unused registrations, medians of 9 interleaved samples) while the warm lifecycle improves 20-30% once classes are loaded, and the production configuration shows no separation within measurement variability; disabling eager registration assertions displaces needed-class loading into first resolution, genuinely eliminates unused-class loading, and abandons unused-binding diagnostics entirely (probe-verified) | Same consumer code across pinned verified source trees, synthetic mixed graphs 50-500 (class-to-self bindings only), fresh PHP 8.4 processes with and without OPcache; profiles explain within-run attribution only (profiler overhead +36-75%) | [di-transfer](../experiments/di-transfer/README.md) |

| Does template compilation pay off? | Only as a statement about the OPcache environment: without OPcache warm-compiled Twig renders 2.7x faster than native includes (the compiler eliminates the 551-includes-per-render machinery), but with OPcache the same native render drops 15x and compiled Twig becomes 4x slower than it — OPcache rewrites what the comparison is; and plain PHP render functions loaded once per process beat every file-based or compiled strategy in every environment, because what compilation buys is loaded-once execution, not a better language; compiled caches also carry a correctness contract: a warm production cache serves stale templates after source mutation until recompilation | Fresh independent PHP processes with and without OPcache (docker php:8.4-cli, opcache.enable_cli), per-render output equivalence with varying data verified; synthetic escaping-only and presentation workloads | [template-cost](../experiments/template-cost/README.md) |


| Does explicit prepared-statement reuse pay off for repetitive writes? | Yes but it is one of three independent cost layers: inside the same transaction mode reuse halves repetitive-write cost (247 to 89 ms at 1000 rows explicit-tx direct) and transaction batching saves ~44-57% on its own, while grouped multi-row INSERT dominates everything under latency (~90x vs fresh-per-row) as a different failure contract; the existing abstraction re-prepares per operation by design; emulated prepares never reach the server and cost no less than native reuse; a reused statement survives rollback correctly but pins its backend connection (verified via pg_backend_pid); on the read side, once PostgreSQL switches to a generic plan a reused statement plans for the average case while serving the extreme — an index scan the custom planner never chose for the unselective parameter | PostgreSQL 18.7 INSERT-dominated import workload plus skewed-selectivity read probe, medians of 3 cycles, latency proxy per network flight; small direct cells show machine dispersion | [query-lifecycle](../experiments/query-lifecycle/README.md) |

| When does caching rendered output beat re-executing the rendering pipeline? | Measured cross-process with real PostgreSQL data: data access dominates the request (~24 ms SQL vs ~2 ms treatment + 0.3 ms optimized execution per 8-request run), so only the page cache wins clearly — it eliminates SQL almost entirely (16 to 2 queries at zero mutation, instrumented cost divided by five); a fragment cache saves the small treatment+execution costs but pays cache IO over five times larger at this fragment cost — net-negative even at zero mutation, strictly worse than the optimized uncached reference under correct invalidation, and executing more SQL than the uncached reference once mutations force rebuilds (24 vs 16 queries per run); file-include execution costs ~27x loaded-once render functions — execution quality first, again; coarse invalidation returns the page cache exactly to uncached cost at any nonzero mutation; without invalidation the cache verifiably serves stale fragments | Fresh child process per request, shared filesystem cache backend, committed PostgreSQL mutations, 100 products x 8 requests; IO timing ratio backend-dependent, counters backend-independent | [result-cache-cost](../experiments/result-cache-cost/README.md) |
How to consume this index: a question already studied here does not need a new benchmark — verify that the application respects the validity conditions instead. Produce a new experiment only when a significant uncertainty remains, and follow the same contract: comparable implementations, explicit invariants, negative controls, structural measurements, limitations and a reproduction command.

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

## Transaction cost — measured experiment

Source: [../experiments/transaction-cost/README.md](../experiments/transaction-cost/README.md), `benchmarks/results/transaction-cost.json` and `benchmarks/results/transaction-cost-correctness.json`.

On PostgreSQL 18.7, PHP 8.4.15, five cycles per cell:

- use-case-owned transactions preserve the measured order invariants while removing nested inventory savepoints: committed order-workload transaction-control statements fall by 60% on both Small and Standard;
- native single-statement atomicity does not reduce order-use-case transaction count further, but reduces order-workload application SQL by 20% by combining inventory writes with their required movement inserts;
- committed fixture construction shows the largest structural difference on Standard: 14,470 transaction-control statements for transactional services (T1), 8,470 for use-case ownership (T2) and 2,000 for selective native atomicity (T3), while seed SQL falls from 19,735 to 14,235 in T3;
- in the shared-world harness, T2/T3 business operations emit no transaction control because they participate in the ambient worker transaction; the harness case savepoint remains a separate isolation cost;
- savepoints remain necessary for one narrower contract: intentionally catching an inner PostgreSQL error and continuing in the same outer transaction. T1 recovers in the matrix; T2/T3 hit `25P02` as expected;
- concurrent oversubscription probes preserve stock correctness in every variant, and a lock probe observes a PostgreSQL `Lock`/`transactionid` wait followed by clean completion;
- for committed independent catalogue imports, grouped transactions are faster than individual autocommit at the measured 100/250-row sizes; the fastest mode is 50-row batches on Small and one transaction per cycle on Standard, batches of 10 are intermediate in cost and failure granularity, and idempotent resumability prevents duplicates but retries still probe every row.

No upstream Kaly API change is currently justified.

## Doctrine unit of work — measured experiment

Source: [../experiments/doctrine-unit-of-work/README.md](../experiments/doctrine-unit-of-work/README.md), `benchmarks/results/doctrine-uow-correctness.json` and `benchmarks/results/doctrine-uow-benchmark.json`.

On PostgreSQL 18.7, PHP 8.4.15, Doctrine ORM 3.8 / DBAL 4.6, committed environment, five cycles per variant:

- the full order workflow (place/cancel/place/pay) reaches the identical state digest under every corrective variant d1-d5: the variants are structurally different but semantically equivalent on success paths;
- a single flush is already atomic: the pure unit-of-work variant issues exactly `BEGIN`+`COMMIT` per two-line order, and a flush without changes opens no transaction at all;
- `wrapInTransaction()` around a single flush adds exactly one savepoint pair per order (DBAL 4 always nests with savepoints) for zero additional atomicity, and extends measured transaction lifetime by about 50-65% because the transaction spans business reads rather than only the flush;
- nested transactional services multiply the cost to five savepoint pairs and double the application statement count (22 vs 11) per order, because each nested automatic flush writes the pending unit of work in pieces;
- the operational hazard of the pure unit of work is memory, not atomicity: a business exception before the flush leaves the EntityManager open and dirty, and a later flush would silently write the abandoned work;
- the experimental d5 boundary (automatic flush plus close-on-error, no SQL transaction) closes that hazard while keeping the minimal d1 control shape, at the price of requiring a fresh EntityManager for recovery;
- mixed immediate conditional writes without an enclosing transaction (negative control d6) show the same control shape as d1 while leaking stock on failure: control-statement counts cannot detect autocommit writes;
- naive unit-of-work read-modify-write stock reservation demonstrably loses concurrent updates even with PostgreSQL's `reserved <= on_hand` check constraint, because both writers compute the same final value; conditional guarded writes account for every unit.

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
