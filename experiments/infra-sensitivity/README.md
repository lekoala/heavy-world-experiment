# Infrastructure sensitivity — latency as a transversal dimension

How sensitive are different architectural strategies to infrastructure
latency? A fast local database can hide excessive sequential round trips; a
slower or remote database exposes the same architecture as a bottleneck. This
experiment replays the **P2 query-cost variants unchanged** (q0 constant-count,
q1 N+1, q4 batched) under controlled network latency and measures how
structural query work translates into wall time per infrastructure condition.

## Terminology

Three distinct quantities, kept separate throughout:

- **PDO operation duration** — wall time of one `query()` / `prepare`+`execute`
  / re-`execute` call, as measured in the artifact's `operationCost` section.
- **Network round trip** — one request/response exchange at TCP level,
  validated with the raw echo probe, never with PostgreSQL.
- **PostgreSQL protocol exchanges** — the messages a driver actually sends;
  approximated only by proxy chunk counts, never equated with SQL statement
  counts.

## Mechanism (P4.1)

`benchmarks/infra/latency-proxy.php` — a small experiment-local TCP proxy in
PHP (no Python dependency): a `stream_select` event loop with microsecond
resolution listening on 127.0.0.1, forwarding to the disposable PostgreSQL
whose host/port are parsed from the effective `HEAVY_WORLD_DSN` (non-loopback
topologies are refused explicitly). Model correctness matters:

- Latency applies **per network flight, not per TCP segment** — chunks of one
  response burst pipeline behind the first, as on a real network. Two earlier
  prototypes violated this (per-chunk delays; reads serialized behind
  sleeps/spins), producing a spurious ~6× cost multiplier. The final loop
  never blocks reads behind sleeps, timestamps chunks on arrival, and
  re-queues partial writes until the socket accepts them.
- **Mechanism validation is part of the protocol** (`echo-probe.php`,
  versioned): a raw echo server measures single-byte round trips with no
  PostgreSQL involved. At nominal 1 ms one-way the proxied echo costs
  2.20 ms versus 0.019 ms direct — exactly direct + 2 × nominal, confirming
  per-flight semantics.
- **The proxy is not transparent**: even at the 0 ms control level it adds
  roughly 0.1 ms per PDO operation (0.14 → 0.23 ms simple) because every
  flight crosses two extra user-space hops. Measured levels therefore include
  this floor; comparisons across proxied levels remain valid, and the
  baseline-direct row is reported separately rather than equated with the
  control.
- No host-wide network settings; one proxy process per level, killed after
  the level completes.

**Nominal one-way delay is only the mechanism input.** Interpretation uses the
measured per-operation durations, probed before every benchmark group.

## Measured results

Artifact: `benchmarks/results/infra-sensitivity.json` (PostgreSQL 18.7, PHP
8.4.15, scale 50 orders/customer, 3 repetitions per cell, medians). All
numbers below are generated from this single reference artifact.

| Level | PDO simple op | fresh prepare | reused prepare | q0 wall | q1 wall | q4 wall | q1/q0 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| baseline direct | 0.14 ms | 0.14 ms | 0.04 ms | 4.3 ms | 32.8 ms | 3.5 ms | 7.6× |
| proxy 0 ms control | 0.23 ms | 0.21 ms | 0.07 ms | 6.1 ms | 53.6 ms | 11.0 ms | 8.8× |
| nominal 0.5 ms | 5.35 ms | 5.17 ms | 1.76 ms | 19.3 ms | 812.7 ms | 37.4 ms | 42.0× |
| nominal 1 ms | 8.49 ms | 9.58 ms | 3.16 ms | 37.7 ms | 1374 ms | 51.2 ms | 36.4× |
| nominal 2 ms | 15.87 ms | 15.69 ms | 5.33 ms | 62.3 ms | 2266 ms | 88.1 ms | 36.4× |
| nominal 5 ms | 33.93 ms | 34.05 ms | 11.37 ms | 135.8 ms | 5138 ms | 206.0 ms | 37.8× |

Low-latency rows are noise-sensitive (the q1 baseline wall time varied
between 33 ms and 103 ms across repetitions in earlier runs); the sensitivity
reading relies on ratios across levels within one artifact, not on any single
cell. The assertions pin the ordering and widening pattern, never absolute
values.

Findings:

1. **Structural optimizations reduce sensitivity, not just absolute runtime.**
   The q1/q0 wall-time ratio widens from 7.6× locally to 36–42× under a few
   milliseconds of added latency. The N+1 variant is not merely slower — its
   disadvantage *grows* with infrastructure distance. 33 ms locally becomes
   5.1 seconds at nominal 5 ms, while the constant-count variant stays at
   136 ms. The infrastructure does not create the problem; it reveals and
   amplifies it.
2. **A statement is not a round trip** (P4.2's central caution, measured).
   The per-operation cost depends on the protocol shape: fresh
   `prepare`+`execute` costs about the same as a simple-protocol query, but a
   **reused prepared statement costs 3× less per execution** under latency
   (5.3 ms vs 15.9 ms at nominal 2 ms; the gap persists even locally,
   0.04 vs 0.14 ms). PDO statement lifecycle and driver behavior produce
   protocol-level costs invisible in SQL statement counts — and invisible to
   the kaly `QueryRecorder`, which observes statements, not wire traffic.
   Whether fixture building and repetitive writes could benefit from explicit
   statement reuse is a targeted follow-up question; this experiment does not
   justify any automatic statement cache upstream.
3. **Protocol evidence corroborates the timing.** With lifecycle-correct
   attribution (every connection opened, measured and fully released in a
   dedicated scope), the N+1 workload connection relays a median of 923 TCP
   chunks for 152 statements (~6 per statement) while q0 relays 35 for 4
   statements and q4 relays 47 for 6 — against 9 chunks for an empty
   connection's setup. Chunk counts are approximate (TCP segmentation ≠
   PostgreSQL messages) but their ratios match the query-count ratios.
4. **The naive model `walltime ≈ statements × operation cost` needs the
   correct per-shape cost.** At nominal 1 ms, q1's 152 statements × 9.6 ms
   fresh-prepare cost predicts ~1.46 s ≈ observed 1.37 s. The same model with
   the reused-prepare cost would under-predict by 3×. The correct theoretical
   unit is protocol round trips, and they must be measured, not derived.
5. **Batching stays in the constant-count sensitivity class.** q4/q0 is
   0.8–1.9× across levels — batching amplifies slightly more than constant
   counts because its chunked queries still pay round trips, but it remains
   orders of magnitude away from the N+1 sensitivity. The structural lesson
   of P2 survives amplification.
6. **Sensitivity changes what parallelism could buy** (hypothesis, not
   evidence): latency-bound sequential round trips are exactly the cost that
   parallel workers can overlap — but parallelism also multiplies fixture
   cost and database contention. Both dimensions should be measured jointly
   rather than searching for an optimal worker count; this is the open
   question for P6.

## Methodological failures preserved

Two measurement prototypes were wrong before the final mechanism, and the
failures are kept here because they are the reusable knowledge:

- **asyncio per-chunk delay**: every TCP segment paid the full latency,
  inflating multi-segment responses — a ~6× phantom multiplier.
- **busy-spin precision fix**: spinning blocked the event loop, so burst
  chunks could not even be *read* during a write delay — the same phantom
  multiplier survived.
- **connection reference leaks**: a PDOStatement keeps its connection alive;
  `$pdo = null` alone left workload connections open, scrambling per-connection
  chunk attribution until every reference (`$pdo`, `$st`, `$db`, `$instance`)
  was released inside a dedicated scope.

Any latency-injection experiment built on naive proxying risks reproducing
these artifacts.

## Limitations

- The proxy idealizes pipelining *within* simultaneous bursts only; real WAN
  behavior includes jitter, loss and bandwidth effects this experiment does
  not model. Comparative sensitivity across workload shapes is the goal, not
  absolute calibration.
- Proxy chunk counts are approximate protocol evidence: TCP segmentation does
  not map exactly to PostgreSQL messages. They are exported but never
  asserted as exact counts.
- The protocol decomposition of *why* fresh prepares cost multiple round
  trips (parse/bind/execute sync boundaries in PDO_pgsql) is inferred from
  timing ratios and chunk counts, not wire captures.
- CPU, jitter, TLS and connection-pooling effects are out of scope.

## Reproduction

```sh
php bin/infra-sensitivity.php                # → benchmarks/results/infra-sensitivity.json
php tests/assert-infra-sensitivity.php       # structural contracts
php benchmarks/infra/echo-probe.php server 55991 &   # mechanism validation
php benchmarks/infra/echo-probe.php client 55991
make bench-infra-sensitivity                 # both
make bench-infra-sensitivity-ci              # CI gate (scale 30, 2 reps — above the q4 chunk size)
```
