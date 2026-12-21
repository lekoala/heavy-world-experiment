# The Concurrency Tax

*Why efficient waiting is not free — and why a better poller does not automatically make a server faster.*

## The question

PHP 8.6 introduces `Io\Poll`, including a Linux `epoll` backend. The tempting conclusion is immediate: replace `stream_select()` with kernel-managed watchers and concurrent PHP becomes cheaper.

Heavy World tested that claim through successive narrowing steps rather than benchmarking frameworks directly:

| phase | measured object | question |
|---|---|---|
| A — feasibility | synthetic loopback socket watchers | is the mechanism difference measurable and attributable? |
| B — economics | cardinality × activity density × connection lifetime | when does persistent watcher ownership amortize? |
| C — server transfer | a minimal Bootgly HTTP server with external clients | does the mechanism result survive a real server shape? |
| D1 — blocking-work transfer | static/read/write/wait PostgreSQL workloads in five minimal runtimes | does an event loop alone create real application concurrency, or must database I/O itself suspend? |
| D2 — real-workload deployment | mixed read/catalog/report/checkout traffic across worker/pool topologies | how should developers express a bounded PostgreSQL backend budget in deployment? |
| E — application portability | the same mixed workload inside a small real Kaly application, plus static/isolation/code-surface controls | must a generalist framework become asynchronous to benefit from Fiber-native database I/O? |

The answer is more useful than a winner. **Efficient waiting moves cost: away from repeated descriptor-set scans, toward watcher registration, watcher memory and connection-generation ownership.** Whether that transfer helps depends on how often connections do useful work and how long they live.

This is not a Bootgly ranking, a throughput benchmark or a million-socket claim.

## Phase A — epoll makes waiting cheaper, then invoices ownership elsewhere

The primitive probe watches loopback TCP pairs and performs the same byte workload under `stream_select()`, `Io\Poll` with the portable poll backend and `Io\Poll` with Linux epoll.

Idle-retention CPU for five 1 ms waits:

| watched pairs | stream-select | Io\Poll poll | Io\Poll epoll |
|---:|---:|---:|---:|
| 448 | 0.572 ms | 0.538 ms | **0.048 ms** |
| 1,024 | descriptor-limit failure | 1.373 ms | **0.113 ms** |

The epoll curve is almost flat. At 1,024 colocated pairs it reduces idle CPU by 91.8% relative to the portable poll backend. Dispatching the same fixed wakeup workload improves much less: 0.342 ms for epoll versus 0.648 ms for the poll backend at 1,024 pairs, because actual event handling and PHP stream reads remain common work.

The cost reappears at watcher ownership boundaries. Memory rows count PHP watcher bookkeeping only, excluding kernel objects and the connection resources themselves. At 448 pairs, where all three mechanisms produce correct cells:

| operation | stream-select | Io\Poll poll | Io\Poll epoll |
|---|---:|---:|---:|
| initial registration | **0.044 ms** | 0.220 ms | 0.911 ms |
| watcher bookkeeping memory | **74 B/watcher** | 707 B/watcher | 638 B/watcher |
| measured churn batch | **0.019 ms** | 0.026 ms | 0.140 ms |

At 1,024 pairs, where `stream_select()` has already failed in the colocated descriptor topology, epoll registration costs 2.057 ms versus 0.499 ms for the portable poll backend. `stream_select()` exhibits a different failure mode: at 1,024 colocated pairs it fails explicitly because stock Linux PHP uses `FD_SETSIZE=1024` and the harness itself owns more than 2,048 socket descriptors. That is real API evidence, not a universal remote-client connection limit.

Phase A therefore establishes cost transfer, not superiority: epoll waits efficiently, but registration, removal and watcher memory become explicit costs.

## Phase B — activity density and lifetime decide amortization

The economics probe varies three dimensions independently: how many sockets are watched, what fraction becomes active per cycle and how many cycles a connection generation survives before replacement.

Sparse long-lived connections are the favorable epoll regime. At 448 watched pairs, lifetime 64 cycles and about 6.25% activity:

| mechanism | polling-path CPU per cycle |
|---|---:|
| stream-select | 0.184 ms |
| Io\Poll poll | 0.160 ms |
| Io\Poll epoll | **0.118 ms** |

Dense activity erases the difference. With 100% of connections active, per-event dispatch converges to 1.946/1.936/1.892 µs for select/poll/epoll. Once almost every connection performs useful work, the poller is no longer the economic lever.

Lifetime creates the reversal. At 448 sparse pairs:

| connection lifetime | stream-select | Io\Poll poll | Io\Poll epoll |
|---:|---:|---:|---:|
| 64 cycles | 0.184 ms | 0.160 ms | **0.118 ms** |
| 8 cycles | 0.193 ms | **0.163 ms** | 0.254 ms |
| 1 cycle | 0.253 ms | 0.287 ms | 1.335 ms |

The direct watcher-operation cost explains why. At lifetime 1, measured watcher removal plus re-addition costs 0.151 µs/replacement for `stream_select()`, 0.311 µs for persistent poll and **2.817 µs for epoll**. Common loopback TCP close/connect/accept work still dominates the integrated total at about 25.5 µs/replacement, so connection lifecycle reduction matters more than poller choice in the extreme regime — but the backend-specific direction is unambiguous.

The additive accounting model reconciles the measured cells closely: marginal replacement cost agrees with directly measured components within 1.0%, marginal event cost within 1.3%, and component closure leaves residual medians below 1% at 448 and 1,024 pairs. This remains a reconciliation model inside the measured grid, not a validated predictor outside it.

## Phase C — the server-shaped transfer test

Phase C replaces the colocated synthetic topology with a real server shape:

- pinned PHP 8.6.1 and Bootgly v1.5.3;
- one master plus exactly one worker;
- HTTP/1.1 loopback exact URI echo;
- clients outside the measured server process tree;
- the legacy `Select` loop compared with Bootgly's automatic `Poll`/`Epoll` loop;
- exact response and replacement counts, split-write partial reads and aborted-incomplete-request survival;
- 3 cardinalities × 3 regimes × 2 backends × 3 repetitions, all **54/54 samples correct**.

### The scanning difference survives in idle/wakeup cost

The control probe used for measurement is itself workload. Its cost was therefore calibrated at full client cardinality and subtracted as an explicit correction model rather than silently counted as idle cost.

Median control-probe cost rises with cardinality under Select — 0.051/0.074/0.111 ms at 64/256/448 connections — while Poll/epoll stays comparatively flat at 0.048/0.057/0.045 ms. Corrected idle residual over a 250 ms no-request interval remains higher for Select at 256–448 connections (0.243/0.306 ms versus 0.124/0.126 ms). The absolute difference at 448 is about 0.18 ms over 250 ms: real mechanism evidence, not a large server-level saving by itself.

### Sparse and dense workloads do not produce a stable epoll win

Worker CPU ratios below are medians of three repetitions, adjusted by the calibrated control-probe correction, with Poll/epoll divided by Select; 1× means equality. Above 1×, Poll/epoll consumes more CPU.

| workload regime | 64 connections | 256 connections | 448 connections | reading |
|---|---:|---:|---:|---|
| sparse long-lived | 1.19× | 1.01× | 1.21× | small and fragile differences, overlapping repetitions |
| dense long-lived | 1.12× | 1.14× | 1.12× | medians modestly favor Select, but repetition spreads overlap |
| sparse churn | **1.78×** | **1.55×** | **1.30×** | clear reversal against Poll/epoll |

This is the central counterexample: the sparse-set advantage visible in the primitive watcher harness does **not** automatically transfer to sparse HTTP work. Real connection generations, HTTP parsing, response construction and Bootgly event-loop bookkeeping enter the same cost equation. Dense useful work further compresses the poller difference.

### High churn survives as the strongest server-level signal

Sparse-long and sparse-churn cells perform exactly the same number of application responses at each cardinality but perform different numbers of connection replacements. Differencing them gives a server-side marginal connection-generation cost — not a pure watcher cost:

| connections | Select | Poll/epoll |
|---:|---:|---:|
| 64 | 30.00 µs/replacement | 54.25 µs/replacement |
| 256 | 29.66 µs/replacement | 47.33 µs/replacement |
| 448 | 32.17 µs/replacement | 41.92 µs/replacement |

The persistent-kernel-watcher penalty is about 9.8–24.3 µs per replacement in these server-shaped cells. That penalty is small beside dense useful work, but large beside sparse useful work. This is why connection lifetime and activity density matter more than the nominal speed of the waiting primitive.

### Memory remains small, but ownership is visible

End-of-workload semantic PHP heap medians in sparse-long cells are whole-worker memory, not isolated watcher bytes. Poll/epoll ends 127,184 B below Select at 64 connections, 32,688 B above it at 256 and 127,920 B above it at 448. The sign inversion at 64 and allocator granularity prevent a per-watcher interpretation, but the positive 256–448 trend is consistent with persistent watcher ownership adding memory beside the much larger Bootgly worker/connection state.

## Phase D1 — an event loop alone does not unblock PDO

The first three phases still leave the real application question open: does a Bootgly-like server produce gains on database-backed work, or only on socket-shaped benchmarks? Phase D1 keeps exactly one PHP executor and compares five minimal mechanisms on the same PostgreSQL 18.7 schema and exact responses: PHP-FPM+PDO, Bootgly+PDO, amphp+PDO, amphp+Kinetis and Hibla HTTP/PostgreSQL. Hibla is a pinned beta implementation/robustness arm, not a maturity claim. The workload set is a static control, an indexed read, a two-insert transaction and a controlled indexed read plus `pg_sleep(50 ms)`. The full matrix has **180/180 correct samples**; write rows are externally exact and database backend counts are recorded at the end of every sample.

### Controlled database wait

At concurrency 1 every runtime executes about 19 responses/s for the 50 ms wait. At concurrency 32 the three blocking-PDO runtimes still execute about 19 responses/s, but mean latency rises to about 1.30 s because requests queue behind the single synchronous database call. The two independent Fiber-native PostgreSQL implementations scale almost ideally to the 32-connection pool ceiling:

| concurrency-32 runtime | throughput | mean latency | retained PostgreSQL backends |
|---|---:|---:|---:|
| PHP-FPM + PDO | 19.2 rps | 1,298.01 ms | 1 |
| Bootgly + PDO | 19.1 rps | 1,301.47 ms | 1 |
| amphp + PDO | 19.1 rps | 1,302.79 ms | 1 |
| amphp + Kinetis | **606.9 rps** | **52.08 ms** | 32 |
| Hibla HTTP/PostgreSQL | **606.2 rps** | **52.09 ms** | 32 |

This is direct evidence for the mechanism distinction. **A nonblocking socket layer does not make a blocking database call concurrent.** Kinetis and Hibla overlap the wait because their PostgreSQL protocol calls suspend Fibers and fan out across database connections. The backend counts are essential: the result is real concurrency, but it is purchased with database sessions and shared PostgreSQL capacity, not created from nothing.

### Fast reads and writes have a smaller, resource-bounded gain

For a fast indexed read at concurrency 32, Bootgly+PDO remains at 2,523.8 rps with 12.58 ms mean latency. amphp+Kinetis reaches 7,284.6 rps and Hibla 6,828.0 rps, with 4.35/4.64 ms mean latency — about 2.71–2.89× throughput, not the wait workload's 32× scaling. By then the single asynchronous PHP worker is about 96–97% of one core.

For the two-insert transaction at concurrency 32, medians rise from 947.7 rps for Bootgly+PDO to 2,846.8 rps for amphp+Kinetis and 1,953.4 rps for Hibla. Mean latency falls from 33.43 ms to 11.14/16.23 ms. The cost is explicit: the asynchronous server is 94.8–95.2% of one core and PostgreSQL consumes 0.79–1.03 core-equivalents across its backends. Fast SQL concurrency is therefore not free efficiency; it converts previously idle waiting time into CPU-bound parallel work and then hits driver, worker and database limits.

The static control exposes why benchmark-only evidence is misleading. Bootgly+PDO serves the no-database response at 37,897.3 rps at concurrency 32, yet the same runtime remains at 19.1 rps in the controlled database wait. Static serving strength does not transfer through a blocking PDO boundary.

### Architectural reading

The correct separation is not “sync framework versus async framework”. It is:

1. socket waiting/ownership cost;
2. application CPU and HTTP serving cost;
3. whether each blocking resource suspends or occupies the worker;
4. database fan-out, pool width and PostgreSQL CPU capacity.

A persistent/evented runtime is necessary but not sufficient for this kind of concurrency. Fiber-native nonblocking database access is the mechanism that changes the wait regime. For CPU-bound fast SQL, multi-worker blocking processes remain a legitimate competitor because they too fan out database connections; this phase deliberately isolates one executor and does not claim production deployment sizing.

## Practical reading

| connection regime | architectural reading |
|---|---|
| long-lived, mostly idle connections | watcher-level evidence favors epoll, but the server transfer still showed no stable sparse HTTP win; measure the actual protocol/runtime before choosing |
| dense request/response work | the event backend is secondary to common application and HTTP work |
| short-lived or high-churn connections | persistent kernel watchers can lose their waiting advantage through repeated ownership changes |
| blocking PDO/PostgreSQL work | the event loop alone does not help one serialized worker; use Fiber-native nonblocking database access or add correctly owned parallel workers — the follow-on [real-workload deployment report](real-workload-deployment.md) prices that choice |

The correct design question is not “which poller is fastest?” It is:

> **How many connections exist, how often do they do useful work, how long does each generation live — and does each downstream resource suspend or occupy the worker?**

A server carrying long-lived mostly idle SSE or WebSocket-like connections is a different economic regime from short-lived API traffic, even if both use the same runtime and event backend. The experiment does not justify switching either blindly.

## What this does not establish

- behavior of remote clients, nonzero latency, packet loss or realistic Internet burst arrival;
- TLS termination cost, HTTP/2, WebSocket or SSE semantics;
- general production sizing for PHP-FPM, FrankenPHP, RoadRunner, TrueAsync or multi-core/multi-replica deployments (the measured worker topologies are controlled evidence, not sizing recipes);
- behavior near or above Select's descriptor-set limit in a server topology;
- a universal break-even lifetime in seconds or requests;
- a Bootgly performance ranking.

The synchronized loopback batches intentionally reduce network variance so cost remains attributable. They are regime evidence, not deployment estimates.

## Evidence

Detailed reports and raw artifacts:

- [Concurrency tax feasibility](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrency-tax/README.md) — primitive `stream_select()` versus `Io\Poll` evidence;
- [Concurrency economics](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/concurrency-economics/README.md) — cardinality/activity/lifetime regimes and additive cost reconciliation;
- [Bootgly server-shaped probe](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/bootgly-concurrency/README.md) — external-client HTTP server transfer test;
- [real-site concurrency transfer](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/real-site-concurrency/README.md) — blocking PDO versus Fiber-native PostgreSQL evidence;
- [raw Bootgly artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/bootgly-concurrency-php86.json) — all 54 server-shaped samples;
- [raw real-site artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/real-site-concurrency-php86.json) — all 180 phase-D1 samples;
- [real-workload deployment report](real-workload-deployment.md) — phase-D2 practical worker/pool fan-out economics;
- [application portability report](application-portability.md) — phase-E Kaly framework-boundary, static-control, isolation and code-surface evidence;
- [native runtime economics report](native-runtime-economics.md) — phase-F same-application cost floor, memory, CPU and blocking-wait economics of the native `Io\Poll` adapter.

The architectural conclusion is deliberately negative as well as positive: efficient waiting is real, but it is only one term in connection economics. **A better way to wait does not remove the cost of owning the connections that are waiting — and it does not unblock a worker whose database call never suspends.**

Across the full series, the deployment lesson is equally narrow: asynchronous PHP does not make PostgreSQL work faster. It allows more independent database work to proceed without multiplying PHP processes, within the real capacity of PostgreSQL. Shared-nothing PHP is not merely obsolete overhead in that comparison: its recurring reconstruction is partly the price of temporal isolation, and persistent or concurrent runtimes must explicitly replace the isolation guarantee they remove. The detailed deployment trade-off, including worker memory/process ownership and backend fan-out, is consolidated in the [real-workload deployment report](real-workload-deployment.md).

Phase E completes the framework-boundary question inside a deliberately small perimeter: Kaly did not need to expose promises or runtime-specific types in controllers/repositories for the Fiber-native database mechanism to survive. The honest cost separation is that persistent framework dispatch is real (about 2× direct-server PHP CPU per static request in the probe), while rebuilding the framework application on every PHP-FPM request is much more expensive. The portability evidence is consolidated in the [application portability report](application-portability.md).

Phase F then prices the native `Io\Poll` adapter honestly in the [native runtime economics report](native-runtime-economics.md). Its three transferable conclusions are:

- **Native I/O reduces serving overhead, not blocking application time.**
- **Concurrency is paid for somewhere: workers, processes, database connections or suspension machinery.**
- **The cheapest HTTP adapter is not necessarily the cheapest production server.**
