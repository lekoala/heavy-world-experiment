# AGENTS.md — Heavy World Experiment

Heavy World Experiment is an empirical laboratory, not a reusable fixture framework and not a showcase whose purpose is to confirm Kaly decisions. Keep abstractions local until an experiment demonstrates a real upstream need.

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
