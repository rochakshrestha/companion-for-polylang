# Roadmap

Companion for Polylang is a free companion for free Polylang. Not affiliated with WP SYNTEX / Polylang. Dates are intentionally absent; order is what matters.

## Phase 1: MVP (towards 1.0)
- **DUP** Duplicate content into a new translation, with media and linked-post IDs inside blocks swapped for their translations.
- **SLUG** Translated post-type and taxonomy base slugs, and translations that share a slug, with correct hreflang, canonical and sitemap URLs.
- **SYNC** Per-field sync rules after the initial copy.
- **MEDIA** Copy title, alt, caption and description to media translations; bulk-create missing ones.
- **HEALTH** A multilingual check in Site Health and on the Companion page: are hreflang links, canonicals and page languages set correctly on the pages your site serves?
- **COMPAT** Works alongside AutoPoly, EPICWP AI, PolyTranslate AI, Yoast SEO and Rank Math.

## Phase 2
Done in 1.1.0:
- **BULK** A bulk action that creates draft translations, filled from the original, for posts of every translated post type.
- **STATUS** A read-only report of which posts still miss a translation, by post type and language.

Done in 1.2.0:
- **ACF** Advanced Custom Fields and Secure Custom Fields: field references and relational IDs survive Polylang's copy and sync, and IDs in ACF and core query blocks are mapped when content is duplicated.

Done in 1.3.0:
- **ACF** An option to keep each translation's own ACF text out of Polylang's live sync; ACF bundled in a theme is supported.
- **SLUG** Shared slugs for posts and other non-hierarchical post types open in the language of their URL.

Done in 1.4.0:
- **TPI** Import from TranslatePress: a WP-CLI command that turns TranslatePress's translations into Polylang translations, with slugs, SEO fields and redirects, plus a bundle file and a Tools screen for hosts without WP-CLI.
- **ACF** Keeping each translation's own text also covers repeaters inside groups and clones, and inactive field groups.
- **ACF** Clone fields shown as a group, and options pages with values per language.
- **BLK** Navigation links and submenus in duplicated content point to the translated page, post or category.
- **HEALTH** The check reports sampled pages that redirect or return an error.

Done in 1.4.1:
- **ACF** Options pages have the same values in every language again by default; separate values per language are a choice on the module's tab (issue #149).

Done in 1.4.2:
- **TPI** Field-report fixes from a real TranslatePress migration: page slugs stored outside the post slug rows are kept, SEO titles/descriptions match as printed, `verify` checks the translated addresses, and stale translation-group members are repaired instead of failing the import (issues #153–#157).
- **DUP/ACF** Blocks after a broken block opener map their IDs again instead of keeping the source-language ones.

Done in 1.5.0:
- **TPI** Term archives in `verify` and term URL changes in `plan`, baseline snapshot and parity `verify`, relational ACF values, and the `verify` parity fixes for issues #180–#182.
- **XLIFF** Basic XLIFF 1.2 export/import for posts, with an allow-list of custom fields (PR #198).
- **CHROME** Block-theme chrome and string translation: the `cfpll_chrome` dictionary loaded from `tp-import export-strings`, front-end block/gettext translation, link rewriting, the server-rendered language switcher block/shortcode and the read-only missing-string audit tab (issues #184 and #188).
- **HEALTH** Languages → SEO audit screen: an overall readiness banner, five check cards, per-language cards, a URL table and configuration summary from the existing HEALTH scan.

- **TPI/CHROME/STATUS** Real-site test-report fixes: baseline host/noindex matching and production-home reporting; verify locale and TranslatePress add-on context; term SEO meta import; Chrome CLI commands, short-string export, 4-byte-safe import and scalable string matching; migration-guide steps and status total labels.
- **BULK** Bulk create missing term translations for translated taxonomies, with parent ordering, copy_content and the add-on hook.
- **SLUG** Translatable author, search, date archive and feed URL bases, with rewrite rules, redirects, canonical URLs and settings validation.
- **MT** Optional machine translation with the site's own API key for Google Cloud Translation and Gemini, through an explicit post-list bulk action creating drafts.

Done in 1.5.1:
- **MT** The Machine translation tab links to the selected provider's API key and usage pages, notes that Google bills the project directly, and offers the Gemini model as a dropdown of supported models.

Done in 1.6.0:
- **Admin UI** Modern card-based settings and tools screens, module search and category filters, live module state and counts, a sticky save bar with an unsaved-changes notice, provider-aware Machine translation settings, RTL and accessibility polish, and updated WordPress.org screenshots.

Still planned: page builder compatibility (the owner will name the first builder).

## Phase 3
Advanced sync rules, advanced XLIFF, workflow (assignments, notes), REST and Site Editor enhancements.

## Out of scope
DeepL integration, a WooCommerce suite, and anything that mirrors Polylang Pro's proprietary logic.
