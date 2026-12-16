# Task queue

Work that is not in a spec yet, or that only the owner can do. Specs live in `docs/specs/`;
decisions in `docs/decisions/`. Ordered by what blocks others.

## Now

- [ ] Review and approve (or amend) the draft XLIFF spec (`docs/specs/xliff.md`). No tests may be
  written for it before the `Owner approval:` line lands (gate 5).
- [ ] Decide the remaining Phase 2 order after XLIFF: string translation management, bulk
  translation for taxonomies, page builder compatibility, optional machine translation,
  translatable archive/author/search/feed slug bases.

## Owner actions (cannot be delegated to agents)

<- [ ] Tag 1.4.2 (DUP-15/ACF-25 landed in #168; the gate-04 seed fix in #173).
- [ ] Submit the plugin to WordPress.org. Steps, the pre-flight checks and what the reviewer will ask:
  `docs/wordpress-org-submission.md`.
- [ ] Validate Phase 1 with 5–10 free-Polylang users on real sites and feed findings back as
  issues (`docs/PLAN.md` "before 1.0" list).
- [ ] Delete stale local/remote branches once their PRs are closed: `spec/acf-options-notice`,
  `tests/acf-options-notice` (superseded, see `docs/decisions/0001-...`), old `release/0.x` branches.

## CI and tooling debts (M0.5 leftovers)

- [x] Benchmark self-test runs one matrix job per seed (`--seed`, `docs/decisions/0004-...`):
  wall time is the slowest seed (~45 min, gate 6) instead of 1.5–2.5 h sequential. Runner
  minutes rise (baselines repeat per seed); that trade was accepted in the decision record.
- [ ] Coverage baseline vs `main`: `bin/check-coverage.mjs` accepts `--baseline` /
  `COVERAGE_BASELINE`, but nothing sets it. Recommended: a scheduled workflow run stores main's
  percentage as an artifact and PR jobs download it; never a committed number edited by hand.
- [ ] Multisite PHPUnit leg: blocked in the WordPress test library, not here — its `no_core_tests`
  multisite install leaves `wp_blogs` empty, so `ms-settings.php` exits before PHPUnit runs. Evidence
  and the re-test recipe: `docs/decisions/0003-multisite-leg-blocked.md`. No module claims multisite
  support in the meantime.
- [ ] Role separation in `AGENTS.md` (which tasks agents may merge vs owner-only) — protected
  path, needs its own PR (`docs/PLAN.md` M0.5).

## Done

- PR #168 (DUP-15, ACF-25: map the valid block after a broken opener) landed 2026-12-16.

See `docs/ROADMAP.md` for shipped features and git tags for releases (0.1.0 – 1.4.1).
