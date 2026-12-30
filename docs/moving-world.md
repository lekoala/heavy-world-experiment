# The Moving World

*How much development work remains valid when the application itself changes?*

Scope: measured P1/P2 reference-world validity and invalidation strategies. Architectural granularity and concurrent synchronization are explicitly later phases, not inferred here.

## The question

Heavy World first showed that rebuilding a test world for every test is expensive. The next economic boundary is less obvious: **when the repository revision changes, which development artifacts actually stop being valid?**

A commit is a convenient cache key, but it is not a correctness contract. Documentation, presentation code, unrelated domain logic, fixture inputs, services used during seeding, schema shape, shared infrastructure and dependency metadata do not invalidate the same artifacts in the same way.

The motivating large PHP/Symfony/PostgreSQL application traverses roughly 5,300 files for its fingerprint, pays roughly 2.25 seconds for initial construction plus snapshot capture and roughly 528 milliseconds for a warm reset. Those figures are external motivation, not laboratory evidence. This experiment measures the mechanism in the small, public Heavy World application.

The laboratory measures that difference for a committed PostgreSQL reference world. It compares five invalidation policies across a frozen sequence of ten cumulative application revisions:

- reconstruct at every development session;
- reuse only inside the same revision;
- reuse when a broad source fingerprint is unchanged;
- reuse when explicitly scoped construction inputs are unchanged;
- never invalidate, as an intentional negative control.

A sixth variant deliberately omits one implementation input from the scoped fingerprint.

## What reuse must mean

The experiment separates four operations:

| Operation | Meaning |
|---|---|
| Construction | Build the reference world through real application services |
| Restoration | Restore mutable rows and logical sequence positions from the reference artifact |
| Invalidation | Decide that a revision may have invalidated the artifact |
| Revalidation | Compare the prepared world with independently established ground truth |

Reuse therefore involves three properties that are not equivalent:

| Property | Question |
|---|---|
| Operational usability | Can the artifact be loaded and used without structural failure? |
| Selected invariant compliance | Does it satisfy the business invariants chosen for the scenario? |
| Construction-input freshness | Does it represent the artifact that the current code and inputs would construct? |

The negative controls separate those properties deliberately: a stale artifact can be usable and pass the selected scenario while failing freshness. Ground truth is not the artifact's own fingerprint. For every revision, the harness builds a fresh world through the current code in a temporary schema, canonicalizes table shape, constraints, indexes, rows and logical sequence positions, then compares that state byte-for-byte with the world prepared by each policy.

Construction and restoration timers both include PostgreSQL connection establishment. Canonicalization and PHP process startup/autoload are outside the operation timers; canonical comparison is verification evidence, not workflow cost.

Every strategy also executes the same business scenario: check order-total and stock invariants, place an order through `OrderService`, cancel it and verify that available stock returns to its previous value. That scenario intentionally mutates the world, so later sessions exercise real restoration. Its passing is **not** accepted as evidence that the artifact is fresh.

## Measured result

Small profile, PHP 8.4.15, PostgreSQL 18.7, one machine, protocol `moving-world-1`, three independent repetitions. Structural counts are exact and stable across repetitions; timings are medians and local supporting evidence.

| Strategy | Constructions | Restorations | Valid hits | Unnecessary invalidations | Stale reuse | Bytes inspected | Workflow time |
|---|---:|---:|---:|---:|---:|---:|---:|
| Ephemeral | 20 | 0 | 0 | 15 | 0 | 0 | 11,936 ms |
| Revision-bound | 10 | 10 | 10 | 5 | 0 | 0 | 6,570 ms |
| Broad fingerprint | 9 | 11 | 11 | 4 | 0 | 28,248,136 | 6,016 ms |
| Scoped fingerprint | 8 | 12 | 12 | 3 | 0 | 4,859,800 | 5,365 ms |
| Incomplete scope | 7 | 13 | 11 | 3 | 2 | 4,693,060 | 5,030 ms |
| Unconditional reuse | 1 | 19 | 7 | 0 | 12 | 0 | 1,688 ms |

## What the artifact shows

### 1. Correct reuse is the large saving

The ephemeral policy executes 33,640 seed SQL statements and 23,280 transaction-control statements. The correct scoped policy executes 13,456 and 9,336, and avoids 12 of 20 constructions. Using the median timings, cumulative workflow time falls from 11.9 seconds to 5.4 seconds.

The precise milliseconds do not transfer. The structural shape does: reconstruction demand is multiplied by session count, while valid reuse pays restoration and validity checking instead.

PHP CPU tells a related but non-identical story: median cumulative PHP user+system time is 2.13 seconds for the ephemeral policy against 11.94 seconds of workflow wall time, and 1.01 seconds for scoped reuse against 5.36 seconds wall. PostgreSQL CPU is not attributed; SQL statement counters remain the structural database-work evidence.

### 2. Revision identity is correct but crude

The revision-bound policy never produces stale state, but it reconstructs at five revisions whose canonical world did not change. Treating every commit as invalidating everything is simple, safe and visibly wasteful.

It is also where most of the measured saving already comes from. Revision-bound reuse performs 10 constructions instead of the ephemeral policy's 20 and reduces median workflow time from 11.9 seconds to 6.6 seconds. Correct scoped reuse avoids only two additional constructions and reaches 5.4 seconds, but it depends on a trustworthy declaration of construction inputs. The incremental scoped benefit is real in this corpus; it is not automatic justification for a sophisticated dependency-analysis engine.

### 3. Scoped fingerprints reduce both work and inspection

The broad fingerprint inspects 28.25 MB across the twenty sessions; the scoped fingerprint inspects 4.86 MB — 5.8× less — and avoids the presentation-only invalidation. Scoped checking costs about 0.9 ms per session in this laboratory, versus 6.4 ms for the broad scan.

This is not yet a case for a sophisticated dependency analyzer. The scoped policy is a file-granular manifest. It still reconstructs unnecessarily when an unused method changes inside a seeding service file, when behavior-preserving infrastructure changes, and when dependency metadata changes without changing construction.

### 4. The fastest correct-looking policy can be wrong

The incomplete scoped variant appears faster than the correct scoped variant: 5.0 seconds versus 5.4 seconds. It is cheaper only because it omits `Inventory.php` from the declared perimeter. When the fixed timestamp implementation changes at r09, it reuses a stale world in both sessions.

That is the central measurement problem in artifact reuse: **missing invalidation often looks like performance**.

Unconditional reuse makes the same point more violently. It finishes in 1.7 seconds, but 12 of its 19 restorations are stale after the first data-affecting revision. Its seven early valid hits are also important: a few successful reuses do not validate the policy.

### 5. A passing test is not artifact freshness evidence

The same business validation passes even in stale negative-control sessions. The stale world is schema-compatible enough and operationally usable; it simply does not represent the current revision's reference data. Only comparison with independently constructed ground truth exposes that fact.

This distinction transfers directly to development workflows: a reused database snapshot, compiled cache or prior validation verdict may be coherent, usable and still not current.

## Break-even arithmetic

For these small-profile medians:

- one scoped cold construction costs about 571 ms;
- one restoration costs about 49 ms;
- scoped fingerprinting costs about 0.9 ms per session;
- broad fingerprinting costs about 6.4 ms per session.

If `p` is the proportion of sessions in which the artifact can be validly reused, the laboratory inequality is:

```text
p × (construction - restoration) > validity-checking cost
```

That gives a break-even valid-reuse fraction around 0.2% for the scoped policy and 1.2% for the broad policy in this corpus, before the cost of maintaining the dependency declaration. These tiny thresholds follow from expensive service-built construction. They are not universal: they rise when artifacts are cheap, coupling is broad, fingerprints traverse large trees, or dependency knowledge is incomplete.

## Transfer boundaries

The experiment supports these practical rules:

1. Treat revision identity as a conservative fallback, not as proof of invalidation.
2. Write down the inputs that construct each reusable artifact.
3. Include schema shape, deterministic data inputs, service implementations used during construction, configuration and dependency revisions in that contract.
4. Measure correct reuse separately from stale reuse.
5. Keep independent ground truth for the laboratory; in production workflows, use conservative reconstruction whenever validity cannot be established.
6. Never let reuse of a database artifact imply reuse of a test verdict, review or agent investigation.

The results do **not** prove that a generic dependency-analysis engine is worthwhile, that modular worlds are superior, or that agent reasoning can be cached. Those are separate contracts. Architectural granularity remains a later phase; the concurrent-development follow-up is documented in [the concurrent development public status report](concurrent-development.md): P4a evidence maintenance is qualified and probed, while the workflow matrix and P4b development-rework measurement remain open.

## Evidence

- [Moving World experiment evidence](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/moving-world/README.md)
- [Raw small-profile artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/moving-world.json)
- [CI probe artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/ci-moving-world.json)
- [Findings index](findings.md)
