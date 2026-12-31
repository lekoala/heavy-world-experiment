---
name: heavy-world
description: Applies Heavy World evidence to audits of large PHP applications, PHPUnit feedback loops, Doctrine and SQL reads, PostgreSQL transaction boundaries, cache and artifact validity, persistent workers and input guarantees. Use when auditing or reviewing PHP applications in those areas.
---

# Heavy World for PHP applications

Identify the result and guarantees to preserve, including on failure. Before designing
a benchmark, check the [conclusions index](https://github.com/lekoala/heavy-world-experiment/blob/main/docs/findings.md#conclusions-index)
and linked report. Reuse a finding when its conditions match the application.
Probe only material uncertainties that remain. Distinguish lab evidence from
local measurements. Treat the experiment's business objects as evidence
fixtures, not as rules for the audited application: transfer the mechanism and
validity conditions, not the domain shape.

Verify equivalent results outside the timed section. Use counters to detect
excess work, fingerprints to locate repetition and traces when order matters.
Recheck timings without tracing. Instrumentation preserved rankings but
distorted cost ratios in Heavy World.

## Audit an existing application

- Check environment readiness before interpreting validation failures:
  installed dependencies, generated assets, schema and fixture compatibility.
- Identify existing mechanisms before recommending new ones. Verify their
  actual wiring and behavioral guarantees, not merely their presence in
  source code.
- Classify findings as reproduced defects, demonstrated excess work, missing
  evidence, accepted trade-offs or open hypotheses.
- Review diagnostic exemptions for ownership, scope and lifetime. A passing
  exemption governance check does not establish diagnostic coverage.
- Prefer a targeted reproduction over a speculative architectural
  recommendation.
- Report verified conformities as well as findings. Do not manufacture work
  when an existing mechanism already satisfies the required guarantees.

## Shorten the edit–test loop

- Split fixture preparation from test execution. If seeding dominates, group
  independent probes in one prepared PHPUnit process at a fixed revision.
  Force one probe to write and throw. Check the next probe starts clean.
  Restart after editing loaded classes unless reloading is proven.
- Use call graphs to prioritize tests. Widen selection for shared fixtures,
  infrastructure and dependencies through SQL. Heavy World's narrow selector
  missed two regressions whose symptoms appeared outside the edited code.
  Report what actually ran. An empty selection gives no evidence, and a
  targeted pass covers only that subset. Keep the full suite for integration.
- Before adding workers, compare absolute wall time, total CPU and fixture
  builds. Each worker may repeat the expensive setup. For browser tests,
  enter the target page directly when navigation is outside the scenario.

## Choose fixture isolation by connection

Build the reference data through real services on disposable PostgreSQL.

- **One connection, no required commits.** Seed once per worker inside an
  outer transaction. Roll back to a per-case savepoint even on failure.
- **Independent connections or real commits.** Commit the reference data
  and restore mutable tables between cases. Shared committed data without
  restoration failed 12 of 50 scenarios in the fixture experiment.
  Use bounded `TRUNCATE` only when writers cannot overlap restoration and
  all foreign keys stay within the restored tables. Otherwise review the
  [ordered `DELETE` protocol](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/cross-process-isolation/README.md)
  with writer coordination.

Compare all mutable rows with a fresh build. If generated IDs matter, test
the next values separately. With `CACHE 1`, Heavy World restored them using
transactional `ALTER SEQUENCE ... RESTART`. A `setval()` change survives rollback.

## Reuse development artifacts across revisions

- Treat the commit hash as a conservative fallback, not as proof that every
  artifact is invalid. In the measured corpus simple revision-bound reuse
  already captured most reconstruction savings; scoped invalidation added a
  smaller saving and depends on trustworthy dependency knowledge. Write down
  the artifact's construction inputs: schema, seed data, services used during
  construction, configuration and dependency revisions.
- Separate operational usability, selected business-invariant compliance
  and construction-input freshness. Revalidate correctness independently of
  reuse. In Heavy World, a passing order/cancellation scenario still ran on
  stale snapshots; canonical comparison with a fresh service-built world was
  the freshness evidence.
- Report correct reuse separately from stale reuse. Unconditional reuse was
  the fastest policy and stale in 12 of 19 restorations; an incomplete scoped
  fingerprint looked faster than the correct one only because it omitted a
  data-affecting implementation input.
- Prefer conservative reconstruction when validity cannot be established. Do
  not let reuse of a database snapshot imply reuse of a test verdict, review
  or prior agent investigation.
- When a reference artifact feeds integration validation, keep the artifact
  read-only and copy its rows plus logical next sequence positions into each
  isolated worker schema under that worker's rollback contract. Additive schema
  evolution can remain operationally restorable through explicit column
  intersections, but insertion success is not freshness evidence.
- Separate evidence-maintenance cost (validation, synchronization and artifact
  preparation repeated to keep proofs current) from development-rework cost
  (work redone because implementation assumptions became obsolete). Mechanical
  Git corpora can measure the first; they do not measure the second or agent
  cognitive cost.
- When upstream changes during branch development, track intermediate validation
  evidence through an explicit evidence base rather than equating it with the
  workspace Git state: advance it only after successful scoped validation or an
  explicit empty-perimeter reuse decision, never after failure, and keep final
  integration verdicts exact-tree. Compare final integration Git trees across
  compared workflows, or document intentional differences, and enforce correctness
  guarantees repetition by repetition rather than through medians. In Heavy
  World's P4a matrix pinned development minimized repeated validation/artifact
  work but detected semantic incompatibility only at integration; impact-informed
  synchronization preserved early detection with less unrelated work than
  continuous synchronization. Do not turn this into a workflow or validation-cache
  recommendation without development-rework evidence.

## Decide who owns atomicity

- For one all-or-nothing use case, let its services join the transaction.
  To catch a PostgreSQL statement error and continue, establish a savepoint
  first and roll back to it before the next statement (`25P02` otherwise).
- **All writes deferred to one Doctrine flush.** The flush already groups
  those writes atomically. DBAL 4 adds a savepoint pair when nested.
  After a pre-flush exception with pending changes, discard the dirty
  EntityManager before another flush can persist abandoned work.
- **Immediate SQL mixed with ORM writes.** If both must succeed together,
  wrap the SQL and flush in one transaction on the same connection.
  Inject failure between them and check committed state from another connection.
  Transaction counters alone miss autocommitted writes.
- **Concurrent updates to contended quantities or capacity.** Use a guarded
  relative update and check the affected row count. In Heavy World's
  guarded-update probe, two absolute writes could satisfy a `CHECK` while
  losing an update. Verify the final delta against successful operations.
  For hot rows, move independent work outside the lock and count successful
  commits per second, retries and operations that exhaust their retry budget.
- **Repetitive inserts.** Measure statement reuse at fixed transaction size.
  Vary commit frequency independently. A multi-row insert changes which rows
  fail together.

## Explain expensive reads before caching

- Count logical reads above memoization and SQL executions below it.
  In Heavy World's multi-collection read probe, memoization hid 104 reads
  behind 4 queries. Explicit reuse needed only 4 reads for the same 4 queries.
  Vary page size to distinguish per-item queries from legitimate batches.
- For summaries, project just the required aggregates. For independent
  to-many collections, compare a fetch join with grouped loading at identical
  output. Count rows and logical payload bytes. In a separate multi-collection
  representation probe, one join returned 3,000 rows versus 1,400 across three
  queries. For Doctrine, also inspect identity-map retention after releasing
  the result.
- For rendered output, compare cache I/O and rebuilds against optimized
  uncached rendering at realistic mutation rates. Heavy World's filesystem
  fragment cache still ran the SQL and cost more even with zero mutations.

## Check state that survives reuse

- **Request-local cache under READ COMMITTED.** Compare with uncached reads
  after a cached miss followed by creation, and after updating through one key
  then reading through an alias. Invalidate affected aliases and derived results
  on write.
  Exercise write → cached read → rollback → read for both full transactions
  and savepoints. Discarding the scoped cache on either rollback passed both probes.
  If external commits must be visible immediately, bypass the cache for
  mutable reads unless external invalidation is proven.
- **Persistent PHP workers.** Vary connection reuse and application reuse
  independently. Send user A → user B → anonymous → write then throw → A
  through one verified worker. Check identity, authorization, cached output,
  callbacks, static state and open transactions. Confirm from a separate
  connection that the failed write left no committed row. On reset failure,
  retire the worker and verify its replacement.

## Review a supposedly redundant runtime check

Trace the declared type to the code that validates it at runtime. Inject
invalid input even when static analysis is clean. Then invalidate the guarantee
after validation: mutate a validated representation or consume it outside its
trust perimeter. In Heavy World, mutable validated arrays propagated a
post-validation breach while a readonly DTO blocked it. If only one consumer
requires a batch-level invariant, keep that check there rather than promoting
it to a global input contract.
