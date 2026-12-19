# Rigor Tax — Guarantee Propagation & Contract Evolution

## Question

**What does it cost to establish a guarantee once, preserve it across consumers, and maintain it when the contract evolves?**

This phase extends the Rigor Tax feasibility prototype. The prototype showed that runtime enforcement, analyzer compliance and consumer guarantees are distinct. This phase implements the trust model end to end and follows what happens when data crosses several consumers and when the contract changes.

The artifact is [`benchmarks/results/guarantee-propagation.json`](../../benchmarks/results/guarantee-propagation.json). Structural outcomes and source ripples are the primary evidence; timings are secondary and environment-dependent.

## Experimental design

The pipeline consumes a batch of order-like records containing:

- `sku`: non-empty string;
- `quantity`: positive integer;
- `unitPrice`: positive integer minor units.

Four consumer operations produce the canonical result: monetary total, quantity total, premium-line count and labels. The expected result is computed independently in `CanonicalReference`; valid implementations are not compared only with each other.

Two producers are modeled:

1. **Untrusted external input** — currently well-shaped data may still violate the contract.
2. **Trusted internal producer** — construction cheaply establishes the documented output contract. Array implementations reuse that guarantee directly. The DTO implementation has a representation-specific producer constructing validated readonly objects. The harness separately breaches the producer output after establishment to test the validity perimeter rather than assume it.

Seven implementations are compared:

| implementation | guarantee strategy |
|---|---|
| `phpdoc-shape` | precise PHPDoc array shape, no runtime establishment |
| `documented-suppression` | mixed input plus documented Mago expectations |
| `boundary-manual` | manual validation once at the input boundary |
| `boundary-assert` | shared `Kaly\Util\Assert` validation once at the boundary |
| `boundary-local-helpers` | local narrowing helpers once at the boundary |
| `repeated-defensive` | independent manual narrowing in each downstream consumer |
| `validated-dto` | validated readonly DTO construction, then typed consumption |

Defects are injected at the external input, after trusted producer establishment, and after the validation/representation boundary. The post-boundary injection is explicit harness-controlled mutation; it is not hidden inside the production consumer code.

## Canonical equivalence

All seven implementations produced the same canonical digest for valid external input and valid trusted internal input. Functional equivalence therefore does **not** imply equivalent guarantees.

One important counterexample: a numeric-string quantity was accepted by the PHPDoc and suppression implementations and produced the **same canonical digest** as valid input. Canonical equality is necessary for comparing representations, but it does not prove that the representation contract was respected.

## Guarantee propagation matrix

### Untrusted external input

| defect class | PHPDoc / suppression | boundary validation | repeated defensive | validated DTO |
|---|---|---|---|---|
| missing field | accepted with PHP warnings | rejected at boundary | rejected in consumer | rejected at boundary |
| negative quantity | silently accepted | rejected at boundary | rejected in consumer | rejected at boundary |
| numeric-string quantity | silently accepted, canonical digest unchanged | rejected at boundary | rejected in consumer | rejected at boundary |
| null unit price | silently accepted | rejected at boundary | rejected in consumer | rejected at boundary |

The precise PHPDoc shape and the documented suppression both had zero raw Mago diagnostics in the measured production pipeline scan. That analyzer-clean state did not establish runtime correctness for untrusted input.

### Trusted internal producer

When the internal contract is reused rather than revalidated, array-based boundary implementations consume the producer output directly. This is the desired end-to-end trust model: the cost is established by the producer, not duplicated at the pipeline boundary.

The breach probe then violates that assumption after establishment:

| implementation | post-establishment negative quantity |
|---|---|
| PHPDoc / suppression | silently propagates |
| boundary arrays reused through trust | silently propagates |
| repeated defensive | rejected in consumer |
| validated DTO producer | rejected at producer construction |

This is not a contradiction of boundary validation. It defines its perimeter: reusable array contracts depend on the absence of uncontrolled mutation after establishment. If that perimeter cannot be enforced, the guarantee does not propagate.

### After the validation boundary

For direct post-boundary mutation:

- mutable array implementations, including boundary-validated arrays, silently propagated negative quantity and empty sku;
- repeated defensive narrowing rejected them in the consumer;
- readonly DTO mutation was prevented by PHP and reported at representation level.

The DTO result is narrower than “objects are safe”: it demonstrates prevention of the tested post-construction semantic mutation. It does not establish batch-level invariants such as sku uniqueness.

## Cost of establishment and reuse

Structural counts per valid 100-record batch:

| implementation | narrowing calls in pipeline | source shape |
|---|---:|---|
| PHPDoc / suppression | 0 | 65/70 lines, 5 branch-like tokens |
| boundary implementations | 300 | 95–102 lines, 11–16 branch-like tokens |
| repeated defensive | 1200 | 155 lines, 51 branch-like tokens |
| validated DTO pipeline | 300 | 79 lines, 7 branch-like tokens, plus DTO class |

The trusted producer itself performs three semantic/type checks per record. Consequently, reuse does not eliminate the guarantee cost; it **moves and amortizes** it.

Measured medians for the full artifact (100 records; environment-dependent):

| implementation | untrusted external process | trusted reuse only | trusted producer + consumption |
|---|---:|---:|---:|
| phpdoc-shape | 13.7 µs | 11.7 µs | 39.3 µs |
| documented-suppression | 13.8 µs | 11.6 µs | 39.2 µs |
| boundary-manual | 36.4 µs | 11.5 µs | 39.2 µs |
| boundary-assert | 42.9 µs | 11.5 µs | 39.5 µs |
| boundary-local-helpers | 42.7 µs | 11.7 µs | 39.5 µs |
| repeated-defensive | 64.7 µs | 60.2 µs | 87.7 µs |
| validated-dto | 51.8 µs | 9.9 µs | 39.8 µs |

Interpretation must stay narrow:

- the external path measures validation or construction in the pipeline;
- the reuse path measures consumption after a guarantee already exists;
- the end-to-end trusted path includes the simple producer's establishment cost, which dominates this small batch;
- the reused array implementations converge because the same four consumer passes dominate once validation is removed;
- the DTO consumption path is slightly cheaper in this pipeline because property access replaces repeated array shape handling, but this is not a general DTO performance claim.

In this run, boundary validation and DTO preparation cost several times the unvalidated consumption path, while repeated defensive narrowing cost about five times it. These ratios are secondary environment-dependent evidence; the structural narrowing counts are the primary comparison.

## Contract evolution ripple

Four realistic changes were applied independently to each implementation. Migration copies are executable, namespace-isolated textual transformations. The artifact reports modified production files, diff locations, added/removed lines, analyzer diagnostics, valid-output preservation and intentionally incomplete migration outcomes.

The transformations are one plausible minimal remediation per implementation, not a claim that every team would migrate in the same way.

### 1. `unitPrice` becomes nullable

Semantics: `null` means a free line and is normalized to zero minor units.

Measured remediation footprint. Diff locations are unified-diff hunks lexically classified as validation/narrowing or PHPDoc contract changes; introduced/resolved diagnostics compare multisets by rule, file basename and normalized source line; net increase/decrease is also recorded, but a net-zero migration can still replace one diagnostic with another. Every corrected copy is exercised by one valid-output probe and one invalid-contract probe; persistent application-test migration is intentionally outside the small laboratory copy.

| implementation | source locations | validation/narrowing locations | PHPDoc locations | introduced / resolved diagnostics |
|---|---:|---:|---:|---:|
| phpdoc-shape | 2 | 1 | 2 | 6 / 0 |
| documented-suppression | 1 | 1 | 0 | 2 / 0 |
| boundary-manual | 4 | 1 | 3 | 1 / 1 |
| boundary-assert | 4 | 1 | 3 | 0 / 0 |
| boundary-local-helpers | 4 | 2 | 2 | 0 / 0 |
| repeated-defensive | 4 | 4 | 0 | 4 / 4 |
| validated-dto | 2 | 2 | 0 | 0 / 0 |

The small PHPDoc footprint is misleading: the migration had to introduce runtime normalization/validation and update both input and output contracts, so the implementation no longer remains “documentation only”. Mago then correctly reports several checks as redundant or impossible **relative to the documented shape**. Those are not proof that validation is unnecessary; they show disagreement between a contract documented as trustworthy and input that is actually untrusted.

### 2. Scalar representation changes to decimal major-unit strings

Semantics: external `unitPrice` becomes a two-decimal major-unit string; internal consumption remains integer minor units.

| implementation | source locations | validation/narrowing locations | PHPDoc locations | introduced / resolved diagnostics |
|---|---:|---:|---:|---:|
| phpdoc-shape | 2 | 2 | 2 | 3 / 0 |
| documented-suppression | 2 | 2 | 0 | 2 / 0 |
| boundary-manual | 2 | 2 | 0 | 1 / 1 |
| boundary-assert | 1 | 1 | 0 | 0 / 0 |
| boundary-local-helpers | 2 | 2 | 0 | 0 / 0 |
| repeated-defensive | 5 | 5 | 0 | 4 / 4 |
| validated-dto | 1 | 1 | 0 | 0 / 0 |

With no migration, the PHPDoc implementation accepted decimal input but produced a noncanonical digest; boundary implementations rejected it because the old contract no longer held. These are different incomplete-migration failure modes: silent semantic drift versus fail-closed rejection.

The repeated-defensive implementation needed conversion logic at every independent narrowing site, measured as five diff locations in this pipeline.

### 3. A stricter sku invariant

Semantics: `sku` must match `sku-` followed by exactly four digits.

| implementation | source locations | validation/narrowing locations | PHPDoc locations | introduced / resolved diagnostics |
|---|---:|---:|---:|---:|
| phpdoc-shape | 1 | 1 | 0 | 4 / 0 |
| documented-suppression | 1 | 1 | 0 | 2 / 0 |
| boundary-manual | 1 | 1 | 0 | 0 / 0 |
| boundary-assert | 2 | 2 | 0 | 0 / 0 |
| boundary-local-helpers | 1 | 1 | 0 | 0 / 0 |
| repeated-defensive | 4 | 4 | 0 | 0 / 0 |
| validated-dto | 1 | 1 | 0 | 0 / 0 |

Every corrected migration rejected the invalid sku and preserved valid output. Without migration, all implementations accepted the invalid sku because the stricter invariant did not exist anywhere.

The ripple difference is structural: one centralized establishment site versus four independent consumer sites. Total lines changed is not sufficient to see this; source locations and ownership are the important dimensions.

### 4. A new consumer requires unique skus

Semantics: the label consumer requires batch-level sku uniqueness.

Every implementation needed one source location in the measured pipeline because the stronger guarantee is consumer-scoped. The corrected migration rejected duplicates and preserved valid output. This is a counterweight to centralizing everything: a guarantee required by only one consumer may legitimately belong to that consumer unless it becomes a producer or domain invariant.

### Necessary versus incidental migration work

The necessary business work is small and common to every implementation: define zero-price semantics, convert decimal input exactly once per owner, enforce the stricter sku rule and enforce uniqueness for the stronger consumer. The incidental work differs by representation and analyzer strategy:

- optional pricing costs four total source locations in manual/Assert/local boundary copies, but only one or two of those are validation/narrowing; the rest are PHPDoc contract ripple;
- the same optional change costs four validation/narrowing locations in the repeated-defensive copy because every consumer independently owns narrowing;
- PHPDoc and suppression introduce new diagnostics when runtime enforcement is added under a documented trusted shape — evidence of a trust-boundary disagreement, not merely extra lines;
- optional and decimal manual/defensive migrations can have zero net diagnostic change while still replacing diagnostics: manual shows 1 introduced and 1 resolved, repeated defensive shows 4 introduced and 4 resolved, because the diagnostic-bearing validation line itself changed;
- the artifact records two behavioral migration probes per corrected copy and zero persistent application-test file changes; persistent test-suite migration is a deliberate scope limit of this small laboratory model.

## Diagnostic value

The artifact separates measured facts from manual guarantee classification.

Representative classifications:

| diagnostic situation | classification | measured anchor |
|---|---|---|
| PHPDoc pipeline has zero raw diagnostics | missing evidence of an established contract | negative and null semantic defects propagate silently |
| documented suppression has zero diagnostics | technically correct only inside a manually asserted upstream perimeter | same runtime propagation as PHPDoc |
| `mixed-assignment` before boundary narrowing | technically correct, but often no extra consumer guarantee needed | 1–4 raw warnings in boundary/DTO implementations while invalid input is already rejected |
| `mixed-assignment` in repeated defensive consumers | plausible risk confirmed by injection | 16 raw warnings; post-boundary defects are only caught because every consumer revalidates |
| redundant/impossible checks after migrating PHPDoc variant | technically correct if the docblock is true; missing evidence if it is only assumed | 6 optional-price, 3 decimal-price and 4 strict-sku introduced migration diagnostics |

Warning-count-driven remediation is not equivalent to guarantee improvement:

- suppression can remove pressure while adding no runtime guarantee;
- local narrowing can remove local evidence while leaving the producer contract unestablished;
- boundary validation establishes input guarantees but does not preserve them after uncontrolled mutation of arrays;
- validated immutable representations can preserve post-construction state, at the cost of representation construction and additional design constraints.

The investigation of whether Mago encourages local fixes is deliberately inconclusive as a claim about developer behavior. Structurally, mixed-type diagnostics are anchored at consumption expressions, so local narrowing is the visible quick fix. The measured ripple shows why that can be the wrong ownership boundary: the stricter sku migration touched four defensive consumer locations versus one or two centralized boundary/DTO locations.

## Filesystem follow-up: append record integrity

The follow-up is deliberately small. The existing Rigor Tax correctness gate now separates deterministic invariants from scheduling-dependent adversarial evidence: every run requires atomic-replacement samples to remain explicitly `old-complete` or `new-complete` and cooperative locking to prevent lost updates, while the full non-probe adversarial campaign additionally requires positive direct evidence of partial/mixed concurrent reads, a partial-or-mixed interrupted target, lost updates without coordination and unchecked mkdir-race warnings. A CI probe does not fail merely because the scheduler failed to reproduce those dangerous states. This phase then adds one focused probe: four concurrent workers appended fixed-size 128-byte records with and without cooperative locking.

Full-artifact result:

- 480/480 records parsed in both modes;
- 61,440/61,440 bytes written in both modes;
- no malformed tail bytes, invalid records or missing logical records.

This is a negative/inconclusive result, not a new guarantee. Small single-write appends to a regular file on the measured Linux environment did not corrupt records even without `LOCK_EX`. It does not prove portability, multi-write record atomicity, crash durability or correctness of read-modify-write cycles. Cooperative locking remains necessary when the guarantee is coordination across a critical section, as the Rigor Tax lost-update probes already showed.

## Limitations

1. The pipeline is intentionally small. It measures ownership and propagation mechanics, not a large application migration.
2. Migration copies use one plausible minimal remediation per implementation. They are executable evidence, not a prediction of every real migration.
3. Textual diff locations are a structural footprint metric, not a complete complexity score.
4. The trusted internal array model is valid only inside a no-uncontrolled-mutation perimeter. The breach probes intentionally violate that perimeter.
5. DTO evidence covers validated construction and readonly post-construction mutation. It does not generalize to all object designs or batch invariants.
6. Diagnostic classifications are manual interpretations anchored to measured defects; they are not analyzer-provided truth.
7. Timings are single-machine medians and secondary to structural counts.
8. The append probe is Linux-specific, fixed-size, small-record evidence and says nothing about crash durability.

## Reproduction

```sh
make bench-guarantee-propagation-ci  # CI-sized probe and structural assertions
make bench-guarantee-propagation     # full artifact and structural assertions
```
