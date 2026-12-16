# Dependency resolution cost (C2)

Does a dynamic container with good metadata memoization come close enough to a compiled container to make compilation uninteresting — or does repeated resolution become significant at application scale? This experiment compares manual instantiation, kaly-di, PHP-DI in both its modes, and compiled Symfony DI over generated service graphs — measured in **independent PHP processes**, because the question only makes sense across the complete per-request lifecycle.

Reference artifact: `benchmarks/results/di-resolution-cost.json` (PHP 8.4.15 — static build, **OPcache unavailable**, see limitations; php-di 7.x, symfony/dependency-injection 8.x, exact versions in the artifact). Semantic matrix: `benchmarks/results/di-semantic-cost.json`. Structural gates: `tests/assert-di-resolution-cost.php`, `tests/assert-di-semantic-cost.php`. Timings are medians of three fresh processes per cell on one machine: evidence for shapes and ratios, not portable constants.

## Measurement model

Every cycle is a fresh `php` process that bootstraps the autoloader, builds definitions, builds the container, resolves the root graph once and resolves it ten more times — nothing carried over, which is exactly the PHP-FPM deployment model. The child reports phase timings, peak memory, user/system CPU, constructor counts and object-identity proofs. Compilation of artifacts happens once per cell in the parent, timed as upfront cost.

Fixture: generated service graphs (chain/star/mixed, sizes 10–500). The mixed shape is realistic: a width-5 tree backbone plus shared infrastructure leaves. Twice as many services are declared as used (`2N` unused declarations), because real applications pay for definitions their requests never exercise.

## Results (mixed shape, per fresh process, ms)

| size | variant | bootstrap | artifact load | definitions | build | first resolution | total | peak mem |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 50 | d0 manual | 2.5 | — | — | — | 1.2 | 3.8 | 2.1 MB |
| 50 | d1 kaly-di (dev) | 2.4 | — | 4.3 | 0.5 | 1.1 | 8.4 | 2.1 MB |
| 50 | d1 kaly-di (prod) | 2.4 | — | 0.8 | 0.4 | 2.3 | 6.2 | 2.1 MB |
| 50 | d2 php-di dynamic | 2.3 | — | 0 | 1.9 | 2.0 | 6.3 | 2.1 MB |
| 50 | d3 php-di compiled | 2.7 | 2.9 | — | — | 1.0 | 6.9 | 2.1 MB |
| 50 | d4 symfony compiled | 2.4 | 1.3 | — | — | 1.0 | 4.8 | 2.1 MB |
| 200 | d0 manual | 3.0 | — | — | — | 5.6 | 8.8 | 2.1 MB |
| 200 | d1 kaly-di (dev) | 2.4 | — | 13.3 | 0.5 | 1.9 | 18.5 | 4.2 MB |
| 200 | d1 kaly-di (prod) | 2.5 | — | 1.0 | 0.4 | 7.0 | 11.5 | 2.1 MB |
| 200 | d2 php-di dynamic | 2.7 | — | 0 | 2.2 | 7.1 | 12.6 | 2.1 MB |
| 200 | d3 php-di compiled | 2.5 | 5.0 | — | — | 4.2 | 11.9 | 4.2 MB |
| 200 | d4 symfony compiled | 2.6 | 1.8 | — | — | 3.8 | 8.9 | 2.1 MB |
| 500 | d0 manual | 2.4 | — | — | — | 11.0 | 13.9 | 4.2 MB |
| 500 | d1 kaly-di (dev) | 2.3 | — | 34.7 | 0.6 | 3.6 | 41.9 | 6.3 MB |
| 500 | d1 kaly-di (prod) | 2.3 | — | 1.3 | 0.4 | 15.1 | 20.0 | 4.2 MB |
| 500 | d2 php-di dynamic | 2.4 | — | 0 | 2.2 | 15.7 | 20.8 | 4.2 MB |
| 500 | d3 php-di compiled | 2.4 | 8.9 | — | — | 10.7 | 23.4 | 6.3 MB |
| 500 | d4 symfony compiled | 2.5 | 2.3 | — | — | 12.3 | 17.8 | 4.2 MB |

Upfront compilation (once per deployment, not per request): PHP-DI 0.8/2.7/7.6/19 ms for sizes 10/50/200/500 emitting 5/31/129/327 kB; Symfony 2.2/10/35/133 ms emitting 2/8/32/79 kB.

## Findings

1. **Cold resolution is dominated by class loading, not by the container.** Manual instantiation of 500 services costs 11 ms in a fresh process — nearly all of it autoloading and compiling 500 class files, not constructor work (warm, the same graph resolves in ~0.4 ms; see the mirror lens below). Every container measurement must be read against this baseline: the resolution-phase differences between containers are real but sit on top of an irreducible class-loading floor that no container strategy can remove.

2. **kaly-di's definition cost is assertion-mode-dependent — a behavioral difference, not a footnote.** `bind()` validates through `assert()`: in dev mode (`zend.assertions=1`) every declaration triggers `class_exists`/`is_a` autoloads, so at 500 used + 1000 unused services definitions cost **34.7 ms** and dev pays the autoloading of all *unused* services too (6.3 MB peak). In production mode (`zend.assertions=-1`) definitions cost **1.3 ms**, class loading is deferred to resolution (3.6 → 15.1 ms), unused services never load, and the total drops from 41.9 to 20.0 ms. The hidden cost of definitions the review suspected is real — and it is contingent on a php.ini setting. Applications running kaly-di in production mode do not pay it; development and CI do.

3. **PHP-DI compiled is *slower* than PHP-DI dynamic per request in this environment.** At 500 services: dynamic total 20.8 ms vs compiled 23.4 ms — loading the 327 kB compiled artifact costs 8.9 ms per request without OPcache, more than the resolution it saves. **Compilation amortizes only when the artifact is cached across requests** (OPcache in production) — the reviewer's instinct to demand the loading measurement was correct, and it inverts the naive conclusion. Symfony compiled stays ahead (17.8 ms) precisely because static elimination keeps its artifact small (79 kB, 2.3 ms to load): **what makes compilation viable per-request is not code generation but graph reduction**. This environment has no OPcache (static PHP build, dynamic loading unsupported) — the with-OPcache comparison is a documented gap, and the numbers here are the pessimistic bound.

4. **The reflection share is now directly attributed — and small.** The mirror lens resolves the same graph three times per process with and without process-wide reflection memoization. At 500 services: first cycle ~11 ms either way (class loading dominates), warm cycles 0.36–0.46 ms memoized vs 0.54–0.60 ms unmemoized. Reflection memoization saves ~30–40% of warm resolution cost — but warm resolution is sub-millisecond at 500 services, and under PHP-FPM the memoization is never even reached (each process reflects once per class regardless). Structural contract: memoized reflects N times in the first cycle and 0 after; unmemoized reflects N every cycle. **D5 (strengthening metadata memoization) remains unsupported by evidence** — the memoization kaly-di already has captures most of what is capturable, and what remains is worth fractions of a millisecond in the optimistic deployment model and nothing in the common one.

5. **Instance reuse is structurally free, now proven structurally.** Same instance returned on repeated resolution (`===`), zero new constructor executions — contracted in CI for every container. The object graph holds exactly N distinct instances, so diamond-shared dependencies are genuinely shared, not merely counted once.

6. **The semantic matrix changes the cost and the correctness picture.** With interface bindings, scalar parameters, private-constructor factory services and transient candidates (artifact `di-semantic-cost.json`):

   | | kaly-di | PHP-DI 7 | Symfony compiled |
   | --- | --- | --- | --- |
   | definitions+compile | 1.9 ms | 0.6 ms (+1.4 build) | 26 ms |
   | first resolution | 1.3 ms | 2.3 ms | 0.02 ms |
   | transient semantics | Injector fresh instances ✓ | **none — factory products are shared** ✗ | `shared=false` ✓, at 18 vs 16 instantiations |
   
   Three measured facts: Symfony's compilation absorbs the entire resolution cost of a feature-rich graph (0.02 ms) at a 26 ms compile price; PHP-DI 7 has **no transient semantics at all** — a factory definition's product is cached and re-served, so code relying on prototype behavior silently shares state; and transients are not free even where they exist — Symfony re-builds the transient subtree per injection point (18 vs 16 constructor executions for the same root resolution). kaly-di has no transient concept in the container either — fresh instances are the Injector's explicit, visible contract, which is arguably the honest version of the same limitation.

7. **Compilation can eliminate the cost of a runtime abstraction — whether that abstraction is expensive enough to eliminate is a separate question.** The amortization curve of the original sketch exists but its axes are now measured: the upfront cost is small (tens of ms, once per deployment), the per-request saving without OPcache can be *negative* (PHP-DI), and the dominant per-request cost — class loading — is immune to every container strategy. For kaly-di the evidence does not justify a compiler; it does justify documenting the dev/prod assertion-mode cost difference and considering cheaper definition normalization reuse (level 2 of the reviewer's ladder), which this experiment does not measure.

## Limitations

- **No OPcache**: this PHP build cannot load it. Artifact loading costs are the pessimistic bound; the interesting with/without-OPcache comparison is unmeasured, not absent.
- Synthetic constructors do no work; real constructors narrow relative differences because instantiation is irreducible.
- Manual instantiation at these sizes is itself dominated by autoloading — the "container overhead" is the *difference* from manual, and that difference shrinks as real constructor work grows.
- The semantic matrix covers one small feature-rich graph, not a scaling matrix.

## Protocol

```
php -d memory_limit=2G bin/di-resolution-cost.php     # full matrix, fresh processes
php bin/di-semantic-cost.php                          # semantic matrix
php tests/assert-di-resolution-cost.php
php tests/assert-di-semantic-cost.php
make bench-di-cost / bench-di-cost-ci / bench-di-semantic
```

The memory limit is required for Symfony compilation of the larger cells — compilation cost is part of the measurement.
