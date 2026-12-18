# Coordination tax experiment

## Verdict

The cost of coordination is not determined by individual operation efficiency alone. It depends on which rows concurrent business operations need, how long those rows remain locked, and how failures are retried.

In the measured PostgreSQL workload, holding stock-row locks across 2 ms of controlled application work did not materially reduce goodput when operations were uniformly distributed across the catalogue. The same work reduced goodput by approximately half on eight-worker popular-product contention and by more than half on a single hot stock row. Lock-scoped work therefore becomes a global throughput cost only when the lock is actually contended.

Automatic deadlock retries are not a free recovery mechanism. In the adversarial opposing-order workload, retries recovered additional orders but consumed so much repeated work that measured goodput did not recover proportionally; many operations still exhausted the four-attempt budget. Retries are a correctness and availability mechanism whose economic cost must be measured, not a transparent scalability fix.

T1/T2/T3 preserve their established structural differences under concurrency: T1 still emits nested savepoint control, T2 removes it, and T3 additionally reduces inventory SQL through native atomicity. The contention measurement suggests a modest favorable direction for T3 in lock-scoped popular-product cells, but two repetitions are not sufficient evidence for a general timing ranking. Lock-scope effects are much larger and more consistent than transaction-architecture timing differences.

## Question

What happens when several business executions must really coordinate?

Earlier phases measured isolated execution cost, transaction topology and runtime saturation. This phase instead measures the economic behavior of concurrent order placement when PostgreSQL row locks are the coordination mechanism.

The tested hypothesis was:

> An application whose requests are individually more efficient can still have lower global throughput if it holds locks too long or creates more contention.

## Artifacts and reproduction

Measured artifacts:

- [../../benchmarks/results/coordination-tax.json](../../benchmarks/results/coordination-tax.json) — full two-repetition matrix;
- `benchmarks/results/ci-coordination-tax.json` — probe-sized CI artifact when the CI gate has run locally; it is intentionally ignored by git.

Reproduce on a disposable PostgreSQL database:

```sh
docker compose up -d --wait
composer install
make bench-coordination-tax-ci   # structural probe gate
make bench-coordination-tax      # published matrix
```

The published artifact records PHP, PostgreSQL, dependency versions, CPU core count, worker counts, profile, PostgreSQL `deadlock_timeout`, `lock_timeout`, `statement_timeout` and default isolation. CPU measurements cover the PHP benchmark parent and child processes, not the PostgreSQL server.

## Protocol

Every worker is an independent child PHP process with its own PostgreSQL connection. Workers connect, publish their PostgreSQL backend pid and wait on a common start barrier. The measured wall clock starts only after all workers are ready, so process startup and connection establishment are outside the measured cell. Each worker executes a deterministic round-robin share of business operations.

The fixture world is built through real services. It contains no initial order backlog: 50 products, one warehouse and eight customers in the full profile. Stock is deliberately abundant, so the workload isolates lock coordination and deadlock failure rather than insufficient-stock business failure. Between cells, workload-generated rows are removed and stock rows are restored to the baseline captured immediately after seeding. Correctness is then verified externally against successful operation counts, quantities, lines, movements, unique references and `reserved <= on_hand`.

Three contention distributions use single-line orders:

| Distribution | Meaning |
|---|---|
| `uniform` | operations spread deterministically over all products; low row contention |
| `popular` | 80 percent of operations target two popular products; moderate concentrated contention |
| `hot` | every operation targets the same product; maximal single-row contention |

Three transaction-duration shapes compare where equivalent controlled CPU work happens:

| Shape | Meaning |
|---|---|
| `baseline` | no controlled application work; short-transaction reference, but not the same offered-work control because it also removes the work's arrival delay |
| `outside` | 2 ms of controlled CPU work before the business transaction starts, repeated on every retry attempt |
| `inside` | the same 2 ms of controlled CPU work runs after stock-row lock acquisition and before commit through the coordination query observer after a successful critical stock-reservation statement completes |

The observer hook is experimental instrumentation. It does not change business invariants, stock arithmetic or transaction ownership; it only makes transaction duration explicitly controllable.

The architecture matrix uses the popular-product distribution at eight workers and compares:

- **T1** — nested inventory participation uses savepoints;
- **T2** — nested inventory participation joins the enclosing transaction;
- **T3** — T2 plus native single-statement inventory atomicity where applicable.

The retry matrix is deliberately adversarial. `pair-hot` orders contain the same two products in opposite order (A,B versus B,A), maximizing deadlock probability. It is an upper-bound coordination stressor, not a representative retail mix. Because PostgreSQL deadlock detection serializes this workload, retry cells use one quarter of the operations (18 in the published matrix, minimum eight). The retry policy retries only SQLSTATE `40P01`/`40001`, at most four total attempts, with no backoff. Retrying the same deterministic reference is safe here because only deadlock/serialization failures are retried and those transactions are rolled back before commit.

Odd repetitions execute the matrix forward and even repetitions in reverse to reduce fixed-order bias. Each repetition uses a fresh schema.

## Metric semantics

- **Goodput** is successful business operations per measured wall second, not HTTP throughput and not merely completed attempts.
- **Operation latency** includes controlled outside work and every retry attempt.
- **`firstAttemptMs`** excludes retry attempts.
- **`transactionMsEstimate`** is the measured service-call duration summed over attempts. It is not a driver-level BEGIN-to-COMMIT timer, but it is the application-visible duration in which transaction work occurs.
- **`retryMs`** is the sum of all post-first attempt durations, including the final successful retry attempt. It therefore measures the work consumed by the retry mechanism, not only provably wasted work.
- **`operationsRecoveredByRetry`** counts successful operations that needed at least one retry; **`operationsFailedAfterRetries`** counts operations that still failed after at least one retry.
- **Critical statement duration** is measured exactly by the query observer for conditional stock-reservation statements. It includes lock acquisition waiting plus statement execution, not pure lock waiting.
- **`pg_stat_activity` samples** are secondary evidence. The parent samples worker backends every 5 ms; short waits can be missed or misattributed and the sampling itself adds database load. The sampled milliseconds value is not a strict lower bound.
- SQL and retry durations are summed across concurrent workers and can exceed wall time.

## Correctness evidence

The artifact assertion requires, for every cell:

- every planned operation is observed exactly once;
- successful/failed operation, attempt and retry accounting is consistent;
- committed orders match successful operations;
- order-line quantities match successful reservation quantities;
- reserve movements match successful order lines;
- reserved-stock deltas match successful quantities;
- references remain unique;
- `reserved <= on_hand` remains true;
- every worker completes without stderr;
- controlled inside/outside work is actually observed in the shapes that declare it;
- the pair-hot workload exercises real PostgreSQL deadlocks and the retry policy records retry attempts; whether any operation is recovered is a measured result, not a structural invariant.

These are structural contracts. The CI gate does not assume that any timing ratio is stable across machines.

## Results

The published matrix contains 76 cell executions: two repetitions of 38 base cells. It was measured with PHP 8.4.15, PostgreSQL 18.7, eight local CPU cores, PostgreSQL `read committed` isolation and `deadlock_timeout = 1s`. The benchmark wall time was 85.1 s and PHP parent/child CPU time 73.9 s; these totals include process setup and all cells, not just measured post-barrier cell time.

### Lock scope matters only when the lock is contended

Mean values below average the two repetitions; critical SQL milliseconds are summed across concurrent workers within each cell before averaging.

| Distribution and workers | Outside goodput/s | Inside goodput/s | Inside penalty | p95 outside → inside | Critical SQL outside → inside |
|---|---:|---:|---:|---:|---:|
| uniform, 8 workers | 1371.6 | 1385.6 | none measured (inside 1.0% faster) | 6.65 → 7.12 ms | 13.1 → 14.3 ms |
| popular, 4 workers | 812.2 | 619.7 | 23.7% | 6.86 → 9.30 ms | 24.0 → 133.2 ms |
| popular, 8 workers | 1169.2 | 595.6 | 49.1% | 9.35 → 20.19 ms | 83.0 → 500.3 ms |
| hot, 4 workers | 652.6 | 229.8 | 64.8% | 9.43 → 33.41 ms | 105.1 → 758.2 ms |
| hot, 8 workers | 591.6 | 251.0 | 57.6% | 21.66 → 79.08 ms | 484.5 → 1596.5 ms |

At one worker, inside/outside goodput ratios were close to one (0.99 uniform, 0.99 popular and 0.96 hot). There is no lock queue without concurrency, so the residual difference is measurement/placement overhead rather than coordination. At eight uniform workers, the two shapes remain equivalent within noise because operations mostly lock different rows. The large penalties appear precisely when many transactions contend for the same stock rows.

Baseline cells are not a same-work control, but they show the short-transaction boundary. Under hot contention, baseline and outside cells can both be convoy-prone; this is why the experiment treats inside/outside equivalence of controlled work as the primary comparison and records baseline separately.

### Transaction shape: structural differences are exact, timing differences are secondary

The popular-product, eight-worker architecture cells preserve the transaction topology established in the earlier transaction-cost phase:

| Variant | Business SQL statements | Transaction-control operations | Inside goodput/s by repetition | Inside critical SQL ms by repetition |
|---|---:|---:|---:|---:|
| T1 nested savepoints | 432 | 288 | 600.6, 590.6 | 521.4, 502.1 |
| T2 participating transaction | 432 | 144 | 614.4, 581.6 | 493.8, 481.2 |
| T3 native inventory atomicity | 360 | 144 | 641.1, 609.6 | 460.9, 478.6 |

T2 exactly removes the nested savepoint control; T3 exactly removes 72 business SQL statements by combining inventory update and movement insertion. T3 was fastest in both lock-scoped repetitions and had the lowest critical-statement total, but the difference is modest compared with the lock-scope effect and two repetitions are insufficient for a general ranking. Baseline timing also remains convoy-sensitive: T2 baseline goodput was 1186.5/s in one repetition and 792.4/s in the other despite identical structural counts. The robust conclusion is therefore structural plus directional, not a precise architecture performance ordering.

### Deadlock retries recover some operations at disproportionate cost

The adversarial pair-hot cells executed 18 operations at eight workers. PostgreSQL detected deadlocks in every cell:

| Retry policy | Repetition | Successful operations | Recovered by retry | Retries | Post-first-attempt work | Goodput/s |
|---|---:|---:|---:|---:|---:|---:|
| none | 1 | 3/18 | 0 | 0 | 0 s | 0.426 |
| none | 2 | 5/18 | 0 | 0 | 0 s | 0.988 |
| four attempts | 1 | 6/18 | 4 | 46 | 124.4 s | 0.239 |
| four attempts | 2 | 8/18 | 6 | 43 | 138.6 s | 0.331 |

Immediate retries did recover operations that would otherwise have failed. They did not recover throughput: measured goodput was lower with retries in both repetitions because each retry repeated lock acquisition and controlled transaction work, intensified the convoy and often still exhausted the budget. Ten to twelve of eighteen operations remained unsuccessful even with four attempts. The accumulated post-first-attempt work is larger than wall time because it is summed across concurrent workers.

This result is not an argument against retrying deadlocks. It is evidence that retry policy is an economic part of the coordination design: success recovery, duplicate-prevention guarantees, backoff, retry budget and contention shape must be evaluated together.


## Interpretation

The hypothesis is confirmed within the measured validity perimeter. When operations touch disjoint rows, moving the same application work into the lock-holding section costs almost nothing globally because no other transaction is waiting for those rows. When operations converge on popular or hot rows, the same local work lengthens every lock hold, queues competing transactions and reduces successful business throughput far more than it costs in isolation.

This is the coordination tax: the relevant unit is not the isolated request but the contended transaction schedule. Local efficiency still matters, but it must be evaluated together with critical-section duration and arrival concentration. In particular, moving non-transactional work outside the lock scope can be a throughput optimization even when it does not reduce total application work.

The architecture result refines the earlier transaction-cost conclusion. T2/T3 remove unnecessary transaction control without changing correctness, and T3 reduces statement count exactly. Under contention these improvements can also reduce lock exposure, but the measured effect is modest and less certain than the effect of moving controlled work outside the lock. Structural counts remain the strongest architecture evidence.

The deadlock result separates correctness recovery from throughput recovery. A retry can turn an individual failure into an eventual business success while worsening aggregate goodput under an adversarial collision pattern. Heavy contention therefore needs design responses beyond blind retry: consistent lock ordering, smaller critical sections, serialization of hot inventory, backoff/jitter, or workload admission control. Those alternatives are hypotheses for later experiments, not measured conclusions of this one.


## Limitations

- This is direct database concurrency, not an HTTP/runtime benchmark. It intentionally isolates coordination from FrankenPHP/RoadRunner/PHP-FPM lifecycle effects.
- The controlled work is CPU work in PHP. It is useful for controlling transaction duration but also changes process scheduling and arrival timing; `baseline` is therefore only a short-transaction reference, not a strict same-work control. At eight workers on the measured eight-core machine, controlled CPU work plus PostgreSQL and the parent can saturate the machine, so worker scaling is not a general law.
- Two repetitions reduce obvious ordering bias but do not establish stable universal timing ratios, especially in convoy-prone contended cells.
- Lock waiting is not directly exposed as a duration by PostgreSQL. Exact critical-statement duration and coarse backend sampling are evidence, not a perfect decomposition of lock wait versus execution.
- Deadlock frequency depends heavily on operation ordering, worker timing and `deadlock_timeout`. The pair-hot result is adversarial evidence about retry economics, not a prediction of a normal workload.
- Row-lock behavior is specific to this schema and conditional-update implementation. It should not be generalized to optimistic locking, advisory locks, queue-based serialization or multi-warehouse allocation without measuring those designs.
- CPU measurements exclude the PostgreSQL server process, and local single-machine measurements do not include network latency.
