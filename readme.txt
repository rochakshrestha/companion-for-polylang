=== Companion for Polylang ===
Contributors: rochak
Tags: polylang, multilingual, translation, slugs, duplicate
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Essential extras for free Polylang: translated slugs, content duplication, field sync and better media handling.

== Description ==

Companion for Polylang is a free add-on for the free Polylang plugin. Each feature is a module you can switch on or off; with every module off, your site behaves exactly as it does without Companion.

**This plugin is not affiliated with or endorsed by WP SYNTEX, the makers of Polylang.** For official premium support and advanced features, see [Polylang Pro](https://polylang.pro/). Official documentation: [polylang.pro/documentation](https://polylang.pro/documentation/).

There are fourteen modules, each with its own switch under Languages > Companion. The multilingual health check and the translation status report are on from the start, because they only read your site. The other twelve stay off until you switch them on:

* **Content duplication.** When you click Polylang's "+" to add a translation, the new post opens with the original's title, content and excerpt. Images, galleries, synced patterns and links to your own posts point to their translations where those exist. Works in the block and the classic editor.
* **Improved media.** Edits to an image's title, alt text, caption or description carry over to its translations that still have the old value. Optionally, new uploads get a translation in every language, and a bulk action creates the missing ones for existing media. Needs Polylang's media translation turned on.
* **Basic synchronization.** Choose single custom fields to keep the same across translations, such as a price, a phone number or opening hours, for every translated post type or just one, and from every language or just one. Polylang's own "Custom fields" sync copies all of them or none; this lets you pick. Hidden fields like `_price` work too. The Sync tab shows what syncs and from where. SEO titles, descriptions, focus keywords and canonical URLs from Yoast SEO and Rank Math can't be synced, so each translation keeps its own.
* **Translated URL slugs.** Give each translated post type and taxonomy its own base in every language, so French products live under `/fr/produits/` next to `/en/products/`. Links, the language switcher, hreflang, canonical links and WordPress sitemaps use the translated URLs, and old URLs redirect to the new ones. Works with Polylang's directory URL mode (`/fr/`). You can also choose what the hreflang `x-default` points to. Optionally, translations can keep the same slug, such as `/en/contact/` and `/fr/contact/` (see the FAQ).
* **Multilingual health check.** Adds two tests to Tools > Site Health. They fetch a small sample of your pages as a visitor would, and report in plain words, with the URL, when a page has more than one set of hreflang links, when a translation does not link back, when a link leads nowhere, when the canonical link or page language contradicts the page's language, or when a page redirects, for example to its version in another language, or returns an error. The sample includes a page that shares its slug with its translation, where there is one. The Companion page shows the same result, with a "Check now" button, and Languages > SEO audit turns it into an overall readiness banner, five check cards, per-language cards, a URL table and a configuration summary. It only reads your pages and never changes them.
* **Bulk translations.** Adds "Create missing translations" to the bulk actions of every translated post list. For each selected post, it creates a draft translation in every language the post is missing, filled with the original's title, content and excerpt the same way content duplication does, and linked to the original. Up to 100 posts per action. It never publishes anything and never translates text.
* **Translation status.** Adds a "Translation status" screen under Languages. A table shows, for each translated post type and language, how many posts still have no translation. Open a number to see those posts, each with Polylang's own link to add the translation. It only reads your content and changes nothing.
* **ACF fields and blocks.** For sites using Advanced Custom Fields or Secure Custom Fields. When Polylang copies or syncs custom fields to a translation, the fields keep working there: their field references come along, and image, file, gallery, post, page and term fields point to the translated items where those exist. Repeater and flexible content rows are included. When content duplication or bulk translations fill a new translation, the same goes for the IDs inside ACF blocks and inside Query Loop, Latest Posts and Page List blocks. It only adjusts what Polylang already copies and never copies a field Polylang would not. When Polylang syncs custom fields, a change to an ACF text field is written to every translation, replacing its text. If your translations have their own text, choose "Keep each translation's own text" on the module's tab. Text then reaches a translation only where it has none yet, while images, files, related posts and new rows keep syncing. In a repeater or flexible content field that contains text, the rows a translation already has stay as they are, so reordering or deleting rows, or changing an image inside an existing row, has to be done on each translation too. This covers ACF fields at any depth, such as a repeater inside a group, and the fields of inactive field groups or of groups whose location rules no longer match the post. Clone fields shown as a group are included. Options pages have the same values in every language by default. If an options page holds text to translate, choose "Separate values for each language" on the module's tab: the values you save while a language is selected in the admin bar then belong to that language, the page says so, and a language you have not saved yet shows the default language's values. Switching back keeps the separate values for later.
* **Navigation links in duplicated content.** When content duplication or bulk translations fill a new translation, navigation links and submenus in its content point to the translated page, post or category where one exists. A link whose address you typed yourself, or whose page has no translation yet, is left as it is.
* **TranslatePress import.** For sites moving from TranslatePress to Polylang. The WP-CLI command `wp cfpll tp-import` turns TranslatePress's translations of posts, pages, categories and tags into real Polylang translations. They keep TranslatePress's translated slugs, SEO titles and descriptions. `plan` shows what will happen and what must change first, and writes nothing. `run` imports, and can be run again; translations you edited since are left alone. `undo` deletes what an import created, and `verify` renders every translated page as TranslatePress and as Polylang serve it and lists each difference. Addresses Polylang can't keep, such as slugs longer than WordPress allows or TranslatePress's translated word for "page", answer with a permanent redirect. TranslatePress can stay inactive throughout, and its data is never changed. On hosts without WP-CLI, `export` writes everything an import would write to a bundle file on a copy of the site that has WP-CLI, and `apply` writes it on production. `plan` also counts the menu, footer and theme strings the import leaves out, and `export-strings` writes them as PHP files.
* **TranslatePress bundle.** Adds Tools > Apply TranslatePress bundle, for hosts without WP-CLI. It applies a bundle written by `wp cfpll tp-import export`, in batches you can continue after a timeout, and can undo the import. Turn it on for the move and off again afterwards. It needs the TranslatePress import module.
* **Block theme chrome.** Translates the texts of your theme and blocks (template parts, menus, synced patterns, archive headings and theme strings) with a dictionary per language, loaded from the PHP files written by `wp cfpll tp-import export-strings` or managed with `wp cfpll chrome import/status/audit/clear`. It maps links inside translated chrome to translated posts and terms, leaves the site name and tagline alone, adds a server-rendered language switcher block and shortcode, and shows a read-only missing-string audit on its tab. It does not touch post content or titles.
* **Translation exchange (XLIFF).** Adds Tools > Translation exchange: download the title, content, excerpt and chosen custom fields of one language as an XLIFF 1.2 file for a translator, and import the file back into the existing translations. It creates no posts, leaves slugs, status, languages and dates alone, and stores nothing. It stays off while Polylang Pro is active.
* **Machine translation.** Adds an explicit post-list bulk action that creates draft translations with Google Cloud Translation or Gemini using the site's own API key, plus an automatic setting (on by default once the module and key are configured) that creates missing drafts and refreshes auto-created translations when a post is saved. It translates only the title, content and excerpt, never overwrites translations created by hand or by the bulk action or translations edited by hand, keeps the key out of autoloaded options, and stays off while Polylang Pro is active.

== TranslatePress migration ==

Follow the checklist in Languages > Companion > TranslatePress import, or run `wp cfpll tp-import readiness --baseline=baseline.json` for a read-only summary before cutover.

1. Take a fresh snapshot immediately before cutover: `wp cfpll tp-import snapshot --file=baseline.json --base=https://production.example --taxonomies`.
2. Run the import on the copy, then `wp cfpll tp-import verify --baseline=baseline.json --content-only --compare-text`. Content differences block cutover; only Expected non-goals and Planned URL changes are acceptable. The Visible text summary separates page-chrome-only differences from main-content differences, and unconfigured chrome is listed under Expected non-goals with a warning.
3. Spot-check translated category and tag archives: titles, headings and empty-archive hreflang.
4. Configure page chrome and the language switcher before cutover: enable the Block theme chrome module, export and import chrome strings for every non-default language (`wp cfpll tp-import export-strings --dir=<path>`, then `wp cfpll chrome import --dir=<path>`), add the `cfpll/language-switcher` block or `[cfpll_language_switcher]` shortcode to the header, and re-run `verify --compare-text` until no page-chrome-only differences remain.
5. In a browser, check every language: header, footer and menus, the language switcher, and form submission and validation (for example Fluent Forms).
6. Check caching and noindex: staging noindex is off, the production cache is clean, and one final purge ran. `run` or `apply` accepts `--skip-cache-purge` to suspend known cache plugins' per-object purges and purge once at the end.
7. Rehearse a backup and restore, and run `wp cfpll tp-import undo` on a copy before touching production.
8. Confirm the production database cutover method with your hosting or operations owner, review open migration issues, then run `wp cfpll tp-import readiness --baseline=baseline.json`.

The import carries translated term descriptions and term SEO titles/descriptions, supports `--jobs=<n|auto>` concurrent rendering (default auto, capped at 4; persistent `--workers` on by default, disable with `--no-workers`), a private `--cache-renders` cache and same-origin `--http-render` baseline checks in `verify`, and prints a compact misses summary (also available with `--misses-summary=<file>`). Open migration issues: https://github.com/rochakshrestha/companion-for-polylang/issues?q=is%3Aissue+is%3Aopen+TPI

== Installation ==

1. Install and activate the free Polylang plugin.
2. Upload and activate Companion for Polylang.
3. Open Languages > Companion to switch modules on.

== Frequently Asked Questions ==

= Does it work without Polylang? =
No. It shows a notice and does nothing until free Polylang is active.

= Does it work with Polylang Pro? =
Modules that overlap with Polylang Pro stay off while Polylang Pro is active, and a notice tells you which ones.

= Does it work with AI translation add-ons? =
Companion does not translate anything itself, and it is built to leave an add-on's work alone where it can:

* Content duplication fills only the new, empty translation that opens from Polylang's "+" link. It never changes an existing post. It keeps a title, content or excerpt that another plugin already supplied through `default_title`, `default_content` or `default_excerpt` at a priority below 10.
* Basic synchronization never changes a post's title, content, excerpt, status, slug, author or language. It only adds the custom fields you chose to Polylang's `pll_copy_post_metas` filter, at priority 10, so an add-on that filters it later has the last word. A custom field with a sync rule is copied on purpose, over a translated value.
* Improved media changes a media field only where it still equals the previous value of the original.

For add-on authors: the action `cfpll_after_duplicate( $source_id, $target_id, $lang )` fires once a new translation was filled, and the filter `cfpll_duplicate_field( $value, $field, $source_id, $target_id, $lang )` changes the text copied into the title, content or excerpt before the editor opens (return an empty string to leave a field empty). Both run only while content duplication is on. While Bulk translations is on, whether or not content duplication is, it passes the text it copies through the same `cfpll_duplicate_field` filter and fires the action `cfpll_after_bulk_translation( $source_id, $target_id, $lang )` once for each translation it created.

= Can translations share the same slug? =
Yes, with "Shared slugs" in the Translated URL slugs tab. A page and its translation can then both be called `contact`, at `/en/contact/` and `/fr/contact/`. Good to know:

* It needs Polylang's directory URL mode (`/fr/`), like the rest of the module.
* It applies to posts, pages and terms saved from then on. Slugs that were already made unique, such as `contact-2`, are not renamed.
* Posts, pages and other non-hierarchical post types can share slugs, but not media. Other hierarchical post types keep WordPress's usual `-2`.
* Two posts in the same language still get different slugs.
* Switching it off renames nothing, so a page or post that shares its slug with a translation may then open in only one of the languages until you give it a slug of its own.

= What happens when I switch a module off? =
It stops working from that moment. What it already did stays: a translation it filled keeps its content, and a synced field keeps its value. With Translated URL slugs off, links and URLs go back to Polylang's, and translated URLs stop working. Deleting the plugin removes Companion's own settings and data and leaves your content alone.

= Does the health check slow down my site? =
No. It does not run when visitors load your pages. It runs when you open Tools > Site Health or click "Check now", and in WordPress's weekly Site Health check. Each run fetches a small sample of your pages.

= Is it affiliated with Polylang? =
No. It is an independent plugin. Polylang is a product of WP SYNTEX.

= Does Companion send data to external services? =
Only the optional Machine translation module, and only when you save an API key and choose Google Cloud Translation or Gemini, then run its "Create machine translations" bulk action or save a post while automatic translation is on (on by default; turn it off on the Machine translation tab). The plugin has no telemetry, analytics or usage tracking. See "External services" and "Privacy" below.

== External services ==

Companion for Polylang does not send data to the plugin author or to any analytics service. The only requests to external services are:

* **Google Cloud Translation.** Used only when you select Google Cloud Translation in the optional Machine translation module and run its "Create machine translations" bulk action or save a post with automatic translation on. The request goes to `https://translation.googleapis.com/language/translate/v2` and sends the API key you saved, the source and target language codes, and the selected or saved posts' non-empty title, content and excerpt fields. Google returns the translated text. Google bills your project directly; Companion does not track usage or costs. Create or manage an API key at https://console.cloud.google.com/apis/credentials and check usage and quotas at https://console.cloud.google.com/apis/dashboard. Terms of service: https://cloud.google.com/terms. Privacy notice: https://cloud.google.com/terms/cloud-privacy-notice
* **Gemini.** Used only when you select Gemini in the optional Machine translation module and run its "Create machine translations" bulk action or save a post with automatic translation on. The request goes to `https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent` and sends the API key you saved, the source and target language codes, and the selected or saved posts' non-empty title, content and excerpt fields in a prompt. Google returns the translated text. Google bills your project directly; Companion does not track usage or costs. Get a Gemini API key at https://aistudio.google.com/apikey and check API usage at https://console.cloud.google.com/apis/dashboard. Terms of service: https://ai.google.dev/gemini-api/terms. Privacy policy: https://policies.google.com/privacy
* **Your own site.** The multilingual health check (Tools > Site Health, its REST route and the SEO audit screen) fetches a sample of pages from your own site to check hreflang, canonicals and page languages. The TranslatePress `snapshot` command fetches URLs from your site home or the `--base` host you provide. Those requests go to the site you configured, not to a third party.

== Privacy ==

Companion for Polylang does not create accounts, collect personal data, send telemetry, or load tracking scripts or external assets. Your site content remains in your WordPress database. The optional machine translation action and automatic save translation send only the selected or saved posts' title, content and excerpt to the provider you choose, as described above. Plugin settings and data are stored in WordPress options and are removed when you uninstall the plugin; the machine translation API key is stored in the non-autoloaded `cfpll_secrets` option and can be removed from the Machine translation tab without running a translation.

== Development ==

Source code, issue tracker and development documentation: https://github.com/rochakshrestha/companion-for-polylang

The distributed zip contains readable PHP source and needs no build step. Development tools (Composer, PHPCS, PHPStan, PHPUnit and Playwright) are described in `AGENTS.md` and `docs/PLAN.md` in the repository and are not included in the plugin zip.

== Screenshots ==

1. The Companion page: one switch per module, search and category filters, and the result of the multilingual check.
2. A new French translation opened with Polylang's "+", already filled with the English title and content.
3. Translated URL slugs: a base for categories and tags in each language, the hreflang x-default choice and shared slugs.
4. Basic synchronization: single custom fields kept the same across translations, and a summary of what syncs.
5. Machine translation settings: provider links, billing note and the Gemini model dropdown.
6. Multilingual SEO audit: readiness summary, check cards, language cards and the URL table.
7. Translation exchange (XLIFF): export and import forms.

== Changelog ==

= 1.6.1 =
* Fixed: SEO audit results now persist reliably after running the audit, including a fallback for sites where transients are cleared early, and a clear notice if results cannot be saved.
* Improved: SEO audit page has plain-language guidance, hover help, a read-only badge and a clearer status key.
* Improved: SEO audit URL table shows status in a compact column and moves issues to a full-width row beneath each affected URL.
* Improved: Companion settings page keeps the disclaimer at the bottom, leads with a short plugin tagline at the top, and the Save Changes bar scrolls with the page.
* Improved: Module settings tabs appear only for enabled modules; settings for a switched-off module remain reachable from its Settings link on the Modules tab.
* Fixed: TranslatePress import copies translated term descriptions and translated term SEO titles/descriptions (Rank Math and Yoast), falls back to the source when no translation exists, and plans shared-slug term URL changes for every language including predicted URLs before the first run.
* Fixed: `verify` no longer reports planned overlong-slug 301s as status differences, groups staging noindex canonical/robots noise behind a summary (`--verbose` lists each URL), and classifies expected term-archive title, label and empty-term hreflang differences; term-archive wording matching is case-insensitive and handles archive label/suffix and translated names without hiding unrelated title changes. `verify --baseline` keeps only term-archive wording/suffix differences in the not-counted section and counts broken taxonomy/hreflang targets (404/301), redirection mismatches, source-archive captures and robots noise when both sides are noindex; matching is anchored to archive structure so unrelated label words or short term-name substrings stay counted, and dictionary checks read only relevant rows so large translation tables stay fast. Redirect targets are captured before WP-CLI's redirect guard clears them. `snapshot --taxonomies` defaults to 2000 URLs and names every URL omitted by an explicit `--limit`, builds translated taxonomy URLs from TranslatePress's slug tables before import, includes same-host hreflang targets, and preserves 301/302 status and `Location`; baseline verify counts broken taxonomy/hreflang targets as content differences. Term slug import also reads `other` rows and renamed source-slug aliases, and hidden internal helpers no longer appear as WP-CLI subcommands.
* Improved: `verify --compare-text` checks full visible page text split into main content and page chrome, summarizes URLs that differ in chrome only versus main content, and warns when the Chrome module is unconfigured; fresh snapshots store per-region text hashes while old full-page `text_hash` baselines still work, `--verbose` adds Polylang sample snippets, and `readiness` reports page-chrome setup with the language-switcher block/shortcode steps. `--jobs=<n>` renders URLs with a bounded child-process pool. `snapshot` fetches URLs concurrently with `--http-jobs=<n>` (default 8, sequential fallback when curl is unavailable) and `snapshot --taxonomies` includes translated taxonomy archive URLs (rewritten to the `--base` host for cross-host production snapshots).
* Improved: `run` and `apply` accept `--skip-cache-purge` to suspend known cache plugins' per-object purges (including LiteSpeed's `create_term`/`edit_terms` hooks and GT Performance callbacks) and purge once at the end; misses print a compact summary by field and source string, classify relational ACF values when the ACF module is off, and can be written with `--misses-summary=<file>`.
* Improved: Machine translation adds a per-run request cap, cached translations for unchanged content, rate-limit retry/notice, a pre-run post-list estimate and a local last-run usage summary. The API key remains write-only and is never printed.
* New: Machine translation can create missing draft translations and refresh auto-created translations automatically when a post is saved. It is on by default once the module and key are configured, can be turned off on the Machine translation tab, and never overwrites translations created by hand or by the bulk action or translations edited by hand.
* New: `wp cfpll tp-import readiness --baseline=baseline.json` prints a read-only production cutover checklist and status summary; the TranslatePress settings guide and readme include the production cutover checklist covering browser, cache/noindex, backup/undo and database cutover gates.

= 1.6.0 =
* Improved: Modern admin interface across the Companion settings, module tabs, SEO audit, Translation status, Translation exchange and TranslatePress bundle screens: card layouts, module search and category filters, live on/off state and counts, save bar with an unsaved-changes notice, clearer empty states, status pills and responsive tables.
* Improved: Machine translation settings now show the Gemini model only for Gemini and update the provider API key and usage links immediately when the provider changes.
* Improved: Right-to-left support across admin screens, visible toggle states, keyboard focus styles and reduced-motion support.
* Improved: Updated WordPress.org screenshots, including the Machine translation tab, the multilingual SEO audit and Translation exchange.

= 1.5.1 =
* Improved: Machine translation settings now link to the selected provider's API key and usage pages, with a note that Google bills your project directly and Companion does not track usage or costs.
* Improved: The Gemini model setting is a dropdown of available models instead of a free-text field.

= 1.5.0 =
* New: Block theme chrome module, off by default. A per-language dictionary translates template parts, menus, synced patterns, archive headings and theme or plugin strings, and maps links in translated chrome to translated posts and terms. It adds `wp cfpll chrome import/status/audit/clear`, a server-rendered language switcher block and shortcode, and a read-only missing-string audit tab. Exported chrome strings skip post content, long text and site identity; imported strings are safe for databases that reject 4-byte characters, and the translator uses whole-text-node matching without changing unchanged entities. It does not touch post content or titles.
* New: Translation exchange (XLIFF) module, off by default. Tools > Translation exchange exports the title, content, excerpt and allow-listed custom fields of posts in one language as XLIFF 1.2 and imports the translated targets into the existing translations. It creates no posts and leaves slugs, status, languages, dates and custom fields outside the allow-list alone. It stays off while Polylang Pro is active.
* New: Machine translation module, off by default. An explicit post-list bulk action creates draft translations with Google Cloud Translation or Gemini using the site's own API key. It translates only the title, content and excerpt, never runs on save or page views, keeps the key in the non-autoloaded secrets option, and stays off while Polylang Pro is active.
* New: Languages > SEO audit screen in the multilingual health check: an overall readiness banner, five check cards, per-language cards, a URL table and a configuration summary built from the existing HEALTH scan.
* New: Bulk create missing translations on the list table of every translated taxonomy, respecting parent order and copy-content settings, with the add-on hook.
* New: Per-language bases for author, search, date archive and feed URLs, with settings validation, rewrite rules, redirects and canonical URLs.
* Improved: TranslatePress import. `verify` now checks category and tag archives as well as posts and pages; `plan` lists every term URL change; `snapshot` and `verify --baseline` compare a production baseline on another host or staging copy by path and report planned changes, noindex artifacts and variable date titles separately; relational ACF values are reported in `plan` and `misses`; and `verify` accepts the old addresses it can redirect, loads installed TranslatePress Business/SEO Pack add-ons, and renders each Polylang child in its requested language.
* Fix: Production test-report fixes across the TranslatePress import, Chrome dictionary and status screen: baseline host and noindex matching, production-home reporting, term SEO meta import, old-address and planned-redirect status handling, encoded legacy slug redirects, Chrome CLI commands, short-string export, 4-byte-safe import, scalable string matching, term link mapping, gettext overrides that leave site identity alone, migration-guide commands and a "complete" label on the status totals row.
* Improved: The migration guide now covers snapshot and `verify --baseline` steps, TranslatePress add-on and cache-purge notes, and clearer setup guidance.

= 1.4.2 =
* Fix: TranslatePress import keeps translated page slugs that TranslatePress stored outside the post slug rows, so those URLs no longer answer 404. SEO titles and descriptions are matched as printed instead of after text formatting, so translated pages no longer keep the English title and description. The `verify` command now also checks the translated addresses TranslatePress served, so lost URLs are reported instead of passing. A translation group that still lists a deleted post or term no longer stops the import with "Empty Term."; `plan` lists the stale entries and the import creates the translation again.
* Fix: When content duplication or ACF block mapping copies a post, a valid block after a broken block opener (invalid JSON) has its IDs mapped to the translation again instead of keeping the source-language IDs. The broken block itself is copied unchanged.

= 1.4.1 =
* Changed: ACF options pages have the same values in every language again, as before 1.4.0. In 1.4.0 they switched to separate values per language on update, so a page saved while another language was selected in the admin bar stopped following the default language. To keep separate values per language, choose "Separate values for each language" under Languages > Companion > ACF fields and blocks. Values already saved per language are kept: the tab and the options page name the languages that have them, and they are used again when you switch.
* Improved: With separate values per language, an options page opened in a language other than the default says that its values are saved for that language only.

= 1.4.0 =
* New: TranslatePress import module, off by default, for sites moving from TranslatePress to Polylang. The WP-CLI command `wp cfpll tp-import` turns TranslatePress's translations of posts, pages, categories and tags into Polylang translations, with TranslatePress's translated slugs, SEO titles and descriptions, and redirects for addresses Polylang can't keep. `plan` shows what will happen and writes nothing, `run` imports and can be run again, `undo` deletes what an import created, and `verify` compares every translated page as TranslatePress and Polylang serve it. `export` and `apply` move an import from a copy of the site to production as one checked file, and `export-strings` writes the menu, footer and theme strings the import leaves out. TranslatePress can stay inactive, and its data is never changed.
* New: TranslatePress bundle module, off by default. Tools > Apply TranslatePress bundle applies a file written by `wp cfpll tp-import export` on hosts without WP-CLI, in batches you can continue after a timeout, and can undo the import. Needs the `manage_options` capability and the TranslatePress import module.
* New: Navigation links in duplicated content module, off by default. When content duplication or bulk translations fill a new translation, navigation links and submenus point to the translated page, post or category where one exists.
* Improved: ACF fields and blocks includes clone fields shown as a group, and options pages keep their values per language.
* Improved: The multilingual health check reports a sampled page that redirects or returns an error, and samples a page that shares its slug with its translation.
* Fix: With "Keep each translation's own text" in ACF fields and blocks, rows of a repeater or flexible content field inside a group or clone field stay the translation's own, and text of inactive field groups is no longer overwritten.
* Fix: With shared slugs, a category or tag that shares its slug with its translation can be edited and saved again.

= 1.3.0 =
* New: ACF fields and blocks has its own tab with one setting, "Text fields in live sync". With "Keep each translation's own text", Polylang's custom field sync no longer replaces the text a translation already has in ACF text, text area, WYSIWYG and link fields; text reaches a translation only where it has none yet, and images, files, related posts and new rows keep syncing. In a repeater or flexible content field that contains text, the rows a translation already has stay its own. The default leaves sync as it was.
* Fix: ACF fields and blocks now also works when ACF or Secure Custom Fields is bundled in a theme and loads after Polylang.
* Fix: After Polylang syncs an ACF field, `get_field()` on the translation returns the new value in the same request.
* Fix: With shared slugs, a post (or an item of another non-hierarchical post type) that shares its slug with a translation opens in the language of its URL instead of redirecting to the other language.

= 1.2.0 =
* New: ACF fields and blocks module, off by default, for Advanced Custom Fields and Secure Custom Fields. Fields that Polylang copies or syncs to a translation get their field reference too, so `get_field()` returns formatted values there. Image, file, gallery, post object, page link, relationship and taxonomy fields point to the translated items where they exist, including inside groups, repeaters and flexible content; flexible content layout settings follow their field. When content duplication or bulk translations fill a new translation, IDs in ACF blocks and in Query Loop, Latest Posts and Page List blocks are mapped the same way. A new translation only points to translations you may read. It stays off while Polylang Pro is active.

= 1.1.0 =
* New: Bulk translations module, off by default. The bulk action "Create missing translations" on translated post lists creates a draft translation in every missing language for up to 100 posts at a time, filled from the original like content duplication. Posts you may not read (or, if password-protected, edit), and languages you may not translate into, are skipped and counted in the notice. The action `cfpll_after_bulk_translation` lets add-ons translate the new drafts. It stays off while Polylang Pro is active.
* New: Translation status module, on by default. Languages > Translation status shows, per post type and language, how many posts still miss a translation, and lists them with Polylang's link to add one. Needs the `manage_options` capability. It only reads your content.

= 1.0.0 =
* Fix: Rank Math's cached sitemaps are cleared when the translated slug bases change, so they list the new URLs. Checked with Yoast SEO 29.0 and Rank Math 1.0.284.
* New: Translated URL slugs module. Each translated post type and taxonomy can have its own base in every language, used in links, the language switcher, hreflang, canonical links and sitemaps. Old URLs redirect to the translated ones. You can choose what the hreflang x-default points to.
* New: Shared slugs, an option of Translated URL slugs. Translations can keep the same slug, such as /en/contact/ and /fr/contact/.
* New: Multilingual health check module, on by default. Two Site Health tests report hreflang, canonical and page-language problems on a sample of your pages.
* New: Content duplication keeps a title, content or excerpt that another plugin supplied first, and the filter cfpll_duplicate_field lets add-ons change the copied text.

= 0.3.0 =
* Security: Content duplication no longer copies a password-protected post into a new translation for a user who cannot edit that post. Before, any user who could start a translation (a contributor, for example) could see the protected content in their new draft.
* New: Basic synchronization refuses Yoast SEO and Rank Math fields that must differ per language (SEO title, description, focus keyword, canonical URL, breadcrumb and social titles and descriptions), so each translation keeps its own. Rules for these fields saved earlier stop syncing them and are removed on the next save of the Sync tab.
* Requires PHP 8.3 or later (was 8.1). On older PHP the plugin shows a notice and does not load.
* Tested up to WordPress 7.2.

= 0.2.0 =
* New: Basic synchronization module. Per-field sync rules for custom fields, optionally per post type and from one language only, on top of Polylang's own sync.

= 0.1.1 =
* Renamed from Toolkit for Polylang to Companion for Polylang, because another plugin already uses that name. If you installed Toolkit for Polylang 0.1.0: install and activate Companion for Polylang first, so your settings move over, then deactivate and delete Toolkit for Polylang. Companion for Polylang stays paused while the old plugin is active.

= 0.1.0 =
* New: Content duplication module. Fills a new translation with the original's title, content and excerpt, with media and links mapped to their translations.
* New: Improved media module. Carries title, alt text, caption and description edits across media translations; optional translations on upload; bulk action to create missing media translations.
* Foundation: settings page with one tab per module, Polylang dependency check, Polylang Pro detection, module registry, clean uninstall.
