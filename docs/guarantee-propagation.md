# Guarantee Propagation and Contract Evolution

*What it costs to establish a guarantee once, preserve it across consumers, and maintain it when the contract changes.*

## The question

When data crosses an application, where should correctness guarantees be established? Can consumers trust a producer? Does analyzer confidence prove runtime enforcement? And what happens when the contract evolves?

The experiment uses a small end-to-end order-processing pipeline with untrusted and trusted producers, several consumers, injected defects and executable migration copies. Canonical output remains equivalent; compared implementations are not assumed to provide identical guarantees.

## Analyzer-clean is not correctness proof

Precise PHPDoc array shapes and documented analyzer suppressions can make consumption analyzer-clean while semantic defects propagate silently. In the measured defect matrix, those variants accepted the injected invalid batches in the measured matrix when input was untrusted. Boundary-validation variants rejected them.

This does not make PHPDoc useless. It means a documented shape is evidence about a contract only when the producer or boundary actually establishes that contract.

## Establishing once moves cost; it does not erase it

Boundary validation and DTO preparation cost more than unvalidated consumption, but repeated defensive narrowing multiplies the work. In the 100-record structural count:

| Implementation family | Narrowing calls in pipeline |
|---|---:|
| PHPDoc / documented suppression | 0 |
| boundary implementations | 300 |
| repeated defensive narrowing | 1,200 |
| validated DTO pipeline | 300 |

A trusted internal producer still performs the establishment checks. Reuse amortizes that cost across consumers; it does not make the guarantee free.

## Propagation has a lifetime

A guarantee established at a boundary does not automatically survive uncontrolled mutation.

The trusted-array implementations propagated a post-establishment negative quantity silently. Repeated defensive narrowing rejected it in consumers, but multiplied narrowing work. The readonly validated DTO rejected or prevented the tested mutation paths.

The precise conclusion is bounded: boundary validation is correct inside the perimeter where the established representation cannot be silently invalidated. Outside that perimeter, the guarantee does not propagate merely because validation once happened.

## Contract evolution exposes ownership

Four realistic changes were applied independently to each implementation: nullable price, decimal scalar representation, stricter sku invariant and a new consumer-scoped uniqueness rule.

The ownership difference is structural:

| Contract change | Centralized boundary/DTO footprint | Repeated defensive footprint |
|---|---:|---:|
| stricter sku invariant | 1–2 source locations | 4 consumer locations |
| decimal representation | 1–2 source locations | 5 narrowing locations |
| consumer-scoped sku uniqueness | 1 consumer location | 1 consumer location |

The uniqueness case is the counterweight. A guarantee required by only one consumer may legitimately belong to that consumer unless it becomes a producer or domain invariant.

The experiment also separates necessary business work from incidental ripple: some migrations changed validation logic, while others mainly changed PHPDoc contracts or analyzer expectations. Total line count alone does not expose that difference.

## Diagnostic value is not warning removal

Representative Mago diagnostics were classified by the guarantee they actually added:

- some diagnostics demonstrated correctness defects;
- some were plausible risks confirmed only after injection;
- some were missing evidence that a contract was established;
- some were technically correct relative to a documented shape but required no additional consumer guarantee.

Warning-count-driven remediation is therefore not the same as guarantee improvement. Suppression can remove pressure while adding no runtime guarantee. Local narrowing can satisfy the analyzer while leaving the producer contract unestablished. Boundary validation establishes input guarantees but does not preserve mutable arrays after uncontrolled mutation.

## Filesystem follow-up

The deliberately small append follow-up found no corruption in 480 fixed-size 128-byte records, with or without cooperative locking, on the measured Linux workload. That is a negative/inconclusive result, not a portability or durability guarantee. Earlier adversarial filesystem evidence still separates complete writes, atomic visibility, writer coordination and crash durability.

## Practical decision guide

For each guarantee, write down:

1. **what is guaranteed** — type, shape, semantic invariant or uniqueness;
2. **who establishes it** — external boundary, trusted producer or consumer;
3. **where it is valid** — batch, request, object lifetime, transaction or process;
4. **what can invalidate it** — mutation, representation conversion, retry or evolution;
5. **which consumers actually require it**;
6. **what evidence proves it** — runtime rejection, canonical probe, analyzer contract or migration test.

Then place validation at the smallest ownership boundary that preserves the guarantee. Do not centralize consumer-specific invariants merely to reduce analyzer warnings.

## Validity perimeter

The pipeline is intentionally small. Migration copies are executable evidence using one plausible minimal remediation per implementation, not a prediction of every real migration. Diagnostic classifications are manual interpretations anchored to measured defects. Timings are secondary; structural narrowing counts, defect outcomes and migration footprints are primary.

## Evidence

- [Guarantee propagation experiment](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/guarantee-propagation/README.md)
- [Raw measured artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/guarantee-propagation.json)
- [Rigor tax feasibility prototype](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/rigor-tax/README.md)
- [Cross-phase synthesis](synthesis.md)
