# Template rendering cost (C3)

Does template compilation pay off, and when? Unlike shared services — resolved once per request — templates execute repeatedly, and partials execute per item. This experiment renders the same logical page with raw PHP includes, two optimized native strategies, kaly-tpl (native `.phtml` with a runtime, no compiler) and Twig (a compiler), measured across the complete per-request lifecycle in independent PHP processes, **with and without OPcache** — because the answer turns out to depend on it entirely.

Reference artifact: `benchmarks/results/template-cost.json` (host PHP 8.4.15 static build without OPcache; OPcache environment: official `php:8.4-cli` image, PHP 8.4.28, `opcache.enable_cli=1`; kaly-tpl 0.7.x, twig 3.x — exact versions in the artifact). Structural gate: `tests/assert-template-cost.php`. Timings are medians of fresh processes per cell: evidence for shapes and rankings within each environment, not portable constants.

## Measurement model

Every variant runs in a fresh PHP process: bootstrap, engine setup, first render (cold), then repeated warm renders of the same page — **each render with distinct data**, so a cache serving stale output cannot pass. Correctness is per-render cross-engine output equivalence, recomputed from raw hashes in the gate. Mechanism costs (includes, output buffers, render-function calls) are instrumented in the generated fixtures, not estimated.

The fixture is one logical page generated in three dialects: layout shell, N distinct section templates, each looping over 10 items through a shared item partial. Two workloads: **W0 structural** (HTML composition + escaping — the engine-intrinsic cost) and **W1 presentation** (adds per-item money and date formatting — realistic data treatment). Dimensions: page weight (5/20/50 sections = 7/22/53 distinct templates, up to 500 item-partial executions per render) × renders per process (1/2/3/5/10 — the amortization transition measured, not projected).

Variants:

| | strategy |
| --- | --- |
| T0 | raw PHP includes, one output buffer per partial |
| T0b | raw PHP includes, direct output, single buffer |
| T0c | PHP render functions loaded once per process — the manual equivalent of a compiled template |
| T1 | kaly-tpl |
| T2 | Twig, compilation inside the measured request (cold cache / fresh deploy) |
| T3 | Twig, pre-compiled cache (steady state) |

## Results — warm render cost per environment (structural, 50 sections, ms)

| variant | without OPcache | with OPcache |
| --- | ---: | ---: |
| T0 native | 7.8 | **0.51** |
| T0b direct | 8.6 | 0.41 |
| T0c functions | 0.48 | **0.34** |
| T1 kaly-tpl | 15.9 | 2.4 |
| T2 twig cold-cache | 2.9 (after in-request compile) | 2.1 |
| T3 twig warm-cache | **2.9** | 2.2 |

Total process cost at 50 sections × 10 renders, without OPcache: T0c 25 ms < T3 twig-warm 52 ms < T0 native 99 ms < T1 kaly-tpl 194 ms. **With OPcache: T0c 16 ms ≈ T0 native 19 ms < T1 45 ms < T3 twig-warm 60 ms.**

The amortization transition without OPcache (total process cost, 50 sections): Twig warm-cache overtakes native between 2 and 3 renders per process; T0c is ahead at every render count including the first.

## Findings

1. **The compilation ranking inverts with OPcache — the initial conclusion does not generalize.** Without OPcache, warm-compiled Twig renders 2.7× faster than native includes (2.9 vs 7.8 ms at 50 sections): the compiler eliminates the per-use include machinery — 551 instrumented includes per render, re-executed every render. **With OPcache the same native render drops 15× to 0.5 ms**, because includes stop recompiling the same bytecode — and warm-compiled Twig, roughly unchanged at 2.1–2.2 ms, becomes 4× *slower* than native. OPcache does not benefit one side of the comparison; it rewrites what the comparison is. Any verdict about template compilation that does not state the OPcache environment is meaningless.

2. **What compilation buys is loaded-once execution — and you do not need a compiler to get it.** T0c (plain PHP render functions, one `require` per process) is the fastest or joint-fastest variant in every environment and at every render count: 0.48 ms warm renders without OPcache, 0.34 with — beating compiled Twig itself (2.9 / 2.2). The file-based template model — `.phtml` included per execution — is where the cost lives, not in "interpretation" (there is none) and not in PHP itself. This is the measured version of the reviewer's hypothesis: **a callable template is the intermediate strategy**, and it does not require a template language, a parser or a compiler.

3. **Output buffers are a second-order cost.** Direct includes with a single buffer (T0b) barely differ from per-partial buffering (T0) — buffer creation is cheap next to includes. Both collapse together under OPcache. The include machinery dominates the file-based model, not the buffering strategy.

4. **kaly-tpl's runtime premium is small without OPcache but becomes the dominant term with it.** Warm renders: +2× over native without OPcache (15.9 vs 7.8), but +4.7× with OPcache (2.4 vs 0.5) — once includes stop costing, the per-render machinery of isolated scopes, path resolution, context and buffer creation in `inc()`/`each()` *is* the remaining cost. That is precisely the investigation list the reviewer proposed for kaly-tpl (path resolution, output buffers, context creation, intermediate allocations) — now ordered by measured importance. kaly-tpl keeps its flat profile everywhere: no compilation cliff, no artifact loading, no invalidation contract.

5. **Cold-cache compilation inside the request is the worst strategy at every size, in every environment** — up to 63 ms first render at 50 sections, and total process cost worse than native even at 10 renders. Compile at deployment, never lazily in production.

6. **Compilation is a correctness contract, not only a speed.** Measured invalidation behavior: a warm production cache (`auto_reload=false`) serves the **stale** template after source mutation — by design, silently — and renders the correct version only after recompilation (verified in a fresh process, since compiled class names cannot be reloaded in-process). File-based engines track the source immediately. *A compiled template cache stores code; correctness requires the rebuild to happen.*

7. **Real data treatment compresses the engine choice — the boundary of this experiment.** In the presentation workload at 50 sections × 10 renders without OPcache, per-item money+date formatting adds ~2.3 ms of engine-independent work per render: native warm renders go 7.8 → 10.1 ms while the ratios between engines shrink proportionally. The more real work templates contain, the less the engine matters in proportion of the total — and the more a fragment cache or a prepared view model (which avoid the treatment itself) dominate the optimization space. That is C5's territory; C3 isolates the engine cost and cannot answer it.

8. **Escaping output is not byte-portable across engines** — kaly-tpl emits `&apos;` where `htmlspecialchars()` emits `&#039;`. Semantic equivalence is the correctness contract; it holds per render across all cells.

## Environment validity

The OPcache measurements run inside the official `php:8.4-cli` container (`opcache.enable_cli=1`): within-process repetition is genuinely cached, but CLI opcache does not persist across processes — the PHP-FPM hot-cache environment (shared bytecode across requests) is approximated, not reproduced, and absolute numbers carry docker volume I/O noise. Cross-environment absolute comparisons are indicative; **within-environment rankings are the evidence**. The host PHP build cannot load OPcache at all (static build, dynamic loading unsupported) — the `opcacheActive` flag is measured inside every child process, not hardcoded.

## Limitations

- Synthetic templates render, escape and format; they do not translate, resolve permissions or call application helpers — see finding 7 for how treatment compresses the conclusion.
- One item type, one layout; compile cost scales with template count, render cost with page weight.
- Compile-time measurement includes loading the Twig compiler itself (fresh process): honest as deployment cost.
- T0c is hand-written PHP; what a real application would need is a discipline or a small tooling layer for writing templates as functions — the measurement says nothing about ergonomics.

## Protocol

```
php bin/template-cost.php --environments=local,docker-opcache   # full matrix
php bin/template-cost.php                                       # host only (CI)
php tests/assert-template-cost.php
make bench-template-cost / bench-template-cost-ci
```

The docker-opcache environment requires the `php:8.4-cli` image; the host-only default is what CI gates on.
