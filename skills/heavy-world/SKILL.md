---
name: heavy-world
description: Apply Heavy World's measured findings when working on a large PHP application — validation workflows, fixture lifecycles, transactions, SQL demand, representation, caching, coordination, guarantees and observation. Use when designing, optimizing, validating or reviewing a PHP/Symfony/Laravel/Doctrine application, especially with a coding agent performing many intermediate validations.
---

# Heavy World findings for large PHP applications

Heavy World Experiment is an empirical laboratory that measures where PHP
applications and their test environments perform unnecessary work, using real
services and real PostgreSQL — never mocks. Its conclusions are verified
inside explicit validity conditions. **Do not transplant a conclusion without
checking its conditions** — when the application's actual behavior is uncertain
and materially different from the measured implementation, measure instead of
applying. The canonical source is `docs/findings.md` in
`lekoala/heavy-world-experiment`; each conclusion links its evidence and
reproduction protocol.

The unifying principle is **boundary alignment**: cost appears when the
boundary of a mechanism no longer matches the lifetime of its inputs, the
granularity of demand, the consumer's contract, the owner of its guarantee or
the coordination it imposes on others. Before optimizing any operation, answer
in writing: what exact result is required, which guarantees, is the work
inherent or incidental, how often does it run relative to how often its inputs
change, and who owns the resulting state.

## Validate in the editing loop without unnecessary work

- **Preparation usually dominates validation cost, not test execution.** In the
  measured shared-world architecture, preparation was 84–98% of validation time.
  Selecting fewer tests attacks only marginal execution — measure the
  preparation/execution split of your own suite before investing in selection.
- **Batch validation probes inside one prepared process at constant code
  revision.** Measured: 10 probes cost 51.5 s as independent processes vs ~6 s
  batched — in grouped PHPUnit exactly as in a dependency-driven runtime. This
  is a batching property, not a framework property; no migration is required to
  obtain it.
- **A persistent process cannot span code revisions** of the classes it has
  loaded. The agentic shape is: several probes, one code change, fresh process.
- **Non-widening targeted selection saves money precisely by not validating.**
  Measured misses were exactly the deferred-evidence defects — mutations whose
  evidence surfaces far from the edited file (fixtures, infrastructure).
  Selection is prioritization; its misses are invisible until integration.
  Keep the full suite as the integration proof in every workflow.
- **Temporary probe tests are test debt.** Parameterized exploration without
  permanent artifacts avoids it; generated probe files must be deleted.
- **Static impact analysis may explain and prioritize validation but must never
  decide it is unnecessary** — exhaustive selection by call-graph is not
  established, and SQL-coupled effects have no call-graph edges.
- **A verdict always carries its declared scope.** Editing-loop evidence is not
  integration authorization. Classify failures as infrastructure error, harness
  error or test failure — never merge them.

## Fixture and test environment lifecycle

- Rebuilding the fixture world per test is usually unnecessary: measured 57 → 1
  world constructions with identical isolation, a 36× speedup. Share the
  reference world at worker scope; isolate each case at the smallest valid
  boundary (transaction/savepoint rollback). Verify restoration equivalence by
  exhaustive comparison before trusting it.
- Parallelism can multiply rather than amortize expensive setup: duplicating
  fixture construction per worker cancels the parallelism gain. A better
  parallel speedup can indicate a worse suite — latency inflates speedups by
  inflating the baseline.
- PostgreSQL template-database cloning was correct but 2.9–3.5× the cost of
  schema-local restoration in the measured topology.

## Transactions and unit of work

- Use-case-owned transactions preserved the measured invariants with 60% less
  transaction control than service-owned nesting. Do not give every service its
  own savepoint — except where you must catch an inner PostgreSQL error and
  continue (`25P02` otherwise).
- A single Doctrine flush is already atomic; wrapping it adds a savepoint pair
  and a longer lock lifetime without adding atomicity.
- A business exception before `flush()` leaves the EntityManager open and
  dirty: close it or discard it, or a later flush silently writes abandoned work.
- A `CHECK` constraint does not protect against lost updates when both writers
  compute the same final value — use conditional guarded writes.

## SQL demand and read representation

- Correct results hide radically different structural costs: 302 vs 4 queries
  for the same result in the measured application. Verify the amount and growth
  of work, not only the result.
- Statement count alone cannot price a read: one fetch join transferred 3,000
  rows/361 KB logical payload where three grouped statements transferred 1,400
  rows/37 KB for the same canonical result — and was slower.
- The largest summary win is not loading detail the view does not need:
  dedicated projections cut the same canonical summary to 100 rows/few KB.
- ORM entities stay retained through the identity map after the read:
  ~1.8 MB per 1,400 entries in the measured page until reset.

## Caching and memoization

- Reduce unnecessary work before caching it. A redundant implementation issuing
  104 logical demands executed 4 queries after memoization; the efficient one
  needed 4 demands without any cache. A high hit rate proves neither economic
  value nor architectural efficiency.
- Fragment caching cost more than optimized uncached rendering in the measured
  page; only the page cache won clearly. Coarse invalidation returns the cache
  exactly to uncached cost at any nonzero mutation rate.
- Cache lifetime is not cache validity: correct behavior required invalidation
  wired to semantic dependencies and transaction boundaries.

## Coordination under contention

- Individually correct work can reduce system throughput inside contended
  critical sections: measured −42.5% goodput at 4-worker popular-row contention
  for 2 ms of lock-scoped application work. Keep critical sections short; move
  invariant-independent work outside the lock.
- Deadlock retries are not throughput-neutral: correctness recovery did not
  imply capacity recovery in the adversarial workload. Treat retry as a policy
  with backoff and budget, not a free fix.

## Guarantees: establish once, propagate carefully

- Analyzer-clean is not correctness proof: precise PHPDoc plus suppressions had
  zero diagnostics while semantic defects propagated silently from untrusted
  input. Validate at the trust boundary.
- A guarantee has a scope, an owner and a lifetime. Mutable arrays lose it
  after post-boundary mutation; validated readonly DTOs preserved it in the
  measured pipeline.
- Contract evolution costs follow ownership: a stricter invariant touched 1–2
  centralized locations vs 4–5 defensive consumer locations. Evolve contracts
  where the guarantee is owned — except consumer-scoped rules, which correctly
  stay local.

## Observation discipline

- Instrumentation distorts magnitude while preserving ranking: measured cost
  ratio moved 12.7× → 7.0× under detailed instrumentation. Rank preservation is
  not fidelity proof.
- Separate collection cost, retention cost, export cost and decision utility.
  Choose the cheapest observation level that supports the actual decision.
- Structural counters (world builds, SQL statements, rows, transaction control)
  are durable evidence; timings are environment-dependent. Never use unstable
  timing thresholds as CI contracts — validate structural invariants instead.

## What to avoid

- Optimizing operations before questioning their frequency.
- Adding caches to compensate for inefficient architecture.
- Treating parallelization as a substitute for reducing work.
- Comparing implementations with different correctness guarantees without
  acknowledging the difference.
- Trusting validation that ran nothing, persistent state without cleanup, or
  analyzer confidence as runtime enforcement.

## When the application differs

These findings come from a small controlled laboratory. They are directional
knowledge with stated perimeters, not universal laws. For a large application:
verify the validity conditions of any conclusion before applying it, and when
the shapes differ materially (suite size, preparation cost, contention profile,
mutation rate), run a small controlled measurement rather than transplanting.
The laboratory's experiment protocols are reproducible and documented per axis.
