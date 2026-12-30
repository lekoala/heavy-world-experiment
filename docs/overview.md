# What Heavy World Taught Us

*Eight numbered phases plus measured cross-cutting investigations. One principle: do only the work that is necessary, at the right boundary, with the right guarantees.*

Heavy World is an experimental laboratory for understanding software execution costs. It started with integration testing and progressively expanded into database access, application architecture, caching, dependency injection, template rendering, runtime profiling and the validation process itself.

Its objective is not to identify the fastest framework or library. It is to understand why software performs unnecessary work, how to detect it, and how to remove it without compromising correctness. For the cross-phase architectural interpretation and practical decision framework, see [The Cost of Work You Didn't Need to Do](synthesis.md).

## Phase I — The Lifecycle Tax

**How often do we perform expensive work?**

Rebuilding an entire application world before every test is often unnecessary. Resources should live as long as their inputs remain valid, while isolation should be established at the smallest appropriate boundary.

The initial experiment replaced 57 fixture-world constructions with one, preserved all 50 integration scenarios, and achieved a measured 36× speedup.

The same principle applies beyond testing: application initialization, database connections, service composition and resource preparation all have natural lifecycles.

**Lesson:** Before making an expensive operation faster, question how often it needs to happen.

[Explore Phase I](pages/phase-1.html)

## Phase II — The Amount of Work

**How much work does our architecture generate?**

Functionally equivalent implementations can have radically different execution costs.

Reading a history of 100 orders required four SQL queries in one implementation and 302 in another. Both produced the correct result.

The experiments also revealed unnecessary transaction boundaries, inefficient query plans, excessive browser preparation and the limitations of systematic parallelization.

Infrastructure latency amplifies these architectural differences rather than affecting every implementation equally.

**Lesson:** Correctness tests should sometimes verify the amount and growth of work, not only its result.

[Explore Phase II](pages/phase-2.html)

## Phase III — The Cache Tax

**What does avoiding repeated work actually cost?**

Caching does not necessarily eliminate the demand that created the work.

A deliberately redundant implementation issued 104 logical demands but executed only four SQL queries after memoization. An efficient implementation achieved the same result with four demands and four queries, without needing that cache.

Other experiments showed that cache lifetime does not guarantee validity, compilation introduces amortization costs, and fragment caching can be more expensive than optimized uncached execution.

A high cache hit rate does not prove that a cache is economically valuable or that its underlying architecture is efficient.

**Lesson:** Reduce unnecessary work before caching it. Account for lookup, maintenance, invalidation and correctness.

[Explore Phase III](pages/phase-3.html)

## Phase IV — The Optimization Transfer

**How much of a local improvement survives in the complete workload?**

Library-level optimizations do not necessarily translate into proportional application-level gains.

The dependency-injection investigation measured 27% fewer function calls after a library upgrade. Its effect on cold application composition was less predictable because class loading remained a substantial cost.

The template investigation revealed an even stronger distinction: changing from item-level partials to list-level partials produced approximately a threefold warm-render improvement with OPcache enabled in the structural workload, while the library upgrade itself produced no robustly measurable improvement at the tested precision.

Runtime profiling also revealed additional redundant work, leading to further improvements in the libraries themselves.

**Lesson:** Optimize both the implementation of an abstraction and the way it is used. Measure how much of each improvement actually transfers.

[Dependency injection experiment](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/di-transfer/README.md) · [Template rendering experiment](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/tpl-transfer/README.md)

## Phase V — The Runtime Shift

**What changes when the application survives across requests?**

Persistent runtimes can remove repeated application composition; repeated PostgreSQL connection establishment disappears only when connection lifetime is also made persistent. Neither removes the cost or ownership of the work itself. These lifetime mechanisms are separable: in the small connection-bound application, reusing the connection while still rebuilding the application captures nearly all measured SQL-touching latency reduction. Persistent PDO under PHP-FPM likewise reused one PostgreSQL backend across a measured request sequence, but without persisting the application object graph or removing session-state obligations.

Persistence also changes the correctness contract. User identity, permissions, cache entries, event buffers, callbacks, static state and open SQL transactions verifiably leak across requests when no lifecycle boundary cleans them. A fast persistent implementation without cleanup is therefore invalid, not merely risky. A failed reset must both refuse further presumed-safe reuse and let the real supervisor replace the retired worker.

Compiled dependency injection also changes role: it remains useful for cold starts and reconstructed containers, but a hot persistent container removes the repeated container build/resolution pass from the steady-state hot path for direct, dynamic and compiled variants alike. Continuous-load saturation adds the missing boundary: the benefit nearly disappears for an already-cheap minimal object graph, becomes large when reconstruction repeatedly pays PostgreSQL connection or process startup, and is compressed again when real transaction work dominates the persistent response.

The Kaly deferred-construction probe adds the necessary negative result inside shared-nothing PHP-FPM. After OPcache and authoritative classmaps, the static controller is negligible; boot and composition reconstruction dominate. Closure factories and native lazy proxies reduce boot cost only when conditional capabilities remain unused. When a view is actually rendered, construction moves into `handle()` and total CPU regresses. Deferred work is not eliminated work: immutable composition descriptions may be prepared, but mutable request state cannot be shared.

**Lesson:** Reuse only what has a safe lifetime. Make request context, transaction ownership, reset behavior and worker replacement explicit, and do not confuse deferred construction with eliminated work.

[Runtime shift experiment](runtime-shift.md)

## Measured annex — The Concurrency Tax

**What does it cost to wait for many connections efficiently?**

PHP 8.6 `Io\Poll` with Linux epoll does make the primitive waiting mechanism cheaper: idle CPU stays almost flat while scanning mechanisms grow with the watched set. But the cost is moved rather than eliminated. Persistent watchers require registration, removal and memory ownership, so activity density and connection lifetime decide whether the transfer pays.

The economics probe makes the regimes explicit. Sparse long-lived sockets favor epoll; dense per-event dispatch converges across mechanisms; replacement every cycle reverses the result through watcher churn. The server-shaped Bootgly probe then preserves the important counterexample: the primitive sparse-set advantage does not automatically become a sparse HTTP workload win. In the measured one-worker server, sparse and dense workload repetitions overlap, while in high churn Poll/epoll uses 1.30–1.78× the worker CPU of Select.

The blocking-work transfer then separates runtime shape from database mechanism. With one PHP executor and a controlled 50 ms PostgreSQL wait, Bootgly+PDO remains near 19 rps at 32 concurrent clients because synchronous PDO occupies the worker; Kinetis and Hibla reach 606.2–606.9 rps by suspending Fibers and fanning out to 32 PostgreSQL backends. Fast reads and writes show smaller gains bounded by PHP CPU, PostgreSQL CPU, driver implementation and pool width.

The real-workload deployment transfer completes the practical comparison: blocking PDO can also obtain database fan-out through multiple workers, but those workers own memory and processes. Fiber-native pools reduce PHP process ownership for the same nominal fan-out; they do not remove the PostgreSQL cost. The deployment decision is therefore how to express a bounded database-backend budget — conventional workers/replicas or a capped Fiber pool — not whether “async” is universally faster. Shared-nothing PHP is not merely obsolete overhead either: its recurring reconstruction is also the price of temporal isolation, which persistent runtimes must replace explicitly.

The Kaly portability experiment removes the remaining “but a real framework” objection inside its small measured perimeter. Identical controller/repository code ran in PHP-FPM/PDO, Hibla/PDO and Hibla/Hibla PostgreSQL without making controllers asynchronous or modifying Kaly. Fiber-native PostgreSQL still multiplied mixed-workload throughput inside the framework, while a static control exposed the honest cost: persistent Kaly dispatch used about twice the direct-server PHP CPU per request in the measured Hibla/PSR-7 bridge, and repeated PHP-FPM application reconstruction cost far more than either. The framework does not need to become asynchronous; the execution-model knowledge must remain in narrow runtime/database adapters.

A follow-up prototype shows that PHP 8.6's native `Io\Poll` is sufficient for a small internal HTTP/1.1 adapter around the same Kaly application — 408 experiment-local lines passing correctness smokes — while deliberately leaving robust production protocol hardening, timeout policy, streaming, TLS and Fiber/database concurrency outside the result. The controlled same-application comparison then makes the economics precise through three conclusions:

- **Native I/O reduces serving overhead, not blocking application time.**
- **Concurrency is paid for somewhere: workers, processes, database connections or suspension machinery.**
- **The cheapest HTTP adapter is not necessarily the cheapest production server.**

The native adapter is the cheapest simple static/fast-read serving shape in the matrix, but with blocking PDO it hits exactly the same one-executor wait ceiling as Bootgly and Hibla. It is a cost-floor measurement, not a production server replacement.

**Lesson:** A poller is therefore not a concurrency strategy, and asynchronous PHP does not make database work faster. Ask how many connections exist, how often they perform useful work, how long each generation lives, whether the database call itself blocks the worker, which hardening contract the server must satisfy — and which isolation guarantee the runtime replaces — before paying for persistent watcher or Fiber ownership.

[Concurrency tax public report](concurrency-tax.md) · [server-shaped evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/bootgly-concurrency/README.md) · [blocking-work evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/real-site-concurrency/README.md) · [real-workload deployment report](real-workload-deployment.md) · [application portability report](application-portability.md) · [native runtime economics](native-runtime-economics.md)

## Phase VI — The Coordination Tax

**What happens when efficient executions must coordinate?**

Individual efficiency does not guarantee global throughput. When concurrent orders mostly touch different stock rows, placing 2 ms of controlled application work inside the lock-holding transaction has only a small and unstable effect. When operations converge on popular or hot rows, the same lock-scoped work reduces measured goodput by 42.5% at four-worker popular-product contention and by about 60% on the hot row, while sharply inflating p95 latency. At already-convoyed eight-worker popular contention, the incremental effect can be masked rather than additive.

Transaction architecture still matters structurally: use-case-owned transactions remove nested savepoint control, and native atomicity reduces inventory SQL. But under contention, the largest measured effect is the duration of the critical section itself.

Deadlock recovery is also not economically neutral. In an adversarial opposing-order workload, immediate retries raised successful operations from 1–3/18 to 9/18 but consumed 122.6–152.7 s of repeated post-first-attempt work across workers and still left half the operations unsuccessful. Retrying is therefore a designed trade-off: correctness recovery does not imply capacity recovery.

**Lesson:** Measure successful business throughput under real contention. Keep critical sections short, make lock ordering and retry policy explicit, and do not confuse individual operation latency with coordinated system goodput.

[Coordination tax public report](coordination-tax.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/coordination-tax/README.md)

## Phase VII — The Representation Tax

**What does it cost to represent the same correct read result?**

The number of SQL statements does not determine read cost by itself. For a canonical page of 100 orders with 10 lines and 3 payment attempts per order, independent to-many joins reduce the statement count to one but multiply transferred rows from 1,400 to 3,000. In the measured detailed multi-collection read, the Doctrine fetch join transferred 9.7× the logical payload of grouped loading and was slower despite executing fewer statements.

The largest summary optimization is different again: not loading unnecessary detail. Entity, join and grouped strategies transferred the same rows for summary as for detailed because they still materialized collections. Dedicated projections reduced the same canonical summary to 100–200 rows and a few kilobytes of logical payload, while PostgreSQL JSON aggregation reduced rows but not logical payload bytes for free.

Representation also becomes runtime state. Releasing the canonical result does not release Doctrine entities retained by the identity map; after the detailed multi-collection read, about 1.77–1.84 MB remained associated with 1,400 identity-map entries until reset.

**Lesson:** Model rows, logical payload volume, materialized objects, transformation work and retention separately. Load necessary data better, and do not load detail that the requested view does not need.

[Representation tax public report](representation-tax.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/representation-tax/README.md)


## Exploratory annex — The Rigor Tax

**What does it cost to prove that the work is correct?**

A first feasibility prototype distinguishes semantic, contractual and instrumental guarantees. Precise PHPDoc can make a static analyzer confident without performing runtime validation; a documented suppression can do the same while merely recording an upstream-contract assumption. Strict boundary validation detects injected input defects; repeating the same validation at every consumer triples field-validation work without adding detection in the measured pipeline.

Filesystem guarantees make the boundary problem concrete. A checked non-atomic write detects ordinary write failure but does not protect concurrent readers or interrupted replacement. For a regular target path, temporary-file-plus-rename preserves old-or-new visibility, yet it replaces rather than follows a symlink, does not coordinate read-modify-write updates and leaves temporary residue after a killed writer. Symfony Filesystem shows the opposite side of the tax as well: a mature abstraction can increase useful guarantees while reducing consumer-code complexity, though the complexity is centralized in a dependency rather than eliminated.

**Lesson:** The cost of proving correctness should be proportional to the guarantee actually required. Validate at the trust boundary, distinguish analyzer visibility from runtime enforcement, and choose filesystem mechanisms according to the consumer contract rather than maximum theoretical robustness.

[Rigor tax public report](rigor-tax.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/rigor-tax/README.md)

## Consolidation — Guarantee propagation and contract evolution

**What does it cost to establish a guarantee once, preserve it across consumers, and maintain it when the contract evolves?**

The complete follow-up phase makes the trust model concrete. Documentation-only array shapes can be analyzer-clean while semantic defects propagate silently from untrusted input. Boundary validation establishes the input contract, but mutable arrays do not preserve it after uncontrolled mutation. A trusted internal producer can remove repeated downstream validation, yet the cost is moved and amortized rather than eliminated: the producer still performs the establishment checks.

Post-establishment breaches define the validity perimeter. Trusted-array reuse propagates a negative quantity silently; repeated defensive narrowing catches it in each consumer but multiplies narrowing work; validated readonly DTO construction rejects invalid producer output and prevents the tested post-construction mutation. Contract evolution shows the ownership ripple: a stricter sku invariant touches one or two centralized boundary/DTO locations versus four defensive consumer locations, while decimal representation conversion touches one or two centralized locations versus five defensive locations. A consumer-scoped uniqueness rule is the counterexample: one local consumer location is appropriate in every implementation.

**Lesson:** A guarantee has a scope, an owner and a lifetime. Analyzer confidence, runtime enforcement and semantic preservation are separate; evolve contracts where the guarantee is owned, not merely where a warning appears.

[Guarantee propagation public report](guarantee-propagation.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/guarantee-propagation/README.md)

## Exploratory annex — The Observation Tax

**What does it cost to know where the work happens?**

Observation is not free, but its cost is not uniform either. The feasibility probe separates structural fidelity, collection cost, retention, export and decision utility. Lightweight counters can detect repeated SQL or amplified row transfer without localizing their source; detailed fingerprints localize the repeated query or redundant operation; retained event sequences explain recurrence and ordering but dominate memory and artifact size.

The probe also demonstrates the fidelity trap: workload rankings survived instrumentation, yet the cost ratio of repeated SQL to grouped SQL was 12.7× uninstrumented, 9.1× under detailed aggregation and 7.0× under retained/exported events. Preserved ranking does not prove that an observed execution represents the unobserved one.

**Lesson:** Treat observation as a contract with a cost and a decision value. Measure what is collected, what is retained, what is exported and what decision each level actually supports.

[Observation tax public report](observation-tax.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/observation-tax/README.md)

## Phase VIII — Validation Economics

**What does it cost to obtain sufficient validation evidence in the editing loop?**

The experiment compares validation workflows — not frameworks — through the same controlled sequence of changes, with qualified ground truth and pre-scripted defects. The first measurement inverts the intuitive lever: because world preparation dominates validation cost at this scale, selecting fewer tests barely moves wall time even when it halves amplification. Selection attacks only marginal execution.

The frozen-heuristic split exposes what non-widening selection actually buys. The conservative heuristic detects everything at about twice the executions of the tightest one; the non-widening heuristic saves time precisely in the commits where nothing runs — and misses exactly the two documented deferred-evidence defects, mutations whose business evidence surfaces far from the mutated file. Its economy is the economy of not validating.

The decisive measurement is amortization at constant code revision. Ten validation probes cost 51.5 seconds as independent processes and about 5–6 seconds batched in one prepared process — in grouped PHPUnit exactly as in the dependency-driven runtime. The preparation economy is a batching property, not a framework property; what remains runtime-specific is artifact cost: parameterized exploration with zero validation artifacts versus up to 114 generated probe-file lines of test debt. Static analysis completes the picture with a boundary: callgraph explains and prioritizes validation well on direct coupling and correctly widens on infrastructure fan-out, but a preserved unresolved anomaly demonstrates why it may never claim exhaustive selection.

Persistence cannot span code revisions of the classes it has loaded — between revisions, independent processes remain the correct default. Amortization belongs inside one revision: several probes, a code change, a fresh process.

**Lesson:** In the editing loop, batch validation work inside one prepared process at constant revision; treat targeted selection as a prioritization instrument whose misses are invisible until integration; and let static analysis explain why validation is relevant — never decide that it is unnecessary.

[Validation economics public report](validation-economics.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/validation-economics/README.md)

## Measured annex — Moving World

**How much development work remains valid when the application revision changes?**

A repository revision is a convenient cache key, not a correctness contract. The Moving World experiment compares invalidation policies for a committed PostgreSQL reference world across ten cumulative revisions, using independently rebuilt canonical ground truth rather than the artifact's own fingerprint.

The large measured saving is already correct reuse: reconstruction at every session performs 20 builds, revision-bound reuse performs 10, and correct scoped reuse performs 8 without stale reuse. Revision-bound reuse therefore captures most of the reconstruction saving while remaining simple and correct; the scoped perimeter adds a smaller saving and depends on trustworthy construction-input knowledge.

The negative controls define the perimeter. Unconditional reuse is fastest but stale in 12 of 19 restorations; an incomplete scoped fingerprint appears slightly faster than the correct one only because it omits a data-affecting implementation input. A stale artifact can remain operationally usable and pass the selected order/cancellation scenario while no longer representing the current construction inputs.

**Lesson:** Separate operational usability, selected invariant compliance and construction-input freshness. Report correct reuse separately from stale reuse, and never let reuse of a database artifact imply reuse of a test verdict, review or agent investigation.

[Moving World public report](moving-world.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/moving-world/README.md)

## Measured annex — Concurrent development

**What does it cost to keep correctness evidence current while the integration target changes?**

The next boundary is concurrent work: upstream changes while task branches are still being edited. P4a now has a measured three-task A/B/C/D evidence-maintenance matrix over three repetitions, with independently verified artifact freshness and exact-tree final integration validation.

The median matrix does not crown a workflow. Pinned development minimized repeated evidence-maintenance work (14 validation executions, 596 executed tests, 9 artifact constructions) but discovered the clean semantic incompatibility only at integration and reapplied the frozen textual resolution twice after post-validation invalidation. Continuous synchronization was the most expensive (37 validations, 1,323 tests, 24 constructions). Impact-informed synchronization preserved continuous-flow U06 semantic detection while avoiding part of continuous synchronization's unrelated work, but the incomplete-manifest negative variant delayed adaptation. Checkpoint synchronization reduced repetition without moving semantic detection earlier in this schedule.

The important documentation distinction remains P4a versus P4b. P4a measures repeated validation, synchronization and artifact preparation needed to keep evidence current. P4b would measure development rework caused by obsolete assumptions; mechanical Git operations cannot measure that cognitive or agent cost, so the matrix is not a general workflow recommendation.

[Concurrent development public report](concurrent-development.md) · [experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrent-development/README.md)

## From cost dimensions to boundary alignment

The early experiments grouped execution cost into four dimensions: lifecycle, volume, repetition and transfer. Later phases showed that these dimensions are useful but insufficient. Coordination, representation, guarantees and observation cross them rather than fitting neatly inside them.

The more robust reading is **boundary alignment**: align the boundary at which work happens with the lifetime of its inputs, the granularity of demand, the consumer's actual contract, the owner of the guarantee and the coordination it imposes on others.

| Boundary | Practical question | Heavy World example |
| --- | --- | --- |
| Lifetime | How long may this object, connection, cache entry, fixture or development artifact live? | rebuilding 57 fixture worlds versus one correctly isolated reference world; revision identity versus scoped artifact-input freshness |
| Volume and granularity | How much work is demanded, and at what granularity? | 302 versus 4 SQL queries; item-level versus list-level template partials |
| Placement | Where does work naturally belong? | initialization moved out of the persistent-request hot path; validation moved to the trust boundary |
| Consumer contract | What shape and precision does the consumer actually need? | detailed entity graphs versus view-specific summary projections |
| Guarantee ownership | Who establishes the invariant, where, and for how long? | mutable-array guarantees lost after post-boundary mutation versus readonly validated DTOs |
| Coordination | Whom does the operation make wait? | lock-held application work reducing contended business goodput |
| Concurrency ownership | Which worker, process, database backend or suspension mechanism pays for overlap? | one blocking executor stays near 19 rps in the controlled PDO wait; four workers overlap it by owning four backends |
| Observation | What evidence is collected, retained and exported? | counters, fingerprints and retained events with different cost/fidelity trade-offs |
| Evidence scope | What does this validation actually authorize? | editing-loop probes batched at constant revision versus integration proof; exact-tree final verdicts that cannot transfer after upstream change |

These boundaries overlap. The table is not a new classification system to memorize; it is a checklist for finding where apparently separate taxes come from.

## A practical optimization methodology

1. **Observe** — Measure a representative workload, while treating observation itself as a cost and fidelity boundary.
2. **Explain** — Identify the mechanisms responsible for its cost.
3. **Question** — Determine whether the work is actually necessary.
4. **Simplify** — Remove redundant operations and choose appropriate boundaries.
5. **Validate** — Preserve the original correctness guarantees.
6. **Measure again** — Verify the improvement across the complete lifecycle.
7. **Preserve** — Record the evidence, conditions and limitations for future use.

Heavy World combines structural operation counts, runtime profiling and unprofiled performance measurements.

Each serves a different purpose: structural counts expose unnecessary work, profiles explain its origin, and elapsed time establishes its practical impact.

## What we deliberately avoid

- Optimizing individual operations before questioning their frequency.
- Adding caches to compensate for inefficient architecture.
- Treating parallelization as a substitute for reducing work.
- Comparing implementations that provide different correctness guarantees without acknowledging the difference.
- Drawing general conclusions from isolated microbenchmarks.
- Using unstable timing thresholds as deterministic CI contracts.

Negative results and rejected optimizations are part of the evidence. Understanding why an optimization does not work is just as valuable as demonstrating that it does.

## The broader lesson

Software accumulates unnecessary work when execution boundaries no longer match actual responsibilities.

The solution is not always a faster algorithm, a more sophisticated cache or a more powerful abstraction.

Often, it is simply a better understanding of what needs to happen, when it needs to happen, and who should own it.

**The cheapest operation is the one that does not need to exist.**

---

Heavy World preserves its experimental protocols, raw measurements, correctness contracts and limitations so that these conclusions can be examined, reproduced and reused.

[Cross-phase synthesis](synthesis.md) · [Findings index](findings.md) · [Concurrency tax](concurrency-tax.md) · [Real-workload deployment](real-workload-deployment.md) · [Application portability](application-portability.md) · [Native runtime economics](native-runtime-economics.md) · [Guarantee propagation](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/guarantee-propagation/README.md) · [Rigor tax prototype](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/rigor-tax/README.md) · [Phase IV synthesis](optimization-transfer.md) · [Phase V runtime shift](runtime-shift.md) · [Phase VI coordination tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/coordination-tax/README.md) · [Phase VII representation tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/representation-tax/README.md) · [Observation tax](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/observation-tax/README.md) · [Validation economics](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/validation-economics/README.md) · [Moving World](moving-world.md) · [Concurrent development](concurrent-development.md) · [Raw evidence](https://github.com/lekoala/heavy-world-experiment/tree/main/benchmarks/results)
