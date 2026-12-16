# Template rendering cost (C3)

Does template compilation pay off, and when? Unlike shared services — resolved once per request — templates execute repeatedly, and partials execute per item. The amortization profile is therefore different from dependency injection, and it is the object of this experiment: the same logical page rendered by raw PHP includes, kaly-tpl (native `.phtml` with a runtime, no compiler) and Twig (a compiler), measured across the complete per-request lifecycle in independent PHP processes.

Reference artifact: `benchmarks/results/template-cost.json` (PHP 8.4.15 — static build, **OPcache unavailable**, see C2 for the same limitation; kaly-tpl 0.7.x, twig 3.x, exact versions in the artifact). Structural gate: `tests/assert-template-cost.php`. Timings are medians of three fresh processes per cell on one machine: evidence for shapes and ratios, not portable constants.

## Measurement model

Every variant runs in a fresh `php` process: bootstrap, engine setup, first render (cold — template/class loading), then repeated warm renders of the same page. The fixture is one logical page generated in three dialects: a layout shell, N distinct section templates, each looping over 10 items rendered through a shared item partial — the hot reuse path of real applications. Data values deliberately require escaping. Dimensions: page weight (5/20/50 sections, i.e. 7/22/52 distinct templates, 50/200/500 item partial executions per render) × renders per request (1/10).

Variants: **T0** raw PHP includes with manual `htmlspecialchars` / **T1** kaly-tpl / **T2** Twig with an empty cache per process (compile inside the measured request — the cache-miss or fresh-deploy case) / **T3** Twig with a pre-compiled cache (the steady state). Compilation happens once per size in a fresh child process, timed as upfront cost with its artifact size.

**Correctness is semantic output equivalence**: all four variants must produce byte-identical output for the same data after whitespace normalization — contracted in CI per cell. One escaping difference surfaced and is canonicalized, see finding 5.

## Results (per fresh process, ms)

First render / warm render:

| sections × renders | T0 native | T1 kaly-tpl | T2 twig cold-cache | T3 twig warm-cache |
| --- | --- | --- | --- | --- |
| 5 × 1 | 0.9 / — | 2.2 / — | 18.4 / — | 2.8 / — |
| 5 × 10 | 0.8 / 0.76 | 2.2 / 0.99 | 18.1 / 0.29 | 2.4 / 0.29 |
| 20 × 1 | 3.5 / — | 5.8 / — | 33.5 / — | 7.4 / — |
| 20 × 10 | 3.4 / 3.23 | 7.5 / 4.03 | 39.9 / 1.21 | 7.5 / 1.15 |
| 50 × 1 | 8.2 / — | 12.4 / — | 63.2 / — | 14.2 / — |
| 50 × 10 | 9.6 / 7.94 | 11.6 / 10.64 | 59.9 / 3.02 | 11.9 / 3.06 |

Upfront compilation (once per deployment): 21.8 ms / 24 kB at 7 templates, 33.6 ms / 82 kB at 22, 69.8 ms / 200 kB at 52. Engine setup per request: 0 (native), 1.7–1.9 ms (kaly-tpl ViewEngine), 4.4–5.5 ms (Twig Environment). Total rendering work per process at 50 sections × 10 renders: native 86 ms, kaly-tpl 112 ms, twig-cold 95 ms, **twig-warm 47 ms**.

## Findings

1. **Compilation inverts the cost ranking exactly where repetition lives — and the reviewer's prediction is measured.** At one render per request raw PHP always wins (11.1 ms total rendering work at 50 sections vs 22.1 for warm-cache Twig: loading 200 kB of compiled classes without OPcache costs more than the render it prepares). At ten renders per request the ranking inverts: **warm-compiled Twig renders the same page 2.6–2.7× faster than native PHP** (3.0 vs 7.9 ms per warm render at 50 sections) and its total process cost is nearly half of native (47 vs 86 ms). The cross-over in this fixture sits between one and two renders per request. Templates are not services: their cost model is dominated by repetition, and repetition is exactly what compilation monetizes.

2. **What compilation eliminates is the include machinery, not "interpretation".** kaly-tpl has no interpreter — `.phtml` *is* PHP — yet native-style rendering pays one `require` per template execution: at 50 sections that is 550 file includes per render (50 sections + 500 item partials), re-executed on every one of the 10 renders. Twig compiles the same logic into PHP classes loaded once per process; a warm render is pure execution with zero includes. This is why the naive expectation "native PHP templates cannot be beaten by a compiler" fails: the compiler's win is structural — it deletes per-use file inclusion, the same cost the manual/`Compiled` lower bound exposed in C2.

3. **kaly-tpl's runtime cost over raw includes is measurable and small**: roughly +30% per warm render (10.6 vs 7.9 ms at 50 sections) plus a fixed 1.7 ms engine setup per request — the price of isolated scopes, the typed `$v` runtime, correct escaping and layout machinery. Its profile is flat: no compilation cliff, no artifact loading, first render ≈ warm render. Whether the runtime premium is worth paying is a product question; the experiment's contribution is that the premium is bounded, constant and small compared to what compilation can save under repetition.

4. **Cold-cache compilation inside the request is the worst strategy at every size** — 60 ms first render at 50 sections, worse than native even amortized over 10 renders (95 vs 86 ms total). Compilation must happen at deployment, never lazily in production: a measured confirmation of the standard practice, and the same lifecycle lesson as C2 — what the process cannot retain must be paid for upfront or per request, never "automatically".

5. **Escaping output is not byte-portable across engines.** Correctness required canonicalization: kaly-tpl emits the XML-style `&apos;` where `htmlspecialchars()` emits `&#039;` — both correct HTML for the same character. Byte-level output comparison across engines is meaningless without such normalization; semantic equivalence is the contract that matters, and it holds everywhere in the matrix.

6. **Memory follows the artifact**: compiled Twig costs 4.2–6.3 MB per process vs 2.1 MB for the native family at 50 sections — the compiled classes are resident. Small in absolute terms, part of the amortization ledger.

## Limitations

- **No OPcache** (static PHP build): artifact loading costs are the pessimistic bound; with OPcache warm-cache Twig's first render would drop further, widening its advantage — the inversion finding is conservative.
- Synthetic templates render and escape; they do not format, call helpers or perform logic — real templates narrow relative differences because execution content grows.
- One item type, one layout; compilation cost scales with template count, render cost with page weight — the matrix conflates them deliberately (real pages do).
- The compile-time measurement includes loading the Twig compiler itself (fresh process): honest as deployment cost, pessimistic as marginal cost.

## Protocol

```
php bin/template-cost.php                 # full matrix, fresh processes
php tests/assert-template-cost.php
make bench-template-cost / bench-template-cost-ci
```
