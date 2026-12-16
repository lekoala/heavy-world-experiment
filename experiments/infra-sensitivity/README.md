# Infrastructure sensitivity — latency as a transversal dimension

How sensitive are different architectural strategies to infrastructure
latency? A fast local database can hide excessive sequential round trips; a
slower or remote database exposes the same architecture as a bottleneck. This
experiment replays the **P2 query-cost variants unchanged** (q0 constant-count,
q1 N+1, q4 batched) under controlled network latency and measures how
structural query work translates into wall time per infrastructure condition.

## Mechanism (P4.1)

`benchmarks/infra/latency-proxy.php` — a small experiment-local TCP proxy in
PHP (no Python dependency): a `stream_select` event loop with microsecond
resolution listening on 127.0.0.1, forwarding to the disposable PostgreSQL.
Model correctness matters:

- Latency applies **per network flight, not per TCP segment** — chunks of one
  response burst pipeline behind the first, as on a real network. An earlier
  asyncio-based prototype violated this in two ways (per-chunk delays, and
  reads serialized behind sleeps/spins), producing a spurious ~6× multiplier.
  The PHP loop never blocks reads behind sleeps: chunks are timestamped on
  arrival and forwarded when `arrival + delay` passes.
- Validated against a raw echo server: nominal 1 ms one-way produces a
  measured echo round trip of 2.2–2.4 ms (2 × nominal + ~0.3 ms loop overhead).
- No host-wide network settings, no other connections affected; one proxy
  process per latency level, killed after the level completes.

**Nominal one-way delay is only the mechanism input.** What interpretation
uses is the *measured round-trip latency* per level, probed before every
benchmark group with repeated `SELECT 1` in three protocol shapes.

## Measured results

Artifact: `benchmarks/results/infra-sensitivity.json` (PostgreSQL 18.7, PHP
8.4.15, scale 50 orders/customer, 3 repetitions per cell, medians).

| Level | Measured simple RT | q0 wall | q1 wall | q4 wall | q1/q0 |
| --- | --- | --- | --- | --- | --- |
| baseline direct | 0.16 ms | 5.2 ms | 39.8 ms | 9.0 ms | 7.7× |
| proxy 0 ms control | 0.26 ms | 5.5 ms | 103.3 ms | 7.9 ms | 18.9× |
| nominal 0.5 ms | 4.4 ms | 23.8 ms | 789 ms | 29.1 ms | 33.1× |
| nominal 1 ms | 7.6 ms | 35.9 ms | 1325 ms | 50.0 ms | 36.9× |
| nominal 2 ms | 14.2 ms | 63.8 ms | 2320 ms | 96.3 ms | 36.3× |
| nominal 5 ms | 33.3 ms | 138.0 ms | 5003 ms | 198.1 ms | 36.2× |

Low-latency rows are noise-sensitive (the q1 baseline wall time varied
between 36 ms and 103 ms across repetitions even within one run); the
sensitivity reading relies on ratios across levels, not on any single cell.
The assertions therefore pin the ordering and widening pattern, never
absolute values.

Findings:

1. **Structural optimizations reduce sensitivity, not just absolute runtime.**
   The q1/q0 wall-time ratio widens from 7.7× locally to 33–37× under a few
   milliseconds of latency. The N+1 variant is not merely slower — its
   disadvantage *grows* with infrastructure distance, while q0 and q4 scale
   with a much smaller slope. An implementation that looks acceptable on the
   developer's machine (40 ms) becomes a 5-second operation under moderate
   latency; the constant-count variant stays at 133 ms under the same
   condition.
2. **A statement is not a round trip** (P4.2's central caution, measured).
   The per-statement cost itself depends on the protocol shape: a fresh
   `prepare`+`execute` costs roughly the same as a simple-protocol query, but
   a **reused prepared statement costs 2.5–3× less per execution** under
   latency (4.6 ms vs 13.9 ms at nominal 2 ms). PDO preparation and driver
   behavior produce protocol-level costs invisible in SQL statement counts —
   and, symmetrically, invisible to the kaly `QueryRecorder`, which observes
   statements, not wire round trips.
3. **The naive model `walltime ≈ statements × roundtrip` overestimates** —
   or rather, needs the *effective* per-statement cost: at nominal 1 ms,
   q1's ~150 statements × 7.3 ms simple-RT would predict ~1.1 s ≈ observed
   1.19 s; the model holds well here *because* every statement is a fresh
   prepare. The same model with `reusedRT` would under-predict by 3×. The
   correct theoretical unit is protocol round trips, not statements — and
   round trips must be measured, not derived.
4. **Batching is nearly as protective as constant counts.** q4 stays within
   1.5× of q0 at every level — the structural lesson of P2 (few, shaped
   round trips) survives amplification unchanged.
5. **The proxy itself is transparent**: the 0 ms control level reproduces
   baseline measurements within noise, validating that measured differences
   come from injected latency.
6. **Sensitivity changes what parallelism could buy** (interpretation, not
   measured here): latency-bound sequential round trips are exactly the cost
   that parallel workers can overlap — the higher the latency, the more
   worker parallelism amortizes. This is noted as a hypothesis for P6, not
   evidence.

## Limitations

- The proxy idealizes pipelining *within* simultaneous bursts only; real WAN
  behavior includes jitter, loss and bandwidth effects this experiment does
  not model. Absolute calibration is not the goal — comparative sensitivity
  across workload shapes is.
- Proxy chunk counts are approximate protocol evidence: TCP segmentation does
  not map exactly to PostgreSQL messages, and per-connection attribution
  relies on close ordering. They are exported but not asserted. Their scale
  is still informative: at nominal 1 ms the N+1 workload connection relays
  ~920 chunks for 152 statements (~6 per statement — consistent with several
  round trips per fresh prepare/execute pair) while the batched variant
  relays ~90.
- Protocol-level decomposition of *why* a fresh prepare costs multiple round
  trips (parse/bind/execute sync boundaries in PDO_pgsql) is inferred from
  timing ratios, not from wire captures.
- CPU, jitter, TLS and connection-pooling effects are out of scope; P4
  isolates latency only.
- `enable_seqscan`-style planner diagnostics are irrelevant here; nothing in
  this experiment changes planner inputs.

## Reproduction

```sh
php bin/infra-sensitivity.php                # → benchmarks/results/infra-sensitivity.json
php tests/assert-infra-sensitivity.php       # structural contracts
make bench-infra-sensitivity                 # both
make bench-infra-sensitivity-ci              # CI gate (reduced scale/reps)
```
