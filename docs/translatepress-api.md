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

## Content translations (dictionary tables)

| Fact | Where (3.4.2) |
|---|---|
| One table per translation language: `{prefix}trp_dictionary_<default>_<lang>`, both locales lowercased (e.g. `wp_trp_dictionary_en_us_fr_fr`). The name passes through the filter `trp_table_name_dictionary`. | `includes/queries/class-query.php:1629-1639` |
| Columns: `id`, `original` (longtext), `translated` (longtext), `status` (int, default 0), `block_type` (int), `original_id` (bigint, references `{prefix}trp_original_strings`) | `includes/queries/class-query.php:246-265`, `:1285-1287` |
| Rows are keyed by **rendered text nodes** (the text TranslatePress saw in the page HTML), not by post | `includes/class-translation-render.php` (`translate_page()`, below) |
| `status`: `0` not translated, `1` machine translated, `2` human reviewed, `3` similar translated | `includes/queries/class-query.php:34-38` |
| TranslatePress's own lookup, `get_existing_translations()`, returns every row whose `status` is not 0, so statuses 1, 2 and 3 are all shown on the site | `includes/queries/class-query.php:94-158` (`:105`) |

## Theme and plugin strings (gettext tables)

Not imported (spec Non-goals); listed so the import can tell them apart from dictionary tables.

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
| `type` values: `post`, `term`, `taxonomy`, `post-type-base`, `other` (words such as `page` for pagination) | `includes/class-translation-render.php:1093` |
| `trp_slug_translations` columns read: `original_id`, `translated`, `language` (a locale), `status` | `includes/import-export/class-import-export-exporter.php:447-472` |
| `original` and `translated` are stored lowercased and URL-encoded: `strtolower( urlencode( urldecode( … ) ) )` | `includes/import-export/class-import-export-writer.php:705`, `:730` |

## Rendering

| Fact | Where (3.4.2) |
|---|---|
| `TRP_Translation_Render::translate_page( $output )` translates a rendered HTML string for the current TranslatePress language, the way the front end does. It returns the input unchanged when the filter `trp_stop_translating_page` returns true. | `includes/class-translation-render.php:558-561` |
