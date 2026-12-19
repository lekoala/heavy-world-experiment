# Validation Economics

*What it costs to obtain sufficient validation evidence in the editing loop — and what partial validation may never claim.*

## The question

Heavy World measures the cost of work performed by applications and their test environments. This experiment measures the cost of the validation process itself: how can developers and coding agents obtain sufficient validation evidence without performing unnecessary work or weakening correctness guarantees?

The comparison unit is not test frameworks but validation workflows driven through the same controlled sequence of changes: full-suite PHPUnit, manual targeted selection, dependency-driven selection, hybrid exploration, and statically assisted validation. Ground truth is established once per corpus revision by qualified full suites; measurement never invents it inline. Injected defects are pre-scripted, verdicts are classified as infrastructure error, harness error or test failure, and a defect counts as evidenced only when failing tests intersect its qualified signature.

This is a laboratory instrument: a small application, one machine, a deterministic corpus. Conclusions carry their validity perimeter; transfer to a real PHPUnit application is the separate validation step.

## Selection does not attack the dominant cost

Across the 18-commit editing loop, workflow amplification varies widely — 720 test executions for the full-suite baseline down to 187 for the tightest heuristic — yet wall time barely moves, because world preparation dominates validation cost at this scale: 84% of a validation at small profile, about 98% at standard profile (roughly 6 seconds of seeding per validation).

The structural consequence is precise: in a shared-world architecture, the cost of an editing loop is approximately *number of validations × preparation cost + marginal execution*. Selection reduces only the marginal part. This measurement motivated the amortization experiment below — and it is why the economic question cannot be answered by comparing runners.

## Non-widening selection saves money only by not validating

The targeting heuristic was frozen in two variants before measurement: **Bsafe**, which widens conservatively to the full suite on unmapped files, and **Bfocus**, which never widens — an empty selection is measured as exactly what it is, zero cost and zero evidence.

The corpus discriminates cleanly. Bfocus misses exactly the two documented deferred-evidence defects: a mutation in the fixture seeder, and a mutation bypassing the service transaction boundary whose business evidence surfaces in order atomicity assertions rather than in the mutated file. Its cost saving is the smoking gun: the 4 missing world builds are precisely the 4 commits where no validation ran at all.

| workflow | test executions | world builds | missed defects (of 7) |
|---|---:|---:|---:|
| A — full suite | 720 | 18 | 0 |
| Bsafe — widening heuristic | 347 | 18 | 0 |
| Bfocus — non-widening | 187 | 14 | 2 |
| C — dependency-driven | 555 | 18 | 0 |

Bsafe and the dependency-driven workflow detect everything at 48–77% of the baseline's executions. The honest reading is not that widening is free — it costs executions — but that its price is visible while the price of not widening is invisible until integration.

A scarcity result is preserved: realistic non-cascading deferred-evidence defects are rare in this small SQL-coupled application. One designed candidate (restricting stock seeding to one warehouse) was rejected by the protocol itself, because its failure signature cascaded into nearly every service test — world corruption, not deferred evidence.

## Amortization is a batching property, not a framework property

At constant code revision — the shape of an agentic editing loop: several probes, then a code change, then a fresh process — three arms executed identical validation probes against the same verified initial state. Independent processes pay full preparation per probe; grouped PHPUnit and the Kaly Runtime each build the world once and isolate per probe.

| probes | independent | phpunit grouped | kaly runtime |
|---|---:|---:|---:|
| 1 | 6.0 s | 6.2 s | 5.6 s |
| 2 | 11.2 s | 5.4 s | 5.5 s |
| 5 | 27.8 s | 5.2 s | 5.0 s |
| 10 | 51.5 s | 6.0 s | 5.1 s |

Standard profile, medians of repeated runs. The preparation economy is real and large — but **grouped PHPUnit obtains the same amortization as the Runtime**, without any migration. The lever is batching probes inside one prepared process, not the framework.

Isolation was verified structurally, including after failure injection: a probe that corrupts state and then throws never contaminates subsequent probes in any arm — zero violations across all runs.

The Runtime-specific difference is not speed but **artifact cost**. The PHPUnit arm requires generating a temporary probe test file — 24 lines at one probe growing to 114 lines at ten — which must then be deleted or becomes test debt. The runtime arm requires zero validation artifacts for parameterized exploration: the exploration-without-permanent-test benefit is real, and it is orthogonal to the batching benefit.

Two constraints bound the conclusion. Process persistence cannot span revisions of the classes it has loaded — between code changes, the independent-process arm is the safe default absent a proven reload mechanism. And a measured API friction: the current Runtime creates a fresh worker per invocation, so amortized probing requires manual case cycling inside a single invocation — input for a future engine decision, not evidence the engine is wrong.

## Static analysis explains and prioritizes; it may never select

Callgraph impact analysis and Mago were measured as an advisory layer at the moment a developer is about to commit, compared against the qualified failure signatures.

Direct service-coupling mutations are well explained: the advisory flags the signature test files with small fan-out (2–4 files) already at depth 1. Infrastructure mutations expose the widening structure of the problem — in isolation, a transaction-boundary mutation correctly fans out to 46 tests across 14 files, because the boundary's universal usage *is* the widening signal. Mago, by contrast, is pure cost on this corpus (~400 ms per checkpoint, zero diagnostics): the injected regressions are semantic, not static.

A counterexample is preserved rather than explained away: the same boundary mutation that fans out correctly in isolation flags only one unrelated test file inside the cumulative corpus replay — at any depth. Whether graph staleness, output truncation or corpus context is responsible is unresolved. The discrepancy is exactly why advisory output may prioritize and explain validation but must never claim exhaustive selection.

## Validity perimeter

- Corpus measurements are single-iteration probes on one machine; amortization numbers are medians of 2–3 repetitions. Structural counts are the primary evidence; timings are environment-dependent.
- Every defect in this corpus is evidenced at its introduction commit in the detecting workflows: the corpus discriminates detection occurrence, not detection latency.
- The application is small and its services couple through SQL rather than method calls; deferred-evidence scarcity here is not evidence about larger applications.
- PHPUnit was configured reasonably optimized and fixture-competent throughout — the comparison never pits good usage of one workflow against poor usage of another.
- Nothing here validates transfer. The next experimental step is a real PHPUnit application, where suite size, preparation shape and change distribution differ by construction.

## Evidence

Protocol, corpus, harnesses and raw artifacts: [experiments/validation-economics](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/validation-economics/README.md). Qualification matrix, structured runner events and per-workflow artifacts are part of the evidence; the verification instruments (signature non-interference, profile adequacy, deferred-effect-path documentation) are themselves experimental results.
