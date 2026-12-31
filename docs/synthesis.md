# The Cost of Work You Didn't Need to Do

*A cross-phase synthesis of Heavy World, written for application developers.*

This document is not another benchmark report. It is an attempt to extract the architectural lessons that repeat across the experiments, while keeping those lessons attached to the evidence that supports — or limits — them.

The original draft proposed **lifetime alignment** as the unifying principle. The evidence supports that idea strongly, but not completely. A more accurate formulation is:

> **Boundary alignment:** align the lifetime, scope, granularity, ownership and placement of each mechanism with the result required, the validity of its inputs, the needs of its consumer and the guarantee it must provide.

Lifetime is one dimension of that alignment. It does not explain every result by itself. Row multiplication, consumer-specific representation, cache correctness and lock interference also depend on granularity, consumer contract and coordination scope.

The synthesis therefore treats the different “taxes” as manifestations of misaligned boundaries, not as a perfectly disjoint classification.

## 1. What Heavy World demonstrates

Heavy World repeatedly compared implementations that produced equivalent results, then asked what work each implementation actually performed. The strongest conclusions are structural:

- fixture isolation does not require fixture reconstruction: one shared transactional world replaced 57 reconstructions in the measured suite while preserving all 50 scenarios;
- nested transaction ownership can multiply control statements without adding atomicity; use-case ownership removed 60% of transaction-control statements in the measured order workload;
- efficient SQL at the database does not prove efficient application demand: memoization executed only four SQL statements for 104 logical demands, while explicit restructuring needed only four demands in the first place;
- cache lifetime is not cache validity: correct mutation and rollback behavior required invalidation wired to semantic dependencies and transaction boundaries;
- persistent runtimes separate application lifetime from connection lifetime; in the small connection-bound probe, connection reuse captured nearly all measured SQL-touching latency reduction even when the application graph was rebuilt;
- persistence without lifecycle isolation is incorrect, not merely risky: identity, callbacks, static state, cached fragments and transactions verifiably crossed requests;
- shared-nothing reconstruction is not pure waste: it is also the recurring price of temporal isolation, so persistent runtimes must replace that discarded guarantee explicitly rather than merely claiming the saving;
- asynchronous database access does not make database work faster; it allows more independent database work to proceed without multiplying PHP processes, and only while the database has capacity for the additional fan-out;
- a generalist framework does not need to expose an asynchronous programming model for Fiber-native database I/O to survive: identical Kaly business code ran across blocking and Fiber-backed adapters, while the static control separated real framework dispatch cost from the much larger repeated-application-boot cost;
- **Native I/O reduces serving overhead, not blocking application time.** The native `Io\Poll` adapter lowers CPU/memory cost for simple persistent serving, but synchronous PDO still occupies the only application executor during database work;
- **Concurrency is paid for somewhere: workers, processes, database connections or suspension machinery.** Blocking worker pools buy overlap with process/memory ownership, while Fiber-native drivers buy it with backend fan-out and suspension machinery; neither removes the underlying database cost;
- **The cheapest HTTP adapter is not necessarily the cheapest production server.** The 408-line prototype is a measured cost floor, while protocol correctness, backpressure, timeouts, streaming, TLS, supervision and failure behavior remain part of the production server price;
- efficient waiting is a cost transfer rather than free capacity: epoll flattens idle scanning, but persistent watcher registration and removal become explicit costs, and short connection generations can reverse the result;
- an individually efficient transaction can reduce coordinated throughput when it holds a contended row lock while performing independent work;
- one SQL statement is not inherently cheaper than several: independent to-many joins transferred 3,000 rows where grouped loading transferred 1,400 rows for the same canonical result, increasing logical payload volume;
- for summary-shaped reads, the largest win came from not materializing detail that the consumer did not need, not merely from loading that detail more efficiently;
- analyzer-clean consumption is not proof that a semantic guarantee was established or preserved: precise PHPDoc can document an assumption while runtime defects propagate;
- observation itself is a boundary decision: detailed instrumentation can preserve workload ranking while materially changing measured cost ratios.
- a repository revision is not an artifact-validity contract: correct scoped reference-world reuse performed 8 constructions instead of 20 without stale reuse, while incomplete scoping looked faster only by accepting stale state;
- artifact usability, selected invariant compliance and construction-input freshness are distinct: a stale artifact can pass its business smoke scenario while failing canonical freshness.

These results do not establish universal timing ratios. They establish mechanisms. Timings are local measurements; the structural counters, correctness proofs and validity conditions are the portable evidence.

## 2. The first optimization question

Before asking whether an operation can be made faster, ask:

1. **What result is required?**
2. **What guarantees are required?**
3. **What work is required to provide exactly those?**

This ordering is the most important methodological lesson of Heavy World. A comparison is meaningful only when the compared implementations preserve the same observable result and the guarantees that matter. Otherwise a faster implementation may simply be doing less than required.

The repository therefore uses different kinds of equivalence evidence:

| Comparison | Equivalence evidence |
| --- | --- |
| Fixture/restoration lifecycle | exhaustive mutable-table comparison, sequence contract, stock invariants and negative controls |
| Doctrine unit of work | identical final-state digest across corrective variants |
| Runtime persistence | same application responses plus A/B/C/D/E cross-request isolation probes |
| Coordination | externally verified order/line/movement quantities, references and stock invariants |
| Representation | canonical digest equality plus cardinality and aggregate facts checked outside the measured read |
| Template rendering | output equality per render seed for the compared rendering structures |

This discipline explains why negative results are valuable. A committed shared world, a non-invalidated cache, a persistent worker without cleanup and a mixed autocommit failure path are not failed benchmarks; they are controls that reveal which guarantee disappeared.

**Practical rule:** if two implementations do not provide the same result and guarantees, do not compare their speed. First make the difference in guarantees explicit.

A second rule follows:

> **A mechanism is correct only relative to the guarantees it claims and the boundary within which those guarantees hold.**

A transaction, cache, persistent worker or restoration mechanism can be correct inside its intended perimeter and incorrect when that perimeter is silently widened. Conversely, work cannot be classified as avoidable until the guarantees that make it necessary have been defined. Guarantee scope is therefore not an implementation detail: it is part of the result being compared.

## 3. Boundary alignment as the unifying principle

### 3.1 Lifetime alignment is real

The experiments provide repeated evidence that cost appears when lifetimes are mismatched:

- a fixture world is destroyed and reconstructed even though its defining inputs have not changed;
- configuration and dependency graphs are reconstructed even though their definitions are stable;
- a PostgreSQL connection is closed even though the process could safely reuse it;
- a cache entry is reused after the data or transaction state that made it valid has changed;
- a transaction remains open beyond the invariant it protects;
- Doctrine identity-map entries remain reachable after the read result has been released.

These are not the same mechanism, but they share a shape: work or state lives for the wrong duration relative to its validity or usefulness.

### 3.2 Lifetime is not sufficient

Other costs are better described as granularity or contract mismatches:

- N+1 reading repeats a cheap operation at item granularity when the consumer needs a collection;
- independent to-many joins multiply rows because relational row shape does not match the aggregate business shape;
- item-level template partials repeat isolation machinery when the template boundary does not correspond to an independent responsibility;
- view-unaware reads materialize detail when the consumer only requested a summary;
- lock-scoped work interferes with other operations even when the work itself is useful and correctly implemented.

The common principle is therefore broader than time:

| Boundary | Align it with | Typical mismatch | Practical consequence |
| --- | --- | --- | --- |
| Lifetime | validity of inputs and usefulness of result | destroy too early, retain too long | reconstruction, stale reuse, memory retention |
| Granularity | unit of demand or responsibility | operations at item granularity for collection-level demand | N+1, repeated scopes, excessive round trips |
| Guarantee scope | invariant actually protected | transaction or lock around unrelated work | interference, savepoints, longer failure/blast radius |
| Consumer contract | information the consumer actually needs | rich entity graph for a summary | transferred rows, payload, hydration, transformation |
| Ownership | component able to release or invalidate state | hidden shared ownership | leaks, unsafe reuse, impossible reset |
| Placement | lifecycle point where cost naturally belongs | discovery/validation repeated in hot path | repeated initialization, distorted request latency |
| Consistency boundary | mutation and transaction visibility | key-based invalidation that misses aliases or rollback | stale reads, false correctness |

A useful architectural review is therefore not only “how long does this live?” but also “which boundary does this mechanism assume, and is that the boundary the business operation actually needs?”

## 4. Taxonomy review

The draft taxonomy is useful as a map of symptoms, but the repository does not support it as a set of independent categories.

### Lifecycle and runtime

These should not remain separate root categories. Runtime persistence is lifecycle alignment at process/request scale. The runtime experiments make this especially clear because application lifetime and connection lifetime are separable.

Keep **runtime shift** as a phase name, but classify its mechanism under lifetime and placement.

### Volume and repetition

These should remain distinct but adjacent:

- **volume/amplification**: how much work one logical operation generates;
- **repetition/reuse**: whether the same work is performed again while a previous result remains valid.

Batching primarily addresses volume by changing how demand is grouped. Memoization primarily addresses repetition, but it can also conceal demand that should have been restructured.

### Retention

Retention does not deserve a separate tax. It is a lifetime/ownership mismatch that creates memory occupation, cleanup obligations and sometimes correctness hazards. It should remain visible as a cross-cutting consequence.

### Coordination

Coordination does not fit a narrow definition of avoidable work. Waiting is not additional work performed by the waiting operation; it is interference imposed on other operations. Heavy World therefore needs a broader system-cost model:

- **execution work** — CPU, SQL, IO and object construction performed by the operation;
- **occupancy** — memory, connections, workers and other resources held;
- **interference** — progress prevented in other operations;
- **coordination cost** — retries, deadlocks, lock management and duplicated attempts;
- **displaced cost** — work moved to build time, startup, background workers or the database;
- **guarantee cost** — work or complexity required to preserve correctness.

The coordination tax is principally interference plus repeated coordination work, not merely unnecessary execution.

### Transfer to real applications

Transfer is a validation dimension, not a category of cost. The DI and template experiments show why: a library optimization can be real in profiles yet small in application time because class loading, consumer granularity or data access dominates. Every laboratory conclusion needs a transfer check before becoming an application recommendation.

### Verdict on the unifying principle

**Lifetime alignment is genuinely supported, but boundary alignment is the better unifying principle.** It includes lifetime while also covering granularity, consumer contract, ownership, guarantee scope and placement.

## 5. Eliminate, reduce, reuse, displace — or merely conceal

The experiments support a taxonomy of architectural responses that is more actionable than a taxonomy of taxes.

| Response family | What changes | Examples in Heavy World | Main obligation |
| --- | --- | --- | --- |
| Eliminate unnecessary work | the operation no longer exists | dedicated summary projection; removal of redundant namespace derivation | prove the result is unchanged |
| Reduce operation count | fewer operations for the same demand | grouped queries; grouped writes; batching; list-level partials | preserve latency, memory and failure granularity |
| Substitute mechanism | same guarantee through another mechanism | fixture restoration instead of reconstruction; savepoint isolation | prove equivalent initial state and failure behavior |
| Reuse within validity | same result used again while valid | stable definitions, template locator cache, prepared statements | define invalidation and ownership |
| Amortize stable initialization | repeated initialization spread over many executions | persistent application graph, reused connection | explicit reset and retirement when unsafe |
| Displace work | work moves to another boundary | compiled containers, eager-validation policy, lazy construction of used capabilities | measure total lifecycle cost, not only request/boot time |
| Reduce interference | shorter or narrower coordination scope | moving independent work outside row locks | preserve invariant coverage exactly |
| Release ownership | state becomes unreachable or reset | entity-manager reset, rollback, explicit request context | know who owns cleanup and what failure means |
| Relax a guarantee deliberately | work disappears because diagnosis/consistency is no longer required | disabling eager DI diagnostics | state the lost guarantee explicitly; never hide it |
| Conceal demand | repeated demand remains but origin execution is bypassed | memoization or cache hit on redundant calls | count logical demand as well as origin execution |

This table is a practical checklist. When an optimization appears successful, classify what happened. If the answer is “conceal” or “displace”, the work may still exist elsewhere. The Kaly deferred-construction probe supplies the compact form: **deferred work is not eliminated work; laziness pays only when the work can remain undone.** A lazy capability that is actually used can cost more than eager construction because the original work remains and the indirection is added.

## 6. Practical playbooks

These playbooks are transfer guides, not universal prescriptions. Use them to decide what to measure and which guarantee to make explicit in your own application; the linked evidence defines the conditions under which each response was demonstrated.

### 6.1 Test fixtures and application state

**Symptoms**

- tests spend more time preparing state than exercising behavior;
- every test constructs the same fixture world;
- parallel workers duplicate expensive setup;
- browser scenarios navigate through unrelated UI merely to prepare state.

**Measure first**

- world constructions, fixture SQL, restoration count and dirty-check count;
- preparation versus behavior time per scenario;
- correctness under isolation-sensitive and mutation-heavy workloads.

**Likely responses**

- rebuild once per worker and isolate cases with a transaction/savepoint when that boundary is valid;
- restore committed reference state when independent processes require committed visibility;
- use conditional restoration only when the mutation rate justifies its checks and its false-positive contract is accepted;
- prefer simpler unconditional restoration in mutation-heavy suites;
- treat TRUNCATE-based restoration as a controlled scheduler-dependent mechanism, not a universal default.

**Guarantees to preserve**

- equivalent initial mutable state;
- sequence next-value behavior required by the suite;
- no contamination across scenarios;
- explicit behavior when restoration or writer coordination fails.

**Evidence:** [fixture lifecycle](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/fixture-lifecycle/README.md), [cross-process isolation](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/cross-process-isolation/README.md), [`matrix-small-w1.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/matrix-small-w1.json), [`cross-process-http-matrix.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/cross-process-http-matrix.json).

### 6.2 Transactions, unit of work and invariants

**Symptoms**

- nested services each open transaction scopes;
- savepoints multiply without a recovery requirement;
- a single ORM flush is wrapped in another transaction “for safety”;
- retries or partial failure behavior is implicit.

**Measure first**

- `BEGIN`/`COMMIT`/`ROLLBACK`/savepoint counts;
- application SQL versus transaction-control SQL;
- transaction lifetime, while remembering that it is a proxy rather than direct lock-time evidence;
- semantic failure behavior, not only control counts.

**Likely responses**

- make the public use case own the transaction;
- let nested participants join it unless independent recovery is required;
- use native single-statement atomicity only for operations proven to be one atomic statement;
- use guarded conditional writes for read-modify-write invariants;
- if catching an inner PostgreSQL error and continuing is part of the contract, a savepoint is not optional.

**Guarantees to preserve**

- atomicity of the business operation;
- no silent partial writes after exceptions;
- correct behavior under concurrent writers;
- no dirty unit-of-work reuse after a business failure.

**Evidence:** [transaction cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/transaction-cost/README.md), [Doctrine unit of work](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/doctrine-unit-of-work/README.md), [`transaction-cost.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/transaction-cost.json), [`doctrine-uow-correctness.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/doctrine-uow-correctness.json).

### 6.3 SQL demand, latency and query shape

**Symptoms**

- correct pages execute tens or hundreds of similar queries;
- query count grows with rows, users or items;
- latency-sensitive environments amplify read cost;
- indexes exist but ordering or access shape remains wrong.

**Measure first**

- logical demand, not only executed SQL;
- statement count and growth classification (constant/linear/stepwise);
- repeated and duplicate reads;
- network round trips and prepared-statement reuse where latency matters;
- planner access shape and sort behavior under realistic distributions.

**Likely responses**

- restructure the read so repeated information is passed explicitly rather than requeried;
- batch when the consumer genuinely needs a collection;
- reuse prepared statements for repetitive executions when the failure and connection-pinning contract is acceptable;
- do not ban sequential scans universally; write access-pattern contracts tied to selectivity and ordering.

**Guarantees to preserve**

- same business result;
- legitimate batching exemptions;
- no hidden per-execution SQL annotation defeating aggregation;
- correct behavior for skewed parameters and generic plans.

**Evidence:** [query cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/query-cost/README.md), [query plans](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/query-plans/README.md), [infrastructure sensitivity](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/infra-sensitivity/README.md), [query lifecycle](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/query-lifecycle/README.md), [`infra-sensitivity.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/infra-sensitivity.json).

### 6.4 Read representation and projections

**Symptoms**

- a page hydrates rich entities but renders only a few aggregate values;
- a single join appears efficient because it has one statement;
- JSON aggregation reduces rows but produces large nested documents;
- memory remains high after a read result is no longer used.

**Measure first**

- rows, column values and logical payload volume separately from statement count;
- materialized business objects and transformation work;
- memory before/after read, after release and after reset;
- canonical equality outside the measured path.

**Likely responses**

- evaluate grouped loading when independent to-many joins would multiply rows;
- evaluate constructor/projection reads for flat row-oriented consumers, while measuring the complete projection path rather than assuming DTO allocation is the only cost;
- evaluate view-specific projections for summary-shaped reads;
- keep entity graphs where behavior, mutation or detail traversal justifies them;
- reset or clear the entity manager explicitly when identity-map retention would cross a lifecycle boundary.

**Guarantees to preserve**

- identical canonical result;
- explicit handling of missing/duplicate detail rows;
- no weakening of business invariants to create convenient fixture data;
- no false equivalence between logical payload proxies and network bytes.

**Evidence:** [representation tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/representation-tax/README.md), [`representation-tax.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/representation-tax.json).

### 6.5 Caching, memoization and reuse

**Symptoms**

- a high cache hit rate coexists with inefficient underlying demand;
- invalidation is key-based while reads use aliases or derived queries;
- rollback or external mutation behavior is undefined;
- fragment cache IO costs more than the work it avoids.

**Measure first**

- logical demands before cache, origin executions after cache;
- mutation/rollback/savepoint correctness against uncached ground truth;
- cache IO and invalidation cost;
- mutation rate and blast radius of coarse invalidation.

**Likely responses**

- restructure repeated access before caching it;
- cache only data whose validity boundary is explicit;
- wire invalidation to semantic data dependencies and transaction outcomes;
- compare a cache against the optimized uncached implementation, not only against the naive one;
- consider page-level and fragment-level caching as different economic mechanisms.

**Guarantees to preserve**

- read-your-writes inside the promised scope;
- no committed rollback state;
- explicit freshness limitation toward external writes;
- no silent cross-scope sharing.

**Evidence:** [memoization cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/memoization-cost/README.md), [scoped cache correctness](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/scoped-cache-correctness/README.md), [result cache cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/result-cache-cost/README.md).

### 6.6 Persistent runtimes and resource ownership

**Symptoms**

- every request rebuilds the same object graph;
- PostgreSQL connection setup dominates simple requests;
- a persistent worker is fast only because request state leaks;
- reset exists but its failure behavior is untested.

**Measure first**

- application constructions, service resets and connection establishments;
- backend identity, not only connection objects in PHP;
- reset completeness and reset-failure replacement;
- throughput under continuous load, not only sequential warm requests;
- how often a supposedly conditional capability is actually used, separating boot cost from request-handling cost;
- memory/RSS after release and after reset.

**Likely responses**

- reuse resources at their natural ownership level: application graph and connection are separable;
- consider persistent PDO or connection pooling only after understanding per-worker scope and session-state obligations (PgBouncer itself remains unmeasured in Heavy World);
- use explicit per-request context where practical rather than relying on broad reset;
- make failed reset non-reusable and verify real supervisor replacement;
- compare persistence under workloads with actual SQL or transaction cost, not only minimal requests;
- reserve lazy construction for capabilities that often remain unused; keep boot-critical recovery capabilities eager even when rarely exercised;
- express database fan-out either as workers/replicas or as a bounded asynchronous pool, then count memory/process ownership and PostgreSQL backends in the same budget.

**Separate three runtime decisions**

Do not collapse runtime selection into “sync versus async”. These choices are independent:

| decision | shared-nothing default | persistent/concurrent alternative | replacement obligation |
| --- | --- | --- | --- |
| application-state lifetime | rebuild ordinary state per request | retain object graphs/workers across requests | explicit cleanup, dependency lifecycle audit, reset/retirement and supervision |
| I/O behavior | blocking calls occupy the worker | suspend a Fiber during waits | correct cancellation, timeout, pool and interleaving semantics |
| in-process concurrency | one request per PHP context | interleave several requests in one process | shared-state isolation and ownership discipline across interleavings |

This separation matters because a developer can want asynchronous fan-out inside one request — several independent API or database calls composed before response — without adopting a persistent multi-request server. Heavy World has measured worker/pool fan-out economics, not that narrower composition; treat it as a design hypothesis requiring its own evidence.

The real-workload evidence also preserves the reverse trade-off. Bootgly 4w+PDO reached about 79% of Kinetis throughput at c64 with four PostgreSQL backends instead of 32 and a better p95 in that cell, while the Fiber-native arms completed more work at lower median total CPU cost and with one PHP process. The economic question is therefore not whether persistence or asynchrony is “modern”; it is which recurring cost buys which guarantee and resource shape.

**Guarantees to preserve**

- no identity, authorization, callback, static-state or transaction leakage;
- rollback of interrupted transactions;
- explicit behavior after cleanup failure;
- no false claim that persistent PHP state is shared across FPM workers.

**Evidence:** [runtime shift](runtime-shift.md), [`runtime-shift-matrix.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-matrix.json), [`runtime-shift-strategies.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-strategies.json), [`runtime-shift-persistent-pdo.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-persistent-pdo.json).

### 6.7 Coordination and throughput

**Symptoms**

- each operation is fast in isolation but system throughput collapses under concurrency;
- deadlock retries “work” while capacity does not recover;
- critical sections contain logging, external calls or unrelated computation;
- p95/p99 rise faster than mean latency.

**Measure first**

- successful business-operation goodput, not HTTP completion alone;
- attempt count, retry count and repeated work after the first attempt;
- transaction duration and critical SQL duration;
- distributions of contention: uniform, popular and hot rows.

**Likely responses**

- move work that does not depend on the invariant outside the lock/transaction boundary;
- make lock ordering explicit and measure whether deterministic ordering improves the actual collision/retry economics;
- treat retries as a policy with backoff, budget and admission-control implications;
- evaluate hot-row serialization or contention avoidance as hypotheses requiring measurement, not as automatic fixes.

**Guarantees to preserve**

- exact invariant coverage;
- no oversubscription or lost updates;
- externally verified business state after concurrent execution;
- no confusion between a synchronized finite batch and open-loop steady-state capacity.

**Evidence:** [coordination tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/coordination-tax/README.md), [`coordination-tax.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/coordination-tax.json).

### 6.8 Abstractions, frameworks and granularity

**Symptoms**

- a framework optimization is visible in profiles but invisible in application time;
- a small API convenience repeatedly creates expensive scopes;
- compilation helps in one environment and hurts in another;
- an abstraction removes work by removing a diagnostic or guarantee.

**Measure first**

- structural calls/allocation scopes, not only elapsed time;
- cold and warm lifecycle separately;
- OPcache and assertion configuration explicitly;
- consumer-code granularity independently from library version.

**Likely responses**

- optimize both implementation and use of the abstraction;
- make efficient granularity convenient without hiding meaningful boundaries;
- treat compilation, caching and validation as placement/amortization choices;
- reject abstractions whose recurring complexity exceeds the work they remove.

**Guarantees to preserve**

- output equivalence;
- explicit deployment/cache invalidation semantics;
- diagnostic guarantees that are removed only deliberately;
- no universal claim from a microbenchmark or single OPcache mode.

**Evidence:** [optimization transfer](optimization-transfer.md), [DI transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/di-transfer/README.md), [template transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/tpl-transfer/README.md), [template cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/template-cost/README.md).

### 6.9 Validation workflows in the editing loop

**Symptoms**

- every editing-loop validation reruns the full suite or rebuilds the full environment;
- a developer runs only the test file they believe relevant and trusts the result;
- validation feedback is fast because nothing actually ran;
- a coding agent performs many intermediate validations and pays full preparation for each.

**Measure first**

- preparation cost versus test execution cost per validation — they are separable and preparation often dominates;
- validations per editing loop, not only time per suite;
- amplification: tests executed per change;
- missed regressions defined against a qualified ground truth, never against the validating workflow itself;
- validation artifacts created and deleted: temporary probe tests are test debt.

**Likely responses**

- batch validation probes inside one prepared process at constant code revision — the preparation economy is a batching property, not a framework property, and grouped PHPUnit obtains it without migration;
- keep the full suite as the integration proof in every workflow, including selective ones;
- treat targeted selection as prioritization whose misses are invisible until integration; non-widening selection saves money precisely by not validating;
- use static impact analysis to explain and prioritize validation, never to decide it is unnecessary — its exhaustive-selection claim is not established;
- between code revisions, validate in fresh processes: persistence cannot span revisions of loaded classes.

**Guarantees to preserve**

- evidence classified as infrastructure error, harness error or test failure — never merged;
- a verdict always carries its declared scope; partial validation is not integration authorization;
- isolation between probes verified including after failure injection;
- counterexamples and negative results preserved as perimeter knowledge.

**Evidence:** [validation economics](validation-economics.md), [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/validation-economics/README.md).

### 6.10 Reusable development artifacts

**Symptoms**

- every editing session rebuilds a reference database, compiled artifact or prepared environment because the commit changed;
- a broad fingerprint invalidates work after documentation or presentation edits;
- a reuse policy looks faster because it never checks whether the artifact is stale;
- a passing smoke scenario is treated as proof that the reused artifact represents the current revision.

**Measure first**

- constructions, restorations, valid reuse, unnecessary invalidations and stale reuse separately;
- fingerprint scope, inspected bytes and checking cost;
- canonical state against independently rebuilt ground truth: shape, constraints, rows and logical sequence positions where applicable;
- artifact usability, selected invariant compliance and construction-input freshness as distinct outcomes.

**Likely responses**

- start with revision-bound reuse as the simple correct fallback;
- scope invalidation to explicit construction inputs only when that dependency contract is trustworthy;
- reconstruct conservatively whenever validity cannot be established;
- keep artifact reuse separate from validation-verdict, review or agent-investigation reuse;
- for database artifacts feeding validation, keep the artifact read-only and copy rows plus logical sequence positions into isolated workers.

**Guarantees to preserve**

- correct reuse reported separately from stale reuse;
- smoke tests never treated as freshness evidence;
- exact construction-input perimeter documented, including schema, data inputs, implementation inputs, configuration and dependency revisions;
- negative controls that omit an input or never invalidate remain visible.

**Evidence:** [Moving World](moving-world.md), [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/moving-world/README.md).

### 6.11 Concurrent evidence maintenance

**Symptoms**

- every upstream commit causes every active branch to revalidate everything;
- a branch stays pinned for a long time and integration discovers semantic incompatibility late;
- a clean merge is treated as behavioral evidence;
- a verdict for an earlier integration candidate is reused after the target moves;
- artifact freshness, repository freshness and verdict freshness are collapsed into one Git revision check.

**Measure first**

- synchronization count separately from validation executions and executed tests;
- necessary validation, potentially redundant validation of already covered state, and exact-tree final integration validation;
- artifact constructions, reuses and validation-worker restorations, with independent freshness verification outside the measured schedule;
- textual conflicts and resolution reapplications separately from semantic incompatibility detection;
- where each semantic defect is first discovered: during development, at a checkpoint or on the integration candidate.

**Likely responses**

- keep final integration validation exact-tree and non-negotiable in every workflow;
- use an explicit evidence base for intermediate validation: advance it only after successful scoped validation or an explicit empty-perimeter reuse decision, never after failure;
- use impact-informed synchronization only with a trustworthy dependency manifest; measure the incomplete-manifest negative variant instead of assuming the saving;
- do not infer that less repeated validation is economically better until development rework is measured — in the P4a matrix pinned development minimized repeated validation/artifact work but detected the semantic incompatibility only at integration, while impact-informed synchronization preserved early U06 detection with less unrelated work than continuous synchronization.

**Guarantees to preserve**

- upstream freshness, textual merge compatibility, semantic compatibility, artifact freshness and verdict validity reported separately;
- a verdict for an earlier candidate rejected after a post-validation upstream change;
- correct artifact reuse verified against fresh canonical truth rather than smoke success;
- final integration Git trees compared across workflows, with correctness guarantees enforced per repetition rather than hidden in medians;
- evidence-maintenance economics never presented as development-rework economics.

**Evidence:** [concurrent development](concurrent-development.md), [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrent-development/README.md).

## 7. A compact decision framework

The detailed framework reduces to three questions:

1. **Is the work necessary?**
2. **Does it happen at the right boundary?**
3. **Does it preserve the required guarantees?**

Those are enough for an initial design review. The fourteen questions below are not additional terminology to memorize; they are prompts for answering the three questions rigorously.

Before adding or optimizing a mechanism, answer these questions in writing:

1. **Result:** what exact output or state transition is required?
2. **Guarantees:** atomicity, freshness, isolation, ordering, recoverability, observability — which ones are required?
3. **Necessity:** is the operation inherent to that result, or incidental to the current implementation?
4. **Frequency:** how often does it execute relative to the frequency at which its inputs change?
5. **Granularity:** does one operation correspond to one business demand, or is a collection-level demand split into item-level machinery?
6. **Consumer contract:** is everything constructed actually consumed?
7. **Validity:** for how long can the result safely be reused?
8. **Ownership:** who can invalidate, release, reset or retire the resulting state?
9. **Guarantee scope:** what is the minimum boundary that protects the invariant?
10. **Placement:** should this happen at build time, startup, connection establishment, request time, transaction time, background time or render time?
11. **Displacement:** what cost appears at the new boundary?
12. **Interference:** what does this operation prevent others from doing while it holds a resource?
13. **Equivalence:** how will equality of result and guarantees be verified outside the optimized path?
14. **Complexity:** what operational and maintenance obligations does the optimization add?

If several answers are unknown, the next step is instrumentation or a small experiment, not a new abstraction.

## 8. Evidence map

Classification meanings:

- **Demonstrated** — directly measured in a controlled experiment with equivalent-result or correctness evidence;
- **Supported interpretation** — a coherent inference across several demonstrated results;
- **Open hypothesis** — plausible future work, not established by the current evidence.

| Claim | Status | Evidence | Validity and limitations |
| --- | --- | --- | --- |
| Fixture reconstruction can often be replaced by cheaper equivalent isolation | Demonstrated | 57→1 world constructions, 50/50 scenarios, 36.1× wall ratio in [fixture lifecycle](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/fixture-lifecycle/README.md); restoration mechanism evidence in [cross-process](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/cross-process-isolation/README.md) | Controlled isolation perimeter; mutation rate and writer coordination decide which restoration variant fits |
| Parallelism can multiply rather than amortize expensive setup | Demonstrated | four-worker fixture duplication in [parallelism findings](findings.md#parallelism--initial-measured-evidence); suite-quality inversion in [parallel E2E](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/parallel-e2e/README.md) | High per-worker preparation cost relative to case cost; speedups are run properties, not architecture proof |
| Transaction ownership should follow the public use case unless independent recovery is required | Demonstrated within the measured model | 60% transaction-control reduction in [transaction cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/transaction-cost/README.md); savepoint recovery boundary documented | Does not remove savepoints where continuing after an inner SQL error is required |
| A single ORM flush does not need an additional transaction wrapper for atomicity alone | Demonstrated for the measured flush shape | [Doctrine unit of work](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/doctrine-unit-of-work/README.md) | Writes must be deferred through the unit of work; control counts do not prove atomicity for mixed autocommit writes |
| Query-count growth and repeated demand can be measured as structural signals even when results are correct | Demonstrated | [query cost](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/query-cost/README.md) and [memoization](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/memoization-cost/README.md) | Diagnostics have recorder boundaries; exact-SQL aggregation can be defeated by per-execution annotations |
| Infrastructure latency amplifies round-trip-heavy shapes disproportionately | Demonstrated in comparative sensitivity | N+1/constant-count ratio widened from 7.6× locally to 36–42× under controlled latency in [infra sensitivity](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/infra-sensitivity/README.md) | Absolute values environment-dependent; PostgreSQL wire over TCP loopback proxy |
| Cache correctness depends on semantic invalidation and transaction boundaries | Demonstrated | committed mutation, rollback, savepoint and alias scenarios in [scoped cache correctness](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/scoped-cache-correctness/README.md) | Scope-local freshness toward external writes is a defining limitation, not a defect |
| Fragment caching can cost more than optimized uncached rendering | Demonstrated in the measured page workload | fragment cache IO dominated small render savings in [result cache](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/result-cache-cost/README.md); page cache was the clear winner at zero mutation | Shared filesystem backend, fixed 100-product workload; backend IO ratio is environment-dependent |
| Library optimization transfer is bounded by what the library does not control | Demonstrated | call-count reductions but variable cold-start transfer in [DI transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/di-transfer/README.md); consumer granularity dominating in [template transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/tpl-transfer/README.md) | Synthetic graphs/templates, pinned revisions, explicit OPcache/assertion environments |
| Runtime persistence removes repeated initialization but makes lifecycle correctness mandatory | Demonstrated | leakage negative control, reset contract, worker replacement and saturation in [runtime shift](runtime-shift.md) | Small synthetic application, one/few workers, local PostgreSQL; not a framework benchmark |
| Application lifetime and connection lifetime are separable | Demonstrated within the resource matrix | reused connection plus rebuilt application captured nearly all SQL-touching latency reduction in the small connection-bound graph | Single-run attribution and small graph; not general evidence that application persistence is unimportant |
| Socket-watcher efficiency depends on activity density and connection lifetime | Demonstrated | sparse long-lived epoll advantage, dense dispatch convergence and churn reversal in [concurrency economics](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrency-economics/README.md), transferred with counterexamples in [server-shaped Bootgly evidence](concurrency-tax.md) | Loopback synchronized batches, pinned PHP/Bootgly revisions, one worker; no TLS, remote clients, PostgreSQL or multi-worker scaling |
| An evented/persistent PHP server alone does not create concurrency for blocking database work | Demonstrated in the one-executor phase-D1 topology | blocking PDO remained at about 19 rps with ~1.30 s mean latency for 32 concurrent 50 ms waits, while Kinetis/Hibla Fiber-native PostgreSQL reached 606.2–606.9 rps by fanning out to 32 database backends; fast read/write gains were smaller and CPU/pool bounded in [real-site concurrency](concurrency-tax.md#phase-d1--an-event-loop-alone-does-not-unblock-pdo) | Exact synthetic server-shaped workloads, pinned PHP 8.6.1/PostgreSQL 18.7, loopback clients, one PHP executor and pool width 32; production multi-worker/PHP-FPM sizing remains unmeasured |
| Fiber-native database concurrency is memory/process-efficient fan-out, not a universal real-workload winner | Demonstrated in the one-CPU phase-D2 mixed-workload topology | Kinetis/Hibla reach 1.27×/1.18× Bootgly 4w+PDO throughput at c64 with lower total CPU cost and one PHP process (20.9–23.5 MiB peak memory); Bootgly 32w+PDO remains close to Kinetis and above Hibla in throughput but pays 89.9 MiB/33 processes, while PHP-FPM worker scaling is only modest in [real-workload deployment](real-workload-deployment.md) | Balanced mixed read/catalog/report/checkout workload with dispersed stock updates, colocated PostgreSQL, closed-loop clients, 63/63 exact samples, one-CPU PHP quota; no TLS, remote network, framework/session/template overhead, hot-row contention, multi-core/replica sizing or fault-injection evidence |
| Fiber-native database I/O can survive a generalist framework boundary without making business code asynchronous | Demonstrated in the small phase-E Kaly portability topology | identical Kaly controller/repository/contract code ran in PHP-FPM/PDO, Hibla/PDO and Hibla/Hibla PostgreSQL with zero runtime-driver tokens in business files; at c64 Kaly+Hibla PostgreSQL reached 3,544.8 rps versus 1,269.7 rps for Kaly+Hibla+PDO, while static control measured 0.107 versus 0.048 PHP CPU ms/request for persistent Kaly versus direct Hibla in [application portability](application-portability.md) | Small CRUD-shaped Kaly 0.21.0 application, one-CPU PHP quota, colocated PostgreSQL, closed-loop clients, 45/45 exact samples per matrix and a two-request deliberate-interleaving probe; no complete production framework stack, native-session persistence, arbitrary singleton safety, hot-row contention, fault injection or multi-core/replica sizing evidence |
| A minimal native `Io\Poll` server can price the cost floor of persistent Kaly serving, but not replace database concurrency or production server hardening | Demonstrated in the small phase-F same-application topology | at c8 the native adapter measured 0.050 PHP CPU ms/request and 17.2 MiB cgroup peak on static traffic versus 0.074/28.0 for Bootgly 1w and 0.150/20.9 for Hibla 1p, yet all one-executor blocking-PDO shapes stayed at about 19 rps in the 50 ms wait while four-worker blocking pools reached 55.0–74.1 rps medians in [native runtime economics](native-runtime-economics.md) | Blocking PDO everywhere, Kaly 0.21.0, concurrency 8, static/read/wait workloads, one-CPU PHP quota, colocated PostgreSQL, closed-loop clients, three repetitions, 45/45 exact samples; no production protocol-feature equivalence, Fiber-native database driver, native multi-process supervision, remote networking or failure-injection evidence |
| PHP shared-nothing execution cost is partly payment for temporal isolation | Supported interpretation | runtime persistence removes initialization but leaked identity/static/transaction state without explicit cleanup in [runtime shift](runtime-shift.md); the real-workload matrix shows blocking workers remain economically competitive in some cells even when Fiber pools are more memory/process-efficient | Interpretive synthesis, not a direct measurement of maintenance or failure-audit cost; external resources and persistent connections can escape the default cleanup boundary |
| Lock scope is a system-level interference cost under contended rows | Demonstrated | goodput reductions under popular/hot-row contention in [coordination tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/coordination-tax/README.md) | Finite synchronized batch, controlled CPU work, PostgreSQL read-committed; open-loop capacity remains untested |
| Deadlock retry correctness does not imply throughput recovery | Demonstrated in adversarial workload | retries raised success counts but consumed large repeated work in the same experiment | Deliberate upper-bound collision ordering, no backoff; not a normal-workload prediction |
| SQL statement count alone cannot price a correct read | Demonstrated | fetch join 3,000 rows/361,149 logical payload bytes versus grouped 1,400 rows/37,268 in [representation tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/representation-tax/README.md) | Fixed 100×10×3 cardinality, local PostgreSQL, logical payload proxy rather than wire bytes |
| View-specific projection is different from better loading | Demonstrated | summary R8: 100 rows/4,692 logical payload bytes versus grouped R6: 1,400 rows/37,268 for the same canonical summaries | Fixed page and aggregate shape; does not impose complete CQRS |
| Boundary alignment explains many otherwise separate taxes | Supported interpretation | recurs across lifecycle, caching, runtime, transaction, coordination and representation evidence | Not a law; it is an explanatory model that must yield to contrary evidence |
| Guarantee propagation depends on representation ownership and mutation perimeter | Demonstrated within the small pipeline | trusted-array reuse propagated post-establishment breaches silently, repeated defensive narrowing caught them locally, and validated readonly DTO construction prevented the tested post-construction mutation in [guarantee propagation](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/guarantee-propagation/README.md) | Small pipeline and harness-controlled defects; does not prove batch invariants or all object designs |
| Contract-evolution ripple follows guarantee ownership | Demonstrated within focused migration copies | strict sku: one or two boundary/DTO source locations versus four defensive consumer locations; decimal representation: one or two boundary/DTO locations versus five defensive locations in the same experiment | One plausible minimal migration per implementation; textual diff locations, not total complexity |
| Eliminate/reuse/displace/conceal is a useful response taxonomy | Supported interpretation | examples in optimization transfer, memoization, runtime, restoration and representation phases | Categories overlap and do not replace measurement |
| Repository revision identity is a correct but crude artifact-invalidation fallback | Demonstrated in the Moving World corpus | revision-bound reuse performed 10 constructions instead of 20 with zero stale reuse; correct scoped reuse performed 8 and avoided 12 constructions in [Moving World](moving-world.md) | Deterministic service-built artifact, frozen ten-revision corpus, file-granular manifest and canonical ground truth; does not justify a generic dependency analyzer |
| Faster artifact reuse can merely be missing invalidation | Demonstrated with negative controls | unconditional reuse was fastest but stale in 12/19 restorations; incomplete scoped reuse beat correct scoped reuse only because it omitted a data-affecting implementation input | Correct and stale reuse must be counted independently; usability and smoke success are not freshness proof |
| Artifact freshness does not imply validation-verdict freshness | Demonstrated | U02 changed presentation behavior while leaving the artifact fingerprint and canonical state unchanged, yet still selected the narrow presentation validation evidence; U09 then invalidated a previously successful candidate verdict in every matrix workflow; see [concurrent development](concurrent-development.md) | Frozen P4a corpus and three-repetition evidence-maintenance matrix; validity perimeter is evidence maintenance, not development-rework economics |
| Continuous evidence maintenance can dominate validation cost even with competent selective validation | Demonstrated in the P4a matrix | continuous synchronization performed 37 validation executions/1,323 tests/24 artifact constructions versus pinned 14/596/9; impact-informed synchronization preserved U06 semantic detection with 32/1,225/20, while pinned detected the semantic incompatibility only at integration | Frozen three-task/nine-event corpus, exact-tree final validation, correct scoped artifact reuse, three repetitions; no P4b cognitive or development-rework measurement |
| Preparation amortization in the editing loop is a batching property, not a framework property | Demonstrated at constant code revision | independent 51.5 s vs grouped PHPUnit 6.0 s vs runtime 5.1 s at ten probes, zero isolation violations including after failure injection, in [validation economics](validation-economics.md) | Constant revision per arm, small application, medians of 2-3 repetitions; transfer to a real application unmeasured |
| Non-widening targeted selection saves cost precisely by not validating | Demonstrated in the qualified corpus | Bfocus missed exactly the two documented deferred-evidence defects; its missing world builds were the commits where nothing ran, same report | Frozen heuristics, single-iteration corpus probe, small SQL-coupled application |
| Static impact analysis may prioritize validation but never select exhaustively | Demonstrated with a preserved counterexample | direct-coupling hits at small fan-out, correct infrastructure widening in isolation, unresolved corpus-replay anomaly in the same report | Advisory probe, single iteration; cold-index cost unmeasured |
| Lock ordering, backoff, admission control and hot-row redesign improve coordination economics | Open hypothesis | motivated but not measured by coordination phase | Requires targeted follow-up experiments |
| Observation cost, fidelity and evidence availability are separable | Demonstrated at feasibility scope | exact in-contract structural fidelity with distinct collection/retention/export costs in [observation tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/observation-tax/README.md); detailed instrumentation preserved rankings but distorted ratios | Small local SQL/loop probe; no full diagnostic-consumer, concurrency or Zendtop matrix |
| Asynchronous delivery displaces rather than eliminates work | Open hypothesis | proposed Delivery Tax | No outbox/job-matrix evidence exists |
| Laboratory conclusions transfer to real applications | Open hypothesis by default | Phase IV shows transfer must be measured; roadmap proposes real-application validation | Must be validated application by application |

## 9. Research gaps

The existing evidence does not answer every important question. The following directions are distinct because they isolate mechanisms that current phases do not measure directly.

### The Observation Tax

**Status:** feasibility demonstrated; focused follow-up justified but not yet executed.

**Distinct mechanism:** measurement itself changes CPU, memory, latency and sometimes behavior. The relevant unit is not only overhead but information gained per unit of overhead.

**What is already established:** structural fidelity, collection, retention and export costs can be separated; lightweight counters, detailed fingerprints and retained events provide different evidence under different contracts; rank preservation does not prove temporal fidelity.

**Remaining uncertainty:** independent diagnostic utility. A blinded consumer should receive only observation artifacts and be compared with hidden ground truth, while the SQL and tight-loop cores use controlled repetition. Concurrency polling and Zendtop remain small annexes rather than a Cartesian matrix.

**Useful question:** which diagnostics should be always-on in development, CI or production, and which must remain opt-in?

### Concurrency under blocking application work

**Status:** mechanism isolation, real-workload deployment transfer, small-framework portability and a short native-runtime economic comparison measured.

**What is now established:** in the one-executor topology, event-loop quality does not unblock synchronous PDO. Blocking Bootgly/amphp/FPM runtimes stayed near 19 rps for concurrent 50 ms PostgreSQL waits, while Kinetis and Hibla Fiber-native nonblocking PostgreSQL clients scaled almost ideally to the 32-connection pool ceiling. The mixed-workload deployment matrix then showed that Fiber pools are memory/process-efficient fan-out rather than unconditional winners: blocking workers can buy similar throughput by owning memory and processes. The Kaly portability phase showed that identical framework business code can benefit from the mechanism without exposing promises or runtime-specific types in controllers/repositories; the cost separation is explicit — persistent framework dispatch is real, but repeated PHP-FPM application reconstruction is much larger in the measured topology. A small native `Io\Poll` prototype then showed that the same application can also be served by an experiment-local HTTP/1.1 adapter of about 408 lines. The controlled phase-F comparison makes its role precise: **native I/O reduces serving overhead, not blocking application time; concurrency is paid for somewhere — workers, processes, database connections or suspension machinery; and the cheapest HTTP adapter is not necessarily the cheapest production server.** With blocking PDO it hits the same one-executor wait ceiling as Bootgly and Hibla.

**Remaining uncertainty:** production-shaped reliability and broad framework coverage. Heavy World has not measured worker kills, PostgreSQL restarts, hostile pool exhaustion, long-running memory fragmentation, native persistent sessions, a full template/ORM/application stack, hot-row write contention, remote networking or multi-core/replica sizing. The useful next comparison is no longer another minimal framework matrix; it is failure-aware deployment evidence under explicit CPU, memory and PostgreSQL backend budgets.

**Useful question:** under equal resource budgets and realistic failure behavior, when does Fiber suspension beat simply adding correctly supervised blocking workers — and which application services violate the isolation obligations of a persistent concurrent runtime?

### The Delivery Tax

**Distinct mechanism:** work is displaced across time and process boundaries through jobs, outboxes, retries, deduplication and polling/notifications.

**Why not redundant:** runtime persistence measures repeated initialization; coordination measures simultaneous contention. Asynchronous delivery measures relocation of work plus new persistence/coordination guarantees.

**Useful question:** when does asynchrony reduce user-visible latency enough to justify its total lifecycle and operational cost?

### The Consistency Tax

**Distinct mechanism:** stronger freshness, isolation and invariant guarantees require coordination, invalidation or replication work. Heavy World has measured individual correctness mechanisms but has not systematically compared application-visible consistency levels.

**Why not redundant:** cache correctness, transactions and locking each cover fragments; none prices a menu of consistency guarantees for the same business operation.

**Useful question:** what is the minimum consistency guarantee consumers actually require, and what does each stronger guarantee cost?

### Execution-boundary verification

**Distinct mechanism:** the cost of proving that a boundary remains valid — schema comparison, canonical digests, invariant checks, restoration verification or CI contracts.

**Why not redundant:** Heavy World already pays verification costs, but does not measure how much verification is enough or when continuous verification is inferior to scheduled/exhaustive verification.

**Useful question:** which correctness evidence must be continuous, which can be sampled, and which belongs only in dedicated correctness suites?

### Validation economics

**Status:** measured in the laboratory editing loop; consolidated here inside its small-application validity perimeter.

**Distinct mechanism:** validation itself has a lifecycle and boundary. Editing-loop feedback, integration authorization, dependency discovery, test selection and diagnostic explanation are different kinds of validation work with different guarantees.

**Why not redundant:** fixture lifecycle measures application state preparation; execution-boundary verification asks which checks are necessary. Validation economics asks how much validation evidence a change-driven workflow needs, when that evidence becomes trustworthy, and what partial validation may never claim.

**Useful question:** how can developers and coding agents obtain sufficient validation evidence without unnecessary work or weakened guarantees? The laboratory phase is now measured — see the [validation economics report](validation-economics.md): preparation dominates validation cost, amortization is a batching property available to grouped PHPUnit without migration, and advisory static analysis may prioritize but never select. What remains open is transfer: a real PHPUnit application where suite size, preparation shape and change distribution differ by construction.

### Concurrent development economics

**Status:** P4a evidence-maintenance matrix measured; sensitivity probes and P4b development-rework experiment not run.

**Distinct mechanism:** validation evidence, artifact freshness and implementation assumptions age while upstream changes. Repository freshness, textual merge compatibility, semantic compatibility, artifact freshness and verdict validity are separate properties.

**What is now established:** the three-task A/B/C/D matrix separates necessary, potentially redundant and exact-tree final validation work. Continuous synchronization was the most expensive evidence-maintenance policy; pinned development minimized repeated validation and artifact preparation but detected the clean semantic incompatibility only at integration; impact-informed synchronization preserved U06 development-time detection with less unrelated work than continuous synchronization, while the incomplete-manifest negative variant delayed adaptation. Exact-tree final verdicts remained non-reusable after U09.

**Remaining uncertainty:** validation-policy and artifact-policy sensitivity matrices, transfer to real change distributions, and especially P4b: when continuing on obsolete assumptions creates redevelopment work. P4b is the economically decisive agent-workflow question and cannot be measured by mechanical Git operations alone.

**Useful question:** when does earlier synchronization reduce later development rework by more than its measured evidence-maintenance cost?

### Abstraction boundaries

A generic “abstraction tax” phase would probably repeat DI, template, ORM and framework evidence. It is useful only if narrowed to a mechanism not already covered, such as the cost of identity/authorization context propagation or mapping layers with exact consumer contracts.

### Real-application transfer

This should not become another synthetic benchmark phase inside Heavy World. It should be a validation loop outside or alongside the laboratory:

1. choose one demonstrated conclusion;
2. identify a real application path with the same validity conditions;
3. measure its current structural work;
4. apply the smallest architectural change;
5. verify equivalence and transfer;
6. report negative or null transfer as evidence.

The important output is not a universal benchmark score. It is a validated mapping from laboratory mechanism to production consequence.

## 10. Editorial assessment

The evidence does support a single overarching article titled **The Cost of Work You Didn't Need to Do**, with one caveat: the title should not be read as claiming that all optimized work was useless. Some work is necessary but poorly placed, repeated too broadly, or retained too long. Coordination also creates interference rather than additional execution work. The subtitle should therefore make the broader meaning explicit, for example:

> *An empirical perspective on unnecessary, repeated, displaced and interfering work in software systems.*

A suitable article outline:

1. **A faster operation is not the first question** — begin with necessity, result and guarantees.
2. **The fixture problem** — reconstruction versus equivalent isolation as the intuitive entry point.
3. **The same pattern everywhere** — transactions, SQL demand, caching, runtime initialization, templates and read models.
4. **Equivalence before optimization** — negative controls and canonical evidence as the difference between research and benchmark marketing.
5. **Boundary alignment** — lifetime, granularity, guarantee scope, consumer contract, ownership and placement.
6. **Eliminate, reuse, displace or conceal** — classify what an optimization actually did.
7. **System cost is more than execution time** — memory occupancy, interference, retries and operational obligations.
8. **A practical checklist for developers** — the decision framework in section 7.
9. **What this does not prove** — no universal claims about ORMs, workers, caches, CQRS or frameworks.
10. **The cheapest operation** — the best improvement may be an architecture in which the operation no longer needs to exist.

The article can remain accessible if each mechanism is introduced through one concrete example and the evidence tables link out to the detailed experiment rather than reproducing every number. Its terminology should remain equally compact: the reader needs the three review questions — necessity, boundary and guarantees — while the finer taxonomy explains the answers instead of becoming a classification system to memorize.

The repository documents should keep distinct editorial roles:

| Document or output | Role |
| --- | --- |
| [`index.html`](index.html), [`pages/`](pages/) and curated public reports such as [`coordination-tax.md`](coordination-tax.md), [`moving-world.md`](moving-world.md), [`validation-economics.md`](validation-economics.md) and [`concurrent-development.md`](concurrent-development.md) | public presentation, polished experiment reviews and GitHub Pages entry points |
| [`overview.md`](overview.md) | quick discovery and narrative entry point |
| [`findings.md`](findings.md) | verified conclusions, validity conditions and evidence lookup |
| `synthesis.md` | architectural interpretation, practical reference and evidence map |
| Experiment `README.md` files | complete protocol, measurements, validity conditions and reproduction detail |
| Future article | much shorter narrative built around three or four concrete examples |

This file is therefore intentionally a reference manual rather than the article itself.

## 11. What this research does not claim

Heavy World does not establish that:

- ORMs are inherently unsuitable;
- persistent workers are always preferable;
- fewer SQL statements are always better;
- caching is universally beneficial;
- transactions should always be shorter;
- direct SQL should replace all abstractions;
- summary projections require full CQRS;
- asynchronous processing is inherently wasteful;
- performance should take precedence over correctness or maintainability.

Each mechanism provides a capability. The architectural question is whether that capability is required on a particular path, whether its boundary is correct, and whether its total lifecycle cost is proportionate to its value.

## 12. Conclusion

The strongest lesson of Heavy World is not a benchmark ranking. It is a discipline:

1. define the result and guarantees;
2. prove equivalence outside the measured path;
3. count the work structurally;
4. identify which boundary creates amplification, repetition, retention or interference;
5. choose the simplest mechanism that provides the required guarantee;
6. measure displaced cost and operational obligations;
7. state the validity conditions narrowly enough that another developer can challenge or transfer the conclusion.

**The cheapest operation is still the one that does not need to exist. The broader lesson is that architecture decides whether it needs to exist, where it happens, how often it repeats, what it retains and whom it makes wait.**

---

See also: [What Heavy World Taught Us](overview.md), [Findings index](findings.md), [Optimization transfer](optimization-transfer.md), [Runtime shift](runtime-shift.md), [Coordination tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/coordination-tax/README.md), [Representation tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/representation-tax/README.md), [Guarantee propagation](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/guarantee-propagation/README.md).
