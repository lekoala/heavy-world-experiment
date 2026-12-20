# Bootgly Concurrency — phase C server-shaped probe

Status: **measured experiment**. This is a minimal server-shaped Bootgly probe,
not a framework benchmark, not a throughput ranking and not evidence about
remote networks, TLS, PostgreSQL, PHP-FPM or TrueAsync.

Raw artifact: `benchmarks/results/bootgly-concurrency-php86.json`

Structural assertions: `tests/assert-bootgly-concurrency.php`

## Research question

Do the phase-B watcher economics survive when the watched sockets belong to a
real PHP HTTP server process and the clients are outside that process?

Phase B established the mechanism economics in a controlled socket harness:
persistent epoll watchers make sparse waiting cheaper, dense useful work makes
the poller secondary, and high connection churn reverses the result through
registration/removal cost. Phase C keeps the same three regimes but changes the
topology: a Bootgly HTTP server is measured while separate client sockets drive
it over loopback TCP.

## Measured object

Runtime and dependency identity are part of the evidence:

- PHP 8.6.1 CLI on
  `php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8`;
- `bootgly/bootgly` v1.5.3 at source reference
  `5735420bf619266a85f742c9f2a9fc03063d7a31`;
- one Bootgly master process plus exactly one worker;
- HTTP/1.1 loopback, no TLS;
- 65,536 soft/hard open-file limit inside the measurement container;
- container effective uid 1000, not root.

Bootgly v1.5.3 automatically chooses its `Poll` loop when PHP 8.6 provides
`Io\Poll`; in this environment the artifact verifies kernel backend `Epoll`.
It has no configuration switch for the legacy `Select` loop. The Select arm
therefore replaces the public static event loop before workers fork, using the
server's existing connection collection. This is a runtime control of the
measured object, not an upstream Bootgly patch.

The application work is deliberately identical and minimal: every request is a
`GET` whose response body is exactly the request URI. There is no framework
routing beyond Bootgly's route dispatch, no database work, no template work and
no artificial optimization of either backend.

## Protocol

Each sample starts a fresh server process tree and a separate harness process
creates the requested number of keep-alive client connections. The clients are
outside the measured server process tree. One additional persistent control
connection is used only for measurement metadata.

The three scenarios correspond to the phase-B regimes:

| scenario | activity | connection lifetime | meaning |
| --- | ---: | ---: | --- |
| sparse-long | 1/16 of connections per cycle | 64 cycles | sparse activity, long-lived keep-alive connections |
| dense-long | all connections per cycle | 64 cycles | dense activity, long-lived keep-alive connections |
| sparse-churn | 1/16 of connections per cycle | 1 cycle | sparse activity, replacement every cycle |

Initial connection ages are staggered, so lifetime-64 populations replace about
`N / 64` connections per cycle rather than the whole population synchronously.
Each workload runs 32 cycles. Cardinalities are 64, 256 and 448 client
connections; each cell is repeated three times for both backends, producing 54
samples.

The client harness writes each small request batch before reading responses,
then performs whole response batches. This limits accidental variation in server
wakeup batching caused by client read/write interleaving. It validates:

- HTTP status 200 for every measured response;
- exact response body equality with the unique request URI;
- no trailing bytes after the response;
- exact deterministic response and replacement counts;
- partial-request assembly after a split write;
- server survival and correct responses after an incomplete request is aborted.

A sample that violates any of these conditions is incorrect. The structural
assertion gate also verifies exact matrix completeness, backend identity
(`Select` or `Poll`+`Epoll`), one master plus one worker, distinct worker PID,
exact scenario definitions and nonnegative raw worker CPU. It asserts no timing
ranking.

## CPU and memory attribution

`/proc/<pid>/stat` CPU is too coarse for these short phases because its clock
tick is 10 ms in this environment. It is retained in the artifact only as a
process-tree cross-check. The primary CPU measurement is the worker's own
`getrusage()` user+system time, exposed through `/__bootgly-meta`.

The control probe is not free, and its cost is itself backend- and
cardinality-dependent. After the client pool exists, the harness discards one
transition probe, measures five control round trips on the persistent control
connection and uses their median as the cost of one probe. The final
calibration probe also starts the idle interval, so calibration work stays
outside that interval. Setup, idle and workload phases each subtract one such
probe cost because each bracket is closed by one metadata request. Raw and
adjusted CPU values are both retained; adjusted idle is a correction model,
not a direct measurement. Setup correction is additionally approximate because
cardinality itself is being constructed inside that interval.

Memory is the worker's PHP semantic heap usage (`memory_get_usage(false)`),
with allocated and peak variants retained. It is whole-worker memory, not
isolated watcher memory: Bootgly connection objects, HTTP parser state,
response buffers and allocator retention are common noise around the small
backend-specific bookkeeping difference.

## Correctness evidence

All 54/54 samples are correct. Exact counts per cell are:

| scenario | connections | responses | replacements |
| --- | ---: | ---: | ---: |
| sparse-long | 64 | 128 | 32 |
| sparse-long | 256 | 512 | 128 |
| sparse-long | 448 | 896 | 224 |
| dense-long | 64 | 2,048 | 32 |
| dense-long | 256 | 8,192 | 128 |
| dense-long | 448 | 14,336 | 224 |
| sparse-churn | 64 | 128 | 2,048 |
| sparse-churn | 256 | 512 | 8,192 |
| sparse-churn | 448 | 896 | 14,336 |

Every correct sample also passed the split-write partial-request probe and the
aborted-incomplete-request survival probe. This validates the server-shaped
endpoint behavior before interpreting the CPU differences.

## Measurements

Except where a column is explicitly labeled raw, CPU figures below are
adjusted worker CPU medians of three repetitions. They are local
environment-dependent timings, not universal constants. The raw artifact
preserves all repetitions because some workload cells have substantial
run-to-run spread.

### Idle waiting and probe cost expose the scanning difference

The idle phase keeps all client connections open for 250 ms with no application
requests and is independent of the following workload scenario. The table
therefore pools the nine pre-scenario samples for each backend/cardinality.
Raw worker CPU below includes exactly one closing control probe; the calibrated
residual subtracts the median cost of that probe measured at the same
cardinality. The residual is therefore correction-model evidence, while raw
values and calibration samples are direct measurements.

| client connections | Select raw idle | Poll/epoll raw idle | Select calibrated residual | Poll/epoll calibrated residual |
| ---: | ---: | ---: | ---: | ---: |
| 64 | 0.198 ms | 0.209 ms | 0.147 ms | 0.131 ms |
| 256 | 0.322 ms | 0.195 ms | 0.243 ms | 0.124 ms |
| 448 | 0.462 ms | 0.175 ms | 0.306 ms | 0.126 ms |

The calibrated control-probe cost itself shows why uncorrected idle CPU would
misattribute measurement cost. In the same pooled pre-scenario cells its
medians rise from 0.051/0.074/0.111 ms for Select at 64/256/448 connections,
versus 0.048/0.057/0.045 ms for Poll/epoll. This is direct evidence that the
Select wakeup path scales with watched-set cardinality. After correction, the
remaining Select idle cost is higher at 256–448 connections, while Poll/epoll
stays low. The absolute residual difference at 448 is about 0.18 ms over
250 ms: mechanism evidence, not a claim of a large server-level saving at this
cardinality.

### Sparse long-lived workload no longer has a simple winner

Total measured workload CPU includes HTTP parsing/response work plus the
steady-state connection replacements implied by lifetime 64:

| connections | Select | Poll/epoll | Poll/Select |
| ---: | ---: | ---: | ---: |
| 64 | 7.111 ms | 8.477 ms | 1.19× |
| 256 | 21.960 ms | 22.240 ms | 1.01× |
| 448 | 35.713 ms | 43.360 ms | 1.21× |

This is the important negative/counterexample result: the clean sparse-set
epoll advantage from the primitive watcher harness does **not** directly become
a uniform sparse HTTP workload win. Once real connection generations, HTTP
handling and Bootgly event-loop bookkeeping are included, the sparse ranking is
small and fragile rather than a stable epoll win. Medians slightly favor
Select, but repetition spreads overlap and the 256 medians nearly tie. These
medians must not be read as a general framework ranking.

### Dense work leaves no stable backend winner

Dense-long total workload CPU:

| connections | Select | Poll/epoll | Poll/Select |
| ---: | ---: | ---: | ---: |
| 64 | 43.470 ms | 48.788 ms | 1.12× |
| 256 | 176.281 ms | 200.605 ms | 1.14× |
| 448 | 308.553 ms | 345.069 ms | 1.12× |

The dense medians do not establish a robust winner: Poll/epoll is modestly
higher in all three median cells, but repetition spreads overlap substantially.
The common HTTP request/response work dominates. This is consistent with the
phase-B mechanism result that dense useful work makes the poller a secondary
economic lever; it is not evidence of a server-level epoll advantage or a
portable disadvantage.

### High churn reverses the result in the real server

Sparse-churn total workload CPU:

| connections | Select | Poll/epoll | Poll/Select |
| ---: | ---: | ---: | ---: |
| 64 | 66.506 ms | 118.637 ms | 1.78× |
| 256 | 261.125 ms | 403.937 ms | 1.55× |
| 448 | 489.665 ms | 634.897 ms | 1.30× |

This is the clearest workload-level reproduction of phase B. When every
connection generation is replaced every cycle, Poll/epoll loses despite its
cheaper idle waiting. The penalty is large and consistent across cardinalities.

### Marginal connection-generation cost

Sparse-long and sparse-churn have exactly the same response count at each
cardinality but different replacement counts. For each matching repetition, the
workload-CPU difference divided by the replacement-count difference gives a
server-side marginal connection-generation cost. It is a derived measurement,
not a pure watcher cost: it includes TCP close/accept, server connection-object
lifecycle, watcher ownership changes and first-use effects under this protocol.

Median of the three pairwise estimates:

| connections | Select | Poll/epoll |
| ---: | ---: | ---: |
| 64 | 30.00 µs/replacement | 54.25 µs/replacement |
| 256 | 29.66 µs/replacement | 47.33 µs/replacement |
| 448 | 32.17 µs/replacement | 41.92 µs/replacement |

The absolute cost is dominated by common connection lifecycle work rather than
the poller alone, as in phase B. The backend-specific penalty is nevertheless
consistent: Poll/epoll costs about 9.8–24.3 µs more per replacement than
Select in these server-shaped cells. That penalty is small beside dense useful
work but large beside sparse useful work, which explains why lifetime and
activity density rather than nominal poller speed determine the winner.

### Whole-worker memory difference is small and cardinality-dependent

End-of-workload semantic PHP heap medians in sparse-long cells:

| connections | Select | Poll/epoll | Poll − Select |
| ---: | ---: | ---: | ---: |
| 64 | 8,932,032 B | 8,804,432 B | −127,600 B |
| 256 | 9,961,144 B | 9,993,832 B | +32,688 B |
| 448 | 10,387,096 B | 10,515,016 B | +127,920 B |

The sign inversion at 64 and allocator granularity prevent treating these as
isolated watcher-byte measurements. At 256–448 the positive delta is consistent
with persistent watcher ownership adding memory, but it remains small beside
the whole Bootgly worker/connection state: about +128 B per client connection
at 256 and +286 B at 448 in these cells, before allocator caveats.

## Interpretation

The server-shaped result preserves the phase-B economic model but weakens any
simple performance slogan:

1. **Select pays cardinality-dependent scan cost on wakeup.** The direct
   control-probe calibration and the corrected idle residual both show this;
   the absolute Select excess at 448 connections remains small in this minimal
   server.
2. **Useful dense work dominates the comparison.** Dense cells have no stable
   backend winner because most CPU is common HTTP/server work.
3. **Sparse useful work does not automatically favor epoll.** Connection
   generation cost can consume the waiting advantage, producing the observed
   small and fragile sparse ranking.
4. **High churn is unfavorable to persistent kernel watchers.** The cost is
   paid for every connection generation, and Poll/epoll workload CPU is
   1.30–1.78× Select across the measured cardinalities.
5. **The correct unit is connection lifetime × activity density × cardinality.**
   A server with long-lived mostly idle SSE/WebSocket-like connections is a
   different economic regime from short-lived API connections, even when both
   use the same event backend.

This is a stronger conclusion than “epoll is faster”: the optimization moves
cost between idle scanning, watcher ownership and connection generation. The
measured object is still minimal. Application work, blocking PDO, TLS,
multi-worker contention, remote-client latency and realistic HTTP payloads can
all dominate or reshape these differences.

## Validity perimeter and non-conclusions

This experiment does not establish:

- a Bootgly performance ranking;
- behavior of remote clients or nonzero network latency;
- TLS termination cost;
- HTTP/2 or WebSocket semantics;
- PostgreSQL/PDO blocking behavior;
- PHP-FPM, FrankenPHP, RoadRunner or TrueAsync behavior;
- multi-worker scaling or NUMA/scheduler effects;
- production memory limits or leak behavior;
- behavior near or above Select's descriptor-set limit; the measured 448-connection server remains below that regime;
- a universal break-even lifetime in seconds or requests.

The loopback topology intentionally removes network variance to preserve
mechanism attribution. The synchronized external-client batches still shape
server wakeup batching, so workload CPU is regime evidence rather than an
independent-arrival simulation. That is necessary for this phase but also means
the absolute CPU values are not deployment estimates.

The Select arm relies on Bootgly v1.5.3's public static event-loop ownership
shape. It is valid evidence for this pinned revision, not a supported portable
Bootgly configuration contract.

## Reproduce

```sh
make bench-bootgly-concurrency
```

CI-sized structural gate:

```sh
make bench-bootgly-concurrency-ci
```

The full target builds the pinned PHP 8.6 image, installs the locked Bootgly
dependency, runs the 54-sample matrix and validates the structural assertions.
