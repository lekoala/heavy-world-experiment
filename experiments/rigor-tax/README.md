# Rigor tax — feasibility prototype

Source artifact: [`benchmarks/results/rigor-tax.json`](../../benchmarks/results/rigor-tax.json).

## Question

How much additional correctness or useful assurance does each increment of rigor purchase, and what complexity does it introduce in exchange?

This is deliberately a feasibility prototype, not a complete phase. Runtime narrowing overhead is secondary. The primary evidence is the relation between three kinds of guarantee:

| Guarantee | Meaning | Beneficiary |
|---|---|---|
| semantic | business correctness and invariants | application |
| contractual | properties provided to consumers of an API or representation | code consumer |
| instrumental | properties a static analyzer can establish | static analyzer |

The central risk is a mismatch: improving instrumental certainty can require executable code without improving semantic correctness, while a technically correct warning can concern a guarantee the consumer contract does not need.

The prototype does not assume that helper proliferation exists at scale. The prior inventory did not establish that claim, and the negative inventory remains part of the evidence.

## Typed data boundaries

### Design

Eight implementations process the same valid batch of 100 records. Each record has a non-empty string `sku`, positive integer `quantity` and positive integer `unitPrice`. The valid canonical result is identical across all eight variants.

| Variant | Runtime validation contract |
|---|---|
| `direct` | direct array reads, no validation |
| `phpdoc-shape` | precise array-shape contract, no runtime validation |
| `suppressing-internal` | direct runtime plus documented analyzer expectations/suppressions, valid only if the upstream internal contract is real |
| `boundary-strict` | explicit validation once at the input boundary |
| `defensive-everywhere` | the same validation repeated before each consumption pass |
| `shared-assert` | boundary narrowing through `Kaly\Util\Assert` |
| `shared-types-permissive` | permissive narrowing through `Kaly\Util\Types`, with fallback values |
| `local-helpers` | boundary validation through local `asString`/`asInteger`-style helpers |

The defect suite injects a missing key, `null`, numeric-string representation, negative quantity, wrong SKU type, empty SKU and a list-shaped record. These are contractual, representational or semantic defects. The two trust models are interpretation contexts rather than separate timing matrices:

- **untrusted external data** — the shape is not established before processing;
- **internal established data** — the contract has already been established upstream, so injected defects represent a breach of an internal invariant.

The prototype does not implement two real upstream producers. The internal-established case is therefore an interpretation model, not end-to-end proof that consumer validation can be removed safely in a real producer/consumer chain. A fuller phase needs an internal producer whose invariants are actually established and tested, then must trace that guarantee through PHP, Mago and downstream consumers.

Validation, coercion, fallback and assertions are not interchangeable. In particular, `Types` is intentionally permissive and `Assert` reports a broken invariant rather than collecting user-facing validation violations.

### Defect-detection result

Every strict boundary implementation — manual, `Assert` and local helpers — rejected all seven invalid cases at the boundary. `defensive-everywhere` rejected all seven at consumption. The direct, PHPDoc-shape, suppressing-internal and permissive-`Types` variants accepted every invalid case, sometimes with PHP warnings for missing keys but without a contract rejection.

The important comparisons are `direct` versus `phpdoc-shape` and `direct` versus `suppressing-internal`: each pair has the same runtime behavior, while its instrumental visibility is very different. A precise PHPDoc contract is excellent when the contract is genuinely established upstream; it is not evidence that untrusted input has been validated.

This does not make the PHPDoc contract useless. In a fully analyzable application it can expose callers that pass unestablished data and can make the consumer contract precise. The separation is narrower and important: the annotation can move a guarantee into the analyzer when the whole call chain is visible, but it performs no runtime validation when the process nevertheless receives data violating that contract.

The trust model changes the interpretation of the same code. For untrusted external data, `phpdoc-shape` and the permissive fallback are insufficient for the strict contract. For internal data whose contract is already established upstream, `phpdoc-shape` is the minimal runtime shape, boundary validation is potentially duplicate assurance, and `defensive-everywhere` is measurable redundant assurance: it detects the contract breach but repeats the same narrowing before every consumption pass. The artifact therefore records defect detection and redundancy separately rather than treating more runtime checks as automatically better.

`suppressing-internal` sharpens the zero-unexplained-warnings question. Its documented analyzer expectations make both raw and project scans clean while preserving exactly the direct runtime behavior. They are expectations rather than blanket silencing: if the corresponding mixed diagnostics disappear because the contract is later made precise, Mago can report the stale expectation as unfulfilled. That is a rational minimal remediation only when the upstream contract truly exists and is owned somewhere. On untrusted input it is worse than an unsuppressed warning because it converts an unproven assumption into an explicit but unjustified compliance claim.

`shared-types-permissive` is not a failed validator: it implements a different, permissive contract. It converts missing or wrongly typed fields to fallback values and accepts negative quantities because no semantic positivity rule is part of that narrowing. Treating it as validation would be a category error.

### Cost and compliance delta

Local timing is secondary evidence for 100-record batches in one PHP 8.4.15 process without CLI OPcache:

| Variant | Runtime narrowing/validation calls per batch | Wall µs/batch | Implementation lines | Branch-like tokens |
|---|---:|---:|---:|
| direct | 0 | 9.57 | 37 | 0 |
| phpdoc-shape | 0 | 9.60 | 40 | 0 |
| suppressing-internal | 0 | 9.64 | 44 | 0 |
| boundary-strict | 300 | 31.36 | 80 | 10 |
| defensive-everywhere | 900 | 72.33 | 78 | 10 |
| shared-assert | 300 | 37.71 | 73 | 6 |
| shared-types-permissive | 300 | 35.02 | 68 | 7 |
| local-helpers | 300 | 37.28 | 76 | 8 |

The exact timings are environment-dependent. The structural result is durable: repeated consumer-side validation executed three times as many narrowing/validation operations as boundary validation in this pipeline and cost about 2.3× the boundary-validated batch time here. For `shared-types-permissive`, the count measures permissive narrowing operations, not validation failures; the operations are not semantically interchangeable.

Raw Mago analysis with project ignores disabled produced:

| Implementation file | Raw diagnostics | Dominant codes |
|---|---:|---|
| DirectVariant.php | 11 | 8× `mixed-operand`, 2× `mixed-assignment`, 1 return-type error |
| PhpdocShapeVariant.php | 0 | — |
| SuppressingInternalVariant.php | 0 | — (explicit documented expectations consume the direct mixed diagnostics) |
| BoundaryStrictVariant.php | 4 warnings | `mixed-assignment` before narrowing |
| DefensiveEverywhereVariant.php | 6 warnings | repeated `mixed-assignment` |
| SharedAssertVariant.php | 1 warning | initial mixed assignment |
| SharedTypesPermissiveVariant.php | 1 warning | initial mixed assignment |
| LocalHelpersVariant.php | 1 warning | initial mixed assignment |

Under the repository's actual Mago configuration, most broad `mixed-*` diagnostics are intentionally ignored; only the direct variant's return-type error remains. The raw scan is therefore not a statement about this repository's CI policy. It is a controlled measure of what a stricter analyzer can see. The raw scan still honors the source-level `@mago-expect` expectations in this experiment: their absence from the output is therefore evidence about the chosen compliance mechanism, not evidence that the underlying mixed operations disappeared.

This illustrates four different compliance deltas:

1. **PHPDoc remediation:** zero runtime validation cost and zero raw diagnostics, but no additional runtime guarantee.
2. **Documented suppression:** nearly zero added executable complexity and zero raw diagnostics, but no additional runtime guarantee. It is defensible only when the upstream internal contract is genuinely established; for untrusted input it is an unjustified suppression even if the analyzer is green.
3. **Boundary remediation:** real defect detection, additional branches and runtime checks, with a small number of residual broad mixed-assignment warnings.
4. **Helper remediation:** local or shared helpers reduce analyzer noise and duplicated syntax, but do not by themselves decide whether validation is placed at the correct boundary.

The mixed-assignment warnings on strict implementations are not automatically defects. They are technically correct observations that a value is mixed before the subsequent validation. Their marginal value is low once the very next operation establishes the contract. This is a concrete example of the difference between a technically correct diagnostic and a required contract improvement.

Representative diagnostic relevance classification:

| Diagnostic or absence | Relevance classification | Rationale |
|---|---|---|
| direct `mixed-operand` arithmetic/concatenation | plausible risk, and a demonstrated defect for the injected invalid inputs | the defect suite shows bad values propagating rather than being rejected |
| direct less-specific nested return | demonstrated contract breach | the implementation cannot establish its declared result shape |
| mixed assignment before immediate strict validation | technically correct, but no additional needed guarantee | the next operation validates or rejects the value; suppressing/removing the warning does not improve runtime correctness |
| residual mixed assignment in the input loop before helper validation | technically correct, but no additional needed guarantee | the very next operation is the intended narrowing boundary |
| absence of raw diagnostics in `PhpdocShapeVariant` | analyzer visibility only, not runtime assurance | the analyzer assumes the declared upstream contract is true |
| absence of raw diagnostics in `SuppressingInternalVariant` | explicit documented assumption, not runtime assurance | the source makes the assumption visible to reviewers, but the defect suite shows no added enforcement |
| absence of diagnostics for unchecked filesystem operations | analyzer limitation in this configuration | Mago did not identify the ignored native write result as a defect even though runtime probes show silent failure modes |
| stylistic preference | none demonstrated in this prototype | no diagnostic needed this classification |


## Filesystem guarantees

### Design

The prototype compares:

| Variant | Implementation |
|---|---|
| `native-direct` | PHP native operations with unchecked results |
| `native-checked` | native operations with explicit failure and short-write checks |
| `native-atomic` | checked write to a same-directory temporary file plus verified `rename()` |
| `kaly-helpers` | existing `Kaly\Util\Fs` helpers where provided |
| `symfony-filesystem` | Symfony Filesystem 8.2.2 |
| `contract-minimal` | context-aware control: checked write for completed artifacts, atomic replacement only for concurrently visible replacement |

Representative operations cover read, write/replace, append, directory creation and removal. Kaly 0.21 exposes no general append helper; the matrix records that cell as not provided rather than inventing an API.

The inspected Symfony 8.2.2 implementation of `dumpFile()` resolves a symlink target, creates the parent directory, creates a temporary file, writes it, applies permissions, renames it and cleans up in `finally`. `appendToFile()` optionally uses `LOCK_EX` and creates the parent directory. `readFile()` rejects directories and failed reads explicitly. `mkdir()` is race-tolerant for an already-created directory. `remove()` is recursive, handles symlinks separately, uses a temporary rename around top-level directory removal and treats an already missing path as a no-op. Both write paths check `false` from `file_put_contents()` but do not compare the returned byte count with the input length.

The short-write probe refined that inspection. A userland stream accepted three bytes of a six-byte string and then refused the remainder; `file_put_contents()` emitted one warning and returned `false`, not a positive short count. This behavior matches the [PHP 8.4.15 implementation](https://github.com/php/php-src/blob/PHP-8.4.15/ext/standard/file.c), which converts an incomplete string write to `false` after warning. Symfony's strict `false` check therefore already rejects the injected incomplete-write case. The explicit byte-count comparison in the checked-native and Kaly implementations did not demonstrate additional defect detection for string writes through this API. This is not a physical disk-full injection and not a cross-version PHP proof, but it prevents the prototype from treating the missing explicit comparison as a demonstrated Symfony defect.

### Minimum sufficient mechanism by context

| Consumer contract | Minimum sufficient mechanism supported by the prototype |
|---|---|
| process-owned temporary file | checked complete write is enough when failure must be visible; atomic replacement is unnecessary without a concurrent reader |
| completed benchmark artifact | checked complete write; readers only consume the file after writer completion |
| shared cache | atomic replacement for reader visibility |
| live configuration | atomic replacement for reader visibility |
| shared mutable counter/state | atomic replacement is insufficient; the whole read-modify-write needs coordination |
| critical state after crash | none of the compared variants establishes full crash durability; no `fsync` durability mechanism is included in this prototype |

Atomic visibility, complete writes, writer coordination, lost-update prevention and crash durability are separate guarantees.

### Concurrent-reader probe

A writer alternated 128 KiB `A` and `B` payloads for 0.65 seconds while a reader repeatedly read the target. Counts are finite local probes, not universal incidence rates:

| Writer | Reads | Partial-length reads | Mixed-content reads |
|---|---:|---:|---:|
| native direct | 57,771 | 53,796 | 1 |
| native atomic | 21,671 | 0 | 0 |
| Kaly `Fs::putFile` | 33,630 | 27,399 | 8 |
| Symfony `dumpFile` | 18,527 | 0 | 0 |
| contract-minimal shared-cache | 23,143 | 0 | 0 |

A complete-write check after `file_put_contents()` cannot help a reader that observes the file during the write. In this probe, Kaly's checked non-atomic `Fs::putFile` has the same visibility problem as direct native writing. Atomic replacement eliminated the observed partial and mixed reads.

### Interrupted-replacement probe

The writer process was killed with `SIGKILL` after a ready-file handshake plus a fixed 1 ms delay during a 32 MiB replacement. This is an opportunistic concurrency window, not deterministic injection at a controlled write or rename point. The temporary residue and target bytes in the artifact are therefore part of the evidence: they indicate whether write activity had started in the observed samples. The CI contract intentionally checks the mechanism-level invariant that atomic replacement never exposes a partial target; it does not require the scheduler-dependent partial-write incidence observed in the full artifact. Three repetitions:

| Writer | Target state | Temporary residue |
|---|---|---|
| native direct | partial-or-mixed 3/3 | 0 |
| native atomic | old-complete 3/3 | 1 temporary file per repetition |
| Kaly `Fs::putFile` | partial-or-mixed 3/3 | 0 |
| Symfony `dumpFile` | old-complete 3/3 | 1 temporary file per repetition |
| contract-minimal shared-cache | old-complete 3/3 | 1 temporary file per repetition |

Atomic replacement transferred the failure mode: readers retained the old complete file, but partial temporary files were left behind and require a cleanup policy. Checked direct writing did not detect the interruption because the process died before any check could run.

### Lost-update probe

Four synchronized workers each performed 60 counter increments with a deliberately opened 50 µs read/modify/write race window:

| Mechanism | Final / expected | Lost updates |
|---|---:|---:|
| direct unlocked write | 4 / 240 | 236 |
| atomic replacement without coordination | 66 / 240 | 174 |
| Symfony `dumpFile` without coordination | 63 / 240 | 177 |
| cooperative `flock` around the whole read-modify-write | 240 / 240 | 0 |

Atomic replacement can reduce collision incidence indirectly because it costs more time, but it does not coordinate writers. The correct guarantee came from locking the complete critical section, not from the write mechanism alone.

### Permission and symlink probes

In the Linux permission probes, unchecked native operations again failed silently from the caller's perspective: writing in an unwritable directory completed only with a warning and left the file absent, while removal completed only with a warning and left the victim directory present. Checked native, Kaly, Symfony and contract-minimal implementations rejected the same operations explicitly.

The missing-parent probes expose a different contract choice rather than a correctness ranking: the minimal checked implementation rejects because it does not own directory creation, while native-atomic, Kaly and Symfony create the parent and complete the write. Direct native emits a warning and leaves no file. Whether parent creation belongs in the operation contract is therefore part of the boundary decision, not an incidental implementation detail.

In the simultaneous directory-creation probe, all four workers completed for every implementation and the directory existed afterward. The unchecked native implementation emitted three warnings that its contract ignores; checked native, Kaly, Symfony and contract-minimal completed with zero warnings because their implementations treat an already-created directory as success. This is a small but concrete example of a mature helper converting a race warning into an explicit idempotent contract.

The symlink probe exposes a guarantee difference that is easy to miss in an abstraction comparison. Direct native, checked native, Kaly `Fs::putFile` and Symfony `dumpFile()` all wrote through the symlink and preserved it. The minimal temp-file-plus-rename implementation instead replaced the symlink itself with a regular file and left the original target unchanged. Atomic visibility is therefore not a transparently stronger substitute for an in-place write when symlinks are part of the deployment contract. `contract-minimal` inherits either behavior depending on the declared consumer context: checked write for completed artifacts, atomic replacement for concurrently visible replacement.

### Operation behavior and consumer complexity

Representative local source counts are heuristic implementation-file counts, not a value judgement:

| Variant | Consumer/adapter lines | Branch-like tokens | Behavior of note |
|---|---:|---:|---|
| native direct | 38 | 2 | missing reads/writes/removals complete only with warnings and may silently produce no file |
| native checked | 70 | 16 | failures reject explicitly; recursive removal is owned by the project |
| native atomic | 48 | 3 | parent creation plus atomic replacement; read/append/remove delegate to checked implementation |
| Kaly helpers | 34 | 0 | small consumer adapter; no general append helper |
| Symfony Filesystem | 42 | 1 | small consumer adapter for all five operations |
| contract minimal | 48 | 3 | selects checked or atomic write according to the declared consumer context |

Round-robin 4 KiB replacement timings used `/dev/shm` (tmpfs) to isolate PHP/runtime mechanism cost from disk-writeback noise. Each round alternated forward/reverse variant order; the reported value is the median of five rounds. Approximate medians were: direct 6.9 µs, checked 8.0 µs, contract-minimal completed-artifact 8.1 µs, Kaly 11.7 µs, native atomic 16.4 µs and Symfony 26.6 µs per write. These timings remain context-sensitive secondary evidence. Symfony performs more behavior than the minimal atomic implementation: parent handling, symlink resolution, temporary naming, permissions and cleanup.

External implementation size is not application-owned maintenance cost, but it is not zero cost either:

| Package | Primary implementation file | Package size in this install | Marginal packages introduced here |
|---|---:|---:|---|
| `lekoala/kaly` 0.21.0 | `Fs.php`, 283 lines | 276 files, 195 PHP files, 1,497,782 bytes | `lekoala/kaly`, `psr/clock`, `psr/http-server-handler`, `psr/http-server-middleware`, `symfony/polyfill-php84` |
| `symfony/filesystem` 8.2.2 | `Filesystem.php`, 805 lines | 12 files, 8 PHP files, 67,225 bytes | `symfony/filesystem` |

The Kaly number is inflated for this repository because the experiment pulls the complete framework only to use utilities. In an application already built on Kaly, the marginal dependency cost of `Fs` is different. Conversely, Symfony Filesystem is small and focused, but its implementation complexity is centralized in a dependency rather than eliminated.

A small cold-autoload probe gives a second, narrower initialization signal. In fresh CLI processes with the Composer autoloader already registered and without CLI OPcache, median first-class autoload time was about 206 µs for `Kaly\Util\Fs`, 80 µs for `Kaly\Util\Types`, 235 µs for `Kaly\Util\Assert` and 679 µs for `Symfony\Component\Filesystem\Filesystem`. This measures cold CLI class loading only; it is not a per-request cost and is normally amortized or hidden by OPcache in a long-lived application.

## Feasibility verdict

The prototype does expose a meaningful mechanism beyond the existing Heavy World phases:

1. **Runtime validation cost exists but is not the main story.** The larger difference is where validation happens and which guarantee it purchases.
2. **Instrumental and contractual guarantees can diverge.** The PHPDoc-shape variant is analyzer-clean in the implementation-file scan while propagating every injected runtime defect when the input is actually untrusted. The suppressing variant shows the complementary danger: documented expectations can make the analyzer green without adding enforcement, so the justification and ownership of the assumed contract become part of the evidence.
3. **Validation placement dominates repetition.** Boundary validation detected the same defects as repeated consumer validation with one third of the field-validation work in this pipeline.
4. **A technically correct diagnostic can concern an unnecessary guarantee.** Broad mixed-assignment warnings before immediately validated input are not equivalent to demonstrated defects.
5. **Filesystem guarantees are inseparable from consumer context.** Atomic replacement is essential for concurrent readers, useless by itself against lost updates, and unnecessary for artifacts consumed only after completion.
6. **A mature abstraction can reduce consumer complexity while increasing guarantees.** Symfony Filesystem is a real example. But the complexity is centralized in a dependency and the implementation may provide behavior beyond a minimal contract; it does not remove the need to inspect guaranteed failure modes. Conversely, some explicit rigor can be redundant when the platform API already collapses the failure into the checked result, as the short-write probe illustrates within its PHP-version scope.
7. **Checked write is not atomic replacement.** Kaly's `Fs::putFile` correctly detects ordinary incomplete writes after they return, but concurrent readers and interrupted processes still observe or leave different failure modes. Conversely, atomic replacement is not transparently equivalent where symlink-following is part of the contract.

This is enough signal to justify a fuller Rigor Tax phase. It is not evidence that every helper is wasteful, nor that Kaly needs a new filesystem API, nor that Symfony Filesystem should replace Kaly helpers.

## Limits

- The typed timing matrix is a small in-process PHP measurement, not an application benchmark. Narrowing operation counts are deterministic structural counts derived from the implementation shape, not profiler events; those counts and defect outcomes are the primary evidence.
- The filesystem write-timing probe uses tmpfs to isolate mechanism cost; it does not measure disk writeback, `fsync` or crash durability.
- Filesystem concurrency probes are finite adversarial Linux probes. Zero observed partial reads for atomic replacement supports the mechanism but does not replace the filesystem contract.
- Crash durability after power loss or OS crash is out of scope. The interrupted-process probe is not a power-loss simulation.
- The short-write injection uses a userland stream to establish `file_put_contents()` API behavior; it is not a physical disk-full or device failure injection.
- Append implementations are fault-tested and their locking behavior is inspected, but append record integrity under concurrent writers is not yet measured; it is a targeted follow-up rather than a negative result.
- Filesystem variants compare feature sets and adapters, not exhaustive operation-by-operation library implementations: `native-atomic` delegates some operations to checked native code, Kaly exposes no general append helper and Symfony carries additional behavior. The results must not be read as a global library ranking.
- Windows behavior is not measured in this Linux-only artifact.
- Static-analysis counts are Mago 1.66.3 output for these exact implementations. Diagnostic relevance is interpreted manually; a warning count is not a defect count.
- Source-complexity counts are heuristic line/token counts. They are useful for comparison within this prototype, not as universal complexity scores.
- The typed matrix does not yet implement a subsequent-contract-change ripple experiment. Compliance-delta evidence currently covers implementation complexity, diagnostics, runtime checks and defect detection, not exact source locations edited after a contract evolution.
- The experiment does not measure developer or agent remediation time. Agent-driven compliance remains a separate, harder follow-up.
- No new Kaly API, Mago rule or dependency policy is proposed from this artifact alone.

## Reproduce

```sh
make bench-rigor-tax-ci  # short probe plus structural assertions
make bench-rigor-tax     # full local artifact used by this report
```
