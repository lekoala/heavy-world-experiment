# Real-Site Concurrency — phases D1/D2/E/F

Status: **measured experiment**. This is not a framework ranking and not a
production sizing benchmark. It tests how blocking PDO, Fiber-native
PostgreSQL, worker fan-out and application/framework lifetime redistribute
cost when HTTP requests perform small but realistic database operations.

Raw artifacts: `benchmarks/results/real-site-concurrency-php86.json`, `benchmarks/results/real-workload-transfer-php86.json`, `benchmarks/results/kaly-portability-php86.json`, `benchmarks/results/kaly-portability-static-php86.json`, `benchmarks/results/kaly-portability-isolation-php86.json`, `benchmarks/results/kaly-portability-surface.json`, the smaller native-runtime smoke `benchmarks/results/native-poll-kaly-prototype.json` and the phase-F comparison `benchmarks/results/native-runtime-economics-php86.json`

Structural assertions: `tests/assert-real-site-concurrency.php`

## Research question

Does an event-loop PHP runtime provide real gains on site-shaped PostgreSQL
work, or does synchronous PDO serialize the worker regardless of the socket
poller? Phases D2/E then ask whether the answer survives realistic worker
fan-out and a real generalist framework boundary.

The mechanism contrast is deliberately narrower than “async versus sync”:

| runtime | HTTP execution | database mechanism |
| --- | --- | --- |
| `fpm-pdo` | nginx + PHP-FPM, one PHP-FPM worker | persistent PDO pgsql |
| `bootgly-pdo` | Bootgly evented HTTP server, one worker | blocking PDO pgsql |
| `amphp-pdo` | amphp HTTP server, one process | blocking PDO pgsql |
| `amphp-kinetis` | amphp HTTP server, one process | Kinetis native nonblocking PostgreSQL pool |
| `hibla` | Hibla HTTP server, one process | Hibla nonblocking PostgreSQL pool |

The PHP-FPM arm is a mechanism baseline, not a production PHP-FPM deployment
shape: it has exactly one worker like the persistent runtimes. Multi-worker
capacity and process-management trade-offs are outside this phase.

## Workloads

All runtimes expose the same four routes and preserve the same response/state
contract:

| workload | application operation | purpose |
| --- | --- | --- |
| `static` | JSON response only | HTTP/runtime control, no database connection |
| `read` | one indexed product lookup | fast PostgreSQL read transfer |
| `write` | one transaction with exactly two business inserts | fast transactional write transfer |
| `wait` | indexed product lookup plus `pg_sleep(0.05)` | controlled server-side wait |

The product fixture contains 10,000 rows and is built through PostgreSQL, not a
dump. Before each measured window, product rows are truncated and reinserted
deterministically, mutable order tables are truncated, and the fixture is
analyzed/checkpointed, reducing checkpoint spillover between server cells. External row state is verified after each write sample:
successful HTTP responses, rows in `rs_orders` and rows in `rs_order_lines`
must be exactly equal, every order must match its deterministic
reference/user/organization, status, total and timestamp, and every order must
have exactly one line with the expected sku, quantity and unit price.

`HEAVY_WORLD_DSN` accepts PostgreSQL semicolon- or whitespace-separated key/value
syntax for `host`/`hostaddr`, `port`, `dbname`, `user` and `password`; other
connection options such as TLS mode are outside this phase and fail explicitly.
Runtime containers and the Kaly isolation probe use the same parsed endpoint.
Runtime containers require one TCP host or hostaddr; Unix sockets and multi-host
failover lists are outside this phase. If the endpoint is not the default local
`127.0.0.1:55432` service, pass `--postgres-container=<id-or-name>` naming the
container that actually backs the endpoint. An unmanaged external database is
unsupported here because PostgreSQL CPU/memory attribution is mandatory
evidence; the harness fails rather than silently measuring the default
container.

## Protocol

The full matrix is five runtimes × four workloads × three concurrencies
(1, 8, 32) × three repetitions: 180 measured samples. Runtime order rotates
across repetitions to reduce systematic ordering bias. Each sample uses a fresh
server container and a fresh port. A 0.35 second warmup at the same concurrency
warms workers, pools, prepared statements and application code; mutable state
is then reset before measurement.

The load client runs on the host outside the measured server container. It uses
closed-loop keep-alive HTTP slots with synchronized lane starts. Every response
is validated for exact workload, sequence, product identity or write reference;
invalid JSON, application errors, transport errors and non-200 responses fail
the sample. CPU measurement starts one millisecond before the synchronized load start so
first-request work cannot precede the baseline. Measurement stops only after
outstanding closed-loop requests have finished, so latency, throughput and
server CPU cover the same work window.

Server CPU is measured with cgroup v2 `cpu.stat usage_usec` for the runtime
container. PostgreSQL CPU is measured separately for the database container.
The `fpm-pdo` server CPU intentionally includes its nginx and PHP-FPM processes
because both are part of that serving mechanism. cgroup memory current/peak and
process-tree observations are retained as memory evidence, not allocator
attribution.

Runtime details that materially affect small-response transport or execution
are pinned in the artifact: persistent CLI servers run with OPcache enabled,
JIT disabled and `zend.assertions=-1`, matching the repository runtime-shift
convention; PHP-FPM uses the same assertion/JIT settings with OPcache enabled;
amphp and the native `Io\Poll` adapter use `TCP_NODELAY`; Hibla uses its
default prepared-statement cache;
asynchronous pool width is 32. Blocking runtimes do not declare an
asynchronous pool. PostgreSQL client-backend counts are recorded at the end of
each sample; because pool connections remain open, they expose the database
fan-out reached during the measurement. Backends are counted only when their
PostgreSQL `backend_start` belongs to the current server container lifetime,
which prevents force-removed predecessors' idle TCP backends from masquerading
as current runtime fan-out. Dependency revisions, the PHP 8.6 image
digest, nginx, Node.js and PostgreSQL versions are part of the artifact.

## Native `Io\Poll` prototype

`servers/native-poll-kaly.php` is a deliberately small follow-up prototype
and a phase-F comparison runtime. It boots the same Kaly application once and
serves it through a native `Io\Poll` HTTP/1.1 adapter with nonblocking
sockets, incremental request parsing, keep-alive, simple pipelining, output
buffering and synchronous blocking PDO execution. `TCP_NODELAY` is always
enabled; the small send buffer used by the backpressure smoke is optional and
is not used in the economic matrix. It has no Fiber scheduler,
chunked transfer, streaming body support, TLS, HTTP/2/3 or production timeout
policy.

Run its correctness smoke with:

```bash
make probe-native-poll-kaly
```

The probe writes `benchmarks/results/native-poll-kaly-prototype.json`. It
verifies exact static and PDO-read responses, fragmented request handling,
keep-alive, simple pipelining, ordered draining of a 1,000-request pipelined
burst under constrained socket buffers, concurrent-client correctness, content
length and a small sequential keep-alive smoke. The artifact's request rate is a
single-run loopback feasibility signal only; it is not a controlled benchmark
cell. See [the application-portability report](../../docs/application-portability.md#native-iopoll-server-prototype)
for the prototype boundary and [the native-runtime economics report](../../docs/native-runtime-economics.md)
for the controlled same-application comparison.

## Interpretation boundaries

- This phase isolates serialization in one PHP executor. It does not answer
  how many PHP-FPM workers a production site should run.
- Nonblocking database access is not free concurrency: overlapping SQL still
  consumes database connections, PostgreSQL CPU and server CPU. Those costs are
  measured rather than assumed away.
- Fast read/write results include driver protocol and statement-management
  implementations. PDO prepares its parameterized statements per request as a
  conventional request-scoped PDO baseline; Hibla's shipped default statement
  cache remains enabled, and Kinetis uses its own libpq extended-query path.
  The controlled `wait` route is the cleanest evidence for overlap; read/write
  are transfer evidence for complete implementations, not pure wire-protocol
  isolation.
- The static route is a control, not a web-framework throughput contest. At
  high throughput the host load generator itself consumes substantial CPU.
- The client is closed-loop keep-alive load. It measures sustainable completed
  work and queueing latency under a fixed number of cooperating clients, not
  open-loop arrival bursts or Internet latency.
- Hibla's pinned HTTP/PostgreSQL packages are beta releases. Their presence is
  implementation/robustness evidence for the mechanism, not a production
  recommendation or maturity judgment.

## Phase-D1 results

Source: [`benchmarks/results/real-site-concurrency-php86.json`](../../benchmarks/results/real-site-concurrency-php86.json).
The full artifact contains 180/180 correct samples on PHP 8.6.1, PostgreSQL
18.7, nginx 1.22.1, Linux 6.8.0-1060-aws, Node.js v24.11.1 and the pinned
dependency revisions recorded in the artifact. Every sample passed exact
response validation; every write sample matched externally exact order rows,
order-line rows and one-line-per-order cardinality. Static cells retained zero
runtime database connections; blocking database cells retained exactly one. No sample tripped
the client-CPU ceiling guard. Figures below are medians of three rotated
repetitions. CPU percentages are one-core-equivalent utilization of the
relevant container while the closed-loop measurement window was active; they
are local measurements, not production capacity estimates.

### Controlled database wait: the mechanism difference is decisive

The wait workload performs one indexed product read plus `pg_sleep(50 ms)`.
At concurrency 1 all runtimes serialize the same way, around 18.4–19.1 successful
responses/s.

| concurrency | runtime | throughput | mean latency | retained PostgreSQL backends |
| ---: | --- | ---: | ---: | ---: |
| 8 | PHP-FPM + PDO | 19.1 rps | 386.06 ms | 1 |
| 8 | Bootgly + PDO | 19.1 rps | 386.57 ms | 1 |
| 8 | amphp + PDO | 19.1 rps | 387.32 ms | 1 |
| 8 | amphp + Kinetis | **153.0 rps** | **52.11 ms** | 8 |
| 8 | Hibla HTTP/PostgreSQL | **152.5 rps** | **52.26 ms** | 8 |
| 32 | PHP-FPM + PDO | 19.2 rps | 1,298.01 ms | 1 |
| 32 | Bootgly + PDO | 19.1 rps | 1,301.47 ms | 1 |
| 32 | amphp + PDO | 19.1 rps | 1,302.79 ms | 1 |
| 32 | amphp + Kinetis | **606.9 rps** | **52.08 ms** | 32 |
| 32 | Hibla HTTP/PostgreSQL | **606.2 rps** | **52.09 ms** | 32 |

This is the central transfer result. Bootgly's evented server does not create
application concurrency while the request performs blocking PDO/PostgreSQL
work. Fiber-native nonblocking PostgreSQL clients do overlap the same wait,
but the retained backend counts show the cost mechanism explicitly: the gain
is database fan-out, not free capacity. At concurrency 32 both independent asynchronous
implementations remain near the ideal 32 × 20 rps ceiling for a 50 ms wait. Server CPU
is about 16.6% (Kinetis) and 19.0% (Hibla) of one core and PostgreSQL about 17.2%/13.8%
in those cells, so the 32-connection pool width rather than CPU is the immediate cap in
this experiment.

### Fast indexed reads: overlap helps until the PHP worker saturates

The read workload is one small primary-key lookup. Blocking runtimes do not
scale meaningfully with client concurrency because one worker still executes
one database round trip at a time. Asynchronous runtimes overlap those round
trips, but by concurrency 32 their single PHP worker is approximately 96% of
one core:

| concurrency | runtime | throughput | mean latency | server CPU | PostgreSQL CPU | backends |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 8 | Bootgly + PDO | 2,352.1 rps | 3.35 ms | 28.0% | 32.6% | 1 |
| 8 | amphp + PDO | 2,430.2 rps | 3.24 ms | 40.9% | 32.6% | 1 |
| 8 | amphp + Kinetis | **6,831.4 rps** | **1.13 ms** | 95.7% | 73.1% | 8 |
| 8 | Hibla HTTP/PostgreSQL | **5,987.5 rps** | **1.30 ms** | 96.4% | 40.4% | 8 |
| 32 | Bootgly + PDO | 2,523.8 rps | 12.58 ms | 26.7% | 33.8% | 1 |
| 32 | amphp + PDO | 2,596.6 rps | 12.23 ms | 41.5% | 32.9% | 1 |
| 32 | amphp + Kinetis | **7,284.6 rps** | **4.35 ms** | 96.5% | 75.0% | 32 |
| 32 | Hibla HTTP/PostgreSQL | **6,828.0 rps** | **4.64 ms** | 96.2% | 46.6% | 32 |

The c32 asynchronous gain is therefore real but bounded: about 2.71–2.89× the
Bootgly+PDO throughput with about 2.71–2.89× lower mean latency, not the 32× scaling
seen in the controlled wait. The database-cost difference between Kinetis and Hibla is
implementation evidence, not a driver ranking: Hibla's default prepared-statement cache
is enabled as shipped, while Kinetis uses its own libpq extended-query path. Fast SQL is
CPU- and protocol-sensitive; it must not be interpreted as if it were the clean wait
mechanism.

### Transactional writes: throughput rises by spending otherwise idle CPU

Each write executes exactly two business inserts inside one transaction.
Blocking throughput remains below about 1,020 rps at all client concurrencies in the
one-worker topology. Asynchronous implementations reach roughly 2.1–3.0× the c32
Bootgly+PDO throughput, with wide repetition spreads in some cells:

| concurrency | runtime | throughput median (range) | mean latency | server CPU | PostgreSQL CPU | backends |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 8 | Bootgly + PDO | 869.7 rps (815.5–912.4) | 9.13 ms | 16.7% | 35.0% | 1 |
| 8 | amphp + PDO | 941.2 rps (724.8–1,014.4) | 8.43 ms | 22.6% | 35.3% | 1 |
| 8 | amphp + Kinetis | **2,227.7 rps (1,832.5–3,061.8)** | **3.53 ms** | 79.0% | 81.9% | 8 |
| 8 | Hibla HTTP/PostgreSQL | **2,032.3 rps (1,754.5–2,194.6)** | **3.88 ms** | 91.4% | 63.8% | 8 |
| 32 | Bootgly + PDO | 947.7 rps (933.0–1,092.4) | 33.43 ms | 18.5% | 37.1% | 1 |
| 32 | amphp + PDO | 953.7 rps (839.6–968.5) | 33.17 ms | 22.3% | 35.1% | 1 |
| 32 | amphp + Kinetis | **2,846.8 rps (2,507.5–2,876.2)** | **11.14 ms** | 95.2% | 103.0% | 32 |
| 32 | Hibla HTTP/PostgreSQL | **1,953.4 rps (1,522.4–2,346.6)** | **16.23 ms** | 94.8% | 78.5% | 32 |

The important economic reading is not the largest throughput number. In these
cells the single asynchronous PHP worker is already near saturation, and PostgreSQL
consumes about 0.79–1.03 core-equivalents of CPU across its backends. Nonblocking I/O
converts idle waiting into useful parallel work; it does not remove the CPU cost of
parsing requests, managing Fibers/pools or executing writes in PostgreSQL. Kinetis is
faster than Hibla in the write medians while Hibla uses less measured PostgreSQL CPU, so
the write workload is implementation-sensitive evidence rather than a framework ranking.

### Static control: a no-database benchmark answers the wrong question

The static control never opens a database connection. At concurrency 32, median
throughput is 37,897.3 rps for Bootgly+PDO, 19,178.0 rps for Hibla, 15,042.9 rps for
amphp+PDO, 13,420.0 rps for PHP-FPM+PDO and 14,289.6 rps for amphp+Kinetis. Bootgly's
single worker is about 96.3% of one core in that cell. These are useful serving-layer
controls, but they are precisely the kind of result that must not be extrapolated to
database-backed sites: the same Bootgly+PDO runtime remains at 19.1 rps in the c32
controlled wait because the PDO call serializes the worker.

### Phase-D1 conclusion

For real-site-shaped blocking database work, an evented PHP server alone is
not the concurrency mechanism. The decisive separation is whether the database
call itself can suspend the request Fiber without blocking the worker. Kinetis
and Hibla independently demonstrate large, reproducible gains for substantial
database waits; fast reads and transactional writes show smaller gains bounded
by PHP CPU, PostgreSQL CPU, driver protocol implementation and pool width.
This experiment does not yet compare that mechanism with a realistically sized
multi-worker PHP-FPM deployment, which can also fan out database connections
by adding processes. That deployment-economics comparison is the remaining
uncertainty, not a missing framework ranking.

## Phase D2 — realistic mixed-workload deployment transfer

Phase D2 answers the remaining practical question left open by D1: whether the
mechanism survives a mixed application-shaped workload when blocking PDO is
also allowed to scale through multiple workers. It is still not a framework
ranking or a production sizing study.

Raw artifact: `benchmarks/results/real-workload-transfer-php86.json`

### Workload

The `mixed` workload deterministically distributes requests as 60% indexed
product reads, 20% catalog pages, 10% reporting aggregates and 10% checkout
transactions within each 100-request cycle. Endpoint order uses a coprime
permutation so checkout/reporting work is present in short prefixes instead
of grouping them after a long read-heavy prefix. Checkout product selection is
decoupled from endpoint scheduling through an independent lane-offset checkout
ordinal, preventing artificial stock-row locality; measured endpoint counts and
distinct stock rows touched are recorded in the artifact. A checkout reads two products, inserts one order,
inserts two order lines and updates two stock rows inside one transaction:
five business SQL statements plus transaction control. Responses are therefore
realistic in shape without introducing framework, session, template or cache
noise.

Correctness is deliberately strict. Every response is validated for exact
payload content. External PostgreSQL state must then reconcile exactly:
checkout order rows, deterministic references/user/organization/total/timestamp,
two correctly priced lines per order and the exact stock decrement. Product
stock/catalog rows are rebuilt deterministically outside every measurement
window and analyzer statistics plus a checkpoint are taken before measurement,
so fixture restoration itself does not accumulate table bloat across repetitions.

### Deployment topology

The measured PHP serving container is constrained to one CPU. The matrix
contrasts seven deployment shapes: PHP-FPM+PDO with 4 or 32 workers,
Bootgly+PDO with 4 or 32 persistent workers, one blocking amphp+PDO process as
negative control, one amphp+Kinetis process with a 32-connection pool, and one
Hibla process with a 32-connection pool. Full measurement uses concurrencies
8/32/64, two seconds per sample and three rotated repetitions: 63 samples.

The 32-worker PDO arms are fan-out controls, not recommendations. They test the
traditional alternative explicitly: if Fiber-native PostgreSQL gains concurrency
by opening 32 database backends from one PHP process, what does it cost to
obtain the same nominal backend fan-out by owning 32 blocking PHP workers?
Memory, process count, CPU per successful request, latency and throughput are
therefore read together.

### Phase-D2 interpretation boundaries

- One CPU is a controlled small-container budget, not universal production
  sizing. Four workers is a small reference point; 32 workers is a fan-out
  control.
- The workload is realistic in shape but intentionally compact: no framework
  router, authentication, templates, sessions, cache, queue or ORM.
- Closed-loop cooperating clients measure sustainable completed work and
  queueing latency, not open-loop arrival bursts.
- Correctness under concurrency is measured exactly. Fault injection, worker
  kills, PostgreSQL restart, TCP failure, hostile pool exhaustion and long-run
  memory fragmentation are outside this phase.
- Hibla remains beta implementation evidence; phase D2 is not a production
  maturity endorsement.

### Phase-D2 results

Source: [`benchmarks/results/real-workload-transfer-php86.json`](../../benchmarks/results/real-workload-transfer-php86.json);
public interpretation: [`docs/real-workload-deployment.md`](../../docs/real-workload-deployment.md).
The final artifact contains 63/63 correct samples on PHP 8.6.1, PostgreSQL
18.7 and the pinned dependency revisions recorded in the artifact. Every
response was exactly correct; every checkout reconciled externally to exactly
one order, two correct lines and three units of stock decrement.

Median throughput at concurrency 8/32/64 was:

| deployment shape | c8 | c32 | c64 | c64 peak memory/processes |
| --- | ---: | ---: | ---: | ---: |
| PHP-FPM 4w + PDO | 3,240.0 rps | 3,215.3 rps | 3,237.5 rps | 25.4 MiB / 8 |
| Bootgly 4w + PDO | 4,377.9 rps | 5,126.4 rps | 4,850.4 rps | 29.4 MiB / 5 |
| PHP-FPM 32w + PDO | 3,068.3 rps | 3,437.9 rps | 3,565.0 rps | 59.1 MiB / 36 |
| Bootgly 32w + PDO | 5,484.3 rps | 5,451.5 rps | 5,965.7 rps | 89.9 MiB / 33 |
| amphp 1p + PDO | 1,361.5 rps | 1,383.4 rps | 1,521.5 rps | 18.3 MiB / 1 |
| amphp 1p + Kinetis | 5,445.4 rps | 5,126.1 rps | **6,140.4 rps** | 20.9 MiB / 1 |
| Hibla 1p + PostgreSQL | 4,801.5 rps | 5,343.1 rps | 5,713.7 rps | 23.5 MiB / 1 |

The practical result is narrower than “async always wins”, but stronger than
a memory-only trade-off. At c64 Kinetis/Hibla reach 1.27×/1.18× the Bootgly
4w+PDO throughput with lower total CPU cost per successful request, while
retaining one PHP process. Blocking PDO remains credible when expressed through
multiple persistent workers: Bootgly 4w+PDO reaches 4,850.4 rps at c64 with
four database backends, and Bootgly 32w+PDO reaches 5,965.7 rps — close to
Kinetis and above Hibla — at the cost of 89.9 MiB peak memory and 33 processes.
PHP-FPM worker scaling is comparatively modest: moving from 4 to 32 workers
raises c32/c64 throughput only about 7–10% while raising memory from 23–25 to
56–59 MiB. Stock updates in this artifact are deliberately dispersed (exactly
two distinct product rows per successful checkout), so these numbers are not
hot-row lock-contention evidence. The implementations remain distinct evidence,
not a driver maturity ranking.

## Phase E — application portability inside Kaly

Phase E tests whether a generalist framework must become asynchronous to
benefit from Fiber-native I/O. It reuses the D2 mixed workload but replaces
the hand-written endpoint closures with a small real Kaly application whose
controller, repository and local database contract are identical across
runtimes.

Raw artifacts: `benchmarks/results/kaly-portability-php86.json`,
`benchmarks/results/kaly-portability-static-php86.json`,
`benchmarks/results/kaly-portability-isolation-php86.json` and
`benchmarks/results/kaly-portability-surface.json`

Public interpretation: [`docs/application-portability.md`](../../docs/application-portability.md)

### Matrix

| label | shape |
| --- | --- |
| E0 | direct Hibla HTTP + Hibla PostgreSQL, no framework |
| E1 | Kaly + PHP-FPM 4 workers + PDO |
| E2 | Kaly + PHP-FPM 32 workers + PDO |
| E3 | Kaly + Hibla HTTP + PDO |
| E4 | Kaly + Hibla HTTP + Hibla PostgreSQL |

The nested `kaly-app` Composer project consumes pinned `lekoala/kaly 0.21.0`
as a package. No upstream Kaly, kaly-di or kaly-db file is modified. The
business contract is the local `BenchmarkDatabase` interface (`fetchOne`,
`fetchAll`, `execute`, `transactional`); PDO and Hibla adapters live in the
experiment. Controllers and repositories contain no `async()`, promise,
Fiber, runtime-server or driver-specific type. The static control verifies
that the PDO adapter is lazy: static Kaly responses retain zero database
backends in every runtime.

### Results

Both full matrices contain **45/45 correct samples**. In the mixed workload at
concurrency 64, Kaly+Hibla+PDO reaches 1,269.7 rps with one database backend,
while the same Kaly code using Hibla PostgreSQL reaches 3,544.8 rps with 32
backends: the nonblocking-driver mechanism survives the framework boundary.
The direct no-framework Hibla control has a higher median (4,777.1 rps,
1.35× Kaly+Hibla PostgreSQL), but endpoint mix and database saturation keep
phase E from claiming a universal Kaly overhead ratio for database-backed work.

The static control separates the costs more cleanly. At c64 persistent Kaly
serves 8,893.4 rps versus 19,967.6 rps for direct Hibla, using 0.107 versus
0.048 PHP CPU ms/request: hosted-framework dispatch after boot is real; the measurement includes the experiment Hibla↔PSR-7 bridge. PHP-FPM
serves only about 633–679 rps and uses about 1.5 PHP CPU ms/request whether 4 or
32 workers are present in the one-CPU topology: repeated application
reconstruction dominates and extra workers mostly buy memory/process
ownership, not throughput. A same-budget no-framework PHP-FPM static control
(`benchmarks/results/kaly-portability-fpm-static-control-php86.json`, 12/12
correct samples) reaches 9,384.1 rps with four workers and 8,125.9 rps with 32
workers at c64: nginx/FPM overhead alone therefore does not explain the Kaly
PHP-FPM gap.

The qualitative surface artifact records 3 shared business files / 247 lines
(including the small phase-F wait endpoint) with zero runtime-driver tokens,
5 runtime/database adapter files / 246 lines, and 4 isolation-probe support
files / 222 lines; the later phase-F Bootgly/native server adapters are
separate runtime shapes and are not folded into this phase-E portability
surface. Kaly is a pinned Composer
package with no local path repository or patch plugin.

The isolation artifact passes deliberate interleaving checks for distinct
`HttpContext` instances, authentication principals/permissions, locales,
router parameters, array-session values, renderer-visible data and pinned
transaction backend handles. Concurrent Hibla transactions use distinct
PostgreSQL backends. This is evidence for the measured request lifecycle, not
a blanket proof that arbitrary application singletons or native PHP sessions
are Fiber-safe.

Reproduce the full evidence with `make bench-kaly-portability`; use
`make bench-kaly-portability-ci` for the CI-sized gate.

## Phase F — native runtime economics

Phase F asks whether the native `Io\Poll` prototype is economically interesting
when compared at equal CPU budget with the same Kaly application. It uses only
blocking PDO and a deliberately small matrix: native one process, Bootgly one
worker, Bootgly four workers, Hibla one process with PDO and PHP-FPM four
workers; static/read/wait workloads at concurrency 8, three repetitions.

Raw artifact: `benchmarks/results/native-runtime-economics-php86.json`

Public interpretation: [`docs/native-runtime-economics.md`](../../docs/native-runtime-economics.md)

The matrix contains **45/45 correct samples**. The measured answer is bounded:
the native adapter has the lowest static/fast-read PHP CPU and memory cost in
these simple loopback cells, but it is not a production-feature-equivalent
server and does not create database concurrency. All one-executor blocking
runtimes cap at about 19 rps in the 50 ms wait, while four-worker blocking
pools reach 55.0–74.1 rps medians by allowing four PDO calls to wait
simultaneously. Reproduce with `make bench-native-runtime-economics`; use
`make bench-native-runtime-economics-ci` for the CI-sized gate.
