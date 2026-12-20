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
| 8 | E0 direct Hibla + Hibla PG | 3813.0 rps (3152.6–3859.9) | 2.04 ms | 5.93 ms | 12.09 ms | 0.244 | 0.272 | 0.514 | 8 | 16.8 MiB | 1 |
| 8 | E1 Kaly / PHP-FPM 4w / PDO | 558.1 rps (363.3–562.2) | 14.20 ms | 70.08 ms | 73.83 ms | 1.776 | 0.627 | 2.395 | 4 | 28.9 MiB | 8 |
| 8 | E2 Kaly / PHP-FPM 32w / PDO | 495.0 rps (321.3–531.8) | 16.00 ms | 77.00 ms | 84.78 ms | 1.893 | 0.732 | 2.625 | 32 | 69.5 MiB | 36 |
| 8 | E3 Kaly / Hibla HTTP / PDO | 1074.6 rps (481.9–1152.0) | 7.36 ms | 13.29 ms | 19.04 ms | 0.299 | 0.369 | 0.658 | 1 | 21.2 MiB | 1 |
| 8 | E4 Kaly / Hibla HTTP / Hibla PG | 2730.6 rps (1609.3–3136.1) | 2.87 ms | 7.62 ms | 11.66 ms | 0.355 | 0.286 | 0.642 | 8 | 23.0 MiB | 1 |
| 32 | E0 direct Hibla + Hibla PG | 3950.3 rps (2468.1–5177.1) | 8.01 ms | 22.67 ms | 36.54 ms | 0.238 | 0.293 | 0.531 | 32 | 19.4 MiB | 1 |
| 32 | E1 Kaly / PHP-FPM 4w / PDO | 476.0 rps (406.2–598.3) | 66.19 ms | 93.87 ms | 96.00 ms | 2.075 | 0.752 | 2.827 | 4 | 29.2 MiB | 8 |
| 32 | E2 Kaly / PHP-FPM 32w / PDO | 515.8 rps (389.5–608.1) | 61.52 ms | 102.11 ms | 184.56 ms | 1.881 | 0.754 | 2.635 | 32 | 70.1 MiB | 36 |
| 32 | E3 Kaly / Hibla HTTP / PDO | 1245.3 rps (974.8–1267.5) | 25.51 ms | 40.82 ms | 60.28 ms | 0.237 | 0.348 | 0.584 | 1 | 21.9 MiB | 1 |
| 32 | E4 Kaly / Hibla HTTP / Hibla PG | 3642.8 rps (3586.3–4081.0) | 8.69 ms | 21.94 ms | 27.93 ms | 0.262 | 0.277 | 0.533 | 32 | 25.5 MiB | 1 |
| 64 | E0 direct Hibla + Hibla PG | 4042.1 rps (3258.3–5232.9) | 15.66 ms | 44.10 ms | 51.66 ms | 0.230 | 0.288 | 0.519 | 32 | 23.3 MiB | 1 |
| 64 | E1 Kaly / PHP-FPM 4w / PDO | 561.5 rps (529.4–565.4) | 111.01 ms | 173.19 ms | 176.15 ms | 1.795 | 0.637 | 2.432 | 4 | 29.8 MiB | 8 |
| 64 | E2 Kaly / PHP-FPM 32w / PDO | 554.9 rps (516.1–591.3) | 114.19 ms | 193.09 ms | 204.83 ms | 1.837 | 0.675 | 2.512 | 32 | 70.4 MiB | 36 |
| 64 | E3 Kaly / Hibla HTTP / PDO | 1301.4 rps (1213.4–1341.0) | 48.78 ms | 59.46 ms | 227.00 ms | 0.243 | 0.344 | 0.589 | 1 | 23.3 MiB | 1 |
| 64 | E4 Kaly / Hibla HTTP / Hibla PG | 2979.8 rps (2961.9–3615.9) | 21.21 ms | 49.53 ms | 72.05 ms | 0.315 | 0.312 | 0.627 | 32 | 27.7 MiB | 1 |

At concurrency 64, E4 reaches **2.29×** the throughput of E3 while using 32 PostgreSQL backends instead of one. That is the phase-D1 mechanism surviving inside a real framework: the PDO worker is often waiting rather than computing, while the Hibla PostgreSQL adapter suspends the Fiber and lets other requests proceed.

E4 also reaches **5.37×** the throughput of the 32-worker PHP-FPM arm at c64, with lower measured total CPU per successful request and much lower process/memory ownership. This comparison intentionally includes application-state lifetime: PHP-FPM rebuilds the framework application for every request, while the Hibla runtime boots it once. It must not be read as a pure framework-dispatch comparison.

The direct-control comparison is deliberately conservative. Median E0 throughput is higher than E4 at c64, but repetition ranges overlap (3,258.3–5,232.9 versus 2,961.9–3,615.9 rps), and median total CPU cost rises only from 0.519 to 0.627 ms/request. The mixed workload therefore does not support a precise universal “Kaly overhead” ratio. It supports a narrower conclusion: **most of the Fiber/database benefit survives inside Kaly, and the remaining framework cost is small relative to real database work in this workload.**

## Static control: separating dispatch cost from database work

Source: [`benchmarks/results/kaly-portability-static-php86.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-static-php86.json); **45/45 correct samples**. The endpoint performs no database query. Every runtime finishes with exactly zero runtime-client PostgreSQL backends. Tiny nonzero PostgreSQL CPU values are shared-container background noise; the exact zero backend count is the structural evidence that the static path did not use the database.

| concurrency | deployment shape | throughput median (range) | mean latency | p95 latency | p99 latency | PHP CPU ms/request | PostgreSQL CPU ms/request | total CPU ms/request | backends | cgroup peak memory | processes |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | E0 direct Hibla + Hibla PG | 18191.7 rps (14390.2–18372.2) | 0.42 ms | 0.68 ms | 1.35 ms | 0.053 | 0.003 | 0.056 | 0 | 14.5 MiB | 1 |
| 8 | E1 Kaly / PHP-FPM 4w / PDO | 643.1 rps (608.6–661.1) | 12.35 ms | 78.67 ms | 80.34 ms | 1.542 | 0.088 | 1.630 | 0 | 27.7 MiB | 8 |
| 8 | E2 Kaly / PHP-FPM 32w / PDO | 607.9 rps (579.7–639.8) | 13.05 ms | 82.68 ms | 85.53 ms | 1.584 | 0.096 | 1.680 | 0 | 58.5 MiB | 36 |
| 8 | E3 Kaly / Hibla HTTP / PDO | 7373.8 rps (7235.3–8914.3) | 1.05 ms | 1.45 ms | 2.82 ms | 0.133 | 0.008 | 0.142 | 0 | 21.2 MiB | 1 |
| 8 | E4 Kaly / Hibla HTTP / Hibla PG | 7555.6 rps (6055.4–8775.5) | 1.03 ms | 1.42 ms | 3.21 ms | 0.129 | 0.008 | 0.137 | 0 | 21.2 MiB | 1 |
| 32 | E0 direct Hibla + Hibla PG | 17401.3 rps (15831.3–17725.3) | 1.81 ms | 2.46 ms | 3.81 ms | 0.055 | 0.005 | 0.059 | 0 | 17.1 MiB | 1 |
| 32 | E1 Kaly / PHP-FPM 4w / PDO | 669.3 rps (666.3–702.0) | 47.47 ms | 89.79 ms | 96.03 ms | 1.476 | 0.088 | 1.584 | 0 | 28.1 MiB | 8 |
| 32 | E2 Kaly / PHP-FPM 32w / PDO | 635.2 rps (591.5–691.7) | 50.04 ms | 98.44 ms | 107.84 ms | 1.584 | 0.103 | 1.688 | 0 | 58.7 MiB | 36 |
| 32 | E3 Kaly / Hibla HTTP / PDO | 9474.8 rps (8439.4–9524.7) | 3.35 ms | 5.04 ms | 6.05 ms | 0.102 | 0.007 | 0.109 | 0 | 22.4 MiB | 1 |
| 32 | E4 Kaly / Hibla HTTP / Hibla PG | 9272.8 rps (8150.6–9278.2) | 3.42 ms | 5.02 ms | 8.59 ms | 0.105 | 0.006 | 0.111 | 0 | 22.8 MiB | 1 |
| 64 | E0 direct Hibla + Hibla PG | 17322.9 rps (17254.4–18509.5) | 3.65 ms | 5.17 ms | 8.16 ms | 0.055 | 0.003 | 0.058 | 0 | 18.5 MiB | 1 |
| 64 | E1 Kaly / PHP-FPM 4w / PDO | 647.0 rps (638.0–717.2) | 95.83 ms | 104.25 ms | 178.32 ms | 1.535 | 0.090 | 1.625 | 0 | 28.6 MiB | 8 |
| 64 | E2 Kaly / PHP-FPM 32w / PDO | 644.5 rps (614.0–674.8) | 98.53 ms | 188.71 ms | 194.23 ms | 1.564 | 0.092 | 1.656 | 0 | 59.5 MiB | 36 |
| 64 | E3 Kaly / Hibla HTTP / PDO | 8811.5 rps (8682.0–9518.7) | 7.21 ms | 9.46 ms | 11.86 ms | 0.109 | 0.007 | 0.116 | 0 | 23.7 MiB | 1 |
| 64 | E4 Kaly / Hibla HTTP / Hibla PG | 8814.5 rps (8640.9–9569.0) | 7.22 ms | 9.92 ms | 17.09 ms | 0.109 | 0.006 | 0.115 | 0 | 23.7 MiB | 1 |

The static control separates two costs that the mixed workload cannot isolate by itself:

1. **Framework/request dispatch after boot.** At c64, persistent Kaly serves about half the direct-Hibla static throughput (8,814.5 versus 17,322.9 rps) and uses about twice the PHP CPU per request (0.109 versus 0.055 ms). Kaly is not free; routing, middleware, context, dependency resolution and response conversion have a real cost.
2. **Shared-nothing application reconstruction.** PHP-FPM serves only about 647 static rps at c64, whatever the worker count, and uses about 1.5 PHP CPU ms/request. In this topology, moving from 4 to 32 workers does not increase throughput because the one-CPU serving container is already saturated by repeated boot/request work; it mostly increases memory/process ownership and tail latency.

This is the central architectural separation: **the cost of using a framework is visible, but the cost of rebuilding that framework on every request is much larger.** A persistent runtime removes the second cost without requiring controllers to become asynchronous.

## Code surface evidence

Source: [`benchmarks/results/kaly-portability-surface.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/kaly-portability-surface.json). Line counts are qualitative footprint evidence, not productivity measurements.

| group | files | lines | runtime/driver tokens |
| --- | ---: | ---: | --- |
| shared business code | 3 | 223 | 0 |
| runtime/database adapters | 5 | 246 | Hibla, await, PostgresClient, HttpServer and PDO only here |
| isolation probe support | 4 | 215 | Hibla/await only in the probe harness |

The shared business files are `BenchmarkController`, `ProductRepository` and the small `BenchmarkDatabase` contract. Their runtime-token count is exactly zero: no Hibla class, promise, Fiber, `await`, HTTP-server type or PDO type appears in them.

The runtime/database adapter group contains the module wiring, PDO adapter, Hibla adapter, PHP-FPM front controller and Hibla PSR-7 bridge. That is where execution-model knowledge is concentrated. Kaly is consumed as the pinned Composer package `lekoala/kaly 0.21.0`; there is no local path repository, Composer patch plugin or upstream framework modification.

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

## What this changes for deployment decisions

1. **Do not make the framework asynchronous as a first response.** The measured portability path keeps controllers and repositories synchronous-looking. The runtime adapter executes the request inside the appropriate Fiber context; the database adapter hides suspension behind the small local contract.
2. **Separate application lifetime from I/O suspension.** PHP-FPM/PDO, persistent/PDO and persistent/Hibla PostgreSQL are distinct shapes. Collapsing them into “sync versus async” hides the dominant cost.
3. **A blocking PDO worker does not become concurrent because HTTP is evented.** E3 remains capped by one database backend and reaches only 1,301.4 rps at c64 in the mixed workload.
4. **Fiber-native database access survives the framework boundary.** E4 reaches 2,979.8 rps in the same cell and completes correct transactional checkouts. The gain is database fan-out, not free database capacity.
5. **Framework cost is real but bounded.** The static control shows roughly 2× PHP CPU per request for persistent Kaly versus direct Hibla. In the mixed workload, that cost is much smaller than the benefit of avoiding serialized database waits.
6. **Worker count is not magic when repeated boot dominates CPU.** In this one-CPU topology, PHP-FPM 32 workers does not outperform 4 workers and costs about 70 MiB/36 processes. This is not a general PHP-FPM capacity model; it is a warning to measure where CPU is actually spent.
7. **Keep the PostgreSQL budget explicit.** E4 uses up to 32 backends. That is the resource buying concurrency. If the database cannot absorb that fan-out, the client-side driver cannot create capacity.

## Boundaries

- The Kaly application is intentionally small: CRUD-shaped controller, repository, renderer probe and array sessions. It is not a complete production application with authentication persistence, ORM, cache, queues, forms or a full template engine.
- The PSR-7 bridge is experiment infrastructure, not a supported `kaly-runtime-hibla` package.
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
php tests/assert-kaly-portability-isolation.php benchmarks/results/kaly-portability-isolation-php86.json
php tests/assert-kaly-portability-surface.php benchmarks/results/kaly-portability-surface.json
```

The CI-sized gate is `make bench-kaly-portability-ci`. Raw evidence is pinned in the four artifacts linked above, including PHP/PostgreSQL versions, dependency revisions, worker counts, pool width, CPU quota and workload shape.
