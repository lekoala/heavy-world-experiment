# P0 audit — Heavy World Experiment lifecycle experiment

Reference commits audited on 2026-12-14:

| Repository | Branch | Commit |
|---|---|---|
| `lekoala/kaly-db` | `master` | `6ca6aa3f4171fdd3f037aa17ffe6ec0d60dc8e54` |
| `lekoala/kaly-tests` | `main` | `c9897e53de2b63f5d72689ae66c6f9a3e4a1071c` |
| `lekoala/kaly-mago` | `main` | `ebe2959b96bf652023d892a6843a4748c3e8b8e7` |

## kaly-db

### Already available

- A pinned native PDO handle is available through `Database::pdo()`.
- `Database::transactional()` implements a strict top-level callback transaction on the same handle.
- Rollback failure poisons the wrapper instead of silently exposing a transactionally suspect handle.
- PostgreSQL, SQLite and MySQL differences are documented rather than hidden.
- The optional query observer gives one event per executed statement or script without recording bound values.
- Native PostgreSQL capabilities are exposed explicitly where they cannot be portable.

### Missing for Heavy World

- No public nested transaction or savepoint primitive.
- `transactional()` deliberately refuses to run when a transaction is already open.
- No owner/depth model that lets application services use the same transaction API inside and outside a test-owned outer transaction.

### Technical limitations

- PDO does not expose portable transaction ownership or savepoint depth.
- PostgreSQL requires `ROLLBACK TO SAVEPOINT` after many SQL errors before the outer transaction can continue.
- MySQL DDL can commit implicitly; SQLite differs in locking and transaction modes. A portable transaction abstraction must not erase those differences.
- Direct PDO access remains an escape hatch and can bypass wrapper state.

### Necessary modification hypothesis

Heavy World needs an explicit opt-in nested transaction scope. The strict `transactional()` refusal is valuable for callers that expect top-level ownership, so the first prototype keeps a local `TransactionManager` rather than changing the existing contract blindly. Upstream extraction is justified only because every transactional service must compose correctly both in production and inside a test-owned transaction.

## kaly-tests

### Already available

- Explicit resource composition with `Scope::Worker` and `Scope::Test`.
- Worker resources are lazily acquired once per consuming worker and released at worker shutdown.
- Test resources may depend on Worker resources and are released after every case.
- Cleanup runs on success, assertion failure, exceptions and partial acquisition.
- A failing Test cleanup invalidates dependent Worker resources.
- Parallel workers already use persistent processes and report per-resource acquisition counts and timings.
- Targeted file, line, identity and filter selection exists.
- JSON and NDJSON execution reports exist.
- The PostgreSQL example already demonstrates worker preparation plus per-test transactions.

### Already sufficient for the first prototype

No runner hook or fixture framework is needed to express strategies A, B and C. The application can compose:

1. a Worker schema/database resource;
2. a Worker shared-world resource;
3. a Test isolation resource.

This preserves kaly-tests' independence from SQL, transactions and kaly-db.

### Missing or uncertain

- There is no public `Suite` scope. The experiment has not yet proven that one is necessary: Worker scope is the correct lifetime for a world owned by a worker connection.
- Parallel units are small internal batches, so several workers can acquire the same Worker resource type independently. That is correct for transaction ownership but multiplies world construction by worker count.
- There is no first-class fixture lifecycle metric. Heavy World currently writes its own per-worker metrics during resource release.
- Scheduling by suite locality may matter for very large suites, but the current prototype must measure before proposing scheduler changes.

### Necessary modification hypothesis

No upstream modification is justified yet. The first upstream candidate, if measurements require it, is a way to make fixture lifecycle counts visible in reports. A Suite scope or scheduler change should not be introduced before that evidence exists.

## kaly-mago

### Already available

- Independent configurable lint rules with exact diagnostic corpora.
- Optional analyzer plugins for framework-specific semantics.
- PHPUnit and kaly-tests redundant-assertion integrations are deliberately separate.
- Documentation already requires native Mago capabilities and semantic resolution to be inventoried before custom analysis.

### Missing for Heavy World

- No rule detects a configured shared-fixture operation called from a per-test lifecycle context.
- Existing rules are mostly syntax/argument-policy rules; lifecycle scope recognition requires a precise model of PHPUnit `setUp()`/`setUpBeforeClass()` and kaly-tests resource scopes or closures.

### Technical limitations

- Mago cannot know that a method is expensive or how often it runs dynamically.
- Indirect and dynamic calls cannot be covered honestly.
- A rule must use explicitly configured methods and must document false negatives.
- kaly-tests does not currently expose hook names such as `beforeEach`/`beforeAll`; analysis must therefore target its actual definition/resource model rather than inventing hooks.

### Necessary modification hypothesis

A configurable `FixtureScopeRule` is justified, but only for statically resolvable direct calls. It should initially cover explicit lifecycle shapes that can be recognized precisely, and report unsupported contexts as undocumented rather than guessing.

## Prototype evidence already obtained

Before upstream extraction, the local prototype ran on PostgreSQL 14.25 with PHP 8.4.15, one worker, profile Small and 25 scenarios:

| Strategy | Result | World builds | Seed SQL | Test SQL | Transaction SQL | Wall time |
|---|---:|---:|---:|---:|---:|---:|
| A — rebuild per test | 25/25 passed | 25 | 42,050 | 166 | 29,225 | about 10.3 s |
| B — shared, unisolated | 21/25 passed, order-dependent | 1 | 1,682 | 166 | 1,316 | about 0.54 s |
| C — shared, savepoints | 25/25 passed | 1 | 1,682 | 166 | 1,316 | about 0.80 s |

These are single-run local measurements, not benchmark conclusions. They already show the structural invariant: strategy C preserves correctness while replacing 25 world constructions with one. Strategy B is faster but invalid because four isolation-sensitive scenarios fail.

## API decisions still requiring experimentation

1. Should kaly-db expose a separate nested-transaction type or an explicit variant of `transactional()`?
2. How should ownership and depth be represented when a caller uses the native PDO handle directly?
3. Should cleanup failure make a transaction scope unusable in the same way as top-level rollback failure?
4. Does Heavy World need first-class metrics in kaly-tests, or is application-owned metrics emission enough?
5. Which lifecycle contexts can FixtureScopeRule recognize without reconstructing PHP semantics inside kaly-mago?
