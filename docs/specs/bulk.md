# Bulk create translations (BULK)

Status: draft

Delta over free Polylang: free Polylang creates a post translation one at a time, from the "+" link of the language column (`post-new.php?from_post=…&new_lang=…`), and the new post opens empty in the editor (DUP fills it there). Free has no bulk action on post lists, so translating 40 products into two languages means 80 clicks. BULK adds one bulk action, "Create missing translations", to the list table of every translated post type. For each selected post it creates a **draft** translation in every language the post is missing, filled with title, content and excerpt by the same code as DUP (same reference replacements, `ContentTranslator`), linked into the post's translation group. It creates posts through Polylang's `pll_insert_post()` and never rebuilds what Polylang's sync copies. It does not translate text; `cfpll_after_bulk_translation` lets AI add-ons do that afterwards.

## Polylang hooks and functions used
Every Polylang entry is in `docs/polylang-api.md`; the PR that lands this spec adds the entries marked **to add** (section "Creating a translation without the editor").

| Hook or function | Why |
|---|---|
| `pll_insert_post( $postarr, $language )` (`src/api.php`, wraps `PLL_Translated_Post::insert()`, since 3.7) **to add** | The only way the module creates a translation. It runs `wp_insert_post()`, sets the language, and links `translations` when the array holds them. Fires `save_post`, so Polylang's `pll_save_post` runs. |
| `pll_get_post_translations`, `pll_get_post_language`, `pll_languages_list`, `pll_is_translated_post_type` | The group of a post, its language, the languages that are missing, whether the type takes part. |
| `PLL()->sync->taxonomies->copy( $from, $to, $lang )` and `PLL()->sync->post_metas->copy( $from, $to, $lang )` (through `Adapter`), plus `is_sticky()` / `stick_post()` **to add** | Polylang copies terms, public custom fields, page template and featured image to a new translation in `PLL_Admin_Sync::new_post_translation()`, on `use_block_editor_for_post` (priority 5000, `modules/sync/admin-sync.php:31,103-133`). That method reads the "+" request itself, so a bulk-created post cannot go through it. BULK calls the two `copy()` methods it calls (copy mode, `$sync` false) and repeats its sticky step, so it owns no copy logic (BULK-07). Only one Adapter method, `Adapter::copy_to_translation( int $from, int $to, string $lang ): void`, touches them, so a Polylang change is fixed in one place. The module never reads `PLL()->sync` itself. |
| `Capabilities::get_user()->can_translate( PLL_Language )` (`src/Capabilities/User/User_Interface.php:46`, through `Adapter`) **to add** | Polylang's per-user language restriction, the check its own "+" request makes (BULK-08). Present in 3.9.1. |
| WordPress `bulk_actions-edit-{post_type}`, `handle_bulk_actions-edit-{post_type}`, `removable_query_args`, `admin_notices` | The action and its result notice (BULK-01, BULK-03). `edit.php` runs `check_admin_referer( 'bulk-posts' )` before it applies the handler filter. |

## Settings
Stored under `cfpll_settings[bulk]` through `HasSettings` (CORE-11/12):

| Key | Type | Default | Meaning |
|---|---|---|---|
| `copy_content` | `bool` | `true` | Fill title, content and excerpt from the source. When off, the translation gets the source's title only, with empty content and excerpt. |

The limit of posts per action is a constant (`CFPLL_BULK_LIMIT`, 100), not a setting.

## Data stored
Only `cfpll_settings[bulk]`. The translations are ordinary posts and Polylang translation groups. The count travels in the redirect's query args `cfpll_bulk_created` and `cfpll_bulk_skipped` and is never stored.

## Acceptance criteria
Fixtures used below:
- Languages: en (default), fr and ne.
- Posts `P1` and `P2` (en, published, type `post`) with a title, content with an image block for attachment `A` (which has an fr translation `A_fr`), and an excerpt. `P1` has an fr translation `P1_fr`; `P2` has none.
- Custom post type `book`, translated.
- An administrator unless a criterion names another user.

**Action and result**
- **BULK-01** Given the module is on, when an administrator opens `edit.php` for any translated post type, then the bulk actions dropdown has the entry "Create missing translations". It has no such entry on an untranslated post type, on a screen of a post type with no languages configured, or for a user who cannot create posts of that type (BULK-08).
- **BULK-02** Given `P1` and `P2` selected, when an administrator applies the action, then:
  - `P1` gets an ne translation (fr already exists and is not touched);
  - `P2` gets an fr and an ne translation;
  - exactly 3 posts are created, each in the language it is for, each linked into its source's group, so `pll_get_post_translations( P2 )` lists en, fr and ne;
  - each new post has `post_status` `draft`, the current user as author, and an empty `post_name` (WordPress leaves a draft's slug empty until it is published; nothing is copied from the source's slug);
  - the page redirects with `cfpll_bulk_created=3` and `cfpll_bulk_skipped=0` and shows "3 translations created." (singular "1 translation created.", and "No translations were missing." for 0).
- **BULK-03** Applying the action again to the same selection creates nothing and reports 0 created. The query args are in `removable_query_args`, and the notice prints them with `absint()` and escapes them. The unit of `cfpll_bulk_skipped` is a selected post: a post is skipped when it is refused (BULK-08 to BULK-10, BULK-15) or when at least one of its translations could not be created for any reason other than already existing. When it is above 0, the notice adds "N posts were skipped." (count only, singular for 1).

**Content**
- **BULK-04** Given `copy_content` is on, then each new translation's title equals the source's, its excerpt equals the source's, and its content equals the source's after the replacements of DUP-02 and DUP-03 for the target language: the image block of `P2` points at `A_fr` in the fr translation and keeps `A` in the ne translation (which has none). The replacements come from DUP's `ContentTranslator`, called as is; BULK holds no second copy of that logic, and it works while the DUP module is off.
- **BULK-05** Given `copy_content` is off, then each new translation has the source's title and empty content and excerpt.
- **BULK-06** The new post's slug, author and status are never taken from the source by this module (as DUP-06). Its date, parent, menu order and comment and ping status are set only as BULK-17 says.
- **BULK-16** Given a field is filled, then it passes through the filter `cfpll_duplicate_field` exactly as DUP does (COMPAT-02): same arguments, with `$target_id` the new translation's ID, applied to title, content and excerpt after the reference replacements. A callback that returns a non-string is ignored; one that returns an empty string leaves the field empty. When all three fields end up empty, WordPress refuses to insert the post (`wp_insert_post()` returns the `empty_content` error for a type that supports all three), so that translation is skipped like any failed insert. BULK does not override `wp_insert_post_empty_content`.

**Coexistence**
- **BULK-07** [coexistence] Given Polylang's sync options for taxonomies, custom fields and featured image are all on, and again with all off, then each new translation's term relations, meta rows (each key exactly once), page template, featured image and sticky state are identical, row for row, to those of a translation made from the same source with Polylang's "+" link in the same state. In copy mode Polylang copies terms, public custom fields, page template and featured image whatever the sync options say, so the result is the same in both states and the module copies none of it itself. Control assertion in each state: the new translation has the source's terms in the target language (it has the translated term where one exists).

- **BULK-17** [coexistence] Polylang's own save sync writes a translation's `post_date`, `post_parent`, `menu_order`, `comment_status` and `ping_status` to every other member of its group, source included, when the matching sync option is on (`modules/sync/sync.php:81-100,157-185`). Free Polylang's "+" flow guards the date for a new draft (`admin-sync.php:149-161`); a bulk draft never reaches that guard. So, given each of those sync options on, then:
  - the new draft's values equal the source's (the parent is the source parent's translation in the target language);
  - after the user later opens and saves the draft in the editor without changing those fields, the source's published date, parent, menu order and statuses are unchanged (control assertion: the source's values differ from WordPress's defaults, for example an older date and a parent).

  Given the options off, the draft keeps WordPress's defaults (now, parent 0) and the source is unchanged after the draft is saved. How the draft gets those values is left to the code PR, through the same Adapter method as BULK-07 (open question 1).

**Security**
- **BULK-08** [security] Given a user who cannot create posts of the type (`create_posts` capability), or for whom `can_translate()` is false for a language (Polylang's per-user language restriction), then no post is created in that language and the source counts as skipped. Control assertion: the administrator's same request creates them (BULK-02).
- **BULK-09** [security] Given a selected source the user cannot `read_post` (for example another author's private post) or, when it has a password, cannot `edit_post`, then no translation is created for it and it counts as skipped. Control assertion: the same selection by an administrator creates them.
- **BULK-10** [security] Given a request to `edit.php` with the bulk action and a missing or invalid `bulk-posts` nonce, then no post is created. The handler verifies the nonce itself, so this also holds when `handle_bulk_actions-edit-{post_type}` is applied outside `edit.php`. The handler ignores any `action` value other than its own, IDs that are not posts of the screen's type, and posts in the trash or with status `auto-draft`; the last three count as skipped.
- **BULK-11** [security] Given the module's tab is saved, then `cfpll_settings[bulk]` holds exactly `copy_content`: `true` only for the checkbox value `1`, `false` for anything else or when the key is missing; unknown keys are dropped; `sanitize_settings()` returns its own output unchanged. A save without the `cfpll-options` nonce or by a user without `manage_options` changes nothing (CORE-12).

**Hook for add-ons**
- **BULK-12** The action `cfpll_after_bulk_translation( int $source_id, int $target_id, string $lang )` fires exactly once per created translation, after the post, its language, its group and Polylang's sync copy exist, and never for a skipped one. It does not fire `cfpll_after_duplicate`, which stays the editor hook of DUP-07.

**Switches and Polylang Pro**
- **BULK-13** [coexistence] The module is off by default and `overlaps_pro()` is true, so it does not boot while `POLYLANG_PRO` is defined. With it off the dropdown has no entry and nothing is created, exactly as without Companion. Control assertion: with it on, the entry exists.

**Cost**
- **BULK-14** [performance] Given the module is on, then a front-end request and an admin request that does not apply the action run no database query from the module. The action itself runs a number of queries per created translation that does not grow with the number of posts on the site.
- **BULK-15** Given a selection of more than `CFPLL_BULK_LIMIT` posts, then only the first 100 (in the order WordPress sends them) are processed, the rest count as skipped, and the notice says so (the BULK-03 sentence).

## Fixtures
`tests/fixtures/bulk/<case>.input.html` and `.expected.html` are not needed: BULK-04 reuses DUP's `tests/fixtures/dup/` cases through the same translator, so the tests PR adds one data-provider test that runs the translator's existing `image`, `image-untranslated` and `links` cases through the bulk path.

## Edge cases
| Input | Expected |
|---|---|
| A selected post with no language (it predates Polylang) | Skipped, counted as skipped. |
| A source that already has every translation | Not touched, not counted as skipped (it is simply complete). |
| A post whose type is not translated | Skipped. The dropdown has no entry on that screen, so this only arises from a forged request. |
| Source is a draft, pending or private post | Translated, if the user can `read_post` it. The new translation is a draft whatever the source status. |
| `wp_insert_post()` fails for one language (WP_Error, for example all three fields empty) | That translation is not created and its post counts as skipped; the other languages and posts go on, no PHP warning. |
| Title with HTML entities, quotes, backslashes, multibyte text | Copied byte for byte: no added or lost slashes, no double escaping (`wp_slash()` for `wp_insert_post()`). |
| Two selected posts where one is the other's parent | Each is handled on its own. A parent without a translation in the target language gives parent `0` (BULK-17 still requires the source to stay unchanged). |
| A language added after the posts were created | The next run creates the missing translation; nothing runs automatically. |

## Non-goals
- Translating text. Add-ons use `cfpll_after_bulk_translation`.
- Choosing target languages or status in this version: every missing language, always `draft`.
- Bulk translations for terms (see Decisions), media (MEDIA does that) and menu items.
- Re-creating or overwriting an existing translation.
- Background or scheduled processing, progress bars, and selections above the limit.
- Copying post-meta or page-builder data outside what Polylang's sync copies. That includes Advanced Custom Fields: BULK gets whatever Polylang's copy gives it and adds no ACF code. ACF and page builders are a separate Phase 2 item ("page builder + ACF compatibility"), which will add its own spec and hook into Polylang's `pll_copy_post_metas` and `pll_translate_post_meta`, so bulk and "+" translations both benefit.

## Owner decisions (2026-12-11)
- The Adapter may call Polylang's `PLL()->sync->taxonomies->copy()` and `->post_metas->copy()`, through one wrapper method of our own (`Adapter::copy_to_translation()`), so a Polylang change touches only that method. Both entries go into `docs/polylang-api.md` in the spec PR.
- A bulk-created translation is always `draft`.
- BULK applies `cfpll_duplicate_field` (BULK-16).

## Decisions taken while drafting (2026-12-11)
The owner said "do what is right" on the two remaining questions; these are the proposals, open to change at approval.
- **Taxonomies:** BULK covers posts and custom post types only. WordPress has no bulk-action hook for the terms list, so terms get their own spec later.
- **ACF:** out of scope for BULK (see Non-goals). The suspected gap (ACF's hidden `_field_name` reference key is protected meta, which Polylang's copy skips) is unverified and is for the ACF spec to check.

## Open questions
1. **BULK-17 implementation.** Polylang's save sync can push a bulk draft's date, parent, menu order and statuses onto the published source. The draft can match the source for the date, menu order and statuses, but a source whose parent has no translation in the target language gives a draft with parent `0`, and a later save would write `0` to the source (Polylang only guards a non-zero untranslated parent). Check whether the "+" flow has the same hole in 3.9.1. If it does, BULK-17's parent clause may need to be "skip, and report, a source whose parent has no translation yet" instead. The owner decides before approval.
