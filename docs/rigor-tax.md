# The Rigor Tax

*What it costs to prove that correct-looking work is actually correct.*

## The question

What is the cost of validation, narrowing, assertions and defensive filesystem operations — and which guarantee does each mechanism actually purchase?

This feasibility prototype separates validation, coercion, fallback and assertions. It also separates analyzer confidence from runtime enforcement. It is not a claim that every defensive helper is wasteful.

## Typed boundaries

For untrusted external data, strict manual validation, `Assert` validation and local helper validation rejected all seven injected invalid cases at the boundary. Repeated consumer-side validation rejected the same cases, but performed **900 field validations per 100-record batch** versus **300** for boundary validation in the measured pipeline.

The direct, precise-PHPDoc, documented-suppression and permissive-`Types` variants accepted the invalid cases. The important comparison is not “annotations are bad”. It is narrower:

- precise PHPDoc can make consumption analyzer-visible without validating runtime input;
- documented suppression can make the analyzer green while only recording an upstream-contract assumption;
- permissive coercion implements a different contract and must not be treated as strict validation;
- a contract annotation is valuable when the producer genuinely establishes the contract.

The follow-up guarantee-propagation phase later tested the internal trust model end to end.

## Filesystem guarantees are separate contracts

The filesystem probes distinguish guarantees that are often collapsed into “safe write”:

| Consumer contract | Minimum sufficient mechanism supported by the prototype |
|---|---|
| process-owned temporary file | checked complete write |
| completed benchmark artifact | checked complete write |
| shared cache or live configuration | atomic replacement for reader visibility |
| shared mutable counter/state | coordination around the complete read-modify-write critical section |
| critical state after crash | none of the compared variants; durability is outside their contract |

A checked non-atomic write detects ordinary write failure after the operation returns, but a concurrent reader can still observe a partial file. Atomic replacement preserved old-or-new visibility in the Linux probes, but left temporary residue after killed writers, did not coordinate read-modify-write updates and replaced rather than followed a symlink in the tested minimal implementation.

These are different guarantees. None of the prototype variants establishes crash durability.

## Abstractions move complexity; they do not erase it

Symfony Filesystem is a useful counterexample to a simplistic “less code is better” reading: it increased useful guarantees while reducing consumer-code complexity. The complexity is centralized in a dependency rather than eliminated, and the implementation may provide behavior beyond a minimal consumer contract.

The right comparison is therefore feature set and guaranteed failure modes, not library identity or adapter line count alone.

## Practical decision guide

Before choosing a rigor mechanism, state:

1. whether the data is untrusted input or an already established internal contract;
2. whether the operation validates, coerces, falls back or asserts an invariant;
3. which runtime failure must become visible;
4. which static-analysis evidence is genuinely established;
5. whether readers can observe intermediate filesystem states;
6. whether writers coordinate a critical section or merely replace a file atomically;
7. whether durability after crash is part of the contract.

Then choose the smallest mechanism that establishes exactly the required guarantee.

## Current status

This is a measured feasibility prototype. Its important outcome was enough signal to justify the guarantee-propagation phase, not a general policy for Kaly, Mago or dependency selection. Append concurrency was later explored narrowly in the guarantee-propagation follow-up; Windows and crash durability remain outside the evidence.

## Evidence

- [Rigor tax feasibility prototype](https://github.com/lekoala/heavy-world-experiment/blob/main/experiments/rigor-tax/README.md)
- [Raw measured artifact](https://github.com/lekoala/heavy-world-experiment/blob/main/benchmarks/results/rigor-tax.json)
- [Guarantee propagation public report](guarantee-propagation.md)
- [Cross-phase synthesis](synthesis.md)
