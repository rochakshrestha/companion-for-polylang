# Task queue

Work that is not in a spec yet, or that only the owner can do. Specs live in `docs/specs/`;
decisions in `docs/decisions/`. Ordered by what blocks others.

## Now

- [ ] Remaining Phase 2 specs are drafted and await owner approval, then their tests and code PRs:
  `docs/specs/bulk-terms.md` (bulk term translations, BULK-18 to BULK-27),
  `docs/specs/slug-url-bases.md` (translatable archive/author/search/feed bases, SLUG-19 to
  SLUG-28), and `docs/specs/machine-translation.md` (Google Cloud Translation and Gemini,
  MT-01 to MT-14).
- [ ] Page builder compatibility: waiting for the owner to name the first builder (the owner chose
  "later").

## Owner actions (cannot be delegated to agents)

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
- [x] Coverage baseline vs `main`: gate 4 compares against the baseline published from `main`
  (PR #171); a drop of more than 0.1 point fails. The baseline is an artifact, never edited by hand.
- [ ] Multisite PHPUnit leg: blocked in the WordPress test library, not here — its `no_core_tests`
  multisite install leaves `wp_blogs` empty, so `ms-settings.php` exits before PHPUnit runs. Evidence
  and the re-test recipe: `docs/decisions/0003-multisite-leg-blocked.md`. No module claims multisite
  support in the meantime.
- [x] Role separation in `AGENTS.md` (which tasks agents may merge vs owner-only) — protected
  path, needs its own PR (`docs/PLAN.md` M0.5).

## Done

- PR #168 (DUP-15, ACF-25: map the valid block after a broken opener) landed 2026-12-16.
- 1.4.2 tagged (TPI field-report fixes #167, DUP-15/ACF-25 #168).
- XLIFF module implemented (PR #198).
- Chrome module and audit/switcher landed (PRs #210 to #219; issues #184 and #188 closed).
- TPI verify parity fixes landed (PRs #220 and #221; issue #182 closed).

See `docs/ROADMAP.md` for shipped features and git tags for releases (0.1.0 – 1.4.2).
