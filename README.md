# Heavy World

Heavy World is a reproducible PostgreSQL integration-testing experiment for the Kaly ecosystem.

It builds a deterministic commerce/stock reference world through real application services, then compares three fixture lifecycles:

- **A**: rebuild the world inside every test transaction;
- **B**: seed one committed shared world without isolation (intentionally incorrect);
- **C**: seed one shared world inside a worker-owned outer transaction and isolate each case with a savepoint.

The project is deliberately small. It is not a fixture framework, a scenario DSL or a universal lifecycle engine.

## Requirements

- PHP 8.4+ with `pdo_pgsql`;
- a disposable PostgreSQL database;
- Composer.

The Docker Compose file exposes PostgreSQL on `127.0.0.1:55432`:

```sh
composer install
docker compose up -d --wait
```

Defaults are database `heavy_world_test`, user `heavy` and password `heavy`. Override them for another disposable database:

```sh
export HEAVY_WORLD_DSN='pgsql:host=127.0.0.1;port=5432;dbname=heavy_world_test'
export HEAVY_WORLD_USER=heavy
export HEAVY_WORLD_PASSWORD=heavy
```

Never point the experiment at a non-disposable database: every worker creates and drops schemas, while strategy B intentionally mutates committed data.

## Validation

```sh
make test-a              # correct but expensive: one world construction per case
make test-b              # expected to fail: shared committed world without isolation
make test-c              # correct shared transactional world, 50 scenarios
make test-committed      # true-commit and multi-connection locking probes
make test-failure-matrix # setup/seed/case/teardown/final-cleanup failure probes
make analyze             # Mago, including the permanent fixture-scope probe
make check               # lint + analysis + all correctness probes
make bench-check         # one benchmark pass + structural invariants (CI gate)
```

`test-b` is a counterexample, not a valid implementation target. Its failures are part of the evidence.

## Benchmarks

```sh
make bench        # one small-profile pass over A, B and C with one worker
make bench-heavy  # heavy-profile entry point (use intentionally; strategy A is very expensive)

php bin/benchmark-matrix.php \
  --profile=small --workers=1 --strategies=a,b,c \
  --iterations=3 --out=benchmarks/results/matrix-small-w1.json
```

Measured results and their exact environment are in `benchmarks/results/`; interpretation is in [docs/report.md](docs/report.md). Raw JSON is the source of truth. Do not compare runs produced with different test suites, profiles, dependency revisions, PostgreSQL versions or worker counts.

## Lifecycle model

Expensive work has an explicit owner:

1. `WorldSchema` is a worker resource and owns one physical schema/connection pair;
2. `SharedWorld` is a worker resource and owns the reference-world construction;
3. `WorldCase` is a test resource and owns only per-case isolation;
4. committed multi-connection probes use a separate `CommittedWorld` resource and do not participate in the shared transactional isolation model.

This is why the frequency of world construction matches the frequency at which its inputs change: once per worker for the reference scenarios, once per test only when the test itself chooses strategy A.

## Static prevention

`mago.toml` activates the opt-in `kaly/fixture-scope` diagnostic for `WorldSeeder::seed`. `static/fixture-scope-probe.php` contains an intentionally wrong per-test placement with a scoped `@mago-expect`; if the analyzer stops recognizing that placement, the unfulfilled expectation fails `make analyze`.

## Parallelism

Worker scope means what it says: each worker owns its own schema and reference world. Parallelism is correct because schemas and connections are independent, but it multiplies seed work. For cheap per-case tests, adding workers can therefore be neutral or slower even when the suite remains correct. See [docs/report.md](docs/report.md) for measurements and scheduling implications.
