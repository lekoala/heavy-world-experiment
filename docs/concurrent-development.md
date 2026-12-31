# Concurrent Development

*What does it cost to keep correctness evidence current while the integration target changes?*

Scope: measured P4a evidence maintenance — independent corpus qualification, one small harness-mechanics probe and the full A/B/C/D synchronization matrix. P4b development rework remains unmeasured, so this page still does not contain a general workflow recommendation.

## The question

Moving World measured when a reusable reference artifact remains fresh across application revisions. Concurrent development adds the harder workflow boundary: while a task branch is being edited, upstream continues to change. A validation verdict, artifact fingerprint or merge result that was correct a few commits ago may no longer describe the candidate being integrated.

The P4a question is precise:

> How much validation, artifact preparation and synchronization must be repeated before the same final integration guarantee is established, and which earlier evidence can remain valid inside its declared perimeter?

That is different from asking how much development work must be rewritten. The experiment separates the two explicitly:

| Experiment | Object | Method | Status |
|---|---|---|---|
| P4a — evidence maintenance | Cost of preserving correctness evidence: validation, artifact preparation, synchronization and exact-tree verdict invalidation | Frozen deterministic mechanical corpus | Corpus qualified; probe and synchronization matrix measured |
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

Qualification artifact `qfinal10` passed with zero failures. The qualification itself is not a workflow measurement; the regenerated mechanics-probe artifact is `pcorrect03`.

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

These counts demonstrate that the harness can discriminate repeated evidence-maintenance work in the intended direction for this reduced slice. They do **not** show that pinned development is economically better: T3 has no conflict, the probe has one run rather than a median, dependent continuation rework is absent, and the matrix below, not this reduced probe, carries the comparative evidence.

## Synchronization matrix

The full matrix applies all three task branches and upstream events U01-U09. Workflows A/B/C/D were repeated three times in a serialized disposable Git/PostgreSQL laboratory; structural counts were stable and the table reports medians. `Dx` is a single-run negative variant with an incomplete impact manifest, not a candidate workflow. Artifact reuse is verified independently after each workflow makespan against canonical truth freshly built at the reused revision, so verification cost does not contaminate comparative timing.

Integration is serialized as T1, then T2, then T3; accepted candidates fast-forward the target for later candidates. Every workflow preserved the same integration rule: a candidate is accepted only after full validation of its exact tree. U09 invalidated the first successful T1 candidate verdict in every workflow and that verdict was not reused. The final integration target `HEAD^{tree}` was identical across A/B/C/D in every repetition (`f8778fd78d4a1b505bd8524cf34cf16ef33685e4`), strengthening the evidence that the compared policies accomplish the same final development work; artifact freshness, task acceptance and U09 invalidation are asserted repetition by repetition rather than through medians.

| Median structural metric | A continuous | B pinned | C checkpoint | D impact-informed |
|---|---:|---:|---:|---:|
| Development synchronizations | 27 | 0 | 6 | 19 |
| Integration-candidate merges | 4 | 4 | 4 | 4 |
| Textual conflicts / resolution applications | 1 / 1 | 2 / 2 | 1 / 1 | 1 / 1 |
| Validation runner executions | 37 | 14 | 20 | 32 |
| Subset / full-suite executed validation scope | 20 / 17 | 5 / 9 | 8 / 12 | 15 / 17 |
| Executed tests | 1,323 | 596 | 760 | 1,225 |
| Empty-plan evidence reuse decisions | 4 | 0 | 0 | 1 |
| Artifact constructions | 24 | 9 | 12 | 20 |
| Artifact reuses / verified stale reuses | 10 / 0 | 5 / 0 | 5 / 0 | 9 / 0 |
| Artifact restorations into validation workers | 34 | 14 | 17 | 29 |
| Failed integration candidates | 0 | 1 | 1 | 0 |
| T2 semantic adaptation trigger | U06 development | integration | integration | U06 development |

Presentation-only validations that require no world resource do not prepare or restore the artifact; they explain the difference between validation executions and validation-worker restorations.

Median local timing was directionally consistent but remains secondary environment-dependent evidence: serialized makespans were 53.7, 18.2, 25.9 and 41.3 seconds for A, B, C and D respectively. These are laboratory workflow makespans, not parallel human waiting time.

The validation executions/tests separate the three forms of evidence work. “Necessary” is evidence-contract necessity under the frozen impact/selection perimeter, not proof that every upstream edit changed runtime behavior:

| Validation work, executions / tests | A continuous | B pinned | C checkpoint | D impact-informed |
|---|---:|---:|---:|---:|
| Necessary task-checkpoint evidence | 9 / 325 | 9 / 322 | 9 / 325 | 9 / 325 |
| Necessary declared-impact synchronization evidence | 13 / 597 | 0 / 0 | 3 / 158 | 13 / 597 |
| Potentially redundant unrelated synchronization evidence | 10 / 153 | 0 / 0 | 3 / 3 | 5 / 55 |
| Exact-tree final integration guarantee | 4 / 219 | 5 / 274 | 5 / 274 | 4 / 219 |

A and D also execute one intermediate post-adaptation validation (29 tests) because they discover the U06+T2 semantic incompatibility during development. B and C discover it on the integration candidate, so their failed candidate validation and post-adaptation full revalidation remain in the final-integration rows. The frozen adaptation is applied directly to the candidate in that path; branch redesign and dependent rework remain unmeasured P4b concerns.

### What the matrix establishes

- **Pinned development minimizes repeated evidence-maintenance work** in this corpus, but it detects the clean semantic incompatibility only at integration and reapplies the frozen T1 textual resolution twice after U09 invalidates the first candidate.
- **Checkpoint synchronization is intermediate in cost but not in semantic detection** here: its checkpoints occur before U06, so like B it discovers the T2 incompatibility only at integration. Any benefit from lower divergence is development-rework evidence, which P4a does not measure.
- **Impact-informed synchronization preserves continuous-flow early detection with less unrelated work**: D detects at U06 like A while saving 5 validation executions, 98 executed tests and 4 artifact constructions relative to A. The saving is modest because the corpus is deliberately coupling-heavy.
- **The saving depends on trustworthy impact knowledge**. `Dx`, which omits the T2→Inventory dependency, delays adaptation from U06 to U07; only the intervening shared-infrastructure event prevents integration-time discovery in this corpus.
- **Artifact reuse saves construction, not validation-worker restoration**. Each world-consuming validation still pays restoration in its worker.
- **Competent selection does not make continuous synchronization cheap**. Empty-plan evidence reuse produces four continuous reuse decisions without runner execution, yet continuous synchronization still performs 37 validations, 1,323 test executions and 24 artifact constructions.

The conditional break-even is therefore explicit: compared with B, D pays 18 additional validation executions, 629 additional executed tests and 11 additional artifact constructions to move semantic discovery from integration time to U06 during development. Whether that cost is justified depends on the avoided cost of continuing development on obsolete assumptions — the unmeasured P4b quantity.

### Evidence-base lesson

The matrix could classify validation work only because evidence state was tracked independently of the workspace Git state: successful selective validation or explicit empty-plan reuse advanced the evidence base, failed verdicts did not, and final integration verdicts remained exact-tree evidence. This supports the *evidence-base* concept as a measurement contract. It is not yet justification for a generic validation cache in `kaly-tests`; that product decision would require evidence from real development rework and application usage.


## What this does not establish

- no general workflow recommendation;
- no measurement of developer or agent cognitive/development rework, so no complete economic ranking;
- no validation-policy or artifact-policy sensitivity matrix yet;
- no claim that validation verdicts can be safely cached as a generic product feature;
- no evidence about large-repository merge performance or real upstream-change frequencies.

## Evidence

The published matrix artifact pins PHP 8.4.15, PostgreSQL 18.7, `lekoala/kaly-db` 0.3.0, `lekoala/kaly-tests` 0.16.0, `carthage-software/mago` 1.66.3, one validation worker, the small profile and the `tests/Integration` suite.

- [Concurrent-development experiment protocol and artifacts](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrent-development/README.md)
- [Raw qualification artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/concurrent-development-qualification.json)
- [Raw mechanics-probe artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/concurrent-development-probe.json)
- [Raw synchronization-matrix artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/concurrent-development-matrix.json)
- [Moving World public report](moving-world.md)
- [Validation economics public report](validation-economics.md)
