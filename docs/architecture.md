# Architecture

Heavy World Experiment is deliberately small: the application model exists to make fixture and transaction costs measurable, not to demonstrate a reusable framework.

## Domain and fixture construction

The reference world is a deterministic commerce/stock model built through real services. Fixture construction uses the same transactional boundaries and business invariants as the scenarios. There are no repository mocks, SQL fixture dumps or snapshot substitutions.

Monetary amounts use integer minor units. Generated references are deterministic so equivalent runs can be compared structurally.

## Resource ownership

The lifecycle is expressed with the existing kaly-tests resource model:

| Resource | Scope | Owns |
|---|---|---|
| `WorldSchema` | Worker | One physical PostgreSQL schema, connection and outer transaction lifecycle |
| `SharedWorld` | Worker | Construction of the deterministic reference world |
| `WorldCase` | Test | Savepoint isolation and rollback for one case |
| `CommittedWorld` | Worker | Separate committed data for visibility and locking probes |

This separation is the central architectural constraint: expensive work executes when its inputs change, not once per test by habit. Worker resources are reused inside one worker; test resources never share mutable state accidentally.

## Strategies

| Strategy | Lifecycle | Expected verdict |
|---|---|---|
| A | Rebuild the world inside every test transaction | Correct but expensive |
| B | Share one committed world without isolation | Invalid counterexample; failures are evidence |
| C | Share one worker-owned uncommitted world and isolate cases with savepoints | Correct with predictable structural cost |

Strategy C depends on explicit nested transaction ownership from `Kaly\Db\TransactionManager`. Services can keep their production transaction boundaries while the test harness owns the outer transaction.

## Transaction ownership experiment

Application services depend on the local `TransactionBoundary` contract rather than directly naming the transaction manager. This is an experimental composition point, not a new upstream abstraction. `NestedTransactionBoundary` preserves the reference behavior: every service boundary enters the transaction manager and nested scopes use savepoints. The transaction-cost experiment adds two local alternatives:

- `ParticipatingTransactionBoundary` (T2): nested participants join an existing transaction without a savepoint, while depth-zero public operations still start one;
- `NativeSqlTransactionBoundary` (T3): a narrow whitelist of operations proven to be one atomic SQL statement executes without explicit transaction control, while all other operations use T2 ownership.

The existing application suites still construct services through the T1 boundary, so their reference behavior remains unchanged unless an experiment explicitly selects another variant.

## Instrumentation

`MeteredPdo` counts and categorizes transaction-control statements at the driver boundary. `SqlMetrics` observes application SQL through kaly-db. `TransactionTaxRecorder` attributes transaction control to fixture construction, test isolation and business operation paths, records control duration, explicit transaction lifetime and savepoint scope lifetime. Benchmark artifacts record structural counts separately from environment-dependent timings.

The instrumentation intentionally does not become a general kaly-db or kaly-tests API. Heavy World experiments must first demonstrate which facts are needed before upstream abstractions are proposed.

## Static prevention

The `kaly/fixture-scope` Mago rule is configured for `WorldSeeder::seed`. `static/fixture-scope-probe.php` is a permanent negative probe: it places the operation in a per-test lifecycle and suppresses the expected warning precisely. If the rule stops detecting that placement, analysis fails through the unfulfilled expectation.

## Parallelism

Each worker owns an independent schema, connection and reference world. Parallel correctness therefore does not depend on shared mutable state. The cost model is explicit: more workers can reduce wall time only when per-case work amortizes duplicated worker-scope seed work.

## Cross-process isolation experiment

The cross-process experiment reuses the same schema, domain services, profiles and seeder. It does not add a second application model. Its additional ownership boundaries are deliberately explicit:

| Resource | Owner | Owns |
|---|---|---|
| PHP HTTP server | One Playwright worker fixture or benchmark cell | Independent PostgreSQL connections outside the test runner |
| Committed reference world | `CrossProcessManager` during worker setup | Initial service-built world |
| Reference snapshot | `CrossProcessManager` | Hard-coded mutable-table copies or a PostgreSQL template database |
| Clean-world request | Playwright test fixture or benchmark scenario | One explicit restoration decision before a scenario |
| Browser state | Native Playwright browser contexts | Per-scenario cookies, storage and document state |

The mutable SQL perimeter is fixed to the nine commerce tables in `schema.sql`. `world_dirty`, `world_reference_sequences` and `ref_*` tables are metadata and never part of the mutable snapshot. Statement-level BEFORE dirty triggers cover insert, update, delete and truncate. They are suppressed only inside the row-restoration transaction through a transaction-local setting. Writers take a shared transaction-scoped advisory lock in the trigger before acquiring ordinary row-level write locks; dirty checks and restoration take the exclusive form so an active marked writer cannot be treated as invisible clean state. PostgreSQL nevertheless acquires ordinary write table locks before BEFORE statement triggers run. That table-lock ordering is compatible with ordered DELETE restoration but fundamentally conflicts with TRUNCATE restoration when a new writer starts during restoration. R3/R4 therefore require quiescent writers or an external scheduler; trigger-only advisory coordination does not make concurrent TRUNCATE restoration safe.

The P0 restoration experiment keeps R0 (ordered DELETE plus runtime verification) as the default reference and exposes R1-R4 as explicit variants. R3/R4 use one bounded multi-table `TRUNCATE ... RESTART IDENTITY` without `CASCADE`; R2/R4 omit repeated runtime content verification while exhaustive content equivalence remains in the dedicated correctness suite. R4 is the measured high-performance combination for the controlled single-worker lifecycle with quiescent writers, not the unconditional default for every environment.

PostgreSQL sequences have an explicit next-value contract: increments caused by rolled-back transactions are outside the isolation contract because they are not transactional and cannot be tracked by a transactional data marker. Snapshot capture derives the reference next value from `last_value`, `is_called` and `increment_by`; restoration uses transactional `ALTER SEQUENCE ... RESTART` in the same transaction as row restoration. Exact internal sequence catalog state is deliberately not restored. In return, failure after sequence restoration rolls back row and sequence restoration together.
