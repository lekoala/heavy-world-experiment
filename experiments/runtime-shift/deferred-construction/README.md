# Deferred construction probe

This directory preserves the Kaly deferred-construction spike referenced by [the runtime-shift report](../../../docs/runtime-shift.md#the-deferred-construction-tax). It is a cross-repository probe, not a reusable benchmark harness: the original measurement compared disposable Composer vendor trees because two variants of the same PHP class names cannot coexist in one PHP-FPM worker.

The probe asks a narrow question: can conditional construction of Kaly's view/input capabilities reduce the shared-nothing PHP-FPM reconstruction cost, and do native PHP lazy objects change that trade-off?

## Inputs

Runtime and dependency evidence recorded in the artifacts:

- PHP **8.6.1** in `heavy-world-php86-real-site:1` (the runtime already supports PHP 8.4 lazy objects);
- OPcache enabled, JIT off, `zend.assertions=-1`;
- one php-fpm worker per variant, pinned to host CPU set `6`;
- `lekoala/kaly-di` **0.8.1** and `nyholm/psr7` **1.8.3**;
- Composer authoritative classmap;
- the minimal `Benchmark` module in [`minapp/`](minapp/), with one string action and one `View` action.

Compared Kaly sources:

1. **base-master**: Kaly `2453515` (`master` before the spike);
2. **closure-master**: Kaly `780c6e0`, represented by [`kaly-closure-factories-780c6e0.patch`](kaly-closure-factories-780c6e0.patch), where `RequestDispatcher` receives closure factories for conditional capabilities;
3. **proxy-master**: base-master plus [`kaly-native-lazy-proxy-spike.patch`](kaly-native-lazy-proxy-spike.patch), where the typed `ViewResponder` constructor dependency is a native lazy proxy;
4. **base-php84**: Kaly `322a9a0` from `experiment/php84-http-context`;
5. **proxy-php84**: base-php84 plus [`kaly84-native-lazy-proxy-spike.patch`](kaly84-native-lazy-proxy-spike.patch).

The closure candidate was useful as a measurement probe but is not the proposed final API. The proxy patches are deliberately local spikes, not a proposed kaly-di feature.

## Harness and probes

[`harness/`](harness/) contains the exact ad hoc front controllers and measurement drivers used for the paired samples. Each variant ran in a separate php-fpm container because the same class names cannot be swapped inside one worker. The drivers warm every variant, then collect three batches of 100 randomized alternating rounds.

The original front controllers use the spike container paths `/vendor-base`, `/vendor-lazy`, `/vendor-proxy`, `/vendor-84-base` and `/vendor-84-proxy`; reproducing the exact run means recreating those vendor trees from the pinned inputs above and mounting them at the same paths. The measurement drivers use the fixed loopback ports recorded in their source.

[`probes/`](probes/) contains the semantic probes:

- `lazy-proxy-behavior.php` and `lazy-proxy-behavior-php84.php` verify that a successful `ViewResponder` proxy initializes exactly once and keeps the declared constructor type;
- `lazy-fiber-reentrance.php` demonstrates that a lazy factory must not suspend: a second Fiber can observe uninitialized state;
- `error-view-construction.php` and `error-view-construction-php84.php` install an `ErrorViewInterface` and show that the boot-critical exception path forces `ViewResponder` construction at boot in every variant.

## Published artifacts

- [`runtime-shift-deferred-construction-string.json`](../../../benchmarks/results/runtime-shift-deferred-construction-string.json) — master, string action;
- [`runtime-shift-deferred-construction-view.json`](../../../benchmarks/results/runtime-shift-deferred-construction-view.json) — master, view action;
- [`runtime-shift-deferred-construction-php84-string.json`](../../../benchmarks/results/runtime-shift-deferred-construction-php84-string.json) — PHP 8.4 branch, string action;
- [`runtime-shift-deferred-construction-php84-view.json`](../../../benchmarks/results/runtime-shift-deferred-construction-php84-view.json) — PHP 8.4 branch, view action.

Structural counts are exact within a run. CPU timings are local paired measurements on a noisy VM; batch medians are stronger evidence than individual paired percentiles. No mixed-workload measurement was made: any break-even percentage derived from these cells is an illustrative arithmetic model, not a production measurement.
