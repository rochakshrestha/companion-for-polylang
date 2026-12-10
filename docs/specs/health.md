# Multilingual health check (HEALTH)

Status: implemented

Owner approval: 2026-12-10. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answers to the open questions are under "Owner decisions (2026-12-10)". The owner also approved this change made while writing the tests (2026-12-10):
- An `x-default` link whose target redirects is not an issue, and `x-default` is not checked for a return link (HEALTH-05, HEALTH-07). Polylang points `x-default` at the site root and, with `hide_default` off, redirects the root to a language home, so the spec as first written reported Polylang's correct output.

Delta over free Polylang: free Polylang prints hreflang links and core canonical handling on the front end, and its Site Health module (`modules/site-health/`) adds Info sections (options, each language, posts and terms without a language) and one status test, `pll_homepage` (the static front page is translated in every language). Nothing in free Polylang checks the pages the site actually serves: whether there is exactly one hreflang set, whether every alternate links back, whether the targets resolve, and whether the canonical or `<html lang>` contradicts the language. A theme or another plugin can break any of these without the site owner noticing. HEALTH adds two Site Health status tests that fetch a small sample of the site's own pages, as a logged-out visitor, and report what is wrong, in plain words, with the URL. The same result is shown on Companion's own settings page, with a button to run the check again. It only reads the site's pages. It never changes output, and it does not repeat `pll_homepage` or Polylang's Info sections.

## Polylang hooks and functions used
| Hook or function | Why |
|---|---|
| `pll_languages_list( [ 'fields' => '' ] )` | Languages, their slugs and locales. Fewer than two: no test is added. |
| `pll_home_url( $slug )` | The home URL of each language: sampled, and the allowed scheme and host of every hreflang `href` (subdomain and domain modes give each language its own host). |
| `pll_is_translated_post_type( $type )` | Which post types are sampled. |
| `pll_get_post_translations( $id )`, `pll_get_post_language( $id )` | Translation groups (to name "the French version" in a message) and the expected language of a page. |
| WordPress `site_status_tests` (the `async` list, with `has_rest` and `async_direct_test`) | Registers the tests. Core's weekly `wp_site_health_scheduled_check` cron runs them through `async_direct_test`. |
| WordPress `register_rest_route()` | `GET cfpll/v1/site-health/<test>`, the endpoint the Site Health screen calls for an async test. |
| WordPress `debug_information` | Last result in the Info tab, so "Copy site info to clipboard" carries it into support requests. |
| WordPress `admin_post_cfpll_health_check`, `check_admin_referer()` | The "Check now" button on the Companion page. |
| WordPress `wp_remote_get()`, `WP_HTML_Tag_Processor` | Fetching and reading pages. HTML is read with the HTML API, never with regular expressions. |

The Polylang behaviour this spec relies on (when hreflang is printed, its keys, `x-default`, the Site Health module) is listed under "URLs, rewrite, SEO" and "Site Health" in `docs/polylang-api.md`.

## Settings
None beyond the on/off switch, which is **on by default** (HEALTH-13). This is the only module that is on by default, so CORE-04 in `docs/specs/foundation.md` changes with this spec.

## Contract
`CompanionForPolylang\Modules\EnabledByDefault`, a marker interface that extends `ModuleInterface` and adds no method. A module's switch is the stored `cfpll_settings[modules][<id>]` when that key exists. When it does not, the switch is on for a module that implements `EnabledByDefault` and off for any other. HEALTH implements it. `ModuleInterface` does not change, so existing modules and modules added through `cfpll_modules` keep working unchanged.

## Data stored
- Transient `cfpll_health_last` (expires after `WEEK_IN_SECONDS + DAY_IN_SECONDS`, so a result from core's weekly check is still there when the next one runs): the last run of each test (time, pages checked, status, at most 10 issues). Removed by uninstall.

## Acceptance criteria
Fixtures: languages `en` (default), `fr`, `ne`; directory URL mode; a published post `P` with translations `P_en`, `P_fr`, `P_ne`; the front page is posts (so `pll_homepage` is not added). "Run a test" means calling its `async_direct_test` callback, which is what the REST route and the weekly cron call.

The two tests:
- `cfpll_hreflang`, label when good: "Language alternate links (hreflang) are set correctly".
- `cfpll_canonical`, label when good: "Canonical links and page languages match".

Every result has the badge label "Companion for Polylang" (color `blue`). Every issue gives the status `recommended`, never `critical`. Each issue is one line: the page URL and one sentence saying what is wrong, as listed in the criteria below.

**How fetches are tested.** Every fetch goes through `wp_remote_get()`. The PHPUnit tests answer it with a `pre_http_request` filter that returns, for each sampled URL, a response built in the test (status code, headers and HTML, written inline in the test). "The served page" below means that response. A filter added in the test process never reaches a page served by the web server, and test posts do not exist outside the test's transaction, so no PHPUnit test relies on a real loopback request. HEALTH-03 is the one criterion that checks Polylang's real output: it is a Playwright test against the dev site (en/fr/ne from `bin/wp-env-after-start.sh`), which calls the REST route as an administrator.

- **HEALTH-01** Given the module is on and at least two languages exist, when the Site Health status screen builds its test list, then `site_status_tests()['async']` holds `cfpll_hreflang` and `cfpll_canonical`, each with `has_rest` true, a `test` URL of `rest_url( 'cfpll/v1/site-health/<test>' )` and an `async_direct_test` callable. Given only one language exists, neither test is added.
- **HEALTH-02** The sample of a run is: `pll_home_url()` of every language, then for every language up to 3 published posts of a public post type for which `pll_is_translated_post_type()` is true and that have at least one translation, most recently modified first, then every hreflang `href` found on those pages. Each distinct URL is fetched at most once per run, at most 30 fetches per run, one after another, with `wp_remote_get()`, no cookies, `redirection` 0 and `timeout` 5. The result's description says how many pages were checked.
- **HEALTH-03** [seo] Given the dev site with a post translated into en, fr and ne, and Polylang's own hreflang output, when an administrator runs `cfpll_hreflang` and `cfpll_canonical` through the REST route, then both statuses are `good`, with their good labels. Given a sampled post has no translation, Polylang prints no hreflang on it and that is not an issue.
- **HEALTH-04** [seo] Given served pages that each carry two `<link rel="alternate" hreflang>` sets, when `cfpll_hreflang` runs, then its status is `recommended` and the issue for each affected page says the page has more than one set of hreflang links, so search engines may ignore them, and that another plugin or the theme probably adds its own.
- **HEALTH-05** [seo] Given served pages for `P_en`, `P_fr` and `P_ne` with a correct hreflang set, except that the set on `P_fr` has no `fr` link, when `cfpll_hreflang` runs, then the status is `recommended` with two issues: `P_fr` does not list itself, and `P_en` (and `P_ne`) link to `P_fr` but `P_fr` does not link back. Return links are only checked between pages fetched in the same run. An `x-default` link is not checked for a return link: its target (Polylang's site root) is not a translation and may redirect.
- **HEALTH-06** [seo] Given served pages (one case each) with a relative `href`, an `href` whose scheme and host match no language's `pll_home_url()`, the code `en_US`, and two `x-default` links, when `cfpll_hreflang` runs, then each gives its own issue: the address is not absolute; it points to another site; the language code is not valid (valid: `x-default`, or a language subtag of 2 or 3 letters with an optional region of 2 letters or 3 digits, separated by `-`); there is more than one `x-default`.
- **HEALTH-07** [seo] Given a served page whose hreflang `href`s point to a URL served with status 404, one served with 301 and a `Location`, one whose HTML has `<meta name="robots" content="noindex">`, and one served with `X-Robots-Tag: noindex`, when `cfpll_hreflang` runs, then each gives an issue naming the target URL: it returns an error (with the status code), it redirects (to where), or it asks search engines not to index it. Given the target of an `x-default` link redirects, that is not an issue (Polylang's `x-default` is the site root, which it redirects to a language home when `hide_default` is off); an `x-default` target that returns a 404 or asks not to be indexed is still reported.
- **HEALTH-08** [seo] Given served pages whose canonical is their own URL and whose `<html lang>` matches their language, when `cfpll_canonical` runs, then its status is `good`. Given the served `P_fr` has `P_en`'s URL as its canonical, the issue says the French page's canonical points to the English version, so search engines may drop the French page. Given a canonical pointing to any other URL, the issue says the canonical points to another address. Given the served `P_fr` has `<html lang="en-US">`, the issue says the page is French but declares English. A page without a canonical is not an issue. The language part of `lang` is compared with the language part of the page language's locale, without case.
- **HEALTH-09** Given a sampled page whose fetch returns a `WP_Error` (as a timeout does) or a 5xx, when a test runs, then that page gives an issue saying it could not be checked, and the test's status is `recommended` with the label "Some pages could not be checked", never `good`. Given every fetch fails, the description points to WordPress's own loopback test. When only some fetches fail, the other pages are still checked and reported, within the limits of HEALTH-17.
- **HEALTH-10** [security] Given a fetched page whose hreflang `href` holds `"><script>alert(1)</script>`, when the result is built, then the description has no unescaped markup from the page (URLs through `esc_url()`, text through `esc_html()`). A result lists at most 10 issues, followed by "and N more", and its actions link to Google Search Central's guide to localized versions. Every string is translatable.
- **HEALTH-11** [security] Given an administrator, a `GET` to `cfpll/v1/site-health/cfpll_hreflang` returns the test result (control). Given a logged-in user without `view_site_health_checks`, or a logged-out request, the response is 401 or 403 and no page is fetched. An unknown test name gives 404.
- **HEALTH-12** Given a test has run, when the Site Health Info tab is built, then `debug_information` has a "Companion for Polylang: multilingual check" section with, for each test, the time of the last run, the pages checked, the status and its issue lines, read from `cfpll_health_last`. Given no stored result, it says "Not run yet". Nothing in the section is marked private.
- **HEALTH-13** [coexistence] The module is on by default. Given `cfpll_settings[modules]` has no `health` key (a new install, or a site that has not saved the Modules tab since updating), the module boots, both tests are added, and the Modules tab shows its switch ticked. Given an administrator saves the Modules tab with the switch unticked, `cfpll_settings[modules][health]` is stored as `false`, the module stays off on later requests, and `site_status_tests` and `debug_information` return exactly what they return without Companion. `overlaps_pro()` is false: with `POLYLANG_PRO` defined and the module on, both tests are still added, because they only read. With the module on, Polylang's `pll_homepage` test and Info sections are unchanged, and HEALTH adds no test about front-page translations.
- **HEALTH-14** [performance] With the module on, a front-end request and any admin request other than the Site Health screen, its REST route, the scheduled check and the "Check now" action (HEALTH-16) makes no HTTP request from the module, and a front-end request makes no database query from it. The Companion page only reads `cfpll_health_last` and makes no HTTP request. A run makes at most 30 HTTP requests (HEALTH-02).
- **HEALTH-15** [security] Given the module is on and a user with `manage_options` and `view_site_health_checks` opens the Modules tab of Languages → Companion (`admin.php?page=cfpll`), then below the module switches a section headed "Multilingual check" shows, for each test, its label and status as text (not color alone), the time of the last run, the pages checked and its issue lines, all read from `cfpll_health_last`, then a "Check now" button and a link to Tools → Site Health (`site-health.php`). Given a stored issue built from the HEALTH-10 page (`"><script>alert(1)</script>` in an `href`), the section has no unescaped markup from it. Given no stored result, it says "Not run yet" next to the button. Given the module is off, or the user lacks `view_site_health_checks`, the section is not shown.
- **HEALTH-16** [security] Given an administrator with `view_site_health_checks` clicks "Check now", which posts to `admin-post.php` with `action=cfpll_health_check` and a nonce for the action `cfpll_health_check`, then both tests run, `cfpll_health_last` holds their new results, and the user is redirected to `admin.php?page=cfpll` with a notice that the check finished (control). Given a missing or invalid nonce, or a user without `view_site_health_checks`, no page is fetched, `cfpll_health_last` is unchanged and the request ends with a 403.
- **HEALTH-17** A run never starts a fetch more than 20 seconds after the run began, so a run ends within about 25 seconds, under PHP's usual 30-second limit. Given fetches that each take the full timeout, when a test runs, then it stops starting fetches at the 20-second mark, its status is `recommended`, and its description says the check stopped early because the site answered too slowly. Given every home-URL fetch fails (a `WP_Error` or a 5xx), the run stops there without fetching any post, with the HEALTH-09 "could not be checked" result that points to WordPress's loopback test. In tests, the clock and the slow responses come from a `pre_http_request` filter and a filterable time source, not from real waiting.

## Edge cases
| Input | Expected |
|---|---|
| Subdomain or domain URL mode | Each language's host is allowed (HEALTH-06 compares with every `pll_home_url()`). |
| `hide_default` on | The default language's URLs have no prefix; that is not an issue. |
| `hide_default` off, so Polylang adds `x-default` to the site root and redirects the root | Not an issue (HEALTH-05, HEALTH-07). |
| Front page set to a static page | Sampled like any other home URL; `pll_homepage` stays Polylang's. |
| A sampled post's translation is a draft | Polylang lists no draft in hreflang; not an issue. |
| Site behind HTTP authentication or with loopback blocked | Every fetch fails: HEALTH-09. |
| More than 30 URLs to fetch | The first 30 are checked; the description says the check was limited to 30 pages. |
| A page with hreflang links inside `<body>` | Counted with the others; listed as an issue only when it makes a second set (HEALTH-04). |
| Weekly scheduled check | Runs both tests through `async_direct_test` and updates `cfpll_health_last`. |
| "Check now" clicked twice quickly | Two runs; the last one to finish is stored. No lock. |
| Site updated from a release without HEALTH | No `health` key is stored, so the module is on (HEALTH-13). |

## Non-goals
- Fixing anything. HEALTH reports; it never filters hreflang, canonical or `lang`.
- Crawling the site, or checking XML sitemaps and hreflang in sitemaps or HTTP `Link` headers.
- Checking term archives, paged views, search, author or date archives (Polylang prints no hreflang on paged views).
- Checking content links, menus or the language switcher.
- A "check this URL" form, or a separate HEALTH tab, on the Companion settings page (CORE-11 gives tabs only to modules with settings; the result sits on the Modules tab).
- Checks Polylang's Site Health already has (front-page translation, posts or terms without a language).

## Owner decisions (2026-12-10)
The owner answered the open questions:
1. **Roadmap:** Phase 1, next to M2a SLUG (added to `docs/PLAN.md`).
2. **Default:** on by default, because it only reads (HEALTH-13). Note for the owner: core's weekly Site Health check runs async tests through `async_direct_test` (verified in `WP_Site_Health::wp_cron_scheduled_check()`), so on by default also means a weekly run of up to 30 self-requests on every site, bounded by HEALTH-17. The open question described the module as running only on the Site Health screen; the owner accepted the weekly run when approving the text. CORE-04 in `docs/specs/foundation.md` is amended to allow it. The tests PR updates CORE-04's existing test to the amended text. The updated test still passes on the base branch, where no module is on by default yet.
3. **Severity:** every issue is `recommended`, never `critical`.
4. **Sample size:** 3 posts per language, at most 30 fetches per run (HEALTH-02).
5. **Badge:** "Companion for Polylang". The result is also shown on Companion's own settings page (HEALTH-15, HEALTH-16).
6. **Gate 7:** HEALTH-03 to HEALTH-08 keep their `[seo]` tags. Once their tests exist, gate 7 needs a benchmark seed, in its own PR touching only `tests/benchmark-seeds/`.
