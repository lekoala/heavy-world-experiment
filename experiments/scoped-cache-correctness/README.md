# Scoped cache correctness (C1)

Does limiting a cache to a request or execution scope provide sufficient consistency guarantees? This experiment runs thirteen correctness scenarios against six invalidation policies on the same catalog/customer domain, measuring not only whether each policy is correct but what its correctness costs. The central architectural distinction it establishes: **the lifetime of a cache and the validity duration of its data are two different things** — scope bounds the first and says nothing about the second.

Reference artifact: `benchmarks/results/scoped-cache-correctness.json`. Structural gate: `php tests/assert-scoped-cache-correctness.php` — the verdict matrix is itself the contract.

## Policies

| Policy | Behavior |
| --- | --- |
| S0 none | No cache. The baseline; it must satisfy every correctness expectation. |
| S1 no invalidation | Scoped cache-aside, mutations never invalidate. Intentional negative control. |
| S2 stable facts only | Cache only explicitly stable reference data (categories). Mutable reads bypass. |
| S3 targeted invalidation | Write paths invalidate exactly the keys they affect, immediately. |
| S4 coarse invalidation | Write paths flush the whole namespace. |
| S5 transaction-aware | Targeted invalidation plus full disposal on rollback, wired at the transaction boundary. |

The store is cache-aside with negative results cached through an explicit sentinel: a missing value is a first-class entry, so `missing → create → read` exercises negative-result invalidation rather than a corner case. The transaction-aware policy is deliberately simple: invalidations are immediate (never deferred past commit), and rollback — full or to a savepoint — discards the entire cache. The wiring is application code at the transaction boundary, not a framework feature.

## The correctness matrix

| Scenario | S0 | S1 | S2 | S3 | S4 | S5 |
| --- | :-: | :-: | :-: | :-: | :-: | :-: |
| read → read | pass | pass | pass | pass | pass | pass |
| missing → create → read (negative) | pass | **fail** | pass | pass | pass | pass |
| read → update → read (read-your-writes) | pass | **fail** | pass | pass | pass | pass |
| read → delete → read (stale positive) | pass | **fail** | pass | pass | pass | pass |
| list → insert → list (membership) | pass | **fail** | pass | pass | pass | pass |
| count → mutation → count (derived) | pass | **fail** | pass | pass | pass | pass |
| write → cached read → rollback → read | pass | pass¹ | pass | **fail** | **fail** | pass |
| savepoint → write → read → rollback to savepoint | pass | pass¹ | pass | **fail** | **fail** | pass |
| permission → membership change → permission | pass | **fail** | pass | pass | pass | pass |
| read by email → update by id → read by email (alias) | pass | **fail** | pass | pass | pass | pass |
| read by email → delete by id → read by email (alias) | pass | **fail** | pass | pass | pass | pass |
| negative read by id → explicit-id creation → read by id | pass | **fail** | pass | pass | pass | pass |
| stable fact reuse | pass | pass | pass | pass | pass | pass |

¹ S1 passes the post-rollback check by accident, not by correctness: since writes never invalidate, the cache never observes the transactional write at all, so rollback has nothing to contradict. But the two correctness questions are distinct, and the artifact keeps them separate (`insideTxCorrect`): inside the transaction, S1 serves the pre-write value — it fails read-your-writes within the boundary even where it passes after it. S3/S4/S5 all see their own writes inside the transaction; only their post-rollback behavior differs. A policy cannot be repaired by being blind.

Informational rows (freshness observations, not pass/fail contracts):

- **read → external committed mutation → read**: uncached reads (S0, and mutable reads under S2) see the external commit immediately; every caching policy serves the scope-local snapshot. A scoped cache trades freshness for within-scope consistency — this is the defining limitation of the scope boundary, not a defect of any invalidation policy.
- **scope A → scope B, same process**: isolated scopes never leak. Sharing one cache object across scopes demonstrably leaks the stale value for every caching policy (negative control). *A request boundary is a lifetime boundary, not automatically a consistency boundary*: consistency holds only because each scope owns its cache exclusively.

## Findings

1. **Invalidation is what makes a cache correct, and the matrix proves the scenarios actually exercise staleness.** S1 fails every committed-mutation scenario — negative cached results, positive entries, collection membership, derived counts and authorization decisions alike. If S1 ever passed one, the scenario would be vacuous; the assertion gate contracts this.

2. **Rollback is the failure that justifies transaction awareness.** S3 and S4 are correct for every committed mutation yet poison the cache with abandoned transactional state: entries read inside a rolled-back transaction reflect values that never existed in the committed world (`reflectsRolledBackState: true`). Savepoint rollback reproduces the same failure through nested recovery. S5 passes both scenarios — at a measured price: 1 entry discarded on rollback in these minimal cells, and in a warm cache the disposal cost is the whole cache. Correctness under rollback is not a refinement of invalidation; it is a different guarantee with a different cost structure.

3. **Coarse invalidation costs measurably more for the same correctness.** In `read → update → read` with two unrelated entries warm: S3 performs 1 invalidation, discards 0 unaffected entries, and the cell executes 8 queries; S4 performs 3 invalidations, discards 2 unaffected entries, and pays one extra re-read (9 queries). Both are correct; the difference is pure maintenance work — cache entries destroyed and re-fetched for no correctness benefit. The gap grows with cache warmth and mutation frequency, not with demand volume.

4. **S2 is correct because it does almost nothing.** Zero cache hits on mutable reads, hits only on stable facts. This is not a criticism but the precise statement of what correctness-by-abstention buys: the only safe scoped cache without invalidation is one that never caches mutable data. The honest version of S1 in real applications is usually exactly this — plus the parts where developers forgot which data is mutable.

5. **Invalidation must follow the semantic dependencies of the data, not the keys of the writing method.** The same customer is cached under two paths — `customer:42` and `customerByEmail:alice@example.com` — and a first version of this experiment invalidated only the key the writing method itself used. Every supposedly correct policy then served stale data through the alias path, *including the transaction-aware one, with no transaction involved*. The fix is structural, not local: the write path discovers every alias it affects (`UPDATE ... RETURNING email`), because the set of affected keys is a property of the data, not of the writing method's convenience. This is the concrete cost hidden inside "targeted invalidation": correctness requires knowing every read path that can materialize the mutated fact. The three alias scenarios (`aliasUpdateRead`, `aliasDeleteRead`, `missingIdCreateRead`) are now first-class matrix rows, and the negative-id case demonstrates the symmetrical trap: an explicit-id insert (imports, migrations) can collide with a negative entry cached before creation — sequence-generated ids cannot, which is an accident of key allocation, not a guarantee.

6. **Negative results are entries.** `missing → create → read` fails under S1 and requires `createCustomer` to invalidate the negative email key — creation is a mutation of a negative cached fact. Write paths that enumerate only positive keys silently keep serving "does not exist" for things that now do.

7. **Authorization decisions are derived data.** The permission check (`canPurchase` derived from `products.active`) goes stale exactly like a count or a list. Nothing about a boolean decision makes it more cacheable than the rows it derives from.

## The Doctrine identity map is itself an S1-like scoped cache

The probe (`doctrineIdentityMapProbe` in the artifact) attaches an EntityManager to the same schema, reads a `Customer` entity, mutates the row through an independent committed connection, and reads again:

- repeated reads return the *same instance* (`sameInstanceAcrossReads: true`) — no second query, no re-examination of the row;
- the entity reflects the **stale** pre-mutation state after the external commit (`staleAfterExternalCommit: true`);
- only `$em->clear()` produces a fresh read, in a **new instance** (`freshAfterClear`, `newInstanceAfterClear`).

The identity/freshness matrix is completed by `refresh()`:

| Operation | PHP identity | Data refreshed |
| --- | :-: | :-: |
| repeated `find()` | kept | no |
| `refresh($entity)` | kept | yes |
| `clear()` then `find()` | new instance | yes |

All three rows are measured in the artifact. Note the precision this buys: the identity map is not equivalent to S1 — it also guarantees object identity and tracks managed modifications through the unit of work. What it shares with S1 is exactly one behavior: **staleness toward external writes**. Within its lifetime it is correct under the assumption that nothing mutates rows outside the manager's knowledge.

The divergence probe demonstrates why the two mechanisms must not be conflated: a Doctrine entity stored in an *additional* scoped cache survives `clear()` of the EntityManager — the cache keeps serving the original instance, now detached (`cachedInstanceIsDetached: true`) and holding a stale name, while the manager itself would re-fetch fresh state in a new instance. Two cache lifecycles layered on the same data diverge independently; each has its own invalidation contract, and neither knows the other exists. This is the measured argument against multiplying independent cache layers over managed entities.

Second — and this is the measurement discipline the experiment requires — read-your-writes correctness inside a Doctrine unit of work must not be attributed to any additional cache: the ORM already provides it through identity, and any layered cache inherits both that guarantee and that blindness.

## The five-layer observation model, applied

The matrix sits at the cache boundary layer of the model established in C0: application demand and SQL execution are both measured per cell (`sqlCount` in the artifact), and the correctness verdicts are the layer the other two cannot observe. A policy with a perfect hit rate can be incorrect; a policy that is always correct can cache almost nothing. Neither hit rate nor query count distinguishes them — only the correctness matrix does.

## Protocol

```
php bin/scoped-cache-correctness.php        # full matrix + doctrine probe
php tests/assert-scoped-cache-correctness.php
make bench-scoped-cache
```

One small world is seeded once; each cell creates its own entities with unique identities so cells cannot contaminate each other. Every scenario verifies against uncached SQL ground truth after the scripted sequence. Verdicts are deterministic: they are facts about which value was served, not timings. Environment-dependent durations are not part of the evidence.
