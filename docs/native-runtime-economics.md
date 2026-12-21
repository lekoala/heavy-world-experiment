# Native runtime economics

**Phase F — same-application runtime economics.** Is the small native `Io\Poll` Kaly server economically interesting compared with Bootgly, Hibla and a small PHP-FPM worker pool?

Short answer: **yes as a measured cost floor for a minimal internal adapter, no as a database-concurrency mechanism.** With the same Kaly application and blocking PDO everywhere, the native prototype has the lowest measured PHP CPU and memory cost on static and fast-read traffic. That advantage is real but narrow: the prototype does much less protocol and production hardening than Bootgly or Hibla. Under a 50 ms PostgreSQL wait it provides no economic advantage at all — one blocking executor remains capped at about 19 requests/s, exactly like one Bootgly worker or one Hibla process. Database waiting must be overlapped by workers/processes or by a Fiber-native database driver; an evented HTTP socket loop alone does not do it.

## Three durable conclusions

1. **Native I/O reduces serving overhead, not blocking application time.** The native loop lowers HTTP serving cost, but a synchronous PDO call still occupies the application executor until PostgreSQL answers.
2. **Concurrency is paid for somewhere: workers, processes, database connections or suspension machinery.** In this matrix the payment is explicit as extra Bootgly/PHP-FPM workers, their memory and process ownership, and one PostgreSQL backend per blocking worker; Fiber suspension is a different payment measured in phases D/E, not a free alternative.
3. **The cheapest HTTP adapter is not necessarily the cheapest production server.** The native file omits hardening that Bootgly, Hibla, nginx or a reverse proxy may already provide; adding that missing contract honestly can erase part or all of the measured serving overhead advantage.

## Experimental design

The comparison is deliberately small:

- identical Kaly 0.21.0 application in every runtime; no upstream Kaly, kaly-di or kaly-db modification;
- ordinary blocking PDO in every runtime, including Hibla — Hibla PostgreSQL is intentionally outside this matrix;
- one closed-loop concurrency point, 8, with three rotated repetitions and two-second measured windows;
- fresh server container per sample, 0.35 s warmup, fixture reset outside the measured window;
- serving container constrained to one CPU; PostgreSQL 18.7 in a separate container on the same host;
- PHP 8.6.1, CLI OPcache enabled, JIT disabled, `zend.assertions=-1`;
- exact response validation for every request and exact process/database-backend architecture checks;
- 45/45 correct samples.

| shape | meaning |
| --- | --- |
| native `Io\Poll` 1p + PDO | experiment-local persistent adapter, one PHP process |
| Bootgly 1w + PDO | Bootgly master plus one worker |
| Bootgly 4w + PDO | Bootgly master plus four workers |
| Hibla 1p + PDO | Hibla HTTP server, one process, blocking PDO |
| PHP-FPM 4w + PDO | nginx plus four PHP-FPM workers |

The workloads are `static` (no database), `read` (one indexed product lookup) and `wait` (the same lookup plus `pg_sleep(50 ms)`). The native adapter uses `TCP_NODELAY`; the constrained send buffer used by the backpressure smoke is optional and was **not** used in this benchmark.

Source: [`benchmarks/results/native-runtime-economics-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/native-runtime-economics-php86.json). Figures are medians of three repetitions. PHP CPU milliseconds/request divide measured serving-container CPU by successful responses. Memory is cgroup peak memory, not a sum of process RSS values.

## Static control

| shape | throughput median (range) | mean latency | p95 latency | PHP CPU ms/request | cgroup peak memory | processes | backends |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| native `Io\Poll` 1p + PDO | 19398.3 rps (17271.7–19643.0) | 0.39 ms | 0.70 ms | 0.050 | 17.2 MiB | 1 | 0 |
| Bootgly 1w + PDO | 13208.9 rps (11747.1–14081.8) | 0.58 ms | 0.91 ms | 0.074 | 28.0 MiB | 2 | 0 |
| Bootgly 4w + PDO | 6748.5 rps (4535.2–6912.9) | 1.15 ms | 1.35 ms | 0.147 | 44.1 MiB | 5 | 0 |
| Hibla 1p + PDO | 6509.7 rps (4577.8–7370.8) | 1.19 ms | 1.65 ms | 0.150 | 20.9 MiB | 1 | 0 |
| PHP-FPM 4w + PDO | 627.9 rps (627.5–654.0) | 12.63 ms | 78.80 ms | 1.540 | 27.7 MiB | 8 | 0 |

The static control shows the size of the persistent-minimal-serving advantage: the native adapter serves the most requests with the least CPU and memory. It also shows why this is not a production conclusion. The native file implements only simple HTTP/1.1 parsing, content-length bodies, keep-alive, simple pipelining and output buffering. It does not implement chunked transfer, streaming bodies, TLS, HTTP/2/3 or a robust timeout/slow-client policy. The lower cost is therefore partly a smaller feature contract.

Bootgly 4 workers is slower than Bootgly 1 worker in this CPU-bound static cell. That is not a defect: under a one-core quota there is no idle CPU to reclaim, so extra workers mostly add scheduling and memory ownership.

## Fast indexed read

| shape | throughput median (range) | mean latency | p95 latency | PHP CPU ms/request | PostgreSQL CPU ms/request | cgroup peak memory | processes | backends |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| native `Io\Poll` 1p + PDO | 1540.8 rps (1469.9–1773.8) | 5.12 ms | 10.82 ms | 0.218 | 0.208 | 17.3 MiB | 1 | 1 |
| Bootgly 1w + PDO | 1389.4 rps (1373.9–1583.2) | 5.70 ms | 10.52 ms | 0.233 | 0.198 | 28.5 MiB | 2 | 1 |
| Bootgly 4w + PDO | 3596.2 rps (3197.2–3666.0) | 2.18 ms | 3.63 ms | 0.276 | 0.199 | 45.5 MiB | 5 | 4 |
| Hibla 1p + PDO | 1730.6 rps (1418.8–1897.3) | 4.56 ms | 7.39 ms | 0.265 | 0.159 | 21.0 MiB | 1 | 1 |
| PHP-FPM 4w + PDO | 549.3 rps (357.1–565.5) | 14.41 ms | 73.47 ms | 1.813 | 0.433 | 28.6 MiB | 8 | 4 |

Fast SQL already changes the economic answer. One native or Hibla process is efficient, but four Bootgly workers overlap database round trips and reach the highest throughput in this small matrix. Their cost is visible in memory and process ownership: 45.5 MiB and five processes instead of 17.3 MiB and one process for the native adapter.

Native and Hibla single-process throughput ranges overlap substantially. Treat the native adapter's CPU/memory advantage as more robust than its exact read-throughput ranking.

## Controlled PostgreSQL wait

| shape | throughput median (range) | mean latency | p95 latency | PHP CPU ms/request | PostgreSQL CPU ms/request | cgroup peak memory | processes | backends |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| native `Io\Poll` 1p + PDO | 19.0 rps (19.0–19.0) | 388.18 ms | 733.44 ms | 0.534 | 4.203 | 14.1 MiB | 1 | 1 |
| Bootgly 1w + PDO | 18.9 rps (18.7–19.0) | 390.11 ms | 437.32 ms | 0.677 | 3.369 | 25.4 MiB | 2 | 1 |
| Bootgly 4w + PDO | 55.0 rps (54.9–72.3) | 137.84 ms | 210.31 ms | 0.643 | 1.455 | 32.6 MiB | 5 | 4 |
| Hibla 1p + PDO | 18.9 rps (18.9–18.9) | 402.84 ms | 592.83 ms | 0.842 | 4.440 | 17.6 MiB | 1 | 1 |
| PHP-FPM 4w + PDO | 74.1 rps (74.0–74.1) | 106.25 ms | 110.77 ms | 2.226 | 1.427 | 28.7 MiB | 8 | 4 |

This is the decisive boundary. All one-executor blocking runtimes sit at the same approximately 19 rps ceiling because one PDO call occupies the only application executor for about 50 ms. Their event loops are mostly idle rather than useful: the native server consumed only about 1% of one CPU in total during these wait windows, but that idle capacity cannot be used by the blocked request.

Four workers change the shape because four PDO calls can wait simultaneously. PHP-FPM 4w reaches a consistent 74.1 rps but pays 2.226 PHP CPU ms/request because every request still reconstructs the application. Bootgly 4w reaches 55.0 rps median at much lower CPU cost, with a wide 54.9–72.3 rps range. Bootgly uses one `SO_REUSEPORT` listener per worker. One of the two lower-throughput repetitions ended with only three PostgreSQL backends instead of four, while the fast repetition retained four; with only eight long-lived keep-alive clients, uneven connection distribution is therefore a plausible explanation of the range. The other lower-throughput repetition retained four backends and the artifact does not attribute connections per worker, so this remains an inference rather than a verified cause.

PostgreSQL CPU/request in the wait table is denominator-sensitive evidence, not marginal query cost: `pg_sleep` mostly waits, while background PostgreSQL work is divided by only a few dozen successful responses. The important wait evidence is throughput, latency, backend count and serving-container CPU.

## Deployment interpretation

1. **The native prototype is a useful lower-bound measurement, not a Bootgly/Hibla replacement.** It demonstrates that a small internal adapter can serve the same application at 0.050–0.218 PHP CPU ms/request and about 17 MiB in these simple cells. It does not price the production hardening it omits.
2. **Do not use one blocking event-loop process for database waits.** Native, Bootgly 1w and Hibla 1p all cap at about 19 rps in the controlled wait. This is application-executor serialization, not a socket-poller limitation.
3. **Blocking PDO concurrency is bought in workers/processes.** Bootgly 4w and PHP-FPM 4w overlap the 50 ms wait. Bootgly has much lower serving CPU because it boots Kaly once per worker; PHP-FPM remains operationally conventional and reaches the consistent upper range here, but pays repeated application reconstruction.
4. **Extra workers do not help CPU-bound static traffic under a fixed one-core budget.** Bootgly 4w is slower and larger than Bootgly 1w on static traffic. Worker fan-out pays when requests release or wait on external resources.
5. **Hibla+PDO should not be judged as Hibla's main value proposition.** In this matrix it deliberately uses blocking PDO, so it cannot fan out Fibers. The phase-D/E evidence for Hibla PostgreSQL is the relevant comparison when a nonblocking driver is acceptable.
6. **A native multi-process deployment is still unmeasured.** Running several independent native processes behind a reverse proxy might reproduce worker fan-out, but supervision, port/connection distribution, graceful reloads, memory ownership and failure behavior are outside this artifact.

## Boundaries

- One concurrency point (8), three repetitions, two-second windows and loopback closed-loop clients. This is a short economic probe, not a capacity model.
- The Bootgly/Kaly adapter is experiment-local. It boots the same application once per worker and uses blocking PDO, but it is not an official Bootgly integration.
- The native server is still a prototype: no chunked transfer, streaming bodies, robust timeout policy, TLS, HTTP/2/3 or public-edge behavior.
- All runtimes use blocking PDO. No conclusion is made here about Hibla PostgreSQL, Kinetis or Fiber scheduling.
- PostgreSQL is colocated on the same host and not CPU-capped; remote network behavior and database saturation are outside the matrix.
- The matrix does not kill workers, restart PostgreSQL, exhaust connections, test slow clients or measure long-running memory fragmentation.

## Reproduce

```bash
docker compose up -d --wait postgres
make bench-native-runtime-economics
php tests/assert-real-site-concurrency.php benchmarks/results/native-runtime-economics-php86.json
```

The CI-sized gate is `make bench-native-runtime-economics-ci`.
