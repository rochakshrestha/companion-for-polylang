# Multilingual SEO audit screen (SEO-01 to SEO-11)

Status: implemented

Owner approval: 2026-12-18. The owner approved the spec text in the task ("it is approced and also work on this report...").

<!-- An amendment to docs/specs/health.md (HEALTH-01 to HEALTH-20), which is implemented. It adds a
reader-facing SEO audit screen on top of the HEALTH scan. The owner wants a clear visualisation for
site owners showing that the multilingual site meets the SEO checks search engines care about. -->

Delta over free Polylang: free Polylang prints hreflang links and handles canonical behaviour, and its
Site Health module reports only language configuration information and the `pll_homepage` test. HEALTH
already fetches a sample of the site's pages and checks hreflang, canonical links, page languages and
same-language URLs, but shows the result only as Site Health tests and a short issue list on the
Modules tab. This amendment adds a dedicated **Languages → SEO audit** screen that presents the same
scan as a clear, visual, accessible report: an overall readiness banner, per-check cards, a per-language
summary, a per-URL table and a configuration summary (URL mode, SLUG settings, SEO plugin compatibility
and sitemap status). It reuses HEALTH's Scanner and results, adds no new module switch, no new setting,
no crawling and no write to site content, and changes no front-end output. It is part of the HEALTH
module and therefore follows HEALTH's on/off switch and `overlaps_pro()` = false.

## Polylang hooks and functions used

Those of `docs/specs/health.md`; no new Polylang function is added by this amendment:

| Hook or function | Why |
|---|---|
| `pll_languages_list` | Language names, slugs and locales in the summary and per-language cards. |
| `pll_home_url` | Language home URLs in the URL table and language cards (from the Scanner). |
| `pll_default_language` | Label the default language in the per-language summary. |
| Existing HEALTH Scanner (`pll_languages_list`, `pll_home_url`, `pll_is_translated_post_type`, `pll_get_post_translations`, `pll_get_post_language`) | The run reuses the exact HEALTH sample and fetches (HEALTH-02, HEALTH-17, HEALTH-19). |

WordPress core: `add_submenu_page()` under Polylang's menu (`Settings::PARENT_SLUG`), `admin_post_*`,
`check_admin_referer()`, `wp_safe_redirect()`, `add_query_arg()`, `current_user_can()`,
`get_transient()`/`set_transient()`/`delete_transient()`, `wp_sitemaps_get_server()`,
`esc_html()`, `esc_attr()`, `esc_url()`, and HTML table/heading markup. The configuration panel reads
existing options (`cfpll_settings`, `polylang` options through `Adapter`/`Options`) and active plugin
state with `class_exists()` / `defined()`; it makes no HTTP request.

## Settings

None. The screen uses HEALTH's existing switch (`cfpll_settings[modules][health]`), on by default.
HEALTH's `overlaps_pro()` stays false.

## Data stored

New transient `cfpll_seo_audit` (expires `WEEK_IN_SECONDS + DAY_IN_SECONDS`, not autoloaded), holding
one structured snapshot from the last audit run:

```php
array(
    'time'      => 1734567890,                 // Unix time of the run
    'pages'     => 12,                         // Pages checked
    'languages' => array( 'en' => array( 'name' => 'English', 'locale' => 'en_US' ), /* … */ ),
    'checks'    => array( 'hreflang' => array( 'status' => 'good|recommended|not_checked', 'issues' => 0 ), /* … */ ),
    'rows'      => array(
        array( 'url' => 'https://…', 'lang' => 'fr', 'http' => 200, 'declared_lang' => 'fr-FR',
               'canonical' => 'https://…', 'alternates' => 3, 'status' => 'good|recommended|not_checked',
               'issues' => array( '…plain text…' ) ),
        /* one row per fetched URL, in scan order */
    ),
)
```

URLs and messages are stored as plain strings and escaped at render. No raw HTML from fetched pages is
stored. Uninstall already removes every `cfpll_` transient; this one needs no extra uninstall code.
The run also stores the two HEALTH results in `cfpll_health_last` through `Report::store()`, exactly as
“Check now” does.

## Acceptance criteria

Fixtures and fetch mocking are those of `docs/specs/health.md`: languages en (default), fr and ne;
`P_en`, `P_fr`, `P_ne`; fetches answered through `pre_http_request`; an administrator with
`manage_options` and `view_site_health_checks` unless a criterion says otherwise. “The audit screen” is
`admin.php?page=cfpll-seo-audit` rendered by the HEALTH module. The screen is a read-only report after a
run; it never changes pages, options or Polylang settings.

**Screen registration and states**

- **SEO-01** [security] Given HEALTH is on and at least two languages exist, when an administrator opens
  the Languages menu, it holds a submenu “SEO audit” linking to `admin.php?page=cfpll-seo-audit`. Given
  HEALTH is off, the submenu is not registered. Given a user without `manage_options` opens the page URL,
  the page ends with HTTP 403 and no audit is run. Control: with HEALTH on and an administrator, the page
  renders 200 with an `<h1>` “Multilingual SEO audit”.
- **SEO-02** Given no audit has been stored, when the screen renders, the summary shows the text
  “No SEO audit has been run yet.”, no pass/warning badges and no fabricated score, explains what the
  audit checks, and presents a “Run SEO audit” button; the configuration summary (SEO-06) is still shown.
  Given a completed audit, the summary shows a clear overall status text and icon/shape (not colour
  alone): “Multilingual SEO ready” when every check passed, “SEO improvements recommended” when any
  check needs attention, or “Some pages could not be checked” when any fetch failed or the scan stopped
  early; it shows the number of languages, pages checked, checks passed out of total, and the last run
  time; labels and status text are translatable and escaped. The summary has stable classes
  `cfpll-seo-summary` and `data-status="good|recommended|not_checked"`.
- **SEO-03** [seo] Given a completed audit, the screen shows one card per check with stable class
  `cfpll-seo-check` and `data-check` values `hreflang`, `canonical`, `page-lang`, `urls` and
  `indexability`. Each card shows the check title, a text status (`Passed`, `Needs attention`,
  `Not checked`), a one-sentence explanation and its issue count. Statuses are derived from the scan:
  - `hreflang`: one valid hreflang set per page, self-listed, absolute on-site URLs, reciprocal links,
    no duplicate x-default, valid language codes, targets not redirecting/erroring/noindex (HEALTH-04 to
    HEALTH-07);
  - `canonical`: sampled pages’ canonicals are self-referencing or absent, not cross-language or another
    address (HEALTH-08);
  - `page-lang`: each sampled page’s `<html lang>` primary language matches its language (HEALTH-08);
  - `urls`: every sampled URL answers 200 in its own language without a redirect, 4xx, 5xx or fetch
    failure (HEALTH-09, HEALTH-18, HEALTH-19);
  - `indexability`: no sampled page carries `noindex` (`meta robots` or `X-Robots-Tag`), and no hreflang
    target asks not to be indexed (HEALTH-07).
  Each card links to the URL rows with its issues; a check with no issues on its subject pages is
  `Passed` even if another check found issues. Control: a clean HEALTH fixture scan makes all five cards
  `Passed` and the summary `Multilingual SEO ready`.
- **SEO-04** [seo] Given a completed audit, the screen shows a per-language section with stable class
  `cfpll-seo-languages`: one card/row per language in Polylang order, showing the language name, slug
  and locale, its home URL as an escaped link, pages checked, checks passed out of five for that
  language (where a check applies to all its pages; a check with no pages in a language is shown as
  “No pages checked”), an issue count and a text status (`OK`, `Needs attention`, `Could not check`).
  A language with zero fetched pages still appears. Control: with one clean page per language, each
  language has one page checked, zero issues and `OK`.
- **SEO-05** [seo] Given a completed audit, the screen shows a URL table with stable class
  `cfpll-seo-urls`, one row per fetched URL in scan order, columns Language, URL, HTTP status,
  `<html lang>`, Canonical, Hreflang set and Status. The URL is an escaped link; the hreflang set says
  the number of links or “None”; `<html lang>` and canonical show “None” when absent; the status is
  `OK`, `Needs attention` or `Could not check`, with issue messages listed beneath or in a details cell.
  A page with no issues is a row with status `OK`; a fetch failure row says “Could not be checked”.
  The table has a caption and column `scope="col"` headers; it renders all fetched URLs (HEALTH-02
  limits a run to 30).
- **SEO-06** [seo] The configuration summary, stable class `cfpll-seo-config`, shows read-only rows for:
  - Polylang URL mode (`Directory`, `Subdomain`, `Domain`, `Language from content`, or `Unknown`);
  - Translated URL slugs: `On` with the number of configured custom bases, or `Off` (standard Polylang
    URLs); it also shows the x-default choice when SLUG is on;
  - SEO plugin compatibility: `Yoast SEO — compatible` when `WPSEO_VERSION` is defined, `Rank Math —
    compatible` when `class_exists( 'RankMath' )`, otherwise `No supported SEO plugin detected`;
  - Sitemaps: `WordPress core sitemaps enabled` when `wp_sitemaps_get_server()->sitemaps_enabled()` is
    true, or `Handled by your SEO plugin` when disabled while Yoast or Rank Math is active, or `Sitemaps
    disabled` with `Needs attention` otherwise.
  Each row has a text status (`OK`, `Info`, `Needs attention`) and is escaped and translatable. The
  panel reads no transient and makes no HTTP request. Control: with directory mode, SLUG off, no SEO
  plugin and core sitemaps enabled, the rows report those values.
- **SEO-07** [security] Given an administrator clicks “Run SEO audit”, the form posts to
  `admin-post.php` with `action=cfpll_seo_audit` and a nonce for `cfpll_seo_audit`; the handler runs one
  Scanner scan, stores `cfpll_seo_audit` and both HEALTH results in `cfpll_health_last`, and redirects
  to `admin.php?page=cfpll-seo-audit` with a success notice that the audit finished (control). Given a
  missing or invalid nonce, or a user without `manage_options`, no page is fetched, neither transient
  changes, and the request ends with 403. A GET to the screen never runs a scan.
- **SEO-08** [security] Given stored snapshot values containing `"><script>alert(1)</script>` in a URL,
  canonical, `html lang`, hreflang target, Location, language name or an issue sentence, when the screen
  renders, no unescaped markup from those values appears; URLs are escaped with `esc_url()` and plain
  values with `esc_html()`. The run action and screen output every string through a translatable
  function and escape all output (`phpcs` security checks pass).

**Accessibility and cost**

- **SEO-09** Given the audit screen renders, it has one `<h1>`, section headings in order, tables with
  captions and `scope` headers, status conveyed by text as well as the CSS class/icon, focusable native
  buttons, and no inline script or external asset; axe reports no serious or critical violations on the
  page. The layout uses WordPress admin styles with scoped classes only, and remains readable at narrow
  widths.
- **SEO-10** [performance] Given the audit screen or any admin/front-end request that does not submit
  the run action, the module makes no HTTP request; the screen reads only the stored transient and
  existing options (no per-page query of its own), and the stored transient is not autoloaded. A run
  uses HEALTH's single Scanner scan (at most 30 fetches, 20-second start budget, HEALTH-17), makes no
  request beyond it, and stores no option other than the two transients. The audit snapshot is under
  64 KB for the 30-page maximum.
- **SEO-11** [coexistence] Given HEALTH is off, the SEO audit menu page is not registered and the stored
  snapshot is ignored; given `POLYLANG_PRO` is defined while HEALTH is on, the screen still registers
  and renders because HEALTH only reads. Given the audit screen exists, existing HEALTH Site Health
  tests, Info tab section, REST routes, Companion Modules-tab panel, and their criteria HEALTH-01 to
  HEALTH-20 remain unchanged. Running an audit updates the stored HEALTH results to the same values a
  “Check now” run would produce. Uninstall removes `cfpll_seo_audit` with the other `cfpll_` transients.

## Fixtures

None. Tests use the HEALTH fixture with inline mocked HTTP responses; no golden files are needed.

## Edge cases

| Input | Expected |
|---|---|
| A run with fewer than two languages (if the screen is opened directly) | Screen says at least two languages are needed; no audit is run and no snapshot is written. |
| No stored snapshot, or a corrupted/old snapshot value | Treated as not run: SEO-02 empty state; no warnings or notices. |
| A fetch error, 5xx, stopped-early scan or unreachable homes | Summary says “Some pages could not be checked”, checks with failed pages show `Could not check`, URL rows show `Could not check`; other pages/issues still shown. |
| A page with no canonical | Canonical check passes for that page (“None” in table), as HEALTH-08 says. |
| An untranslated sampled page with no hreflang | Hreflang check is `Not checked`/no issue; not a failure. |
| Only some languages have sampled pages | Each language still has a card; pages checked and passed checks reflect what was fetched. |
| Many URLs or long issue text | All fetched URLs remain in the table; issue text wraps in the cell; no script or URL is unescaped. |
| A stored snapshot from an older schema | Ignored and shown as not run; never causes a PHP notice. |
| Rank Math/Yoast active but core sitemaps disabled | Sitemaps row says “Handled by your SEO plugin” with `OK`. |
| A site using SEOPress or another SEO plugin | Configuration row says “No supported SEO plugin detected”; none of the other checks change. |

## Non-goals

- Fetching or parsing XML sitemaps, robots.txt, structured data, Open Graph tags or HTTP `Link` headers.
- Crawling beyond HEALTH's sample, checking content links, menus, the language switcher or archive pages
  beyond HEALTH-19's shared-slug sample.
- Fixing issues, editing settings, adding redirects or changing hreflang, canonical, meta or sitemap
  output from this screen.
- Adding a new module or switch, a settings tab, a REST endpoint, a block or a widget.
- A “check this URL” form, historical charts, PDF/CSV export, scheduled reports or email digests.
- Changing the existing HEALTH checks, labels, REST permission or Site Health behaviour.
