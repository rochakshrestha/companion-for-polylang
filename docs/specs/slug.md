# Translated URL slugs (SLUG)

Status: implemented

Owner approval: 2026-11-29. The owner also approved this change made while writing the tests (2026-11-29):
- SLUG-04 checks the `rel="canonical"` link on the product page only: WordPress core prints it on singular views only and free Polylang adds none, so archives have no canonical link. The no-redirect rule still covers all three pages.

Delta over free Polylang: free Polylang adds a language prefix to URLs, but never changes a post type's or taxonomy's base slug: `/fr/products/chaise/` keeps the English base. Its "Translate slugs" and "Share slugs" tiles are settings previews with no behaviour (`modules/translate-slugs/`, `modules/share-slug/`). Free Polylang also prevents shared slugs: a term slug that collides across languages gets a `-<lang>` suffix (`PLL_Term_Slug`), and WordPress core keeps post slugs unique per post type. SLUG adds:
- **M2a, base slugs.** A per-language base for each translated post type and taxonomy (`/en/products/` and `/fr/produits/`), used by permalinks, term links, archive links, the language switcher, hreflang, the canonical link, the canonical redirect and core sitemaps. Old URLs 301 to new ones. Also a setting for hreflang `x-default`.
- **M2b, shared slugs** (separate spec, `docs/specs/slug-share.md`, so M2a can reach `implemented` on its own). Translations may keep the same post, page or term slug, each resolving in its own language.

It never prints its own hreflang tags, never replaces Polylang's links model, and does not touch Polylang's own per-post slugs.

## Polylang hooks and functions used
Every entry is in `docs/polylang-api.md` (3.9.1).

| Hook or function | Why |
|---|---|
| `pll_post_type_link` `( $link, PLL_Language $lang, WP_Post $post )` | Swap the base segment of a post permalink for the post's language. |
| `pll_term_link` `( $link, PLL_Language $lang, WP_Term $term )` | Same for term links. |
| `pll_get_archive_url` `( $url, PLL_Language $language )` | Post-type and term archive URL in another language: Polylang builds it from the current URL, so it would keep the current language's base. |
| `pll_translation_url` `( $url, $lang_slug )` | Last fix-up of the URL used by both the switcher and hreflang (`PLL_Frontend_Links::get_translation_url()`). |
| `pll_rewrite_rules` `( array $types )`, `<type>_rewrite_rules` and `pll_modify_rewrite_rule` `( bool $modify, array $rule, string $filter, string\|false $archive )` | The module adds one rule set per language with that language's base already prefixed (`fr/produits/…`), and tells Polylang not to prefix those rules again, so a French base never matches under `/en/`. |
| `pll_check_canonical_url` `( $redirect_url, PLL_Language $language )` | The module's 301 from a registered-base URL to the translated permalink is returned from this filter (WordPress core does not redirect an alternative pretty URL by itself); it also keeps Polylang from redirecting a translated URL back to the registered base. |
| WordPress `post_type_archive_link` | The post-type archive link in the current language (SLUG-01); `pll_post_type_link` covers single posts only. |
| `pll_rel_hreflang_attributes` `( array $hreflangs )` | The `x-default` setting. The only way this module changes hreflang. |
| `pll_get_post_language`, `pll_get_term_language`, `pll_languages_list`, `pll_default_language`, `pll_is_translated_post_type`, `pll_is_translated_taxonomy` | Language lookups. |
| WordPress `update_option_cfpll_settings`, `flush_rewrite_rules()` | Flush rewrite rules once, after a save that changed the bases. |

## Settings
Stored under `cfpll_settings[slug]` through `HasSettings` (CORE-11/12), shown on the module's tab:

| Key | Type | Default | Meaning |
|---|---|---|---|
| `bases` | `array<string, array<string, string>>` | `[]` | `"post_type:<name>"` or `"taxonomy:<name>"` → language slug → base. A missing entry means the registered base. |
| `x_default` | `polylang` \| `default_language` \| `off` | `polylang` | `polylang` leaves Polylang's output unchanged; `default_language` adds `x-default` pointing at the default language's version of the page on every page that has an hreflang set; `off` removes `x-default`. |

## Data stored
Only `cfpll_settings[slug]`. Rewrite rules live in WordPress's own `rewrite_rules` option and are regenerated, not stored by this module.

## Acceptance criteria
Fixtures used below: a translated post type `product` registered with rewrite slug `products`, archive on, and a translated hierarchical taxonomy `product_cat` with rewrite slug `product-category`. Languages en (default), fr and ne, Polylang URL mode "directory" (`force_lang` 1). French product `chaise` is the translation of English `chair`. Base settings: `post_type:product` → fr `produits`; `taxonomy:product_cat` → fr `categorie-produit`.

- **SLUG-01** [seo] Given the fixtures, then `get_permalink()` of the French product is `/fr/produits/chaise/` and of the English one `/en/products/chair/`, `get_post_type_archive_link( 'product' )` in French context is `/fr/produits/`, and `get_term_link()` of a French term `chaises` is `/fr/categorie-produit/chaises/`. A language with no base set (ne) uses the registered base.
- **SLUG-02** [seo] Given the fixtures, when `/fr/produits/chaise/`, `/fr/produits/` and `/fr/categorie-produit/chaises/` are requested, then each answers 200 with the French object. When `/fr/products/chaise/`, `/fr/products/` or `/fr/product-category/chaises/` is requested, it answers 301 to the translated URL. A base set for another language (`/en/produits/chair/`) answers 404.
- **SLUG-03** [seo] Given a French product page, a French product archive and a French term archive, then the language switcher and the hreflang set link each language to its own translated URL (`/en/products/chair/`, `/fr/produits/chaise/`, `/ne/products/…/`), every URL is absolute, the set is reciprocal across the translations, and the page has exactly one hreflang set (Polylang's).
- **SLUG-04** [seo] Given the same pages, then the product page's `rel="canonical"` link equals its translated URL, and on all three pages Polylang's canonical redirect never answers a request for a translated URL with a redirect (no 301 from `/fr/produits/chaise/` to `/fr/products/chaise/`, no redirect loop).
- **SLUG-05** [seo] Given the fixtures, then the WordPress core sitemap for French products lists `/fr/produits/chaise/`, the French `product_cat` sitemap lists `/fr/categorie-produit/chaises/`, no sitemap lists an untranslated-base URL for a language that has a base, and every sitemap is valid XML.
- **SLUG-06** [seo] Given `x_default` is `polylang`, then the `x-default` entry is present or absent, with the same URL, exactly as Polylang outputs it (the other entries follow SLUG-03). Given `default_language`, then every page with an hreflang set has exactly one `x-default` entry whose URL equals the set's default-language URL. Given `off`, then no page has an `x-default` entry. The module never prints a `<link rel="alternate">` itself.
- **SLUG-07** [security] Given the module's settings tab is saved, then each base is stored as `sanitize_title()` of the input; an empty base removes the entry; a base equal to another base of the same language, to a registered post-type or taxonomy base of another type, or to the slug of a published page in that language, or to a WordPress reserved term (`wp-admin`, `wp-content`, `wp-json`, `feed`, `page`, `comments`) is rejected with an admin notice and not stored; keys for post types or taxonomies that are not translated by Polylang are dropped; `x_default` outside its three values falls back to `polylang`.
- **SLUG-08** [performance] Given a save that changes `bases`, then rewrite rules are rebuilt exactly once, after the save. A save that does not change them, and every front-end or admin request, rebuilds nothing and writes no option. On a front-end request with the module on, it adds no database query.
- **SLUG-09** [coexistence] The module is off by default and `overlaps_pro()` is true, so it does not boot while `POLYLANG_PRO` is defined. With the module off, permalinks, rewrite rules, hreflang and sitemaps are identical to a site without Companion. Given Polylang's URL mode is subdomain, domain or "language from content", the module changes nothing and its tab says that only the directory mode is supported in this version.
- **SLUG-10** Given `hide_default` is on, then the default language's URLs keep no prefix and use its own base (`/products/chair/`), and the 200/301/404 rules of SLUG-02 hold for unprefixed default-language URLs.
- **SLUG-11** [coexistence] Given bases are set, when the module is switched off in the Modules tab, or the plugin is deactivated, then rewrite rules are rebuilt exactly once, so translated URLs stop resolving and registered-base URLs answer 200 again. Switching the module back on rebuilds them once with the bases. (This runs outside the module, since a switched-off module's code does not run: the settings save and the plugin's deactivation hook flush when the SLUG switch changes.)

## Edge cases
| Input | Expected |
|---|---|
| Base contains slashes, spaces or accents (`catégorie/produit`) | Stored as `sanitize_title()`: `categorie-produit`. |
| A post type registered with `rewrite => false` or not public | Not listed on the tab; no base can be set. |
| A translated post type is unregistered later (its plugin deactivated) | Its stored base is kept and ignored until it is registered again. |
| A language is deleted in Polylang | Its bases are ignored and removed on the next save of the tab. |
| A page published later takes a translated base as its slug (`/fr/produits/` page) | The base keeps resolving; the page is reachable only through its `?page_id=` URL until the base or the page slug changes. The tab lists such conflicts. |
| `x_default` is `default_language` on a page with no default-language translation (a French-only post) | No `x-default` entry. |
| Hierarchical term `chaises` under `mobilier` | `/fr/categorie-produit/mobilier/chaises/`. |

## Non-goals
- Archive, author, search and feed bases (`/fr/auteur/`, `/fr/recherche/`): Phase 2.
- Subdomain, domain and "language from content" URL modes in this version (SLUG-09).
- Translating a post's own slug: Polylang already lets each translation have its own.
- Yoast SEO and Rank Math sitemaps and canonicals: covered by COMPAT (`compat-seo.md`), which checks them with SLUG on.
- WooCommerce's own permalink settings (product base, shop page).
- Redirecting translated URLs after the module is switched off.
- Shared slugs: `docs/specs/slug-share.md`.
