# Free Polylang capability inventory

Pinned version: **Polylang 3.9.1** (wordpress.org, requires WP 6.8, PHP 7.4). Built by reading the free plugin's source only. **No Polylang Pro code was read.**

Re-run this inventory whenever `CFPLL_MIN_POLYLANG` or the tested Polylang version changes. If a hook here disappears, every module that cites it must be updated in the same PR.

Rule for agents: before you rely on a hook, function or behaviour, check that it is listed here. If it is not listed, add it (with file path and version) in a `spec-change` PR first.

## Load order and detection

| Fact | Where (3.9.1) |
|---|---|
| Constants `POLYLANG_VERSION`, `POLYLANG_FILE`, `POLYLANG_DIR`, `POLYLANG_BASENAME`, `POLYLANG_ACTIVE` | `polylang.php` |
| Polylang refuses to load (returns early, no `POLYLANG_ACTIVE`) on old WP/PHP | `polylang.php` → `PLL_Usable::can_activate()` |
| Pro defines `POLYLANG_PRO`; free checks it with `defined( 'POLYLANG_PRO' )` | `src/admin/admin-notices.php`, `src/settings/view-about.php` |
| Main init on `plugins_loaded` priority **1** | `src/class-polylang.php:42` |
| `do_action_ref_array( 'pll_init', [ &$polylang ] )` at the end of `init_context()`. Not fired when no context is built: front end with no language, a failed upgrade, or a PHPUnit run (not admin, cron or WP-CLI) unless `PLL_ADMIN` is defined first | `src/class-polylang.php:200-289` |
| `PLL_ADMIN` is defined on `plugins_loaded` only when not defined yet: true for cron, WP-CLI and admin requests. A WP-CLI process that defines it as false before Polylang loads (WP-CLI's `--require`) gets the front-end context `PLL_Frontend`, which takes the language from the request URL (WP-CLI's `--url`). Used only by TP-IMPORT's `verify` (TPI-20), in a child process of its own, to render a translated page as a visitor sees it | `src/class-polylang.php:141-143`, `:203-211` |
| `PLL()` returns the context object (`PLL_Admin`, `PLL_Frontend`, `PLL_REST_Request`, `PLL_Settings`) | `src/api.php:754` |
| `PLL()->model`, `PLL()->links_model`, `PLL()->links`, `PLL()->options` | `src/base.php` |
| Admin menu parent slug is **`mlang`** (tabs are `mlang_<tab>`) | `src/admin/admin-base.php:694` |

## Public API functions (`src/api.php`)

`pll_the_languages`, `pll_current_language`, `pll_default_language`, `pll_get_post`, `pll_get_term`, `pll_home_url`, `pll_register_string`, `pll__`, `pll_esc_html__`, `pll_esc_attr__`, `pll_e`, `pll_esc_html_e`, `pll_esc_attr_e`, `pll_translate_string`, `pll_is_translated_post_type`, `pll_is_translated_taxonomy`, `pll_languages_list`, `pll_set_post_language`, `pll_set_term_language`, `pll_save_post_translations`, `pll_save_term_translations`, `pll_get_post_language`, `pll_get_term_language`, `pll_get_post_translations`, `pll_get_term_translations`, `pll_count_posts`, `pll_insert_post`, `pll_insert_term`, `pll_update_post`, `pll_update_term`.

Prefer these over anything else. Everything else goes through `src/Polylang/Adapter.php`.

## Hooks confirmed in 3.9.1

### Lifecycle
| Hook | Type | Where | Notes |
|---|---|---|---|
| `pll_pre_init` | action | `class-polylang.php` | before context objects |
| `pll_init` | action | `class-polylang.php:289` | **our boot point** |
| `pll_language_defined` | action | `frontend/choose-lang.php:137`, `admin/admin-base.php:439`, `rest-request.php:131` | args `( $slug, PLL_Language )` |
| `pll_no_language_defined` | action | frontend | |
| `pll_model`, `pll_links_model`, `pll_context` | filter | `class-polylang.php` | swap core classes. **We never use these** (Pro conflict risk). |

### Posts, sync, duplication
| Hook | Type | Where | Notes |
|---|---|---|---|
| `pll_save_post` | action | `crud-posts.php:151` | `( $post_id, WP_Post, array $translations )` |
| `pll_copy_post_metas` | filter | `modules/sync/sync-post-metas.php:78` | `( $keys, bool $sync, $from, $to, $lang )` — decides which meta keys are copied/synced |
| `pll_copy_term_metas` | filter | `modules/sync/sync-metas.php:142` (dynamic `pll_copy_{type}_metas`) | same signature |
| `pll_translate_post_meta` / `pll_translate_term_meta` | filter | `modules/sync/sync-metas.php:115` (dynamic) | `( $value, $key, $lang, $from, $to )` — map a meta value to the target language |
| `pll_copy_taxonomies` | filter | `modules/sync/sync-tax.php:73` | `( $taxonomies, bool $sync, $from, $to, $lang )` |
| `pll_pre_current_user_can_synchronize_post` / `_term` | filter | `translated-object.php:382` (dynamic) | |
| `pll_get_post_types`, `pll_get_taxonomies` | filter | `translated-post.php:186`, `settings/settings-cpt.php` | which types are translatable |
| `pll_get_new_post_translation_link` | filter | `admin/admin-links.php` | the "+" link |
| `pll_before_post_translation_{lang}` | action | `admin/view-translations-post.php:57` | languages metabox row |

**New-translation request.** The "+" link opens `post-new.php?post_type=…&from_post=ID&new_lang=slug&_wpnonce=…` (nonce action `new-post-translation`). `PLL()->links->get_data_from_new_post_translation_request()` (since 3.7) returns `[ 'from_post' => WP_Post, 'new_lang' => PLL_Language ]` or `[]` and runs `check_admin_referer`. Free Polylang's sync copies taxonomies and metas on the `use_block_editor_for_post` filter at priority **5000**. Its comment says "After content duplication", so **content duplication must run earlier (priority < 5000)**.

**Custom-field sync (`modules/sync/`).** Loaded whenever `$polylang->model->has_languages()` is true (`modules/sync/load.php:12-17`: `PLL_Admin_Sync` in admin, `PLL_Sync` elsewhere). `PLL_Sync_Metas` (`modules/sync/sync-metas.php:45-382`) hooks `added_post_meta`, `update_post_metadata`/`update_post_meta`, `delete_post_meta`/`deleted_post_meta` for live writes and `pll_save_post` (priority 10) for full saves (`copy( $from, $to, $lang, true )`). In `PLL_Sync_Post_Metas::get_metas_to_copy()` (`modules/sync/sync-post-metas.php:47-79`), when `post_meta` is in `options['sync']` (or `$sync` is `false`), Polylang collects only non-protected keys (`! is_protected_meta()`) from `$from` and `$to`, appends `_wp_page_template` and `_thumbnail_id` (if enabled or `! $sync`) plus media keys (if `media_support`), and returns `array_unique( apply_filters( 'pll_copy_post_metas', $keys, $sync, $from, $to, $lang ) )`. Because `pll_copy_post_metas` runs last, it can include protected (`_`-prefixed) keys for `$sync = true`, and `array_unique()` avoids duplicate writes. In `PLL_Sync_Metas::copy()`, a key in `$to_copy` that is absent on `$from` is deleted from `$to`. `PLL_Sync_Metas` guards its own meta hooks with `static $avoid_recursion` and `remove_all_meta_actions()`, while `pll_save_post` stays attached. `PLL_Translated_Object::current_user_can_synchronize()` (`translated-object.php:364-399`) applies `pll_pre_current_user_can_synchronize_post` with default **`true`**, so Polylang skips `edit_post` checks across translations unless filtered to `null` or `false`.

**Change in 3.9.2: the request is checked against the user stored at construction.** (Verified by diffing `src/admin/admin-links.php` of 3.9.1 and 3.9.2; no other change to this class.)
- `PLL_Admin_Links::__construct()` has stored `Capabilities::get_user()` in `$this->user` since 3.8 (unchanged in 3.9.2). It is the user who is current **when the object is built**, not when a request is read.
- Up to 3.9.1, `get_data_from_new_post_translation_request()` (and the media variant `get_data_from_new_media_translation_request()`) only needed a valid ID and language; the capability check was left to `post-new.php`.
- From **3.9.2**, the private `get_objects_from_new_post_translation_request()` takes a third argument, the expected post type (`$GLOBALS['post_type']`, or `'attachment'` for media). It returns `[]` unless, in this order: the language exists and `$this->user->can_translate( $lang )`; the source post exists; `$this->user->has_cap( 'read_post', $post->ID )`; and the source post's type equals the expected type.
- Consequence: if `PLL()->links` is built before a user is logged in (a bootstrap, a test, a CLI context), `$this->user` is the logged-out user and both methods return `[]` on 3.9.2 and later, even when the request is valid. Code that needs the data must use a `PLL()->links` built after the user is set (our `tests/phpunit/Fixtures/DupSite.php::set_request()` rebuilds it), or run late enough in a real admin request. Never cache the result across users.

**Creating a translation without the editor (3.9.1).**
- `pll_insert_post( array $postarr, $language )` (`src/api.php`, since 3.7) wraps `PLL_Translated_Post::insert()` (`translated-post.php:516`): `wp_insert_post( $postarr, true )`, then `set_language()`, then `save_translations()` when `$postarr['translations']` is set. `save_post` fires inside `wp_insert_post()` before the language is set, so Polylang's `save_post` handler assigns its default language first and fires `pll_save_post`.
- Deleting a post or term unlinks it from its group: `before_delete_post` (`crud-posts.php:67`, `:260`) and `pre_delete_term` (`crud-terms.php:107`) call `PLL_Translated_Object::delete_translation( $id )` (`translated-object.php:224-254`). It removes the ID from the group term's description and deletes the group term only when nothing is left. So the last remaining member stays in a group of one (checked on 3.9.1: `wp_get_object_terms( $source, 'post_translations' )` still returns the group). Calling `delete_translation( $source )` on that member deletes the group term, and the source is as it was before it had a translation. `PLL()->model->post` and `PLL()->model->term` are public `PLL_Translated_Post`/`PLL_Translated_Term` properties (`model.php:62`, `:69`). Only `Adapter::leave_lone_group()` calls it, for TP-IMPORT's `undo` (TPI-19).
- Terms, metas and featured image are copied to a "+" translation only by `PLL_Admin_Sync::new_post_translation()` (`modules/sync/admin-sync.php:103-133`, on `use_block_editor_for_post` priority 5000), which reads the request itself. It calls `PLL()->sync->taxonomies->copy( $from, $to, $lang )` (`modules/sync/sync-tax.php:212`) and `PLL()->sync->post_metas->copy( $from, $to, $lang )` (`modules/sync/sync-metas.php:326`, `$sync` defaults to `false`), then `stick_post()` when the source is sticky. In copy mode (`$sync` false) public custom fields, `_wp_page_template` and `_thumbnail_id` are copied whatever `options['sync']` says (`sync-post-metas.php:47-79`). Both objects are public properties of `PLL()->sync`, built by `modules/sync/sync.php:51-52`. Only `Adapter::copy_to_translation()` may call them.
- `Capabilities::get_user()->can_translate( PLL_Language ): bool` (`src/Capabilities/User/User_Interface.php:46`) is the per-user language restriction Polylang's own "+" request checks (`admin/admin-links.php:61`).

**Custom fields and ACF (3.9.1).** Read for ACF (`docs/specs/acf.md`) on 2026-12-12.
- Free Polylang has **no ACF integration**: `src/integrations/` has none, and no file calls ACF. The only mention is in `filters-links.php:190-200`, where `post_type_archive_link` is also filtered in the admin so that the archive link of ACF's link field gets the language.
- `get_metas_to_copy()` drops every protected key (`is_protected_meta()`) in **both** modes, copy and sync (`sync-post-metas.php:47-58`). So ACF's hidden reference key `_<name>` is never copied unless a `pll_copy_post_metas` callback adds it.
- `pll_translate_post_meta` call sites (`sync-metas.php`):
  - `add_meta()` (line 193);
  - `update_meta()`, on the previous value and on the new value (lines 251-252);
  - `delete_meta()` (line 304), when the value is not empty;
  - `copy()` (lines 345 and 356), on `maybe_unserialize()`d values.

  `copy()` builds its whole key list with `get_metas_to_copy()` (line 329), and so runs `pll_copy_post_metas`, before it translates any value. It reads the source and target metas once (lines 330-333) and then walks the list, removing all meta actions for the duration (lines 327 and 362). So a `pll_copy_post_metas` callback sees no value translated yet, and a `pll_translate_post_meta` callback in that copy sees the final key list.

  In `add_meta()` and `update_meta()` the result is assigned back to the loop's `$meta_value`. So the call for the second translation of a group receives the value already translated for the first one.
- Live sync decides per key, at the moment of the write. `add_meta()` and `update_meta()` compute the key list (`get_metas_to_copy( …, true )`) when the meta is written. `delete_meta()` uses a list stored just before the deletion by `store_metas_to_sync()` on `delete_post_meta` (`sync-metas.php:87-88,273-278,302`). In sync mode the list holds the public keys of the source and of the translation (`sync-post-metas.php:50-60`). Polylang never copies meta again when a post is saved: `pll_save_post` (`sync.php:58,157`) syncs post fields such as the parent, and the only call to `copy()` from the admin is for a new translation (`admin-sync.php:126`).
- Polylang's own `pll_translate_post_meta` callbacks are two. The Yoast integration's `PLL_WPSEO::translate_post_meta()` (`integrations/wpseo/wpseo.php:48,473-484`, admin only, when `WPSEO_VERSION` is defined) maps `_yoast_wpseo_primary_<taxonomy>` term IDs with `pll_get_term()`. The other is `PLL_Sync_Post_Metas::translate_thumbnail_id()` (priority 10, `sync-post-metas.php:33,91-98`), maps only `_thumbnail_id`, and only when `media_support` is on. Without a translation it keeps the source ID (`$to_value ?: $value`).
- `wp_block` (synced patterns) is a translated post type by default: `PLL_Translated_Post::get_translated_object_types()` starts from `post`, `page` and `wp_block` (`translated-post.php:162`). `wp_navigation` and `wp_template_part` are not in that list.

### Media
| Fact | Where |
|---|---|
| `media_support` option gates media translation | `src/Options/Business/Media_Support.php` |
| `PLL_Translated_Post::create_media_translation()` copies the attachment post (title, caption = excerpt, description = content), metadata, file, and **alt text** | `translated-post.php:330-390` |
| `pll_translate_media` action `( $src_id, $tr_id, $lang_slug )` after a media translation is created | `translated-post.php:384` |
| `pll_enable_duplicate_media` is **not applied** anywhere in free. Free only *disables* it during `create_media_translation()`, so automatic duplication on upload is not a free feature. | `translated-post.php:340` |
| Edits to alt/caption on one media item are **not** propagated to its translations. | (no code path) |
| `media_support` defaults to **false** | `src/Options/Primitive/Abstract_Boolean.php:26` |
| With `media_support` on, Polylang assigns a new attachment's language on `add_attachment` priority 10 (`set_default_language`), and unlinks it on `delete_attachment` | `crud-posts.php:71-73` |
| `wp_delete_file` filter keeps a file on disk while another attachment still references it, so media translations share files safely | `crud-posts.php:74,274` |
| "+" link of a media item: `admin.php?action=translate_media&from_media=ID&new_lang=slug`, nonce action `translate_media`. `PLL_Admin_Filters_Media::translate_media()` handles it on `admin_init` through `PLL()->links->get_data_from_new_media_translation_request()`, and redirects back without creating anything when the translation already exists. Free has no bulk action for media translations. | `admin/admin-links.php:82-94,382`, `admin/admin-filters-media.php:43,107` |
| `create_media_translation( $post_id, $lang )` does **no** capability check and **no** existing-translation check: called twice, it creates two translations. It translates `post_parent` and reloads string translations for the target language. | `translated-post.php:322-390` |
| Live sync of media file keys: with `media_support` on, `_wp_attached_file`, `_wp_attachment_metadata`, `_wp_attachment_backup_sizes` and `_wp_attachment_is_custom_header` are always in the keys to sync, whatever the sync options say. They are copied to every translation on `added_post_meta` and `update_post_meta`, so metadata written after an upload reaches translations made earlier. | `modules/sync/sync-post-metas.php:70-75`, `modules/sync/sync-metas.php:82-85,182,234` |
| `_wp_attachment_image_alt` is protected meta (leading `_`), so `get_metas_to_copy()` never syncs it. Title, caption and description are post fields Polylang does not sync. | `modules/sync/sync-post-metas.php:50-58` |
| `edit_attachment` re-runs `pll_save_post` sync (sync-option terms and metas) for the attachment's group | `modules/sync/sync.php:67,249` |

### URLs, rewrite, SEO
| Hook | Type | Where | Notes |
|---|---|---|---|
| `pll_rewrite_rules` | filter | `links-permalinks.php:204` | list of rewrite-rule filter prefixes Polylang modifies |
| `pll_modify_rewrite_rule` | filter | `links-directory.php:212,227` | per-rule opt-out |
| `pll_post_type_link`, `pll_term_link` | filter | `filters-links.php:131` | final link for a post/term in a language |
| `pll_translation_url` | filter | `frontend/frontend-links.php:178` | `( $url, $lang_slug )` URL of the current page in another language (switcher + hreflang) |
| `pll_pre_translation_url` | filter | frontend-links | short-circuit |
| `pll_get_archive_url`, `pll_language_home_url`, `pll_language_search_url` | filter | links | |
| `pll_check_canonical_url` | filter | frontend canonical redirect | |
| `pll_rel_hreflang_attributes` | filter | `frontend/frontend-filters-links.php:246` | `( array $hreflangs )` — **the only way we change hreflang output**; never echo our own `<link rel="alternate" hreflang>` |
| `pll_the_language_link` | filter | `Switcher/Element/Abstract_Element.php:273` | `( $url, $slug, $locale )` |
| `pll_inserted_term_language` | filter | `term-slug.php` (via `crud-terms.php:97,310`) | `( null, $taxonomy, $slug )` — language of a term being saved; decides whether Polylang suffixes a colliding term slug |

**hreflang.** Printed by `PLL_Frontend_Filters_Links::wp_head()` (`frontend/frontend-filters-links.php:199`, `wp_head` priority 1), skipped on paged views, only when more than one URL exists. URLs come from `PLL_Frontend_Links::get_translation_url()` (`frontend/frontend-links.php:42`): `pll_pre_translation_url` → `get_permalink()` / `get_term_link()` / `get_archive_url()` (archives: the *current* URL with the language switched, then `pll_get_archive_url`) → `pll_translation_url`. Keys are the locale's language part (country kept only when two languages share it). **`x-default`** is added only on the front page, with `hide_default` off and `force_lang` < 3, pointing at the site root (lines 234-238). The language switcher uses the same `get_translation_url()`.

**Canonical redirect.** `PLL_Canonical::check_canonical_url()` (`frontend/canonical.php:65`, `template_redirect` priority 4) runs WordPress `redirect_canonical()`, switches the language in the result, applies `pll_check_canonical_url` `( $redirect_url, PLL_Language $language )` (line 146; `false` or an unchanged URL means no redirect) and redirects with 301.

**Rewrite rules.** `PLL_Links_Permalinks` builds the list `pll_rewrite_rules` `( array $types )` (`links-permalinks.php:204`; translated post types and taxonomies plus date, root, comments, search, author). `PLL_Links_Directory::rewrite_rules()` (`links-directory.php:174`) prefixes each `<type>_rewrite_rules` rule with the language alternation and keeps the unprefixed rule; `hide_default` drops the default language from the prefix. Free Polylang **never changes a post type's or taxonomy's rewrite slug**.

**Slugs.** Free Polylang has no hook on post slugs (uniqueness is WordPress core's). For terms, `PLL_Term_Slug` (`term-slug.php`, through `pre_term_slug`) appends `-<lang>` when the slug is already used by another term, so two translations cannot share a term slug.

**How a slug finds its object on the front end** (relevant once two translations share a slug):
- **Current language.** In directory mode `PLL_Choose_Lang_Url::get_current_language()` (`frontend/choose-lang-url.php:48`) takes the language from the URL prefix, or the default language when `hide_default` is on and the URL has no prefix (line 85). It is set before the request is parsed, so `pll_current_language()` already answers in `parse_query`.
- **Terms.** `PLL_CRUD_Terms::get_queried_languages()` (`crud-terms.php:180`) filters every `WP_Term_Query` on a translated taxonomy, except `wp_get_object_terms()`. It uses the `lang` argument when one is given (`''` means no filter), the admin language filter on `edit-tags.php`, and the current language otherwise. `adjust_query_lang()` (line 214, with `set_tax_query_lang()` on `pre_get_posts` 999, line 251) gives the term lookup of a `WP_Query` tax query the current language when it queries by slug. So on the front end `get_term_by( 'slug' )` and a term archive such as `/fr/<base>/<slug>/` resolve to the current language's term, and `PLL_Canonical::get_queried_term_id()` (`frontend/canonical.php:171`) also picks the queried term in the requested language (line 220).
- **Pages.** Polylang does not touch `get_page_by_path()`, which WordPress uses to turn `pagename` into the queried page. It returns the first page with that path in any language. The query itself is limited to the current language: `PLL_Choose_Lang_Url::request()` (`frontend/choose-lang-url.php:102`) adds the `lang` query var to the main request, and `PLL_Frontend::parse_query()` (`frontend/frontend.php:209`, `parse_query` priority 6) runs `PLL_Query::filter_query()` (`query.php:153`) on every query. So when the page found is in another language, the query finds nothing.

**Sitemaps and SEO plugins.** Core sitemaps: `modules/sitemaps/` clones the sitemap rewrite rules per language and wraps each provider (one sitemap per language, URLs from `get_permalink()` / `get_term_link()`). Yoast (`integrations/wpseo/`, only with `WPSEO_VERSION`): language filtering of its sitemap queries, archive URLs per language, OpenGraph alternate locales, a front-page canonical fix; Yoast prints no hreflang (details below). **No Rank Math integration exists in free 3.9.1.**

**Polylang's Yoast integration, in detail (`integrations/wpseo/`, 3.9.1; read for COMPAT part 2, `docs/specs/compat-seo.md`).** Loaded by `load.php` on `plugins_loaded` priority 0 only when `WPSEO_VERSION` is defined; it hooks `PLL_WPSEO::init()` on `pll_init`.
- **Live permalinks.** `init()` adds `wpseo_dynamic_permalinks_enabled` → `__return_true` at priority **999** (`wpseo.php:20`), in every context. Yoast then reads canonical URLs through `get_permalink()`, `get_term_link()` and `get_post_type_archive_link()` on every request instead of from its stored indexable permalinks. A site or plugin that returns `false` after priority 999 undoes it.
- **Sitemap queries (front end only).** Filters `wpseo_posts_join/where` and `wpseo_typecount_join/where` to drop inactive languages (`wpseo.php:26-29`). When `force_lang` > 1 it also turns Yoast's sitemap cache off (`wpseo_enable_xml_sitemap_transient_caching` → `false`, line 32); in directory mode and "language from content" it does not (line 36 onward), so Yoast's own default (`false`) applies.
- **Archive and home entries (directory mode and "language from content" only).** `before_sitemap()` (`pre_get_posts` priority 0, line 211) adds `add_post_type_archive()` to `wpseo_sitemap_{type}_content` for a translated post type. For a post type with an archive that is not backed by a page, the method sets `PLL()->curlang` to each active language other than the current one and calls `get_post_type_archive_link()` (lines 251-285). It does not restore `curlang` in the code read. So a filter on `post_type_archive_link` that reads the current language (as SLUG's does) sees each language in turn. Free Polylang does not change those links itself.
- **Canonical.** `wpseo_canonical` only adds a trailing slash to the front-page canonical (line 346). Nothing else rewrites a canonical.

**URL modes.** `force_lang`: 0 language from content, 1 directory, 2 subdomain, 3 domains (`model.php:450`). `hide_default`: no prefix for the default language.

### Settings / admin
`pll_settings_modules`, `pll_settings_tabs`, `pll_settings_active_tab_{tab}`, `pll_admin_current_language`, `pll_can_display_notice`. `PLL_Settings_Sync::list_metas_to_sync()` (`modules/sync/settings-sync.php:101-115`) defines the 11 keys stored in `PLL()->options['sync']` (`Options/Business/Sync.php`).

### Site Health
`PLL_Admin_Site_Health` (`src/modules/site-health/admin-site-health.php`) is built only in the admin context when languages exist (`modules/site-health/load.php:12`). It hooks:
- `debug_information` (priority 15): Info sections for Polylang's options, one per language, and warnings (posts and terms without a language, `wpml-config.xml` files, SimpleXML, network activation).
- `site_status_tests`: one `direct` test, `pll_homepage` ("Homepage translated"), added only when `show_on_front` is `page` and `page_on_front` is an existing post. It is `critical` when the static front page is missing a translation.
- `site_status_test_php_modules`: requires `simplexml`.

It does not fetch pages and has no test on hreflang, canonical or `<html lang>`.

## What free Polylang already does (do not rebuild)
- **Sync options** (`options['sync']`): `taxonomies`, `post_meta`, `comment_status`, `ping_status`, `sticky_posts`, `post_date`, `post_format`, `post_parent`, `_wp_page_template`, `menu_order`, `_thumbnail_id` (featured image). Applied when a translation is created and on every save (`modules/sync/`).
- **Media translations** with alt text copied on creation (when `media_support` is on).
- **hreflang** tags in `wp_head`, and multilingual core sitemaps (`modules/sitemaps/`).
- **Yoast SEO integration** (`integrations/wpseo/`): strings, OpenGraph locale, copies Yoast metas through `pll_copy_post_metas`.
- **REST**: only `pll/v1/languages` and `pll/v1/settings` routes (`modules/REST/V1/`). There is no `lang` field on posts.
- **Block editor**: language switcher blocks (`modules/Blocks/`).
- Integrations shipped in free: aqua-resizer, cache, custom-field-template, domain-mapping, **duplicate-post**, jetpack, no-category-base, twenty-seventeen, wp-importer, wp-offload-media, wp-sweep, **wpseo**, yarpp.

## Pro-only previews in free (settings tiles that only advertise Pro)
`modules/translate-slugs/`, `modules/share-slug/`, `modules/machine-translation/`. Each is a `PLL_Settings_Preview_*` tile with no behaviour. Our SLUG module occupies this space. When `POLYLANG_PRO` is defined, SLUG and DUP must switch off.

## Language management (3.9.1)
`PLL()->model->add_language( array $args )` is a documented `@method` on `PLL_Model` (`src/model.php`) mapped by `__call` to `Model\Languages::add()` (`src/Model/Languages.php:185`); returns `PLL_Language|WP_Error`. Args: `name, slug, locale, rtl, term_group, flag`. Used only by test/dev setup (`bin/wp-env-after-start.sh`, PHPUnit `set_up()`), never by plugin code. Activation by WP-CLI sets transient `pll_activation_redirect` (30 s) for the setup wizard (`src/modules/wizard/wizard.php:102`).

## Reading translation status (3.9.1)
Used by STATUS (`docs/specs/status.md`); read-only.
- **Query without Polylang's language filter.** `PLL_Query::is_already_filtered()` (`src/query.php:41`) returns true when the query vars hold a `lang` key at all, so Polylang adds no language condition to that query. `new WP_Query( array( 'lang' => '', … ) )` therefore returns posts of every language, on the admin side too, where Polylang otherwise applies the language filter chosen in the admin bar. The admin filter is `PLL_Admin_Filters_Post::parse_query()` (`src/admin/admin-filters-post.php:143`), which calls `PLL_Query::filter_query()` with the current language; verified in a PHPUnit probe: with the admin filter on `fr`, a query without `lang` returned only the `fr` post and the same query with `'lang' => ''` returned every post.
- **Query cost.** A `WP_Query` that returns full posts (not `fields=ids`) primes the term caches that `pll_get_post_translations()` and `pll_get_post_language()` read: in the same probe a batch of 9 and a batch of 69 posts each cost 8 queries in total, translations and languages included.
- **Groups.** `pll_get_post_translations( $id )` returns `array( slug => post_id )` for the whole group, the post itself included. A post with no translation returns its own language only (`array( 'en' => 6 )`, checked in a PHPUnit probe). STATUS does not depend on what it returns for a post with no language: it skips a post whose `pll_get_post_language()` is false.
- **"+" link.** `PLL_Admin_Links::get_new_post_translation_link( WP_Post $post, PLL_Language $language, string $context = 'display' ): string` (`src/admin/admin-links.php:60`, `WP_Post` since 3.8). It returns an empty string when the current user may not translate into that language (`can_translate()`) or cannot create posts of the type, and otherwise `post-new.php?post_type=…&from_post=…&new_lang=…` with the nonce of the action `new-post-translation`. Filter `pll_get_new_post_translation_link( $link, $language, $post_id )`. It is reached through `PLL()->links` in the admin, so only `Adapter::new_translation_link( WP_Post $post, string $lang ): string` calls it.
