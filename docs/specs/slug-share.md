# Shared slugs (SLUG, part 2: M2b)

Status: implemented

Owner approval: 2026-11-29. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- Part of the SLUG module, in its own file so docs/specs/slug.md (M2a) can reach `implemented`
before this part has tests: gate 5 tracks status per file. -->

Delta over free Polylang: free Polylang keeps slugs unique across languages. A term slug that collides with a term in another language gets a `-<lang>` suffix (`PLL_Term_Slug`, through `pre_term_slug`), and WordPress core keeps a post slug unique per post type (`chaise` and `chaise-2`). Its "Share slugs" tile is a settings preview with no behaviour (`modules/share-slug/`). With this option on, translations may keep the same post, page or term slug, and each URL resolves in its own language from the language part of the URL.

## Polylang hooks and functions used
| Hook or function | Why |
|---|---|
| `pll_inserted_term_language` `( null, $taxonomy, $slug )` and WordPress `pre_term_slug` | Know the language of a term being saved, and leave a slug shared with another language's term without Polylang's `-<lang>` suffix. |
| WordPress `wp_unique_post_slug` | Allow a post slug already used by a post of the same post type in another language. |
| `pll_get_post_language`, `pll_get_term_language` | Compare languages. |
| WordPress `update_option_cfpll_settings`, `flush_rewrite_rules()` | Rebuild rewrite rules once when the option changes. |

## Settings
`cfpll_settings[slug][share_slugs]`, `bool`, default `false`, on the SLUG module's tab.

## Data stored
Nothing beyond the setting.

## Acceptance criteria
Fixtures: languages en (default) and fr, directory URL mode, the SLUG module on.

- **SLUG-12** Given `share_slugs` is on, when a French page is saved with the slug `contact` while its English translation is `contact`, then the French page keeps `contact` (no `-2`), and `/en/contact/` and `/fr/contact/` each answer 200 with their own language. Two posts of the same post type in the same language still get unique slugs.
- **SLUG-13** Given `share_slugs` is on, when a French term is saved with the slug of its English translation, then it keeps that slug (no `-fr` suffix), and both term archives resolve in their own language. Two terms of the same taxonomy and language still get unique slugs.
- **SLUG-14** [seo] Given shared slugs `contact` in en and fr, then the language switcher, hreflang and canonical of each page point to that language's URL, and with `hide_default` on, `/contact/` answers with the English page and `/fr/contact/` with the French one.
- **SLUG-15** [coexistence] Given `share_slugs` is switched off, then no existing slug is changed; only slugs saved afterwards are made unique again. With the option off, slug handling is identical to a site without Companion.

## Edge cases
| Input | Expected |
|---|---|
| A post with no language yet (saved before Polylang assigned one) | Treated as unique: WordPress's normal slug rules apply. |
| A request for a shared slug without a language prefix, `hide_default` off | Polylang's own behaviour for unprefixed URLs (redirect to the default language); the module adds nothing. |
| Hierarchical pages `/fr/a-propos/contact/` and `/en/about/contact/` | Each resolves by its full path in its language. |

## Non-goals
- Sharing slugs between different post types.
- Renaming existing `-2` or `-fr` slugs when the option is switched on.
