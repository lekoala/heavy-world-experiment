# Database concurrency on a real workload

*What changes when the question is no longer “can asynchronous PHP win a benchmark?” but “which deployment shape should a developer choose?”*

## The practical answer first

Phase D2 does not produce a universal winner. It produces a narrower, more useful deployment rule:

| deployment situation | evidence-based choice |
| --- | --- |
| Ordinary CRUD traffic, mostly fast SQL, moderate concurrency | Do not adopt asynchronous database access only because a controlled-wait benchmark is spectacular. PHP-FPM + PDO remains a valid simple baseline, although it was not the cheapest serving mechanism in this topology. |
| A persistent/evented PHP server that still uses PDO | Treat workers as the unit of database concurrency. Bootgly + PDO was competitive only because it ran multiple workers; a single blocking event-loop process is not a deployment shape for concurrent database traffic. |
| Requests spend substantial time waiting for PostgreSQL and the database has headroom | A Fiber-native nonblocking PostgreSQL driver is the strongest measured mechanism. It reduces PHP process count for a given database fan-out, but the pool width becomes a database capacity control. |
| Equal database fan-out can instead be bought with many blocking workers | Possible, but not free: 32 PDO workers reached the same nominal backend fan-out as a 32-connection asynchronous pool while retaining much more PHP memory and process ownership. Measure whether that memory/process cost is preferable to driver complexity. |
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
| 8 | PHP-FPM 4w + PDO | 2801.6 rps (2718.4–2995.1) | 2.79 ms | 5.71 ms | 0.333 | 0.460 | 0.792 | 4 |
| 8 | Bootgly 4w + PDO | 3533.6 rps (3500.5–4261.7) | 2.20 ms | 7.60 ms | 0.174 | 0.380 | 0.554 | 4 |
| 8 | PHP-FPM 32w + PDO | 2877.4 rps (2685.9–2885.5) | 2.71 ms | 6.08 ms | 0.340 | 0.451 | 0.791 | 32 |
| 8 | Bootgly 32w + PDO | 4845.8 rps (4314.9–5112.7) | 1.59 ms | 4.21 ms | 0.192 | 0.382 | 0.574 | 13 |
| 8 | amphp 1p + PDO | 1368.9 rps (751.2–1388.5) | 5.77 ms | 16.10 ms | 0.220 | 0.329 | 0.548 | 1 |
| 8 | amphp 1p + Kinetis | 4171.2 rps (4031.4–4223.4) | 1.86 ms | 4.97 ms | 0.219 | 0.330 | 0.549 | 8 |
| 8 | Hibla 1p + PostgreSQL | 3856.4 rps (3570.2–3938.2) | 2.02 ms | 6.04 ms | 0.240 | 0.268 | 0.508 | 8 |
| 32 | PHP-FPM 4w + PDO | 2841.1 rps (2722.1–3112.4) | 11.17 ms | 34.52 ms | 0.332 | 0.439 | 0.771 | 4 |
| 32 | Bootgly 4w + PDO | 4266.8 rps (4086.7–4372.4) | 7.41 ms | 16.59 ms | 0.164 | 0.394 | 0.558 | 4 |
| 32 | PHP-FPM 32w + PDO | 2896.6 rps (2796.4–3120.8) | 10.87 ms | 52.97 ms | 0.344 | 0.493 | 0.837 | 32 |
| 32 | Bootgly 32w + PDO | 5329.2 rps (4988.7–5398.6) | 5.88 ms | 22.82 ms | 0.183 | 0.377 | 0.560 | 26 |
| 32 | amphp 1p + PDO | 1505.8 rps (1501.2–1519.5) | 20.90 ms | 56.33 ms | 0.190 | 0.316 | 0.501 | 1 |
| 32 | amphp 1p + Kinetis | 4622.9 rps (4193.4–5594.2) | 6.83 ms | 20.92 ms | 0.203 | 0.328 | 0.531 | 32 |
| 32 | Hibla 1p + PostgreSQL | 4654.2 rps (4449.8–5118.3) | 6.80 ms | 20.34 ms | 0.204 | 0.266 | 0.470 | 32 |
| 64 | PHP-FPM 4w + PDO | 2920.1 rps (2627.1–2939.0) | 21.73 ms | 49.77 ms | 0.336 | 0.459 | 0.794 | 4 |
| 64 | Bootgly 4w + PDO | 4047.4 rps (3763.8–4509.2) | 15.61 ms | 34.60 ms | 0.167 | 0.412 | 0.579 | 4 |
| 64 | PHP-FPM 32w + PDO | 2762.3 rps (2750.6–3309.4) | 22.88 ms | 65.37 ms | 0.350 | 0.521 | 0.871 | 32 |
| 64 | Bootgly 32w + PDO | 3729.6 rps (3193.0–5180.9) | 16.88 ms | 48.86 ms | 0.256 | 0.563 | 0.820 | 32 |
| 64 | amphp 1p + PDO | 1491.1 rps (700.7–1515.3) | 41.98 ms | 89.04 ms | 0.190 | 0.323 | 0.513 | 1 |
| 64 | amphp 1p + Kinetis | 4764.1 rps (4696.6–4992.6) | 13.29 ms | 31.92 ms | 0.197 | 0.350 | 0.551 | 32 |
| 64 | Hibla 1p + PostgreSQL | 5073.9 rps (4952.3–5104.9) | 12.49 ms | 35.14 ms | 0.186 | 0.255 | 0.440 | 32 |

Peak memory and process ownership at concurrency 64 make the traditional fan-out bill explicit:

| shape | cgroup peak memory | process count |
| --- | ---: | ---: |
| PHP-FPM 4w + PDO | 25.8 MiB | 8 |
| Bootgly 4w + PDO | 29.4 MiB | 5 |
| PHP-FPM 32w + PDO | 58.7 MiB | 36 |
| Bootgly 32w + PDO | 89.3 MiB | 33 |
| amphp 1p + PDO | 18.2 MiB | 1 |
| amphp 1p + Kinetis | 20.9 MiB | 1 |
| Hibla 1p + PostgreSQL | 23.5 MiB | 1 |

### What changed relative to the controlled-wait probe

The mixed workload compresses the phase-D1 effect. At concurrency 64, Hibla reaches 1.25× and Kinetis 1.18× the Bootgly 4-worker throughput, with better mean and p95 latency. That is meaningful, but it is not the order-of-magnitude separation seen with a controlled 50 ms database wait. Fast SQL, HTTP parsing, serialization and checkout CPU leave less idle time to reclaim.

Blocking workers remain credible. Bootgly 4w + PDO reaches 4,047.4 rps at concurrency 64 with only four database backends and low PHP CPU per request. Bootgly 32w + PDO is even faster at concurrency 32 (5,329.2 rps), but pays 87.0 MiB peak memory in that cell and degrades to a wide 3,193.0–5,180.9 rps range at concurrency 64. More workers are therefore not a monotonic scaling lever: process ownership and scheduler pressure become part of the cost.

PHP-FPM illustrates the same point in the opposite direction. Moving from 4 to 32 workers does not improve median throughput materially (about 2.8–2.9k rps across the matrix), while memory rises from 23–25 MiB to 56–59 MiB and tail latency worsens at concurrency 64. In this one-CPU topology, PHP-FPM/nginx serving CPU is already near the quota; additional database fan-out cannot compensate for that serving bottleneck.

The Fiber-native arms deliver database fan-out without PHP process multiplication. Kinetis is stable at 4,171.2/4,622.9/4,764.1 rps across concurrency 8/32/64; Hibla reaches 3,856.4/4,654.2/5,073.9 rps and the lowest median total CPU cost per request at concurrency 32/64. This is strong mechanism evidence, not a driver ranking: Hibla's pinned beta implementation uses its shipped statement cache, while Kinetis uses its own PostgreSQL protocol path, and their maturity/operational semantics differ.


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
5. **Use Fiber-native PostgreSQL when waiting dominates and the database can absorb the fan-out.** The phase-D1 controlled wait shows the mechanism clearly; this phase shows that a realistic mixed workload compresses but does not erase the benefit.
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
