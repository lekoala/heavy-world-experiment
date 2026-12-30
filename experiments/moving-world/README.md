# Moving World — development artifact lifetime across revisions

Status: **P1/P2 measured first increment**. P3 architectural granularity and P4 concurrent branch synchronization are protocol extensions, not measured results in this revision.

## Research question

How much development work can remain valid when the application revision changes, and what does it cost to know that reuse is still correct?

The experiment treats the committed reference database world as a development artifact and separates four operations:

1. **construction** — building the reference world through real application services;
2. **restoration** — restoring mutable rows and logical sequence positions from the reference artifact;
3. **invalidation** — deciding that a revision change may have invalidated the artifact;
4. **revalidation** — comparing the prepared world with independently established ground truth.

A repository revision is therefore not automatically the correctness boundary. It is only one possible invalidation policy.

## Motivating observation

The motivating large PHP/Symfony/PostgreSQL application discarded a reusable database snapshot despite an existing fingerprint traversing roughly 5,300 files; initial construction plus snapshot capture cost roughly 2.25 s and a warm reset roughly 528 ms. Those are external observations that motivate the research question, not laboratory evidence. This experiment deliberately uses the small Heavy World application instead of reproducing that private domain.

## P0 feasibility audit

Existing Heavy World evidence already provides the required mechanisms:

- deterministic commerce schema, service-built `WorldSeeder` profiles and business invariants;
- committed cross-process worlds, reference-table snapshots, logical sequence restoration and content verification from `src/CrossProcess/CrossProcessManager.php` — the measured mechanism and sequence contract are reused, with an experiment-local implementation because that manager is coupled to its runtime file, fixed reference-table names and the unmutated root schema;
- restoration concurrency and failure evidence for the restoration mechanism itself;
- the validation-economics pattern of frozen cumulative search/replace revision corpora;
- structural benchmark artifacts and assertion gates separating exact counters from environment-dependent timings;
- guarantee-propagation discipline: an artifact or analyzer verdict is evidence only inside its declared validity perimeter.

No DELETE/TRUNCATE restoration benchmark is repeated here. The restoration mechanism is reused as an already measured instrument; the new variable is **artifact validity across application revisions**.

Artifacts that can already survive change:

- committed reference rows and `ref_*` snapshot tables in PostgreSQL;
- sequence metadata, under the explicit logical next-value contract;
- dependency installation in `vendor/`, when the dependency revision is unchanged.

Artifacts that remain process or workspace-bound:

- loaded PHP classes in a running process;
- kaly-tests worker resources and outer transactions;
- HTTP server processes and browser contexts;
- validation verdicts and agent reasoning. They are outside this experiment's reuse contract even when the database artifact remains valid.

### Feasibility constraints found during implementation

- PHP class immutability makes in-process cumulative revision mutation invalid evidence. Every construction, restoration and ground-truth probe therefore runs in a fresh PHP process.
- The revision workspace hardlink-copies `vendor` but copies application sources normally. A vendor symlink would make Composer resolve application classes back into the main repository and silently invalidate the mutation under test.
- Artifact schemas live in the disposable PostgreSQL database outside the revision workspace, so artifact lifetime is not tied to the workspace path. Cumulative mutation tests survival across source change; explicit workspace deletion/recreation is a remaining protocol extension.
- PostgreSQL sequence catalog state cannot be compared literally after `ALTER SEQUENCE ... RESTART`: restoration intentionally produces `is_called=false` at the next value, while original seeding usually produces `is_called=true` at the last allocated value. Canonical comparison therefore uses the established Heavy World contract: the **next allocatable value**, not internal catalog representation.
- PostgreSQL object definitions embed the instantiated schema name. Canonical comparison normalizes that namespace before comparing shape; without normalization, logically identical schemas in different namespaces falsely appear unequal.
- Canonical equality is external evidence, not proof that a test verdict or review survives reuse.
- `tests/assert-moving-world-cleanup.php` injects a ground-truth construction failure in a copied workspace and verifies that both PostgreSQL schemas and the harness runtime directory are still removed.

## Frozen measurement protocol

Protocol identity: `moving-world-1`.

### Revision corpus

The corpus is cumulative, deterministic and defined in `corpus.php`. Expectations are hypotheses recorded for analysis; they never decide correctness.

| Revision | Change class | Qualified expectation |
|---|---|---|
| r00 | baseline | initial reference revision |
| r01 | documentation | no effect |
| r02 | presentation-only code | no effect; broad fingerprints may invalidate |
| r03 | independent domain logic | no effect; file-granularity scoping may invalidate conservatively |
| r04 | reference-world inputs | potentially invalidates data |
| r05 | service used during seeding | potentially invalidates data |
| r06 | schema migration | potentially invalidates snapshot compatibility |
| r07 | shared infrastructure | potentially broad invalidation; this instance is behavior-preserving |
| r08 | configuration/dependency metadata | potentially invalidates construction; this instance is metadata-only |
| r09 | indirect implementation dependency | tests completeness of validity tracking and changes data |

### Strategies

| Strategy | Frozen policy |
|---|---|
| A — Ephemeral | reconstruct the reference artifact at every development session |
| B — Revision-bound | reuse only inside an identical synthetic repository revision |
| C — Broad fingerprint | hash `src`, `fixtures`, `bin`, `schema.sql`, `composer.json` and `composer.lock` |
| D — Scoped fingerprint | hash explicitly declared construction inputs: schema, composer manifests, profile/seeder, domain services used directly or transitively by seeding, and the transaction boundary implementation |
| Dx — incomplete scoped negative variant | same as D, but deliberately omits `src/Domain/Inventory.php` |
| E — Unconditional reuse | never invalidate after initial construction; intentional negative control |

The scoped perimeter is file-granular. It is not claimed to be a complete dependency-analysis engine.

### Session loop

Each revision is visited once and each revision receives two identical development sessions. Strategies are interleaved inside each session number with a deterministic rotation across revisions; this preserves per-strategy session order without giving one strategy a fixed warmer position in every revision. For every strategy/session cell:

1. compute the strategy's validity evidence, if any;
2. choose construction or restoration solely according to the frozen policy;
3. prepare the artifact-owned schema in a fresh PHP process;
4. canonicalize the prepared world outside the measured workflow (construction/restoration timers stop before this step; both operation timers include PostgreSQL connection establishment; PHP process startup/autoload is outside operation timers and visible only as process overhead);
5. execute the same business validation scenario;
6. compare the canonical state byte-for-byte with the independent ground truth for that revision.

The business validation scenario is identical for every strategy: order totals and stock invariants are checked, a deterministic order is placed through `OrderService`, its total is verified, it is cancelled, and available stock must return to its prior value. This validation deliberately mutates the world, so later same-revision sessions exercise artifact restoration rather than merely inspecting the just-built state.

### Independent ground truth

For every revision, before any strategy is measured, the harness builds a fresh world through the current revision's real services in a separate temporary schema. That world is canonicalized and dropped. Its cost is reported separately and never attributed to a measured workflow.

Canonical logical state contains:

- mutable-table shape: column names, types, nullability, defaults, identity generation, constraints and indexes;
- all rows of the nine mutable commerce tables in deterministic order;
- logical sequence positions as next allocatable values.

Reference tables and snapshot metadata are not part of mutable canonical state.

### Classification

- **valid cache hit**: restoration was selected and canonical equality holds;
- **necessary invalidation**: construction was selected and the previous reference canonical state differs from current ground truth;
- **unnecessary invalidation**: construction was selected although the previous reference canonical state equals current ground truth;
- **undetected stale artifact**: restoration was selected and canonical equality does not hold or preparation cannot produce the current contract;
- **worker failure**: construction/restoration/validation infrastructure failed before a verdict.

Correct reuse is reported separately from apparent speed obtained by accepting stale state. CPU timings are PHP user+system time; database work is represented structurally by SQL counters rather than attributed PostgreSQL CPU. `transactionSqlCount` covers transaction-control statements during artifact construction/restoration, not the identical validation scenario.

## Current measured evidence

Source: `benchmarks/results/moving-world.json`, small profile, PHP 8.4.15, PostgreSQL 18.7, one machine. The small-profile artifact contains three independent repetitions; structural counts must be identical across repetitions and top-level timings are medians. Structural counts are exact for protocol `moving-world-1`; timings are single-machine supporting evidence.

| Strategy | Constructions | Restorations | Valid hits | Necessary invalidations | Unnecessary invalidations | Stale reuse | Bytes inspected | Workflow time |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| A — ephemeral | 20 | 0 | 0 | 4 | 15 | 0 | 0 | 11,936 ms |
| B — revision-bound | 10 | 10 | 10 | 4 | 5 | 0 | 0 | 6,570 ms |
| C — broad fingerprint | 9 | 11 | 11 | 4 | 4 | 0 | 28,248,136 | 6,016 ms |
| D — scoped fingerprint | 8 | 12 | 12 | 4 | 3 | 0 | 4,859,800 | 5,365 ms |
| Dx — incomplete scope | 7 | 13 | 11 | 3 | 3 | 2 | 4,693,060 | 5,030 ms |
| E — unconditional reuse | 1 | 19 | 7 | 0 | 0 | 12 | 0 | 1,688 ms |

Measured interpretations, bounded to this corpus:

1. **Correct reuse is economically material.** A executes 33,640 seed SQL statements and 23,280 transaction-control statements against D's 13,456 and 9,336. D correctly avoids 12 of A's 20 constructions and reduces median measured workflow time from 11.9 s to 5.4 s.
2. **Revision identity is a crude validity boundary.** B is correct but reconstructs at five revisions whose canonical truth did not change. It performs no source inspection, yet pays 10 constructions. This simple policy already captures most of the measured saving: median workflow time falls from 11.9 s for A to 6.6 s for B, while D's correct scoped reuse adds two avoided constructions and reaches 5.4 s. The scoped increment requires trustworthy dependency knowledge; the result is not automatic justification for a sophisticated dependency-analysis engine.
3. **Scoped validity tracking reduces both invalidation and inspection cost.** D inspects 5.8× fewer bytes than C (4.86 MB versus 28.25 MB across 20 sessions) and avoids the presentation-only invalidation that C pays. In the median artifact its validity-checking cost is 17 ms against 128 ms for C — small next to one small-profile construction, but structurally visible.
4. **File granularity is still conservative.** D unnecessarily reconstructs at the independent-domain, behavior-preserving-infrastructure and metadata-only revisions. A finer dependency boundary may save more, but this experiment does not claim that analysis is cheap or correct.
5. **The incomplete perimeter is the important counterexample.** Dx looks faster than D (5.0 s versus 5.4 s) only because it omits `Inventory.php`; at r09 it reuses a stale reference world in both sessions. The apparent saving is missing correctness evidence, not valid reuse.
6. **Unconditional reuse is dramatically fast and wrong.** E finishes in 1.7 s, but 12 of its 19 restorations are stale after the first data-affecting revision. Its seven valid early hits also demonstrate why a negative control cannot be detected by speed or by a few successful reuses.
7. **A passing business scenario is not artifact freshness evidence.** The same order placement/cancellation scenario executes in every session, including stale E and Dx sessions. Canonical comparison against independently constructed ground truth is what exposes revision staleness.

PHP CPU does not scale one-to-one with workflow wall time: median cumulative PHP user+system time is 2.13 s for A against 11.94 s wall, and 1.01 s for D against 5.36 s wall. This is not attributed PostgreSQL CPU; database work remains represented by the SQL counters in the raw artifact.

## Break-even reading

The laboratory corpus is intentionally small, so absolute times are not the transfer claim. The structural break-even mechanism is visible directly:

- revision-bound reuse avoids same-revision reconstruction but invalidates at every revision boundary;
- broad fingerprints avoid only the documentation revision here because presentation and infrastructure files are inside the conservative perimeter;
- scoped fingerprints avoid presentation-only invalidation and reduce inspected bytes, but remain conservative at file granularity;
- an incomplete scoped perimeter is cheaper until the omitted input changes, then silently produces stale worlds;
- unconditional reuse is the fastest apparent policy and also the correctness counterexample.

A reusable artifact becomes beneficial when correct reuse, not stale reuse, satisfies:

```text
p × (construction cost - restoration cost) > per-session validity-checking cost
```

where `p` is the proportion of sessions in which the artifact is validly reusable. `constructionMs` is cold construction from application inputs, including schema installation and snapshot capture; `restorationMs` is warm restoration of the existing artifact; the cache-temperature effects of the laboratory database are not separately controlled. Using these small-profile medians as arithmetic rather than a portable performance claim:

- cold construction is about 571 ms in D;
- restoration is about 49 ms;
- scoped fingerprinting is about 0.9 ms per session;
- broad fingerprinting is about 6.4 ms per session.

The measured laboratory break-even reuse fraction is therefore roughly **0.2% for D** and **1.2% for C**, before accounting for the human or tooling cost of maintaining the dependency declaration. Those percentages are tiny because artifact construction is expensive in this corpus. They are not a universal claim: cheaper artifacts, broader change coupling, expensive fingerprint traversal or incomplete dependency knowledge can move the threshold sharply upward. The large-application motivation is precisely the inverse case: expensive construction plus a broad fingerprint traversing thousands of files.

That inequality must be evaluated with stale reuse excluded. A stale artifact is not savings; it is missing correctness evidence.

## Limitations

- P1/P2 only: architectural granularity and concurrent branch synchronization are not measured yet. Synchronizations, final integration failures and time-to-successful-integration are therefore absent rather than falsely reported as zero. The proposed P4 feasibility protocol is in `experiments/concurrent-development/README.md`.
- The corpus is one deterministic small application and one PostgreSQL topology.
- Revision application itself is outside workflow cost; application evolution is exogenous input, not a measured productivity model.
- The schema migration is represented by fresh schema creation because the laboratory has no migration system. This is sufficient to test compatibility invalidation, not to measure migration execution cost.
- No concurrent artifact publication, interrupted publication, explicit workspace recycling or autonomous coding agent is included in this increment.
- Validation verdict reuse is explicitly not inferred from database artifact reuse.

## Reproduction

```sh
make bench-moving-world-ci   # one fast probe repetition plus structural assertions
make bench-moving-world      # three independent small-profile repetitions plus structural assertions
```

Raw per-session cells for the first repetition, all raw repetitions, ground-truth hashes, strategy summaries, dependency revisions and environment versions are in the JSON artifacts. `tests/assert-moving-world.php` freezes the corpus's structural correctness contracts rather than timing thresholds.
