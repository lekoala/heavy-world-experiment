# The Representation Tax

*Why the same correct read result can have radically different costs.*

## The question

What does the shape of a read cost when every implementation returns the same canonical business result? The phase compares relational shape, transferred rows, logical payload, PHP materialization, transformation work and memory retention separately.

This is not a query-count benchmark. One SQL statement can be more expensive than several statements if its row shape multiplies the data transferred and transformed.

## Row shape can dominate statement count

For the canonical detailed read of 100 orders, 1,000 lines and 300 payment attempts:

| Read strategy | Statements | Transferred rows |
|---|---:|---:|
| lazy loading | 201 | 1,400 |
| independent multi-collection join | 1 | 3,000 |
| grouped loading | 3 | 1,400 |
| PostgreSQL JSON aggregation | 1 | 100 |
| dedicated summary projection | 1 | 100 |

The independent join transfers 3,000 rows because line and payment collections multiply each other. PHP then deduplicates them back into exactly the same canonical object graph.

In the local measurement, the grouped-SQL path transferred less logical payload than the join path and was faster. Query count alone did not explain the result. Rows, column values and logical payload volume were the structural quantities that exposed the amplification.

## Representation work continues after SQL

Doctrine constructor-DTO projection and direct SQL arrays can receive the same rows and logical payload yet differ strongly in cost. In the detailed multi-collection comparison, the Doctrine projection path cost about **2.3× wall time** and **2.6× CPU time** of the direct PDO path. That difference includes DQL compilation, DBAL, constructor hydration, DTO allocation and iterative reading; it is not an isolated object-allocation benchmark.

The durable lesson is not “avoid ORM projections”. It is: measure materialization and transformation as their own cost dimensions.

## Do not load detail the view did not request

The largest summary improvement came from changing the read contract, not merely executing the same detail read more efficiently.

For a 100-order multi-collection summary, a view-unaware grouped-SQL read still transferred 1,400 rows. A dedicated minimal projection transferred 100 rows and reduced the logical payload proxy by **7.9×**. The exact timing ratio is local evidence; the structural reduction is the portable fact.

This distinction matters:

- **loading necessary data better** improves execution of the same read contract;
- **not loading unnecessary detail** changes the contract and can remove work that execution optimization cannot reach.

## Released output is not necessarily released memory

For Doctrine entity reads, releasing the canonical result did not release the object graph while entities remained reachable through the identity map. After the detailed multi-collection read, 1,400 identity-map entries retained roughly **1.78–1.85 MB** of PHP used memory until entity-manager reset. DTO and direct-SQL reads had no equivalent identity-map retention.

Representation therefore has a lifetime. It can outlive the returned result through service-owned state.

## Practical decision guide

Before optimizing a read path, record:

1. statements and database round trips;
2. transferred rows and column values;
3. logical payload volume, without confusing it with exact network bytes;
4. objects or arrays materialized;
5. transformation and deduplication work;
6. memory retained after the output is released;
7. the representation actually required by the consumer.

Then choose the smallest representation satisfying the consumer contract. A detailed object graph, a summary projection and a nested JSON document are different guarantees, not interchangeable implementations.

## Validity perimeter

The measurements use PostgreSQL 18.7, PHP 8.4.15, Doctrine ORM 3.8.0, 100 orders × 10 lines × 3 payment attempts and fresh measured child processes. Logical payload bytes are deterministic accounting proxies, not network captures. Timings are local medians; rows, statements, values and identity-map retention are the structural evidence.

## Evidence

- [Complete representation tax experiment](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/representation-tax/README.md)
- [Raw measured artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/representation-tax.json)
- [Cross-phase synthesis](synthesis.md)
