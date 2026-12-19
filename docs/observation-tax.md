# The Observation Tax

*What it costs to know where work happens — and when the act of measuring changes the answer.*

## The question

What is the cost of making a system observable, how does observation affect measurement fidelity, and how much decision-relevant information does each mechanism provide?

This is not primarily a profiler comparison. The feasibility probe separates three properties:

- **cost** — collection, retention, aggregation, serialization, export, memory and startup;
- **fidelity** — whether observed facts match independently established facts;
- **utility** — whether the evidence supports detection, localization or explanation.

## The central feasibility result

Cost, fidelity and evidence availability are separable.

In the measured probe, in-contract O2/O3/O4 strategies exactly matched independently computed statement, row and column-count facts. Canonical output was preserved in all 150 samples. At the same time, the costs of aggregation, retained memory, aggregate export and event export were distinct.

O0/O1 do not report SQL or loop facts because those events are outside their declared contract. That is a boundary, not automatically a defect.

## Observation can preserve ranking while distorting magnitude

In the local probe, workload rankings survived detailed instrumentation. Cost ratios did not.

Relative to the grouped SQL reference, the repeated-query workload was about:

| Observation level | Repeated-query cost ratio |
|---|---:|
| uninstrumented | 12.7× |
| detailed aggregated observation | 9.1× |
| retained/exported events | 7.0× |

The lesson is methodological: rank preservation is not proof that an instrumented execution represents the uninstrumented execution.

SQL wall-time overheads remained noise-sensitive in short child processes; some cells even showed negative overhead. Those cells are preserved as evidence that small SQL timings are not portable truth.

## Collection, retention and export are different costs

The tight-loop probe gave the clearest separation:

- aggregate counters were comparatively cheap;
- detailed per-operation accounting increased wall time materially;
- retained events dominated memory;
- JSON export added a separately measurable serialization cost.

For 20,000 loop items, retained events grew from hundreds of bytes of workload delta to roughly **16.1–23.6 MB** depending on the workload, with serialized event artifacts of **2.6–3.9 MB**. Aggregate JSON serialization was microseconds in the same run; the retained-event artifact, not the small aggregate document, dominated export cost.

## Timing semantics must be explicit

Detailed nested timings are not additive. In the loop observer, the `item` interval is inclusive and contains normalization intervals plus observer bookkeeping and remaining loop work. Adding `normalize + item` would double-count nested work.

SQL `driverMs` has different semantics: it sums disjoint PDO boundary intervals and is an attribution measure, not a complete workload breakdown.

An observation artifact therefore needs a timing-semantics contract before its numbers can be interpreted.

## Evidence availability is not yet diagnostic performance

The utility matrix separates what each contract exposes:

- coarse execution evidence may detect that something is slower but cannot localize why;
- structural counters can detect statement or row amplification;
- fingerprints can localize repeated queries or redundant operations;
- retained event sequences can explain recurrence and ordering at the largest cost.

This is evidence availability, not proof that an independent analyst will diagnose the problem. The harness already knew the injected defect identities. The smallest justified full experiment therefore includes a blinded diagnostic consumer compared against hidden ground truth.

## Practical decision guide

Before adding instrumentation, declare:

1. **which decision it supports** — detection, localization, explanation or audit;
2. **which events are in contract**;
3. **what is collected inline versus aggregated or analyzed later**;
4. **what is retained, for how long, and at what memory cost**;
5. **what export/serialization costs**;
6. **which timing intervals are inclusive, disjoint or nested**;
7. **how observed facts are independently validated**.

Do not infer uninstrumented production cost from a heavily instrumented run merely because the workload ranking survived.

## Current status

This is a measured feasibility probe, not the complete Observation Tax experiment. The next justified step is narrow: SQL/representation and tight-loop cores, plus a blinded diagnostic consumer. Concurrency and Zendtop remain annexes, not the initial matrix.

## Evidence

- [Observation tax feasibility probe](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/observation-tax/README.md)
- [Raw measured artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/observation-tax.json)
- [Cross-phase synthesis](synthesis.md)
