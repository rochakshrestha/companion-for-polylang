# TranslatePress import (TPI)

Status: implemented
Owner approval: 2026-12-10. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answers to the open questions are under "Open questions". The owner also approved the changes made while pinning TranslatePress 3.4.2, Rank Math 1.0.284 and Yoast SEO 29.0 (2026-12-12); they are under "Owner decisions (2026-12-12)". The owner approved the Fixtures rows `nbsp-trailing`, `classic`, `multibyte` and `typographic-quotes` on 2026-12-13.

<!-- Drafted from a completed migration on a live site: 7 languages, 49 posts and pages, 343
translations, categories and tags. 358 of 376 translated and English URLs rendered identically
before and after (status, <html lang>, title, description, H1, hreflang). The other 18 are explained
under "Edge cases". Open questions at the end must be answered before approval. -->

Delta over free Polylang: free Polylang has no importer from another multilingual plugin. Its `wp-importer` integration only keeps languages on a WordPress XML import. Moving a site from TranslatePress means rebuilding every translation by hand and losing the translated URLs, titles and descriptions that search engines index. This module reads TranslatePress's data (it is left untouched) and creates real Polylang translations for posts, pages, categories and tags, with TranslatePress's translated slugs, SEO titles and descriptions. It adds 301s for the few addresses Polylang cannot keep, and a `verify` command that compares the rendered pages before and after. It uses Polylang's own translation groups, languages and hreflang. Shared and translated slugs come from the SLUG module. Nothing Polylang or SLUG already does is rebuilt.

## How TranslatePress stores translations (pinned: TranslatePress 3.4.2, free)
Every table, column, option and function the import reads is pinned, with file paths and line numbers, in `docs/translatepress-api.md`. TranslatePress internals are touched only in `src/Compat/TranslatePress/Adapter.php`. TranslatePress is GPL, so reading its source is allowed. Its add-ons are out of scope: their code is not read. The slug tables are the one piece of add-on data the import uses, read as data when they exist (owner decision 2026-12-12).

In short:
- `trp_settings` holds the default language, the translation languages and each language's URL slug, which may differ from the locale (`ja_JP` → `jp`).
- Content translations are in one dictionary table per language, `{prefix}trp_dictionary_<default>_<lang>`, keyed by **rendered text nodes**, not by post. A row's `status` is 0 (none), 1 (machine), 2 (human) or 3 (similar); TranslatePress shows every status but 0.
- Translated slugs are in `{prefix}trp_slug_originals` and `{prefix}trp_slug_translations`, lowercased and URL-encoded. Only TranslatePress's SEO Pack add-on creates and writes these tables; free TranslatePress only reads them. A site that never had the add-on has none.
- `TRP_Translation_Render::translate_page( $html )` translates a rendered HTML string for the current TranslatePress language, the way the front end does.

Because the dictionary is keyed by rendered text, a value is translated by rendering it the way the front end does and passing that HTML through `translate_page()`:
- titles go through `wptexturize()` before escaping;
- `post_content` goes through `the_content` filters;
- ACF textareas get their `new_lines` formatting.

Matching the raw database value against the dictionary misses every string that has a curly quote, a dash or an entity in it.

**TranslatePress context.** A WP-CLI command of this module starts a child process: `WP_CLI::runcommand( …, [ 'launch' => true ] )` with `--require=<module>/tp-context.php`. That file filters `option_active_plugins` for the child process only, swapping Polylang and Companion for TranslatePress. The child process does the extraction and returns JSON. The site keeps running Polylang throughout, and TranslatePress never needs to be active. The require file is plain PHP that does nothing outside WP-CLI.

## Polylang hooks and functions used
| Hook or function | Why |
|---|---|
| `pll_languages_list`, `pll_default_language` | Map TranslatePress locales and URL slugs to Polylang languages. |
| `pll_set_post_language`, `pll_save_post_translations`, `pll_get_post_translations`, `pll_get_post`, `pll_is_translated_post_type` | Create and link post translations; map parents. |
| `pll_set_term_language`, `pll_save_term_translations`, `pll_get_term_translations`, `pll_get_term`, `pll_get_term_language`, `pll_is_translated_taxonomy` | Create and link term translations; reuse terms Polylang created on its own. |
| `pll_get_post_language`, `pll_current_language` | Scope the runtime filters to non-default languages and imported objects. |
| `PLL()->options` (read only): `sync`, `force_lang`, `hide_default`, `redirect_lang` | Preflight checks (see TPI-03, TPI-14). Never written. |
| `pll_rel_hreflang_attributes` | Optional region variants and `x-default` (TPI-17). |
| SLUG module: `cfpll_settings[slug][bases]`, `[x_default]`, `[share_slugs]` (SLUG-01..15) | Translated bases, `x-default`, shared slugs. |
| WordPress `parse_request` (priority 1) | Legacy and pagination 301s (TPI-12, TPI-13). |
| WordPress `pre_get_document_title`; Rank Math `rank_math/frontend/description`, `rank_math/opengraph/facebook/og_title`, `…/og_description`, `rank_math/opengraph/twitter/twitter_title`, `…/twitter_description`; Yoast `wpseo_title`, `wpseo_metadesc`, `wpseo_opengraph_title`, `wpseo_opengraph_desc`, `wpseo_twitter_title`, `wpseo_twitter_description` | Literal SEO output (TPI-10). Not Polylang, so pinned under "Third-party code used" below, the way `compat-seo.md` pins Rank Math. |

## Third-party code used
Not Polylang, so not in `docs/polylang-api.md`. Read from the free plugins: Rank Math 1.0.284 (`seo-by-rank-math`) and Yoast SEO 29.0 (`wordpress-seo`), the versions `compat-seo.md` pins. Each filter is used only for posts with `_cfpll_tpi_run`, while `literal_seo` is on (TPI-10).

| Filter | Plugin | Where | Why |
|---|---|---|---|
| `pre_get_document_title`, at a priority after 15 | WordPress; Rank Math and Yoast both return their title on it at priority 15 | Rank Math `includes/frontend/class-head.php:69`; Yoast `src/integrations/front-end-integration.php:259` | `<title>`. Rank Math applies "Capitalize titles" (`Str::mb_ucwords()`) **after** its own `rank_math/frontend/title` filter (`includes/frontend/paper/class-paper.php:156`, `:167-169`), so that filter cannot keep a title literal; only a later `pre_get_document_title` callback can. |
| `rank_math/frontend/description` | Rank Math | `includes/frontend/paper/class-paper.php:193` | Meta description. Rank Math only strips tags and escapes after it (`:200-201`). |
| `rank_math/opengraph/facebook/og_title`, `…/og_description` | Rank Math | `includes/opengraph/class-opengraph.php:181` (`opengraph/{network}/{property}`, `:` → `_`), called from `includes/opengraph/class-facebook.php:186`, `:201` | `og:title`, `og:description`. The title is already capitalized when the filter runs (`class-opengraph.php:85-92`), so the filter can replace it. |
| `rank_math/opengraph/twitter/twitter_title`, `…/twitter_description` | Rank Math | the same `class-opengraph.php:181`, called from `includes/opengraph/class-twitter.php:177`, `:184` | `twitter:title`, `twitter:description`. |
| `wpseo_title`, `wpseo_metadesc` | Yoast | `src/presenters/title-presenter.php:75`, `src/presenters/meta-description-presenter.php:59` | `<title>` in Yoast's head output and the meta description. |
| `wpseo_opengraph_title`, `wpseo_opengraph_desc`, `wpseo_twitter_title`, `wpseo_twitter_description` | Yoast | `src/presenters/open-graph/title-presenter.php:41`, `src/presenters/open-graph/description-presenter.php:41`, `src/presenters/twitter/title-presenter.php:32`, `src/presenters/twitter/description-presenter.php:32` | Social titles and descriptions. |

## Settings
Under `cfpll_settings[tpi]`, on the module's tab. The module itself is off by default.

| Key | Type | Default | What |
|---|---|---|---|
| `literal_seo` | bool | `true` | Print imported SEO titles and descriptions exactly as stored (TPI-10). |
| `legacy_redirects` | bool | `true` | 301 old TranslatePress addresses that could not be kept (TPI-12, TPI-13). |
| `hreflang_regions` | bool | `false` | Add TranslatePress's region variants to hreflang (TPI-17). |

## Data stored
| Key | Kind | What |
|---|---|---|
| `_cfpll_tpi_run` | post meta, term meta | ID of the import run that created the object. Used for re-runs and `undo`. |
| `_cfpll_tpi_legacy_slug` | post meta | The TranslatePress slug a translation could not keep (TPI-12). |
| `cfpll_tpi_pagination` | option, autoload, < 1 KB | Language slug → TranslatePress's word for `page` (TPI-13). |
| `cfpll_tpi_runs` | option, not autoloaded | Per run: ID, time, counts, the arguments used. |

Uninstall removes all four. TranslatePress's tables and options are never written, renamed or dropped.

## Commands
WP-CLI only. All write commands take `--dry-run`, which runs the same steps but writes nothing, and print a summary table.

`wp cfpll tp-import plan|run|undo|verify|readiness [--post_type=<types>] [--ids=<ids>] [--status=publish,private,future] [--overwrite-edited] [--dry-run]`

Issue fixes: `readiness` prints a read-only cutover checklist and status (issue #261); `verify` accepts `--compare-text` to compare visible body text, `--jobs=<n|auto>` to run a bounded pool of child renders (default auto: detected CPUs capped at 4) and `--cache-renders[=<dir>]` with `--cache-ttl=<seconds>` (default 900) to reuse a private persistent render cache keyed by the site state, content, terms, metadata, TranslatePress strings and import state (issues #253, #260, #270); expired cache files are pruned and a symlink or foreign-owned cache directory is refused; persistent forked Polylang render workers are enabled by default when `--jobs` is above 1 and the pcntl extension is available (disable with `--no-workers`; otherwise the bounded child pool is used); `run`/`apply` accept `--skip-cache-purge` to suspend known cache plugins' per-object purges and purge once at the end (issue #254). Term slug lookup also checks `other` rows and renamed source-slug aliases, a rerun updates existing term slugs, and internal helpers are no longer exposed as WP-CLI subcommands (issues #271, #272).

## Acceptance criteria
Fixtures: free Polylang with languages en (default, no prefix), fr and ne, directory URLs. TranslatePress 3.4.2 (free) installed but inactive, with `trp_settings` for en_US, fr_FR and ne_NP, and a URL slug `fr` and `ne`. Dictionary, gettext and slug tables are seeded per test. The SLUG module is on with `share_slugs` on unless a criterion says otherwise.

**Preflight**
- **TPI-01** Given seeded TranslatePress data, when `wp cfpll tp-import plan` runs, then it prints:
  - each TranslatePress language with its locale, its URL slug and the matching Polylang language;
  - the number of posts per post type to translate;
  - the number of slug translations per type, or, when the slug tables do not exist (no SEO Pack add-on was used), that there are none and every translation keeps the source's slug, listed as a URL change;
  - every blocking problem from TPI-02 and TPI-03.

  It exits 0, and no row in `wp_posts`, `wp_postmeta`, `wp_terms`, `wp_termmeta` or `wp_options` changes.
- **TPI-02** Given TranslatePress has `ne_NP` with URL slug `ne`, and Polylang has no `ne_NP` language or has it under another slug, when `run` is called, then it exits 1. The message names the language and the exact name, locale and slug to create in Polylang, and nothing is written. Every translated URL depends on the slug matching.
- **TPI-03** Given Polylang's `sync` option contains `post_meta`, when `run` is called, then it exits 1 and nothing is written. Polylang would copy each translated custom field back to every language. The message names the option. `--no-meta` runs without translating custom fields.

**Posts and pages**
- **TPI-04** Given an English page "About us" (parent "Company", menu order 3) with a French translation in the dictionary for its title, when `run` completes, then a French page exists in the same Polylang translation group as "About us", with:
  - the translated title;
  - the source's post type, status, author, menu order, `post_date`, `post_modified` and page template;
  - as parent, the French translation of "Company" when it exists;
  - the source's categories and tags, mapped to their French terms by TPI-11.
- **TPI-05** Given content whose text nodes are partly in the dictionary, when `run` completes, then every text node with a translation of status 1, 2 or 3 (every status but 0, as TranslatePress itself shows them) is translated in `post_content` and `post_excerpt`, untranslated nodes stay English, and block comments, attributes and markup are byte-identical to the source. Covered by the Fixtures table.
- **TPI-06** Given the dictionary key `We’re knitters` (curly apostrophe, as TranslatePress stored the rendered text) and the post title `We're knitters`, when `run` completes, then the French title is the dictionary translation. A translation that keeps typographic quotes (German `„…“`) is stored unchanged.
- **TPI-07** Given ACF is active and a post has a textarea field (`new_lines` = `br`) and a WYSIWYG field with dictionary translations, when `run` completes, then the French post holds the translated values in ACF's stored format, without `<br>` or `<p>` added. All other custom fields are copied from the source unchanged, except `_edit_lock`, `_edit_last`, `_wp_old_slug`, `_pll_*`, `_cfpll_*` and cache keys.
- **TPI-08** [seo] Given Rank Math with title template `%title% %sep% %sitename%` and the dictionary holding the whole rendered English title `Our story » Shop` as `Notre histoire » Boutique`, when `run` completes, then the French post's `rank_math_title` is `Notre histoire » Boutique` as a literal, and `rank_math_description` comes from the rendered meta description in the same way. With Yoast, the same applies to `_yoast_wpseo_title` and `_yoast_wpseo_metadesc`.
- **TPI-09** Given a source post with no French translation for a field, when `run` completes, then that field holds the English value. The translation is still created, and the `run` summary counts the misses per post and language.
- **TPI-10** [seo] Given `literal_seo` on, Rank Math's "Capitalize titles" on, and an imported French post with `rank_math_title` `Notre laine 5% mérinos | Boutique` and description `Droits de 5% et TVA de 13%`, then `<title>`, `og:title` and `twitter:title` print the title exactly, and the meta description prints `Droits de 5% et TVA de 13%`, not capitalized and with no text dropped as a Rank Math variable. A value containing a variable (`%title%`) is left to Rank Math. English pages and posts without `_cfpll_tpi_run` are unchanged.

**Terms**
- **TPI-11** Given the English category `raw-materials` with TranslatePress term slug `matieres-premieres` for fr and a dictionary name, when `run` completes, then a French category with that slug and name is in the category's translation group. Its parent is the French parent. Its description and its SEO title/description term meta (Rank Math `rank_math_title`/`rank_math_description`, Yoast `_yoast_wpseo_title`/`_yoast_wpseo_metadesc`/`wpseo_title`/`wpseo_desc`) are translated when TranslatePress has a translation, else copied from the source; other term meta stays copied (issues #248, #249). Given a term Polylang already created on its own (`raw-materials-fr`, language fr), it is reused and renamed, not duplicated. Given no TranslatePress slug and `share_slugs` off, the French term gets `raw-materials-fr`, and `plan` lists it as a URL change.

**Slugs and URLs**
- **TPI-12** [seo] Given a French translation whose TranslatePress slug, URL-encoded, is longer than 200 bytes (WordPress's `post_name` limit), when `run` completes, then:
  - the French post gets the source's slug and `_cfpll_tpi_legacy_slug` holds the old one;
  - a request for the old address answers 301 to the post's permalink;
  - the old address never shows the post whose slug equals WordPress's 200-byte cut of it. WordPress cuts the requested slug too, so the check runs on `parse_request`, before the query.

  A request whose last path segment is 200 encoded bytes or fewer adds no database query.
- **TPI-13** [seo] Given TranslatePress's `other` slug `page` translated as `pagina` for fr and stored in `cfpll_tpi_pagination`, when `/fr/blog/pagina/2/?x=1` is requested, then it answers 301 to `/fr/blog/page/2/?x=1`. `/fr/pagina-x/` and English URLs are untouched. The check adds no database query.
- **TPI-14** [seo] Given the static front page has a French translation, when `run` completes, then `/fr/` answers 200 with it. Given Polylang's `redirect_lang` is off, `plan` reports it as blocking: with it off, Polylang serves the French front page at `/fr/<slug>/` while TranslatePress served `/fr/`. The module never changes Polylang options.
- **TPI-15** Given TranslatePress `taxonomy` and `post-type-base` slug translations, and the SLUG module on, when `run` completes, then they are written to `cfpll_settings[slug][bases]` (`taxonomy:category` → `fr` → `categorie`), existing entries are kept, and rewrite rules are flushed once. With SLUG off, `plan` lists them as URL changes.
- **TPI-16** Given a translation whose TranslatePress slug equals the slug of a post of the same type in another language, when `run` completes with `share_slugs` on, then both keep the slug (SLUG-12). With `share_slugs` off, WordPress makes it unique, `_cfpll_tpi_legacy_slug` holds the old slug and TPI-12's redirect applies.
- **TPI-17** [seo] Given `hreflang_regions` on, SLUG's `x_default` set to `default_language`, and a page translated into fr and ne, then the one hreflang set (through `pll_rel_hreflang_attributes`) holds `en`, `en-US`, `fr`, `fr-FR`, `ne`, `ne-NP` and `x-default` → the English URL, on every page. That is TranslatePress's set. `x-default` comes from SLUG; this module adds only the region variants. With the setting off, the set is unchanged. `plan` recommends both settings when TranslatePress printed region variants.

**Re-runs, undo, verify**
- **TPI-18** Given a completed run, when `run` runs again, then no post or term is created, and imported translations are updated in place. A translation whose `post_modified` is later than its import (edited since) is skipped and listed, unless `--overwrite-edited` is passed.
- **TPI-19** Given a completed run, and a French translation that existed before it, when `undo` runs, then every post and term with `_cfpll_tpi_run` is deleted and removed from its translation group. The pre-existing French translation, the English sources and TranslatePress's data are unchanged.
- **TPI-20** [seo] Given a completed run, when `verify` runs, then for each translated URL it renders:
  - the TranslatePress version, in the TranslatePress context;
  - the Polylang version, in-process.

  It compares status, `<html lang>`, `<title>`, meta description, the first H1, canonical and the hreflang set, and prints one line per difference. It exits 0 only when there are none, ignoring differences that `plan` already listed as URL changes, including planned overlong-slug 301s (issue #251). The in-process renderer records redirect targets before WP-CLI's `wp_redirect` guard runs (issues #250, #251). With `--compare-text` it also compares normalized visible body text so untranslated page chrome cannot pass silently (issue #260); expected term-archive title/H1 wording and empty-archive hreflang differences are classified apart and not counted (issues #255, #266).

**Safety, coexistence, cost**
- **TPI-21** [security] Given a front-end, admin, REST or admin-ajax request, then the module registers no route, action or form that starts an import. Given a direct HTTP request for `tp-context.php` or any file of the module, then it ends without output or side effects. Control: the same file run through WP-CLI swaps the plugins.
- **TPI-22** [coexistence] Given TranslatePress is active in the same request as Polylang, when any write command runs, then it exits 1 and nothing is written. Given a completed run, then every `trp_*` table and `trp_settings` is byte-identical to before the run (checksum).
- **TPI-23** [coexistence] Given the module off, then it registers no hooks and the site behaves as without it, even with imported content present. Given `POLYLANG_PRO` defined, the import still runs. Shared slugs and translated bases are unavailable because SLUG switches off, so `plan` lists those URLs as changes.
- **TPI-24** [performance] Given the module on, then a request for an English page, or for a translated page that is not imported, adds no database query and loads no TranslatePress code. The autoloaded option `cfpll_tpi_pagination` stays under 1 KB.

## Fixtures
Under `tests/fixtures/tp-import/`, each `<case>.input.html` (source `post_content`) with a `<case>.dictionary.json` (original → French), and `<case>.expected.html`:

| Case | What it pins |
|---|---|
| `paragraphs` | Plain paragraphs, one untranslated. |
| `texturized` | Apostrophes, dashes, `&amp;`, non-breaking spaces matched through `wptexturize`. |
| `blocks` | Block comments with JSON attributes, headings, buttons, image `alt` stay byte-identical except the translated text. |
| `inline-markup` | `<strong>`, `<a href>` inside a sentence: TranslatePress's node grouping is kept. |
| `untranslated` | No dictionary entries: output equals input. |
| `nbsp-trailing` | A text node ending in a non-breaking space (`&nbsp;`) matches its dictionary row; the space is kept. |
| `classic` | Content without block markup: each paragraph is translated, and none of the `<p>` or `<br />` that `wpautop` adds at render is written back. |
| `multibyte` | Japanese and Devanagari translations are written byte for byte; the markup around them is byte-identical. |
| `typographic-quotes` | A translation using „…“ and « … » quotes is stored unchanged (TPI-06). |

## Edge cases
| Input | Expected |
|---|---|
| A translated page body that is mostly English on the TranslatePress site (rewritten after machine translation was turned off) | Imported as it is; the miss count shows it. Not "fixed". |
| A child page whose parent has no translation yet | Created with parent 0, then given its parent on the next pass. `run` makes two passes, so one run is enough. |
| A page using a block-theme template, run from WP-CLI | Keeps the template. `wp_update_post()` rejects templates it can't see from WP-CLI ("Invalid page template"), so the meta is set directly. |
| Two TranslatePress slugs that become equal once cut to 200 bytes | Both get unique slugs and the longer one goes through TPI-12; neither URL shows the wrong post. |
| A translated title displayed with straight quotes on the TranslatePress site (TranslatePress prints stored text raw) | Stored as translated. WordPress then curls the quotes on display (`'` → `’`, `-` → `–`). This is an accepted difference: same words, no SEO effect. `verify` reports it as typography only. |
| Polylang terms left from an earlier Polylang install with another slug (`ja` instead of `jp`) | `plan` reports it as a TPI-02 mismatch; nothing is renamed. |
| A slug translation with status 0 | Ignored; the English slug is used. |
| Category URLs with no base (Rank Math "Strip category base") | Unchanged: the same setting applies under Polylang. |
| Sitemaps | Rank Math's or Yoast's sitemaps list the Polylang translations; `verify` compares the URL count with the TranslatePress sitemaps. |

## Non-goals
- Navigation menus, template parts, synced patterns, widgets and theme or plugin strings. Free Polylang can't translate the first three as objects. TranslatePress's gettext and dictionary entries for page chrome need a separate string-translation feature (Phase 2), specified on its own.
- WooCommerce products and attributes.
- TranslatePress Business add-ons: automatic user-language detection and redirect, translator accounts, browse as role, DeepL and other machine translation, translated sitemaps beyond what the SEO plugin produces.
- Importing into Polylang Pro's own slug or string features.
- Moving back from Polylang to TranslatePress (its data stays, so it can simply be reactivated), and deleting TranslatePress's tables.
- An admin screen. v1 is WP-CLI only, because a full import runs for minutes.
- Multisite network-wide runs (run per site).

## Open questions (answer before approval)
Whoever works on this spec records each answer here, under its question, as `Answer (owner, YYYY-MM-DD): …`, changes the criteria the answer affects in the same PR, and ticks the matching box in the PR description. The owner approves only once every question has an answer.

1. **Creating languages.** `PLL()->model->add_language()` is listed in `docs/polylang-api.md` as test and dev only. Should `run --create-languages` create the missing Polylang languages from `trp_settings` (an inventory change), or should the user create them (current TPI-02)?
   Answer (owner, 2026-12-10): The user creates them. TPI-02 stays as written: `run` stops, writes nothing and prints the exact name, locale and slug to create. `add_language()` stays test and dev only, so no inventory change.
2. **TranslatePress context.** Is the child process with `--require` swapping `option_active_plugins` acceptable? The alternative is reimplementing TranslatePress's text-node matching, which this migration showed is easy to get subtly wrong (texturize order, entity handling, ACF line breaks).
   Answer (owner, 2026-12-10): Yes, use the child process. TPI-04 to TPI-09, TPI-20 and TPI-21 stay as written; TranslatePress's own `translate_page()` does the matching.
3. **Shared slugs.** Should TPI-16 require SLUG-12 and SLUG-13 to be implemented first? On the reference site, 4 of 7 languages kept the English slug for some posts, so without shared slugs those URLs change and depend on 301s.
   Answer (2026-12-10, a fact rather than a choice): SLUG-12 and SLUG-13 are already implemented (#54 and #55, merged 2026-12-10), so the order question is settled. TPI-11 and TPI-16 rely on them as written.
4. **Literal SEO output (TPI-10).** It changes how Rank Math and Yoast print values. Does it belong in this module or in COMPAT?
   Answer (owner, 2026-12-10): In this module. TPI-10 stays here, limited to posts with `_cfpll_tpi_run` and controlled by `literal_seo`. `compat-seo.md` adds no SEO feature of its own, so it does not belong there. The Rank Math and Yoast filters are pinned in this spec, not in COMPAT.
5. **Roadmap.** Is this Phase 2 next to XLIFF import, or before 1.0 as a way for TranslatePress users to switch?
   Answer (owner, 2026-12-10): After 1.0, in Phase 2. `docs/ROADMAP.md` lists it there.

## Owner decisions (2026-12-12)
Made while pinning TranslatePress 3.4.2, Rank Math 1.0.284 and Yoast SEO 29.0 for the spec-change PR.

1. **Slug tables come from an add-on.** `trp_slug_originals` and `trp_slug_translations` are created and written only by TranslatePress's SEO Pack add-on; free 3.4.2 just reads them in its export code. Answer (owner, 2026-12-12): read them as data when they exist, without reading the add-on's code; pin their columns from free 3.4.2's own reading code. Without them, every translation keeps the source's slug and `plan` lists the URL changes (TPI-01). TPI-11 to TPI-16 stay as written for sites that have the tables.
2. **Rank Math's Twitter filter names.** The draft named them `rank_math/opengraph/twitter/title` and `…/description`; Rank Math 1.0.284 applies `rank_math/opengraph/twitter/twitter_title` and `…/twitter_description`. Answer (owner, 2026-12-12): use the names Rank Math applies. The hooks table and "Third-party code used" are corrected.
3. **Dictionary status 3.** TranslatePress 3.4.2 has a fourth status, 3 (similar translated), and shows every status but 0. Answer (owner, 2026-12-12): import what the TranslatePress site showed, statuses 1, 2 and 3. TPI-05 is changed to match.

## Before the tests PR (spec-change PR, protected paths)
- [x] `docs/translatepress-api.md`: pin TranslatePress 3.4.2 (free) and move the table under "How TranslatePress stores translations" into it, with file paths and line numbers.
- [x] This spec: add a "Third-party code used" table pinning the Rank Math and Yoast filters TPI-10 uses (plugin versions, file paths and line numbers), as `compat-seo.md` does. They are not Polylang, so they stay out of `docs/polylang-api.md`. Question 1 was answered no, so `add_language()` stays test and dev only.
