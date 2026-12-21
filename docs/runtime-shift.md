# Phase V — The Runtime Shift

*From rebuilding applications to reusing them safely.*

## 1. Question and scope

This phase studies how persistent PHP runtimes change the traditional compromises of PHP applications. The question is not whether FrankenPHP is better than PHP-FPM, nor whether RoadRunner is better than FrankenPHP. The compared variable is the lifecycle: what happens when the PHP process, and then the application object graph, survive across requests.

The experiment answers four narrower questions:

1. which work disappears when the application remains in memory;
2. which optimizations lose or keep their importance in that lifecycle, particularly compiled dependency-injection containers;
3. which isolation guarantees must become explicit;
4. what the change means for developer experience, maintenance and architecture.

The results of Phases I–IV are unchanged. No product change is proposed for `kaly-contracts`, `kaly-di` or Kaly in this phase.

## 2. Laboratory

The laboratory lives in [`experiments/runtime-shift`](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/runtime-shift/README.md). It runs one synthetic HTTP application through eight runtime cells.

| Cell | Runtime | Application lifecycle | Corrective strategy |
| --- | --- | --- | --- |
| R1 | PHP-FPM 8.4.28 behind nginx | PHP request state rebuilt for every request | S3 reset |
| R2 | FrankenPHP 1.9.1 classic, embedded PHP 8.4.15 | PHP request state rebuilt for every request | S3 reset |
| R3 | FrankenPHP worker | application rebuilt for every request in one worker process | S1 reconstruction |
| R4 | FrankenPHP worker | application retained and reset after every request | S3 reset |
| R5 | RoadRunner 3.5.0, `max_jobs=1` | worker/application reconstructed after every request | S1 reconstruction |
| R6 | RoadRunner persistent worker | application retained and reset after every request | S3 reset |
| R7 | FrankenPHP worker | application rebuilt for every request; worker-level PostgreSQL connection reused | S5 resource reuse |
| R8 | FrankenPHP worker | application retained and reset; PostgreSQL connection rotated after every request | S6 resource rotation |

The application exposes seven workloads; the main matrix uses W0–W5:

- **W0** minimal HTTP response;
- **W1** resolution/use of an existing synthetic service graph;
- **W2** PostgreSQL read;
- **W3** transactional PostgreSQL write;
- **W4** HTML rendering;
- **W5** mutation followed by a business exception;
- **W6** PostgreSQL backend identity, used only by the persistent-PDO probe.

The main matrix uses one worker, sequential local HTTP requests and no client concurrency. Concurrency and worker count are measured separately. Each runtime receives 6 requests for each of the 6 workloads, 36 measured requests in total.

Configuration evidence is returned by the application itself in every matrix response: OPcache is enabled, JIT is `disable`, `zend.assertions` is `-1`, and `opcache_get_status(false)` is available in all eight measured runtimes. RoadRunner workers use CLI PHP with `opcache.enable_cli=1`. Correctness CLI probes spawn their workers with `zend.assertions=1`. The exact runtime and package versions are recorded in the raw artifact.

### Lifecycle states

The DI amortization experiment distinguishes:

- **process cold** — a new PHP worker process;
- **runtime warm** — PHP and OPcache already initialized (engine warm-up is not separately observable from userland);
- **container hot** — definitions/container and resolved root graph retained by the worker;
- **steady state** — repeated requests after the first requests.

## 3. Raw evidence

Published artifacts:

- [`runtime-shift-matrix.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-matrix.json) — eight-runtime HTTP matrix;
- [`runtime-shift-isolation.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-isolation.json) — same-worker A/B/C/D/E probes;
- [`runtime-shift-strategies.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-strategies.json) — server-independent lifecycle cost of S1–S6;
- [`runtime-shift-worker-supervision.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-worker-supervision.json) — supervised replacement after an injected reset failure;
- [`runtime-shift-persistent-pdo.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-persistent-pdo.json) — PHP-FPM persistent-PDO backend identity and latency probe;
- [`runtime-shift-amortization.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-amortization.json) — direct PHP, dynamic Kaly DI and compiled Symfony DI in persistent HTTP workers;
- [`runtime-shift-longevity-100.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-longevity-100.json), [`runtime-shift-longevity-1000.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-longevity-1000.json), [`runtime-shift-longevity-10000.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-longevity-10000.json) — persistent-worker behavior;
- [`runtime-shift-concurrency.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-concurrency.json) — separate worker-count/client-concurrency probe;
- [`runtime-shift-saturation.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-saturation.json) — continuous closed-loop saturation matrix with repetitions, exact lane windows, machine CPU, client-saturation evidence, external fixture-row verification and raw latency samples;
- [`runtime-shift-deferred-construction-string.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-deferred-construction-string.json), [`runtime-shift-deferred-construction-view.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-deferred-construction-view.json), [`runtime-shift-deferred-construction-php84-string.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-deferred-construction-php84-string.json) and [`runtime-shift-deferred-construction-php84-view.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-deferred-construction-php84-view.json) — Kaly eager/closure/native-lazy-proxy construction probes in shared-nothing PHP-FPM.

Structural counters are primary evidence. Timings are single-machine measurements and include local HTTP, PostgreSQL and process noise.

## 4. What persistence eliminates

The main matrix shows two distinct effects.

First, replacing only the HTTP server while retaining request-scoped PHP state does not remove application work. R1 and R2 still construct 36 applications across 36 requests and rebuild 252 application services in total. Their SQL statement counts are identical to the other runtimes.

Second, retaining the application inside the same worker removes repeated application and connection construction. R3 and R4 both use FrankenPHP worker mode; R5 and R6 both use RoadRunner. These pairs isolate the lifecycle better than a cross-server comparison.

| Runtime | p50 all requests | p95 | app builds in measured requests | services rebuilt | services reset | worker transitions |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| R1 PHP-FPM rebuilt | 12.83 ms | 17.09 ms | 36 | 252 | 144 | 35 expected request lifecycles |
| R2 Franken classic rebuilt | 10.80 ms | 16.43 ms | 36 | 252 | 144 | 35 expected request lifecycles |
| R3 Franken worker rebuilt | 10.46 ms | 14.35 ms | 36 | 252 | 0 | 0 process restarts |
| R4 Franken worker persistent | 1.00 ms | 3.30 ms | 0 | 0 | 144 | 0 |
| R5 RoadRunner `max_jobs=1` | 55.04 ms | 83.11 ms | 36 | 252 | 0 | 35 process recycles |
| R6 RoadRunner persistent | 1.02 ms | 3.24 ms | 0 | 0 | 144 | 0 |
| R7 Franken rebuilt app / reused connection | 1.82 ms | 8.57 ms | 36 | 252 | 36 | 0 process restarts |
| R8 Franken persistent app / rotated connection | 15.96 ms | 26.57 ms | 0 | 0 | 144 | 0 |

The persistent R4/R6 cells create one PostgreSQL connection and reuse it. Connection-rebuilding cells create a fresh connection for each application or resource reconstruction. In this small application, connection establishment is a larger repeated cost than construction of the 85-node synthetic service graph. The elimination of per-request connection establishment is therefore a central measured benefit of persistence, but it also creates a new lifecycle obligation: the connection is now a worker resource whose transaction state must be cleaned.

Per-workload medians make the boundary visible:

| Runtime | W0 | W1 | W2 read | W3 write | W4 render | W5 exception |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| R1 | 0.83 ms | 0.63 ms | 12.83 ms | 14.77 ms | 13.61 ms | 13.15 ms |
| R2 | 0.97 ms | 0.83 ms | 11.61 ms | 14.30 ms | 10.65 ms | 11.35 ms |
| R3 | 0.58 ms | 0.57 ms | 10.23 ms | 12.30 ms | 11.17 ms | 11.27 ms |
| R4 | 0.65 ms | 0.57 ms | 0.97 ms | 2.09 ms | 1.00 ms | 1.74 ms |
| R5 | 36.59 ms | 36.53 ms | 56.23 ms | 55.76 ms | 55.04 ms | 54.56 ms |
| R6 | 0.68 ms | 0.69 ms | 1.01 ms | 2.01 ms | 1.03 ms | 1.29 ms |
| R7 | 1.03 ms | 0.94 ms | 1.80 ms | 3.27 ms | 1.75 ms | 2.57 ms |
| R8 | 1.06 ms | 1.51 ms | 18.58 ms | 17.36 ms | 16.81 ms | 25.14 ms |

W0/W1 are already cheap in rebuilt PHP-FPM and FrankenPHP classic mode on this loopback topology. The large difference appears when the request touches PostgreSQL because persistence removes repeated connection creation, not because the HTTP server alone is faster. R5's high cost is dominated by process recycling under `max_jobs=1`; it is evidence for the cost of the reconstruction lifecycle, not a general RoadRunner performance claim. The eight cells are still measured in one fixed order, so exact millisecond ordering is weaker evidence than the structural connection/application counts. The resource decomposition below uses the server-independent CLI harness for the cleaner attribution.

### Resource lifetime decomposition

R3/R7/R8/R4 form the missing two-factor matrix inside the same FrankenPHP worker runtime:

| Variant | Application | PostgreSQL connection | Runtime cell |
| --- | --- | --- | --- |
| A | rebuilt | rebuilt | R3 / S1 |
| B | rebuilt | reused | R7 / S5 |
| C | persistent | rebuilt | R8 / S6 |
| D | persistent | reused | R4 / S3 |

The structural evidence is exact: A/C create 24 connections during the 36-request mixed matrix while B/D create 1 and reuse it; C additionally records 24 explicit connection releases. The server-independent CLI harness gives a server-independent attribution for the same four lifecycle variants:

| Variant | distinct applications | connections created / released | W2 read median | W3 write median |
| --- | ---: | ---: | ---: | ---: |
| A — S1 rebuilt/rebuilt | 60 | 40 / 0 | 11.73 ms | 12.76 ms |
| B — S5 rebuilt/reused | 60 | 1 / 0 | 0.27 ms | 0.95 ms |
| C — S6 persistent/rebuilt | 1 | 40 / 40 | 12.27 ms | 13.97 ms |
| D — S3 persistent/reused | 1 | 1 / 0 | 0.23 ms | 0.96 ms |

In this small synthetic application, nearly all of the millisecond reduction on SQL-touching workloads is already obtained when only the connection survives: B and D are both in the sub-millisecond/one-millisecond class while A/C remain in the 11–14 ms connection-establishment class. Arithmetic on this single run attributes roughly 99% of the A→D W2 and W3 reduction to connection reuse, within the residual noise and cleanup-boundary difference. These percentages are not universal constants—they are single-machine, single-run arithmetic on one small graph—but the structural separation is unambiguous. Application persistence still removes object-graph/container work and becomes more important as that graph grows; it simply is not the dominant cost in this SQL connection-bound world. B pays only the retained connection cleanup/rollback boundary rather than the full persistent application reset, but it also cannot retain in-memory application services or a hot container.

The PHP-FPM persistent-PDO probe tests the pragmatic version of the same question. The PHP object graph remains necessarily request-scoped; only `PDO::ATTR_PERSISTENT` can reuse the backend inside one FPM worker. W6 reports `pg_backend_pid()`:

| PHP-FPM cell | backend PostgreSQL pids over 12 requests | median W6 latency |
| --- | ---: | ---: |
| normal PDO | 12 distinct backends | 12.11 ms |
| persistent PDO | 1 backend | 0.59 ms |

Thus a large part of the measured connection-establishment benefit is accessible without adopting a persistent application runtime, provided the application can use persistent PDO safely. This is not proof that the whole persistent-runtime benefit transfers: hot containers, object graphs and in-memory caches still require a persistent application. Persistent PDO is also per-FPM-worker rather than global; multiple workers retain multiple PostgreSQL backends. The probe reapplies `SET search_path` whenever it obtains the PDO handle, and that conservative checkout cost is included in the persistent median.

The same artifact contains an unfinished-transaction control. The defective S2 mutation ends its own request with a transaction open; the next use of the same persistent backend observes no open transaction, `pg_stat_activity` reports `idle`, and an independent connection sees zero committed rows for the failed mutation. This measured PHP/PDO/PostgreSQL combination therefore did not leave that transaction open across the next use. It is not a general guarantee that every kind of session state is safe: persistent connections can still retain settings, prepared statements, temporary objects or other session state unless the application explicitly re-establishes or cleans them. PgBouncer is a different backend-sharing mechanism and is not measured here.

## 5. Dependency injection amortization

The DI probe deliberately does not compare full frameworks. It compares direct PHP instantiation, dynamic Kaly DI **0.8.1** and compiled Symfony DI **8.2.2** for the same generated mixed graph of 50 services inside real RoadRunner HTTP workers. Each cell executes 100 sequential local HTTP requests; the artifact stores raw steady-state samples plus medians and p95 values.

Symfony compilation cost before the workers start: **18.928 ms**, producing a **5,681-byte** artifact for this graph.

Hot-container steady-state root resolution becomes nearly zero for every variant because the resolved root object is already retained:

| Variant | Container lifecycle | first root resolution | steady root median / p95 | steady instantiations |
| --- | --- | ---: | ---: | ---: |
| Direct PHP | hot | 0.7707 ms | 0.0003 / 0.0004 ms | 0 |
| Direct PHP | rebuilt per request | 0.6740 ms | 0.0143 / 0.0162 ms | 50 |
| Kaly DI dynamic | hot | 3.5615 ms | 0.0009 / 0.0018 ms | 0 |
| Kaly DI dynamic | rebuilt per request | 3.1221 ms | 0.1000 / 0.1395 ms | 50 |
| Symfony DI compiled | hot | 1.4046 ms | 0.0011 / 0.0022 ms | 0 |
| Symfony DI compiled | rebuilt per request | 1.0386 ms | 0.0081 / 0.0174 ms | 50 |

The measured consequence is not “all containers become equal”. It is narrower:

- compiled DI still helps when the container is reconstructed frequently: in this probe, steady rebuilt root resolution is about **12.3×** faster with compiled Symfony than with dynamic Kaly;
- a persistent hot container removes almost all per-request resolution cost regardless of whether resolution was dynamic or compiled;
- process cold still includes process spawn, autoloading, artifact loading and first resolution;
- compilation remains a deployment/boot cost and may still matter for very large graphs, cold starts or frequently recycled workers.

The important architectural transfer is stronger than a library ranking: in the common steady-state hot path, the persistent worker does not merely make container compilation faster — it removes the need to repeat the container build/resolution pass at all. A dynamic container can therefore remain architecturally acceptable where a request-scoped lifecycle would have pushed the design toward a compiled container. This does not make compilation universally useless: it remains valuable at cold-start and rebuild boundaries, and the compiled artifact itself carries generation, deployment and cache-invalidation obligations.

The generated DI services are stateless and expose no reset contract, so there is no meaningful container-reset work to compare in this probe. Their measured cleanup is explicit container/root release plus request GC: the rebuilt variant no longer accidentally retains the first root graph, so cleanup and memory measurements represent reconstruction followed by destruction rather than hidden retention. Reset cost is therefore measured where resettable state actually exists: the main runtime matrix and the S1–S6 strategy harness below.

### The Deferred Construction Tax

A separate Kaly probe extends the lifecycle question inside shared-nothing PHP-FPM. It does not make the application persistent and does not cache mutable request state. It compares three ways of composing the same conditional capabilities: the current eager typed constructor, closure factories, and a native PHP lazy proxy for the typed `ViewResponder` dependency. The probe exists because a static Kaly PHP-FPM request paid roughly 1.5 ms CPU in the phase-E serving topology while persistent Kaly paid about 0.1 ms; the static controller itself is almost negligible, so the question is which reconstruction work is necessary.

The laboratory, exact patches and ad hoc harness are preserved in [`experiments/runtime-shift/deferred-construction`](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/runtime-shift/deferred-construction/README.md). Each cell uses PHP 8.6.1, OPcache, authoritative Composer classmaps, `zend.assertions=-1`, one php-fpm worker per variant, and three batches of 100 randomized alternating rounds. Structural counts are exact in a run; CPU timings are local paired measurements, so batch medians are stronger evidence than individual percentiles.

String-action result on Kaly master `2453515`:

| Variant | boot CPU median | total CPU median | classes/interfaces after boot |
| --- | ---: | ---: | ---: |
| eager typed constructor | 0.3245 ms | 0.573 ms | 370 |
| closure factories | 0.2950 ms | 0.542 ms | 363 |
| native lazy proxy | 0.2970 ms | 0.539 ms | 366 |

The native proxy therefore preserves the typed constructor while reaching essentially the same boot saving as closures. It avoids four classes rather than seven because it does not make input mapping lazy: `InputMapper` has no instance properties, and PHP correctly returns a normal non-lazy instance for such a class.

The view action reverses the economics. The construction still happens; it merely moves from boot into request handling and pays the lazy-dispatch overhead:

| Variant | boot CPU median | handle median | total CPU median | classes/interfaces after boot |
| --- | ---: | ---: | ---: | ---: |
| eager typed constructor | 0.3000 ms | 0.1068 ms | 0.553 ms | 371 |
| closure factories | 0.2835 ms | 0.1456 ms | 0.581 ms | 365 |
| native lazy proxy | 0.2820 ms | 0.1421 ms | 0.571 ms | 368 |

Every batch median moved in the same direction: less boot CPU, more handle CPU, and higher total CPU when the capability is actually used. The PHP 8.4 branch `experiment/php84-http-context` (`322a9a0`) reproduces the same shape for the native proxy. On the string action, boot CPU moves from 0.3150 to 0.2910 ms and total CPU from 0.557 to 0.528 ms. On the view action, boot CPU improves from 0.3000 to 0.2775 ms, but handle rises from 0.1067 to 0.1440 ms and total CPU from 0.555 to 0.562 ms; all three batch medians regress by 5.5–16 µs.

This is the central negative result:

> **Deferred work is not eliminated work. Laziness pays only when the work can remain undone.**

The profitability of composition mechanisms is therefore conditional:

| Optimization | Profitability condition |
| --- | --- |
| lazy loading | the capability remains unused in this execution context |
| persistent runtime | the constructed capability is reused often enough to amortize construction |
| precompilation | the preparatory work is stable and repeated |
| eager construction | the capability is almost always used, or must exist to provide a guarantee |

Two constraints dominate any transfer to Kaly. First, installing an `ErrorViewInterface` forces `ViewResponder` construction at boot in every tested variant because the exception/recovery path is boot-critical; production error rendering can erase the intended benefit. Second, critical capabilities cannot be selected only by CPU frequency. The exception handler deliberately remains eager because constructing it lazily could lose the response-side acknowledgement after session or cookie state has already changed.

The native lazy-object mechanism is real but not a free composition primitive. A successful proxy initialized exactly once and preserved the declared type in the probe; however, proxy and real-instance identity can diverge, initialization failure rolls the object back to its lazy state, and a factory that suspends inside Fibers is unsafe because another Fiber can observe uninitialized state. Service resolution in Kaly/kaly-di is synchronous today, so that Fiber hazard is not a new regression, but it is a boundary condition for any future async runtime adapter.

No Kaly optimization is justified by this spike. In a persistent worker, construction of shared capabilities is already amortized; in shared-nothing PHP-FPM, the saving exists only for executions that never use the capability, while HTML-rendering executions pay a surcharge. The measured outcome supports the existing eager typed composition plus ordinary production preparation (authoritative classmap and OPcache), not a generic lazy-object feature in kaly-di.

## 6. Isolation must become explicit

The isolation probe runs the required sequence through one worker and proves that the same worker handled the sequence:

1. **A** user A / organization A;
2. **B** user B / organization B;
3. **C** anonymous request;
4. **D** mutation followed by an exception;
5. **E** user A again.

It uses only synthetic identities and data. It checks identity, authorization, response cache content, event-buffer length, retained callbacks, static state, transaction state and PostgreSQL state after the exception. Callbacks and static state are not merely observed: S3 deliberately creates one retained callback and one static capture per request, and the probe independently asserts their pre-reset presence and post-reset removal. S1/S4 avoid creating those two probe mechanisms by design; the artifact labels that distinction instead of treating avoidance as cleanup proof. The PostgreSQL check uses an independent connection while the worker is still alive; correct strategies expose zero externally committed rows for the mutation that precedes the business exception. Each cell also records PHP-used-memory and RSS growth across A–E as diagnostic evidence; no arbitrary growth threshold is used because allocator retention and response construction are not application-state proof.

Observed cross-request identity/state summary:

| Strategy | A | B | C | D | E | Verdict |
| --- | --- | --- | --- | --- | --- | --- |
| S1 reconstruction | user A, 1 event | user B, 1 event | anonymous, 1 event | user A, no open transaction | user A, 1 event | correct |
| S2 persistence without cleanup | user A, 1 event | **user A**, 2 events | **user A**, 3 events | user A, **transaction open** | user A, **5 events** | invalid negative control |
| S3 reset | user A, 1 event | user B, 1 event | anonymous, 1 event | user A, no open transaction | user A, 1 event | correct |
| S4 explicit context | user A, 1 event | user B, 1 event | anonymous, 1 event | user A, no open transaction | user A, 1 event | correct |

S2 is intentionally preserved as a counterexample. It is not a valid strategy even when it is fastest. It leaks the previous user into identity, authorization and response cache content, accumulates events and callbacks, retains the first static user, and leaves a transaction open after the failing mutation. The negative control passes only when every one of those independent mechanism checks fails as expected; one accidental leak is no longer sufficient evidence.

The important negative result is that many leaks are invisible to a single-request test. They appear only when several logical requests execute in one worker.

## 7. Strategy costs

The server-independent lifecycle harness sends 60 sequential request cycles through newline-delimited CLI workers. It measures application time externally and counts lifecycle work structurally. Fixture state is rebuilt before every strategy cell because the original W3 shape intentionally includes cardinality-dependent count queries; without that reset, later strategies would measure larger tables created by earlier strategies.

| Strategy | distinct applications | external median | reset median / total | services rebuilt at boot | services reset | connections created / released | temporary allocations |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| S1 reconstruction | 60 | 11.50 ms | — | 420 | 0 | 40 / 0 | 60 request + 5,100 boot |
| S2 no cleanup | 1 | 0.20 ms | — | 7 | 0 | 1 / 0 | 60 request + 85 boot |
| S3 targeted reset | 1 | 0.25 ms | 0.0024 / 0.1688 ms | 7 | 240 | 1 / 0 | 60 request + 85 boot |
| S4 explicit context | 1 | 0.28 ms | — | 7 | 0 | 1 / 0 | 120 request + 85 boot |
| S5 rebuilt app / reused connection | 60 | 0.29 ms | 0.0006 / 0.0407 ms | 420 | 60 | 1 / 0 | 60 request + 5,100 boot |
| S6 persistent app / rotated connection | 1 | 12.13 ms | 0.0726 / 3.3627 ms | 7 | 240 | 40 / 40 | 60 request + 85 boot |

S1 and S6 are expensive because every SQL-touching cycle opens a fresh database connection. S5 shows the inverse separation: rebuilding the application around a worker-lifetime connection removes nearly all of that cost in this small graph, without making the application itself persistent; the retained connection still has an explicit rollback/cleanup boundary. S3 adds only the explicit cleanup boundary: four resettable service instances per request, 240 service resets over 60 requests. S4 avoids reset calls but allocates explicit request context objects; it is not allocation-free. The mixed external median is dominated by SQL-touching workloads; per-workload medians are stored in the artifact and the W2/W3 decomposition is discussed above.

The exact millisecond values are environment-dependent. The structural result is stable: targeted reset replaces repeated graph and connection construction with a small explicit cleanup contract.

## 8. Reset contract

The experiment uses the local contract:

```php
interface ResetInterface
{
    public function reset(): void;
}
```

The contract means:

- the object remains usable after reset;
- temporary cycle state is removed;
- reset is idempotent;
- stable configuration may be retained;
- reusable resources may be retained;
- reset is not `close()` and not `rollback()`;
- a failed reset forbids presumed-safe reuse of the worker.

Executable tests cover:

- successful reset and reuse;
- double reset;
- one object registered under aliases reset once per cycle;
- a lazy service never instantiated is not instantiated merely to reset it;
- a business exception does not waive cleanup;
- a failed reset latches the worker as unsafe;
- an interrupted PostgreSQL transaction is rolled back without committing its work;
- reset of a never-connected lazy database does not create a connection;
- reset of an unavailable database does not mask the connection failure as a successful cleanup;
- after a failed reset, the worker emits a 503 marked non-reusable and then retires itself instead of serving further presumed-safe requests;
- FrankenPHP and RoadRunner supervisors automatically replace that retired worker without the test killing or restarting it manually.

This is a lifecycle contract experiment, not a proposed upstream API. Any product implication must be evaluated separately.

The supervision artifact makes the two operational guarantees distinct. Refusal is application-level: the failed request returns 503 with `workerReuseAllowed=false`. Replacement is runtime-level: the worker script exits after flushing that response and the supervisor supplies a fresh boot. In the measured probe FrankenPHP recovered in 52 ms with a changed boot identity but the same operating-system pid while the supervising OS process id remains unchanged; RoadRunner recovered in 1,176 ms with both a new pid and boot identity after one transient 500 during process replacement. Recovery timing is environment-dependent evidence, not a latency SLA.

## 9. Long-running behavior

The longevity series runs the correct persistent strategies R4/R6 for 100, 1,000 and 10,000 mixed requests. No periodic recycling is used to hide isolation defects.

| Series | Runtime | throughput | p50 / p95 / p99 | resets | reset failures | restarts | post-warmup RSS growth |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: |
| 100 | R4 | 497.3/s | 1.39 / 5.22 / 13.40 ms | 100 | 0 | 0 | 2.91 MiB |
| 100 | R6 | 455.7/s | 1.66 / 4.51 / 9.15 ms | 100 | 0 | 0 | 4.05 MiB |
| 1,000 | R4 | 912.9/s | 0.80 / 2.21 / 5.09 ms | 1,000 | 0 | 0 | 4.57 MiB |
| 1,000 | R6 | 797.7/s | 0.97 / 2.33 / 5.54 ms | 1,000 | 0 | 0 | 8.22 MiB |
| 10,000 | R4 | 1,063.8/s | 0.70 / 1.76 / 4.31 ms | 10,000 | 0 | 0 | 5.73 MiB |
| 10,000 | R6 | 716.2/s | 0.90 / 2.32 / 11.31 ms | 10,000 | 0 | 0 | 10.24 MiB |

The RSS growth is measured evidence, not proof of a semantic leak. PHP allocator retention, runtime buffers and HTTP server state can retain memory even when application state is correctly reset. The artifact records process-tree RSS, PHP memory counters, reset counts, worker identity and latency dispersion so that a real leak investigation can separate those layers.

Periodic recycling remains an operational safety mechanism. It must not be used as evidence that isolation is correct. Supervised replacement after failed reset is covered by the dedicated runtime probe; reconstruction-cell process recycles in the matrix additionally expose the latency cost of frequent worker replacement.

## 10. Concurrency and worker count

Concurrency is deliberately outside the one-worker main matrix. The separate probe uses correct persistent strategy S3, mixed W0–W5 traffic, 96 requests per cell, worker counts 1/2 and client concurrency 1/4.

| Runtime | workers | client concurrency | throughput | p50 | p95 | distinct worker boots |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| FrankenPHP R4 | 1 | 1 | 928.4/s | 0.72 ms | 2.50 ms | 1 |
| FrankenPHP R4 | 1 | 4 | 1,203.6/s | 1.48 ms | 2.92 ms | 1 |
| FrankenPHP R4 | 2 | 1 | 1,068.6/s | 0.67 ms | 1.66 ms | 1 observed |
| FrankenPHP R4 | 2 | 4 | 1,383.5/s | 0.94 ms | 2.55 ms | 2 |
| RoadRunner R6 | 1 | 1 | 734.5/s | 0.90 ms | 3.13 ms | 1 |
| RoadRunner R6 | 1 | 4 | 830.8/s | 2.05 ms | 7.79 ms | 1 |
| RoadRunner R6 | 2 | 1 | 622.0/s | 0.85 ms | 2.01 ms | 2 |
| RoadRunner R6 | 2 | 4 | 994.7/s | 1.36 ms | 18.29 ms | 2 |

The probe uses batched `curl_multi` requests, so throughput is not a continuous-load measurement. It demonstrates worker distribution and records the cost of concurrent mixed workloads; it does not establish a universal scaling law or server ranking. Sequential traffic may observe only one boot identity even when two workers exist because the runtime scheduler is not required to round-robin idle workers.

## 11. Continuous saturation

The finite-batch concurrency probe does not answer what happens when client slots are never allowed to become idle. The saturation matrix therefore runs W0 (no PostgreSQL), W2 (PostgreSQL read) and W3 (transactional PostgreSQL write) for two seconds at client concurrency 1, 4 and 16, with three repetitions per cell. One application worker is used so the measurement isolates the lifecycle cost before horizontal scaling. Runtimes are restarted and measured one at a time, but their order is interleaved within each repetition and reversed on the next repetition to reduce time-order bias. Each cell performs one unmeasured warmup attempt (retried only while the runtime is still starting), then truncates the mutable order fixture rows before the timed window, so this is steady-state saturation rather than cold-start measurement. The schema itself is built once per suite; repeatedly dropping and recreating it would attribute fixture-provisioning noise to the measured workers. The load is closed-loop and continuous: every completion immediately releases another request. At concurrency 4/16 the client is split into synchronized Node.js lanes so one load-generator event loop is less likely to become the measured ceiling; lane start/end timestamps define the aggregate measurement window rather than assuming perfectly synchronized starts.

The saturation requests use `diagnosticsOff=1`: the large observability envelope is omitted and unused boot/metrics snapshots and differentials are not computed, while structural counters, dispatch, lifecycle reconstruction and reset behavior remain unchanged. W3 additionally uses `stateCountsOff=1`: the measured request performs the transactional order write, but does not scan the growing tables for a count after every insert. A fresh harness-side PostgreSQL connection verifies order/order-line cardinality after each cell and the raw artifact checks it against successful writes. The original write-plus-count W3 remains the default in the correctness and strategy suites. Average response sizes are within a few bytes of one another for rebuilt and persistent cells. Absolute throughput nevertheless cannot be compared with the main matrix or with a production response shape. Comparisons remain valid only inside each runtime family.

Removing those counts is methodologically required rather than neutral: `count(*)` cost grows with the number of rows written during the cell, and the faster runtime writes more rows. Keeping it inside W3 would therefore assign more work per request to the persistent side and confound lifecycle cost with fixture cardinality. The external post-cell check still proves that every successful write committed one order and one order line.

Median throughput of three repetitions, rebuilt → persistent:

| Runtime family | Workload | concurrency 1 | concurrency 4 | concurrency 16 |
| --- | --- | ---: | ---: | ---: |
| FrankenPHP worker | W0 no PostgreSQL | 1,952 → 2,176/s (**1.11×**) | 9,449 → 9,795/s (**1.04×**) | 22,932 → 23,614/s (**1.03×**) |
| FrankenPHP worker | W2 PostgreSQL read | 96 → 1,068/s (**11.1×**) | 45 → 1,323/s (**29.3×**) | 43 → 1,588/s (**36.6×**) |
| FrankenPHP worker | W3 transaction write | 80 → 539/s (**6.7×**) | 79 → 682/s (**8.7×**) | 77 → 972/s (**12.6×**) |
| RoadRunner | W0 no PostgreSQL | 21 → 1,373/s (**64.6×**) | 23 → 3,435/s (**146×**) | 24 → 3,668/s (**154×**) |
| RoadRunner | W2 PostgreSQL read | 16 → 758/s (**46.4×**) | 9 → 548/s (**64.2×**) | 9 → 618/s (**72.3×**) |
| RoadRunner | W3 transaction write | 15 → 499/s (**32.6×**) | 15 → 415/s (**28.5×**) | 15 → 490/s (**32.4×**) |

At concurrency 1 the closed loop is serial, so its ratio is the closest approximation to per-request lifecycle cost before queueing amplifies the difference. The FrankenPHP read/write contrast is clear: persistence is about 11.1× faster for the PostgreSQL read but 6.7× for the transaction write. The transaction does not remove the lifecycle benefit; it compresses it because real SQL work remains in both implementations. RoadRunner shows the same shape more coarsely: 64.6× without PostgreSQL, 46.4× for the read and 32.6× for the write. Its much larger absolute ratios are the cost of replacing a PHP process after every request, not a general server claim.

Concurrency 4/16 ratios are capacity ratios under queueing, not pure per-request cost ratios. They can rise when the rebuilt side saturates and queues while the persistent side still has unused capacity. That is why the FrankenPHP read ratio moves from about 11× serially to about 29–37× at higher concurrency. These higher ratios should not be read as a larger per-request reconstruction cost.

W0 isolates the small object-graph rebuild when no PostgreSQL connection is opened. After unused diagnostic snapshots and differentials are removed, its FrankenPHP advantage becomes narrow and repeatable rather than dramatic: paired repetition ratios at concurrency 1 are 1.10, 1.14 and 1.12; at concurrency 16 they are 0.98, 1.03 and 1.04. The stable conclusion is narrower and more interesting: rebuilding this small object graph is a minor cost compared with rebuilding a PostgreSQL connection or a PHP process, and queueing can erase the remaining difference. At this graph size, reconstruction without reset and reuse plus targeted reset are nearly cost-equivalent. Process-tree CPU per successful request supports that interpretation: at concurrency 16 the FrankenPHP W0 medians are 0.138 ms rebuilt versus 0.134 ms persistent, while W2 diverges sharply at 12.574 ms versus 0.791 ms.

Saturation appears primarily as queueing and tail-latency expansion rather than failed requests. No transport or application errors were recorded in any of the 108 cells. Persistent FrankenPHP W2 throughput gains only about 20% between concurrency 4 and 16 (1,323/s versus 1,588/s) while median p95 nearly triples from 7.04 ms to 19.60 ms. Persistent RoadRunner W2 similarly gains only about 13% (548/s versus 618/s), while median p95 rises from 15.01 ms to 37.57 ms. The corresponding rebuilt concurrency-16 p95 values are 420 ms for FrankenPHP and 1,928 ms for RoadRunner. More queued client work does not create proportional capacity in one synchronous worker; it mostly lengthens the tail.

Resource evidence is directional. At concurrency 16 W0, whole-machine busy CPU spans about 51–53% across the FrankenPHP repetitions, while the busiest load-generator lane stays below 66%; the high-throughput cells are therefore machine- and client-sensitive. CPU for `max_jobs=1` is not meaningful evidence because short-lived descendants can exit before `/proc` observation. Whole-machine busy CPU excludes IO wait; this matters for the transactional write cells. RSS deltas are retained in the raw artifact as diagnostic evidence only; they are not leak attribution.

The repetitions are part of the evidence. Exact ratios are not universal constants, especially for W0 and IO-bound writes, but the workload ordering and the queueing behavior are visible across repetitions. Raw per-cell throughput values, p95 values, latency samples, status histograms, client CPU and machine CPU are stored in [`runtime-shift-saturation.json`](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/runtime-shift-saturation.json).

## 12. Developer-experience consequences

These are qualitative observations, deliberately not converted into a numeric DX score.

### Inherent persistent-application consequences

- **Class changes are not automatically visible.** A retained worker has already loaded classes and object graphs. Development needs a restart or a watcher; this is inherent to the lifecycle, not specific to one server.
- **Branch switching becomes riskier.** A long-lived worker can execute code and dependency versions from the previous checkout until restarted.
- **Single-request tests are insufficient.** Leaks appear across cycles. Correctness tests must execute A/B/C/D/E sequences or repeated cycles in the same application process.
- **Failure ownership changes.** A business exception is no longer enough to make the next request safe. Cleanup must run at a boundary, and failed cleanup must prevent reuse.
- **Memory diagnosis becomes multi-layered.** PHP retained memory, process RSS, allocator retention and server buffers measure different things. RSS growth alone does not prove an application leak.
- **Deployment needs worker replacement/draining.** Recycling is an operational control, not a substitute for correctness.

### Runtime-specific consequences observed here

- FrankenPHP worker routing must be explicit in this topology: the Caddy configuration rewrites application requests to the worker script. Merely declaring a worker did not route `/` through it in the tested setup.
- FrankenPHP classic mode needed a `PHP_INI_SCAN_DIR` in this experiment for `zend.assertions=-1` to be verifiably active; the matrix now records the runtime INI values instead of assuming configuration.
- RoadRunner `max_jobs=1` models process reconstruction but is an expensive way to do it; it should not be read as a representative persistent-runtime benchmark.
- RoadRunner CLI workers require explicit `opcache.enable_cli=1` when CLI OPcache is desired.

### Already-solved or tooling-shaped problems

- Stable worker boot ids, application ids, request ids and reset/connection counters make cross-request behavior diagnosable.
- File-watch/restart workflows can address code reloading in development, but they do not remove the production requirement to replace workers deliberately.
- Debugging a single request remains possible; debugging contamination requires reproducing the sequence, not just the failing request.

## 13. Architectural implications

The measured results favor these design rules:

1. Prefer stateless services whose behavior depends only on inputs and worker configuration.
2. Distinguish worker-lifetime resources (database connections, compiled definitions, immutable infrastructure clients) from request-lifetime state; do not couple the lifetime of the application graph and the lifetime of its resources by accident.
3. Pass user, organization, permissions and correlation contexts explicitly rather than storing them in durable services.
4. Give every transaction an owner. If an exception escapes before commit/rollback, the lifecycle boundary must recover or retire the worker.
5. Make reset-needing services explicit and small. Do not instantiate lazy unused services merely to reset them.
6. Avoid singletons or static properties that capture request state, append events indefinitely, retain closures, or cache user/organization data without an explicit lifecycle.
7. Treat callbacks/listeners as state if they capture request objects.
8. Run multi-cycle application tests; a one-request green test does not validate worker reuse.
9. If safe reuse cannot be guaranteed, stop or replace the worker. Do not continue serving requests on presumed state; automatic replacement must be verified against the actual supervisor, not assumed from process supervision documentation.
10. Reusing a connection can be evaluated independently from persisting the application. Under PHP-FPM, persistent PDO may capture connection-establishment savings, but only with explicit session-state hygiene and worker-count-aware backend capacity planning.
11. Start with explicit lifetimes and minimal orchestration. This experiment did not need a generic scope system.

Possible static-analysis rules follow directly from the leak mechanisms: retained request-context objects in singleton services, mutable static arrays appended per request, closures capturing request state stored in durable services, unbounded in-memory caches without lifecycle policy, and transactional resources owned by request-scoped services but retained by worker-scoped services. No Mago plugin is implemented in this phase.

## 14. Limits

- PHP version parity is imperfect: PHP-FPM/RoadRunner use system PHP 8.4.28 while FrankenPHP 1.9.1 embeds PHP 8.4.15. Cross-runtime timing differences must therefore not be treated as pure server comparisons.
- The PostgreSQL service is local PostgreSQL 18.7; Docker Compose describes the disposable database topology but local execution does not validate a complete all-container deployment.
- The main matrix is sequential, local and executed in fixed cell order. It does not measure network latency, TLS, multiple machines or production traffic shape; exact cell-to-cell millisecond ordering is weaker evidence than structural counters because machine load can drift during the suite.
- The resource-attribution percentages are single-run arithmetic on one small synthetic graph. They establish the direction and mechanism separation, not a universal proportion. Larger object graphs, slower containers or remote databases can shift the boundary.
- The persistent-PDO probe measures a simple backend-identity query in one FPM worker. It proves backend reuse and connection-establishment savings in that shape; it does not measure multi-worker backend capacity, PgBouncer, every PostgreSQL session-state feature or a production page.
- The longevity memory signal is process RSS and cannot by itself distinguish application leakage from allocator/server retention.
- CPU is coarse `/proc` jiffies, not high-resolution attribution; CPU for frequently recycled short-lived workers is especially incomplete.
- The older concurrency probe uses finite batches. The saturation matrix uses continuous closed-loop load, but not open-loop fixed offered rates, multiple machines, TLS, WAN latency or an error-rate target; throughput includes the short drain tail after issue stops.
- The saturation matrix uses one synchronous application worker. It measures lifecycle cost and queueing before horizontal scaling, not multi-worker production capacity or concurrent database contention. Runtimes are restarted between short cells, so it is not a longevity or memory-retention measurement; interleaving reduces but does not eliminate machine-time drift.
- Saturation responses omit the large diagnostic envelope and per-request W3 cardinality scans while preserving the measured transactional write; external fixture verification checks the resulting rows after each cell. Their absolute throughput is therefore not comparable to the main matrix, the correctness-suite W3 shape or production response shapes.
- High-throughput saturation cells remain sensitive to client and whole-machine CPU. Aggregate client CPU can exceed 100% because lanes use multiple cores; per-lane CPU is therefore the single-core validity signal, but distributing the load client does not make it an infinitely capable client.
- The application is deliberately small and synthetic. It demonstrates mechanisms; it does not predict the absolute benefit for a large framework application.
- W5 exercises deterministic business failures and reset cleanup, not every possible crash mode. The supervision probe covers controlled reset failure followed by worker retirement/replacement; fatal PHP errors, segmentation faults, process kills and deployment draining still require their own production evidence.

## 15. Reproduction

```bash
make test-runtime-shift
make bench-runtime-shift
make bench-runtime-amortization
make probe-runtime-persistent-pdo
make probe-runtime-isolation
make bench-runtime-longevity
make bench-runtime-concurrency
make bench-runtime-saturation
```

`make test-runtime-shift-ci` runs correctness-oriented probes without arbitrary millisecond thresholds. Benchmark targets regenerate raw JSON artifacts in `benchmarks/results/`.

## 16. Verified conclusions inside this perimeter

Within the exact implementation, versions and topology recorded in the raw artifacts:

- persistent workers eliminate repeated application graph construction and repeated PostgreSQL connection establishment; these two mechanisms are separable, and in this connection-bound synthetic world most SQL-touching latency reduction is already accessible by reusing the connection while rebuilding the application;
- under continuous closed-loop load, the same lifecycle benefit is workload-dependent and queueing-bound: FrankenPHP persistent throughput is only about 1.03–1.11× reconstruction for minimal W0, but 11.1–36.6× for PostgreSQL reads and 6.7–12.6× for transaction writes; adding queued concurrency to one persistent worker yields little extra read capacity while p95 grows;
- the persistence benefit is separable from the HTTP-server benefit by comparing rebuilt and persistent cells in the same worker runtime;
- persistent PDO under PHP-FPM reused one PostgreSQL backend across 12 measured requests while normal PDO used 12 backends, but this resource reuse does not make the application object graph persistent and does not remove session-state hygiene obligations;
- compiled DI retains value for reconstructed containers and cold starts, but hot-container persistence removes almost all per-request resolution cost for dynamic and compiled containers alike; in steady state the architectural container build/resolution pass is not executed at all;
- request identity, permissions, cache fragments, event buffers, callbacks, static state and SQL transactions demonstrably leak without cleanup;
- targeted reset and explicit request context both pass the same isolation probes as full reconstruction;
- targeted reset has a measurable but small lifecycle cost in this object graph;
- failed reset must make worker reuse unsafe; the verified operational path is a non-reusable 503 followed by worker retirement and supervisor-provided replacement, not continued service on the corrupted worker;
- memory growth must be monitored, but periodic recycling is not proof of isolation.
