# Query cost — structural regression contracts

Can structural regression contracts detect inefficient implementations that
remain functionally correct? This experiment validates the kaly-db query
diagnostics (`QueryRecorder`, `QueryReport`, parameter fingerprints,
repeated-read and duplicate-read signals) against realistic workload shapes
instead of synthetic strings.

## Protocol

Operation: customer order history — an aggregate read returning the customer,
their orders with lines, product names and payment statuses. Five
implementations with an identical functional contract:

| Variant | Shape | Intended behavior |
| --- | --- | --- |
| q0 | 4 constant queries | Efficient reference: customer, orders, one joined line read, one payment read |
| q1 | N+1 lazy-style reads | Negative control: per-order lines and payment, per-line product |
| q2 | q0 + repeated guard read | Negative control: identical customer re-read inside the assembly loop |
| q3 | per-order traced SQL | Negative control: `/* order:ref */` annotations defeat shape aggregation |
| q4 | chunked IN-list loading | Legitimate batched loading, 25 orders per chunk |

The variants are permanent negative/positive controls: they all pass the
functional correctness proof (identical observable results at every scale),
including the deliberately inefficient ones. Scaling dimensions: customers
holding exactly 1, 10, 25, 50 and 100 orders, built through the real services
in a committed disposable schema. Measurement: one `QueryRecorder::capture`
per cell, parameter fingerprints explicitly enabled.

## Measured results

Artifact: `benchmarks/results/query-cost.json` (PostgreSQL 18.7, PHP 8.4.15,
kaly-db 0.3.x).

| Variant | Queries at scale 1 → 100 | Distinct shapes | Diagnostic signal |
| --- | --- | --- | --- |
| q0 | 4 → 4 (constant) | 4 | none |
| q1 | 5 → 302 (linear) | 5 | repeated reads (3 shapes) |
| q2 | 5 → 104 (linear) | 4 | duplicate reads (identical parameters) |
| q3 | 4 → 202 (linear) | 4 → 202 (linear) | distinct-shape explosion, signals silenced |
| q4 | 4 → 10 (stepwise) | 4 | repeated-read signal fires **legitimately** above one chunk |

Findings:

1. **The functional contract alone cannot separate these implementations** —
   all five return identical data at every scale. Only structural measurement
   distinguishes them, which is the premise of the experiment.
2. **Query-count growth classification separates the variants cleanly**:
   constant (q0), linear (q1/q2/q3), stepwise (q4: two extra queries per chunk
   of 25 orders — asymptotically still linear, merely with a much smaller
   slope). The structural
   assertions classify growth shape rather than imposing a universal constant
   query-count requirement — q4 must remain allowed.
3. **The repeated-read and duplicate-read diagnostics discriminate correctly**:
   q1 fires repeated-reads (same shapes, distinct parameter sets), q2 fires
   duplicate-reads (identical parameters). Neither fires for q0.
4. **q3 demonstrates the limits of shape-level analysis**: annotating SQL with
   per-execution tracing comments — a realistic observability habit — produces
   202 distinct shapes at scale 100 and silences both repetition diagnostics,
   because aggregation happens on the exact SQL string. Applications using
   execution-context comments should normalize them before shape analysis or
   expect this blindness.
5. **Repeated reads are not universally regressions** (P2.4): q4's chunked
   loading legitimately fires the repeated-read signal above 25 orders, and
   the read-verify-write consistency-check probe produces a duplicate-read
   signal that is the entire point of the operation. Exemptions must stay
   local, explicit, bounded and visible in reports — the artifact carries the
   justification next to the measurement.

## Diagnostics integration validation (P2.3)

Verified against the released kaly-db primitives:

- capture around a business operation — the measurement loop itself;
- inclusive nested captures — an outer capture includes inner events (probed);
- test-scoped measurement — open/close capture spanning several operations;
- request-scoped measurement — `bin/query-cost-server.php` opens one capture
  per HTTP request and reports `X-Query-Count` headers, verified end-to-end
  over the built-in PHP server;
- assertion propagation outside the application error boundary —
  `QueryRecorder::capture()` rethrows application failures **by design**, so
  failure-tolerant measurement uses `open()`/`close()` and asserts on the
  report afterwards; this API fact is now documented evidence;
- parameter fingerprints verified explicitly enabled
  (`fingerprintedQueryCount === queryCount` for parameterized queries);
- observation boundaries verified: transaction control issued through
  `TransactionManager` (native `PDO::beginTransaction`) and queries issued
  through a native PDO handle are **invisible** to the recorder — the probe
  confirms zero captured events for both. Shape analysis must be paired with
  transaction-control awareness, the same lesson as the Doctrine negative
  control;
- positive instrumentation canary: a sentinel query is observed, proving the
  suite does not silently measure nothing.

`MeasuredRequestHandler` exists in kaly-tests `main` but is not yet released
and targets PSR-15 applications, which Heavy World is not; the request-scope
demonstration therefore uses a local probe server, validating the same
one-capture-per-request pattern without modifying upstream packages.

## Conclusion

Structural regression contracts on query work are practical with the released
Kaly primitives: growth classification plus the repeated/duplicate diagnostics
detect every inefficient variant while letting the legitimate batched
implementation pass. The contracts are ordinary PHP assertions over
`QueryReport` facts — no global query guard, no new DSL. The two
caveats that must travel with any adoption: exact-SQL shape aggregation is
defeated by per-execution SQL annotations, and the recorder sees neither
transaction control nor native-PDO traffic. The design lesson for future
instrumentation: observability metadata should travel in the observation
events rather than inside the SQL text — annotating the observed object
changes its identity and blinds the observer. A generic SQL comment stripper
is deliberately **not** recommended: comments can carry engine-specific
directives, so the limitation must be documented rather than normalized away.

## Limitations

- Single-database single-process measurements; no concurrency dimension.
- SQL durations are environment-dependent micro-timings and are reported as
  facts, not thresholds; CI asserts structure only.
- The order-history operation is one aggregate read; other shapes (search,
  pagination, reporting) may expose different pathologies.
- Growth classification in the assertions is calibrated to the 1–100 scale
  range of the protocol.

## Reproduction

```sh
php bin/query-cost.php            # full matrix → benchmarks/results/query-cost.json
php tests/assert-query-cost.php   # structural contracts
make bench-query-cost             # both
make bench-query-cost-ci          # reduced CI gate (scales 1/25/50)
```
