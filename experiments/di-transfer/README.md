# Phase IV iteration 1 — The Optimization Transfer: dependency resolution revisited

Does a library-level optimization transfer to the application lifecycle? This
experiment replays the C2 dependency-resolution matrix — same fixtures, same
consumer code, same correctness contracts — against kaly-di 0.7.1 (the locked
baseline) and kaly-di 0.8.0 (the optimized target), and explains the observed
differences with zendtop profiles.

**Answer, measured: the optimization eliminates roughly a quarter of all
function calls in the workload process, and the elimination transfers — but
the transfer is bounded by what the library does not control. In the dev
configuration the complete first lifecycle improves by ~15%; once classes are
loaded the same lifecycle improves by 20–30%; with assertions disabled the
versions converge within measurement variability. The remaining lever,
disabling eager registration assertions, both displaces work (needed-class
loading moves into first resolution) and eliminates it (unused classes are
never loaded at all) — and abandons diagnostics rather than deferring them.**

## Environment isolation

The published Phase I–III results are untouched: heavy-world's dependency lock
still uses kaly-di 0.7.1, and the replay never upgrades it. The two measured
revisions live as pinned, parallel source trees under
`experiments/di-transfer/sources/` (gitignored, fetched by
`bin/di-transfer-setup.php`, which verifies the exact pinned commit and the
absence of local modifications):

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
tree in isolation. psr/container requirements are unchanged (`^1.1.2|^2.0.2`
in both revisions).

## Matrix

Synthetic mixed graphs of 50/200/500 services — a topology of shared
dependencies where every registration is a class-to-self binding; the matrix
does not cover the factory, interface and scalar-parameter diversity of a real
application — with and without 2N unused registrations, fresh processes
throughout, `zend.assertions` 1 and −1, host PHP 8.4 static (no OPcache — it
cannot load dynamic extensions) and `php:8.4-cli` docker with
`opcache.enable_cli=1`. Four modes: `ref` (the unchanged C2 reference — direct
instantiation emitted by the graph generator in dependency order, exactly what
a compiled container would emit), `default071`, `default080` (identical
consumer code), `noeager080` (`new Definitions(false)` — an explicit
diagnostic-policy change, never a transparent optimization).

Two artifacts: the full matrix at 3 samples per cell
(`di-transfer-cost.json`) and a confirmatory re-run of the size-500 cells at
9 interleaved samples (`di-transfer-cost-confirmatory.json`). Interleaving
rotates the variant order every sample round, so systematic ordering effects
cancel across variants instead of accumulating on the first-measured one. The
confirmatory artifact exists because the 3-sample docker dispersion was too
wide to conclude anything in the production configuration — dispersion
(min/max) is published alongside the medians.

## Lifecycle delimitation

- `firstLifecycleMs` — definitions + container creation + first resolution.
  This is the boundary this report reasons about.
- `secondLifecycleMs` — the same lifecycle repeated in the same process, with
  classes already loaded. This models a long-lived application worker or a
  test suite rebuilding its resources — **not** PHP-FPM, which does not
  preserve objects or applicative static caches between requests.
- `harnessTotalMs` — the honest cost of the whole child process including
  identity proofs, repeated resolutions and the second pass. It is never
  presented as a request cost.

## Results — first lifecycle, size 500 + 1000 unused registrations

Medians of 9 interleaved samples; min–max in parentheses. Full per-sample
evidence in the confirmatory artifact.

| environment | ref | default071 | default080 | noeager080 |
|---|---:|---:|---:|---:|
| host, assertions ON | 12.8 (9.6–23.5) | 39.2 (30.2–55.6) | 33.1 (28.6–57.9) | 20.2 (12.9–34.5) |
| host, assertions OFF | 9.9 (8.8–21.3) | 13.2 (12.6–14.5) | 12.5 (12.0–20.8) | 12.9 (12.0–15.1) |
| docker OPcache, assertions ON | 15.4 (13.8–31.0) | 49.7 (43.6–134.9) | 47.8 (42.5–90.4) | 22.1 (19.4–58.7) |
| docker OPcache, assertions OFF | 14.5 (14.0–31.4) | 19.6 (19.1–22.3) | 19.6 (18.1–57.6) | 19.1 (18.5–34.0) |

Second lifecycle (same process, classes loaded), host assertions ON:
default071 5.0 ms, default080 3.0 ms, noeager080 2.4 ms, ref 0.09 ms — the
20–30% warm advantage is consistent with the reviewer's independent reading
of the first artifact (32%, 26%, 29%, 21% at sizes 50–500). Smaller sizes in
the main matrix show the same ordering.

The runtime optimization is measurable once classes are loaded. Its impact on
the complete cold lifecycle is smaller and, in several configurations,
obscured by measurement variability — in the production configuration
(assertions OFF) the three container modes are indistinguishable within
dispersion at every size, and neither regression nor equivalence can be
claimed beyond that.

## What the profiles explain

zendtop profiles of the size-200 dev-configuration cell (artifacts in
`benchmarks/results/di-transfer-profiles/*.ztp`, aggregation in
`analysis.json`). Profiled runs distort absolute timings — the profiler's
per-call overhead amplifies call-count differences — so **all performance
conclusions come from the unprofiled matrix above**; the profiles explain them
through call counts and allocation volumes, which are structural.

Classification is by **responsibility**, not by method name — 0.8.0 replaces
the `get`/`has`/`hasEntry` internal paths with
`locateEntry`/`resolveAvailable`/`resolveCanonical`, and a name-based
comparison would mistake renamed work for eliminated work.

| responsibility | default071 calls | default080 calls | Δ |
|---|---:|---:|---:|
| instance location (get/has/hasEntry + locateEntry/resolveAvailable/resolveCanonical) | 2391 | 1339 | −44% |
| identifier normalization (`canonicalName`, `key`, `writableId`, …) | 16118 | 8926 | −45% |
| native reflection re-derivation (`Reflection::getParameterTypes`, native `Reflection*`) | 526 | **0** | eliminated |
| reflection cache access (`ReflectionCache::reflection`) | 400 | 400 | unchanged |
| **total function calls, whole process** | **35347** | **25804** | **−27%** |

Reflection cache access is unchanged because there was no duplicate reflection
to eliminate there — the cache was already hit once per class per process in
0.7.1. What 0.8.0 eliminates is the repeated *re-derivation* of parameter
types through native reflection during resolution. Cumulative allocations are
reported as allocation volume, not retained memory; the child's memory figure
is an end-of-cycle process footprint (both containers may still be live), not
one lifecycle's retained memory.

### The transfer ceiling, structurally

The largest self-time category in every profile is `non_kaly` — the
autoloader closures and the includes they perform. Class loading dominates
the fresh-process lifecycle exactly as C2 established. A container cannot make
loading the classes it needs cheaper — but it can avoid loading classes it
never needs, which is precisely what the eager-validation policy does and
undoes.

### Work eliminated versus work displaced — both, separately

- **Eliminated in default080 vs default071**: native reflection re-derivation
  (526 → 0), nearly half the normalization and instance-location calls. The
  resolution phase itself is faster and the second lifecycle confirms the
  transfer once class loading is out of the way.
- **Displaced in noeager080**: the loading of *needed* classes moves from
  registration into first resolution — registration collapses because the
  eager availability checks are what autoloaded the world, but first
  resolution absorbs the same loading plus lazy validation.
- **Eliminated in noeager080**: the loading of *unused* classes never happens
  at all (500 vs 1500 autoloads — structural evidence). This is genuine
  elimination, and it is what makes the option net-positive in the dev
  configuration.
- **Abandoned in noeager080**, measured by the invalid-binding probe: with
  eager assertions, an invalid binding fails at registration in both revisions,
  used or unused. Without them, an invalid *used* binding fails at first
  resolution, and an invalid *unused* binding **never fails at all** — the
  diagnostic is not deferred, it is gone. Full matrix in the artifact under
  `meta.invalidBindingProbe`; the structural gate contractualizes every cell.
- **Unaffected**: PHP bootstrap, the manual reference floor, container build,
  and the production-configuration lifecycle within variability.

### The reused-process dimension

The second in-process lifecycle costs 2–5 ms where the first cost 20–50 — the
overwhelming majority of the fresh-process cost is one-time class loading and
registration. What reuses it is a long-lived application worker or a test
suite that rebuilds its container per test — not PHP-FPM, whose workers do
not preserve objects or applicative static caches between requests. For the
shared-nothing per-request model, only the cold lifecycle applies, and the
upgrade's transfer there is bounded as measured above.

## Diagnostic guarantees

D-C is not a transparent optimization, and the probe shows the guarantee
change is twofold: validation is *deferred* for used bindings and *abandoned*
for unused ones. kaly-di 0.7.1 does not support the flag at all; the probe in
the artifact records that passing it surfaces explicitly rather than silently
degrading.

## zendtop: availability, compatibility, overhead

- Source: `github.com/prateekbhujel/zendtop`, pinned commit
  `6c178387572334510a0fac38a11709a4feab7f49`, **built from source** with phpize
  inside the docker `php:8.4-cli` image (`cd ext && phpize && ./configure &&
  make`) — no prebuilt binaries, no installer script. The project is young
  (first public commits December 2025) and maintained by a PHP tooling author
  with a longer public history; it is treated as an optional diagnostic tool,
  never a dependency.
- **Host PHP cannot load it**: the heavy-world host binary is a static build
  (`--disable-shared`) with no dynamic extension support — the same reason it
  cannot load OPcache. Profiling therefore runs in the docker environment,
  which is already a Heavy World measurement environment.
- The profiled process *is* the workload child — `zendtop run -- php
  bin/di-transfer-cycle.php …` — so capture covers the complete lifecycle,
  not an orchestrator.
- **Overhead, measured**: unprofiled child wall versus profiled wall for the
  same cell is +36% to +75% in the final measurement (the figure itself varies with machine load, which is the point — it is environment-dependent noise, not a constant) for these short-lived, call-dense processes. The
  distortion is proportional to call counts, so profiled timings cannot be
  compared across versions; they are used only for within-profile attribution.
  zendtop stays optional: nothing in CI requires it.

## Correctness contracts

`tests/assert-di-transfer.php` — structural, no timing thresholds, verified in
**every sample** of every cell:

- cross-version equivalence: every mode instantiates exactly one instance per
  used service, shares it by identity, and rebuilds nothing on repeated
  resolution — in both revisions;
- laziness: unused registrations are autoloaded exactly when the eager
  diagnostic policy is active, never otherwise;
- environment honesty: OPcache state observed inside each child matches what
  the cell claims;
- diagnostic-guarantee matrix: registration-time failure with eager
  assertions, resolution-time failure for used bindings without them, no
  failure at all for unused invalid bindings;
- capability probe: 0.7.1 rejects the eagerAssertions flag explicitly, 0.8.0
  accepts it.

All contracts hold across the full matrix (24 cells) and the confirmatory
artifact (8 cells × 9 samples).

## Reproduce

```sh
php bin/di-transfer-setup.php          # fetch + verify pinned 0.7.1 / 0.8.0 trees
make bench-di-transfer                 # full matrix, host + docker opcache
php bin/di-transfer-cost.php --sizes=500 --samples=9 \
  --out=benchmarks/results/di-transfer-cost-confirmatory.json
# optional profiling (requires a zendtop source checkout built in docker):
php bin/di-transfer-profile.php --zendtop=/path/to/zendtop
php bin/di-transfer-analyze.php        # re-aggregate existing .ztp artifacts
```

Artifacts: `benchmarks/results/di-transfer-cost.json`,
`benchmarks/results/di-transfer-cost-confirmatory.json` (per-sample evidence),
`benchmarks/results/di-transfer-profiles/` (.ztp + analysis).

## Transfer summary

| dimension | verdict |
|---|---|
| library-level gains | −27% of all function calls process-wide; native reflection re-derivation eliminated; normalization −45%; instance location −44% |
| cold-lifecycle gain, dev config | ~15% at size 500 with unused registrations (39.2 → 33.1 ms, medians of 9) |
| warm-lifecycle gain (classes loaded) | 20–30% — consistent across sizes and with the first reading |
| production config | no separation within measurement variability — neither regression nor equivalence claimed |
| work eliminated | reflection re-derivation; unused-class loading when validation is lazy |
| work displaced | needed-class loading moves into first resolution when validation is lazy |
| diagnostic guarantees | deferred for used bindings, abandoned for unused ones — probe-verified |
| unaffected costs | bootstrap, needed-class loading floor, container build |
