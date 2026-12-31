# Concurrent development economics — P4a evidence-maintenance matrix

Status: **P4a corpus, artifact-validation adapter, independent qualification, small mechanics probe and full A/B/C/D synchronization matrix are implemented and measured**. The matrix uses three independent repetitions for the valid workflows and preserves the negative controls. It measures evidence maintenance only: it is not a P4b development-rework measurement and not a workflow recommendation. P3 architectural granularity remains deliberately deferred.

## P4a/P4b separation

| Experiment | Object | Method | Status |
|---|---|---|---|
| P4a — evidence maintenance | Cost of preserving correctness evidence: validation, artifact preparation, synchronization and exact-tree verdict invalidation | Deterministic mechanical corpus in this directory | Corpus qualified; probe and full synchronization matrix executed |
| P4b — development rework | Cost of continuing development on obsolete assumptions, including whether earlier resynchronization reduces later rework | Scenarios whose continuation depends on what the developer/agent discovered before upstream change | Not implemented; requires separate investigation |

P4a can answer how much validation, preparation and synchronization must be repeated while preserving the same final guarantee. It cannot answer the economically distinct P4b question: mechanical checkpoint application does not model cognitive reconstruction, changing implementation decisions, agent context loss or token cost. P4b is likely the more agent-relevant question, but it is deliberately not forced into the present protocol.

## Research question

**What is the economic cost of maintaining correctness evidence while the integration target changes concurrently with ongoing development?**

Operational form:

> When upstream changes occur during scripted development tasks, how much synchronization, validation, artifact preparation and incompatibility-resolution work must be repeated before the same final integration guarantee is established, and which previously established evidence can remain useful without being silently overextended?

The experiment must establish something more than counting Git commands or test executions. Its useful output is the cost structure of keeping evidence current: which work is new, which work is repeated unchanged, and which apparent savings are only missing correctness evidence.

## Required distinctions

These properties are measured separately:

| Property | Operational meaning in this protocol |
|---|---|
| Repository freshness | Whether a task branch contains the current upstream head |
| Textual merge compatibility | Whether `git merge` can combine upstream and task edits without a conflict |
| Semantic compatibility | Whether the combined tree preserves the independently qualified integration behavior |
| Artifact freshness | Whether the reference-world artifact still represents the current construction inputs, using Moving World canonical comparison |
| Validity of local test evidence | Whether a prior verdict's recorded evidence perimeter covers the tree and inputs for which it is being reused; final candidates require exact-tree evidence |
| Final integration correctness | The full validation verdict for the actual combined candidate at the actual upstream head |

A branch behind its target is not automatically semantically incompatible. A clean textual merge is not semantic evidence. A passing test on an earlier candidate is not evidence for a newer candidate.

## Feasibility assessment

P4 is feasible as a small controlled increment because most instruments already exist:

- validation-economics exact-edit corpora, isolated Git worktrees, hardlink-copied `vendor`, verdict classification and structured runner events;
- the conservative `tests/selection.php` dependency map for competent intermediate validation;
- Moving World reference-artifact construction/restoration, scoped input fingerprints, logical sequence restoration and canonical ground truth;
- disposable PostgreSQL schemas and structural SQL/transaction counters;
- deterministic business invariants and service-built fixture data.

The original integration suite did **not** consume the Moving World artifact: `tests/resources.php` created a worker schema and seeded it through `SharedWorld`. This increment implements the thin experiment-local adapter in `src/Infra/ReferenceArtifactRestore.php` and the `HEAVY_WORLD_REFERENCE_ARTIFACT_SCHEMA` branch of `src/Infra/SharedWorld.php`. Its frozen contract is:

1. prepare the workflow/task artifact schema through the Moving World construction/snapshot mechanism before validation;
2. create each validation worker schema as usual and begin the same outer transaction used by strategy C;
3. instead of seeding, copy mutable rows and logical next sequence positions from the artifact's committed reference tables into that worker schema;
4. run the unchanged per-test savepoint isolation contract and roll the worker transaction back at release.

The artifact schema itself is read-only for validation workers. Artifact construction happens when the scoped fingerprint changes and the planned validation scope actually requires a world resource; a presentation-only selective validation does not prepare the database artifact. Restoration into each validation worker is measured as validation preparation. `tests/assert-reference-artifact-adapter.php` verifies copied rows, logical next sequence positions and one service-level order/cancel scenario inside the restored worker world. Restoration uses explicit target/source column intersections, so additive schema evolution remains operationally restorable while fingerprint/canonical evidence — not mere insertion success — decides correctness. Without this adapter, artifact reuse would be an unused side measurement and the economics would be artificial.

The other hard part is discriminating synchronization frequency from validation policy, artifact reuse, coupling and conflict-resolution cost. A small qualification probe is therefore mandatory before measurement. If the matrix below cannot be qualified as written, or if the artifact-validation adapter cannot preserve isolation, the full implementation should not proceed with a non-discriminating corpus.

## Simulation model

The laboratory simulates concurrent development without autonomous agents:

1. an upstream branch evolves through a frozen sequence of exact-edit commits;
2. three task branches evolve through frozen checkpointed edit sequences;
3. task and upstream worktrees are isolated copies of the same base revision, with `vendor` hardlink-copied rather than symlinked;
4. a synchronization is a merge of the current upstream head into a task worktree;
5. a textual conflict is resolved by the frozen resolution edits belonging to that corpus cell, never by an improvised agent decision;
6. an integration candidate is a separate merge of the task branch into the current upstream head;
7. final integration validation always runs against the actual combined candidate. A passing candidate is accepted as the new upstream head only if that head is unchanged at acceptance; no workflow may reuse a candidate verdict after the upstream head changes.

Artifact schemas are keyed by workflow, task and repetition. Tasks never share a mutable reference-artifact schema, so cross-task contamination cannot masquerade as reuse evidence. Artifact freshness is evaluated against the tree in which validation runs: an upstream change that has not been synchronized does not invalidate the pinned tree's local artifact. The same logical artifact may later serve the integration candidate only when its scoped construction-input fingerprint still matches that combined tree; branch or revision identity alone is neither reuse evidence nor automatic invalidation.

The event schedule is deterministic rather than a realistic distribution of human timing. Mechanical edit application is treated as zero-cost implementation work: the experiment measures synchronization, evidence acquisition and artifact preparation, not cognitive cost.

## Validation evidence contract

The canonical final integration validation is the repository's kaly integration suite at the small profile in the candidate worktree, using the frozen P4 resource adapter described above:

```sh
HEAVY_WORLD_PROFILE=small HEAVY_WORLD_STRATEGY=c \
  php vendor/bin/kaly-tests --bootstrap=vendor/autoload.php --tests=tests/Integration
```

Task acceptance coverage is committed into `tests/Integration` by the task branches, so final validation needs no separate framework-specific probe. PHPUnit is not a second final gate in this experiment: runner choice is not the variable being measured.

Intermediate validation may be selective, but its evidence baseline must be explicit. The evidence-base tree is the newest tree for which the workflow holds complete intermediate coverage under the declared perimeter. It advances after a successful selective execution, or after an explicit empty-plan reuse decision; a failed verdict is defect evidence but never advances correctness coverage. The next intermediate selection uses:

```sh
php vendor/bin/kaly-tests plan --tests=tests/Integration \
  --changed=<evidence-base-tree>
```

Using the Git merge-base instead of the evidence-base tree is a protocol violation: after an upstream merge, the merge-base advances even though the task has not yet established evidence against that newly merged upstream state. Workflows use merges rather than rebases so the evidence-base tree remains an ancestor available as the `--changed` reference. Selection widens to the full suite when the prepared `tests/selection.php` rules touch schema, fixtures, shared infrastructure or unmapped inputs.

If the plan selects tests, the workflow executes exactly that plan with `php vendor/bin/kaly-tests`; a successful run advances the evidence base because the new selection plus previously unaffected evidence covers the current tree under the declared perimeter. If it selects nothing because the delta is inert documentation or outside every declared input perimeter, no runner execution is counted, the previous intermediate evidence remains useful only for its recorded perimeter, and the evidence base can advance on that explicit reuse decision. This experiment-local evidence contract is not a generic validation cache: the evidence-base tree is recorded for provenance, while the validity key contains the selection result, mapped input fingerprint, fixture/artifact fingerprint and runner revision — not raw revision identity. Final integration validation is always exact-tree and full-scope; no intermediate selective verdict is an integration proof.

## Proposed frozen corpus

### Task branches

Each task has three checkpoints. Checkpoint edits are cumulative and fixed before measurement.

| Task | Shape | Intended coupling |
|---|---|---|
| T1 — order-total internals | Behavior-preserving refactor of the accumulator and line-total block in `src/Domain/OrderService.php` | Textual overlap with upstream U05 on the same initial lines |
| T2 — movement-reason report | Additive `src/Domain/StockMovementReport.php` plus acceptance coverage summarizing stock movements by the existing `reserve`/`release` reason keys | Semantic coupling with upstream U06, which renames those reason keys in `src/Domain/Inventory.php`; no textual overlap because T2 adds a separate file |
| T3 — catalog count projection | Additive active-product count projection in `src/Domain/ProductCatalog.php` plus acceptance coverage | Independent control: no upstream edit intentionally overlaps its implementation |

Task acceptance probes are part of integration validation. A behavior-preserving task must not change existing business invariants; an additive task must add explicit acceptance evidence rather than being accepted merely because old tests pass. The prepared base revision contains a narrow presentation acceptance probe and an explicit `tests/selection.php` mapping. The implemented corpus uses the already isolated `src/RuntimeShift/TemplateRenderer.php` seam rather than extracting a new `src/Ui/ServerView.php` from `bin/server.php`; this is a deliberate base-preparation substitution because the existing seam is enough to keep U02 narrow. A server-entrypoint extraction remains possible future work but is not required for the mechanical P4a probe. That preparation prevents the presentation-only upstream edit from becoming an unclassified full-run strawman.

T1 checkpoint one is the only checkpoint that touches the initial accumulator lines targeted by U05. Its later checkpoints touch only newly introduced or non-overlapping regions. This constraint keeps exact-edit application possible after the frozen U05 resolution instead of letting harness mechanics decide the outcome.

### Frozen event schedule

The schedule is a deterministic interleaving, not a simulation of human time:

1. create the three task branches from the same base revision;
2. apply checkpoint one of T1, T2 and T3;
3. apply U01 and U02 upstream;
4. apply checkpoint two of T1, T2 and T3;
5. apply U03, U04 and U05 upstream;
6. apply checkpoint three, the completion checkpoint, of T1, T2 and T3;
7. apply U06, U07 and U08 upstream;
8. integrate tasks in the fixed order T1, T2, T3;
9. commit U09 immediately after the workflow's first successful full validation of an integration candidate, before that candidate can be accepted and before any further integration step.

C's two synchronization points are after step 4 and before step 6. A synchronizes every active task branch after every upstream commit, including U06-U08 before integration. B synchronizes only during integration. D synchronizes at the same points as C plus immediately after an upstream event whose declared impact intersects a task manifest; that decision is per task branch, so an impact relevant only to T1 does not synchronize T2 or T3.

The integration order is fixed only to make U09 reproducible; it is not a claim that real tasks complete serially. A task branch becomes inactive only after its candidate is accepted into upstream, so no workflow is charged for synchronizing completed work. If the first candidate fails, U09 is inserted after the first later successful candidate verdict in the same workflow run.

### Upstream sequence

The classes below are qualification hypotheses, not ground truth. Independent qualification must verify them.

| Event | Change class | Proposed subject | Intended discrimination |
|---|---|---|---|
| U01 | documentation only | append a non-behavioral architecture note | repository freshness changes; no semantic, artifact or validation impact |
| U02 | presentation-only code | change the existing `src/RuntimeShift/TemplateRenderer.php` heading and its narrow presentation acceptance expectation | artifact remains fresh; narrow validation evidence changes without forcing a full-suite strawman |
| U03 | independent domain behavior | change `CustomerRegistry::all()` ordering and its upstream acceptance expectation | artifact remains canonically fresh while revision-local validation evidence must not be silently reused |
| U04 | reference-world input | change the deterministic product-price formula in `fixtures/WorldSeeder.php` | artifact becomes stale; semantic application behavior otherwise remains valid |
| U05 | textual conflict | refactor the same initial `OrderService` accumulator lines differently from T1 | textual incompatibility without intended semantic incompatibility after the frozen resolution |
| U06 | semantic conflict | rename stock-movement reason keys in `Inventory` and update upstream expectations | clean textual merge with T2 but incompatible combined behavior |
| U07 | shared infrastructure | behavior-preserving comment/ownership change in `WorldSchema` | selection widens conservatively through `src/Infra`; Moving World scoped construction inputs remain unchanged because worker-schema lifecycle is not an artifact input |
| U08 | schema evolution | add nullable `products.description` | artifact schema-shape invalidation and adapter column-intersection discrimination |
| U09 | indirect artifact input after a candidate verdict | change `Inventory::FIXED_TIME` after the first validated integration candidate | candidate-verdict invalidation plus artifact invalidation immediately before final integration |

### Event ordering constraint

The first checkpoint of T1 and T2 is applied before U05/U06 respectively. This keeps conflict exposure independent of synchronization timing: continuous synchronization cannot avoid the controlled conflicts merely by merging before the task exists, and pinned synchronization cannot be assigned a different conflict shape.

U09 is a scripted protocol beat injected after each workflow's first validated integration candidate. This is not a claim about realistic upstream timing; it is the controlled negative case required to prove that candidate verdicts are revision-bound.

### Required qualification matrix

Before measurement, an independent qualifier must establish at least these outcomes:

| Combination | Textual merge | Semantic/full validation | Artifact canonical state |
|---|---|---|---|
| U01 upstream alone | not applicable | passes full integration validation | canonical artifact unchanged |
| U02 upstream alone | not applicable | passes full integration validation | canonical artifact unchanged |
| U03 upstream alone | not applicable | passes full integration validation with its updated expectation | canonical artifact unchanged |
| U04 upstream alone | not applicable | passes full integration validation | canonical artifact changed |
| U05 upstream alone | not applicable | passes | unchanged unless artifact inputs otherwise changed |
| T1 alone at baseline | not applicable | passes | task-defined input state |
| U05 + T1 after frozen resolution | conflict before resolution | passes | qualified independently |
| U06 upstream alone | not applicable | passes with upstream expectations | qualified independently |
| U07 upstream alone | not applicable | passes full integration validation | canonical artifact unchanged |
| U08 upstream alone | not applicable | passes full integration validation | canonical artifact shape changed |
| T2 alone at baseline | not applicable | passes with task acceptance probe | qualified independently |
| U06 + T2 without semantic adaptation | clean textual merge | fails the T2 acceptance evidence | qualified independently |
| U06 + T2 after frozen semantic adaptation | clean textual merge | passes | qualified independently |
| U09 after first candidate validation | clean or previously resolved merge | prior candidate verdict is not accepted; full validation reruns | artifact is stale under the Moving World perimeter |
| U01-U09 plus all adapted tasks | sequential clean or frozen-resolution merges | passes full integration validation | final canonical artifact qualified independently |

The independent qualifier uses full integration validation for correctness outcomes. A separate structural selection probe must also verify that U02 selects the narrow presentation evidence rather than widening to the full suite; that probe is selection mechanics, not independent correctness proof.

If U05 does not conflict, U06 textually conflicts, or the semantic-negative cell passes for an accidental reason, the corpus is non-discriminating and measurement stops for redesign.

## Comparison workflows

All valid workflows use the same task edits, upstream sequence, intermediate validation machinery, artifact-reuse policy and final integration guarantee. They differ only in synchronization policy.

| Workflow | Synchronization policy |
|---|---|
| A — Continuous synchronization | merge every upstream event into every active task branch, then run the common competent intermediate validation policy |
| B — Pinned baseline | develop against the initial upstream head; synchronize only when the completed task is integrated |
| C — Checkpoint synchronization | synchronize at frozen task checkpoints, after checkpoint two and before the completion checkpoint |
| D — Impact-informed synchronization | synchronize early when the frozen declared impact policy intersects the upstream change; otherwise synchronize at checkpoints |

D is advisory, not an oracle. Its initial manifest is file/dependency based:

- T1 depends on `OrderService`, `Inventory`, transaction-boundary infrastructure, schema and fixture inputs;
- T2 depends on `Inventory` movement semantics, schema and fixture inputs;
- T3 depends on `ProductCatalog`, schema and fixture inputs;
- shared infrastructure and schema changes are conservatively relevant to every task.

A separate negative variant, `Dx`, omits the T2→`Inventory` semantic dependency. It exists to demonstrate what happens when impact knowledge is incomplete; it is not a valid competing workflow.

## Fairness controls

1. **Same final guarantee.** Every workflow runs full integration validation and task acceptance probes against the actual combined candidate.
2. **No strawman continuous synchronization.** Intermediate validation uses the best available common policy: conservative selection through the prepared validation-economics map against the evidence-base tree, widening to the full suite when schema, fixture or shared infrastructure inputs change. Full-suite repetition is not imposed merely to make continuous synchronization lose.
3. **No weakened pinned baseline.** B uses the same intermediate validation competence on its pinned tree; only synchronization timing changes.
4. **Artifact policy held constant.** The reference artifact uses the correct Moving World scoped fingerprint, never unconditional reuse, in valid workflows.
5. **Conflict resolution is deterministic.** Frozen resolution and semantic-adaptation edits are counted as resolution work. No workflow invents a better resolution.
6. **Coupling reported by class.** Results are reported for unrelated, artifact-invalidating, textual-conflict, semantic-conflict and post-validation-upstream events before being aggregated.
7. **No hidden verdict reuse.** Intermediate evidence records its upstream head, task tree state, selection perimeter, mapped input fingerprint and artifact fingerprint. It may be reused only inside that declared perimeter; final candidate verdicts remain exact-tree evidence.

## Separating the variables

The primary A/B/C/D matrix holds validation and artifact policies constant so synchronization frequency is the changing variable. Bounded sensitivity probes isolate other variables instead of folding them into the main comparison:

- validation sensitivity: repeat a reduced matrix with full-suite intermediate validation versus conservative selection for A and C;
- artifact sensitivity: repeat a reduced matrix with ephemeral reconstruction, revision-bound reuse and correct scoped reuse for C;
- impact sensitivity: compare D with the incomplete `Dx` negative variant;
- coupling sensitivity: report the corpus slices separately rather than averaging away the difference between independent and conflicting changes.

This design avoids attributing savings to synchronization frequency when they actually come from weaker validation or stale artifact reuse.

## Metrics

### Structural metrics

- upstream events;
- synchronization attempts, clean merges and textual conflicts;
- semantic incompatibilities detected before or at integration;
- validation selection computations, runner executions and executed test counts;
- repeated validations: executions whose tree/input/evidence perimeter is unchanged;
- intermediate verdicts validly reused because an upstream or task delta stays outside their declared evidence perimeter;
- reference-world constructions, restorations and stale-reuse negative-control hits;
- failed integration candidates;
- frozen conflict-resolution and semantic-adaptation edit applications;
- discarded or repeated mechanical edit applications, when objectively attributable to synchronization.

### Economic metrics

- cumulative validation selection and execution time, with PHP user+system CPU separated from wall time;
- artifact construction/restoration time and PHP user+system CPU;
- synchronization cost, measured from merge start to a clean resolved worktree and excluding validation;
- time to first executable verdict and time to first defect-relevant verdict, reusing validation-economics event semantics;
- time to successful integration per task;
- total completion time across the three tasks, defined as serialized laboratory makespan from the first task checkpoint to final accepted integration rather than parallel human calendar time.

Structural counts are primary. Wall and CPU timings are local supporting evidence. PostgreSQL CPU is not attributed; database work remains represented by SQL and transaction counters. Medians require at least three independent repetitions; single-run probes are labelled as probes.

### Evidence-cost separation

Every validation and artifact operation records whether it is:

- **new evidence**: the candidate, input perimeter or verdict-relevant selection changed;
- **repeated unchanged evidence**: the same operation is re-executed although its declared inputs are unchanged;
- **invalid evidence reuse**: a prior result is used outside its recorded perimeter (a protocol violation in valid workflows and a measured outcome only in negative controls).

## Negative controls

The measured artifact must preserve these controls:

1. unconditional artifact reuse becomes stale after U04/U08/U09 even when business smoke scenarios still pass;
2. a clean U06+T2 merge still fails semantic acceptance before adaptation;
3. reusing the first candidate verdict after U09 is rejected as revision-invalid evidence;
4. `Dx` misses or delays the T2 semantic impact because its dependency manifest is incomplete;
5. a workflow that skips final integration validation is invalid by construction and is not included in workflow comparisons.

## Measurement boundaries and limitations

- Mechanical edit application is not developer work. The experiment cannot measure cognitive reconstruction, reasoning quality, token consumption or agent context loss. Because task continuations are frozen, it also cannot measure how earlier discovery would have changed later implementation decisions.
- The upstream event schedule is deterministic and intentionally adversarial enough to discriminate policies; it is not a frequency distribution of real projects. Events are interleaved at operation boundaries, so mid-validation upstream invalidation is represented only by the controlled U09 candidate case, not measured as asynchronous timing.
- Git merge cost in this small repository is a structural synchronization counter, not evidence about large-repository merge performance.
- File/dependency impact manifests are incomplete by nature. D is only as trustworthy as its declared perimeter, exactly like Moving World scoped fingerprints.
- Textual conflict resolution is scripted. The cost of deciding a resolution is outside scope; only reapplying/revalidating the deterministic resolution is measured.
- The first implementation should reuse the existing integration suite and task acceptance probes rather than create a generic validation-cache or orchestration platform.

## Implemented qualification and small probe

The implementation is experiment-local and intentionally not a generic validation-cache or orchestration framework:

- `corpus.php` freezes the exact upstream/task operations, checkpoint positions, textual-resolution policy and semantic adaptation;
- `qualify.php` independently applies the corpus in a disposable Git clone, runs full artifact-backed integration validation, verifies the U05 textual conflict, the clean-but-failing U06+T2 semantic negative control, the post-validation U09 candidate invalidation and the final integrated candidate;
- `probe.php` first establishes full baseline evidence at the base revision (outside per-workflow cost summaries), then runs one task (T3) through two synchronization workflows (`continuous` and `pinned`) with the evidence-base validation contract and correct Moving World scoped artifact reuse;
- raw outputs are `benchmarks/results/concurrent-development-qualification.json` and `benchmarks/results/concurrent-development-probe.json`.

Qualification passed with zero failures. Its discriminating cells are:

| Check | Qualified outcome |
|---|---|
| U01/U02 | validation passes; artifact fingerprint and canonical state unchanged |
| U02 selection | only `tests/Integration/presentation.test.php` is selected; no full-run widening |
| U03 | artifact fingerprint changes conservatively because `CustomerRegistry` is a declared input, while canonical artifact state is unchanged |
| U04/U08/U09 | artifact canonical state changes |
| U05+T1 | textual conflict in `src/Domain/OrderService.php`; frozen resolution passes full validation |
| U06+T2 before adaptation | clean textual merge; full validation fails the T2 acceptance evidence |
| U06+T2 after adaptation | full validation passes |
| U09 after first candidate validation | candidate head and artifact fingerprint change; the earlier verdict is not reusable |
| U01-U09 plus adapted T1/T2/T3 | full artifact-backed integration validation passes |

The single mechanics probe used the reduced upstream subset U01/U04/U09 and T3 only. Both workflows ended with the same final guarantee: 52/52 passing integration tests against the actual final candidate. Structural probe counts were:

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

The probe first runs a full baseline validation so selective checkpoint evidence extends a verified base rather than an assumed one; this baseline is shared workflow input and is excluded from the comparative counts. It then computes a plan first; a non-empty plan is executed through an exact file-scope filter rather than recomputing changed-file selection inside the runner, while an empty plan is an explicit reuse decision with no runner execution. Runner-invocation mode is reported separately from executed validation scope because selective invocations can select the full 52-test suite: that happened twice in continuous and once in pinned before the final full validation. Artifact freshness is not independently verified in this probe: reuse is accepted by the correct Moving World scoped fingerprint, but no fresh canonical ground truth is built for reused artifacts, so a zero numeric stale-reuse count would be a placeholder, not evidence. These counts show only that the harness discriminates evidence-maintenance work in the intended direction for this reduced slice. They are not a conclusion that pinned development is economically better: the probe has no conflicts in T3, no dependent continuation rework, no repetitions and no median. Wall timings are in the raw JSON as local supporting evidence only.

## Measured synchronization matrix

`matrix.php` implements the frozen three-task interleaving and the four valid workflows. It also runs the `Dx` incomplete-impact negative variant once. The valid workflows were measured in three independent serialized repetitions; structural counts were stable across repetitions and the values below are medians. The raw artifact is `benchmarks/results/concurrent-development-matrix.json` (`mfinal05`). `Dx` is a control, not a candidate workflow.

The matrix strengthens the probe boundary in two ways:

- artifact reuse freshness is independently verified after each workflow makespan by comparing the reused artifact digest with a canonical artifact freshly built at the reused revision, so verification constructions do not contaminate comparative timing;
- validation-worker artifact restoration is reported from the runner's `SharedWorld` acquisition resource statistics, while validation/selection CPU is PHP child-process user+system time. PostgreSQL CPU remains unattributed.

The shared baseline establishes initial evidence but does not initialize a task artifact cache: artifact state remains workflow/task/repetition scoped as frozen above. Integration is serialized as T1, then T2, then T3. Each accepted candidate fast-forwards the integration target, so later candidates merge into a target that already contains earlier accepted tasks; those target movements are part of candidate construction, not additional external upstream synchronization events. Every workflow accepted all three tasks only after exact-tree full validation of the actual integration candidate. U09 invalidated the first successful T1 candidate verdict in every workflow, forcing a new candidate rather than verdict reuse. Each repetition summary records the final integration target's `HEAD^{tree}`; artifact assertions compare those trees across A/B/C/D and check artifact freshness, task acceptance and U09 invalidation repetition by repetition. In this artifact all four valid workflows end at the same tree (`f8778fd78d4a1b505bd8524cf34cf16ef33685e4`) in every repetition. Medians aggregate cost and performance, never correctness guarantees.

| Median structural metric | A continuous | B pinned | C checkpoint | D impact-informed |
|---|---:|---:|---:|---:|
| Development synchronizations | 27 | 0 | 6 | 19 |
| Integration-candidate merges | 4 | 4 | 4 | 4 |
| Textual conflicts / resolution applications | 1 / 1 | 2 / 2 | 1 / 1 | 1 / 1 |
| Selection computations | 37 | 9 | 15 | 29 |
| Validation runner executions | 37 | 14 | 20 | 32 |
| Selective / full runner invocations | 33 / 4 | 9 / 5 | 15 / 5 | 28 / 4 |
| Subset / full-suite executed validation scope | 20 / 17 | 5 / 9 | 8 / 12 | 15 / 17 |
| Empty-plan evidence reuse decisions | 4 | 0 | 0 | 1 |
| Executed tests | 1,323 | 596 | 760 | 1,225 |
| Artifact constructions | 24 | 9 | 12 | 20 |
| Artifact reuses | 10 | 5 | 5 | 9 |
| Artifact restorations into validation workers | 34 | 14 | 17 | 29 |
| Verified stale artifact reuses | 0 | 0 | 0 | 0 |
| Invalidated final-candidate validations after U09 | 1 | 1 | 1 | 1 |
| Failed integration candidates | 0 | 1 | 1 | 0 |
| T2 semantic adaptation trigger | U06 during development | integration candidate | integration candidate | U06 during development |

Three presentation-only validation executions in A, C and D require no world resource. The matrix does not prepare or restore the artifact for those validations; this is why validation executions exceed artifact restorations in those workflows. B has no such intermediate presentation-only validation.

Median local timing/CPU evidence is consistent with the structural ordering but remains environment-dependent. Times are seconds in the serialized laboratory makespan; validation+selection CPU is PHP child-process user+system time and excludes PostgreSQL CPU:

| Median timing metric (seconds) | A continuous | B pinned | C checkpoint | D impact-informed |
|---|---:|---:|---:|---:|
| Validation selection wall | 8.0 | 1.9 | 2.9 | 5.9 |
| Validation execution wall | 16.2 | 6.4 | 9.0 | 13.0 |
| Validation+selection PHP CPU | 15.8 | 4.9 | 7.4 | 12.5 |
| Artifact construction wall, operation boundary | 20.9 | 7.2 | 9.0 | 15.0 |
| Artifact restoration wall inside validation workers | 4.7 | 1.9 | 2.3 | 3.7 |
| Git synchronization wall, excluding validation | 0.9 | 0.1 | 0.3 | 0.6 |
| Serialized workflow makespan, including laboratory branch setup | 53.7 | 18.2 | 25.9 | 41.3 |

Artifact construction wall uses the same worker-reported operation boundary as Moving World, excluding canonical/business verification; full process wall remains in the raw events and in the serialized makespan. Aggregate median-workflow timing implies approximately 0.75-0.87 seconds per artifact construction and 0.128-0.139 seconds per validation-worker restoration. Reuse therefore avoids the larger construction cost but never makes world-consuming validation free.

Repetition-level makespans were A 56.3/53.7/52.1, B 18.2/18.1/19.6, C 27.4/25.9/22.7 and D 42.2/41.3/40.0 seconds. These are not parallel human calendar times and must not be read as developer waiting time; workflow execution order is fixed, so database/filesystem cache ordering effects remain possible. They are supporting local evidence behind the structural counts.

Validation work is separated into the three economic forms plus the explicit semantic-adaptation case. Here “necessary” means necessary to maintain coverage under the frozen impact/selection perimeter, not proof that every upstream edit changed runtime behavior; conservative shared-infrastructure amplification remains visible in the coupling-class breakdown. These are execution/test-count pairs; a full execution is classified as a whole, so tests inside a conservatively widened execution are not subdivided:

| Validation work classification | A continuous | B pinned | C checkpoint | D impact-informed |
|---|---:|---:|---:|---:|
| Necessary task-checkpoint evidence | 9 / 325 | 9 / 322 | 9 / 325 | 9 / 325 |
| Necessary declared-impact synchronization evidence | 13 / 597 | 0 / 0 | 3 / 158 | 13 / 597 |
| Necessary intermediate semantic-adaptation validation | 1 / 29 | 0 / 0 | 0 / 0 | 1 / 29 |
| Potentially redundant unrelated synchronization evidence | 10 / 153 | 0 / 0 | 3 / 3 | 5 / 55 |
| Exact-tree final integration guarantee | 4 / 219 | 5 / 274 | 5 / 274 | 4 / 219 |

B and C have no separate intermediate adaptation validation because the U06+T2 semantic incompatibility is discovered on the integration candidate; the failed candidate validation and the post-adaptation full revalidation remain inside the final-integration category. In that integration-time path the frozen mechanical adaptation is applied directly to the candidate before revalidation; branch redesign and dependent rework are P4b concerns and are not measured. A and D discover the same incompatibility at U06 during development and therefore enter integration with the frozen adaptation already applied.

### Coupling-class breakdown

The raw artifact also reports validation executions and executed tests attributed to upstream coupling classes. This table is intentionally **non-additive**: when a checkpoint synchronization batches several upstream events, the same validation execution is attributed to each class in that batch because the execution is evidence for the combined delta.

| Upstream coupling class | A executions / tests | B | C | D |
|---|---:|---:|---:|---:|
| unrelated documentation | 0 / 0 | 0 / 0 | 3 / 3 | 3 / 3 |
| unrelated presentation | 3 / 3 | 0 / 0 | 3 / 3 | 3 / 3 |
| independent domain change | 3 / 42 | 0 / 0 | 3 / 158 | 3 / 158 |
| artifact data input | 3 / 158 | 0 / 0 | 3 / 158 | 3 / 158 |
| textual conflict | 2 / 52 | 0 / 0 | 3 / 158 | 2 / 52 |
| semantic conflict without textual overlap | 4 / 114 | 0 / 0 | 0 / 0 | 4 / 140 |
| shared infrastructure | 3 / 161 | 0 / 0 | 0 / 0 | 3 / 161 |
| artifact schema shape | 3 / 164 | 0 / 0 | 0 / 0 | 3 / 164 |
| post-validation candidate invalidation | 3 / 85 | 0 / 0 | 0 / 0 | 2 / 57 |

The zeros for B are structural, not evidence of absence of impact: pinned development performs no upstream synchronization validation before integration, so there is no intermediate synchronization evidence to attribute by upstream class. Final exact-tree validation is reported separately above.

### Economic reading inside the P4a perimeter

The measured matrix does not produce a simple “sync more” or “sync less” winner:

- **B minimizes repeated evidence-maintenance work** — 14 validation executions, 596 executed tests and 9 artifact constructions — but it detects the clean U06+T2 semantic incompatibility only on the integration candidate, pays one failed candidate plus a full post-adaptation revalidation, and reapplies the frozen T1 textual resolution twice because the first accepted-looking candidate is invalidated by U09.
- **C reduces repetition relative to A** but still detects the semantic incompatibility only at integration in this schedule: its checkpoints occur before U06. Its possible advantage is lower divergence before integration, which is precisely the P4b development-rework variable not measured here.
- **D preserves the same early U06 semantic detection as A while avoiding part of the unrelated synchronization work**. Compared with A it saves 5 validation executions, 98 executed tests and 4 artifact constructions in the median matrix. The saving is modest because this deliberately adversarial corpus is highly coupled: artifact-input, schema and shared-infrastructure changes intersect most task manifests.
- **Artifact reuse saves construction, not validation-worker restoration**. Every world-consuming validation still restores the reference rows once in its worker: 34, 14, 17 and 29 restorations for A/B/C/D respectively.
- **A is the most expensive evidence-maintenance policy** in structural work: 37 validation executions, 1,323 executed tests and 24 artifact constructions. Continuous synchronization does not make validation free merely because selection is competent; empty-plan reuse produces only four no-runner reuse decisions.
- **Dx shows why the D saving is conditional**. Omitting the T2→Inventory dependency delays semantic adaptation from U06 to U07 in this corpus. The delay is short only because U07 is a shared-infrastructure event that forces a relevant synchronization; without such an event the same miss would surface at integration.

A defensible P4a break-even statement is therefore conditional rather than a workflow ranking: early impact-informed synchronization is economically justified only when the cost of late discovery and dependent rework exceeds its extra evidence-maintenance cost. This matrix measures the latter and the detection point; it does not measure the former. In particular, the D-versus-B difference is 18 extra validation executions, 629 extra executed tests and 11 extra artifact constructions in exchange for U06 development-time detection rather than integration-time detection. Whether that trade is profitable is a P4b question.

### Evidence-base result

The experiment required an evidence base distinct from the workspace Git state: intermediate evidence advances only after a successful selective validation or an explicit empty-plan reuse, failed verdicts never advance it, and final integration verdicts remain exact-tree evidence. This contract was sufficient to classify necessary, potentially redundant and final validation work without hiding runner executions.

That is a tooling lesson about measurement and evidence accounting, not yet a product recommendation for `kaly-tests`: the matrix demonstrates why portable validation evidence must record its own perimeter independently of the current working-tree state, but it does not prove that a general validation cache should be reintroduced into the runner. That decision still requires evidence about dependent development rework and real application usage.

### Matrix negative controls

The matrix artifact preserves the required controls:

1. unconditional reuse of one base artifact is independently stale after U04, U08 and U09, while the narrow service-level order smoke test still passes in all three cases;
2. the clean U06+T2 merge fails before adaptation and passes after the frozen adaptation, either during development or at integration depending on the workflow;
3. U09 invalidates the first successful candidate verdict in every workflow and the verdict is not reused;
4. `Dx` delays the T2 semantic adaptation relative to D because its impact manifest is incomplete;
5. every integration acceptance is checked against the exact tree head validated immediately before acceptance.


## Proposed implementation sequence

1. ~~Implement the corpus and independent qualifier first.~~ Done in this increment.
2. ~~Verify the discrimination matrix above, including textual/semantic separation, exact-edit applicability on every workflow path and the post-validation U09 case.~~ Done; see the qualification artifact.
3. ~~Freeze exact edits, checkpoint positions, impact manifests, validation commands, artifact-validation adapter behavior, resolution edits and metric definitions in the committed corpus.~~ Done for the probe corpus; any future matrix expansion is a new protocol revision.
4. ~~Run a small probe of one task and two workflows, labelled as a probe, only to validate harness mechanics.~~ Done; see the probe artifact.
5. ~~Implement the four valid workflows and negative controls.~~ Done in `matrix.php`.
6. ~~Measure at least three independent repetitions, publish raw artifacts and report results by coupling class before aggregate economics.~~ Done for A/B/C/D in `benchmarks/results/concurrent-development-matrix.json`; `Dx` is a single-run negative variant. Validation-policy and artifact-policy sensitivity matrices remain future work.

The go/no-go criterion is explicit: proceed to measurement only if the corpus discriminates synchronization timing, textual compatibility, semantic compatibility, artifact freshness and verdict validity independently, and only if the artifact-validation adapter preserves the existing isolation contract. Otherwise redesign the corpus rather than produce an expensive but obvious result.
