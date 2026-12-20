# TranslatePress import: field-report fixes (TPI-40 to TPI-46)

Status: implemented

Owner approval: 2026-12-14. The owner approved the spec text in the task, with both recommendations under "Open questions". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/tp-import.md and docs/specs/tp-import-bundle.md, both implemented. It is a
separate file with new IDs so their tests stay as they are while these fixes go through their own spec,
tests and code PRs. No text in either spec changes.

Source: GitHub issues #153 to #157, from an import of a copy of a live 7-language site with Companion
1.4.0, checked against main on 2026-12-14 with TranslatePress 3.4.2 and Rank Math 1.0.284. TPI-46 comes
from that check and has no issue. The owner's answers to the open questions are at the end. -->

Delta over free Polylang: free Polylang has no importer. `tp-import.md` adds one; this spec fixes four ways it loses or misreports what TranslatePress showed, and one way it fails on old Polylang data. Nothing Polylang, SLUG or the earlier TPI specs already do is rebuilt.

Every change is in the WP-CLI commands and `apply`, so TPI-24 (cost on page requests) still holds. No new input, route or write target is added, and behaviour with Polylang Pro stays as in TPI-23, so there is no new `[security]`, `[coexistence]` or `[performance]` criterion.

| Criterion | Issue | What is wrong today | Narrows or completes |
|---|---|---|---|
| TPI-40, TPI-41 | #153 | A page slug stored as type `other` is ignored, so the translated URL answers 404 and `plan` says nothing. | TPI-01, TPI-12, TPI-16 |
| TPI-42 | #154, #155 | SEO titles and descriptions are matched only after `wptexturize()`, so one with a straight quote, a ` - ` or an `&` keeps the source language. | TPI-08 |
| TPI-43, TPI-44 | #156 | `verify` builds the TranslatePress address from the source's path, so it never requests a translated address. | TPI-20 |
| TPI-45 | #157 | A translation group member that no longer exists stops a term translation ("Empty Term."), and silently stops a post translation. | TPI-04, TPI-11 |
| TPI-46 | none | Free TranslatePress prints `<title>` and the meta description in the source language, so `verify` reports a correctly imported custom value and passes a missed one. | TPI-20 |

## Polylang hooks and functions used
Those of `tp-import.md`, all already in `docs/polylang-api.md`. No new one.

| Hook or function | Why |
|---|---|
| `pll_get_post`, `pll_get_term`, `pll_get_post_translations`, `pll_get_term_translations` | Read a translation group, whose members are then checked to exist (TPI-45). |
| `pll_save_post_translations`, `pll_save_term_translations` | Save the repaired group (TPI-45). |

## Third-party code used
Nothing new. Slug translation in addresses is done by TranslatePress's SEO Pack add-on, whose code is not read. TPI-40 and TPI-43 use only its two tables, read as data (owner decision 2026-12-12 in `tp-import.md`). That the add-on translates a page's path with `other` rows rests on the live site's production addresses in #153, not on code; `docs/translatepress-api.md` records it.

## Settings
None beyond the existing ones.

## Data stored
Nothing new.

## Acceptance criteria
Fixtures as in `tp-import.md`: en (default, no prefix), fr and ne, directory URLs, SLUG on with `share_slugs` on, TranslatePress data seeded per test.

**Slugs stored as `other` (#153)**
- **TPI-40** [seo] Given the page `company` with child `about-us`, `other` slug translations `company` → `entreprise` and `about-us` → `a-propos` for fr, and no `post` rows, when `run` completes, then the French pages have those slugs and `/fr/entreprise/a-propos/` answers 200 with the French child. A bundle exported from the same data and applied gives the same slugs.
- **TPI-41** Given a page `shop` with only an `other` row `boutique` for fr, and a page `blog` with both a `post` row `journal` and an `other` row `blogue`, when `run` completes, then `shop`'s French slug is `boutique` (the control) and `blog`'s is `journal`. In the same run, an `other` row of status 0 is ignored and a term with no `term` row takes the `other` row (issue #272). An `other` slug goes through TPI-12 and TPI-16 as a `post` slug does.

**SEO titles and descriptions (#154)**
- **TPI-42** [seo] Given Rank Math and these values printed in an English page's head, each with a French dictionary row keyed exactly as written here: the title `Cotton In Knitwear - My Shop`, the description `Explore our shop's journal.` and the title `Journal: Materials & Making | My Shop`, when `run` completes, then the French `rank_math_title` and `rank_math_description` hold the dictionary translations. A key stored texturized still matches (TPI-06). The same applies to Yoast's two meta keys.

**`verify` and translated addresses (#156)**
- **TPI-43** [seo] Given the slug tables hold translations for a source's path, when `verify` runs, then the address it renders in the TranslatePress context is built from them. Each path segment takes its translation: a post's or page's from `post`, else `other`; a term's from `term`; a taxonomy or post type base from `taxonomy` or `post-type-base`. A segment with no row stays as it is.
- **TPI-44** [seo] Given a translation whose TranslatePress address differs from its Polylang permalink, when `verify` runs, then it also requests that address's path under Polylang. A 200 showing that translation, or one 301 to its permalink (TPI-12, TPI-13), is no difference. A 404, or another object, is a `status` difference naming the old address, and `verify` exits 1. Differences that `plan` lists as URL changes without a redirect stay ignored, as in TPI-20.

**Stale translation group members (#157)**
- **TPI-45** Given the translation group of an English category lists a French term ID that no longer exists, and the group of an English page lists a French post ID that no longer exists, when `plan` runs, then it lists both entries and writes nothing. When `run` completes, then it exits 0, both French translations are created, each group holds the new ID and not the old one, and the summary counts them as created. `apply` does the same.

**SEO values in `verify`**
- **TPI-46** [seo] Given the TranslatePress render prints a `<title>` or meta description in the source language, and the dictionary holds its translation as TPI-42 matches it, when `verify` runs, then the expected value is that translation: a Polylang page printing it is no difference, and one printing the source value is a difference.

## Fixtures
None. No content transformation changes.

## Edge cases
| Input | Expected |
|---|---|
| An `other` row for a word that is also the pagination word (`page`) and no post with that slug | Stored for TPI-13 as before; no slug changes. |
| An `other` row whose original matches a post of an untranslated post type | Ignored. |
| A `post` row for one language and an `other` row for another | Each language uses its own row. |
| A group member that exists but is in the trash | Not stale: the existing rules apply. |
| A group whose only other member is stale | Treated as having no translation in that language. |

## Non-goals
- Loading TranslatePress add-ons in the TranslatePress context.
- Repairing translation groups outside the languages and objects in the run's scope.
- Changing how `run` stores an SEO value that had a variable (open question 1).

## Open questions
1. **Variables in imported SEO titles.** A source title `Journal %page% | Shop` whose page-1 rendering is in the dictionary is stored as a literal translation without `%page%`, so page 2 onwards shares page 1's title. This is what TPI-08 asks for. Keep it, or leave such values to the SEO plugin in the source language? Recommendation: keep it (a translated title is worth more than a page number) and close #155 as a duplicate of #154.
   Answer (owner, 2026-12-14): keep it. TPI-08 stands as written and no criterion is added.
2. **`other` rows for terms.** TPI-41 limits `other` to posts and pages, which is all the report shows. Should a term with no `term` row also take an `other` row? Recommendation: no, until a site shows it is needed.
   Answer (owner, 2026-12-14): no. Terms take only `term` rows, as TPI-41 says. Superseded for issue #272: a live site stored category slug translations under `other`, so a term now also takes an `other` row when no `term` row matches.
