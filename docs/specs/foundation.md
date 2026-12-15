# Foundation (CORE)

Status: implemented

Owner approval: 2026-11-08, with M0 (this line was added on 2026-11-30, when the spec checker started requiring it). The owner also approved this change (2026-12-10):
- CORE-04 allows a module that implements `EnabledByDefault` to be on by default (HEALTH, `docs/specs/health.md`).

The owner also approved these test-time tooling changes (2026-12-15):
- `bin/benchmark` adds `--fast` (static gates + both PHPUnit passes without coverage, including `@group scf`; gates 4, 6, 7, 8, 11, 12, 13 and 14 are recorded as `SKIP`), `--no-coverage` (gate 3 runs both passes with `--no-coverage`, gate 4 is `SKIP`) and `--no-groups` (gates 7, 8, 11, 12 are `SKIP`; their tests still run inside gate 3). `--quick` keeps skipping every wp-env gate. Skipped gates never count as PASS and every gate green in CI remains the definition of done.
- Playwright can be narrowed locally with `--project=block`, `--grep` or a spec path; CI and the full benchmark still run both `block` and `classic`. `npm run env:start` starts wp-env without Xdebug for normal tests and E2E; `npm run env:start:coverage` is only for coverage.
- CI jobs `phpunit`, `e2e`, `ai-addons`, `wp-checks` and `package` skip their heavy steps on pull requests that change no relevant paths, while still reporting the required check. No acceptance criterion changed.

Delta over free Polylang: none. This is the plugin shell every module relies on. Boots on Polylang's `pll_init`.

## Acceptance criteria
- **CORE-01** [coexistence] When Polylang is not loaded or did not activate, the dependency status is `missing`, no module is registered, and an error notice explains why. No PHP error.
- **CORE-02** When the Polylang version is lower than `CFPLL_MIN_POLYLANG`, the status is `too_old`, no module boots, and an error notice names the required version.
- **CORE-03** [coexistence] When `POLYLANG_PRO` is defined, the status is `pro_active`: modules whose `overlaps_pro()` is true do not boot, other enabled modules do, and an info notice lists the held-back modules.
- **CORE-04** [coexistence] [performance] With default settings every module is off and no module's `register()` is called, except a module that implements `EnabledByDefault` (defined in `docs/specs/health.md`, "Contract").
- **CORE-05** The registry ignores objects that are not modules, and modules with an invalid or duplicate id.
- **CORE-06** [security] Settings sanitizing keeps only registered module ids and coerces values to booleans.
- **CORE-07** The `cfpll_modules` filter can add modules, and the `cfpll_booted` action fires after enabled modules boot.
- **CORE-08** [security] The settings page is a Languages submenu (`admin.php?page=cfpll`) restricted to `manage_options`, and shows the non-affiliation disclaimer with links to official Polylang documentation and Polylang Pro.
- **CORE-09** The settings page has no serious or critical axe violations and no console errors.
- **CORE-10** Uninstalling removes every `cfpll_*` option, transient and `_cfpll_*` post/term meta, plus any `tkpll_*` option or transient left by the plugin's former name, and nothing else.
- **CORE-13** In an admin request, when `tkpll_settings` or `tkpll_secrets` (stored by releases up to 0.1.0, under the former name Toolkit for Polylang) exists and its new option `cfpll_settings` / `cfpll_secrets` does not, the value is copied to the new option and the old option is deleted. An existing new option is never overwritten, `cfpll_secrets` is not autoloaded, and front-end requests do not run the check.
- **CORE-14** [coexistence] When Toolkit for Polylang (the former name) is active too (`TKPLL_VERSION` defined), the dependency status is `legacy_active`: no module boots, the settings page is not added, and an error notice asks to deactivate and delete Toolkit for Polylang.
