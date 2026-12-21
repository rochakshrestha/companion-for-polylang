# TranslatePress data inventory

Pinned version: **TranslatePress 3.4.2** (`translatepress-multilingual`, the free plugin on wordpress.org). Built by reading that plugin's source, which is GPL. **No add-on code was read.** Used only by the TranslatePress import (`docs/specs/tp-import.md`). TranslatePress internals are touched only in `src/Compat/TranslatePress/Adapter.php`.

Re-run this inventory when the pinned version changes. Before relying on a table, column, option or function of TranslatePress, check that it is listed here; if it is not, add it (with file path and version) in a spec-change PR first.

The import only **reads** what is listed here. It never writes, renames or drops a TranslatePress table or option (TPI-22).

## Settings

| Fact | Where (3.4.2) |
|---|---|
| Option `trp_settings` (an array), registered with `register_setting( 'trp_settings', 'trp_settings' )` | `includes/class-settings.php:203`, read at `:248` and `:401` |
| `default-language`: a locale, `en_US` when unset | `includes/class-settings.php:223-224` |
| `translation-languages`: locales in their display order; the default language is put first when missing | `includes/class-settings.php:226-237` |
| `url-slugs`: locale → URL slug. Defaults to the language's ISO code; a set value goes through `sanitize_title( strtolower() )`, so it can differ from the locale (e.g. `ja_JP` → `jp`) | `includes/class-settings.php:304-312` |
| `add-subdirectory-to-default-language`: whether the default language also has a URL prefix | `includes/class-settings.php:257-258` |
| Option `trp_advanced_settings`: array with `translateable_content` holding `option` (`exclude` or `include`) and `paths` (newline-separated source-language path patterns, supporting a trailing `/*` wildcard). When active, excluded paths are not translated, print no hreflang, and their translated language URLs 301 to the default-language source path | `includes/advanced-settings/do-not-translate-certain-paths.php:141-152`, `:280-345`, `:460-494` |

## Content translations (dictionary tables)

| Fact | Where (3.4.2) |
|---|---|
| One table per translation language: `{prefix}trp_dictionary_<default>_<lang>`, both locales lowercased (e.g. `wp_trp_dictionary_en_us_fr_fr`). The name passes through the filter `trp_table_name_dictionary`. | `includes/queries/class-query.php:1629-1639` |
| Columns: `id`, `original` (longtext), `translated` (longtext), `status` (int, default 0), `block_type` (int), `original_id` (bigint, references `{prefix}trp_original_strings`) | `includes/queries/class-query.php:246-265`, `:1285-1287` |
| Rows are keyed by **rendered text nodes** (the text TranslatePress saw in the page HTML), not by post | `includes/class-translation-render.php` (`translate_page()`, below) |
| `status`: `0` not translated, `1` machine translated, `2` human reviewed, `3` similar translated | `includes/queries/class-query.php:34-38` |
| TranslatePress's own lookup, `get_existing_translations()`, returns every row whose `status` is not 0, so statuses 1, 2 and 3 are all shown on the site | `includes/queries/class-query.php:94-158` (`:105`) |

## Theme and plugin strings (gettext tables)

Not imported (spec Non-goals). `plan` counts their translated rows, and `export-strings` writes them out, as page chrome (tp-import-bundle.md, TPI-36 and TPI-39); `Adapter::gettext_rows()` reads rows whose `status` is not 0 and whose `translated` is not empty. `Adapter::dictionary_rows()` reads the dictionary rows of statuses 1, 2 and 3 for the same count. `verify` reads only rows relevant to a comparison through `Adapter::dictionary_exact()`, `Adapter::dictionary_containing()` and `Adapter::gettext_exact()`, so memory stays proportional to matching rows on large dictionary tables.

| Fact | Where (3.4.2) |
|---|---|
| One table per language: `{prefix}trp_gettext_<lang>` (lowercased locale), filter `trp_table_name_gettext`. Columns include `original`, `translated`, `domain`, `status`, `original_id` | `includes/queries/class-query.php:1641-1646`, `includes/queries/class-gettext-table-creation.php:41-53` |
| Shared tables use the same prefix: `{prefix}trp_gettext_original_strings`, `…_original_meta`, `…_locale_dedup_map` and `…_originals_dedup_map`. TranslatePress's own per-language listing skips these four, and so must the import | `includes/queries/class-query.php:1303-1304`, `:1783-1799` |

## Slug translations

The tables below are **created and written by TranslatePress's SEO Pack add-on** (class `TRP_Slug_Query`, which free 3.4.2 does not contain). Free 3.4.2 only reads them, in its export code, and checks for them with `class_exists( 'TRP_Slug_Query' )`. The import reads them as data when they exist and never needs the add-on's code (owner decision 2026-12-12, `tp-import.md`). Without them, there are no slug translations to import.

| Fact | Where (3.4.2, free code reading the add-on's tables) |
|---|---|
| Both tables must exist: `{prefix}trp_slug_originals` and `{prefix}trp_slug_translations` | `includes/import-export/class-import-export-writer.php:58-61` |
| `trp_slug_originals` columns read: `id`, `original`, `type`. An empty `type` is treated as `other` | `includes/import-export/class-import-export-exporter.php:427-445` |
| `type` values: `post`, `term`, `taxonomy`, `post-type-base`, `other` (words such as `page` for pagination; on a live site with the add-on it also held page path segments and term slug rows, `tp-import-field-fixes.md`, TPI-40, issue #272) | `includes/class-translation-render.php:1093` |
| `trp_slug_translations` columns read: `original_id`, `translated`, `language` (a locale), `status` | `includes/import-export/class-import-export-exporter.php:447-472` |
| `original` and `translated` are stored lowercased and URL-encoded: `strtolower( urlencode( urldecode( … ) ) )` | `includes/import-export/class-import-export-writer.php:705`, `:730` |

## Rendering

| Fact | Where (3.4.2) |
|---|---|
| `TRP_Translation_Render::translate_page( $output )` translates a rendered HTML string for the current TranslatePress language, the way the front end does. It returns the input unchanged when the filter `trp_stop_translating_page` returns true. | `includes/class-translation-render.php:558-561` |
| `trp_translate( $content, $language = null, $prevent_over_translation = true )`: TranslatePress's helper for third parties. It sets `$TRP_LANGUAGE` to `$language` (a locale), runs `translate_page()`, and restores the language. With `$prevent_over_translation` false the result is not wrapped. The import calls it with `false` for each piece of content it translates. | `includes/functions.php:923-943` |
| `translate_page()` adds every string it sees without a translation to the dictionary, through `process_strings()`, unless the filter `trp_allow_string_saving` returns false. The import returns false on that filter and also runs in a database transaction it rolls back, so TranslatePress's tables stay byte-identical (TPI-22). | `includes/class-translation-render.php:2069`, `:2293-2297` |

## Front end in a WP-CLI process

`verify` (TPI-20) renders a translated URL in the TranslatePress context with WP-CLI's `--url`, which sets the request URI the way a front-end request would.

| Fact | Where (3.4.2) |
|---|---|
| Class `TRP_Translate_Press`: defined only when TranslatePress is loaded. The import treats `class_exists( 'TRP_Translate_Press', false )` in a Polylang process as "TranslatePress is active next to Polylang" (TPI-22). | `class-translate-press.php:12` |
| The language of a request comes from its URL: `TRP_Language_Switcher` sets `$TRP_LANGUAGE` from `get_lang_from_url_string()` in its constructor | `includes/class-language-switcher.php:28-35`, `:49-67`; `includes/class-url-converter.php:867` |
| TranslatePress starts its output buffer on `init` at priority 0, so in a WP-CLI process it also wraps the command's own output. The TranslatePress context therefore writes its results to a file, never to standard output. The buffer's callback is `translate_page()` for a translation language and `render_default_language()` for the default one. | `class-translate-press.php:465`; `includes/class-translation-render.php:38-57` |
| `<html lang>` and the hreflang links come from TranslatePress's URL converter: the `language_attributes` filter and `wp_head` | `class-translate-press.php:518-519` |
