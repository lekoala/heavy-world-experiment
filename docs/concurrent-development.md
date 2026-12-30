# Concurrent Development

*What does it cost to keep correctness evidence current while the integration target changes?*

Scope: P4a evidence-maintenance preparation, independent corpus qualification and one small harness-mechanics probe. The full synchronization-policy matrix has **not** been run. This page does not contain an economic recommendation.

## The question

Moving World measured when a reusable reference artifact remains fresh across application revisions. Concurrent development adds the harder workflow boundary: while a task branch is being edited, upstream continues to change. A validation verdict, artifact fingerprint or merge result that was correct a few commits ago may no longer describe the candidate being integrated.

The P4a question is precise:

> How much validation, artifact preparation and synchronization must be repeated before the same final integration guarantee is established, and which earlier evidence can remain valid inside its declared perimeter?

That is different from asking how much development work must be rewritten. The experiment separates the two explicitly:

| Experiment | Object | Method | Status |
|---|---|---|---|
| P4a — evidence maintenance | Cost of preserving correctness evidence: validation, artifact preparation, synchronization and exact-tree verdict invalidation | Frozen deterministic mechanical corpus | Corpus qualified; one small probe executed |
| P4b — development rework | Cost of continuing implementation on obsolete assumptions, including whether earlier synchronization reduces later redesign | Scenarios whose continuation depends on what was discovered before upstream change | Open investigation; not measured |

P4b is probably the more agent-relevant question, but mechanical Git operations cannot measure cognitive reconstruction, implementation decisions, agent context loss or token cost. It is deliberately not forced into the current protocol.

## Required distinctions

The protocol keeps these properties separate:

| Property | Operational meaning |
|---|---|
| Repository freshness | Whether a branch contains the current upstream head |
| Textual merge compatibility | Whether Git can combine the edits without conflict |
| Semantic compatibility | Whether the combined tree preserves independently qualified behavior |
| Artifact freshness | Whether the reference-world artifact still represents current construction inputs |
| Validation-verdict validity | Whether a prior verdict's evidence perimeter covers the exact tree for which it is reused |
| Final integration correctness | Full validation of the actual combined candidate |

A clean merge is not semantic evidence. A branch behind upstream is not automatically incompatible. A passing validation on an earlier candidate is not evidence for a newer candidate.

## Artifact-backed validation adapter

The original integration suite seeded its worker schemas directly. P4a implements the missing experiment-local adapter:

1. construct a Moving World reference artifact at the current revision;
2. prepare each validation worker schema under the unchanged strategy-C outer transaction;
3. copy mutable rows and logical next sequence positions from the read-only artifact into that worker schema;
4. run the unchanged per-test savepoint isolation contract.

Restoration uses explicit target/source column intersections. Additive schema evolution can therefore remain operationally restorable, but successful insertion is not freshness evidence: scoped fingerprints and canonical comparison remain the validity perimeter.

## Qualified corpus

The frozen corpus applies exact, drift-sensitive operations in a disposable Git clone. Independent full artifact-backed validation verifies each discrimination cell before any economics are measured.

| Discrimination cell | Qualified result |
|---|---|
| U01/U02 unrelated documentation/presentation | validation passes; artifact fingerprint and canonical state unchanged |
| U02 selection | only `tests/Integration/presentation.test.php` is selected; no full-run widening |
| U03 independent domain change | artifact fingerprint changes conservatively; canonical artifact state unchanged |
| U04/U08/U09 artifact-input changes | artifact canonical state changes |
| U05 + T1 | textual conflict in `src/Domain/OrderService.php`; frozen resolution passes full validation |
| U06 + T2 before adaptation | clean textual merge, but full validation fails the T2 acceptance evidence |
| U06 + T2 after adaptation | full validation passes |
| U09 after first candidate validation | candidate head and artifact fingerprint change; the earlier verdict is not reusable |
| U01-U09 plus adapted T1/T2/T3 | final integrated candidate passes full artifact-backed validation |

Qualification artifact `qfinal08` passed with zero failures. The qualification itself is not a workflow measurement; the regenerated mechanics-probe artifact is `pcorrect01`.

## Small mechanics probe

The probe deliberately uses only T3 and the reduced upstream subset U01/U04/U09. It compares two synchronization shapes:

- **continuous**: synchronize after each upstream event;
- **pinned**: synchronize only at final integration.

Before either workflow starts, the harness establishes full baseline evidence at the base revision. That shared precondition is outside the per-workflow cost comparison. Intermediate validation then follows the evidence-base contract: plan first, execute a non-empty selection through exact file scopes, treat an empty plan as explicit reuse with no runner execution, and never advance evidence after a failed verdict. Artifact reuse uses the correct Moving World scoped fingerprint.

The measured subject is the small service-built Heavy World PHP/PostgreSQL application — PHP 8.4.15, PostgreSQL 18.7, `lekoala/kaly-tests` 0.16.0 and `lekoala/kaly-db` 0.3.0; the raw artifacts pin the corpus hash and dependency revisions. Both workflows end with the same final integration guarantee: 52/52 passing integration tests against the actual final candidate. Structural counts from the single serialized run were:

| Metric | Continuous synchronization | Pinned baseline |
|---|---:|---:|
| Synchronizations | 3 | 1 |
| Selection computations | 6 | 3 |
| Validation runner executions | 6 | 4 |
| Selective / full **runner invocations** | 5 / 1 | 3 / 1 |
| Subset / full-suite **executed validation scope, including final** | 3 / 3 | 2 / 2 |
| Empty-plan reuse decisions | 1 | 0 |
| Executed tests | 221 | 143 |
| Artifact constructions | 3 | 2 |
| Artifact reuses | 3 | 2 |
| Independent artifact-freshness verification | not performed | not performed |

Runner-invocation mode is not the same as executed validation scope: two continuous and one pinned selective runner invocations selected all 52 tests; after adding the final full validation, effective full-suite scopes were 3 versus 2. The validation perimeter was therefore broader than the “selective” invocation label suggests. Artifact freshness is likewise not claimed: reused artifacts are accepted by the correct Moving World scoped fingerprint, but the probe does not independently compare them with a freshly built canonical ground truth, so a zero numeric stale-reuse count would be a placeholder, not evidence.

These counts demonstrate that the harness can discriminate repeated evidence-maintenance work in the intended direction for this reduced slice. They do **not** show that pinned development is economically better: T3 has no conflict, the probe has one run rather than a median, dependent continuation rework is absent, and the full A/B/C/D matrix has not been executed.

## What this does not establish

- no workflow recommendation;
- no break-even point for synchronization frequency;
- no measurement of developer or agent cognitive rework;
- no claim that validation verdicts can be safely cached as a generic product feature;
- no evidence about large-repository merge performance.

## Evidence

- [Concurrent-development experiment protocol and artifacts](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrent-development/README.md)
- [Raw qualification artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/concurrent-development-qualification.json)
- [Raw mechanics-probe artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/concurrent-development-probe.json)
- [Moving World public report](moving-world.md)
- [Validation economics public report](validation-economics.md)
