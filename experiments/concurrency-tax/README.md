# Concurrency Tax — phase A feasibility probe

Status: **feasibility probe measured**. This is not an HTTP server benchmark,
not a framework comparison and not evidence about a million concurrent client
connections. It answers the narrower phase-A question: can the cost difference
between PHP's historical whole-set scanning model and PHP 8.6's persistent
`Io\Poll` watcher model be measured reproducibly and attributed to the right
mechanism?

Raw artifacts:

- PHP 8.6.1, all mechanisms: `benchmarks/results/concurrency-tax-php86.json`
- PHP 8.5.14, `stream_select()` control: `benchmarks/results/concurrency-tax-php85-stream-select.json`

Structural assertions: `tests/assert-concurrency-tax.php`

## Research question

What does it cost to retain, wake and re-register concurrent socket watchers as
the watched set grows — before HTTP parsing, application logic, PostgreSQL or a
framework enter the measurement?

The probe separates three mechanisms:

| variant | model |
| --- | --- |
| `stream-select` | the complete read set is rebuilt and scanned by `stream_select()` on every wait |
| `io-poll-poll` | watchers persist in an `Io\Poll\Context`, using the portable `poll` backend |
| `io-poll-epoll` | watchers persist in an `Io\Poll\Context`, using Linux `epoll` |

The two `Io\Poll` arms are deliberate. `io-poll-poll` isolates persistent
watcher ownership without epoll, while `io-poll-epoll` measures the Linux
backend that motivates the experiment.

## Protocol

Each sample is a fresh PHP child process. The child creates loopback TCP
connection pairs, watches only the accepted/server end and uses the client end
to inject deterministic one-byte wakeups. Both endpoints intentionally live in
the child process so the harness stays small and deterministic; this topology
is part of the validity perimeter discussed below.

Measured phases:

1. **registration** — build the watched set or persistent watcher context;
2. **idle retention** — five 1 ms waits with no data;
3. **synchronized wakeup** — five waves activating 32 connections, each wave
   writing one byte per active connection and dispatching until exactly those
   bytes are consumed;
4. **watcher churn** — three rounds removing and re-adding 16 watchers;
5. **correctness verification** — exact byte count and checksum.

The full matrix uses 64, 256, 448 and 1,024 connection-pair sizes, three
repetitions and rotated variant order. Every sample records watcher counts,
readiness notifications, wait calls, exact payload bytes/checksums, PHP memory
deltas, wall time and process CPU. Structural assertions validate completeness,
backend identity, exact correctness and preservation of the descriptor-overflow
failure evidence. They intentionally assert no timing ratio.

Runtime images are pinned by tag and digest in the Makefile:

- `php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8`
- `php:8.5.14-cli-bookworm@sha256:a46a30aa1caf32c10565e24aba8c311842c48befea929bfe8881f4aaa6dd056d`

The container open-file limit is raised to 65,536 so the stock `FD_SETSIZE`
behavior of `stream_select()` is not confused with the process file-descriptor
ulimit.

## Measured evidence

Unless explicitly described otherwise, figures below are medians of three
rotated samples on the pinned PHP 8.6.1 Linux image. They are local evidence,
not portable performance constants.

### Correctness is exact, and the select failure is explicit

Every correct sample consumed exactly 160 payload bytes (32 active connections
× 5 waves), matched the expected checksum and produced exactly one readiness
notification per activated connection per wave. Idle phases produced zero
events.

`stream_select()` remained correct through 448 connection pairs. At 1,024
loopback pairs every repetition failed explicitly in the idle phase because
the process owned socket descriptors numbered above the stock Linux
`FD_SETSIZE=1024`. The same failure occurred in the PHP 8.5.14 control. This
is important negative evidence about the API, but it is **not** a claim that a
real server exactly fails at 1,024 remote clients: the harness keeps both
loopback endpoints in the measured child process, so 1,024 pairs imply at
least 2,048 socket descriptors there.

### Idle-retention CPU separates epoll from scanning mechanisms

CPU consumed by five idle 1 ms waits:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 64 | 0.094 ms | 0.082 ms | 0.053 ms |
| 256 | 0.252 ms | 0.208 ms | 0.051 ms |
| 448 | 0.572 ms | 0.538 ms | 0.048 ms |
| 1,024 | FD_SETSIZE failure | 1.373 ms | 0.113 ms |

The epoll median is almost flat across this range while the portable poll
backend grows with the watched set. At 448 pairs epoll used about 8% of the
`stream_select()` idle CPU; at 1,024 pairs it used about 8% of the `Io\Poll`
poll-backend idle CPU. This is the cleanest mechanism-level signal in the
probe: when almost nothing happens, not rescanning the full set matters.

### Wakeup dispatch improves less than idle retention

Dispatch time for the same fixed amount of work — 32 activations × 5 waves —
after the common activation writes:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 64 | 0.339 ms | 0.345 ms | 0.330 ms |
| 256 | 0.342 ms | 0.348 ms | 0.318 ms |
| 448 | 0.423 ms | 0.413 ms | 0.323 ms |
| 1,024 | FD_SETSIZE failure | 0.648 ms | 0.342 ms |

At 64 pairs the mechanisms are effectively indistinguishable at this
resolution. The separation appears as the inactive watched set grows: epoll
dispatches the same events in about 76% of the `stream_select()` median at
448 pairs and about 53% of the poll-backend median at 1,024 pairs. The effect
is real but much smaller than the idle-retention effect because actual event
handling and PHP stream reads still dominate once useful work exists.

### The cost moves to registration, churn and watcher memory

Registration medians:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 448 | 0.044 ms | 0.220 ms | 0.911 ms |
| 1,024 | failed before comparison | 0.499 ms | 2.057 ms |

PHP memory allocated by watcher bookkeeping, excluding kernel objects and the
connection resources themselves:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 448 | 33,256 B (74 B/watcher) | 316,832 B (707 B/watcher) | 285,792 B (638 B/watcher) |
| 1,024 | — | 726,944 B (710 B/watcher) | 661,600 B (646 B/watcher) |

CPU for three churn rounds × 16 watcher removals/re-additions:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
| ---: | ---: | ---: | ---: |
| 448 | 0.019 ms | 0.026 ms | 0.140 ms |
| 1,024 | — | 0.072 ms | 0.164 ms |

The measured epoll advantage is therefore not free capacity. It is a transfer
of cost and ownership: epoll avoids repeated whole-set scans, but watcher
registration and removal become explicit operations and each persistent PHP
watcher carries userland memory. At 1,024 pairs, epoll reduced idle CPU by
91.8% relative to the poll backend and dispatched the fixed wakeup workload in
52.8% of the poll-backend time, while registration was 4.1× more expensive.
These ratios are mechanism-cell evidence, not server-level savings.

A workload with mostly idle, long-lived connections can benefit; a workload
dominated by very short connections may pay the churn side of the trade-off.

### Cost accounting is a distribution problem

The next question is not whether one mechanism is universally faster, but when
its cost distribution wins. A simple accounting model is:

```text
C_total = C_registration + W * C_wait + E * C_dispatch + C_churn
```

where `W` is the number of wait cycles and `E` the number of dispatched events.
The unit costs depend on cardinality, activity density and implementation;
persistent watcher memory is a parallel resource cost not captured by this CPU
equation. Phase A measures the existence and direction of these terms. It does
not yet fit them into a predictive model.

Three independent dimensions should determine the break-even regimes:

| dimension | sparse/low end | dense/high end |
| --- | --- | --- |
| cardinality | few watched connections | many watched connections |
| activity | few connections active per wake | most connections active per wake |
| lifetime | long-lived connections amortize registration | high churn repeats registration/removal |

The expected opposing cases are sparse long-lived activity, where epoll should
benefit most, and dense high-churn activity, where dispatch and repeated
registration may dominate. These are hypotheses derived from the phase-A cost
distribution, not measured conclusions yet.

### Common connection memory dominates neither comparison nor conclusion

In the PHP 8.6.1 samples, connection-pair storage before watcher registration
was identical across variants by construction: 675,072 B at 448 pairs and
1,557,248 B at 1,024 pairs, about 1.5 kB per loopback pair in this harness.
That figure includes both client and server endpoints owned by the same child
process. It must not be read as the memory cost of one server-side remote
client connection. Its purpose here is only to verify that the compared
variants start from the same connection-set memory baseline.

### PHP 8.5 control

The PHP 8.5.14 `stream_select()` control reproduced the same qualitative
behavior: correct operation through 448 pairs, explicit `FD_SETSIZE` failure
at 1,024 pairs, and watcher-array memory of 74 B/watcher at 448 pairs. Its
short-run timings are in the same local range as PHP 8.6 `stream_select()`
(for example 0.430 ms versus 0.423 ms wakeup dispatch at 448 pairs, within
the dispersion of these small samples). The control supports attributing the
large epoll/poll separation to the polling mechanism rather than to a generic
PHP 8.5→8.6 runtime difference, but it is not a full PHP-version performance
study.

## Feasibility verdict

Phase A succeeds. The mechanism difference is measurable, repeatable across
three rotated repetitions and attributable with reasonable confidence:

- persistent epoll watchers dramatically reduce idle-scan CPU as the watched
  set grows;
- synchronized wakeup cost also improves, but by a smaller margin because
  actual event handling remains common work;
- registration, watcher memory and churn costs move in the opposite direction;
- stock `stream_select()` has an explicit descriptor-number failure mode that
  must be treated as evidence, not hidden as a benchmark error;
- exact byte/checksum/readiness invariants demonstrate that the compared paths
  performed the same logical work.

The first answer to the larger research question is therefore neither
“`Io\Poll` is faster” nor “`Io\Poll` is merely epoll”. It is more specific:
**better I/O multiplexing changes where the cost lives. It makes waiting
cheaper, while making watcher ownership more expensive and more explicit.**

## Validity perimeter and limitations

- This is loopback TCP inside one PHP process. It isolates polling mechanics;
  it does not reproduce remote-client distribution, network latency, accept
  backlogs, TLS, HTTP parsing or cross-process client behavior.
- Because both endpoints are local, the 1,024-pair `stream_select()` failure is
  evidence about descriptor numbering under this harness topology. A separate
  server-shaped probe must measure the exact remote-client boundary.
- Memory figures are PHP userland memory deltas. They exclude kernel socket
  buffers, epoll items, network namespaces and memory held in unrelated client
  processes.
- The probe uses level-triggered read watchers. It does not yet measure
  edge-triggered correctness obligations, partial reads, TLS already-decrypted
  data, deadlines, cancellation or close/hangup reconciliation.
- The wakeup shape is synchronized and small: 32 active connections per wave.
  It does not measure fairness under thousands of simultaneous events.
- CPU/wall timings are local and short. Structural correctness and consistency
  across repetitions are stronger evidence than any single millisecond ratio.
- PHP 8.5 is included only as a `stream_select()` control; it cannot run the
  `Io\Poll` arms because the core API is unavailable there.
- No conclusion is made about Bootgly, TrueAsync, PHP-FPM, PostgreSQL, HTTP
  throughput or a million connections.

## Smallest justified phase B — concurrency economics

The evidence justifies measuring the watcher break-even map before introducing
a server framework. Phase B should vary cardinality, activity density and
connection lifetime independently while preserving the same exact-work
invariants:

1. **cardinality** — scale the watched connection set without changing the
   amount of useful work;
2. **activity** — compare sparse activations with dense activations in which
   dispatch dominates;
3. **lifetime** — compare long-lived watchers with high-churn replacement so
   registration amortization becomes measurable;
4. fit or reject the phase-A cost-accounting equation using structural event
   counts, CPU and memory, preserving negative cells rather than forcing a
   single ranking.

Application impact remains hypothetical, not concluded:

| usage shape | hypothesis to test later |
| --- | --- |
| classical CRUD | undemonstrated; request density and framework cost may dominate polling |
| keep-alive API | potentially favorable when idle connections accumulate |
| SSE / realtime notifications | promising because cardinality and idle time are high |
| WebSocket | promising for the same reason, subject to frame-processing cost |
| asynchronous proxy | promising when downstream waits dominate |
| application with blocking PDO | benefit may be limited because efficient polling does not unblock database work |

Only after that economics map should phase C move client endpoints outside the
measured server process and test equivalent Bootgly routes with its Select and
Poll backends forced, if supported without patching upstream code. That server
probe must preserve identical route behavior, exact response accounting,
rotated order, structural artifacts and explicit failure cells, then add
close/hangup, deadline and partial-read probes before TLS or PostgreSQL.
PHP-FPM and TrueAsync remain later architectural controls only if the
mechanism-level signal survives those phases.

Reproduce:

```sh
make bench-concurrency-tax-ci  # small structural gate
make bench-concurrency-tax     # full PHP 8.5 control plus PHP 8.6 matrix
```
