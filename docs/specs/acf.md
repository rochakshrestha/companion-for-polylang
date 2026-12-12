# ACF fields and block references (ACF)

Status: draft

Delta over free Polylang: free Polylang has no ACF integration (`src/integrations/` has none; the only mention is an archive-link filter kept for ACF's link field, `filters-links.php:192`). Its copy to a new translation (the "+" link, and BULK through the same `copy()`) and its live `post_meta` sync handle ACF meta like any other custom field. That leaves two gaps:
- **References.** It copies the public value key `K` but never the hidden reference key `_K`, which holds the field key (`field_…`). Polylang skips every protected key in both modes (`sync-post-metas.php:47-79`).
- **IDs.** It copies post, attachment and term IDs unchanged. Its own `pll_translate_post_meta` callbacks map only `_thumbnail_id` (when media support is on) and, with Yoast SEO active, Yoast's `_yoast_wpseo_primary_<taxonomy>` keys.

So a translation that has not yet been saved through ACF's own form returns unformatted values from `get_field()`, and its relational fields point at objects in the source language. Examples of a translation that is never saved through the form: a BULK draft published from Quick Edit, a REST or WP-CLI update, or a field the form never submits. Unformatted means an image gives an ID instead of an array, a repeater gives its row count instead of its rows, and a relationship gives ID strings instead of posts.

The block side has a similar gap. DUP's `ContentTranslator` maps media IDs in core media blocks, `core/block` `ref` and same-site links (`dup.md`, "References replaced"). It leaves ACF block data and the post and term IDs of `core/query`, `core/latest-posts` and `core/page-list` unchanged. Free Polylang filters those queries by the current language, so on a French page an English term ID gives an empty list.

This module adds three things:
1. It adds `_K` to Polylang's list of keys to copy, through `pll_copy_post_metas`, for every ACF value key Polylang (or another plugin) already copies.
2. It maps the IDs of ACF relational fields to their translations, through `pll_translate_post_meta`.
3. It maps the IDs inside ACF blocks and those three core blocks when DUP or BULK duplicates content, through Companion's own `cfpll_duplicate_field`.

Polylang still does every write, deletion and sync. The module never copies a key Polylang would not copy, and it changes nothing DUP's `ContentTranslator` already maps.

## What ACF does (read from source; the first rows also run)
Read from ACF 6.8.13 (`advanced-custom-fields`) and Secure Custom Fields 6.9.11 (`secure-custom-fields`), the free wordpress.org plugins, on 2026-12-12. Each row names the plugin it was read in; the same function in the other plugin has other line numbers. The first rows were also checked by running ACF free 6.8.13 on the wp-env dev site (en/fr), in a database transaction that was rolled back. Fields saved with `update_field()` on an en post, then `PLL()->sync->post_metas->copy()` to a new fr post (the "+" copy):
- the fr post got every value key and **no** `_<name>` reference;
- `get_field()` on the fr post returned raw values: `hero` (image, array format) gave `'315'` instead of the array; `related` (relationship, object) gave `["313"]` instead of a `WP_Post`; `featured` (post_object, ID) gave `'313'` instead of `313`; `flag` gave `'1'` instead of `true`; `when` (date, `d/m/Y`) gave `'20261212'` instead of `'12/12/2026'`; `box` (group) gave `''` instead of `{"inner":"In"}`; `subtitle` (text) was right;
- relational IDs still pointed at the en objects (`related` held the en post, not its fr translation).

Repeater, gallery and ACF blocks need SCF and were read from source only.

| Fact | Where |
|---|---|
| `acf_update_value()` writes the value under the field name, then the field key under `_<name>` (the reference, protected meta). | ACF `includes/acf-value-functions.php:251-253` |
| `get_field( $name )` finds the field through the reference (`acf_maybe_get_field()`, strict). Without a reference it builds a dummy field with no type and returns the stored meta **unformatted**. | ACF `includes/api/api-template.php:26-75`, `:300-324` |
| The edit screen loads each field from its definition and reads the meta by name, so a translation without references looks right in the editor. Saving the ACF form writes every submitted value and its reference again. | ACF `includes/acf-value-functions.php:78-150` |
| Relational values are stored as IDs: image and file a single ID; gallery a list; post_object and page_link one ID or a list; relationship a list. post_object, page_link, relationship and gallery cast list items to strings (`strval`). taxonomy only runs `array_filter()`, so its items keep the type they were given (an integer stays an integer). page_link may also hold a URL (archives). | SCF `includes/fields/class-acf-field-{image,file,gallery,post_object,page_link,relationship,taxonomy}.php`, `update_value()` |
| Sub-fields of a group, repeater or flexible content are stored flat: `box_inner`, `rows_0_img` with their own references `_box_inner`, `_rows_0_img`. The parent key holds `''` (group), the row count (repeater) or the list of layout names (flexible content). | SCF `includes/fields/class-acf-field-group.php:162-203`, `class-acf-field-repeater.php:598-720`, `class-acf-field-flexible-content.php:1349-1414` |
| ACF free 6.8.13 has no repeater, flexible content, gallery, clone, options page or ACF blocks. SCF 6.9.11 has all of them under the same `acf_*` functions and storage format. | `includes/fields/` of each plugin; no `acf_register_block_type` or `acf_add_options_page` in ACF free's `includes/` |
| When an ACF block's content is saved, its `data` attribute is converted to the same flat format (`{"hero":"12","_hero":"field_…"}`) on `content_save_pre` priority 5. A block registered with `use_post_meta` keeps no `data` in the content and stores its values in post meta. | SCF `includes/blocks.php:1924-1978` |
| ACF drops newly submitted IDs the current user cannot read (`acf_remove_disallowed_post_ids()`, through `acf_current_user_can_read_post()`). | ACF `includes/api/api-helpers.php:2219-2253` |
| Neither plugin integrates with Polylang (no `pll_` call). SCF has a WPML compatibility class only. | grep of both plugins |

## Polylang hooks and functions used
Every Polylang entry is in `docs/polylang-api.md`. The spec PR adds the facts marked **to add** (section "Custom fields and ACF").

| Hook or function | Why |
|---|---|
| `pll_copy_post_metas` `( array $keys, bool $sync, int $from, int $to, string $lang )`, priority **200** | Adds `_K` for each `K` still in the list (ACF-01, ACF-05). The priority puts it after SYNC (10), PolyTranslate AI (30), AutoPoly (99) and EPICWP AI (10 and 100, `compat.md`), so the reference follows whichever value keys survived their filters. |
| `pll_translate_post_meta` `( $value, string $key, string $lang, int $from, int $to )` **to add: call sites** | Maps the IDs of a relational ACF field (ACF-02 to ACF-04). Applied by `copy()` and by the live `added_post_meta`, `update_post_meta` and `delete_post_meta` sync. |
| `pll_get_post( $id, $lang )`, `pll_get_term( $id, $lang )`, `pll_is_translated_post_type()`, `pll_is_translated_taxonomy()` | The translation of a post, attachment or term, and whether its type takes part. |
| `cfpll_duplicate_field` (Companion's own filter, `compat.md`), priority **5**, `post_content` only | Maps block IDs in the content DUP and BULK duplicate (ACF-09, ACF-10). Both apply it (`DupModule.php`, `TranslationBuilder.php`, BULK-16). Priority 5 is before the default 10, so add-ons see the mapped content. |
| ACF/SCF `acf_is_field_key()`, `acf_get_field()`, `acf_has_block_type()` | Recognise a reference, read a field's type, recognise an ACF block. Called only when the function exists. |
| WordPress `current_user_can( 'read_post', $id )` | The read rule of ACF-08. |

## Settings
None beyond the module's on/off switch.

## Data stored
None. The references and mapped values it causes are ordinary post meta and post content, written by Polylang, DUP or BULK.

## Acceptance criteria
Fixtures used below:
- Languages: en (default), fr and ne. Polylang media support on.
- SCF active (see Open questions). A local field group on `post` with these fields (name, type, return format):
  - `subtitle`: text.
  - `hero`: image, array.
  - `doc`: file, ID.
  - `pics`: gallery, IDs.
  - `related`: relationship, object.
  - `featured`: post_object, ID, single.
  - `target`: page_link, single.
  - `topics`: taxonomy `category`, IDs, `save_terms` off.
  - `box`: group with sub-field `box_post` (post_object, ID).
  - `rows`: repeater with sub-field `row_img` (image, ID).
- Attachment `A` (en) with an fr translation `A_fr` and no ne translation. Posts `R` and `R2` (en, published) with fr translations `R_fr` and `R2_fr`; neither has an ne translation. Category `C` (en) with an fr translation `C_fr`.
- Source post `S` (en), saved with `update_field()`:
  - `subtitle` `Hello`;
  - `hero` and `doc` `A`, `pics` `[A]`;
  - `related` `[R]`, `featured` `R`, `target` `R`;
  - `topics` `[C]`;
  - `box_post` `R`;
  - one `rows` row with `row_img` `A`.
- "Copy" means Polylang's own copy to a new translation: the "+" request (`use_block_editor_for_post` priority 5000) or BULK (`Adapter::copy_to_translation()`). Both call `PLL()->sync->post_metas->copy( $from, $to, $lang )` in copy mode.
- An administrator unless a criterion names another user.

**References and IDs on copy**
- **ACF-01** Given the module is on, when `S` is copied to a new fr translation `T`, then:
  - for each ACF value key on `S` (`subtitle`, `hero`, …, `box_box_post`, `rows`, `rows_0_row_img`), `T` has exactly one `_K` row with the same field key as on `S`;
  - `get_field( 'hero', T )` returns an array whose `ID` is `A_fr`;
  - `get_field( 'rows', T )` returns one row;
  - `get_field( 'related', T )` returns one `WP_Post`.

  Control: with the module off, the same copy gives `T` no `_hero`, `get_field( 'hero', T )` returns the ID string, and `get_field( 'rows', T )` returns the string `'1'`.
- **ACF-02** Given the module is on, when `S` is copied to `T` (fr), then the stored values are:
  - `hero` and `doc` are `A_fr`, and `pics` is `[ "A_fr" ]`;
  - `related` is `[ "R_fr" ]`, `featured` and `target` are `R_fr`, and `box_box_post` is `R_fr`;
  - `topics` is `[ C_fr ]`, and `rows_0_row_img` is `A_fr`;
  - `subtitle` is `Hello`.

  Every value keeps its shape: a single ID stays a numeric string, a list keeps its order and keys, and each list item keeps the PHP type it has on the source (`related` holds strings, `topics` holds whatever `update_field()` was given). This matters beyond tidiness: Polylang's live `update_meta()` updates a translation only where its stored value equals the mapped previous value (`update_metadata()` with `$prev_value`, `sync-metas.php:250-253`), so a changed type would make later syncs silently do nothing. Copied to `T_ne` (ne), every ID keeps its source value (`A`, `R`, `C`), because none of them has an ne translation.
- **ACF-03** Given a page_link field holds a URL string (`https://example.test/fr/` or any non-numeric value) or a list mixing IDs and URLs, then each URL is copied unchanged and each numeric ID is mapped as in ACF-02. A value of `0`, `''`, a negative number, an ID that is not an existing post, attachment or term, or a post of an untranslated type is copied unchanged.

**Live sync**
- **ACF-04** Given Polylang's `post_meta` sync is on, `S` and its fr translation `T` both exist with references, and the module is on, when `update_field( 'related', [ R, R2 ], S )` runs, then `T`'s `related` becomes `[ "R_fr", "R2_fr" ]`. When `update_field( 'related', [ R2_fr ], T )` then runs, `S`'s `related` becomes `[ "R2" ]`. Both writes change the stored value, so each one fires `update_post_meta`. Control: with the module off, the first write gives `T` `[ "R", "R2" ]`.

**Coexistence**
- **ACF-05** [coexistence] The module adds `_K` only for a `K` that is still in the key list at priority 200, and only when `_K` on the source holds a field key (`acf_is_field_key()`).
  - Given a callback at priority 99 on `pll_copy_post_metas` removes `subtitle`, when `S` is copied, then `T` has neither `subtitle` nor `_subtitle`. Control: without that callback, `T` has both.
  - Given a protected meta `_note` = `abc` and a public meta `price` = the numeric ID of `R` on `S`, then `_note` is not copied and `price` is copied unchanged. Control: `featured` is mapped in the same copy.
  - Given Polylang's `post_meta` sync is on and a SYNC rule names `subtitle`, when `S` is saved, then each ACF value key and each reference exists exactly once on `T`.
- **ACF-06** [coexistence] The module is off by default. `overlaps_pro()` is true, so it does not boot while `POLYLANG_PRO` is defined. With the module off, a copy gives `T` exactly the meta rows and content it gets without Companion. Control: with it on, `_hero` is on `T`.
- **ACF-07** [coexistence] Given the module is on and neither ACF nor SCF is active (`acf_get_field()` does not exist), then the module adds no callback to `pll_copy_post_metas` or `pll_translate_post_meta`, a copy logs no PHP notice, and the core block mapping of ACF-10 still works. Control: with SCF active, both callbacks are attached.

**Security**
- **ACF-08** [security] When a new translation is made (copy mode, `$sync` false) and when DUP or BULK duplicates content, then with a logged-in user the module maps a post or attachment ID only to a translation that user can `read_post`. Otherwise it keeps the source ID. Live sync (`$sync` true and the meta hooks) maps through the translation group without this check: there the mapped previous value must equal what the target stores (ACF-02), and Polylang lets the editing user write to every translation anyway. Term IDs are mapped without a check, because terms have no read capability. With no logged-in user (WP-CLI, cron, an import), it maps without a check, as Polylang's own sync does (SYNC-07).
  - Given `R_fr` is a private post of another user, when an author who can read `S` and `R` but not `R_fr` creates the fr translation (BULK or "+"), then `featured` and `related` keep `R`.
  - Control: the administrator's same copy stores `R_fr`.
  - The same rule applies to the block IDs of ACF-09 and ACF-10.

**Blocks in duplicated content**
- **ACF-09** Given DUP or BULK duplicates content with the module on, `cfpll_duplicate_field` for `post_content` maps, in each block whose name passes `acf_has_block_type()`, the `data` values of relational fields as in ACF-02 and ACF-03. The field is found through its `_K` entry in the same `data`. Nested blocks are handled at any depth. Other `data` entries, and the block's other attributes and inner HTML, are unchanged. Block data in the other format that ACF accepts (keyed by field key, `{"field_…": …}`) is left unchanged. Fixtures `acf-block-*` below.
- **ACF-10** In the same filter, the module maps these core block attributes. Fixtures `query-*`, `latest-posts` and `page-list` below.
  - `core/query`, `query.taxQuery`, in both formats: legacy `{ "category": [ C ] }`, and since WP 7.0 `{ "include": { "category": [ C ] }, "exclude": { "post_tag": [ … ] } }`. Each term ID of a translated taxonomy becomes its translation.
  - `core/query`, `query.exclude` and `query.parents`: each post ID of a translated type becomes its translation.
  - `core/latest-posts`, `categories`: each item's `id` becomes the term's translation. Other keys of the item are unchanged.
  - `core/page-list`, `parentPageID`: becomes the page's translation.

  Where an object has no translation, the attribute is unchanged. IDs that DUP's `ContentTranslator` maps are not touched again.
- **ACF-11** Given content in which nothing can be mapped, the filter returns it byte for byte (no re-serialized block, no changed escaping or whitespace, as DUP-12). Only a block opener whose attributes change is re-encoded. A `cfpll_duplicate_field` callback at priority 10 receives the content with the IDs already mapped. Control: the `query-legacy` fixture is changed by the same filter.

**Cost**
- **ACF-12** [performance] Given the module is on, then neither a front-end request nor an admin request that copies no meta and duplicates no content runs a database query from the module (queries attributed to Companion code as in SYNC-10). During one copy, the module's queries do not grow with the number of values of one field: a repeater with 1 row and one with 20 rows cost the same number of module queries. It reads references from meta `copy()` has already loaded, and looks up each distinct field key at most once per request. Control: the query recorder sees the copy's own queries.

## Fixtures
`tests/fixtures/acf/<case>.input.html` and `.expected.html`, with the placeholders DUP uses (`{{media:a}}`, `{{post:r}}`, `{{post:r:fr}}`), plus `{{term:c}}` and `{{term:c:fr}}`. One data-provider test runs them for the target language fr.

| Case | Covers |
|---|---|
| `acf-block-image` | ACF-09: block `acf/probe` with `data` `{"hero":"{{media:a}}","_hero":"field_hero"}`, mapped |
| `acf-block-relational` | ACF-09: relationship list and post_object in `data`, one translated and one untranslated ID |
| `acf-block-nested` | ACF-09: an ACF block inside `core/group` inside `core/columns` |
| `acf-block-repeater` | ACF-09: `rows_0_row_img` with `_rows_0_row_img` inside `data` |
| `acf-block-key-format` | ACF-09: `data` keyed by field key, unchanged |
| `query-legacy` | ACF-10: `taxQuery` `{ "category": [ … ] }` |
| `query-include-exclude` | ACF-10: `taxQuery` with `include` and `exclude`, plus `exclude` and `parents` |
| `latest-posts` | ACF-10: `categories` item `id`, translated and untranslated |
| `page-list` | ACF-10: `parentPageID`, translated and untranslated |
| `untouched` | ACF-11: an unregistered `acf/other` block, a third-party block, unicode and escaped JSON, unchanged byte for byte |

## Edge cases
| Input | Expected |
|---|---|
| `_K` on the source holds something that is not a field key, or a field key that `acf_get_field()` no longer finds (a deleted field group, a seamless clone key) | `_K` is copied only if it is a field key. A value whose field is not found is copied unchanged. No PHP notice. |
| The source has `K` but no `_K` (written with plain `update_post_meta()`), and the target has `_K` | `_K` is not added to the list, so Polylang's `copy()` leaves the target's `_K` alone. (A listed key that is absent on the source would be deleted on the target, `sync-metas.php:336-340`.) |
| Live sync of a value written before its reference exists (ACF writes the value, then `_K`) | That write copies the value unchanged. Any later copy that finds the reference maps it, for example Polylang's `pll_save_post` copy when sync is on. |
| A translation `T` made by an administrator holds `[ "R_fr" ]`; later an author who cannot read `R_fr` edits `S` | Live sync maps without the read check (ACF-08), so the mapped previous value `[ "R_fr" ]` matches `T` and `T` is updated. |
| Polylang's `add_meta` and `update_meta` pass the value already mapped for one translation to the filter call for the next one (`sync-metas.php:193,251-252`) | Mapping goes through the translation group, so mapping `R_fr` to ne gives the same result as mapping `R`. |
| Taxonomy field with `save_terms` on | The term relations belong to Polylang's taxonomy copy. The module maps only the stored value. |
| Bidirectional relationship fields (ACF 6.2+) | The reverse values on the related posts are not written. Polylang writes meta with `add_metadata()`/`update_metadata()`, which bypasses ACF's bidirectional update. Not changed by this module. |
| Flexible content layout list, `select`, `checkbox`, `user`, `link` and `wysiwyg` values | Copied unchanged. |
| An ACF block registered with `use_post_meta` | Its values are post meta, handled by ACF-01 to ACF-04. Its content has no `data` to map. |
| Invalid JSON in a block opener | The block is copied unchanged, no PHP warning (as DUP). |
| Content larger than 1 MB | Mapped without a fatal error or timeout in the test environment. |

## Non-goals
- Term meta, user meta and comment meta (`pll_copy_term_metas`, `pll_translate_term_meta`). This version covers posts of every translated post type.
- ACF options pages and `acf/options` values. Free Polylang does not translate options.
- Same-site URLs inside a `link` or `wysiwyg` field, and `wp-image-N` classes inside a `wysiwyg` field.
- Writing the reverse side of a bidirectional relationship.
- `core/navigation` `ref` (`wp_navigation` is not a translated type in free Polylang) and `core/template-part` (it references a slug). Site Editor work is Phase 3.
- Page builders other than the block editor (Elementor, Bricks, Divi, …).
- Translating text. AI add-ons use `cfpll_duplicate_field`, `cfpll_after_duplicate` and `cfpll_after_bulk_translation`.
- A settings tab or per-field choices. Per-field sync stays with SYNC.

## Open questions for the owner
1. **Which plugin the tests install.** ACF free 6.8.13 has no repeater, gallery or ACF blocks, so ACF-01, ACF-02 and ACF-09 cannot be tested with it. **Recommendation:** the tests PR installs SCF 6.9.11 in wp-env and loads it only for the tests that need it, with one manual smoke run with ACF free before the code PR merges. SCF has the same `acf_*` functions and storage format. Both plugins cannot be active at once. Once SCF is loaded in a PHPUnit process, `acf_get_field()` exists for every later test, so ACF-07 needs its own process (`@runInSeparateProcess`) or a run without SCF.
2. **Untranslated target object.** Keep the source ID, or drop it from the value. **Recommendation:** keep it. This matches DUP-02 and Polylang's own `_thumbnail_id` mapping (`$to_value ?: $value`), and the editor shows the source-language object, which the user can replace.
3. **One module or two.** The core block mapping of ACF-10 is not ACF. It could go into DUP's `ContentTranslator` ("References replaced" in `dup.md`) instead. **Recommendation:** keep it here. `dup.md` is implemented and approved, and changing it needs its own owner approval. This module already has the filter in place, and one switch covers "blocks and fields survive translation". If the owner prefers DUP, ACF-10 moves to `dup.md` and this spec keeps only the ACF criteria.
4. **Term fields.** ACF fields on categories and tags have the same reference gap through `pll_copy_term_metas`. **Recommendation:** leave them out of this version (see Non-goals), and add them later as a short follow-up spec if users ask.
5. **The read rule of ACF-08.** Mapping to a translation the user cannot read is refused, and the source ID is kept. **Recommendation:** keep the rule. It mirrors ACF's own `acf_remove_disallowed_post_ids()`.
