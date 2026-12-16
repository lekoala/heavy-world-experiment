# AGENTS.md — Heavy World Experiment

Heavy World Experiment is an empirical laboratory, not a reusable fixture framework and not a showcase whose purpose is to confirm Kaly decisions. Keep abstractions local until an experiment demonstrates a real upstream need.

## Knowledge-base role

This repository is a verified architectural knowledge base, not only a benchmark collection. `docs/findings.md` opens with a conclusions index mapping architectural questions to verified conclusions, their essential validity conditions and the linking evidence.

- Before designing a new experiment or benchmark, consult the conclusions index. If the question is already studied, reuse the conclusion inside its validity perimeter instead of re-measuring.
- Verify the validity conditions before transposing a conclusion to a new context; a conclusion does not generalize beyond the implementation variants, invariants and environment it was measured under.
- Produce a new experiment only when a significant uncertainty remains. Every new conclusion must state its essential validity conditions and be added to the index with its evidence link.
- Never use this repository's conclusions to avoid measuring when the application's actual behavior is uncertain and materially different from the studied implementations.

- PostgreSQL is the reference database. Do not substitute SQLite semantics for transaction or concurrency evidence.
- Build fixture data through real services; do not use SQL dumps or snapshots for the reference world.
- Keep monetary amounts in integer minor units and generated references deterministic.
- Never artificially optimize one strategy to favor a conclusion.
- Distinguish measured results from extrapolations; label single-run probes, medians and theoretical calculations precisely.
- Preserve counterexamples and negative results. Strategy B is a counterexample and may fail; never present it as a valid suite when failures or order dependence appear.
- Do not change business invariants between strategies presented as equivalent.
- Pin the versions used for published results. Raw benchmark JSON, dependency revisions, PHP, PostgreSQL, worker count, profile and test suite identity are part of the evidence.
- Metrics must distinguish structural counts (world builds, SQL statements, transaction statements) from environment-dependent timings.
- Propose an upstream Kaly evolution only when an experiment demonstrates the need; Heavy World must be able to challenge Kaly decisions, not merely confirm them.
- Do not point the tooling at a non-disposable database. Workers create and drop schemas derived from the run and worker ids.
- Write public documentation, commits and PRs in English.
