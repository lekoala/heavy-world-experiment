# Runtime Shift

Phase V laboratory: what changes when PHP applications remain loaded between HTTP requests. The experiment compares request reconstruction with persistent workers without changing the business workloads.

The question is not whether FrankenPHP beats PHP-FPM, nor whether one framework beats another. The measured variable is the lifecycle: what is rebuilt, what is reused, what must be reset, and what leaks when reuse is incorrect.

## Topology

Runtimes:

| id | runtime | application lifecycle |
| --- | --- | --- |
| R1 | PHP-FPM + nginx | reconstructed PHP request state |
| R2 | FrankenPHP classic mode | reconstructed PHP request state |
| R3 | FrankenPHP worker mode | persistent PHP worker, application rebuilt per request |
| R4 | FrankenPHP worker mode | persistent application, explicit reset |
| R5 | RoadRunner `max_jobs=1` | worker process reconstructed after every request |
| R6 | RoadRunner `max_jobs=0` | persistent application, explicit reset |
| R7 | FrankenPHP worker mode | application rebuilt per request, worker-level PostgreSQL connection reused |
| R8 | FrankenPHP worker mode | persistent application reset per request, PostgreSQL connection rotated per request |

Lifecycle strategies in the shared application:

| id | strategy | role |
| --- | --- | --- |
| S1 | complete reconstruction | correct reference |
| S2 | persistence without cleanup | intentional negative control; it must fail isolation |
| S3 | persistence with targeted reset | candidate persistent lifecycle |
| S4 | stateless persistent services with explicit per-request context | candidate persistent lifecycle |
| S5 | rebuilt application around a worker-lifetime connection with an explicit connection cleanup boundary | resource-lifetime decomposition cell B |
| S6 | persistent application with a rotated connection | resource-lifetime decomposition cell C |

Workloads: minimal HTTP response (`w0`), service-graph resolution (`w1`), PostgreSQL read (`w2`), transactional write (`w3`), HTML rendering (`w4`), application exception after mutation (`w5`), and backend identity (`w6`, reserved for the PHP-FPM persistent-PDO probe).

The shared implementation lives in `src/RuntimeShift/` and `application/`. It uses synthetic users, organizations, products and orders only. PostgreSQL state is recreated by `bin/runtime-shift-setup.php` in the disposable `runtime_shift` schema.

`compose.yaml` provides the disposable PostgreSQL service used by the experiment. The HTTP runtime matrix itself runs local host processes so PHP-FPM, the FrankenPHP embedded PHP build and the RoadRunner PHP command can be inspected and versioned independently. [`runtimes/`](runtimes/README.md) preserves the public configuration templates; the executable harness renders them with local absolute paths. Docker image availability and exact embedded-PHP parity are discussed in `docs/runtime-shift.md`.

## Commands

Correctness probes, without performance thresholds:

```bash
make test-runtime-shift
make probe-runtime-isolation
```

HTTP runtime matrix:

```bash
make bench-runtime-shift
```

DI lifecycle amortization inside a real persistent HTTP worker:

```bash
make bench-runtime-amortization
```

Long-running persistent-worker series at 100, 1,000 and 10,000 requests:

```bash
make bench-runtime-longevity
```

Separate worker-count/client-concurrency probe:

```bash
make bench-runtime-concurrency
```

Persistent-PDO resource probe under PHP-FPM, including backend identity and an unfinished-transaction control:

```bash
make probe-runtime-persistent-pdo
```

Continuous closed-loop saturation matrix (rebuilt vs persistent within each runtime family). It uses `diagnosticsOff=1` so the large observability envelope and unused metric snapshots/differentials are not computed or serialized in every saturated response. W3 uses `stateCountsOff=1`: the measured request keeps the transactional order write while the growing table cardinality is verified through a fresh harness-side connection after each cell, avoiding a cardinality-dependent scan in the hot path:

```bash
make bench-runtime-saturation
```

Runtime binaries are downloaded into the ignored `runtime/bin/` directory by `bin/runtime-shift-download-runtimes.php`. They are pinned to FrankenPHP 1.9.1 (PHP 8.4.15) and RoadRunner 3.5.0, with SHA256 verification of the downloaded artifacts. The large binaries are not committed. The saturation load client additionally uses the Node.js already required by the repository browser benchmarks.

## Evidence

Published raw artifacts live in `benchmarks/results/`:

- `runtime-shift-isolation.json` — same-worker A/B/C/D/E isolation sequence for S1–S4, with independent callback/static-state mechanism evidence;
- `runtime-shift-matrix.json` — eight-runtime HTTP matrix with structural counters, latency dispersion, memory and process CPU evidence;
- `runtime-shift-amortization.json` — direct PHP, Kaly DI dynamic and Symfony DI compiled in hot-container and rebuilt-container persistent HTTP workers;
- `runtime-shift-longevity-100.json`, `runtime-shift-longevity-1000.json`, `runtime-shift-longevity-10000.json` — persistent-worker long-running behavior;
- `runtime-shift-strategies.json` — server-independent lifecycle cost of S1–S6;
- `runtime-shift-worker-supervision.json` — automatic worker replacement after controlled reset failure in FrankenPHP and RoadRunner;
- `runtime-shift-persistent-pdo.json` — PHP-FPM persistent-PDO backend reuse and session-state hazard control;
- `runtime-shift-concurrency.json` — separate worker-count/client-concurrency probe for the correct persistent strategy;
- `runtime-shift-saturation.json` — continuous closed-loop saturation matrix for W0/W2/W3 at client concurrency 1/4/16, three repetitions per cell, exact lane windows and external fixture-row verification;
- `runtime-shift-deferred-construction-*.json` — Kaly eager/closure/native-lazy-proxy construction probes; their harness, patches, semantic probes and reproduction notes live in [`deferred-construction/`](deferred-construction/README.md).

The matrix assertions validate lifecycle shape rather than speed: reconstruction counts, worker identity, application identity, reset counts, SQL-shape equality and exercise of the exception workload. They deliberately do not impose arbitrary millisecond thresholds.

## Negative control

S2 is intentionally incorrect. It retains identity, permissions, cache entries, events, callbacks, static state and potentially transaction state across requests. It is preserved because the failure modes are the evidence. It must never be described as a valid persistence strategy, including when it is fast.

## Detailed report

Read [../../docs/runtime-shift.md](../../docs/runtime-shift.md) for the measured results, DX observations, architectural implications and limitations.
