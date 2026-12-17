# Phase IV iteration 1 — The Optimization Transfer: dependency resolution revisited

Does a library-level optimization transfer to the application lifecycle? This
experiment replays the C2 dependency-resolution matrix — same fixtures, same
consumer code, same correctness contracts — against kaly-di 0.7.1 (the locked
baseline) and kaly-di 0.8.0 (the optimized target), and explains the observed
differences with zendtop profiles.

**Answer, measured: the library-level gains are real and large — instance
re-lookups nearly eliminated, identifier normalization down 45%, duplicate
reflection down 57% — and they transfer to the complete fresh-process lifecycle
as a ~12% improvement in the configuration where the library does the most
work, and as nothing measurable in the production configuration. The lifecycle
is dominated by class loading, which no container optimization can remove. The
remaining lever, disabling eager registration assertions, does not eliminate
the validation work: it displaces it into the first resolution.**

## Environment isolation

The published Phase I–III results are untouched: heavy-world's dependency lock
still uses kaly-di 0.7.1, and the replay never upgrades it. The two measured
revisions live as pinned, parallel source trees under
`experiments/di-transfer/sources/` (gitignored, fetched by
`bin/di-transfer-setup.php`):

| revision | pinned commit |
|---|---|
| 0.7.1 | `aa6e088bb3eb7cde6bff104415e7b05375629f57` |
| 0.8.0 | `04434e385b51e4d97b5486ae67ccaf833b3276cc` |

Each measured child prepends a `Kaly\Di\` autoloader pointing at the selected
tree — the same consumer code, byte-identical, runs against either revision.
The mechanism mirrors kaly-di's own `KALY_SRC` benchmark harness.

### kaly-tests compatibility — isolated, not silently changed

kaly-tests 0.14.0 declares `lekoala/kaly-di: ^0.7`; the composer solver
therefore rejects kaly-di 0.8.0 (verified in a scratch project). The actual
surface kaly-tests consumes is `Kaly\Di\Injector` only, and `Injector.php` is
byte-identical between the two revisions — so the runtime behavior of
kaly-tests is unaffected. The constraint conflict is documented here rather
than resolved: heavy-world keeps kaly-tests 0.14.0 + kaly-di 0.7.1 in its
lock, exactly as the baseline froze it, and the experiment measures the 0.8.0
tree in isolation.

## Matrix

Mixed graphs of 50/200/500 services, with and without 2N unused registrations,
fresh processes throughout, `zend.assertions` 1 and −1, host PHP 8.4 static
(no OPcache — it cannot load dynamic extensions) and `php:8.4-cli` docker with
`opcache.enable_cli=1`. Four modes: `ref` (reflection-based manual
instantiation, library-independent), `default071`, `default080` (identical
consumer code), `noeager080` (`new Definitions(false)` — an explicit
diagnostic-policy change, never a transparent optimization). 3 samples per
cell, medians, every sample's structural evidence preserved in
`benchmarks/results/di-transfer-cost.json`.

## Results

### Host, assertions enabled, 2N unused registrations — the dev configuration

| size 500 | definitions ms | resolution ms | 2nd pass ms | autoloads | total ms |
|---|---:|---:|---:|---:|---:|
| ref | 0 | 8.6 | 0.46 | 500 | 11.8 |
| default071 | 28.9 | 3.3 | 3.63 | 1500 | 40.1 |
| default080 | 25.5 | 2.7 | 2.87 | 1500 | 35.2 |
| noeager080 | 1.0 | 20.8 | 2.34 | 500 | 28.2 |

### Host, assertions disabled — the production configuration

| size 500, unused | definitions ms | resolution ms | total ms |
|---|---:|---:|---:|
| ref | 0 | 8.2 | 11.3 |
| default071 | 0.65 | 11.7 | 19.1 |
| default080 | 0.69 | 11.0 | 17.5 |
| noeager080 | 0.67 | 10.6 | 17.2 |

The same convergence holds at every size and in the docker+OPcache
environment: with assertions compiled out, the eager-validation difference
disappears and the versions are indistinguishable within noise.

## What the profiles explain

zendtop profiles of the size-200 dev-configuration cell (artifacts in
`benchmarks/results/di-transfer-profiles/*.ztp`, aggregation in
`analysis.json`). Profiled runs distort absolute timings — the profiler's
per-call overhead amplifies call-count differences — so **all performance
conclusions come from the unprofiled matrix above**; the profiles explain them
through call counts and allocation volumes, which are structural.

| category | default071 calls | default080 calls | Δ |
|---|---:|---:|---:|
| instance lookups (`Container::get/has`) | 2391 | **13** | −99% |
| identifier normalization (`canonicalName`, `key`, `writableId`, …) | 16118 | 8926 | −45% |
| reflection (`ReflectionCache::reflection`, native `Reflection*`) | 926 | 400 | −57% |
| reflection cumulative allocations | 310 kB | 145 kB | −53% |
| availability checks (guards) | 2926 | 2494 | −15% |
| registration, parameter resolution, callbacks | unchanged | unchanged | — |

Cumulative allocations are reported as allocation volume, not retained memory;
retained memory is addressed separately below.

### The transfer ceiling, structurally

The largest self-time category in every profile is `non_kaly` — the
autoloader closures and the includes they perform. Class loading dominates
the fresh-process lifecycle exactly as C2 established, and no container
optimization can remove it: it is the price of the classes themselves. The
library's entire internal cost is a minority share of the lifecycle even in
the dev configuration. This is the structural reason a −99% instance-lookup
improvement becomes a ~12% lifecycle improvement.

### Work eliminated versus work displaced

- **Eliminated** (default080 vs default071): duplicate reflection, redundant
  normalization, repeated instance lookups during resolution. The resolution
  phase itself is faster (3.3 → 2.7 ms at size 500) *and* the definitions
  phase slightly cheaper.
- **Displaced** (noeager080): registration cost collapses (28.9 → 1.0 ms)
  because the eager availability checks are what autoload the 1000 unused
  classes — but first resolution absorbs the class loading plus the lazy
  validation and more than doubles past the manual reference (20.8 vs 8.6 ms).
  The total improves (40.1 → 28.2 ms) because the validation work on unused
  services is never paid at all, not because it became cheaper.
- **Unaffected**: PHP bootstrap, the manual reference floor, container build,
  and the entire production-configuration lifecycle.

### The reused-process dimension

The second in-process lifecycle (`2nd pass` column) costs 2.3–3.6 ms where the
first cost 28–40 — the overwhelming majority of the fresh-process cost is
one-time class loading and registration that worker reuse amortizes entirely.
For long-lived workers the upgrade's resolution-side gains matter relatively
more; for PHP's shared-nothing per-request model they mostly do not apply.

## Diagnostic guarantees

D-C is not a transparent optimization. With eager assertions enabled, an
invalid registration — including one inside an unused service — fails at
registration time. With `eagerAssertions=false`, unused invalid registrations
are never validated at all, and invalid used registrations fail at first
resolution instead of at boot. The structural gate contractualizes the
behavioral signature: unused classes are autoloaded exactly when eager
assertions are active. kaly-di 0.7.1 does not support the flag at all; the
probe in the artifact records that passing it surfaces explicitly rather than
silently degrading.

## zendtop: availability, compatibility, overhead

- Source: `github.com/prateekbhujel/zendtop`, pinned commit
  `6c178387572334510a0fac38a11709a4feab7f49`, **built from source** with phpize
  inside the docker `php:8.4-cli` image — no prebuilt binaries, no installer
  script. The project is young (first public commits December 2025) and
  maintained by a PHP tooling author with a longer public history; it is
  treated as an optional diagnostic tool, never a dependency.
- **Host PHP cannot load it**: the heavy-world host binary is a static build
  (`--disable-shared`) with no dynamic extension support — the same reason it
  cannot load OPcache. Profiling therefore runs in the docker environment,
  which is already a Heavy World measurement environment.
- The profiled process *is* the workload child — `zendtop run -- php
  bin/di-transfer-cycle.php …` — so capture covers the complete lifecycle,
  not an orchestrator.
- **Overhead, measured**: unprofiled child wall versus profiled wall for the
  same cell is +16% to +33% for these short-lived, call-dense processes. The
  distortion is proportional to call counts, so profiled timings cannot be
  compared across versions; they are used only for within-profile attribution.
  zendtop stays optional: nothing in CI requires it.

## Correctness contracts

`tests/assert-di-transfer.php` — structural, no timing thresholds:

- cross-version equivalence: every mode instantiates exactly one instance per
  used service, shares it by identity, and rebuilds nothing on repeated
  resolution — in both revisions;
- laziness: unused registrations are autoloaded exactly when the eager
  diagnostic policy is active, never otherwise;
- environment honesty: OPcache state observed inside each child matches what
  the cell claims;
- capability probe: 0.7.1 rejects the eagerAssertions flag explicitly, 0.8.0
  accepts it.

All contracts hold across the 96 mode-cells of the full matrix.

## Reproduce

```sh
php bin/di-transfer-setup.php          # fetch pinned 0.7.1 / 0.8.0 trees
make bench-di-transfer                 # full matrix, host + docker opcache
# optional profiling (requires a zendtop source checkout built in docker):
php bin/di-transfer-profile.php --zendtop=/path/to/zendtop
php bin/di-transfer-analyze.php        # re-aggregate existing .ztp artifacts
```

Artifacts: `benchmarks/results/di-transfer-cost.json` (96 mode-cells with
per-sample evidence), `benchmarks/results/di-transfer-profiles/` (.ztp +
analysis).

## Transfer summary

| dimension | verdict |
|---|---|
| library-level gains | real and large: instance lookups −99%, normalization −45%, reflection −57% |
| complete-lifecycle gain, dev config | ~12% at size 500 with unused registrations |
| complete-lifecycle gain, prod config | none measurable — assertions compile out |
| work eliminated | duplicate reflection, redundant normalization, instance re-lookups |
| work displaced | eager validation moves into first resolution when disabled |
| diagnostic guarantees | changed by D-C: unused invalid registrations never validated |
| unaffected costs | bootstrap, class loading floor, container build, production lifecycle |
