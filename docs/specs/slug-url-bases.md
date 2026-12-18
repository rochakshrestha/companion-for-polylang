# Translated archive, author, search and feed bases (SLUG-19 to SLUG-28)

Status: implemented

Owner approval: 2026-12-18. The owner approved the spec text in the task ("approce and do whatis best for future").

<!-- An amendment to docs/specs/slug.md (SLUG-01 to SLUG-11), which is implemented. It adds a
separate file so the existing post-type, taxonomy and shared-slug specs keep their status while
these special WordPress URL bases go through their own spec, tests and code PRs. -->

Delta over free Polylang: free Polylang adds the language prefix to URLs but leaves WordPress's
special archive bases in the source language: author archives use `author`, search uses `search`,
date archives use the permalink structure's date prefix, and feeds use `feed`. `docs/specs/slug.md`
translates post-type and taxonomy bases; this amendment adds per-language bases for WordPress's
special URLs under `cfpll_settings[slug][bases]`: `author` (`/fr/auteur/jean/`), `search`
(`/fr/recherche/word/`), `archive` (the date archive prefix before the year/month/day structure,
`/fr/archives/2024/03/`) and `feed` (`/fr/flux/`). It uses the same rewrite-rule, canonical-301,
foreign-base-404, language-switcher, hreflang, canonical and x-default behavior as SLUG-01 to
SLUG-11. It does not translate post-type or taxonomy bases (SLUG owns those), the year, month or day
numbers, or any query string.

## Polylang hooks and functions used

Every entry is in `docs/polylang-api.md`; this spec adds no new Polylang function.

| Hook or function | Why |
|---|---|
| `pll_rewrite_rules`, `<type>_rewrite_rules`, `pll_modify_rewrite_rule` | Add one rule set per language with the special base already prefixed, and keep Polylang from prefixing those rules again (the existing SLUG rules machinery). |
| `pll_get_archive_url`, `pll_translation_url` | Give the language switcher and hreflang the URL of an author, date or search archive in another language. |
| `pll_check_canonical_url` | 301 a registered-base URL to the translated one and never redirect a translated URL back to the registered base. |
| `pll_post_type_link`, `pll_term_link`, `pll_current_language`, `pll_default_language`, `pll_languages_list` | Keep the existing SLUG behavior unchanged while special bases choose their language. |
| WordPress `author_link`, `search_link`, `year_link`, `month_link`, `day_link`, `feed_link`, `post_type_archive_link`, `pre_redirect_guess_404_permalink`, rewrite filters and canonical redirect hooks | Produce and resolve the special URLs in each language; the implementation chooses the smallest set that makes the criteria hold, as long as every link goes through WordPress's own filters. |

## Settings

Stored under the existing `cfpll_settings[slug][bases]` (`HasSettings`, same tab as SLUG-01):

| Key form | Value | Example |
|---|---|---|
| `author` | language slug → base, or absent for WordPress's `author` | `fr` → `auteur` |
| `search` | language slug → base, or absent for WordPress's `search` | `fr` → `recherche` |
| `archive` | language slug → base, or absent for no date-archive prefix | `fr` → `archives` |
| `feed` | language slug → base, or absent for WordPress's `feed` | `fr` → `flux` |

All four keys take the same per-language map as `post_type:<name>` and `taxonomy:<name>` in SLUG-01.
An empty value removes the entry and uses WordPress's registered base (or no archive prefix). The
existing `x_default` and `share_slugs` settings are unchanged.

## Data stored

Only `cfpll_settings[slug]`; rewrite rules live in WordPress's own `rewrite_rules` option and are
regenerated once on a save that changes any base (SLUG-08, SLUG-11).

## Acceptance criteria

Fixtures: languages en (default), fr and ne; Polylang directory URL mode (`force_lang` 1); SLUG on;
permalinks `/%postname%/`; a published post `Hello` by author `jean` (`user_nicename` `jean`); a
category with slug `wool` and a post in it; and a date archive for the post's `2024-03-02` date. The
settings under test are `author` fr `auteur`, `search` fr `recherche`, `archive` fr `archives`, and
`feed` fr `flux`; ne has no special bases set. "Translated base" means the base in that language's
`bases` entry; when absent, the WordPress/Polylang registered base is used.

- **SLUG-19** [seo] Given the fixtures, then:
  - `get_author_posts_url( jean )` in French context is `/fr/auteur/jean/`; in English it is
    `/author/jean/`; in Nepali it is `/ne/author/jean/`;
  - `get_search_link( 'wool' )` in French context is `/fr/recherche/wool/`; in English
    `/search/wool/`;
  - `get_year_link( 2024 )`, `get_month_link( 2024, 3 )` and `get_day_link( 2024, 3, 2 )` in
    French context are `/fr/archives/2024/`, `/fr/archives/2024/03/` and
    `/fr/archives/2024/03/02/`; in English and Nepali they have no `archives` segment;
  - the main feed link in French context is `/fr/flux/`, and a category feed link is
    `/fr/flux/wool/` (or the feed URL shape WordPress emits for that object with the `flux`
    segment in place of `feed`); English uses `/feed/` and the registered feed shape.
- **SLUG-20** [seo] Given the same settings, when `/fr/auteur/jean/`, `/fr/recherche/wool/`,
  `/fr/archives/2024/03/` and `/fr/flux/` are requested, then each answers 200 with the matching
  author archive, search results, date archive and feed. The registered-base addresses
  `/fr/author/jean/`, `/fr/search/wool/`, `/fr/2024/03/` and `/fr/feed/` answer 301 to the
  translated addresses; a base set for another language (`/en/auteur/jean/`) answers 404. With
  `hide_default` on, the default language's unprefixed addresses use its own bases or registered
  bases, and the 200/301/404 rules hold for them too.
- **SLUG-21** [seo] Given a French author archive, date archive and search results page, then the
  language switcher and hreflang URLs for that page use each language's own base and stay
  reciprocal; a page's canonical link equals its translated archive URL where WordPress or Polylang
  prints one, and a request for a translated URL never redirects back to its registered-base URL.
  Feed responses are unchanged apart from the base segment.
- **SLUG-22** [security] Given the SLUG tab is saved, then each special base is stored as
  `sanitize_title()` of the input; an empty value removes the entry; a base equal to another base
  of the same language (including a post-type, taxonomy or another special base), to a registered
  post-type, taxonomy, author, search or feed base of another type, to a WordPress reserved term
  (`SLUG-07`), or to the slug of a published page in that language is rejected with an admin notice
  and not stored; keys for unknown types or special bases are dropped; the existing post-type and
  taxonomy base sanitization of SLUG-07 is unchanged. Control: the settings of SLUG-19 are stored
  and take effect.
- **SLUG-23** [performance] Given a save that changes a special base, then rewrite rules are
  rebuilt exactly once after the save; a save that changes nothing and every front-end or admin
  request rebuild nothing and write no option. On a front-end request with SLUG on, the module adds
  no database query of its own.
- **SLUG-24** [coexistence] The module remains off by default and `overlaps_pro()` true. With SLUG
  off, or while `POLYLANG_PRO` is defined, author, search, date and feed URLs are identical to a site
  without Companion. With SLUG on, existing SLUG-01 to SLUG-18 URLs, links, redirects and shared-slug
  behavior are unchanged when special bases are also set. In Polylang URL modes other than directory
  the module changes no special URL and its tab says only directory mode is supported, as SLUG-09.
  Switching the module off or deactivating the plugin rebuilds rewrite rules once, as SLUG-11, so
  translated special URLs stop resolving and registered-base URLs answer 200 again.
- **SLUG-25** [seo] Given a special base is set for one language and not another, then `ne` keeps
  WordPress's registered base for author/search/feed and has no `archives` prefix for date archives;
  the English default language is unaffected. A translated base with a slash, space or accent is
  sanitized and stored as one segment, and a base of `feed`, `author`, `search`, `page` or another
  reserved term is rejected as in SLUG-22.
- **SLUG-26** [seo] Given the author base is translated, then the author archive's page 2
  (`/fr/auteur/jean/page/2/`), its feed and its oEmbed/embed URLs resolve under the same base, and
  the author link WordPress prints in post metadata and REST responses uses the translated base in
  French context.
- **SLUG-27** [seo] Given the date archive base is translated, then year, month and day archives,
  pagination (`/fr/archives/2024/03/page/2/`) and feeds under the date archive use the translated
  prefix; with no `archive` base set, date archives keep WordPress's normal date structure
  (`/fr/2024/03/`). Date archives do not use the `year`, `monthnum` or `day` query vars as a base.
- **SLUG-28** [coexistence] Given the module is off, or a taxonomy/post type is untranslated, then
  special-base settings are ignored for that type and no rewrite rule or link changes. Given the
  existing SLUG-08 single-flush rule also runs when only a special base changes, the number of
  flushes across a save that changes both a post-type base and a special base is one.

## Fixtures

None. The tests use the existing SLUG fixture site (languages, post, category, author and date
archive) and assert URLs, status codes, redirects and rewrite-rule behavior.

## Edge cases

| Input | Expected |
|---|---|
| A base equal to its own registered WordPress base (`author`, `search`, `feed`) | Treated as empty and not stored; URLs are unchanged. |
| An `archive` base set to an empty string or removed | Date archives use WordPress's normal date structure; any old `/archives/…` URL answers 404 as a foreign base, not a loop. |
| A base contains `/`, spaces or accents (`catégorie/archive`) | Stored as `sanitize_title()` (`categorie-archive`). |
| A post/page/term slug equals a special base in the same language | The base keeps resolving; the object is still reachable through its normal URL and the tab lists the conflict as SLUG-07 does. |
| A language has no special base set | Uses WordPress's registered base (`author`, `search`, `feed`) or no date prefix. |
| `hide_default` on with default language on `/` | Default language's unprefixed special URLs use the default language's own base or registered base, and `/fr/...` uses French. |
| A search with no query or an empty author archive | WordPress's normal behavior for that archive; no fatal and no extra rewrite rules. |
| Polylang URL mode subdomain, domain or language-from-content | Special bases are not applied and the tab says directory mode only (SLUG-09). |

## Non-goals

- Translating year, month or day numbers, query vars, search terms or author nicenames.
- Changing the date permalink structure or adding a `date` segment when no `archive` base is set.
- Changing post-type, taxonomy, post-type archive, term or shared-slug bases (SLUG-01 to SLUG-18).
- Subdomain, domain or language-from-content URL modes in this version.
- Translating feeds' XML content, feed item links' format beyond the base segment, or admin/AJAX
  search URLs.
- Yoast SEO's or Rank Math's special archive URLs beyond what their existing SLUG integrations
  already cover; no new SEO plugin integration is added here.
