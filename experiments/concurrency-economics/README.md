# Concurrency Economics — phase B probe

Status: **measured experiment**. This is still not an HTTP server benchmark,
not a framework comparison and not evidence about remote-client behavior. It
follows the phase-A feasibility probe and measures when persistent socket
watchers amortize across three independent dimensions: watched-set
cardinality, activity density and connection lifetime.

Raw artifact: `benchmarks/results/concurrency-economics-php86.json`

Structural assertions: `tests/assert-concurrency-economics.php`

## Research question

Does the epoll advantage survive the economics of a watched connection set,
or does it only appear in an isolated waiting primitive?

The probe varies:

| dimension | measured levels | meaning |
| --- | --- | --- |
| cardinality | 64, 256, 448, 1,024 pairs | number of watched loopback TCP connections |
| activity density | denominator 16, 4, 1 | about 6.25%, 25% or 100% of connections active per cycle |
| lifetime | 64, 8, 1 cycles | cycles a connection generation survives before replacement |

The three mechanisms remain `stream_select()`, persistent `Io\Poll` with the
portable `poll` backend, and persistent `Io\Poll` with Linux `epoll`.

## Protocol

Each sample is a fresh PHP child process on the pinned PHP 8.6.1 Linux image.
It creates loopback TCP connection pairs, watches only the accepted/server end
and keeps the client end in the same process for deterministic activation.

Each of the 16 workload cycles performs this sequence:

1. two zero-timeout idle waits, expected to return no events;
2. activation of a rotating contiguous window of the required density by
   writing exactly one byte per active client endpoint;
3. dispatch until exactly those bytes are read on the watched server endpoints;
4. deterministic replacement of expired connections.

Initial connection ages are staggered modulo the configured lifetime, so the
replacement rate approximates a steady-state population instead of replacing
the whole set synchronously. Replacement closes the old pair and creates a new
loopback pair through the same listener. Watcher removal, socket replacement
and watcher re-addition are measured as batches per cycle; deliberately not as
per-operation `getrusage()` samples, which would make the instrumentation cost
exceed the watcher operations themselves.

The full matrix contains 4 cardinalities × 3 densities × 3 lifetimes × 3
mechanisms × 3 rotated repetitions: 324 child samples. The artifact records
exact bytes, checksums, readiness notifications, wait-call counts, replacement
counts, CPU by workload component, initial registration cost, watcher memory
and process memory. Structural assertions validate matrix completeness,
correctness identity, backend identity, exact replacements and the explicit
`stream_select()` descriptor-overflow failure. They assert no timing ranking.

Runtime image: `php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8`

## Correctness and failure evidence

Of the 324 samples, 297 are exactly correct. The 27 incorrect samples are
precisely the `stream_select()` cells at 1,024 colocated pairs. Every one
fails explicitly because stock Linux PHP has `FD_SETSIZE=1024` while the child
owns descriptors numbered above that limit. This remains descriptor-topology
evidence, not a universal remote-client limit.

Every correct sample preserves the structural identity of the run:

- exactly one payload byte per active connection per cycle;
- checksum identity across all 16 cycles;
- exactly one readiness notification per activation;
- zero events in the idle waits;
- exactly the deterministic number of connection replacements;
- exact `Poll` or `Epoll` backend identity for the persistent variants.

## Primary comparison: polling-path cost

The primary mechanism comparison uses **polling-path CPU per cycle**:

```text
idle CPU + dispatch CPU + watcher removal CPU + watcher re-addition CPU
```

This deliberately excludes initial pool registration, activation writes and
TCP socket-pair replacement. Activation and endpoint replacement are common
work whose colocated cost can otherwise swamp mechanism differences. Dispatch
still includes the exact one-byte reads, so the absolute values are not pure
mechanism cost; because every compared cell performs the same byte work, the
differences remain mechanism-attributable.

Initial registration is reported separately. In a steady-state population its
cost is incurred when replacement connections are added, not again for the
initial warm-up generation.

### Sparse long-lived connections favor epoll

Activity denominator 16 (about 6.25% active per cycle), lifetime 64 cycles,
medians of three repetitions:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 64 | 0.033 ms/cycle | 0.031 ms/cycle | 0.027 ms/cycle |
| 256 | 0.096 ms/cycle | 0.086 ms/cycle | 0.069 ms/cycle |
| 448 | 0.187 ms/cycle | 0.175 ms/cycle | 0.116 ms/cycle |
| 1,024 | FD_SETSIZE failure | 0.474 ms/cycle | 0.281 ms/cycle |

At 448 pairs epoll uses 62% of the `stream_select()` polling-path CPU; at
1,024 pairs it uses 59% of the persistent-poll CPU. This is the favorable
regime expected from phase A: many watched connections, little activity and a
lifetime long enough for watcher registration to amortize.

### Dense activity erases the mechanism advantage

Activity denominator 1 (100% active per cycle), lifetime 64 cycles:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 64 | 0.123 ms/cycle | 0.123 ms/cycle | 0.120 ms/cycle |
| 256 | 0.485 ms/cycle | 0.487 ms/cycle | 0.502 ms/cycle |
| 448 | 0.900 ms/cycle | 0.935 ms/cycle | 0.951 ms/cycle |
| 1,024 | FD_SETSIZE failure | 2.230 ms/cycle | 2.212 ms/cycle |

At 448 pairs epoll is slightly worse than both alternatives; at 1,024 it is
only marginally ahead of persistent poll. These are small local timing
differences, not a ranking reversal worth generalizing. The robust conclusion
is narrower: once almost every connection is active, useful activation/read
work dominates and the waiting mechanism stops being the economic lever.

The per-event dispatch breakdown shows why. At 448 pairs and lifetime 64:

| activity density | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 6.25% | 4.366 µs/event | 4.134 µs/event | 2.788 µs/event |
| 25% | 2.357 µs/event | 2.331 µs/event | 2.086 µs/event |
| 100% | 1.858 µs/event | 1.948 µs/event | 1.970 µs/event |

Per-event dispatch falls with density in every mechanism because the fixed
cost of a wait is amortized over more ready connections. Epoll's sparse-set
dispatch advantage shrinks as density rises and disappears at 100%. Activation
adds another approximately 3.0–3.5 µs/event in all mechanisms, so total
activation+dispatch converges around 4.9–5.2 µs/event in the dense cells.

### Lifetime determines whether epoll amortizes

Sparse activity at 448 pairs, polling-path CPU per cycle:

| lifetime | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 64 cycles | 0.187 | 0.175 | **0.116** |
| 8 cycles | 0.190 | **0.166** | 0.255 |
| 1 cycle | 0.246 | 0.296 | 1.476 |

The break-even is explicit: at lifetime 64 epoll wins; at lifetime 8 it is
already behind the persistent poll backend and `stream_select()`; at lifetime
1 its polling-path cost is about 5–6× either alternative. Under this protocol
the crossover lies somewhere between 8 and 64 cycles, not at a universal
constant.

The mechanism-specific watcher operations explain the inversion. At 448
pairs, sparse activity and lifetime 1 (7,168 replacements per sample):

| mechanism | watcher removal | watcher re-addition | total watcher churn |
| --- | ---: | ---: | ---: |
| stream-select | 0.074 µs/replacement | 0.073 µs/replacement | 0.147 µs/replacement |
| Io\Poll poll | 0.117 µs/replacement | 0.204 µs/replacement | 0.321 µs/replacement |
| Io\Poll epoll | 1.274 µs/replacement | 1.833 µs/replacement | 3.107 µs/replacement |

The epoll re-addition cost closely matches its separate initial registration
cost at the same cardinality (1.833 versus 1.893 µs/watcher). This is direct
evidence for treating registration as a per-connection-generation cost rather
than hiding it as a one-time benchmark detail.

### TCP replacement dominates integrated high-churn cost

Watcher churn is not the whole cost of connection replacement. In the same
448-pair sparse lifetime-1 cells, the colocated close/connect/accept work
costs a median of about 26.8 µs per replacement across mechanisms. This is
roughly 9× the epoll watcher churn cost and more than 80× the
`stream_select()` watcher-array update cost.

Consequently the integrated high-churn workload is dominated by connection
lifecycle work rather than polling. At 448 sparse lifetime-1 cells, total
workload CPU per cycle is 12.359 ms for `stream_select()`, 11.477 ms for
persistent poll and 14.120 ms for epoll. Those totals include the common but
topologically distorted TCP endpoint replacement cost; they must not be read
as server-only cost. The robust mechanism-specific fact is the watcher churn
table above. The robust architectural fact is that reducing connection churn
or application work matters more than choosing a poller in this regime.

## Cost-model fit

Phase A proposed a simple accounting equation:

```text
C_total = C_registration + W * C_wait + E * C_dispatch + C_churn
```

The integrated probe supports additive cost accounting, but only after making
the omitted common-work terms explicit. A more accurate operational form is:

```text
C_startup = N * C_initial_registration

C_cycle ≈ W * C_wait(N)
        + E * (C_activation + C_dispatch(N, density))
        + R * (C_connection_replacement + C_watcher_removal + C_watcher_readdition)
        + C_residual
```

where `N` is cardinality, `R ≈ N / lifetime` per cycle in the steady-state
replacement model, and `E` is the number of activations per cycle. The unit
costs are not universal constants: `C_wait` depends on cardinality and backend,
while `C_dispatch` depends on both density and backend.

Two independent marginal checks support this decomposition at 448 pairs:

- replacement marginal cost, obtained by differencing lifetime 1 versus
  lifetime 8 cells and dividing by the exact replacement-count delta, is
  27.15/24.99/31.50 µs per replacement for select/poll/epoll. Directly
  measured socket+watcher component cost in the lifetime-1 cells is
  26.91/25.02/31.01 µs per replacement. Agreement is within 1.6%;
- event marginal cost, obtained by differencing dense versus sparse lifetime-64
  cells and dividing by the exact event-count delta, is 4.77/4.91/5.28 µs per
  additional event. Direct dense activation+dispatch component cost is
  4.88/5.05/5.17 µs/event. Agreement is within 2.6%.

Component closure is also tight at the economically relevant scales: after
summing idle, activation, dispatch, socket replacement and watcher churn CPU,
the unexplained residual median is 1.06% of workload CPU at 448 pairs and
0.74% at 1,024 pairs. Small 64-pair cells have a larger relative residual
because loop control and instrumentation overhead are not amortized.

This is not a global linear regression and should not be used to extrapolate
to other applications. It is evidence that the measured costs distribute
additively in this probe and that the original “cost moves rather than
disappears” conclusion survives integration.

## Validity perimeter and limitations

- Both endpoints remain colocated in one PHP child process. Replacement cost
  therefore includes client connect, server accept, two closes and kernel TCP
  lifecycle effects in one network namespace. It is not a server-only cost and
  can be distorted by colocated TIME_WAIT accumulation.
- The zero-timeout idle waits measure scanning/polling CPU without sleeping.
  They do not measure timer behavior, latency or power consumption of a real
  blocking server loop.
- The workload uses one-byte events. HTTP parsing, TLS, framing, backpressure,
  partial reads, deadlines, cancellation and close/hangup reconciliation are
  outside this phase.
- Activity is synchronized inside each cycle. It does not measure independent
  arrival processes, fairness or burst queueing.
- Lifetime is measured in workload cycles, not seconds. The lifetime-64/8/1
  labels are relative economic regimes, not direct application connection
  durations.
- Timings are medians of three rotated repetitions in one local Docker/Linux
  environment. Structural counters and exact correctness are stronger evidence
  than any millisecond value.
- `stream_select()` at 1,024 colocated pairs remains a pinned-stock-runtime
  failure mode. It does not prove a universal remote-client connection limit.
- No conclusion is made about Bootgly, TrueAsync, PHP-FPM, PostgreSQL, HTTP
  throughput or a million connections.

## Smallest justified phase C

The break-even map now justifies a server-shaped probe. The smallest useful
phase C is not a generic throughput benchmark:

1. move client endpoints outside the measured server process so descriptor
   count, memory and TCP lifecycle cost represent server-side connections
   more faithfully;
2. run equivalent Bootgly routes with Select and Poll backends forced, if
   supported without patching upstream code;
3. shape load deliberately after the measured regimes: sparse long-lived
   keep-alive, dense short requests and high-churn connections;
4. preserve exact response accounting, rotated order, structural artifacts
   and explicit failure cells;
5. add close/hangup, deadline and partial-read probes before TLS or
   PostgreSQL;
6. keep PHP-FPM and TrueAsync as later architectural controls only if the
   mechanism-level signal survives the server-shaped probe.

Reproduce:

```sh
make bench-concurrency-economics-ci  # small structural gate
make bench-concurrency-economics     # full pinned PHP 8.6 matrix
```
