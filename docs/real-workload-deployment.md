# Database concurrency on a real workload

*What changes when the question is no longer “can asynchronous PHP win a benchmark?” but “which deployment shape should a developer choose?”*

## The practical answer first

Phase D2 does not produce a universal winner. It produces a narrower, more useful deployment rule:

| deployment situation | evidence-based choice |
| --- | --- |
| Ordinary CRUD traffic, mostly fast SQL, moderate concurrency | Do not adopt asynchronous database access only because a controlled-wait benchmark is spectacular. PHP-FPM + PDO remains a valid simple baseline, although it was not the cheapest serving mechanism in this topology. |
| A persistent/evented PHP server that still uses PDO | Treat workers as the unit of database concurrency. Bootgly + PDO was competitive only because it ran multiple workers; a single blocking event-loop process is not a deployment shape for concurrent database traffic. |
| Requests spend substantial time waiting for PostgreSQL and the database has headroom | A Fiber-native nonblocking PostgreSQL driver is the strongest measured mechanism for memory/process-efficient fan-out. It reduces PHP process count for a given database fan-out, but the pool width becomes a database capacity control and fast mixed SQL compresses the throughput advantage. |
| Equal database fan-out can instead be bought with many blocking workers | Possible, but not free: 32 PDO workers reached or exceeded the throughput of the asynchronous pool arms while retaining much more PHP memory and process ownership. Measure whether that memory/process cost is preferable to driver complexity. |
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

Endpoint order uses a coprime permutation of each 100-request cycle, preserving exact cycle totals without grouping checkouts after a long read-heavy prefix that slower runtimes would under-sample; measured per-sample endpoint counts are recorded in the artifact.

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
| 8 | PHP-FPM 4w + PDO | 2873.8 rps (2860.3–2934.2) | 2.72 ms | 5.26 ms | 0.343 | 0.463 | 0.806 | 4 |
| 8 | Bootgly 4w + PDO | 3447.0 rps (3429.1–3796.1) | 2.26 ms | 5.44 ms | 0.189 | 0.405 | 0.594 | 4 |
| 8 | PHP-FPM 32w + PDO | 2691.1 rps (2536.1–2800.8) | 2.90 ms | 6.86 ms | 0.371 | 0.511 | 0.882 | 32 |
| 8 | Bootgly 32w + PDO | 4607.9 rps (4134.2–4899.3) | 1.68 ms | 4.37 ms | 0.199 | 0.407 | 0.606 | 13 |
| 8 | amphp 1p + PDO | 1250.8 rps (1139.9–1296.9) | 6.31 ms | 12.71 ms | 0.218 | 0.370 | 0.588 | 1 |
| 8 | amphp 1p + Kinetis | 3974.1 rps (2286.1–4193.0) | 1.95 ms | 5.74 ms | 0.236 | 0.364 | 0.600 | 8 |
| 8 | Hibla 1p + PostgreSQL | 3534.3 rps (2013.0–3615.0) | 2.20 ms | 6.50 ms | 0.264 | 0.287 | 0.551 | 8 |
| 32 | PHP-FPM 4w + PDO | 2818.3 rps (2816.6–2847.1) | 11.22 ms | 25.34 ms | 0.351 | 0.484 | 0.835 | 4 |
| 32 | Bootgly 4w + PDO | 3839.4 rps (3578.1–4271.4) | 8.24 ms | 16.56 ms | 0.174 | 0.419 | 0.593 | 4 |
| 32 | PHP-FPM 32w + PDO | 2780.0 rps (2759.1–2823.2) | 11.28 ms | 51.95 ms | 0.352 | 0.508 | 0.860 | 32 |
| 32 | Bootgly 32w + PDO | 4777.9 rps (4725.9–4853.9) | 6.55 ms | 25.52 ms | 0.208 | 0.409 | 0.617 | 27 |
| 32 | amphp 1p + PDO | 1309.1 rps (1280.0–1317.9) | 24.18 ms | 34.71 ms | 0.200 | 0.356 | 0.556 | 1 |
| 32 | amphp 1p + Kinetis | 5007.5 rps (4808.6–5608.0) | 6.32 ms | 19.32 ms | 0.186 | 0.353 | 0.535 | 32 |
| 32 | Hibla 1p + PostgreSQL | 4640.8 rps (4120.8–4662.5) | 6.80 ms | 20.09 ms | 0.204 | 0.279 | 0.478 | 32 |
| 64 | PHP-FPM 4w + PDO | 2945.7 rps (2768.7–3006.4) | 21.46 ms | 37.62 ms | 0.338 | 0.466 | 0.804 | 4 |
| 64 | Bootgly 4w + PDO | 4140.0 rps (3981.2–4212.8) | 15.27 ms | 25.07 ms | 0.168 | 0.408 | 0.575 | 4 |
| 64 | PHP-FPM 32w + PDO | 2960.2 rps (2881.8–3028.8) | 21.34 ms | 61.87 ms | 0.332 | 0.498 | 0.828 | 32 |
| 64 | Bootgly 32w + PDO | 4830.4 rps (4502.2–4935.4) | 12.96 ms | 42.91 ms | 0.203 | 0.436 | 0.639 | 32 |
| 64 | amphp 1p + PDO | 1258.9 rps (1237.8–1300.3) | 49.99 ms | 67.29 ms | 0.209 | 0.379 | 0.581 | 1 |
| 64 | amphp 1p + Kinetis | 4509.9 rps (3691.4–4667.2) | 14.04 ms | 39.39 ms | 0.209 | 0.371 | 0.573 | 32 |
| 64 | Hibla 1p + PostgreSQL | 3994.6 rps (3956.3–4239.1) | 15.84 ms | 44.43 ms | 0.233 | 0.301 | 0.525 | 32 |

Peak memory and process ownership at concurrency 64 make the traditional fan-out bill explicit:

| shape | cgroup peak memory | process count |
| --- | ---: | ---: |
| PHP-FPM 4w + PDO | 25.4 MiB | 8 |
| Bootgly 4w + PDO | 29.3 MiB | 5 |
| PHP-FPM 32w + PDO | 58.7 MiB | 36 |
| Bootgly 32w + PDO | 89.6 MiB | 33 |
| amphp 1p + PDO | 18.1 MiB | 1 |
| amphp 1p + Kinetis | 20.8 MiB | 1 |
| Hibla 1p + PostgreSQL | 23.2 MiB | 1 |

### What changed relative to the controlled-wait probe

The mixed workload compresses the phase-D1 effect even further once endpoint prefixes are balanced. At concurrency 32, Kinetis reaches 1.30× and Hibla 1.21× the Bootgly 4-worker throughput, with lower total CPU cost per successful request. At concurrency 64 those throughput ratios fall to 1.09× and 0.96×; Hibla's range overlaps the blocking 4-worker baseline. This is still evidence that Fiber-native PostgreSQL can overlap database work, but it is not a throughput guarantee for fast mixed SQL.

Blocking workers are highly competitive on throughput. Bootgly 4w + PDO reaches 4,140.0 rps at concurrency 64 with only four database backends, the lowest PHP CPU cost per request and a 25.07 ms p95. Bootgly 32w + PDO leads the c64 throughput table at 4,830.4 rps, but pays 89.6 MiB peak memory and 33 processes. The same fan-out can therefore be bought traditionally; the bill is memory/process ownership rather than driver complexity.

PHP-FPM illustrates why worker count alone is not a scaling lever. Moving from 4 to 32 workers does not improve median throughput materially (about 2.7–3.0k rps across the matrix), while memory rises from 23–25 MiB to 56–59 MiB and tail latency worsens at concurrency 32/64. In this one-CPU topology, PHP-FPM/nginx serving CPU is already near the quota; additional database fan-out cannot compensate for that serving bottleneck.

The Fiber-native arms deliver database fan-out without PHP process multiplication. Kinetis measures 3,974.1/5,007.5/4,509.9 rps across concurrency 8/32/64; Hibla measures 3,534.3/4,640.8/3,994.6 rps and the lowest median total CPU cost per request at concurrency 32/64. Their c8 repetition ranges are wide, so the medians should not be over-read. This is mechanism evidence, not a driver ranking: Hibla's pinned beta implementation uses its shipped statement cache, while Kinetis uses its own PostgreSQL protocol path, and their maturity/operational semantics differ.


Wide repetition ranges remain visible because this is a real contended workload rather than a single-statement microbenchmark. The medians are useful, but the ranges are part of the evidence: do not convert small differences into a framework ranking.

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
7. **Do not generalize Hibla beta evidence into production readiness.** The mechanism is independently confirmed, but maturity, failure behavior and maintainability are separate axes.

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
