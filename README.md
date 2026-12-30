# Heavy World Experiment

Testing real applications without paying for unnecessary work.

**36.1×**
Measured integration test speedup

**57 → 1**
Fixture world constructions

**50/50**
Passing integration scenarios

**0**
Repository mocks

Same database. Same services. Same business invariants. Less unnecessary work.

**Start here: [What Heavy World Taught Us](docs/overview.md)** — the measured phase narrative in a three-minute read. For the practical architectural synthesis, evidence map and developer checklist, read [The Cost of Work You Didn't Need to Do](docs/synthesis.md). The polished public entry point is the [GitHub Pages site](https://lekoala.github.io/heavy-world-experiment/).

Initial experiment — PostgreSQL 18.7, small profile, single worker. Raw reproducible benchmark results are available in [`benchmarks/results/`](benchmarks/results/).

## Purpose

Heavy World Experiment is an empirical laboratory for integration testing architecture. Kaly is the current technical support, not the object being promoted: the questions and measurements should remain useful to teams using Symfony, Laravel, Doctrine or another runtime.

The experimental map is now broader than the original fixture-lifecycle axis:

| Experiment | Question studied | Current state |
|---|---|---|
| Fixture lifecycle | How much does unnecessary fixture reconstruction cost? | First measured experiment |
| Parallelism | When do additional workers become counter-productive? | Initial measured evidence |
| Transaction cost | Which transaction boundaries are really necessary? | Measured experiment |
| Cross-process isolation | Which committed-world restoration lifecycle fits each mutation workload? | Measured experiment plus P0 restoration consolidation |
| Query cost | How can SQL work amplification be detected? | Measured experiment |
| Query plans | How can data-access strategies be protected? | Measured experiment |
| Runtime shift | Which costs and obligations move when the application survives across requests? | Measured experiment |
| Concurrency tax | What does it cost to retain, wake and re-register concurrent socket watchers — when does database I/O itself block application concurrency, and can a generalist framework use Fiber-native I/O without becoming asynchronous? | Economics, server-shaped Bootgly probe, blocking-work, real-workload deployment, Kaly portability and native-runtime cost-floor transfer measured |
| Coordination tax | What happens when efficient operations contend for shared state? | Measured experiment |
| Representation tax | What does the shape of the same correct read result cost? | Measured experiment |
| Rigor and guarantee propagation | What does it cost to establish, preserve and evolve correctness guarantees? | Feasibility prototype plus measured propagation experiment |
| Observation tax | What does measurement cost, distort and reveal? | Feasibility probe measured; focused follow-up not yet run |
| Validation economics | How can developers and agents obtain sufficient validation evidence without unnecessary work or weakened guarantees? | Measured experiment ([public report](docs/validation-economics.md), [evidence](experiments/validation-economics/README.md)) |
| Moving World | Which development artifacts remain valid when the application revision changes? | P1/P2 measured experiment ([public report](docs/moving-world.md), [evidence](experiments/moving-world/README.md)) |
| Concurrent development | What does it cost to keep correctness evidence current while the integration target changes? | P4a adapter, corpus qualification and one small mechanics probe implemented; no workflow matrix or economic recommendation yet; P4b deferred ([public status report](docs/concurrent-development.md), [protocol](experiments/concurrent-development/README.md)) |

No conclusion is published for an axis without measured artifacts. Results must distinguish measurements from extrapolations, preserve counterexamples and keep business invariants constant across compared strategies.

## Reproduce the first experiment

Requirements: PHP 8.4+ with `pdo_pgsql`, Composer and Docker Compose. The optional `pcntl` extension is needed only for the synchronized concurrency probes; those probes report an explicit skip when it is unavailable.

```sh
git clone https://github.com/lekoala/heavy-world-experiment.git
cd heavy-world-experiment
composer install
docker compose up -d --wait
make check
make bench-check
```

`make check` runs lint, static analysis, the transactional integration suite, committed-world probes and failure-injection probes. `make bench-check` runs one small benchmark pass over the three strategies and validates structural invariants rather than arbitrary timing thresholds.

For the published artifacts:

```sh
make bench-matrix    # three iterations, small profile, one worker
make bench-scale     # single-run standard/heavy strategy-C scale probes
make bench-parallel  # single-run four-worker A/C comparison
```

The cross-process restoration variants, sequence probes and concurrency probes are PHP-only and are included in `make check`. Browser lifecycle evidence additionally requires Node.js and Chromium:

```sh
make bench-cross-restoration  # R0-R4 restoration matrix plus deterministic structural assertions
make bench-cross-restoration-heavy  # reduced-cycle Heavy scaling probe
make probe-cross-concurrency  # synchronized concurrency probe artifact
make bench-cross-dirty        # current BEFORE-trigger overhead probe
make test-transaction-cost    # transaction correctness/failure matrix
make probe-transaction-cost   # transaction correctness artifact
make bench-transaction-cost   # Small+Standard transaction-cost matrix
make bench-coordination-tax   # concurrent contention, lock-scope and retry matrix
make bench-concurrency-tax    # PHP 8.5 control plus PHP 8.6 stream_select/Io\Poll watcher matrix
make bench-concurrency-economics # cardinality × activity density × lifetime watcher economics matrix
make bench-bootgly-concurrency   # external-client Bootgly Select versus Poll/epoll server matrix
make bench-real-site-concurrency # blocking PDO versus Fiber-native PostgreSQL transfer matrix
make bench-real-workload-transfer # mixed-workload deployment shapes, worker fan-out and cost-per-request matrix
make bench-kaly-portability # Kaly framework portability, static control, isolation and code-surface matrix
make probe-native-poll-kaly # native Io\Poll Kaly prototype correctness smoke
make bench-native-runtime-economics # same-application native/Bootgly/Hibla/PHP-FPM blocking-PDO economics matrix
make bench-representation-tax   # canonical read representation, projection and retention matrix
make bench-guarantee-propagation # guarantee propagation, contract evolution and diagnostic-value matrix

make setup-js
make check-cross       # PHP checks plus Playwright correctness, shuffle, negative-control and retry probes
make bench-cross-check # repeated HTTP matrix plus deterministic structural assertions
make bench-cross-browser
```

The PHP-only `make check` does not install or require Playwright.

The Docker Compose service exposes PostgreSQL on `127.0.0.1:55432` with database `heavy_world_test`, user `heavy` and password `heavy`. Override `HEAVY_WORLD_DSN`, `HEAVY_WORLD_USER` and `HEAVY_WORLD_PASSWORD` for another disposable database. For the real-site concurrency harness, a non-default endpoint must be backed by a locally inspectable Docker container passed as `--postgres-container`, because database CPU attribution is mandatory. Never point the experiment at a non-disposable database: workers create and drop schemas, and strategy B intentionally mutates committed data.

## Strategies

- **A**: rebuild the reference world inside every test transaction — correct, but unnecessarily expensive;
- **B**: seed one committed shared world without isolation — an intentional invalid counterexample;
- **C**: seed one shared world inside a worker-owned outer transaction and isolate each case with a savepoint.

Strategy B is kept because negative evidence matters: it reproducibly fails isolation-sensitive scenarios and must never be presented as a valid fast alternative.

## Evidence and documentation

Entry points:

- [docs/overview.md](docs/overview.md) — short measured-phase narrative and boundary-alignment checklist;
- [docs/synthesis.md](docs/synthesis.md) — cross-phase architectural synthesis, practical playbooks, evidence map and research gaps;
- [docs/findings.md](docs/findings.md) — verified conclusions index with validity conditions and evidence links;
- [GitHub Pages](https://lekoala.github.io/heavy-world-experiment/) — public polished entry point and illustrated phase reviews.

Measured phases and major experiments:

- [experiments/fixture-lifecycle/README.md](experiments/fixture-lifecycle/README.md) — detailed first experiment report;
- [experiments/cross-process-isolation/README.md](experiments/cross-process-isolation/README.md) — committed-world restoration across HTTP and process boundaries;
- [experiments/transaction-cost/README.md](experiments/transaction-cost/README.md) — transaction ownership, savepoint recovery, native SQL atomicity and tolerant imports;
- [experiments/doctrine-unit-of-work/README.md](experiments/doctrine-unit-of-work/README.md) — Doctrine unit-of-work atomicity, the `wrapInTransaction` savepoint tax, nested-service costs and the experimental close-on-error boundary;
- [experiments/query-cost/README.md](experiments/query-cost/README.md) — structural query-work regression contracts, growth classification and diagnostic validation;
- [experiments/query-plans/README.md](experiments/query-plans/README.md) — planner access-strategy contracts, legitimate sequential scans and index inadequacy;
- [experiments/infra-sensitivity/README.md](experiments/infra-sensitivity/README.md) — infrastructure latency as a transversal sensitivity dimension;
- [experiments/e2e-preparation/README.md](experiments/e2e-preparation/README.md) — the preparation tax of end-to-end scenarios, navigation depth and HTTP preparation;
- [experiments/parallel-e2e/README.md](experiments/parallel-e2e/README.md) — parallelization speedup versus suite quality, fixture-cost multiplication and latency overlap;
- [docs/runtime-shift.md](docs/runtime-shift.md) — persistent PHP runtimes, explicit isolation, reset contracts and dependency-injection amortization;
- [docs/concurrency-tax.md](docs/concurrency-tax.md) — public concurrency synthesis: efficient waiting as cost transfer across primitive, economics and server-shaped evidence;
- [docs/real-workload-deployment.md](docs/real-workload-deployment.md) — practical deployment guidance for PHP-FPM/PDO, persistent blocking workers and Fiber-native PostgreSQL pools;
- [docs/application-portability.md](docs/application-portability.md) — measured Kaly application portability: identical business code across blocking/Fiber database adapters, static framework-cost control, deliberate interleaving isolation, qualitative code-surface evidence and the native `Io\Poll` adapter prototype;
- [docs/native-runtime-economics.md](docs/native-runtime-economics.md) — same-application native `Io\Poll`/Bootgly/Hibla/PHP-FPM blocking-PDO economics: CPU, memory, wait serialization and worker fan-out;
- [experiments/concurrency-tax/README.md](experiments/concurrency-tax/README.md) — socket-watcher retention, wakeup, churn, memory and descriptor-overflow feasibility evidence for `stream_select()` and PHP 8.6 `Io\Poll`;
- [experiments/concurrency-economics/README.md](experiments/concurrency-economics/README.md) — measured cardinality/activity/lifetime break-even regimes and additive cost accounting for socket watchers;
- [experiments/bootgly-concurrency/README.md](experiments/bootgly-concurrency/README.md) — server-shaped Bootgly evidence with external clients: cardinality-dependent Select scan cost, no dense winner and high-churn reversal;
- [experiments/real-site-concurrency/README.md](experiments/real-site-concurrency/README.md) — blocking PDO versus Fiber-native PostgreSQL transfer evidence, real-workload worker/pool economics and Kaly application portability: serialized waits, database fan-out, CPU/pool bounds, exact write accounting, static framework cost, interleaving isolation and native-runtime economics;
- [experiments/coordination-tax/README.md](experiments/coordination-tax/README.md) — concurrent business-operation goodput, lock scope, transaction shape and deadlock retry economics;
- [experiments/representation-tax/README.md](experiments/representation-tax/README.md) — relational, transfer, materialization, transformation and memory-retention costs of canonical read representations.

Cross-cutting and active work:

- [experiments/rigor-tax/README.md](experiments/rigor-tax/README.md) — validation, coercion, fallback, analyzer confidence and filesystem guarantee feasibility evidence;
- [experiments/guarantee-propagation/README.md](experiments/guarantee-propagation/README.md) — end-to-end guarantee propagation, contract-evolution ripple and diagnostic relevance;
- [experiments/observation-tax/README.md](experiments/observation-tax/README.md) — observation cost, fidelity, evidence availability and instrumentation distortion feasibility evidence;
- [experiments/validation-economics/README.md](experiments/validation-economics/README.md) — editing-loop validation economics: preparation amortization as a batching property, selection evidence structure and advisory boundaries (measured; [public report](docs/validation-economics.md));
- [experiments/moving-world/README.md](experiments/moving-world/README.md) — reference-artifact validity across application revisions, invalidation strategies, break-even arithmetic and incomplete-perimeter negative controls (P1/P2 measured; [public report](docs/moving-world.md));
- [experiments/concurrent-development/README.md](experiments/concurrent-development/README.md) — P4a evidence-maintenance adapter, frozen corpus, independent qualification and single mechanics probe; the full workflow matrix and P4b development-rework experiment remain unmeasured.

Repository mechanics and raw evidence:

- [docs/architecture.md](docs/architecture.md) — resource, transaction and instrumentation ownership;
- [benchmarks/methodology.md](benchmarks/methodology.md) — measurement rules and limits;
- [benchmarks/results/](benchmarks/results/) — raw measured JSON artifacts;
- [docs/audit.md](docs/audit.md) — initial upstream capability audit.

## Agent skill for large PHP applications

[skills/heavy-world/](skills/heavy-world/) contains a coding-agent skill that distills the laboratory's measured findings into directly usable guidance: editing-loop validation economics, fixture lifecycles, transaction boundaries, SQL demand and representation, caching discipline, coordination under contention, guarantee ownership and observation discipline. Copy it into your agent's skills directory to give it access to the verified conclusions and their validity conditions when working on a large PHP application. The skill teaches checking validity perimeters before transplanting conclusions — it is measured knowledge, not universal laws.

## Lifecycle model

Expensive work has an explicit owner:

1. `WorldSchema` is a worker resource and owns one physical schema/connection pair;
2. `SharedWorld` is a worker resource and owns reference-world construction;
3. `WorldCase` is a test resource and owns only per-case isolation;
4. committed multi-connection probes use a separate `CommittedWorld` resource and do not participate in shared transactional isolation.

The frequency of world construction therefore matches the frequency at which its inputs change: once per worker for reference scenarios, once per test only when a strategy explicitly chooses per-test reconstruction.

## Static prevention

`mago.toml` activates the opt-in `kaly/fixture-scope` diagnostic for `WorldSeeder::seed`. `static/fixture-scope-probe.php` contains an intentionally wrong per-test placement with a scoped `@mago-expect`; if the analyzer stops recognizing that placement, the unfulfilled expectation fails `make analyze`.

## License

MIT — see [LICENSE](LICENSE).
