# Validation economics

Status: **protocol under review — no measured artifacts yet**. Nothing in this
file is a conclusion. The experiment matrix, corpus and harness described here
are scaffolding until the first reproducible measurements exist.

## Research question

How can developers and coding agents obtain sufficient validation evidence
without performing unnecessary work or weakening correctness guarantees?

The previous axes measure the cost of work performed by the application and
its test environments. This axis measures the cost of the validation process
itself: what a change-driven workflow executes, what it skips, what it pays
for preparation, and what it misses.

## Operationalizing "sufficient validation"

"Sufficient" is the dangerous word in the research question: defined loosely,
it produces false safety; defined as "the full suite", it makes the question
vacuous. This experiment uses an operational definition that avoids both:

> For a given change, the **ground truth** is the verdict of the complete
> validation suite executed against that change. A workflow's intermediate
> validation is **sufficient** when the decisions it drives agree with the
> ground truth: the workflow never lets a change pass that the full suite
> rejects, and the workflow's cost is the work it performs beyond what that
> agreement requires.

Two measurable failure modes follow:

- **Missed regression**: a seeded defect the workflow's decision point accepts
  but the full suite rejects. This is the correctness axis — binary per
  seeded defect, never averaged into a meaningless percentage across
  heterogeneous defects.
- **False safety is a verdict property, not a feeling**: a workflow output is
  only as trustworthy as its declared perimeter. Every measured workflow must
  state what its verdict covers; the harness records the declaration, and a
  verdict presented without its perimeter counts as a protocol violation.

The full suite remains the integration proof for every workflow, including
the most selective ones. What differs between workflows is the *editing
loop*: how much work happens between two integration proofs, and how much
information each intermediate validation produces.

## Workflow matrix

All workflows validate the same application, the same business invariants
and the same corpus of changes. Workflows differ only in validation
strategy, never in application code.

| Workflow | Strategy |
| --- | --- |
| A — Baseline | PHPUnit, complete suite at every validation point |
| B — Targeted | PHPUnit, manual file/filter targeting from a documented fixed heuristic |
| C — Dependency-driven | Kaly Tests, `--changed` conservative selection plus explicit resource composition |
| D — Hybrid | PHPUnit suite unmodified; Kaly Tests `Runtime` exploration and targeted validation inside the editing loop, PHPUnit full at integration checkpoints |
| E — Assisted | Workflow D plus Mago and Callgraph advisories carrying explicit certainty levels, used to prioritize candidates — never to silently discard them |

Fairness commitments:

- PHPUnit receives a reasonably optimized configuration (no process isolation
  where the suite does not require it, no deliberate pessimization). The exact
  configuration is part of the published evidence; stock-not-tuned PHPUnit is
  a validity condition of every comparison, not a strawman.
- Workflow B's "developer intuition" is operationalized as a fixed documented
  heuristic (same-file mapping plus obvious neighbors), applied mechanically —
  not a best-case human oracle.
- Workflow E is not required to be the fastest. Its success criterion is
  decision-relevant information: whether the advisories change which
  validation runs first, with what stated certainty, and whether that
  ordering detects seeded regressions earlier without additional missed
  regressions.
- Heuristic selections serve the editing loop only. No workflow may present
  a partial verdict as an integration proof.

## Corpus of controlled changes

The measurement unit is not a suite execution but a **change sequence**:
a scripted series of realistic commits against the application — bug fixes,
small features, refactorings — with seeded regressions (controlled mutations)
injected at varying depths: direct service logic, repository queries,
cross-cutting clock/calendar behavior and fixture-adjacent support code.

The corpus is fixed, versioned and identical across workflows. Each change
carries its ground-truth classification (clean or regressed, and which
behaviors it affects) established by full-suite execution independently of
the measured workflows.

Initial corpus target: 15–20 changes, of which roughly half carry a seeded
regression, ordered once and frozen. The corpus is small on purpose: it is
a laboratory instrument, and its composition is part of the published
evidence. Conclusions will not extrapolate to arbitrary real projects.

## Metrics

| Metric | Operational definition |
| --- | --- |
| Time to first evidence | Wall time from validation trigger to the first executable verdict signal |
| Time to trustworthy feedback | Wall time to the verdict the workflow itself treats as sufficient to continue editing, as declared by the workflow protocol |
| Preparation cost | Structural count of world/environment constructions per change, plus environment-dependent timings clearly labeled as such |
| Validation amplification | Number of test executions per change relative to suite size |
| Missed regressions | Seeded defects accepted at the workflow's decision point but rejected by ground truth |
| Test debt | Count of temporary exploration artifacts that become permanent suite members without a demonstrated regression-protection need |
| Adoption cost | Structural count: lines of configuration and glue code the workflow adds to the project |
| Diagnostic quality | Whether the workflow can explain, machine-readably, why each validation was relevant to the change |

Structural counts are primary; wall-clock timings are environment-dependent
supporting evidence, labeled as such per the laboratory rules.

## Protocol phases

- **P0 — Scaffolding** *(implemented)*: laboratory upgraded to kaly-tests
  0.16 with zero test changes required; PHPUnit 12 baseline in
  `tests/Baseline/` (38 tests, 3 classes) porting the catalog, inventory and
  order business behaviors — no mocks, same real services and PostgreSQL.
  Fixture construction deliberately reuses the laboratory's validated
  shared-world lifecycle (one world per process, per-test transaction or
  savepoint rollback through `WorldCase::open()/close()`), because fixture
  quality must be held constant across workflows: what differs is the
  validation strategy, not the competence of the fixtures. The isolation
  scenarios of the kaly suite are fixture-strategy probes, not business
  behaviors, and are not ported. Configuration documented in
  `phpunit.xml.dist`: no process isolation, no coverage, result cache
  disabled (no failure-history reordering — fresh evidence only).
- **P1 — Corpus and harness**: implement the change corpus as scripted git
  operations with seeded mutations; implement the measurement harness that
  drives each workflow through the corpus and records the metrics table.
- **P2 — Matrix measurement**: run the workflow matrix, preserving raw JSON
  artifacts, pinned versions and counterexamples.
- **P3 — Analysis**: findings entry with essential validity conditions;
  negative results preserved.

Each phase is a separate artifact; no conclusion is published before P2.

## Probe observations (P1 machinery validation — NOT conclusions)

Single-iteration, single-environment probe runs of the harness over the
initial 10-change corpus, workflows A/B/C only. These numbers validate the
machinery and shape the next questions; they are not measurements and support
no conclusion.

| Signal | Observation | Question it opens |
| --- | --- | --- |
| Amplification differs, wall time does not | Total test executions over the sequence: A=380, B=155, C=279 — yet median wall times are statistically indistinguishable (~0.9 s) because per-process world preparation dominates | At what suite size or preparation cost does amplification reduction become visible in the editing loop? |
| No missed regressions on this corpus | B's fixed heuristic catches every service-file regression because the corpus mutations live in directly mapped files; C's conservative widening catches everything including the fixture-adjacent one | The corpus is too easy: it lacks regressions whose effects surface outside the obviously mapped tests (cross-service effects, transaction-boundary behavior). Corpus v2 must include them |
| Suite detection coverage diverges | Regression 09 (seeded price formula) is caught by the kaly full suite but undetectable by the PHPUnit baseline, because the behavior lives in isolation scenarios that were not ported as non-business probes | Corpus validity requires a documented per-suite detection matrix; a regression undetectable by a family's full suite cannot measure that family's targeting quality |
| firstByteMs is a weak TTFE probe | First output byte is a runner-startup artifact, not a verdict signal | Time to first evidence needs a semantics-aware measurement (first completed test verdict), which neither runner streams uniformly — measurement design problem for P2 |

## Protocol state after P1.5

The v1 probe section below is superseded by the P1.5 instruments. Current
protocol facts:

- Ground truth comes only from `qualify.php` (run once per corpus revision)
  as per-test failure-signature diffs on cumulative commits; measurement
  never establishes reference verdicts inline.
- The corpus is a cumulative commit sequence in an isolated git worktree.
  Editing-loop validations run on the dirty pre-commit tree; integration is
  always the full suite.
- Temporal metrics are TTFV/TTFA/TTFF from runner-native structured events.
  `firstByteMs` is removed. Cross-runner clock comparability is limited and
  documented in the artifacts; within-run relative evidence is primary.
- Verdicts are classified infrastructure-error / harness-error / test-failure;
  only test-failure with signature intersection counts as defect evidence.

### Workflow B split (arbitrated, frozen)

Per reviewer arbitration, workflow B is measured as two frozen policies,
fixed before corpus v3 measurement and never adjusted to obtain a result:

- **Bsafe** widens conservatively to the full suite on any unmapped file
  (the careful developer). By construction it cannot miss through selection.
- **Bfocus** never widens: unmapped files select nothing, and an empty
  selection is measured as exactly what it is — zero cost, zero evidence —
  never silently upgraded. This models the speed-first developer and is the
  only selection workflow that can actually miss.

### Corpus v3: deferred evidence

c17/c18 (`boundary-no-transaction`) is the deferred-evidence scenario: the
mutation bypasses the service transaction boundary in
`src/Infra/NestedTransactionBoundary.php`, but its business evidence surfaces
in order atomicity assertions (orders tests), because partial writes survive
exceptions the boundary no longer rolls back. The file is unmapped in the B
heuristic (Bfocus misses, Bsafe catches through widening) and invalidated in
kaly selection (C catches). Infrastructure and case-level isolation are
unaffected — the WorldCase rollback still cleans the world.

A second candidate (stock-matrix seeding restricted to one warehouse) was
designed, implemented and then **rejected by the protocol itself**: the
pairwise signature non-interference check found it cascading into nearly
every service test — restricting stock corrupts the world rather than
deferring evidence. The scarcity of realistic non-cascading deferred-evidence
scenarios in this small SQL-coupled application is itself an experimental
result, preserved per the negative-results rule.

Qualification is profile- and base-commit-checked at measurement time, and
signatures are verified pairwise non-interfering: attribution of a failure
to a defect is unambiguous by construction.

## Workflow D: preparation amortization at constant code revision

The P1.5 measurements motivated the hypothesis (reviewer formulation): in a
shared-world architecture, the validation loop cost ≈ n validations ×
preparation cost + marginal execution, so the real economic lever is
preparation amortization, not selection. `measure-amortization.php` tests it
directly at constant code revision, three arms running the same probes:

- **independent** — one PHP process per probe, full preparation each time:
  the safe default between code revisions, since a persistent process cannot
  span revisions of the classes it has loaded.
- **phpunit** — the same probes generated as a temporary PHPUnit test file,
  one process, shared world, per-test isolation. The generated artifact's
  line count measures test debt; it is deleted after the run.
- **runtime** — one Kaly Runtime invocation acquiring the worker SharedWorld
  once, then manual `WorldCase::open()/close()` cycling per probe.

Probe counts 1/2/5/10, profiles small/standard, runtime open/close cost
inside wall time. Isolation is verified structurally: every probe asserts
the same initial state, and a failure-injection pass corrupts state mid-probe
then throws — subsequent probes must still observe the initial state.

A measured API fact recorded verbatim from the experiment harness: in
kaly-tests 0.16, `Runtime::invoke()` creates a fresh worker per call, so
naive per-probe `invoke()` would not amortize anything — amortization is only
reachable through manual case cycling inside a single invocation. Whether
the Runtime API should make amortized probing natural is a demonstrated-need
question for a future engine revision, not for this experiment to fix.

## Measured results (corpus v3 + amortization, repeated runs)

Single-machine measurements, environment-dependent timings; structural counts
are primary. Corpus measurements are single-iteration probes; amortization
medians over 2-3 repetitions.

### Corpus v3, small profile (editing loop over 18 cumulative commits)

| workflow | test executions | wall | world builds | missed defects |
|---|---|---|---|---|
| A (phpunit full) | 720 | 15.4 s | 18 | 0/7 |
| Bsafe (widening heuristic) | 347 | 14.6 s | 18 | 0/7 |
| Bfocus (non-widening) | 187 | 10.1 s | 14 | 2/7 |
| C (kaly dependency-driven) | 555 | 13.0 s | 18 | 0/7 |

- Bfocus misses exactly the two documented deferred-evidence defects:
  `seeded-price-formula` (mutation in fixtures/) and `boundary-no-transaction`
  (mutation in src/Infra/) — as predicted by the effect paths written before
  measurement. Its cost saving exists precisely because it does not validate:
  4 fewer world builds are the 4 commits where nothing ran at all.
- Every defect is still evidenced at introduction commit (+0 latency) in the
  detecting workflows: the corpus cannot yet discriminate detection latency,
  only detection occurrence.
- Selection reduces executions (A→C: -23%) but not wall time at this scale:
  preparation dominates. This motivated the amortization experiment.

### Probe amortization, standard profile (constant code revision)

| probes | independent | phpunit grouped | kaly runtime |
|---|---|---|---|
| 1 | 6.0 s | 6.2 s | 5.6 s |
| 2 | 11.2 s | 5.4 s | 5.5 s |
| 5 | 27.8 s | 5.2 s | 5.0 s |
| 10 | 51.5 s | 6.0 s | 5.1 s |

Same shape at small profile (independent grows to 6.4 s at n=10; both batched
arms stay flat around 0.5-0.7 s).

- **The preparation economy is a batching property, not a Runtime property.**
  Grouped PHPUnit obtains the same amortization as the Kaly Runtime: both
  build the world once and isolate per probe. Recognized explicitly per the
  success criterion — no migration to Kaly is required to obtain it.
- **The Runtime-specific difference is artifact cost, not speed**: the
  PHPUnit arm requires generating a probe test file (24 lines at n=1 growing
  to 114 lines at n=10) that must then be deleted or becomes test debt; the
  runtime arm requires zero validation artifacts for parameterized
  exploration. The batching benefit accrues to both; the
  exploration-without-permanent-test benefit is Runtime-specific.
- **Isolation holds in all arms, including after failure injection**: zero
  violations across every run; a probe corrupting state then failing never
  contaminates subsequent probes (per-probe case rollback in the batched
  arms, per-process teardown in the independent arm).
- **Process persistence cannot span code revisions** of loaded classes: the
  amortizing arms are valid only at constant revision, which is exactly the
  agentic editing-loop shape (several probes, then a code change, then a
  fresh process). Between revisions the independent arm is the safe default
  absent a proven reload mechanism.
- Measured API friction: in kaly-tests 0.16 `Runtime::invoke()` creates a
  fresh worker per call, so amortized probing requires manual
  `WorldCase::open()/close()` cycling inside one invocation. Whether the
  Runtime API should expose amortized probing directly is a demonstrated-need
  input to a future engine decision — not evidence that the engine is wrong.

### Workflow E advisory (probe-level, single iteration, small)

`measure-advisory.php` measures what callgraph `impact` + mago explain about
each defect at the moment the developer is about to commit — as explanation
and prioritization evidence, never as selection. Verdicts compare impact's
flagged test files against the qualified failure signatures.

| defect (mutation site) | depth 1 | depth 3 | fanout (files) |
|---|---|---|---|
| transfer-guard (Inventory) | hit | hit | 4 |
| order-total-quantity (OrderService) | hit | hit | 2 |
| cancel-no-release (OrderService) | hit | hit | 3 |
| double-payment (OrderService) | hit | hit | 2 |
| seeded-price-formula (fixtures) | hit | hit | 6 |
| release-over-reserved (Inventory) | hit | hit | 3 |
| boundary-no-transaction (src/Infra) | partial | partial | 1 |

Measured advisory facts:

- **Direct service-coupling mutations are well explained**: impact flags the
  signature test files with small fan-out (2–4 files) already at depth 1 —
  the advisory correctly answers "why is this validation relevant".
- **The fixture mutation is flagged through fixture-adjacent support files**
  (resources.php, matrix files) with the signature isolation test among them,
  at the cost of noise — correctness through widening.
- **Preserved anomaly**: the `boundary-no-transaction` mutation shows a
  context-dependent discrepancy the harness does not explain. In isolation
  (single mutation in a clean worktree), impact at depth 3 correctly fans out
  to 46 tests across 14 files — the universal usage of the transaction
  boundary is itself the widening signal, and impact even emits a widened
  phpunit filter. Inside the cumulative corpus replay the same mutation flags
  only one unrelated test file at any depth. Whether this is graph staleness
  in long-lived incremental indexes, truncation of middot-separated test
  lists, or a corpus-context artifact is unresolved; the discrepancy is
  published rather than explained away, and it reinforces the protocol rule:
  advisory output may prioritize but must never select exhaustively.
- **Mago contributes nothing to these mutations** (~400 ms per checkpoint,
  zero diagnostics): the injected regressions are semantic, not static.
  Static analysis time is pure cost in this corpus — its value belongs to
  defect classes this corpus does not contain.
- **Advisory cost is real but small**: ~140 ms warm per checkpoint against
  ~500 ms validation. The cold/warm index measurement in this harness is
  unreliable — callgraph's graph store is global per project path, not
  in-tree, so a harness cannot control cache state by wiping the worktree.
  Cold-index cost is therefore unmeasured, not zero.

## Non-goals

- Not a framework comparison for its own sake: PHPUnit is the incumbent
  reference workflow, not the subject of the experiment.
- Not a validation-memory or failure-history system: no workflow may use
  prior run outcomes to skip validation, because that contradicts the
  fresh-verdict contract this laboratory also studies in Kaly Tests itself.
- Not a callgraph correctness audit: advisory certainty is recorded, and a
  missed attribution is evidence about the workflow, not about the tool.

## Relationship to existing conclusions

The fixture-lifecycle, transaction-cost and cross-process conclusions govern
how the environments in every workflow are built — workflows must not
rebuild worlds unnecessarily, because that would confound validation
strategy with fixture incompetence. Where a workflow's cost model depends on
those conclusions, the dependency is stated explicitly in the evidence.
