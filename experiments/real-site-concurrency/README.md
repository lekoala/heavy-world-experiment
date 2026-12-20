# Real-Site Concurrency — phase D1 probe

Status: **measured experiment**. This is not a framework ranking, not a
production sizing benchmark and not evidence about multi-worker deployment. It
tests whether Fiber-native nonblocking PostgreSQL access changes the economics
of one PHP executor when HTTP requests perform small but realistic database
operations.

Raw artifact: `benchmarks/results/real-site-concurrency-php86.json`

Structural assertions: `tests/assert-real-site-concurrency.php`

## Research question

Does an event-loop PHP runtime provide real gains on site-shaped PostgreSQL
work, or does synchronous PDO serialize the worker regardless of the socket
poller?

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
dump. Mutable order tables are truncated and checkpointed before each warmup
and again before the measured window, reducing checkpoint spillover between
server cells. External row state is verified after each write sample: successful HTTP
responses, rows in `rs_orders` and rows in `rs_order_lines` must be exactly
equal, every order must match its deterministic reference/user/organization,
status, total and timestamp, and every order must have exactly one line with
the expected sku, quantity and unit price.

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
amphp uses `TCP_NODELAY`; Hibla uses its default prepared-statement cache;
asynchronous pool width is 32. Blocking runtimes do not declare an
asynchronous pool. PostgreSQL client-backend counts are recorded at the end of
each sample; because pool connections remain open, they expose the database
fan-out reached during the measurement. Backends are counted only when their
PostgreSQL `backend_start` belongs to the current server container lifetime,
which prevents force-removed predecessors' idle TCP backends from masquerading
as current runtime fan-out. Dependency revisions, the PHP 8.6 image
digest, nginx, Node.js and PostgreSQL versions are part of the artifact.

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

## Results

Source: [`benchmarks/results/real-site-concurrency-php86.json`](../../benchmarks/results/real-site-concurrency-php86.json).
The full artifact contains 180/180 correct samples on PHP 8.6.1, PostgreSQL
18.7, nginx 1.22.1, Linux 6.8.0-1060-aws, Node.js v24.11.1 and the pinned
dependency revisions recorded in the artifact. Every sample passed exact
response validation; every write sample matched the externally counted order
and order-line rows exactly. Static cells retained zero runtime database
connections; blocking database cells retained exactly one. No sample tripped
the client-CPU ceiling guard. Figures below are medians of three rotated
repetitions. CPU percentages are one-core-equivalent utilization of the
relevant container while the closed-loop measurement window was active; they
are local measurements, not production capacity estimates.

### Controlled database wait: the mechanism difference is decisive

The wait workload performs one indexed product read plus `pg_sleep(50 ms)`.
At concurrency 1 all runtimes serialize the same way, around 18.5–19.1
successful responses/s.

| concurrency | runtime | throughput | mean latency | retained PostgreSQL backends |
| ---: | --- | ---: | ---: | ---: |
| 8 | PHP-FPM + PDO | 19.0 rps | 387.63 ms | 1 |
| 8 | Bootgly + PDO | 19.1 rps | 386.57 ms | 1 |
| 8 | amphp + PDO | 19.1 rps | 387.54 ms | 1 |
| 8 | amphp + Kinetis | **152.5 rps** | **52.22 ms** | 8 |
| 8 | Hibla HTTP/PostgreSQL | **152.3 rps** | **52.35 ms** | 8 |
| 32 | PHP-FPM + PDO | 19.2 rps | 1,297.07 ms | 1 |
| 32 | Bootgly + PDO | 19.1 rps | 1,303.63 ms | 1 |
| 32 | amphp + PDO | 19.1 rps | 1,303.01 ms | 1 |
| 32 | amphp + Kinetis | **610.3 rps** | **52.15 ms** | 32 |
| 32 | Hibla HTTP/PostgreSQL | **604.2 rps** | **52.24 ms** | 32 |

This is the central transfer result. Bootgly's evented server does not create
application concurrency while the request performs blocking PDO/PostgreSQL
work. Fiber-native nonblocking PostgreSQL clients do overlap the same wait,
but the retained backend counts show the cost mechanism explicitly: the gain
is database fan-out, not free capacity. At concurrency 32 both independent
asynchronous implementations remain near the ideal 32 × 20 rps ceiling for a
50 ms wait. Server CPU is about 15.5% (Kinetis) and 20.4% (Hibla) of one core
and PostgreSQL about 17.2%/14.9% in those cells, so the 32-connection pool
width rather than CPU is the immediate cap in this experiment.

### Fast indexed reads: overlap helps until the PHP worker saturates

The read workload is one small primary-key lookup. Blocking runtimes do not
scale meaningfully with client concurrency because one worker still executes
one database round trip at a time. Asynchronous runtimes overlap those round
trips, but by concurrency 32 their single PHP worker is approximately 96% of
one core:

| concurrency | runtime | throughput | mean latency | server CPU | PostgreSQL CPU | backends |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 8 | Bootgly + PDO | 2,189.8 rps | 3.60 ms | 25.7% | 31.8% | 1 |
| 8 | amphp + PDO | 2,400.0 rps | 3.28 ms | 40.3% | 33.5% | 1 |
| 8 | amphp + Kinetis | **6,671.7 rps** | **1.16 ms** | 95.8% | 70.0% | 8 |
| 8 | Hibla HTTP/PostgreSQL | **5,795.5 rps** | **1.35 ms** | 97.2% | 38.1% | 8 |
| 32 | Bootgly + PDO | 2,478.0 rps | 12.79 ms | 25.9% | 32.0% | 1 |
| 32 | amphp + PDO | 2,696.3 rps | 11.76 ms | 40.4% | 32.3% | 1 |
| 32 | amphp + Kinetis | **7,502.0 rps** | **4.22 ms** | 96.7% | 72.7% | 32 |
| 32 | Hibla HTTP/PostgreSQL | **6,597.1 rps** | **4.80 ms** | 95.9% | 44.4% | 32 |

The c32 asynchronous gain is therefore real but bounded: about 2.66–3.03× the
Bootgly+PDO throughput with about 2.67–3.03× lower mean latency, not the 32×
scaling seen in the controlled wait. The database-cost difference between
Kinetis and Hibla is implementation evidence, not a driver ranking: Hibla's
default prepared-statement cache is enabled as shipped, while Kinetis uses its
own libpq extended-query path. Fast SQL is CPU- and protocol-sensitive; it must
not be interpreted as if it were the clean wait mechanism.

### Transactional writes: throughput rises by spending otherwise idle CPU

Each write executes exactly two business inserts inside one transaction.
Blocking throughput remains below about 1,020 rps at all client concurrencies
in the one-worker topology. At concurrency 32, asynchronous implementations
reach roughly 2.8–3.5× the Bootgly+PDO throughput, with wide repetition
spreads in some cells:

| concurrency | runtime | throughput median (range) | mean latency | server CPU | PostgreSQL CPU | backends |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 8 | Bootgly + PDO | 923.4 rps (863.5–923.6) | 8.59 ms | 17.1% | 35.5% | 1 |
| 8 | amphp + PDO | 969.1 rps (863.2–1,023.9) | 8.18 ms | 23.0% | 36.3% | 1 |
| 8 | amphp + Kinetis | **2,825.0 rps (2,583.5–2,825.6)** | **2.78 ms** | 89.9% | 92.9% | 8 |
| 8 | Hibla HTTP/PostgreSQL | **2,223.6 rps (1,942.2–2,316.7)** | **3.55 ms** | 94.6% | 62.9% | 8 |
| 32 | Bootgly + PDO | 1,016.7 rps (691.5–1,074.5) | 31.13 ms | 18.2% | 36.8% | 1 |
| 32 | amphp + PDO | 977.4 rps (933.6–996.1) | 32.32 ms | 23.5% | 35.2% | 1 |
| 32 | amphp + Kinetis | **3,602.1 rps (2,385.0–3,661.9)** | **8.81 ms** | 95.2% | 115.8% | 32 |
| 32 | Hibla HTTP/PostgreSQL | **2,823.7 rps (1,871.2–3,001.5)** | **11.25 ms** | 95.9% | 80.0% | 32 |

The important economic reading is not the largest throughput number. In these
cells the single asynchronous PHP worker is already near saturation, and
PostgreSQL consumes about 0.80–1.16 core-equivalents of CPU across its
backends. Nonblocking I/O converts idle waiting into useful parallel work; it
does not remove the CPU cost of parsing requests, managing Fibers/pools or
executing writes in PostgreSQL. Kinetis is faster than Hibla in the write
medians while Hibla uses less measured PostgreSQL CPU, so the write workload
is implementation-sensitive evidence rather than a framework ranking.

### Static control: a no-database benchmark answers the wrong question

The static control never opens a database connection. At concurrency 32,
median throughput is 44,549.2 rps for Bootgly+PDO, 23,126.6 rps for Hibla,
16,069.9 rps for amphp+PDO, 14,592.5 rps for PHP-FPM+PDO and 14,306.7 rps for
amphp+Kinetis. Bootgly's single worker is about 95.7% of one core in that
cell. These are useful serving-layer controls, but they are precisely the kind
of result that must not be extrapolated to database-backed sites: the same
Bootgly+PDO runtime remains at 19.1 rps in the c32 controlled wait because the
PDO call serializes the worker.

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
