# Database concurrency on a real workload

*What changes when the question is no longer “can asynchronous PHP win a benchmark?” but “which deployment shape should a developer choose?”*

## The practical answer first

Phase D2 does not produce a universal winner. It produces a narrower, more useful deployment rule:

| deployment situation | evidence-based choice |
| --- | --- |
| Ordinary CRUD traffic, mostly fast SQL, moderate concurrency | Do not adopt asynchronous database access only because a controlled-wait benchmark is spectacular. PHP-FPM + PDO remains a valid simple baseline, although it was not the cheapest serving mechanism in this topology. |
| A persistent/evented PHP server that still uses PDO | Treat workers as the unit of database concurrency. Bootgly + PDO was competitive only because it ran multiple workers; a single blocking event-loop process is not a deployment shape for concurrent database traffic. |
| Requests spend substantial time waiting for PostgreSQL and the database has headroom | A Fiber-native nonblocking PostgreSQL driver is the strongest measured mechanism for memory/process-efficient fan-out. It reduces PHP process count for a given database fan-out, but the pool width becomes a database capacity control and fast mixed SQL compresses the throughput advantage. |
| Equal database fan-out can instead be bought with many blocking workers | Possible, but not free: 32 PDO workers approached or exceeded the throughput of the asynchronous pool arms depending on the cell, while retaining much more PHP memory and process ownership. Measure whether that memory/process cost is preferable to driver complexity. |
| Production adoption today | Treat the pinned Hibla beta packages as mechanism evidence, not a maturity endorsement. Kinetis is the independent implementation evidence here, not a sponsored winner. Evaluate failure handling, observability and ecosystem fit before adopting either. |

The most important operational equation is simple:

\[ \text{maximum PostgreSQL backends} \simeq \text{PHP replicas} \times \text{workers or pool width per replica} \]

For blocking PDO, each worker can hold one concurrent database operation. For a Fiber-native pool, one PHP process can hold many. In both cases the database pays for the fan-out.

## What was measured

This phase uses the same minimal HTTP/database implementations as phase D1, but replaces isolated route types with a mixed application-shaped workload:

| request type | share | database work |
| --- | ---: | --- |
| indexed product read | 60% | one primary-key lookup |
| catalog page | 20% | indexed category scan returning 20 products |
| reporting query | 10% | grouped aggregate over the 10,000-product catalog |
| checkout | 10% | transaction reading 2 products, inserting one order, inserting two lines and updating two stock rows |

Endpoint order uses a coprime permutation of each 100-request cycle, preserving exact cycle totals without grouping checkouts after a long read-heavy prefix that slower runtimes would under-sample. Checkout product selection is intentionally decoupled from that endpoint order: each lane uses an independent lane-offset checkout ordinal, so stock-write locality is not an artifact of endpoint scheduling. Measured per-sample endpoint counts and distinct stock rows touched are recorded in the artifact.

A checkout executes five business SQL statements plus transaction control. The exact response contract validates every row returned to the client. External database validation then checks order references, users, organizations, totals, timestamps, line cardinality, line contents and the exact stock decrement. This is stronger than counting HTTP 200 responses.

The deployment comparison uses a one-CPU Docker quota for the measured PHP serving container:

| shape | PHP topology | maximum database fan-out |
| --- | --- | ---: |
| PHP-FPM 4 workers + PDO | nginx + 4 PHP-FPM workers | 4 |
| Bootgly 4 workers + PDO | 4 persistent workers | 4 |
| PHP-FPM 32 workers + PDO | nginx + 32 PHP-FPM workers | 32 |
| Bootgly 32 workers + PDO | 32 persistent workers | 32 |
| amphp + PDO | one process | 1 |
| amphp + Kinetis | one process | 32-connection pool |
| Hibla HTTP/PostgreSQL | one process | 32-connection pool |

The 32-worker arms answer the practical PDO alternative explicitly: if asynchronous PostgreSQL obtains concurrency by opening 32 backends, can the same fan-out be bought by adding traditional workers instead? Yes mechanically — but the memory/process bill is part of the answer.

PostgreSQL is shared and separately measured; it is not capped to one CPU. CPU percentages for PostgreSQL can therefore exceed 100% of one core. PHP CPU cost includes nginx for the PHP-FPM shapes because nginx is part of that serving mechanism. Client CPU is monitored but not included in server cost.


## Measured results

Source: `benchmarks/results/real-workload-transfer-php86.json`; 63/63 correct samples. Figures are medians of three rotated repetitions. CPU milliseconds/request are the sum of measured CPU work divided by successful responses; the total column sums PHP-serving and PostgreSQL work but excludes the load client, kernel network work and unrelated host capacity. It is a cost-attribution metric, not a cloud bill.

| concurrency | deployment shape | throughput median (range) | mean latency | p95 latency | PHP CPU ms/request | PostgreSQL CPU ms/request | total CPU ms/request | backends |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | PHP-FPM 4w + PDO | 3240.0 rps (3154.3–3284.0) | 2.42 ms | 3.99 ms | 0.307 | 0.404 | 0.711 | 4 |
| 8 | Bootgly 4w + PDO | 4377.9 rps (3777.4–4576.6) | 1.78 ms | 4.07 ms | 0.164 | 0.351 | 0.514 | 4 |
| 8 | PHP-FPM 32w + PDO | 3068.3 rps (3067.8–3196.1) | 2.54 ms | 4.81 ms | 0.324 | 0.427 | 0.751 | 32 |
| 8 | Bootgly 32w + PDO | 5484.3 rps (5342.6–5502.7) | 1.41 ms | 3.69 ms | 0.172 | 0.339 | 0.511 | 13 |
| 8 | amphp 1p + PDO | 1361.5 rps (1349.9–1409.5) | 5.80 ms | 12.01 ms | 0.194 | 0.321 | 0.516 | 1 |
| 8 | amphp 1p + Kinetis | 5445.4 rps (5052.8–5577.4) | 1.42 ms | 4.00 ms | 0.171 | 0.279 | 0.450 | 8 |
| 8 | Hibla 1p + PostgreSQL | 4801.5 rps (4217.9–4806.9) | 1.62 ms | 4.44 ms | 0.197 | 0.226 | 0.423 | 8 |
| 32 | PHP-FPM 4w + PDO | 3215.3 rps (3209.8–3293.7) | 9.86 ms | 27.29 ms | 0.310 | 0.407 | 0.718 | 4 |
| 32 | Bootgly 4w + PDO | 5126.4 rps (5123.8–5176.8) | 6.17 ms | 10.90 ms | 0.142 | 0.323 | 0.465 | 4 |
| 32 | PHP-FPM 32w + PDO | 3437.9 rps (2513.6–3464.4) | 9.16 ms | 50.42 ms | 0.293 | 0.406 | 0.694 | 32 |
| 32 | Bootgly 32w + PDO | 5451.5 rps (5310.4–5784.0) | 5.76 ms | 22.44 ms | 0.180 | 0.350 | 0.530 | 29 |
| 32 | amphp 1p + PDO | 1383.4 rps (1353.3–1450.9) | 22.94 ms | 32.69 ms | 0.180 | 0.315 | 0.495 | 1 |
| 32 | amphp 1p + Kinetis | 5126.1 rps (3546.7–5976.6) | 6.17 ms | 18.62 ms | 0.184 | 0.326 | 0.511 | 32 |
| 32 | Hibla 1p + PostgreSQL | 5343.1 rps (4286.6–5555.0) | 5.93 ms | 16.61 ms | 0.180 | 0.234 | 0.408 | 32 |
| 64 | PHP-FPM 4w + PDO | 3237.5 rps (3151.5–3316.0) | 19.55 ms | 38.92 ms | 0.309 | 0.408 | 0.717 | 4 |
| 64 | Bootgly 4w + PDO | 4850.4 rps (4734.3–5190.9) | 13.06 ms | 20.48 ms | 0.147 | 0.340 | 0.487 | 4 |
| 64 | PHP-FPM 32w + PDO | 3565.0 rps (3524.8–3620.7) | 17.73 ms | 58.66 ms | 0.275 | 0.390 | 0.667 | 32 |
| 64 | Bootgly 32w + PDO | 5965.7 rps (4042.7–6012.4) | 10.58 ms | 38.21 ms | 0.167 | 0.345 | 0.513 | 32 |
| 64 | amphp 1p + PDO | 1521.5 rps (1447.0–1577.3) | 41.46 ms | 54.34 ms | 0.178 | 0.321 | 0.499 | 1 |
| 64 | amphp 1p + Kinetis | 6140.4 rps (6095.4–6259.6) | 10.31 ms | 26.61 ms | 0.152 | 0.281 | 0.434 | 32 |
| 64 | Hibla 1p + PostgreSQL | 5713.7 rps (5615.6–5788.2) | 11.10 ms | 30.30 ms | 0.165 | 0.233 | 0.398 | 32 |

Peak memory and process ownership at concurrency 64 make the traditional fan-out bill explicit:

| shape | cgroup peak memory | process count |
| --- | ---: | ---: |
| PHP-FPM 4w + PDO | 25.4 MiB | 8 |
| Bootgly 4w + PDO | 29.4 MiB | 5 |
| PHP-FPM 32w + PDO | 59.1 MiB | 36 |
| Bootgly 32w + PDO | 89.9 MiB | 33 |
| amphp 1p + PDO | 18.3 MiB | 1 |
| amphp 1p + Kinetis | 20.9 MiB | 1 |
| Hibla 1p + PostgreSQL | 23.5 MiB | 1 |

### What changed relative to the controlled-wait probe

The realistic mix still compresses the phase-D1 effect, but after balancing endpoint prefixes and decoupling stock-write locality the separation is clearly visible. At concurrency 64, Kinetis reaches 1.27× and Hibla 1.18× the Bootgly 4-worker throughput, with lower total CPU cost per successful request (0.434/0.398 versus 0.487 ms). Hibla has the lowest median total CPU cost in every concurrency row. This is strong evidence that Fiber-native PostgreSQL can overlap database work in a mixed workload; it is still not an unconditional driver ranking.

The c32 row is less clean: Kinetis has a wide 3,546.7–5,976.6 rps repetition range and its median ties the Bootgly 4-worker baseline, while Hibla reaches 1.04×. At c64 the Kinetis range is tight and the separation is clear. Those differences are exactly why the table retains ranges rather than converting medians into marketing points.

Blocking workers remain highly competitive on throughput. Bootgly 4w + PDO reaches 4,850.4 rps at concurrency 64 with only four database backends and a 20.48 ms p95. Bootgly 32w + PDO reaches 5,965.7 rps in the same cell — close to Kinetis and above Hibla — but pays 89.9 MiB peak memory and 33 processes. The same fan-out can therefore be bought traditionally; the bill is memory/process ownership rather than driver complexity.

PHP-FPM shows only modest worker scaling in this topology. Moving from 4 to 32 workers raises c32/c64 throughput by roughly 7–10%, far below the 8× worker increase, while memory rises from 23–25 MiB to 56–59 MiB and tail latency worsens sharply. At c8 the 32-worker arm is slightly slower. PHP-FPM/nginx serving CPU is already near the one-core quota; extra database fan-out cannot compensate proportionally for that serving bottleneck.

Checkout stock updates are deliberately dispersed: in all 63 samples, the number of distinct product rows touched exactly equals two per successful checkout. This removes artificial stock-row clustering from the measurement, but it also means the workload is not evidence about hot-row lock contention. The separate coordination-tax experiment is the relevant evidence for that axis.


Wide repetition ranges remain visible because this is a real contended workload rather than a single-statement microbenchmark. The medians are useful, but the ranges are part of the evidence: do not convert small differences into a framework ranking. In particular, Bootgly 32w+PDO ranges from 4,042.7 to 6,012.4 rps at c64; its 5,965.7 rps median is competitive evidence, not proof of stable throughput under repetition.

## The shared-nothing trade-off

The most useful architectural comparison is not Kinetis against PHP-FPM. It is Bootgly with only four blocking workers against the Fiber-native pool:

| c64 shape | throughput | p95 latency | PostgreSQL backends | cgroup peak / process count | total CPU ms/request |
| --- | ---: | ---: | ---: | ---: | ---: |
| Bootgly 4w + PDO | 4,850.4 rps | 20.48 ms | 4 | 29.4 MiB / 5 | 0.487 |
| amphp 1p + Kinetis | 6,140.4 rps | 26.61 ms | 32 | 20.9 MiB / 1 | 0.434 |
| Hibla 1p + PostgreSQL | 5,713.7 rps | 30.30 ms | 32 | 23.5 MiB / 1 | 0.398 |

Bootgly 4w reaches about 79% of Kinetis throughput with eight times fewer PostgreSQL backends and a better p95 in this cell. Kinetis and Hibla still complete more work with lower median total CPU cost and a single PHP process. Neither observation is a winner declaration; together they make the real trade-off explicit.

PHP's shared-nothing request lifecycle is not merely a historical limitation. Its repeated initialization and process ownership are also the recurring price of a strong temporal-isolation guarantee: ordinary application state is naturally discarded at the end of the request. A persistent runtime reduces that recurring cost, but must replace the discarded guarantee with explicit request context, dependency lifecycle audit, reset/retirement behavior and worker supervision. A Fiber runtime adds another obligation: interleaved work must not corrupt shared state. Phase D2 measures execution cost, not the full production cost of maintaining those replacement guarantees.

Three runtime decisions are independent and should not be collapsed into “sync versus async”:

1. **Application-state lifetime** — rebuild per request or preserve workers across requests.
2. **I/O suspension** — occupy the worker during database/API waits or suspend a Fiber and resume it later.
3. **In-process request concurrency** — execute one request per PHP context or interleave several in the same process.

A shared-nothing request could still use asynchronous fan-out inside that request — for example, concurrent independent API calls — without adopting a persistent multi-request server. Heavy World has not measured that composition here; it is an architectural implication to test, not a result of this artifact.

The public conclusion is therefore narrower and more durable than a driver ranking:

> **The value of asynchronous PHP is not that it makes database work faster. It allows more independent database work to proceed without multiplying PHP processes — and it has that value only while PostgreSQL actually has capacity to execute the additional work.**

## Reliability: what is and is not proven

All 63/63 samples were correct in the final artifact. That means:

- every completed response had the exact expected workload, sequence and business payload;
- there were no transport errors, invalid responses, application-error bodies or non-200 statuses;
- every successful checkout was externally reflected as exactly one order, exactly two correct lines and exactly three units of stock decrement;
- runtime architectures and database backend bounds matched their declared topology.

This is meaningful correctness-under-concurrency evidence. It is not chaos engineering: the experiment did not kill workers, restart PostgreSQL, drop TCP connections, exhaust the asynchronous pool with hostile queries, test deployments across nodes or measure long-running memory fragmentation. Reliability claims must stay inside that boundary.

## How to read the economics

The single blocking amphp + PDO process is the negative control. Its throughput is low and its tail latency rises sharply with concurrency even though its CPU cost per completed request can look attractive: the worker is often waiting, not computing. That is exactly why cost per request and latency must be read together.

Bootgly + PDO shows the opposite side of the phase-D1 result. An event loop does not make one blocking PDO worker concurrent, but a persistent server with several blocking workers can be an efficient real deployment. In other words, the event loop is not a substitute for database fan-out; it can still reduce serving overhead once fan-out exists.

The 32-worker PDO arms isolate the traditional scaling answer. They can supply the same nominal database fan-out as a 32-connection pool, but the bill appears as process count and memory. The Fiber-native arms supply that fan-out from one PHP process. This is the concrete trade-off developers must price in their own environment:

- blocking workers are operationally familiar and isolate failures naturally;
- each blocking worker is at most one concurrent SQL operation;
- asynchronous pools reduce PHP process/memory ownership for the same fan-out;
- the pool does not create free database capacity, it concentrates demand into PostgreSQL;
- fast SQL and CPU-bound work compress the advantage seen in controlled `pg_sleep` probes.

## Deployment guidance

1. **Start with the database budget, not the framework.** Decide how many concurrent PostgreSQL backends the service may consume. Then choose whether that budget is expressed as PHP workers/replicas or as a bounded asynchronous pool.
2. **Do not deploy one blocking event-loop process for concurrent database traffic.** The single-process PDO control is correct but serializes database waits and inflates tail latency.
3. **PHP-FPM + PDO remains the simple default.** It is correct and operationally familiar. In this topology it pays nginx/FPM serving overhead, so it is not automatically the cheapest; that does not justify rewrites by itself.
4. **Persistent workers using PDO must be sized like blocking workers.** If using Bootgly or another persistent server with PDO, worker count is the concurrency mechanism. Measure memory, process supervision and database connection count explicitly.
5. **Use Fiber-native PostgreSQL when waiting dominates and the database can absorb the fan-out.** The phase-D1 controlled wait shows the mechanism clearly; this phase shows that a realistic mixed workload compresses the throughput benefit; the surviving advantage is primarily memory/process-efficient fan-out plus lower cost in some cells.
6. **Cap and monitor the pool.** Track active/idle PostgreSQL backends, pool queueing, p95/p99 latency, PHP CPU milliseconds per successful request and PostgreSQL CPU milliseconds per successful request. Throughput without those costs hides the transfer.
7. **Treat hot-row write contention as a separate ceiling.** This artifact deliberately disperses stock updates; when a popular row serializes transactions, no client-side database driver can remove that database constraint. Use the coordination-tax evidence for that axis.
8. **Do not generalize Hibla beta evidence into production readiness.** The mechanism is independently confirmed, but maturity, failure behavior and maintainability are separate axes.

## The next boundary: a real framework and a native adapter

Phase D2 deliberately removed framework overhead so the database concurrency mechanism stayed attributable. Phase E then put the same workload shape behind a small real Kaly application. The result is consolidated in the [application portability report](application-portability.md): identical framework business code can benefit from Fiber-native PostgreSQL without becoming asynchronous, while static and PHP-FPM controls separate framework dispatch cost from repeated application reconstruction.

Phase F completes the deployment guidance with a minimal native `Io\Poll` adapter in the [native runtime economics report](native-runtime-economics.md). Its conclusions sharpen the rules above: **native I/O reduces serving overhead, not blocking application time; concurrency is paid for somewhere — workers, processes, database connections or suspension machinery; and the cheapest HTTP adapter is not necessarily the cheapest production server.**

## Reproduce

```bash
docker compose up -d --wait postgres
make bench-real-workload-transfer
php tests/assert-real-site-concurrency.php benchmarks/results/real-workload-transfer-php86.json
```

The CI-sized gate is `make bench-real-workload-transfer-ci`. Raw evidence is [`benchmarks/results/real-workload-transfer-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/real-workload-transfer-php86.json), with pinned PHP/PostgreSQL/dependency revisions inside the artifact.

## Boundaries

- One CPU is a controlled small-container budget, not a universal production size.
- PostgreSQL is colocated on the same host and measured separately; remote network/TLS behavior is outside this phase.
- The workload is realistic in shape but deliberately compact: no authentication, template rendering, sessions, cache, queue, ORM or framework router is included.
- Closed-loop cooperating clients measure sustainable completed work and queueing latency, not open-loop Internet bursts.
- Four workers is a small-deployment reference point, not a claim that 4 is the correct PHP-FPM worker count for every service. The 32-worker arms are fan-out controls, not recommendations to run 32 workers per CPU.
- Hibla's beta maturity and asynchronous driver failure semantics require separate operational evaluation.
