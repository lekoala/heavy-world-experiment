# The Coordination Tax

*Why individually efficient work can reduce the throughput of the whole system.*

## The question

What happens when several correct business executions must really coordinate? Earlier phases measured the cost of isolated operations. This phase measures concurrent order placement when PostgreSQL row locks are the coordination mechanism.

The tested hypothesis was narrow: an application whose requests are individually efficient can still have lower global throughput if it holds contended locks too long or retries collisions without an economic policy.

## The verified result

Lock scope becomes a system-level cost when the lock is actually contended.

In the measured PostgreSQL workload, moving 2 ms of controlled application work inside stock-row locks had only a small and unstable effect when operations were uniformly distributed across the catalogue. The same work reduced four-worker popular-product goodput by **42.5%** and hot-row goodput by about **60%** at four and eight workers.

The important distinction is not “locks are slow”. It is:

- independent work outside the critical section does not extend the time other transactions wait;
- the same work inside the critical section multiplies waiting when many operations target the same rows;
- once a finite workload is already convoyed by contention, the incremental effect can become masked rather than additive.

This is why operation latency alone is the wrong unit for coordination decisions. The compared unit must be successful business throughput under the contended transaction schedule.

## Transaction shape matters structurally

The phase preserved the structural differences established earlier:

| Transaction shape | Structural difference | Evidence strength |
|---|---|---|
| nested savepoint topology | more transaction-control operations | exact structural count |
| participating transaction | nested savepoint control removed | exact structural count |
| native inventory atomicity | fewer business SQL statements by combining update and movement insert | exact structural count |

In the measured popular-product cells, the leaner native-inventory shape had a favorable direction, but two repetitions are not enough for a general timing ranking. The robust conclusion is that structural savings are exact; lock-scope effects are larger and more consistent than the measured transaction-architecture timing differences.

## Deadlock retry is not free capacity

Automatic retries recovered operations that would otherwise have failed, but they did not transparently restore capacity.

In the adversarial opposing-order workload:

| Policy | Successful operations | Retries | Post-first-attempt work |
|---|---:|---:|---:|
| no retry | 1–3 / 18 | 0 | 0 s |
| four attempts | 9 / 18 | 38–43 | 122.6–152.7 s |

Retries are therefore a correctness and availability mechanism, not a scalability fix. Success recovery and capacity recovery are different quantities. Retry budget, backoff, duplicate prevention, lock ordering and workload admission are economic design decisions.

## Practical decision guide

Before accepting coordination work, ask:

1. **Which rows or shared resources does the operation touch?**
2. **What is the smallest critical section that protects the invariant?**
3. **Which work can be moved outside that section without weakening correctness?**
4. **What happens under popular or hot rows, not only under uniform access?**
5. **What does a retry buy: business success, availability, capacity, or only another collision?**
6. **Is lock ordering explicit enough to make deadlock behavior intentional?**

Measure successful business operations, unique business references, stock consistency, tail latency and repeated work. Do not infer coordination health from median request time alone.

## Validity perimeter

These conclusions come from PostgreSQL 18.7, read-committed isolation, `deadlock_timeout = 1s`, independent local PHP worker processes, deterministic operation plans and a small inventory workload. Structural counts are exact inside the protocol. Timing ratios are local evidence, and deadlock frequency/retry economics are adversarial evidence rather than predictions of a normal workload.

## Evidence

- [Complete coordination tax experiment](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/coordination-tax/README.md)
- [Raw measured artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/coordination-tax.json)
- [Cross-phase synthesis](synthesis.md)
