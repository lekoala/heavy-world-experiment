# Phase IV — The Optimization Transfer

*From measuring the cost of work to understanding how improvements propagate through an application.*

## 1. From experiments to engineering

Heavy World started with a deceptively simple question: why do integration tests perform so much unnecessary work?

That question gradually expanded into a broader investigation of software execution costs.

| Phase | Theme                     | Central question                                                     |
| ----- | ------------------------- | -------------------------------------------------------------------- |
| I     | The Lifecycle Tax         | How often do we perform expensive work?                              |
| II    | The Amount of Work        | How much work does our architecture generate?                        |
| III   | The Cache Tax             | What does avoiding repeated work actually cost?                      |
| IV    | The Optimization Transfer | How much of a local optimization transfers to the complete workload? |

The first three phases established that execution cost is not determined solely by the efficiency of individual operations. Resource ownership, lifecycle boundaries, abstraction granularity, redundant demand, infrastructure latency and correctness guarantees all influence the amount of work performed.

Phase IV introduces a longitudinal dimension.

Rather than continually creating new benchmarks, we revisit existing experiments after improving the underlying libraries. We preserve the historical evidence, change one mechanism at a time, and measure how much of the improvement survives in a broader workload.

The purpose is not to demonstrate that a particular library is fast. It is to understand why an optimization matters, where it stops mattering, and whether it changes the guarantees provided by the system.

## 2. Three levels of observation

Elapsed time alone cannot explain an optimization.

Heavy World now combines three complementary levels of observation:

| Level                 | Question                                | Evidence                                                                             |
| --------------------- | --------------------------------------- | ------------------------------------------------------------------------------------ |
| Application structure | What work does the application request? | Logical demands, SQL statements, transactions, render scopes, service instantiations |
| Runtime execution     | What work does PHP actually perform?    | Zendtop call counts, execution attribution, cumulative allocations                   |
| Lifecycle cost        | What does the complete operation cost?  | Unprofiled wall time, CPU time, memory footprint                                     |

Each level answers a different question.

An optimization may eliminate thousands of function calls while barely affecting elapsed time. Two implementations may execute the same number of SQL statements while performing very different amounts of PHP work. A cache may reduce origin execution without reducing application demand.

By combining these observations, we can distinguish an optimization that removes work from one that merely moves or conceals it.

## 3. Dependency injection revisited

### The experiment

The first iteration replays the dependency-resolution experiment from Phase III against kaly-di 0.7.1 and 0.8.0.

The historical dependency lock remains unchanged. Both library revisions are loaded from independently pinned source trees.

The same synthetic mixed dependency graphs are resolved with identical consumer code, varying:

- 50, 200 and 500 used services;
- the presence of unused registrations;
- PHP assertion configuration;
- fresh and reused processes;
- runtime environments with and without OPcache.

Direct instantiation remains the reference without a dynamic container.

The experiment also isolates the new `eagerAssertions` configuration introduced in kaly-di 0.8.0.

### Less runtime work

Zendtop reveals substantial reductions in the work performed by the new container.

| Operation category                  | 0.7.1  | 0.8.0  | Change     |
| ----------------------------------- | ------ | ------ | ---------- |
| Instance location                   | 2,391  | 1,339  | −44%       |
| Identifier normalization            | 16,118 | 8,926  | −45%       |
| Native parameter-type re-derivation | 526    | 0      | Eliminated |
| Reflection cache access             | 400    | 400    | Unchanged  |
| Total function calls                | 35,347 | 25,804 | −27%       |

These counts describe the selected 200-service profiling workload, not every possible dependency graph.

Importantly, the comparison groups operations by responsibility rather than method name. Replacing several methods with a new internal resolution path must not be mistaken for eliminating all the work previously attributed to those methods.

### The transfer ceiling

The runtime improvements transfer most clearly when classes have already been loaded.

For the confirmatory size-500 experiments, the second composition lifecycle improves by approximately 18–44% across the eight measured configurations.

The cold lifecycle is less predictable. Class loading, PHP runtime initialization within the measured lifecycle and environmental variability account for a substantial part of its cost.

For example, one regeneration of the 500-used/1,000-unused host workload with assertions enabled produced:

| Configuration                            | First lifecycle | Second lifecycle |
| ---------------------------------------- | --------------- | ---------------- |
| kaly-di 0.7.1                            | 32.35 ms        | 4.16 ms          |
| kaly-di 0.8.0                            | 31.28 ms        | 3.13 ms          |
| kaly-di 0.8.0, eager assertions disabled | 13.48 ms        | 2.35 ms          |

Other regenerations produced different cold-lifecycle medians. Those differences are preserved as evidence rather than hidden behind a single favorable result.

A container optimization cannot eliminate the cost of constructing the objects that the application actually needs. Its measurable impact is bounded by the proportion of lifecycle work it controls.

The reused-process measurements model workloads such as test suites rebuilding their containers and long-lived PHP processes. They must not be interpreted as PHP-FPM preserving application objects or static PHP caches between requests.

### Eager assertions: a different kind of optimization

Consider an application declaring 1,500 services while resolving only 500.

With eager registration assertions active, the registration phase loads all 1,500 fixture classes. With eager assertions disabled, only the 500 needed classes are loaded.

Three distinct changes occur:

- **Work displaced:** loading necessary classes moves from registration to resolution.
- **Work eliminated:** unused classes are never loaded.
- **Guarantees relaxed:** some invalid unused registrations are no longer diagnosed.

A dedicated invalid-binding probe verifies the last point.

An invalid used binding fails during resolution when eager assertions are disabled. An invalid unused binding may never fail at all.

This is not a transparent optimization. It is an explicit choice of diagnostic policy.

The default remains strict. Applications can opt out when the cost of eager validation is undesirable and the diagnostic trade-off is acceptable.

**Evidence:** Dependency resolution transfer experiment, raw matrix, confirmatory measurements.

## 4. Template rendering revisited

### The attribution problem

The second iteration compares kaly-tpl 0.7.0 and 0.8.0.

The new version introduces both internal optimizations and conventional partial-rendering helpers. These changes must be evaluated independently.

A comparison between an older version rendering one partial per item and a newer version rendering one partial per collection would confound a library optimization with a consumer-code improvement.

The experiment therefore introduces five variants.

| Variant | Version | Rendering structure        |
| ------- | ------- | -------------------------- |
| T-A     | 0.7.0   | Partial per item           |
| T-B     | 0.8.0   | Identical partial per item |
| T-C0    | 0.7.0   | Partial per list           |
| T-C     | 0.8.0   | Identical partial per list |
| T-D     | 0.8.0   | Inline loops               |

T-C0 is the critical attribution control.

Rendering an entire list in one isolated template scope was already possible in version 0.7.0. The newer API makes that structure more convenient; it does not invent the underlying performance opportunity.

### Granularity dominates

The following measurements represent pure warm rendering of 50 sections containing 10 items each, with escaping-only templates.

| Variant          | OPcache OFF | OPcache ON |
| ---------------- | ----------- | ---------- |
| 0.7.0 — per item | 7.96 ms     | 1.85 ms    |
| 0.8.0 — per item | 8.32 ms     | 1.73 ms    |
| 0.7.0 — per list | 1.25 ms     | 0.56 ms    |
| 0.8.0 — per list | 1.30 ms     | 0.56 ms    |
| 0.8.0 — inline   | 0.49 ms     | 0.43 ms    |

Both OPcache configurations run inside the same PHP Docker image. Data preparation and correctness verification are measured separately.

The library-version improvement is not robustly distinguishable from measurement variability at this precision.

The consumer-code improvement, however, is substantial.

On version 0.8.0, moving from per-item partials to per-list partials is approximately 6.4 times faster without OPcache and 3.1 times faster with OPcache in this structural workload.

Presentation-heavy workloads show the same strong benefit from reducing repeated scopes, although individual timing observations vary. In particular, the regenerated 50-section presentation workload with OPcache enabled does not preserve the expected inline-versus-list ordering.

The robust conclusion is therefore about the cost of repeated isolation, not a universal ranking of template structures.

### What isolation costs

Zendtop makes the structural difference visible.

For 20 sections containing 10 items, rendered six times using kaly-tpl 0.8.0:

| Metric                               | Per item | Per list | Inline |
| ------------------------------------ | -------- | -------- | ------ |
| Isolated render scopes               | 1,332    | 132      | 12     |
| Scope-machinery cumulative allocations | 24.1 MB  | 2.5 MB   | 0.2 MB |
| Context-construction category calls  | 3,738    | 138      | 18     |
| Escaping category calls              | 7,466    | 7,466    | 7,466  |

These profiles were captured with OPcache disabled. Allocation volumes are cumulative, not simultaneous memory occupancy. Explicitly instrumented output-buffering internals receive most of that allocation attribution (22.0 MB per item); the surrounding closure receives the smaller remainder.

The useful payload is unchanged. The escaping work remains identical.

What changes is the amount of machinery surrounding that payload: variable preparation, context construction, isolated execution, buffering and result construction.

A partial has a cost because it provides a boundary. Repeating that boundary hundreds of times amplifies its cost, even when each individual boundary is inexpensive.

This resembles what earlier Heavy World experiments observed with database transactions, repeated queries and test preparation.

**The granularity of an abstraction can matter more than the efficiency of its implementation.**

### Developer experience is also a performance mechanism

A developer normally chooses an API because it expresses an operation conveniently, not because they have measured its runtime cost.

Template APIs should therefore make efficient structures natural without hiding meaningful isolation boundaries.

Use inline loops for simple local markup:

```
<?php foreach ($items as $item): ?>
    <li><?= $v->e($item->name) ?></li>
<?php endforeach ?>
```

Use a list partial when a collection represents a reusable view:

```
<?= $v->partial($items, 'item-list') ?>
```

Use item partials when individual items genuinely deserve independent template scopes:

```
<?= $v->partials($items, 'item') ?>
```

Each structure is legitimate. The most efficient choice is the one whose abstraction boundary matches the actual responsibility of the content.

Not every repeated HTML element needs to become an isolated component.

**Evidence:** Template rendering transfer experiment, raw matrix, Zendtop profiles.

## 5. When an experiment improves the library

The template investigation also demonstrates an important feedback mechanism.

Although kaly-tpl 0.8.0 reduces repeated variable validation, it introduces additional path-resolution work to support relative template namespaces.

The profile shows both effects.

| Operation category  | 0.7.0 | 0.8.0 |
| ------------------- | ----- | ----- |
| Variable validation | 5,082 | 1,842 |
| Path resolution     | 1,404 | 4,091 |

Part of the saved work was being spent on a new feature.

A subsequent investigation identified the precise mechanism: even when the template file path was already cached, its namespace was being derived again during rendering.

The namespace has the same lifetime as the resolved template path. There is no reason to recompute it on every partial invocation.

The correction, released in [kaly-tpl 0.8.1](https://github.com/lekoala/kaly-tpl/tree/0.8.1), stores the namespace alongside the resolved path in the existing locator cache.

The upstream follow-up profiling reported:

| Operation                      | 0.7.0 | 0.8.0 | 0.8.1 patch |
| ------------------------------ | ----- | ----- | ----------- |
| Path-resolution category calls | 1,404 | 4,091 | 1,427       |
| `namespaceOf()`                | 0     | 1,332 | 0           |
| `splitName()`                  | 23    | 1,355 | 23          |

Approximately 99% of the additional path-resolution calls disappeared.

The separately reported rendering improvements were modest, around 1–3% depending on the configuration. The important result is structural: the new namespace semantics are preserved while redundant derivation is eliminated.

No additional cache infrastructure, public API or invalidation policy was required.

These follow-up measurements are upstream observations, not a new complete Heavy World matrix. The historical 0.8.0 evidence remains unchanged.

This is the optimization feedback loop in its simplest form:

```
flowchart TD
    A[Measure a representative workload] --> B[Identify unexpected work]
    B --> C[Explain its runtime mechanism]
    C --> D[Simplify the owning library]
    D --> E[Verify correctness and performance]
    E --> F[Measure optimization transfer]
    F --> A
```

An experiment becomes considerably more valuable when it can explain where the next improvement belongs.

## 6. Transfer beyond the laboratory

The same investigation methodology has also been applied to the Kaly framework itself.

### Application composition

Kaly 0.21 exposes the new dependency-injection diagnostic policy at application level:

```
$app = App::create(__DIR__)
    ->eagerAssertions(false);
```

The option is propagated through module composition while remaining independent of application debug mode and PHP's global assertion configuration.

In the upstream DI preview benchmarks, disabling eager registration assertions reduced boot time in several application workloads.

| Workload                          | Eager ON | Eager OFF |
| --------------------------------- | -------- | --------- |
| Built-in demo                     | 6.05 ms  | 5.48 ms   |
| Documentation application         | 9.08 ms  | 7.42 ms   |
| OpenAPI endpoint                  | 8.32 ms  | 7.33 ms   |
| Synthetic unused-service workload | 8.31 ms  | 5.18 ms   |

These are separate framework-level measurements, not directly comparable with the Heavy World dependency-resolution matrix.

They nevertheless illustrate how an explicit library capability can become useful at application level.

### HTTP execution

The framework investigation subsequently expanded from application boot to the complete simulated HTTP cycle.

Zendtop identified opportunities to remove unnecessary work in:

- parsing unquoted HTTP header fields;
- conventional action ownership checks;
- language negotiation;
- conventional URL generation.

The resulting changes are included in Kaly 0.21.

| Simulated warm HTTP cycle | Before   | After    |
| ------------------------- | -------- | -------- |
| Plain text                | 25.77 µs | 23.35 µs |
| JSON                      | 21.56 µs | 19.48 µs |
| HTML                      | 38.21 µs | 35.73 µs |
| HEAD                      | 40.15 µs | 36.88 µs |
| Missing route             | 25.62 µs | 23.27 µs |

The measurements use PHP 8.6.0 with CLI OPcache enabled, JIT disabled and assertions compiled out. DI and TPL remain fixed at version 0.8.0 throughout this comparison.

They exclude network transfers, web-server overhead and PHP-FPM startup. No consistent cold-start improvement was demonstrated by the HTTP optimization pass.

The investigation also identified optimizations that were not worth implementing. PSR-7 request construction, for example, remains unchanged because skipping immutable message operations would require assumptions about factory defaults that the framework should not make.

Avoiding an unjustified optimization is a valid experimental outcome.

**Upstream evidence:** [Kaly boot and HTTP profiling](https://github.com/lekoala/kaly/blob/0.21.0/benchmarks/README.md), [Kaly 0.21 runtime investigation](https://github.com/lekoala/kaly/blob/0.21.0/benchmarks/http-0.21.md).

## 7. A vocabulary for optimization

Across the experiments, five distinct effects emerge.

| Effect             | Meaning                                                             | Example                                             |
| ------------------ | ------------------------------------------------------------------- | --------------------------------------------------- |
| Work eliminated    | An operation is no longer necessary                                 | Removing redundant namespace derivation             |
| Work displaced     | An operation happens at a different point in the lifecycle          | Loading needed services during resolution           |
| Work avoided       | An unnecessary execution path is never entered                      | Never loading unused service classes                |
| Work concealed     | Repeated demand remains but origin execution is bypassed            | Memoization of redundant repository calls           |
| Guarantees relaxed | An operation disappears because its guarantee is no longer required | Skipping eager diagnostics for unused registrations |

There is also a sixth category that must remain visible: **work unaffected**.

Constructing required service objects, escaping dynamic HTML and validating meaningful HTTP input are examples of legitimate work that an optimization may leave unchanged.

This vocabulary prevents us from treating every reduction in elapsed time as the same kind of improvement.

It also prevents an important mistake: comparing implementations with different guarantees as though they were equivalent.

## 8. The cache decision

The findings of Phase IV reinforce the conclusions of Phase III.

Before introducing a new cache, determine whether the work can be removed, reduced, grouped or moved to its natural owner.

For template rendering, several distinct mechanisms are available:

| Mechanism              | Reused information                    | Main obligation                 |
| ---------------------- | ------------------------------------- | ------------------------------- |
| Template locator cache | Resolved file and namespace           | Configuration and path validity |
| OPcache                | Compiled PHP code                     | Source and deployment validity  |
| List partial           | One execution scope for several items | Appropriate consumer structure  |
| HTML fragment cache    | Previously rendered output            | Data and context validity       |

These mechanisms are not interchangeable.

An HTML fragment cache can avoid almost the entire rendering lifecycle, but it introduces a new correctness problem. The cached result depends on more than the explicit template variables: locale, shared data, permissions, formatting configuration, nested templates and deployment state may all influence its validity.

Furthermore, a PHP partial may contribute to shared render state through blocks, stacks or other side effects. Returning cached HTML alone does not reproduce those contributions.

Caching rendered output can be appropriate for expensive, explicitly cacheable fragments. It is not a general solution to inexpensive but excessively granular rendering.

No general-purpose HTML partial cache has been introduced as part of this investigation.

The preferred order remains:

1. Remove redundant demand.
2. Choose appropriate work boundaries.
3. Eliminate repeated invariant computations.
4. Reuse stable structural information.
5. Introduce result caching only when its economic and correctness contracts justify it.

## 9. Measurement methodology

Phase IV extends the laboratory's existing methodology with runtime profiling and longitudinal comparisons.

### Preserve the historical baseline

Published experiments remain evidence about the exact versions and environments under which they were performed.

New versions are measured against that baseline. Historical results are not overwritten merely because a newer implementation becomes available.

### Isolate the source of improvement

Change one meaningful dimension at a time.

Distinguish transparent implementation changes from consumer-code changes, diagnostic policy changes and environment changes.

Use attribution controls when an improvement was already possible before a new API or library version.

### Separate measurement from explanation

Unprofiled executions establish performance comparisons.

Zendtop profiles explain where work occurs and how its structure changes. Profiler overhead varies with the workload and can amplify call-count differences, making profiled elapsed-time comparisons unreliable.

Function call counts, exclusive-time attribution and cumulative allocations should be interpreted according to what the profiler actually observes.

### Measure complete, explicit lifecycles

Distinguish initialization, first execution, subsequent execution, preparation, verification and harness overhead.

Correctness hashing and oracle computation must not silently become part of the measured application cost.

Fresh CLI processes, reused PHP processes and real HTTP requests have different lifecycle boundaries. Their measurements must not be conflated.

### Preserve correctness and negative evidence

Verify every sample, not only an aggregated representative sample.

Use equivalent input data, output contracts, service identities and relevant side effects.

Preserve invalid alternatives, failed hypotheses, measurement instability and counterexamples.

A benchmark that disproves an optimization is not a failed experiment.

### Prefer structural regression contracts

CI should enforce deterministic guarantees:

- expected operation counts;
- equivalent outputs;
- object identity and isolation;
- complete experiment matrices;
- exact source revisions;
- observed runtime configuration;
- expected negative-control behavior.

Wall-time thresholds remain inappropriate for most shared CI environments.

## 10. The engineering feedback loop

The project now supports a repeatable process for improving software execution.

| Step     | Purpose                                                              |
| -------- | -------------------------------------------------------------------- |
| Observe  | Find where work accumulates                                          |
| Explain  | Identify the mechanism responsible                                   |
| Isolate  | Separate necessary work from accidental work                         |
| Simplify | Remove unnecessary operations at their natural owner                 |
| Validate | Preserve correctness and measure the actual improvement              |
| Transfer | Determine how much of the improvement survives in a broader workload |
| Preserve | Record the evidence so it can be reused                              |

This process operates across several scales:

- individual library functions;
- reusable framework services;
- application execution paths;
- integration-test and end-to-end lifecycles.

Not every improvement transfers equally.

The DI investigation demonstrates that an implementation can perform substantially less internal work, with the largest measurable benefit appearing once class-loading costs are amortized.

The template investigation demonstrates that consumer structure can dominate library efficiency.

The framework investigation demonstrates that small, localized runtime simplifications can accumulate without introducing new architectural mechanisms.

Together, these are complementary outcomes rather than competing optimization strategies.

## 11. Implications for agent-assisted development

An agent can easily optimize a function without understanding whether that function matters to the complete workload.

It can add a cache that improves a benchmark while introducing a coherence problem. It can reduce a visible operation count while moving the same work behind a different abstraction. It can produce a faster implementation by accidentally weakening its guarantees.

A persistent experimental laboratory provides a counterweight to these tendencies.

It gives agents reusable evidence about:

- which mechanisms have already been investigated;
- which hypotheses were rejected;
- which conditions materially affect the results;
- which correctness contracts must be preserved;
- which measurements are necessary before making a claim.

The experimental knowledge becomes part of the engineering infrastructure.

An agent should not need to rediscover why a particular optimization was accepted, rejected or deliberately left as an explicit consumer decision.

The repository should preserve not only the resulting code, but also the evidence that explains its design.

## 12. Conclusion

Heavy World began by questioning the repeated reconstruction of a test world.

It has gradually revealed a more general property of software architecture: execution cost accumulates whenever work is performed at a finer granularity, a higher frequency or a broader scope than its actual responsibility requires.

The solution is not always a faster algorithm.

Sometimes it is a better lifecycle.

Sometimes it is a different abstraction boundary.

Sometimes it is a more explicit diagnostic policy.

Sometimes it is simply recognizing that an operation does not need to happen again.

Phase IV brings these observations together by connecting structural evidence, runtime profiling and application-level measurements.

**Optimize the work before optimizing its repetition. Measure the complete lifecycle before claiming a performance improvement. Preserve the guarantees before celebrating the result.**

The next optimization should begin with a better explanation of the work, not with a new mechanism for hiding its cost.

---

## Evidence and reproduction

Phase IV remains an evolving investigation. Its current measured iterations are dependency resolution and template rendering.

- [Phase III — The Cache Tax](pages/phase-3.html)
- [Findings index](findings.md)
- [Benchmark methodology](#9-measurement-methodology)
- [Dependency resolution transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/di-transfer/README.md)
- [Template rendering transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/tpl-transfer/README.md)
- [Raw benchmark artifacts](https://github.com/lekoala/heavy-world-experiment/tree/main/benchmarks/results)
- [kaly-di](https://github.com/lekoala/kaly-di)
- [kaly-tpl](https://github.com/lekoala/kaly-tpl)
- [Kaly](https://github.com/lekoala/kaly)
- [Zendtop](https://github.com/prateekbhujel/zendtop)

Run the Phase IV experiments from a development checkout:

```
make bench-di-transfer
make bench-tpl-transfer
```

Profiling remains optional. See the individual experiment reports for pinned revisions, environment requirements and reproduction commands.

All elapsed-time measurements are environment-dependent. The transferable evidence lies primarily in the observed mechanisms, structural counts, preserved guarantees and explicitly documented limitations.
