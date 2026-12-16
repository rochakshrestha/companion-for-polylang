# 0004 — Benchmark self-test runs one matrix job per seed

Date: 2026-12-16

## Context

`bin/benchmark-selftest` ran every seed in sequence in one job: a baseline run of every seeded
gate (~40 min), then per seed a seeded gate run. The three gate-6 seeds each run the full
Playwright suite (~20 min). Sequential wall time reached 1.5–2.5 hours, the 120-minute timeout
cancelled runs mid-seeds (Dec 2026), and raising it to 240 minutes (#166) only moved the wall.

## Decision

The self-test workflow generates its matrix from `tests/benchmark-seeds/*.patch` and runs one job
per seed with the new `bin/benchmark-selftest --seed <name>` selector (`fail-fast: false`), plus
a `selftest-result` aggregator job that fails when any seed job did not succeed. Each seed job
runs its own baseline (its gate plus `Also-Pass` gates) and then the seeded run, exactly as the
sequential script did, with a 90-minute per-job timeout (slowest: a gate-6 seed's baseline e2e
plus seeded e2e).

## Consequences

- Wall time is the slowest seed (~45 min for gate 6), not the sum of fifteen.
- Runner minutes rise: baselines repeat per seed (the gate-6 baseline e2e runs three times, once
  per gate-6 seed). Wall time was the constraint that bit (cancelled runs, stale untested seeds);
  runner minutes are acceptable here.
- Seeds stay declarative: adding a seed file adds a job, no workflow edit. Removing the last
  patch for a gate still leaves its gate unseeded, which the script's summary keeps reporting.
- Failure artifacts are per-seed (`benchmark-selftest-<seed>`), uploaded only on failure.
