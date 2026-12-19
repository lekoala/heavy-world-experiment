# Observation Tax — feasibility probe

Status: **feasibility probe measured**. This is not the complete Observation Tax
experiment and none of the timings below is a portable performance constant.
The probe answers a narrower question: can observation cost, observation
fidelity and decision-relevant utility be measured as distinct properties
without changing canonical business output?

Raw artifact: `benchmarks/results/observation-tax.json`
Structural assertions: `tests/assert-observation-tax.php`

## Existing observation exposure in Heavy World

The initial inventory found four places where observation may affect its own
measurements:

1. **Representation Tax — row-transfer instrumentation.** Both the direct SQL
   iterator and the Doctrine driver meter count rows, column values and logical
   payload bytes; detailed paths also time statement execution and row fetching.
   The byte accounting inspects every scalar value. This is exactly the kind of
   high-frequency work that can penalize row-heavy representations more than
   query-heavy ones, so absolute timings in that experiment must not be read as
   uninstrumented production timings even when every variant receives the same
   instrumentation.
2. **Coordination Tax — application query observation plus PostgreSQL activity
   polling.** Critical statement duration is exact application-boundary
   evidence, while `pg_stat_activity` is sampled every 5 ms by the parent. The
   published artifact already scopes that sampling as secondary evidence: it can
   miss or misattribute short waits and adds monitor queries during the measured
   concurrency window.
3. **DI and template transfer — Zendtop attribution.** The pinned Zendtop build
   (`6c178387572334510a0fac38a11709a4feab7f49`) is reproducible only in the
   docker PHP environment because the host PHP binary cannot load dynamic
   extensions. Prior reports already measured material and variable profiler
   overhead: approximately +36% to +75% for short call-dense DI processes, and
   noise-dominated estimates up to roughly +90% in template profiling. Those
   profiles explain attribution inside one profiled run; they are not valid
   elapsed-time comparisons across implementations.
4. **SQL demand and repeated-query diagnostics.** Query observers provide
   decision-useful structural counts, but they are themselves work in the measured
   path whenever they time or classify every statement. Their value must therefore
   be assessed as information gained per unit of observer cost, not as free truth.

## Probe design

The probe reuses the Representation Tax fixture shape and canonical result
contract rather than introducing a new business case. The full measured profile
contains 100 orders, 1,000 order lines and 300 payment-attempt rows read by the probe. Every execution preserves the same
canonical detailed multi-collection order digest.

SQL workloads:

| workload | injected condition | independent structural fact |
| --- | --- | --- |
| `grouped-reference` | none | 3 statements, 1,400 rows, 22,828 logical payload bytes |
| `repeated-queries` | N+1 line/payment reads | 201 statements, same 1,400 canonical rows |
| `join-multiplied` | multi-collection join amplification | 1 statement, 3,000 transferred rows, 197,979 logical payload bytes |

Tight-loop workloads use 20,000 deterministic items. `loop-reference` normalizes
once per item; `loop-redundant-normalization` normalizes twice and verifies
equality, preserving the same checksum while injecting a localized redundant
call.

Observation strategies are contracts, not a presumed hierarchy:

- **O0**: no in-path observation; external harness timing only.
- **O1**: coarse wall/CPU/memory boundary measurements.
- **O2**: lightweight aggregate structural counters.
- **O3**: aggregated detailed timings, logical byte accounting and query or
  operation fingerprints; no retained events.
- **O4-collect**: retained detailed events without event export.
- **O4-export**: retained detailed events plus JSON serialization/export.

Each combination ran five times in alternating order: 150 child samples total.
The grouped-reference SQL workload and reference loop are the negative controls:
they preserve the same canonical output without the injected repeated-query,
join-amplification or redundant-call defect. Reference statement/row/byte facts
and canonical outputs were established independently in the parent before
measurement. Structural counts are primary; wall and CPU timings are local
supporting evidence.

## Feasibility evidence

### Fidelity is separable from cost

Every in-contract O2/O3/O4 sample exactly matched independently computed
statement, row and column-count facts. O3/O4 also matched byte proxies and query
or operation fingerprints. No canonical mismatch occurred in any of the 150
samples. O0/O1 do not report those facts because SQL and loop events are outside
their declared contract; the probe treats that as a boundary, not a defect.

This is the central feasibility result: structural fidelity can be verified
independently while cost and utility are measured separately.

### SQL observation cost is real but timing-noise sensitive

Median workload wall times in the local full run:

| SQL workload | O0 | O2 | O3 | O4 collect | O4 export |
| --- | ---: | ---: | ---: | ---: | ---: |
| grouped reference | 3.721 ms | 3.297 ms (−11.4%) | 5.080 ms (+36.5%) | 5.236 ms (+40.7%) | 6.140 ms (+65.0%) |
| repeated queries | 33.238 ms | 49.103 ms (+47.7%) | 45.754 ms (+37.7%) | 51.190 ms (+54.0%) | 39.424 ms (+18.6%) |
| join multiplication | 8.696 ms | 7.654 ms (−12.0%) | 17.225 ms (+98.1%) | 16.007 ms (+84.1%) | 19.544 ms (+124.7%) |

The negative SQL overheads are not evidence that instrumentation speeds up the
read; they are local database/scheduler noise in short child processes. That
negative result is important: a small SQL probe cannot yet produce a stable
portable observation-overhead estimate from wall time alone. It can still
produce exact structural fidelity and clear memory/artifact evidence.

Retained events have a direct memory cost. In the grouped SQL read, O4 retained
about 574 kB more than the uninstrumented canonical payload path; in join
multiplication the difference was about 1.2 MB because 3,002 events were
retained. Event JSON export added 131–312 kB per SQL read and 0.581–1.540 ms
of measured serialization time in this environment.

### Tight-loop observation cost is large; memory and export separation is clean

| loop workload | O0 | O2 | O3 | O4 collect | O4 export |
| --- | ---: | ---: | ---: | ---: | ---: |
| reference | 3.585 ms | 4.990 ms (+39.2%) | 11.662 ms (+225.3%) | 35.376 ms (+886.8%) | 24.010 ms (+569.7%) |
| redundant normalization | 6.126 ms | 7.394 ms (+20.7%) | 19.034 ms (+210.7%) | 47.289 ms (+671.9%) | 39.519 ms (+545.1%) |

Retained-event memory rose from hundreds of bytes of workload delta to about
16.1 MB for 40,000 reference-loop events and 23.6 MB for 60,000 redundant-loop
events. Serialized event artifacts were 2.6 MB and 3.9 MB respectively, with
16.1 ms and 32.5 ms of measured JSON serialization time. Collection, retention
and export are therefore distinguishable: O4-collect already carries most wall
and memory cost, while export adds a separately measurable serialization cost.
The event serialization itself happens after workload timing, so the O4-export
workload-wall column is not expected to include `eventExportMs`. By contrast,
aggregate JSON serialization was only 0.003–0.010 ms across O2–O4 cells in this
run: the retained-event artifact, not the small aggregate document, dominates
serialization cost.

Loop samples are CPU-bound but still vary substantially across fresh processes
in this shared environment; earlier smoke runs even produced negative O2 cells.
The exact percentages above are therefore local evidence only. The robust
separation is the order-of-magnitude cost growth from counters to per-operation
accounting to retained events, plus exact event and memory facts.

### Observation changes magnitude even when it does not change ranking

In this run the workload ranking remained unchanged under every observer:
grouped < join-multiplied < repeated for SQL, and reference < redundant for the
loop. The magnitude did not remain intact. Relative to the grouped SQL reference,
the repeated-query cost ratio was 8.9× uninstrumented, 9.0× under O3
and 6.4× under O4-export; the join ratio was 2.3× uninstrumented but 3.4× under
O3 and 3.2× under O4-export. This is exactly the measurement-fidelity risk the
phase must study: preserving rank order is not sufficient evidence that an
instrumented execution represents the uninstrumented execution.

### Utility differs by declared contract

The probe's machine-readable utility matrix shows a clean separation:

- O0/O1 provide only inferential coarse evidence. They may show that one run is
  slower, but they cannot structurally localize repeated SQL or redundant calls.
- O2 detects statement/row amplification structurally, but cannot localize it to
  a query fingerprint or operation type.
- O3 localizes repeated SQL through fingerprints (`lines.byOrderId`,
  `payments.byOrderId`) and the redundant loop through the `normalize` operation
  counter without retaining every event.
- O4 adds a retained event sequence that can explain ordering and recurrence,
  at the largest memory, serialization and wall cost.

A mechanism is therefore not defective merely because it does not observe an
event outside its contract. The useful comparison is which decision the contract
supports and what that decision costs.

### Process startup dominates small probes

In the uninstrumented reference cells, median in-child setup was 21.8–32.2 ms
for SQL children (connection plus warmup read) and 6.2–6.5 ms for loop input
generation. Median parent-minus-child process overhead was 143.5–149.1 ms for
SQL children and 144.2–146.9 ms for loop children in this local static-PHP
environment. That overhead covers process creation, PHP/autoload initialization,
output transport and process teardown; `setupMs` covers the in-child preparation
above. Neither is an observation overhead, but both are part of the complete
cost of a measurement harness that isolates each sample in a fresh process.
Small observation probes must either amortize that cost or report it separately;
hiding it would make observer overhead look smaller than it is.

## Verdict

A full Observation Tax experiment is justified, but a narrow one. Cost, fidelity
and utility can be meaningfully distinguished:

- fidelity can be exact and independently verified for structural facts;
- collection, retained memory, aggregate export and event export costs are measurable separately;
- utility can be classified as detection, localization or explanation without
  treating missing out-of-contract events as defects;
- instrumentation can distort cost ratios even when rankings survive.

The SQL timing result is deliberately inconclusive: database noise can dominate
short reads, so the full experiment must not become a benchmark of milliseconds
alone. Structural evidence and explicitly controlled repetition must remain the
primary evidence.

## Smallest justified full experiment

1. **SQL/representation core.** Keep only the three probe workloads above
   (grouped, repeated, join-multiplied) crossed with O0/O2/O3/O4 collect/export.
   Use the same canonical digest and independently computed structural facts.
   Increase within-process repetitions instead of multiplying fresh processes,
   and report database noise explicitly. Do not expand to all R1–R8
   representation variants.
2. **PHP tight-loop core.** Keep the redundant-call probe with calibrated item
   counts. Measure aggregated counters, detailed aggregated fingerprints,
   retained events, artifact bytes, memory retention and export serialization.
   This is the cleanest cost separation found in the feasibility probe. Include
   a post-hoc aggregation/analysis measurement over retained events so analysis
   cost is not hidden inside collection.
3. **Concurrency annex, deferred.** Measure `pg_stat_activity` polling on/off in
   one contended Coordination Tax cell, comparing exact application-boundary lock
   evidence against sampled backend evidence. Do this only after the SQL and
   tight-loop cores are stable.
4. **Zendtop reproducibility annex, not a new profiler matrix.** Reuse the pinned
   docker build procedure and existing artifacts to document host limitations,
   overhead variability and attribution boundaries in a form suitable for
   upstream feedback. Do not use profiled elapsed time as implementation ranking
   evidence.

## Explicit limitations

- Zendtop was not executed in this probe; prior pinned Heavy World artifacts are
  inventory evidence, not new measurements.
- PostgreSQL statistics and concurrency polling were not executed here.
- O0 cannot literally report its own internal timing; external harness timing is
  a measurement boundary, not zero observation of the universe. This paradox is
  part of the experiment design. O0 and O1 intentionally execute the same
  workload path in this probe; O1 is an evidence contract boundary, not a
  separately measurable implementation variant.
- Wall-clock overheads are local, short-process evidence. Negative overheads are
  preserved as noise evidence rather than explained away.
- Inline aggregation is fused with collection in O2/O3/O4. The probe measures
  aggregate serialization/export, but does not isolate the CPU cost of producing
  those aggregates or of post-hoc analysis over retained events; the full
  experiment must measure that distinction explicitly.
- Event export measures JSON serialization time and byte size in memory. It does
  not include filesystem writes, retention rotation, network transport or a
  telemetry backend.
- Retained events are deliberately simple PHP arrays. Their memory cost is
  evidence for this probe representation, not a universal cost of an optimized
  event encoding.
- The probe does not implement a complete Cartesian matrix and does not propose
  a new observability framework or upstream API.
