# TranslatePress import: term archive verification and term URL changes (TPI-49 to TPI-52)

Status: implemented

Owner approval: 2026-12-17. The owner approved the spec text in the task, including all recommendations under "Open questions". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/tp-import.md and docs/specs/tp-import-bundle.md, both implemented.
It adds new IDs so existing tests stay as they are. Source: GitHub issue #186.

The import creates and updates translated categories, tags and other translated terms (TPI-11), but
TPI-20's verify loop only walks posts. This spec adds term archives to verify and term URL changes to
plan, using the same TranslatePress slug tables and translated bases the import already uses. -->

Delta over free Polylang: free Polylang has no importer, and `tp-import.md` / `tp-import-bundle.md` already add one that creates translated terms and verifies translated posts and pages. This spec closes the gap in #186: `verify` never renders a category or tag archive, so a translated term slug, taxonomy base, archive title/description, hreflang issue or broken old term URL can pass unnoticed, and `plan` does not list every term URL that will change. It uses the existing TranslatePress context, slug tables, TPI-13 pagination redirect and TPI-44 old-address check; it adds no new module, option or write.

Only WP-CLI `plan` and `verify` change. No new input, route or write target is added. TPI-23 and TPI-24 stay as written, and the translation work stays in the existing TranslatePress child context, so this spec adds no `[security]`, `[coexistence]` or `[performance]` criterion.

## Polylang hooks and functions used

Those of `tp-import.md` and `tp-import-bundle.md`, all already listed in `docs/polylang-api.md`. No new one.

| Hook or function | Why |
|---|---|
| `pll_get_term()`, `pll_get_term_translations()` | Find the translated term and its translation group for each source term in scope (TPI-11, TPI-19). |
| `pll_is_translated_taxonomy()` | Only translated taxonomies are rendered and compared. |
| WordPress `get_term_link()` | The Polylang term archive address the translated term serves. |

## Third-party code used

Nothing new. The TranslatePress context, dictionary/gettext extraction and slug-table reads are those of `tp-import.md`, `tp-import-bundle.md` and `docs/translatepress-api.md`.

## Settings

None beyond the existing ones.

## Data stored

Nothing new. `plan` and `verify` only read data.

## Acceptance criteria

Fixtures as in `tp-import.md`: en (default, no prefix), fr and ne, directory URLs, SLUG on with `share_slugs` on unless a criterion says otherwise; categories, tags and their translations seeded through the existing TPI fixtures and slug tables. The TranslatePress term archive address is the source term's `get_term_link()` path with its translated taxonomy or post-type base and translated term slug from the slug tables (a segment with no row stays as it is).

- **TPI-49** [seo] Given translated categories and tags in scope and their Polylang translations, when `verify` runs, then for each source term and each language that has a translation it renders:
  - the term archive at its TranslatePress address, in the TranslatePress context;
  - the term archive at `get_term_link()` of the Polylang translation, in-process.

  It compares status, `<html lang>`, `<title>`, meta description, the first H1, canonical and the hreflang set by the same rules as TPI-20, and each compared term archive counts in the summary's checked URL count. It also requests the TranslatePress term address under Polylang: a 200 showing that term, or a 301 to its permalink (TPI-12, TPI-13), is no difference; a 404 or another term is a `status` difference naming that old address. Control: the post and page checks of TPI-20 still run, and a fixture with a translated category archive prints its translated title and adds one checked URL for that archive.
- **TPI-50** [seo] Given translated term archives whose Polylang page differs from the TranslatePress page in `<html lang>`, `<title>`, meta description, first H1, canonical, hreflang set or HTTP status, when `verify` runs, then it prints one line per difference naming the term archive URL, the field and both values, and exits 1. Given every term archive matches, then no line names a term archive and `verify` exits 0 when the posts also match. A difference in a URL that `plan` lists as a URL change without a redirect stays ignored, as in TPI-20 for posts. A translated term name where TranslatePress printed the source name, an archive label or suffix wording difference from the language pack (including case differences, `Archiv` vs `Archives` and colon labels), and missing hreflang links on an empty term archive are listed under `Expected term-archive differences (not counted):` and do not fail `verify` (issues #255, #266). Term-name matching is case-insensitive and compares normalized names/slugs; archive-label words and the term name are anchored to the title/H1 structure (label prefix/suffix or colon label), match on word boundaries, short variants only as the whole field, and dictionary aliases come only from term-name rows or title-shaped rows around the term. A title difference outside that anchored structure, including an extra generic label word or a short term-name substring, stays counted (issues #266, #269). Dictionary checks read only rows relevant to the term or title comparison instead of loading every row of a locale's table, keeping memory proportional to matching rows (issue #270). A TranslatePress 301 from a translated term archive to its source archive on the same language path is no Polylang status difference (issue #264), and the in-process renderer captures redirect targets before WP-CLI's `wp_redirect` guard can clear them (issues #250, #251).
- **TPI-51** [seo] Given a term whose TranslatePress archive URL differs from the Polylang archive URL the import will serve, when `plan` runs, then its URL change is listed under `URL changes:` alongside post URL changes, with the old address, the new address or reason and the taxonomy/term ID. The cases include a translated taxonomy base when the SLUG module is off (TPI-15), a shared-slug collision when shared slugs are off (TPI-11), and a translated term slug that WordPress sanitizes differently (for example a non-ASCII slug stored URL-encoded by TranslatePress). A shared-slug or empty-term URL change is emitted once per affected locale, and for a fresh import before translations exist `plan` predicts the term archive URLs `run` will create so shared-slug 301 -> 200 changes are listed before the first run (issue #250). A term whose TranslatePress archive URL equals its Polylang archive URL is not listed. Control: the existing post URL-change lines of TPI-01 and TPI-12 are unchanged.
- **TPI-52** [seo] Given TranslatePress's `page` word `pagina` for fr (TPI-13) and a term archive with at least two pages of posts, when `verify` runs, then it requests the term archive's translated pagination address `/fr/<base>/<term-slug>/pagina/2/` under Polylang and accepts a 301 to `/fr/<base>/<term-slug>/page/2/` (or a 200 showing page 2 of the same term archive). A 404 or another status is a `status` difference naming that address and exits 1. Control: a request to the Polylang page-2 address `/fr/<base>/<term-slug>/page/2/` returns 200 and is not a difference.

## Fixtures

None. No content transformation changes. The existing TPI fixtures and seeded terms are enough.

## Edge cases

| Input | Expected |
|---|---|
| A term archive with no published posts | Still compared if the term is in `plan` scope; a 200 empty archive with matching fields is no difference, and a 404 is a status difference. |
| A hierarchical category with a parent | The archive URL from `get_term_link()` is compared as WordPress builds it; the parent slug is not added where WordPress does not add it. |
| A tag, a custom translated taxonomy, or a term with a translated base | Compared the same way as a category. |
| A term translation that does not exist in a language | No URL is compared for that language, as with a missing post translation in TPI-20. |
| A term in the trash or not public | Not in `plan` scope and not compared. |
| A term archive whose page 2 exists but whose theme has no pagination link | TPI-52 still checks the URL directly; no crawling of archive pagination is done. |
| `verify --ids=<post IDs>` | Terms are the terms attached to those posts in `plan` scope, as in TPI-01; no unrelated term archive is checked. |

## Non-goals

- Importing or changing terms, term slugs, term translations or term meta (TPI-11 already does the write).
- Checking term edit screens, term counts, term descriptions in the admin, or empty-term lists.
- Crawling every pagination page of every term archive; TPI-52 checks the translated first pagination URL only.
- Adding term URLs to the bundle body as a new field; the bundle's existing terms and URL changes are reused.
- Checking sitemap term entries (out of scope for `verify`, as in `tp-import.md`).

## Open questions (answer before approval)

1. **How many archive pages per term.** Draft compares page 1 of each term archive and checks the translated pagination URL of page 2 by TPI-52, without crawling further pages. Recommendation: keep it there; crawling every page could multiply the child renders.
   Answer (owner, 2026-12-17): keep it there; no crawling of further pages, the recommendation.
2. **Terms with no published posts.** Draft verifies every term in `plan` scope, including an empty archive. Should empty archives be skipped instead? Recommendation: verify them, because a translated term can be linked before it has posts.
   Answer (owner, 2026-12-17): verify them, the recommendation.
3. **Term URL-change format.** Draft lists one line per changed term URL under the existing `URL changes:` section, with old address, new address or reason, and taxonomy/term ID. Should these lines identify terms by slug instead of ID? Recommendation: keep taxonomy and term ID, as TPI-01/TPI-45 identify terms.
   Answer (owner, 2026-12-17): keep taxonomy and term ID, the recommendation.
4. **Pagination words on term archives.** Draft relies on TPI-13's existing redirect and checks the translated word on a term archive under `verify`. Does TPI-13 need any change for term archives, or is the existing URL-wide `parse_request` check enough? Recommendation: existing TPI-13 is enough; no change.
   Answer (owner, 2026-12-17): existing TPI-13 is enough; no change, the recommendation.
