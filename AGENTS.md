# AGENTS.md — Heavy World

Heavy World is an experiment, not a reusable fixture framework. Keep abstractions local until a real upstream need is demonstrated.

- PostgreSQL is the reference database. Do not substitute SQLite semantics for transaction or concurrency evidence.
- Build fixture data through real services; do not use SQL dumps or snapshots for the reference world.
- Keep monetary amounts in integer minor units and generated references deterministic.
- Strategy B is a counter-example and may fail; never present it as a valid suite when failures or order dependence appear.
- Metrics must distinguish structural counts (world builds, SQL statements, transaction statements) from environment-dependent timings.
- Do not point the tooling at a non-disposable database. Workers create and drop schemas derived from the run and worker ids.
- Write public documentation, commits and PRs in English.
