# 0003 — The multisite PHPUnit leg is blocked upstream, not by this plugin

Date: 2026-12-16

## Context

`docs/TASKS.md` lists a multisite PHPUnit leg as an M0.5 leftover. Probing it on 2026-12-16
(wp-env docker runtime, `.wp-env.override.json` with `"multisite": true`, PHP 8.3, WordPress latest,
Polylang 3.9.1) showed the block is in the WordPress PHPUnit test library bundled with wp-env
(`/wordpress-phpunit`), not in Companion or Polylang:

1. Setting `WP_TESTS_MULTISITE` in `tests/phpunit/bootstrap.php` (before the library bootstrap) makes
   the library run `install.php … run_ms_tests no_core_tests`.
2. That install prints "Installing… Installing network…" and exits 0, but leaves **`wp_blogs`
   empty** while `wp_site` holds the correct `localhost:<tests-port>` row. Run by hand, outside
   PHPUnit, it produces the same state.
3. WordPress load then reaches `ms-settings.php`, finds no site for the host, calls
   `ms_not_installed()` → `header( 'Location: …' )` + `exit`, so PHPUnit never runs a test. It also
   logs `Attempt to read property "deleted" on null in ms-load.php`.
4. Setting `$_SERVER['HTTP_HOST']` from the generated `wp-tests-config.php` (done and verified:
   `DEBUG domain=localhost:8897`) does not change the outcome, so the host is not the cause.

`populate_network()` reports no error, so the main-blog row is either never inserted or removed for
the `no_core_tests` path. Core's own multisite suite (`tests/phpunit/multisite.xml`) works, which
suggests the library only completes the network install for `run_core_tests`.

## Decision

Do not add the multisite CI leg now, and do not patch the vendored test library (it is replaced on
every wp-env update). Keep the item in `docs/TASKS.md` with this finding. Revisit when either the
library fixes `no_core_tests` multisite installs, or the plugin needs a real multisite claim.

## Consequences

- No module claims multisite support. The ten-minute local check above is the documented way to
  re-test the blocker when wp-env or the test library is updated.
- A future multisite leg is a change to `.github/workflows/ci.yml` plus, at most, constants in
  `tests/phpunit/bootstrap.php`; it needs no product code unless a test actually fails there.
- Adding the job later does not change branch protection: a new job is not a required check until the
  owner adds it (see `AGENTS.md`, "Branch protection").
