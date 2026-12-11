# Compatibility with SEO plugins (COMPAT, part 2)

Status: implemented
Owner approval: 2026-12-10. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answers to the open questions are under "Owner decisions (2026-12-10)".

<!-- Part of COMPAT, in its own file so docs/specs/compat.md could reach `implemented` before SLUG
shipped: gate 5 tracks status per file. IDs continue after compat.md (COMPAT-01 to COMPAT-05).
-->

Delta over free Polylang: free Polylang 3.9.1 integrates Yoast SEO (language filtering of its sitemap queries, archive URLs per language, a front-page canonical fix; `integrations/wpseo/`) and has no Rank Math integration. `slug.md` makes WordPress core's permalinks, hreflang, canonical and core sitemaps carry translated base slugs (SLUG-01 to SLUG-05). COMPAT part 2 makes sure the two big SEO plugins print the same translated URLs, in their own canonical and sitemap output, as soon as SLUG is on. It adds no SEO feature of its own.

## What the two plugins do today (read from their free wp.org code, 2026-12-10: Yoast SEO 29.0, Rank Math 1.0.284, Polylang 3.9.1)
| | Yoast SEO | Rank Math |
|---|---|---|
| Canonical, post, term, archive | Read from a stored indexable (`permalink`, written with `get_permalink()` when the indexable was built) unless "dynamic permalinks" is on, and then through `get_permalink()`, `get_term_link()` and `get_post_type_archive_link()` on every request. **Free Polylang turns it on:** `PLL_WPSEO::init()` adds `wpseo_dynamic_permalinks_enabled` → `__return_true` at priority 999 whenever Yoast is active (`src/integrations/wpseo/wpseo.php:20`, loaded by `load.php`). A canonical typed in the editor wins in both plugins. | The same three WordPress functions on every request; no stored URL (`includes/frontend/paper/class-singular.php`, `class-taxonomy.php`, `class-archive.php`). Polylang's integration only swaps the home prefix of the front-page canonical. |
| Sitemap `<loc>` of posts and terms | `get_permalink()`, `get_term_link()` on every build. Yoast's cache of the built XML is off unless a site turns it on (`wpseo_enable_xml_sitemap_transient_caching`, default `false`, `inc/sitemaps/class-sitemaps-cache.php:88`). | The same calls on every build, but the built XML **is cached** (file or transient, key `md5( type_page_home_url )`). Rank Math turns the cache off only for Polylang's domain and subdomain modes (`force_lang > 1`, `includes/3rdparty/polylang/class-polylang.php:66-70`). In directory mode, the only mode SLUG supports, it stays on. It is cleared on post and term saves and on a few options (`permalink_structure`, `home`, its own settings), not on a filter-only change of URLs, which is what SLUG's base change is. |
| Post-type archive `<loc>` for the other languages | Added by free Polylang (`PLL_WPSEO::add_post_type_archive()`): it sets `PLL()->curlang` to each language and calls `get_post_type_archive_link()`, so SLUG's `post_type_archive_link` filter (which reads the current language) can give each its own base. | Added by Rank Math's own Polylang integration (`archive_language_sitemap_entries()`): `curlang` is set to each language, then `get_post_type_archive_link()` goes through `switch_language_in_link()`. |
| Prints hreflang | No. | No. |

So both plugins already carry translated URLs wherever they call WordPress's link functions live, and free Polylang makes Yoast do that. The two things that can still go wrong, and that this part tests, are the archive entries in the sitemaps (they depend on SLUG reading the *current* language while Polylang's code switches it) and Rank Math's cached sitemap. Only the second needs code, and only if the tests show it.

## Polylang hooks and functions used
None beyond those SLUG already cites (`slug.md`). This part relies on two behaviours of free Polylang's own Yoast integration (Yoast's live permalinks and its archive entries, above). Per ground rule 1, a docs-only PR adds them to `docs/polylang-api.md` before the tests PR; the spec does not call anything of Polylang's.

## Third-party code used
Not Polylang, so not in `docs/polylang-api.md`. Read from the plugins' free code (versions above).

| Call | Plugin | Why |
|---|---|---|
| `\RankMath\Sitemap\Cache::invalidate_storage()` (public static method; Rank Math's own Polylang integration calls it too), called only when the class exists | Rank Math | Clear its sitemap cache once when SLUG's rewrite rules are flushed after a change of bases (COMPAT-07, COMPAT-09). Its filter `rank_math/sitemap/invalidate_storage` can only *prevent* a clear, so it is no way to cause one. |

Nothing for Yoast: free Polylang already makes its permalinks live, and its sitemap cache is off by default. If a site turns that cache on, Yoast's cache is the site's choice and COMPAT does not clear it (open question 2).

## Settings
None. This part follows SLUG's on/off switch. With SLUG off, or `POLYLANG_PRO` defined (SLUG-09), no hook above is added.

## Data stored
None. It never writes to Yoast's or Rank Math's tables or options, and never deletes data they own.

## Acceptance criteria
Fixtures are SLUG's (`slug.md`): translated post type `product` (rewrite slug `products`) and hierarchical taxonomy `product_cat`, languages en (default), fr and ne, directory mode, French product `chaise` translating English `chair`, bases `post_type:product` → fr `produits` and `taxonomy:product_cat` → fr `categorie-produit`. COMPAT-06 runs with Yoast SEO active and COMPAT-07 with Rank Math active; COMPAT-08 to COMPAT-10 run once with each, never both. "Sitemap" means the plugin's own XML sitemap for the post type or taxonomy, requested at its public URL.

- **COMPAT-06** [seo] Given SLUG is on and Yoast SEO is active with its indexables already built for the fixtures before the bases were set, when the bases are saved, then on `/fr/produits/chaise/` Yoast's `rel="canonical"` is `/fr/produits/chaise/` (absolute), on `/fr/categorie-produit/chaises/` it is that URL, and Yoast's sitemap for products lists `/fr/produits/chaise/` and its `product_cat` sitemap lists `/fr/categorie-produit/chaises/`. The post-type archive entries in the product sitemap, which free Polylang adds for the other languages, carry each language's own base (`/fr/produits/` and `/ne/products/` when the sitemap is requested in English). No Yoast sitemap lists a registered-base URL (`/fr/products/…`) for a language that has a base. A canonical typed in the editor for a post stays as typed.
- **COMPAT-07** [seo] Given SLUG is on and Rank Math is active with its sitemaps already generated and cached before the bases were set, when the bases are saved, then on `/fr/produits/chaise/` Rank Math's `rel="canonical"` is `/fr/produits/chaise/` (absolute), on `/fr/categorie-produit/chaises/` it is that URL, and Rank Math's sitemap for products lists `/fr/produits/chaise/` and its `product_cat` sitemap lists `/fr/categorie-produit/chaises/`, without the test clearing any cache. The post-type archive entries Rank Math adds for the other languages carry each language's own base. No Rank Math sitemap lists a registered-base URL for a language that has a base. A canonical typed in the editor stays as typed.
- **COMPAT-08** [seo] Given SLUG is on and either plugin is active, then a French product page, the French product archive and a French term archive each carry exactly one hreflang set (Polylang's, SLUG-03), and the plugin prints no `<link rel="alternate" hreflang>` of its own and no second `rel="canonical"`.
- **COMPAT-09** [seo] Given SLUG is on, either plugin is active and the bases are changed back to the registered ones, then both plugins' canonicals and sitemaps list the registered-base URLs again (`/fr/products/chaise/`), with no stale translated URL left, and a canonical typed in the editor stays as typed.
- **COMPAT-10** [coexistence] Given SLUG is off, or SLUG is on and neither plugin is active, or `POLYLANG_PRO` is defined, then Companion makes no call into Rank Math or Yoast, does not change `wpseo_dynamic_permalinks_enabled` or any other Yoast setting, and neither plugin's output differs from a site without Companion. With SLUG on and the plugin inactive, there is no PHP notice and no fatal.
- **COMPAT-11** [performance] Given SLUG is on and either plugin is active, when a front-end request for a post, term or archive is served, then Companion adds no database query of its own and no option write. A save that does not change the bases clears no sitemap cache. A save that changes them clears each active plugin's affected cache at most once, in the same request as SLUG's single rewrite flush (SLUG-08).

A criterion that says something does not happen pairs its test with the positive path first, in the same test (see "Red first" in AGENTS.md).

Every module spec lists a `[security]` criterion per write or per read of user input. This part reads no request input and writes nothing a user can edit, so it has none.

## Fixtures
None.

## Edge cases
- Both Yoast and Rank Math active: not supported by either plugin. Neither is tested, and COMPAT adds no code for it.
- A canonical typed in the editor (Yoast `canonical`, Rank Math `canonical_url`) is the site owner's choice. It is never read, rewritten or cleared (COMPAT-06 to COMPAT-09).
- A site or plugin overrides `wpseo_dynamic_permalinks_enabled` to `false` after priority 999: Yoast then reads stored permalinks again, and COMPAT does not work around it.
- A term or post with no translation in a language: nothing to rewrite, Yoast and Rank Math emit its single URL as today.
- WooCommerce shop and product bases are not touched (`slug.md` non-goals).

## Non-goals
- Anything SEO the two plugins do not do today: no hreflang of our own, no sitemap of our own, no schema, no `og:locale` changes.
- Per-language sitemap index files, or language-specific sitemap URLs (`/fr/sitemap_index.xml`).
- Other SEO plugins (All in One SEO, SEOPress, The SEO Framework).
- Writing to or rebuilding Yoast's indexable tables, or running `wp yoast index`.
- Fixing Yoast's or Rank Math's own Polylang bugs.
- A switch of its own: this part follows SLUG.

## Code PR deliverables (not criteria)
- Readme lines for add-on and SEO-plugin users: what is verified with Yoast and Rank Math, and that Polylang's own Yoast integration keeps Yoast's permalinks live.
- The Rank Math cache clear, only if the tests PR shows a stale sitemap (open question 1). If both plugins already pass COMPAT-06 and COMPAT-07 without code, this part ships as tests only and the spec goes straight to `implemented`.

## Owner decisions (2026-12-10)
Answered by the owner in the task ("go with recommendation"). This is not spec approval: the `Owner approval:` line is added only when the owner approves the text.
1. **Rank Math sitemap cache: yes.** The code may call `\RankMath\Sitemap\Cache::invalidate_storage()`, guarded by `class_exists`, once per rewrite flush after a change of bases. The tests PR first shows on wp-env whether the sitemap really goes stale; the code is written only if it does.
2. **Yoast with its sitemap cache turned on by a site: non-goal.** COMPAT does not clear it.
3. **Reliance on Polylang's Yoast integration: yes.** COMPAT does not force Yoast's setting itself. If a later Polylang drops it, COMPAT-06 goes red in the weekly run, which is the signal wanted. A docs-only PR adds the two behaviours to `docs/polylang-api.md` before the tests PR.
4. **CI: join the existing `phpunit` jobs. Replaced (2026-12-10, see "Harness change" below).**

## Harness change (2026-12-10)
Decision 4 above no longer holds, so COMPAT-06 to COMPAT-11 are Playwright tests, not PHPUnit. The owner chose this in the task after the tests PR found two blockers:
- Free Polylang's Yoast sitemap integration (`before_sitemap`, the archive entries) is added only when `PLL()` is a `PLL_Frontend`. The PHPUnit bootstrap defines `PLL_ADMIN`, so it never loads there, and Yoast's and Rank Math's sitemap handlers exit after output. PHPUnit cannot reproduce the sitemap and canonical output these criteria describe.
- Yoast needs no code, so a PHPUnit test for it would already pass on the base branch and `red-first` would reject it. `red-first` lists pending Playwright tests without running them.

The tests (`tests/e2e/compat-seo.spec.ts`, helpers in `tests/e2e/seo-site.ts`, setup in `tests/e2e/sites/seo-setup.php`) install each plugin at the version this spec was read against (Yoast SEO 29.0, Rank Math 1.0.284) inside the test, activate it, and remove it afterwards. No new CI job and no new check name: they run in the existing `e2e` job. **Rank Math in the harness (2026-12-11).** COMPAT-06 (Yoast) was run un-fixme'd in CI and passes on the current code, so Yoast needs no Companion code. Rank Math first looked broken: after a WP-CLI or admin activation its sitemap module read inactive, `/sitemap_index.xml` answered 404, `/wp-sitemap.xml` was still served and Rank Math left no marker in the page head, with Companion and Polylang off as well. Cause (read from Rank Math 1.0.284, `rank-math.php`, `instantiate()`): when the site is not connected to a Rank Math account, the plugin returns right after its registration check and never creates its module manager, rewrite rules or head output. Its own development switch is the stored option `rank_math_registration_skip`, which `seo-site.ts` sets before activating Rank Math and removes afterwards. With it set, `/sitemap_index.xml` answers 200 and the core sitemap redirects to Rank Math's. This is a property of the test site, not of Companion.

With the harness working, COMPAT-07 failed in CI: after the bases are saved, Rank Math's cached sitemap still lists the registered-base URLs (`/fr/products/chaise/`, not `/fr/produits/chaise/`). That is the stale-cache case owner decision 1 anticipates, so the code PR clears Rank Math's sitemap cache. COMPAT-07 and the Rank Math case of COMPAT-09 (same cache, bases removed) were `test.fixme` until the code PR (#68), which clears the cache in `RewriteFlush::clear()`.

A criterion that no browser request can observe (what Companion calls inside Rank Math) is covered by its visible effect, named in the test.
