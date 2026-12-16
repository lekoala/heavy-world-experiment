# Dependency resolution cost (C2)

Does a dynamic container with good metadata memoization come close enough to a compiled container to make compilation uninteresting — or does repeated resolution become significant at application scale? This experiment compares manual instantiation, kaly-di, PHP-DI in both its modes, and compiled Symfony DI over generated service graphs, separating the four costs the brief requires: definition analysis, dependency resolution, instantiation, instance reuse.

Reference artifact: `benchmarks/results/di-resolution-cost.json` (PHP 8.4, kaly-di 0.x, php-di 7.1, symfony/dependency-injection 8.2 — exact versions in the artifact). Structural gate: `php tests/assert-di-resolution-cost.php`. Timings below are medians of 5 cycles on one machine; they are evidence for ratios and shapes, not portable constants.

## Fixture

Generated service graphs as real PHP classes, three shapes (chain, star, mixed) at sizes 10/50/200 plus mixed at 500. The mixed shape is the realistic one: a width-5 tree backbone plus shared infrastructure leaves — the db/logger/clock pattern of real applications. Two important fixture properties:

- **Twice as many services are declared as are used** (`2N` unused services alongside the `N`-service graph), because real applications pay for definitions their requests never exercise.
- Every constructor increments a registry, so instantiation counts are structural evidence: exactly `N` per cycle everywhere, proving both correctness of the resolved graph and laziness toward unused declarations in every variant.

One fixture lesson preserved: the first mixed shape was a dense diamond lattice with 2.7 trillion distinct root-to-leaf paths at size 200. Symfony's compilation never finished within 2 GB of memory — graph compilation cost is path-sensitive, and dense deep diamond lattices are exactly the shape real applications do *not* have. The experiment uses the realistic shape; the counterexample stays documented here.

## Results (mixed shape)

| size | variant | upfront (ms) | build (ms) | first resolution (ms) | reuse (ms) | compiled artifact |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 50 | d0 manual | 0 | — | 0.006 | — | — |
| 50 | d1 kaly-di | 0.24 | 0.000 | 0.20 | 0.0002 | — |
| 50 | d2 php-di dynamic | 0 | 0.004 | 0.29 | 0.0002 | — |
| 50 | d3 php-di compiled | 1.8 | 0.005 | 0.024 | 0.0002 | 30 kB |
| 50 | d4 symfony compiled | 8.3 | 0.000 | 0.006 | 0.0002 | 8 kB |
| 200 | d0 manual | 0 | — | 0.025 | — | — |
| 200 | d1 kaly-di | 1.05 | 0.001 | 0.85 | 0.0002 | — |
| 200 | d2 php-di dynamic | 0 | 0.007 | 1.16 | 0.0002 | — |
| 200 | d3 php-di compiled | 7.5 | 0.006 | 0.11 | 0.0002 | 129 kB |
| 200 | d4 symfony compiled | 33 | 0.000 | 0.020 | 0.0002 | 32 kB |
| 500 | d0 manual | 0 | — | 0.064 | — | — |
| 500 | d1 kaly-di | 2.4 | 0.001 | 2.1 | 0.0002 | — |
| 500 | d2 php-di dynamic | 0 | 0.008 | 2.9 | 0.0002 | — |
| 500 | d3 php-di compiled | 19 | 0.012 | 0.28 | 0.0002 | 336 kB |
| 500 | d4 symfony compiled | 79 | 0.000 | 0.05 | 0.0002 | 79 kB |

Chain and star shapes show the same ordering with slightly different constants; all cells are in the artifact.

## Findings

1. **Instance reuse is free everywhere — the fourth cost does not exist.** Repeated resolution of a shared service costs ~0.2 µs in every container, dynamic or compiled. Whatever containers cost, they charge it on first resolution, never on reuse. An architecture that resolves each service once per request pays the container once per request; nothing is gained by micro-optimizing repeated access.

2. **Compilation reaches manual-instantiation cost; dynamic resolution does not.** At 500 services, compiled Symfony resolution (0.05 ms) is indistinguishable from hand-written `new` chains (0.06 ms) — the compiler eliminates the container entirely. Dynamic resolution stays 30–45× above manual at that size (kaly 2.1 ms, PHP-DI 2.9 ms). The gap is inherent: dynamic resolution re-walks the graph through generic logic on every cycle.

3. **kaly-di is already faster than PHP-DI dynamic — and its reflection memoization is already effective.** Cold resolution in a fresh process barely differs from warm (2.8 ms vs 2.7 ms at 500; the gap stays within a fifth at every size): reflection is not the dominant cost in a memoizing dynamic container — the per-resolution graph-walking logic is. *Strengthening metadata memoization further (D5) is not justified by the evidence*: the memoizable cost is already absorbed. What remains is resolution work that only plan persistence or code generation can eliminate.

4. **The break-even point of compilation is tens of cycles, not thousands.** Under the per-request deployment model (container rebuilt every request), compiled Symfony amortizes its 79 ms upfront cost against kaly-di's ~4.5 ms per-cycle cost in **~18 requests** at size 500; PHP-DI compiled amortizes against its own dynamic mode in **~7 requests**. The crossover of the conceptual chart is real and close. But the absolute stakes frame the decision: 2 ms per request on a 500-service application, versus milliseconds of SQL and I/O in any real request. Compilation is justified where resolution is a meaningful share of the request budget — large service graphs, long-running workers booting many containers, or high-throughput services — and is complexity without measurable benefit below that threshold.

5. **Compilation price and artifact size differ by an order of magnitude between compilers.** At 500 used + 1000 unused services: PHP-DI compiles in 19 ms but emits 336 kB including every declared service; Symfony compiles in 79 ms and emits 79 kB because compilation *eliminates* unused private services and resolves the graph statically. The upfront investment buys different things: PHP-DI pays less to produce a faster container, Symfony pays more to produce a smaller, fully-resolved one. Which trade-off is right depends on whether unused-declaration volume or boot cost dominates — an application-specific question, answerable only with these measurements in hand.

6. **Unused declarations are free at runtime everywhere — laziness is universal.** Exactly `N` instantiations per cycle in every variant, including the dynamic ones: no container instantiates what the request does not use. Declared-but-unused services cost definition analysis time only (visible in kaly-di's upfront), never instantiation work. The structural gate contracts this.

7. **The container cost model decomposes cleanly — and the dominant term depends on the deployment model.** In a long-running worker, definitions are built once: the per-cycle cost is resolution only. Under PHP-FPM shared-nothing requests, definition analysis and container build re-occur every request — for kaly-di at 500 services, `upfront + build` (2.4 ms) exceeds first resolution itself (2.1 ms). *A dynamic container's real cost is not its resolution algorithm alone; it is everything the process cannot carry over from the previous cycle.* This is the same lesson as P4/C0 in another shape: what the infrastructure cannot retain, the application repays.

## What this does not conclude

- D6 (a compilation prototype for kaly-di) is not built here — deliberately. Manual instantiation and compiled Symfony bracket what any PHP compiler can achieve: the maximum benefit is known (30–45× resolution cost at 500 services, ~2 ms per request in absolute terms) without writing the compiler. Whether that justifies the complexity is a product decision for kaly-di with application-size data this experiment provides; the experiment does not presuppose the answer.
- These are synthetic constructors doing no work. Real constructors with real logic narrow the relative gap, because instantiation itself is irreducible — the container overhead is the difference between the variant and manual, and manual is not zero in real applications.
- Timing ratios, break-even points: evidence on this machine, shapes to re-verify before reuse, per the repository's measurement discipline.

## Protocol

```
php -d memory_limit=2G bin/di-resolution-cost.php          # full matrix
php tests/assert-di-resolution-cost.php
make bench-di-cost                                          # full
make bench-di-cost-ci                                       # CI slice
```

The memory limit is required for Symfony compilation of the larger cells — compilation cost is part of the measurement.
