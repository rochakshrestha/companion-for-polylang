=== Companion for Polylang ===
Contributors: TODO-wporg-username
Tags: polylang, multilingual, translation, slugs, duplicate
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.3.1-dev
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Essential extras for free Polylang: translated slugs, content duplication, field sync and better media handling.

== Description ==

Companion for Polylang is a free add-on for the free Polylang plugin. Each feature is a module you can switch on or off; with every module off, your site behaves exactly as it does without Companion.

**This plugin is not affiliated with or endorsed by WP SYNTEX, the makers of Polylang.** For official premium support and advanced features, see [Polylang Pro](https://polylang.pro/). Official documentation: [polylang.pro/documentation](https://polylang.pro/documentation/).

This early version has four modules, all off until you switch them on under Languages > Companion:

* **Content duplication.** When you click Polylang's "+" to add a translation, the new post opens with the original's title, content and excerpt. Images, galleries, synced patterns and links to your own posts point to their translations where those exist. Works in the block and the classic editor.
* **Improved media.** Edits to an image's title, alt text, caption or description carry over to its translations that still have the old value. Optionally, new uploads get a translation in every language, and a bulk action creates the missing ones for existing media. Needs Polylang's media translation turned on.
* **Basic synchronization.** Choose single custom fields to keep the same across translations, such as a price, a phone number or opening hours, for every translated post type or just one, and from every language or just one. Polylang's own "Custom fields" sync copies all of them or none; this lets you pick. Hidden fields like `_price` work too. The Sync tab shows what syncs and from where. SEO titles, descriptions, focus keywords and canonical URLs from Yoast SEO and Rank Math can't be synced, so each translation keeps its own.
* **Translated URL slugs.** Give each translated post type and taxonomy its own base in every language, so French products live under `/fr/produits/` next to `/en/products/`. Links, the language switcher, hreflang, canonical links and WordPress sitemaps use the translated URLs, and old URLs redirect to the new ones. Works with Polylang's directory URL mode (`/fr/`). You can also choose what the hreflang `x-default` points to.

Planned: translations that share the same slug.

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

For add-on authors: the action `cfpll_after_duplicate( $source_id, $target_id, $lang )` fires once a new translation was filled, and the filter `cfpll_duplicate_field( $value, $field, $source_id, $target_id, $lang )` changes the text copied into the title, content or excerpt before the editor opens (return an empty string to leave a field empty). Both run only while content duplication is on.

= Is it affiliated with Polylang? =
No. It is an independent plugin. Polylang is a product of WP SYNTEX.

== Changelog ==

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
