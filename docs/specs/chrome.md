# Block-theme chrome and string translation (CHROME)

Status: implemented

Owner approval: 2026-12-17. The owner approved the spec text in the task, including all recommendations under "Open questions". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

Delta over free Polylang: free Polylang translates posts, pages and terms, but it does not translate template parts, navigation menus, synced patterns, theme or plugin strings, or archive headings kept in block templates. Its language switcher block links to translated pages, but its labels come from Polylang and cannot be changed per language. This module adds a per-language string dictionary that `wp cfpll tp-import export-strings` can load (issue #184), applies it to rendered front-end chrome in non-default languages only, rewrites links inside translated chrome to the translated posts or terms, adds a server-rendered language switcher block and shortcode whose labels can come from the same dictionary, and shows a read-only audit of missing strings per language (issue #188). It does not translate post content, titles or excerpts: Polylang already does that. It does not rebuild Polylang's string API, its translation groups or its hreflang output.

## Polylang hooks and functions used

| Hook or function | Why |
|---|---|
| `pll_languages_list( [ 'fields' => '' ] )` | Languages, their slugs and locales: match exported `<locale>.php` files to Polylang languages and list labels in the switcher. |
| `pll_default_language()` | The default language: no dictionary is applied there. |
| `pll_current_language()` | The current front-end language: only its dictionary is used. |
| `pll_get_post()` | Map a link to a source post or attachment to its translation (CHROME-05). |
| `pll_get_term()` | Map a link to a source term to its translation (CHROME-05). |
| `pll_the_languages( [ 'raw' => true ] )` | The switcher items: URL, slug, name, locale, current language (CHROME-08). |

WordPress core: `gettext` filter for theme and plugin PHP strings, `pre_render_block` and `render_block` for block output, `register_block_type()` for the server-rendered `cfpll/language-switcher` block, `add_shortcode()` for `[cfpll_language_switcher]`, `wp_kses()` for allowed link markup, `is_admin()`, `wp_doing_ajax()`, `wp_doing_cron()`, `is_feed()`, `REST_REQUEST`, `get_option()`/`update_option()`/`delete_option()`, and WP-CLI commands.

## Settings

| Key | Type | Default | What |
|---|---|---|---|
| `cfpll_settings[modules][chrome]` | bool | `false` | The module switch. |

No other setting. The module is off by default and sets `overlaps_pro()` to true: Polylang Pro has its own string translation and template-part features, so the module switches off with a notice when `POLYLANG_PRO` is defined.

## Data stored

One option `cfpll_chrome`, not autoloaded:

```php
array(
    'updated'   => '2026-12-17T10:00:00Z',
    'languages' => array(
        'fr' => array( 'The Journal' => 'Le Journal', /* original => translation */ ),
    ),
)
```

Keys are Polylang language slugs. Values are plain strings, one dictionary per language. Uninstall deletes the option. No meta, transient or table is written.

## Commands

All commands run only from WP-CLI. They write only the option above.

- `wp cfpll chrome import --dir=<path> [--language=<slug>] [--merge]`: reads `<locale>.php` files written by `wp cfpll tp-import export-strings` from `<path>`. A file is used only when its base name is the WordPress locale of a Polylang language. Without `--merge`, that language's stored dictionary is replaced. With `--merge`, keys in the file replace existing keys and keys absent from the file stay. `--language` limits the import to one language.
- `wp cfpll chrome status [--format=table|json]`: prints, per language, the number of loaded strings and the last import time.
- `wp cfpll chrome audit [--language=<slug>]`: prints the originals that are present in at least one stored language and have no translation in the named language (or in each language), in insertion order or sorted; escaped for terminal output.
- `wp cfpll chrome clear [--language=<slug>]`: removes one language's dictionary, or all dictionaries without `--language`, and prints the number of removed strings.

## Acceptance criteria

Fixtures: languages `en` (default) and `fr`, directory URLs. `fr` has the dictionary written in `tests/fixtures/chrome/`. Unless a criterion says otherwise, the current request is a front-end request for `fr`.

- **CHROME-01** [security] Given a directory with `<locale>.php` files, when `wp cfpll chrome import --dir=<path>` runs, then every file whose name is the locale of a Polylang language must return an array whose values are strings. Every such file is validated before anything is written. Given one file is missing, unreadable, returns something that is not an array, or holds a non-string value, then the command exits 1, prints which file failed, and writes nothing. Files whose names are not a known language locale are ignored and listed. Control: a directory with valid `fr_FR.php` writes the `fr` dictionary.
- **CHROME-02** Given the `fr` and `ne` languages and exported files for both, when `import --dir=<path>` runs without `--merge`, then each language's dictionary equals its file, `status` prints both counts, and the option holds no entry for a language whose file is absent (any old entry for that language is kept). With `--merge`, existing keys not in the file stay and keys in the file replace them. With `--language=fr`, `ne` is unchanged. Given `audit --language=fr`, then it prints each original present in another language and absent in `fr`, and not any original that `fr` has; `audit` with no language prints the same per language. Given `clear --language=fr`, then only `fr` is removed; `clear` with no language removes all entries and deletes the option when no language remains. Control: `import` prints one count per imported language and exits 0.
- **CHROME-03** [coexistence] Given `cfpll_settings[modules]` has no `chrome` key, or `chrome` is false, then the module registers no hook, block or shortcode, and front-end, admin, REST, feed and AJAX output is byte-identical to the site without Companion. Given `POLYLANG_PRO` defined, then the module switches off with a notice even if its switch is on. Given the module on, `wp cfpll tp-import export-strings` output and TPI-39 hold as written, and Polylang's own language switcher block output is unchanged.
- **CHROME-04** Given the module on, a front-end `fr` request, and the `fr` dictionary `The Journal` → `Le Journal` and `About us` → `À propos`, when a template part, archive template or synced pattern renders an `<h1>The Journal</h1>` and a navigation label `About us`, then the output holds `Le Journal` and `À propos` and the surrounding markup is byte-identical. Given the same request in `en`, then the output is unchanged. Given an admin, REST, feed or AJAX request in `fr`, then the output is unchanged. Given `The Journal` also appears inside `core/post-content` or `core/post-title` on a translated post, then it is not changed by this module (Polylang's translated title or content stays). A dictionary entry whose translation is also a key is applied at most once per render. Control: the rendered blocks in `fr` contain the translated text.
- **CHROME-05** Given the module on and an `fr` dictionary whose translation for a navigation or chrome string contains `<a href="<the source post's permalink>">Our story</a>`, when the block renders in `fr` and the source post has a published `fr` translation, then the link points to the `fr` translation's permalink. The same applies to a source term link using `pll_get_term()`. A link to an object with no `fr` translation, a link to another host, or a URL that is not a post or term link stays unchanged. A query string and fragment on a mapped link are kept. Control: a link to an already-`fr` post is unchanged.
- **CHROME-06** [security] Given a dictionary translation that holds `<script>alert(1)</script>`, an element with an `onmouseover` attribute, or `"><img src=x onerror=alert(1)>`, when it is applied to a rendered block or printed as a switcher label, then the output contains no `<script>`, no `on*` attribute and no unescaped tag from the translation. Only `<a href>` markup is allowed inside a translation; its `href` must be an `http`, `https` or site-relative URL. Text outside that allowed link markup is escaped. Control: a plain translation with `&`, `<` or `'` prints as escaped text and reads back unchanged. All strings are translatable.
- **CHROME-07** Given the `fr` dictionary `Search` → `Rechercher`, when a theme or plugin calls `__( 'Search', 'theme' )` on an `fr` front-end request, then it gets `Rechercher`; on an `en` request, or in the admin, it gets the original or the other translation. When another filter has already changed the original to a different translation, the dictionary does not replace that result. Control: the same call on `fr` without the dictionary returns the original.
- **CHROME-08** Given the module on, when a template renders `[cfpll_language_switcher]` or the `cfpll/language-switcher` block, then it prints one `<nav class="cfpll-language-switcher">` with one link per language from `pll_the_languages( [ 'raw' => true ] )`. Each link has `hreflang` and `lang` set to the language locale, the current language's item has `aria-current="true"`, and its label is the `fr` dictionary entry `language-switcher:<slug>` when present, otherwise the language name from Polylang. All attribute and text values are escaped. The shortcode and block render the same list. Control: with the dictionary entry `language-switcher:fr` → `Français`, the French item's visible text is `Français`.
- **CHROME-09** [performance] Given the module on, an `en` (default-language) front-end request adds no database query and no HTTP request from the module, and does not read `cfpll_chrome`. An admin, REST, feed or AJAX request adds no hook work from the module. Given an `fr` front-end request with a stored dictionary, the module reads `cfpll_chrome` at most once per request and makes no query per string; `cfpll_chrome` is not autoloaded. Control: CHROME-04 prints translated text on that `fr` request.
- **CHROME-10** Given an administrator with `manage_options` opens the Chrome tab of Languages → Companion, then the tab shows, per language, the number of loaded strings and up to 100 missing originals from the audit (the union of originals in all stored languages minus that language's keys), followed by the total missing count when more than 100 exist. No string is linked or written, and all output is escaped. Given no strings are loaded, it says `No chrome strings loaded.` and no missing list. Control: the audit lists the same first missing strings as `wp cfpll chrome audit --language=<slug>`. Given the module is off, the tab still opens and says the module is off (CORE-11).

## Fixtures

Golden cases in `tests/fixtures/chrome/`, each `<case>.input.html` (rendered block HTML) with `<case>.dictionary.json` (original → `fr` translation) and `<case>.expected.html`:

| Case | What it pins |
|---|---|
| `template-part` | H1 and navigation labels in a template part are translated; tags, block comments and attributes stay byte-identical. |
| `links` | A translation with `<a href>` to a source post and term maps both to their `fr` translations; a link to an untranslated post stays. |
| `escaping` | A translation with `<script>`, an `on*` attribute and an allowed `<a href>` keeps only the safe link and escaped text (CHROME-06). |
| `chain` | Dictionary keys `A` → `B` and `B` → `C` applied to `A` produce `B` once, not `C`. |
| `outside-content` | The same original inside `core/post-content` or `core/post-title` is unchanged (CHROME-04). |

## Edge cases

| Input | Expected |
|---|---|
| Dictionary file for a locale with no Polylang language | Ignored and listed; nothing written for it. |
| Dictionary file whose locale matches two languages | The import uses the language whose locale matches; if more than one, none is imported and the command says so. |
| `cfpll_chrome` holds a non-array or a language value that is not an array | Treated as no dictionary; the module does no translation for it and the admin tab says no strings are loaded. |
| A translation is an empty string | Stored as empty; rendering keeps the original rather than removing text. |
| A block renders inside `core/post-content` or `core/post-title` | Not changed; nested blocks stay unchanged. |
| A translated string contains printf placeholders such as `%s` | Stored and printed as plain text, with no placeholder replacement. |
| JSON option written by an older or hand-edited value | Values are cast to strings only when scalars; invalid entries are dropped. |
| A page served by a caching plugin | The module caches nothing itself; a cached page keeps whatever the plugin cached, as before. |
| WP-CLI `verify`/rendering in a child process | The module does not translate in WP-CLI or cron requests. |

## Non-goals

- Translating post content, titles, excerpts, comments, widgets or WooCommerce strings that Polylang or another plugin already translates.
- Translating admin screens, REST responses, feeds, XML sitemaps or emails.
- A translation editor UI, translation memory, machine translation or automatic string extraction from theme code.
- Changing Polylang's own `pll__()`, `pll_register_string()` or language switcher behaviour, or printing a second hreflang set.
- Per-string meta rows, a custom database table, or a public REST endpoint for strings.
- Translating the same page into the default language through a dictionary; the default language keeps the site's source chrome.

## Open questions (answer before approval)

1. **One module for #184 and #188.** Draft combines both issues into one module `chrome`, because both need the same dictionary, front-end block filter, link rewriting and audit. Recommendation: keep one module. Should the block-theme specifics (switcher block, template parts) be part of v1 or a later spec?
   Answer (owner, 2026-12-17): keep one module; the switcher block and template-part behaviour stay in v1.
2. **Which blocks are translated.** Draft translates rendered blocks outside `core/post-content` and `core/post-title` for non-default languages. Should the filter also skip other blocks, or only allow a named list (template-part, navigation, synced pattern, heading, paragraph, button)? Recommendation: all rendered blocks outside post content and post title.
   Answer (owner, 2026-12-17): all rendered blocks outside post content and post title, the recommendation.
3. **Switcher form.** Draft provides both a server-rendered `cfpll/language-switcher` block and `[cfpll_language_switcher]` shortcode, sharing one renderer and no JavaScript. Is a block needed in v1, or is the shortcode enough? Recommendation: both, server-rendered only.
   Answer (owner, 2026-12-17): both, server-rendered only, the recommendation.
4. **Where the dictionary lives.** Draft stores one non-autoloaded option `cfpll_chrome` with all languages, read at most once per non-default request. Should stored dictionaries be per-language options instead, or a file loaded from a configured directory? Recommendation: one option; the directory is only an import source.
   Answer (owner, 2026-12-17): one option; the directory is only an import source, the recommendation.
5. **Link rewriting scope.** Draft maps links whose `href` is the permalink/term link of a source object with a translation, on the same host, and keeps query and fragment. Should relative links and links inside ordinary post content also be rewritten? Recommendation: no; only inside translated chrome.
   Answer (owner, 2026-12-17): no; only inside translated chrome, the recommendation.
6. **Admin audit size.** Draft shows at most 100 missing originals per language on the settings tab, with the full list from `wp cfpll chrome audit`. Is a cap acceptable, and is the module settings tab the right place? Recommendation: yes.
   Answer (owner, 2026-12-17): yes, the recommendation.
