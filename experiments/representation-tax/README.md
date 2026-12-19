# Representation tax — measured experiment

Source artifact: [`benchmarks/results/representation-tax.json`](../../benchmarks/results/representation-tax.json).

## Question

Is the cost of a read determined by its query count, or by the quantity of data produced, transferred, materialized, transformed and retained in order to deliver the required result?

This experiment separates four costs:

1. **relational amplification** — rows multiplied by joins over independent to-many relations;
2. **transfer amplification** — column values and a deterministic logical payload proxy for values crossing the database/PHP boundary;
3. **materialization amplification** — rows turned into entities, row DTOs, JSON documents and PHP arrays;
4. **transformation amplification** — PHP work needed to reconstruct one canonical business result.

The central comparison is intentionally not "ORM versus SQL". Doctrine entity hydration, Doctrine constructor projections, direct SQL and PostgreSQL JSON aggregation are different representation choices. The experiment also separates two different optimizations that are often conflated:

- loading the necessary data better;
- not loading unnecessary data for the requested view.

## Fixture and canonical correctness

The measured page contains 100 orders, 10 lines per order and 3 payment attempts per order:

| Fixture object | Count |
|---|---:|
| orders | 100 |
| order lines | 1,000 |
| payment attempts | 300 |

The three payment attempts are stored in a dedicated experiment table, `payment_attempts`. The existing business table `payments` enforces one payment per order; the experiment does not weaken that invariant. Fixture rows are still written through application-level services rather than imported as a SQL dump.

Three cardinality profiles are measured:

- **simple** — orders only;
- **collection** — orders and lines;
- **multi-collection** — orders, lines and payment attempts.

Two result views are measured:

- **detailed** — the canonical result contains the line details and, for multi-collection, the payment-attempt details;
- **summary** — the canonical result contains only order fields, line count, quantity total, payment-attempt count and confirmed payment total.

Every implementation must produce exactly the same canonical result for its shape/view pair. Equality is verified outside the timed read by canonical JSON digest. Semantic cardinality and aggregate facts are also checked against independently queried fixture totals. All six shape/view groups are equivalent in the published artifact. Correctness therefore does not depend on comparing visually similar objects after the fact.

## Measured variants

| Variant | Meaning |
|---|---|
| R1 `r1-doctrine-lazy` | Doctrine entities with lazy collections |
| R2 `r2-doctrine-fetch-join` | Doctrine entities with DQL fetch joins |
| R3 `r3-doctrine-grouped` | Doctrine entities loaded by grouped queries |
| R4 `r4-doctrine-projection` | Doctrine DQL constructor hydration into row DTOs |
| R5 `r5-sql-join` | direct SQL join plus PHP grouping |
| R6 `r6-sql-grouped` | direct SQL grouped queries plus PHP grouping |
| R7 `r7-postgres-json` | PostgreSQL JSON aggregation plus PHP decoding |
| R8 `r8-sql-minimal` | direct SQL projection limited to the requested view |

Every cell runs in a fresh PHP child process after one unmeasured warmup. The published artifact uses the full profile and three repetitions per cell, with cell order reversed on odd-numbered repetitions to reduce fixed-order bias. Structural counters are primary evidence; wall and CPU timings are local medians and remain environment-dependent.

The byte metric is a deterministic logical payload proxy computed from transferred column values. It is not PostgreSQL wire encoding. Materialized-object counts cover the business entities or row DTOs relevant to the variant, not every internal framework object, collection object or PHP array. Direct SQL readers iterate result rows instead of buffering every raw row before transformation; detailed Doctrine constructor projection likewise uses iterable hydration rather than retaining every row DTO. The canonical detailed result itself is necessarily materialized.

## Relational and transfer amplification

The expected relational amplification is exact for 100 orders × 10 lines × 3 payment attempts:

| Multi-collection variant class | Statements | Transferred rows |
|---|---:|---:|
| lazy loading (R1) | 201 | 1,400 |
| fetch join / SQL join (R2/R5) | 1 | 3,000 |
| grouped loading (R3/R6) | 3 | 1,400 |
| JSON aggregation (R7) | 1 | 100 |
| dedicated summary projection (R8 summary) | 1 | 100 |

The 3,000 rows of the independent joins are the Cartesian amplification of 1,000 lines × 3 payment attempts. PHP deduplication reconstructs exactly 1,000 distinct lines and 300 distinct payment attempts.

For multi-collection detailed reads:

| Variant | Statements | Rows | Column values | Logical payload proxy bytes | Wall ms | CPU ms |
|---|---:|---:|---:|---:|---:|---:|
| R1 Doctrine lazy | 201 | 1,400 | 8,100 | 37,268 | 34.32 | 24.19 |
| R2 Doctrine fetch join | 1 | 3,000 | 51,000 | 361,149 | 32.21 | 29.50 |
| R3 Doctrine grouped | 3 | 1,400 | 8,100 | 37,268 | 14.37 | 13.05 |
| R4 Doctrine projection | 1 | 3,000 | 36,000 | 197,979 | 26.59 | 24.47 |
| R5 SQL join | 1 | 3,000 | 36,000 | 197,979 | 11.42 | 9.23 |
| R6 SQL grouped | 3 | 1,400 | 8,100 | 37,268 | 3.27 | 2.65 |
| R7 PostgreSQL JSON | 1 | 100 | 600 | 92,532 | 4.36 | 1.45 |
| R8 SQL minimal | 3 | 1,400 | 6,300 | 22,828 | 2.90 | 2.19 |

Query count alone does not predict cost. R2 executes one statement but produces 9.7× the logical payload proxy of R3 and is 2.24× slower in this local measurement. The same join amplification appears without the ORM: R5 produces 5.3× the logical payload proxy of R6 and is 3.49× slower.

JSON aggregation does reduce transferred rows from 1,400 to 100, but it does not make the payload free: its detailed multi-collection payload proxy is still 2.5× the grouped-SQL payload because the nested representation repeats object keys and encoding structure. In this measurement it reduces PHP CPU (1.45 ms versus 2.65 ms for grouped SQL) but costs more driver-call time (`driverMs` 3.02 versus 1.36) and remains slower overall for the detailed representation. It is a representation trade-off, not a universal optimization.

## Materialization and transformation amplification

R4 and R5 produce the same detailed multi-collection rows, column-value count and logical payload proxy. Their difference is representation work after the database boundary:

| Detailed multi | Rows | Logical payload proxy bytes | Wall ms | CPU ms | Peak read delta bytes | Materialized objects |
|---|---:|---:|---:|---:|---:|---:|
| R4 Doctrine constructor DTO | 3,000 | 197,979 | 26.59 | 24.47 | 817,256 | 3,000 |
| R5 direct SQL arrays | 3,000 | 197,979 | 11.42 | 9.23 | 814,304 | 0 |

This is the cleanest comparison of complete representation paths in the experiment: the Doctrine projection path costs about 2.3× the wall time and 2.6× the CPU time of the direct PDO path, while streaming keeps the peak read memory delta almost identical. That differential includes DQL compilation, DBAL, Doctrine constructor hydration, DTO allocation and iterative reading; it is not an isolated measurement of object allocation cost. Doctrine entity hydration is even more expensive in retained memory because the entities remain reachable through the identity map.

## Necessary data versus unnecessary data

For a multi-collection summary, the business result needs 100 order summaries. View-unaware variants still transfer and materialize every line and payment attempt:

| Multi-collection summary | Statements | Rows | Logical payload proxy bytes | Wall ms | CPU ms | Peak read delta bytes |
|---|---:|---:|---:|---:|---:|---:|
| R1 Doctrine lazy | 201 | 1,400 | 37,268 | 37.02 | 24.03 | 1,956,584 |
| R2 Doctrine fetch join | 1 | 3,000 | 361,149 | 32.37 | 29.61 | 2,154,440 |
| R3 Doctrine grouped | 3 | 1,400 | 37,268 | 14.24 | 12.88 | 1,930,264 |
| R4 Doctrine projection | 2 | 200 | 4,984 | 1.98 | 1.20 | 193,592 |
| R5 SQL join | 1 | 3,000 | 197,979 | 11.16 | 9.13 | 255,904 |
| R6 SQL grouped | 3 | 1,400 | 37,268 | 3.21 | 2.62 | 156,816 |
| R7 PostgreSQL JSON | 1 | 100 | 13,092 | 1.12 | 0.38 | 149,880 |
| R8 SQL minimal | 1 | 100 | 4,692 | 0.92 | 0.32 | 148,888 |

The summary/detailed comparison separates the two optimization families. R6 produces exactly the same rows and logical payload proxy for summary as for detailed; only the final transformation becomes cheaper. R4/R7/R8 instead change the read contract so unnecessary lines and payments are never materialized as detail rows. R8 produces 7.9× fewer logical payload proxy bytes than R6 for the same summary result and is 3.49× faster in this local measurement. R4 is close in logical payload proxy size to R8 but retains the additional statement and ORM/projection overhead.

The simple profile is a control: for orders only, detailed and summary are structurally the same read, and the variants converge toward their fixed hydration/projection costs.

## Memory retention and identity map

For one measured detailed multi-collection read, releasing the canonical result does not release Doctrine entities while the identity map keeps them reachable:

| Variant | Identity-map entries | Used-memory delta after releasing result bytes | Used-memory delta after reset bytes |
|---|---:|---:|---:|
| R1 Doctrine lazy | 1,400 | 1,839,744 | 11,240 |
| R2 Doctrine fetch join | 1,400 | 1,846,144 | 11,240 |
| R3 Doctrine grouped | 1,400 | 1,780,544 | 11,240 |
| R4 Doctrine projection | 0 | 10,864 | 11,240 |
| R5/R6/R7/R8 direct SQL | 0 | 7,424 | 7,800 |

The same identity-map size is observed for summary entity reads because R1/R2/R3 load the same object graph even when the requested view needs only aggregate values. This is service-owned retention, not merely output-array memory.

The successive-read probe repeats the same detailed multi-collection read five times. Identity entries remain 1,400 rather than growing without bound because the same entities are reused. In the final iteration, reset-mode used memory is lower than retained-mode used memory by approximately:

- R1: 1,829,064 bytes;
- R2: 1,835,464 bytes;
- R3: 1,769,864 bytes.

Projection and direct-SQL modes show no identity-map entries and no equivalent reset-sensitive object retention. RSS does not necessarily return to the operating system after reset; PHP allocator memory and RSS are different evidence. Small non-zero residuals after release can also reflect allocator fragmentation, verification bookkeeping or per-read bookkeeping, so the identity-map count is the structural retention evidence while bytes are supporting measurements.

## Conclusions

Within this measured fixture, PHP 8.4.15, PostgreSQL 18.7, Doctrine ORM 3.8.0, one local connection and three repetitions per fresh child:

1. **Query count is insufficient as a cost model.** One multi-join query can transfer and transform more data than three grouped queries, and can be slower in practice.
2. **Independent to-many joins multiply rows exactly as predicted.** The canonical result must deduplicate those rows, so relational amplification becomes transformation work even when correctness is preserved.
3. **JSON aggregation moves compression into PostgreSQL.** It minimizes rows and PHP CPU here, but not logical payload bytes; detailed nested documents also cost more driver-call time than grouped relational rows. It is not a free replacement for relational grouping, although summary-sized JSON can be competitive when the alternative still transfers full detail rows.
4. **Materialization is a separate cost.** With identical transferred rows, the complete Doctrine constructor-projection path diverges strongly from the direct PDO array path in CPU and wall time even when streaming removes the peak-memory difference. This is evidence about the complete abstraction path, not an isolated object-allocation microbenchmark.
5. **The largest summary win comes from not loading unnecessary detail.** Dedicated projections reduce rows, logical payload proxy bytes, CPU and peak memory together; better grouping alone cannot remove unneeded detail data.
6. **Entity identity maps are read-path state.** Releasing the business result does not release loaded entities; reset is an explicit lifecycle requirement in a persistent runtime.
7. **A pragmatic read/write separation is justified as a local architectural response.** This evidence does not impose a complete CQRS architecture. It supports choosing view-specific read projections where the result is summary-shaped, while preserving richer entity reads where object behavior and detail traversal are actually needed.

## Limits

- One local PostgreSQL instance, no network latency and no concurrent clients; latency can amplify round-trip costs and change the balance further against lazy loading.
- One page size and fixed cardinalities; skewed or much larger distributions may change planner and memory behavior.
- The byte metric is a logical payload proxy, not PostgreSQL wire traffic.
- Timings are medians of three fresh-child measurements; structural counts and canonical equality are the durable evidence.
- Doctrine constructor hydration uses flat row DTOs, not a nested object-graph mapper. The comparison intentionally isolates constructor-materialization cost rather than benchmarking every possible DTO assembler.
- The canonical detailed result is materialized by design. A streaming consumer that never needs the complete result is a different read contract and is not claimed here.
- No new kaly-db, kaly-mago or Kaly API is justified by this artifact alone.

## Reproduce

```sh
make bench-representation-tax-ci  # probe profile, one repetition, structural assertions
make bench-representation-tax     # full profile, three repetitions, published artifact
```
