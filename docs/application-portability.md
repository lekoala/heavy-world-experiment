# Async Without an Async Framework

**Phase E — application portability.** Can a generalist PHP framework benefit from non-blocking I/O without becoming an asynchronous framework?

Short answer: **yes, mechanically and mostly economically in the measured persistent runtime — but application lifetime and database fan-out matter more than framework branding.** The same Kaly business code ran unchanged in PHP-FPM/PDO, Hibla/PDO and Hibla/Hibla PostgreSQL. No upstream Kaly, kaly-di or kaly-db file was modified. Fiber-native PostgreSQL multiplied mixed-workload throughput inside Kaly, while the framework's own dispatch cost remained visible in the static control.

This is not evidence that every Kaly application is ready for a persistent concurrent runtime. It is evidence that the portability boundary can be small, explicit and measured.

## Experimental design

The workload shape is the phase-D2 mixed workload, held constant:

- 60% indexed product reads;
- 20% catalog pages returning 20 products;
- 10% grouped reports;
- 10% checkout transactions with two order lines and three units of stock decrement across two stock-update statements;
- 10,000 products, closed-loop validating clients, exact business responses and exact external writes;
- PHP serving container constrained to one CPU; PostgreSQL 18.7 in a separate container on the same host;
- PHP 8.6.1, OPcache enabled for CLI servers, JIT disabled, `zend.assertions=-1`;
- three rotated repetitions at concurrency 8, 32 and 64.

Five shapes are compared:

| label | shape | purpose |
| --- | --- | --- |
| E0 | direct Hibla HTTP + Hibla PostgreSQL | no-framework control |
| E1 | Kaly + PHP-FPM 4 workers + PDO | conventional small deployment |
| E2 | Kaly + PHP-FPM 32 workers + PDO | traditional worker fan-out |
| E3 | Kaly + Hibla HTTP + PDO | persistent evented runtime, blocking database driver |
| E4 | Kaly + Hibla HTTP + Hibla PostgreSQL | persistent runtime plus Fiber-native database driver |

The Kaly controller, repository and database contract are identical in E1–E4. Controllers contain no `async()`; repositories contain no promises; business services reference no runtime-specific class. The local database contract is intentionally small: `fetchOne`, `fetchAll`, `execute` and `transactional`. PDO and Hibla adapters implement it in the experiment. This is not yet a proposal for kaly-db.

## Measured results: mixed workload

Source: [`benchmarks/results/kaly-portability-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-php86.json); **45/45 correct samples**. Figures are medians of three rotated repetitions. CPU milliseconds/request divide measured CPU work by successful responses. PostgreSQL CPU is measured on the shared database container; total CPU sums PHP-serving and PostgreSQL work, excluding client, kernel network and unrelated host capacity.

| concurrency | deployment shape | throughput median (range) | mean latency | p95 latency | p99 latency | PHP CPU ms/request | PostgreSQL CPU ms/request | total CPU ms/request | backends | cgroup peak memory | processes |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | E0 direct Hibla + Hibla PG | 3753.2 rps (3255.6–4025.4) | 2.08 ms | 6.13 ms | 9.28 ms | 0.246 | 0.270 | 0.516 | 8 | 16.6 MiB | 1 |
| 8 | E1 Kaly / PHP-FPM 4w / PDO | 553.6 rps (552.3–569.3) | 14.33 ms | 69.91 ms | 73.51 ms | 1.785 | 0.625 | 2.410 | 4 | 29.0 MiB | 8 |
| 8 | E2 Kaly / PHP-FPM 32w / PDO | 532.0 rps (517.2–564.8) | 14.90 ms | 77.26 ms | 82.62 ms | 1.839 | 0.693 | 2.532 | 32 | 69.5 MiB | 36 |
| 8 | E3 Kaly / Hibla HTTP / PDO | 1077.2 rps (1024.4–1148.0) | 7.34 ms | 14.10 ms | 28.28 ms | 0.281 | 0.399 | 0.680 | 1 | 21.2 MiB | 1 |
| 8 | E4 Kaly / Hibla HTTP / Hibla PG | 2812.3 rps (2324.4–2904.8) | 2.78 ms | 7.42 ms | 10.35 ms | 0.341 | 0.290 | 0.631 | 8 | 23.3 MiB | 1 |
| 32 | E0 direct Hibla + Hibla PG | 4974.2 rps (4779.4–5319.2) | 6.35 ms | 18.30 ms | 23.78 ms | 0.191 | 0.267 | 0.458 | 32 | 19.3 MiB | 1 |
| 32 | E1 Kaly / PHP-FPM 4w / PDO | 574.4 rps (569.1–575.1) | 55.27 ms | 88.59 ms | 90.80 ms | 1.760 | 0.614 | 2.377 | 4 | 29.4 MiB | 8 |
| 32 | E2 Kaly / PHP-FPM 32w / PDO | 568.6 rps (567.5–583.3) | 55.86 ms | 99.47 ms | 176.27 ms | 1.700 | 0.640 | 2.340 | 32 | 70.2 MiB | 36 |
| 32 | E3 Kaly / Hibla HTTP / PDO | 1302.4 rps (1276.9–1306.6) | 24.32 ms | 31.88 ms | 35.55 ms | 0.239 | 0.341 | 0.580 | 1 | 21.9 MiB | 1 |
| 32 | E4 Kaly / Hibla HTTP / Hibla PG | 3658.4 rps (3640.0–3835.8) | 8.62 ms | 21.57 ms | 26.84 ms | 0.261 | 0.277 | 0.525 | 32 | 25.5 MiB | 1 |
| 64 | E0 direct Hibla + Hibla PG | 4777.1 rps (4533.3–4931.5) | 13.26 ms | 36.81 ms | 45.73 ms | 0.197 | 0.268 | 0.465 | 32 | 23.4 MiB | 1 |
| 64 | E1 Kaly / PHP-FPM 4w / PDO | 569.5 rps (557.7–610.0) | 110.06 ms | 171.33 ms | 174.48 ms | 1.781 | 0.617 | 2.398 | 4 | 29.7 MiB | 8 |
| 64 | E2 Kaly / PHP-FPM 32w / PDO | 567.9 rps (432.7–593.6) | 111.38 ms | 190.95 ms | 200.05 ms | 1.742 | 0.669 | 2.411 | 32 | 70.6 MiB | 36 |
| 64 | E3 Kaly / Hibla HTTP / PDO | 1269.7 rps (1259.9–1272.1) | 49.89 ms | 62.03 ms | 341.48 ms | 0.240 | 0.345 | 0.585 | 1 | 23.2 MiB | 1 |
| 64 | E4 Kaly / Hibla HTTP / Hibla PG | 3544.8 rps (3339.3–3690.3) | 17.87 ms | 44.96 ms | 56.47 ms | 0.266 | 0.298 | 0.569 | 32 | 28.1 MiB | 1 |

At concurrency 64, E4 reaches **2.79×** the throughput of E3 while using 32 PostgreSQL backends instead of one. That is the phase-D1 mechanism surviving inside a real framework: the PDO worker is often waiting rather than computing, while the Hibla PostgreSQL adapter suspends the Fiber and lets other requests proceed.

Single-backend serialization also appears in the tail: at c64 E3 has a 341.48 ms p99 versus 56.47 ms for E4. This is closed-loop latency under the measured topology, not a universal percentile model, but it is consistent with requests queueing behind one blocking database connection.

E4 also reaches **6.24×** the throughput of the 32-worker PHP-FPM arm at c64, with lower measured total CPU per successful request and much lower process/memory ownership. This comparison intentionally includes application-state lifetime: PHP-FPM rebuilds the framework application for every request, while the Hibla runtime boots it once. It must not be read as a pure framework-dispatch comparison.

The direct-control comparison is deliberately conservative. Median E0 throughput is 1.35× E4 at c64 (4,777.1 versus 3,544.8 rps), while median total CPU cost rises only from 0.465 to 0.569 ms/request. The mixed workload still does not support a universal “Kaly overhead” ratio because endpoint mix and database saturation dominate it. It supports a narrower conclusion: **most of the Fiber/database benefit survives inside Kaly, and the remaining framework cost is small relative to real database work in this workload.**

## Static control: separating dispatch cost from database work

Source: [`benchmarks/results/kaly-portability-static-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-static-php86.json); **45/45 correct samples**. The endpoint performs no database query. Every runtime finishes with exactly zero runtime-client PostgreSQL backends. Tiny nonzero PostgreSQL CPU values are shared-container background noise; the exact zero backend count is the structural evidence that the static path did not use the database.

| concurrency | deployment shape | throughput median (range) | mean latency | p95 latency | p99 latency | PHP CPU ms/request | PostgreSQL CPU ms/request | total CPU ms/request | backends | cgroup peak memory | processes |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | E0 direct Hibla + Hibla PG | 18122.2 rps (17990.0–19281.3) | 0.42 ms | 0.67 ms | 1.03 ms | 0.053 | 0.003 | 0.057 | 0 | 14.5 MiB | 1 |
| 8 | E1 Kaly / PHP-FPM 4w / PDO | 696.9 rps (653.9–701.8) | 11.40 ms | 78.46 ms | 80.20 ms | 1.430 | 0.078 | 1.508 | 0 | 27.8 MiB | 8 |
| 8 | E2 Kaly / PHP-FPM 32w / PDO | 643.0 rps (607.9–676.7) | 12.18 ms | 81.98 ms | 85.04 ms | 1.538 | 0.088 | 1.625 | 0 | 58.7 MiB | 36 |
| 8 | E3 Kaly / Hibla HTTP / PDO | 8505.2 rps (7993.5–9261.5) | 0.91 ms | 1.39 ms | 2.54 ms | 0.115 | 0.007 | 0.123 | 0 | 21.1 MiB | 1 |
| 8 | E4 Kaly / Hibla HTTP / Hibla PG | 8467.8 rps (8465.3–8648.7) | 0.92 ms | 1.24 ms | 2.71 ms | 0.114 | 0.007 | 0.122 | 0 | 21.6 MiB | 1 |
| 32 | E0 direct Hibla + Hibla PG | 18847.3 rps (18483.5–19784.7) | 1.67 ms | 2.73 ms | 6.25 ms | 0.050 | 0.003 | 0.054 | 0 | 15.4 MiB | 1 |
| 32 | E1 Kaly / PHP-FPM 4w / PDO | 670.2 rps (656.6–675.4) | 47.34 ms | 89.48 ms | 91.22 ms | 1.504 | 0.087 | 1.609 | 0 | 28.1 MiB | 8 |
| 32 | E2 Kaly / PHP-FPM 32w / PDO | 621.0 rps (620.9–636.1) | 51.05 ms | 99.16 ms | 106.24 ms | 1.552 | 0.069 | 1.621 | 0 | 59.2 MiB | 36 |
| 32 | E3 Kaly / Hibla HTTP / PDO | 8350.1 rps (8255.2–9175.1) | 3.79 ms | 5.36 ms | 6.61 ms | 0.116 | 0.007 | 0.125 | 0 | 22.2 MiB | 1 |
| 32 | E4 Kaly / Hibla HTTP / Hibla PG | 8596.2 rps (8076.8–9981.5) | 3.69 ms | 5.11 ms | 6.45 ms | 0.113 | 0.007 | 0.120 | 0 | 22.7 MiB | 1 |
| 64 | E0 direct Hibla + Hibla PG | 19967.6 rps (15106.4–23597.5) | 3.18 ms | 4.22 ms | 6.17 ms | 0.048 | 0.003 | 0.051 | 0 | 18.3 MiB | 1 |
| 64 | E1 Kaly / PHP-FPM 4w / PDO | 678.5 rps (635.4–735.2) | 93.28 ms | 104.85 ms | 177.88 ms | 1.494 | 0.099 | 1.593 | 0 | 28.7 MiB | 8 |
| 64 | E2 Kaly / PHP-FPM 32w / PDO | 632.2 rps (617.3–642.6) | 100.52 ms | 187.31 ms | 197.28 ms | 1.570 | 0.089 | 1.659 | 0 | 59.2 MiB | 36 |
| 64 | E3 Kaly / Hibla HTTP / PDO | 9180.2 rps (8697.6–9240.3) | 6.92 ms | 9.79 ms | 14.14 ms | 0.104 | 0.007 | 0.111 | 0 | 23.4 MiB | 1 |
| 64 | E4 Kaly / Hibla HTTP / Hibla PG | 8893.4 rps (7396.8–9830.1) | 7.15 ms | 9.18 ms | 11.94 ms | 0.107 | 0.007 | 0.114 | 0 | 23.5 MiB | 1 |

The static control separates two costs that the mixed workload cannot isolate by itself:

1. **Hosted-framework request dispatch after boot.** At c64, persistent Kaly behind the experiment's Hibla↔PSR-7 bridge serves about half the direct-Hibla static throughput (8,893.4 versus 19,967.6 rps) and uses about twice the PHP CPU per request (0.107 versus 0.048 ms). Kaly is not free; routing, middleware, context, dependency resolution, PSR-7 handling and response conversion have a real cost. Because the bridge is included, this is a hosted-framework cost and an upper bound on Kaly-internal dispatch rather than a pure framework profile.
2. **Shared-nothing application reconstruction.** PHP-FPM serves only about 633–679 static rps at c64, whatever the worker count, and uses about 1.5 PHP CPU ms/request. In this topology, moving from 4 to 32 workers does not increase throughput because the one-CPU serving container is already saturated by repeated boot/request work; it mostly increases memory/process ownership and tail latency.

This is the central architectural separation: **the cost of using a framework is visible, but the cost of rebuilding that framework on every request is much larger.** A persistent runtime removes the second cost without requiring controllers to become asynchronous.

A direct no-framework PHP-FPM control rules out “nginx/PHP-FPM is simply slow” as the explanation. Source: [`benchmarks/results/kaly-portability-fpm-static-control-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-fpm-static-control-php86.json); **12/12 correct samples**, same one-CPU container budget and same static response shape, but no Kaly application:

| concurrency | deployment shape | throughput median (range) | PHP CPU ms/request | cgroup peak memory | processes |
| ---: | --- | ---: | ---: | ---: | ---: |
| 32 | direct PHP-FPM 4w | 8,931.6 rps (8,912.9–8,995.5) | 0.111 | 23.7 MiB | 8 |
| 32 | direct PHP-FPM 32w | 7,523.4 rps (7,388.9–7,807.0) | 0.129 | 47.3 MiB | 36 |
| 64 | direct PHP-FPM 4w | 9,384.1 rps (8,878.4–9,809.6) | 0.104 | 24.2 MiB | 8 |
| 64 | direct PHP-FPM 32w | 8,125.9 rps (7,400.7–8,527.2) | 0.123 | 47.5 MiB | 36 |

At c64, the same PHP-FPM/nginx shape without Kaly serves 9,384.1 rps with four workers and 8,125.9 rps with 32 workers, versus 678.5/632.2 rps for Kaly. FPM and nginx therefore do not explain the gap. The dominant difference is the work required to reconstruct and execute the Kaly application stack on every request. This control does not isolate a single line inside Kaly; it isolates the deployment overhead from the HTTP service wrapper.

## Code surface evidence

Source: [`benchmarks/results/kaly-portability-surface.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-surface.json). Line counts are qualitative footprint evidence, not productivity measurements.

| group | files | lines | runtime/driver tokens |
| --- | ---: | ---: | --- |
| shared business code | 3 | 247 | 0 |
| runtime/database adapters | 5 | 246 | Hibla, await, PostgresClient, HttpServer and PDO only here |
| isolation probe support | 4 | 222 | Hibla/await only in the probe harness |

The shared business files are `BenchmarkController`, `ProductRepository` and the small `BenchmarkDatabase` contract; the 247-line count includes the small `/wait` endpoint added for phase F. Their runtime-token count is exactly zero: no Hibla class, promise, Fiber, `await`, HTTP-server type or PDO type appears in them.

The runtime/database adapter group contains the module wiring, PDO adapter, Hibla adapter, PHP-FPM front controller and Hibla PSR-7 bridge. That is where execution-model knowledge is concentrated for the phase-E portability path. The later Bootgly and native `Io\Poll` adapters are separate phase-F runtime shapes and are measured independently rather than folded into this portability surface. Kaly is consumed as the pinned Composer package `lekoala/kaly 0.21.0`; there is no local path repository, Composer patch plugin or upstream framework modification.

Benchmark orchestration, load generation and DSN parsing are excluded because they are experiment infrastructure rather than application runtime integration.

The practical interpretation is not “only 246 lines are needed in general”. It is narrower: **for this CRUD-shaped application and a deliberately small database contract, the execution model can be confined to adapters instead of contaminating controllers and repositories.** A production framework integration would still need maturity work around errors, cancellation, observability, sessions, template engines and deployment supervision.

## Isolation under deliberate interleaving

Source: [`benchmarks/results/kaly-portability-isolation-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-isolation-php86.json). Two concurrent Hibla requests are forced through a routed middleware that suspends each Fiber after routing has begun, before invoking the controller, and again after the inner handler has produced its response but before the pipeline unwind and commit complete. Both requests mutate request-scoped state that would be dangerous if shared:

- distinct route tokens and route parameters;
- distinct authenticated principals and permissions;
- different locales (`fr` and `en`);
- distinct array-session values;
- distinct template/render data;
- transaction probes checking that `pg_backend_pid()` remains pinned inside each transaction.

All checks pass. The two concurrent transactions use distinct PostgreSQL backends, while each transaction sees the same backend pid for both probes. `HttpContext` instances are distinct; authentication, locale, route parameters, session values and renderer-visible shared auth state do not cross between the requests.

This is meaningful isolation evidence for the measured Kaly request lifecycle. It is not a proof that every application service is Fiber-safe. Services must still avoid mutable request state in singletons, and native PHP sessions remain unsafe for concurrent Fibers; the probe deliberately uses Kaly's concurrency-safe but non-persistent `ArraySession` provider.

## Native `Io\Poll` server prototype

Source: [`benchmarks/results/native-poll-kaly-prototype.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/native-poll-kaly-prototype.json) and [`servers/native-poll-kaly.php`](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/real-site-concurrency/servers/native-poll-kaly.php).

A small follow-up prototype asks how much infrastructure is required to run the same Kaly application on PHP's native primitives rather than on Hibla. The answer is intentionally limited to a level-1/level-2 server shape: `Io\Poll` plus evented HTTP/1.1 sockets, one persistent Kaly application boot, PSR-7 conversion, keep-alive and output buffering, but synchronous request handling and ordinary blocking PDO. There is no Fiber scheduler and no nonblocking database driver.

The prototype is **408 lines** (375 non-empty lines) in one experiment-local file, including probe statistics instrumentation. `TCP_NODELAY` is part of the minimal serving contract; the small socket send buffer used by the backpressure probe is an explicit option rather than an always-on benchmark distortion. That size is itself the evidence: accepting connections and polling them is small, while most of the file is the minimum HTTP/request lifecycle around it — incremental input buffering, header parsing, content-length handling, PSR-7 construction, response serialization, keep-alive state, partial-write continuation and idle connection cleanup. Approximate structural split:

| responsibility | prototype status |
| --- | --- |
| listener, accept loop and `Io\Poll` dispatch | implemented, small |
| incremental reads and fragmented request heads | implemented and probe-verified |
| HTTP/1.1 request-line/header/content-length parsing | implemented for simple internal requests |
| keep-alive and simple pipelining | implemented and probe-verified |
| partial-write continuation and output backpressure | implemented; constrained-buffer burst probe observed blocked writes and exact ordered draining, but did not exercise the partial-write branch |
| header/body size limits, idle cleanup and max-client bound | basic prototype limits only; excess accepted sockets are closed |
| chunked transfer, streaming bodies, trailers | absent |
| robust slow-client/read/write timeout policy | absent |
| TLS, HTTP/2, HTTP/3 and public-edge behavior | absent; reverse-proxy deployment assumed |
| Fiber scheduler and asynchronous application/database I/O | absent by design |

The smoke artifact passes all checks against the same Kaly application boot used by the phase-E/F harness: exact static JSON, one PDO indexed read, no premature response to a fragmented request, two keep-alive requests on one connection, two pipelined responses in order, 1,000 ordered responses in a pipelined burst with deliberately constrained socket buffers (recording four blocked writes; that run did not exercise a partial write), 64 static requests across 16 concurrent clients, 32 correct concurrent-client PDO reads, exact response content length, and 100 sequential keep-alive requests. The artifact pins PHP 8.6.1, Kaly 0.21.0, CLI OPcache enabled, JIT disabled and assertions disabled. Its exact timings are a feasibility signal only, not a throughput benchmark. The separate phase-F matrix adds controlled repetitions, a one-CPU budget and same-application comparison cells.

The measured conclusion is narrow. Native PHP now provides enough socket multiplexing to make a small internal persistent HTTP adapter plausible without a Composer HTTP-server runtime package. It does not make PDO asynchronous, and because the application handler is synchronous the prototype does not overlap application or database work. The difficult part of a production server is also not the first accept/poll loop; it is the hardening matrix above, especially backpressure, timeouts, streaming, protocol correctness and failure behavior. This is evidence for a possible future `kaly-server`-shaped experiment behind a reverse proxy, not a production server and not a Kaly change. The follow-up economic comparison is in [native runtime economics](native-runtime-economics.md): the adapter is a useful low-cost floor for simple static/fast-read traffic, but blocking PDO still caps it at the same 19 rps controlled-wait ceiling as the other one-executor runtimes.

Reproduce with:

```bash
make probe-native-poll-kaly
make bench-native-runtime-economics
```

## What this changes for deployment decisions

1. **Do not make the framework asynchronous as a first response.** The measured portability path keeps controllers and repositories synchronous-looking. The runtime adapter executes the request inside the appropriate Fiber context; the database adapter hides suspension behind the small local contract.
2. **Separate application lifetime from I/O suspension.** PHP-FPM/PDO, persistent/PDO and persistent/Hibla PostgreSQL are distinct shapes. Collapsing them into “sync versus async” hides the dominant cost.
3. **A blocking PDO worker does not become concurrent because HTTP is evented.** E3 remains capped by one database backend and reaches only 1,269.7 rps at c64 in the mixed workload.
4. **Fiber-native database access survives the framework boundary.** E4 reaches 3,544.8 rps in the same cell and completes correct transactional checkouts. The gain is database fan-out, not free database capacity.
5. **Framework cost is real but bounded.** The static control shows roughly 2× PHP CPU per request for persistent Kaly versus direct Hibla. In the mixed workload, that cost is much smaller than the benefit of avoiding serialized database waits.
6. **Worker count is not magic when repeated boot dominates CPU.** In this one-CPU topology, PHP-FPM 32 workers does not outperform 4 workers and costs about 70 MiB/36 processes. This is not a general PHP-FPM capacity model; it is a warning to measure where CPU is actually spent.
7. **Keep the PostgreSQL budget explicit.** E4 uses up to 32 backends. That is the resource buying concurrency. If the database cannot absorb that fan-out, the client-side driver cannot create capacity.

## Boundaries

- The Kaly application is intentionally small: CRUD-shaped controller, repository, renderer probe and array sessions. It is not a complete production application with authentication persistence, ORM, cache, queues, forms or a full template engine.
- The PSR-7 bridge is experiment infrastructure, not a supported `kaly-runtime-hibla` package; static-control “framework cost” therefore includes its conversion cost.
- The `BenchmarkDatabase` contract is local experiment evidence, not a kaly-db design commitment.
- Closed-loop loopback clients measure cooperative server-shaped load, not open-loop Internet bursts.
- Correctness under concurrency is measured; chaos/failure reliability is not. The experiment did not kill workers, restart PostgreSQL, drop connections, exhaust hostile pools or run for long enough to assess fragmentation.
- Hibla components are beta dependencies. The mechanism is measured, not production maturity.
- No hot-row contention conclusion: checkout stock writes remain dispersed as in phase D2.
- Repetition ranges remain material. Use them before quoting medians.

## Reproduce

```bash
docker compose up -d --wait postgres
make bench-kaly-portability
php tests/assert-real-site-concurrency.php benchmarks/results/kaly-portability-php86.json
php tests/assert-real-site-concurrency.php benchmarks/results/kaly-portability-static-php86.json
php tests/assert-real-site-concurrency.php benchmarks/results/kaly-portability-fpm-static-control-php86.json
php tests/assert-kaly-portability-isolation.php benchmarks/results/kaly-portability-isolation-php86.json
php tests/assert-kaly-portability-surface.php benchmarks/results/kaly-portability-surface.json
make probe-native-poll-kaly
make bench-native-runtime-economics
```

The CI-sized gates are `make bench-kaly-portability-ci` and `make bench-native-runtime-economics-ci`. Raw evidence is pinned in the five phase-E artifacts linked above, including PHP/PostgreSQL versions, dependency revisions, worker counts, pool width, CPU quota and workload shape. The native-poll smoke remains a correctness artifact; the separate phase-F artifact measures the same server in the economic comparison matrix.
