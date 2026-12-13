# ACF: keep-text sync follows the field's own path (ACF-35 to ACF-37)

Status: implemented

Owner approval: 2026-12-13. The owner approved the spec text in the task, as opened in PR #126, and chose answer A to the open question (recorded under "Owner decision (2026-12-13)"). The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/acf-sync-text.md, which is implemented. It is a separate file so that
spec stays `implemented` while this part goes through its own spec, tests and code PRs (the
acf-layout-meta.md precedent). Issues #124 and #125. -->

Delta over free Polylang: free Polylang's `post_meta` sync writes every public custom field to every
translation; it knows nothing of ACF fields. `docs/specs/acf-sync-text.md` added the ACF module setting
`text_sync` `'keep'`, which keeps a translation's own ACF text out of that sync (ACF-28 to ACF-34). This
spec changes only how the module decides **which ACF field a key belongs to and which repeater or
flexible content field holds it**. In 1.3.0 both come from the top-level fields of the field groups that
apply to the source post, so two kinds of ACF data are not protected:

- a repeater or flexible content field that is not top-level (inside a group, a group in a group): its
  non-text sub-fields and row count sync while its text stays, so a reorder or a deletion on the source
  puts the translation's text in the wrong row (issue #124). This is what ACF-30 and owner decision 3
  of `acf-sync-text.md` were written to prevent;
- any field of a field group that does not apply to the source right now: an inactive group, or a group
  whose location rule no longer matches the source (or never matched the translation, when the
  translation is the source). Its text is overwritten exactly as with `'polylang'` (issue #125), although
  the module's other filters (ACF-13) still resolve the same keys through their references.

Polylang still does every write. Nothing changes with `text_sync` `'polylang'` (the default).

Evidence (2026-12-13, Polylang 3.9.3, ACF PRO 6.8.13, Companion 1.3.0, `post_meta` sync on,
`text_sync` `'keep'`; the repro script of issue #124, run in a transaction that is rolled back):

| Field group | Result on fr after the en rows are swapped |
|---|---|
| active, `head` (text), `grp` (group) > `rows` (repeater) > `img` (image), `label` (text) | `head` kept (`Bonjour`). Rows: `B_fr:Chapeaux`, `A_fr:Echarpes`: images moved, text did not (#124) |
| the same group, `active` false | `head` overwritten (`Hello!`). Rows: `B_fr:Scarves`, `A_fr:Hats`: every translated text replaced (#125) |

## What ACF does (probed)
Probed on 2026-12-13 with ACF PRO 6.8.13 (wp-env, `wp eval-file`, rolled back). The PHPUnit stack runs
SCF 6.9.11, which shares these functions; the tests PR confirms them there.

| Fact | Probe |
|---|---|
| `acf_get_field( key )` returns the field of an **inactive** group, for a local group (`acf_add_local_field_group( [ 'active' => false ] )`) and for a group stored in the database (`acf_import_field_group()`). `acf_get_field_groups( [ 'post_id' => P ] )` returns no inactive group. | `field_q_label => text`, `groups for new post: 0` |
| A field's `parent` is its parent field (key for a local field, post ID for a stored one), or its field group for a top-level field. `acf_get_field( parent )` returns the parent field, and `false` for a field group (by key or by post ID). So following `parent` from any field reaches its top-level field and stops. | `field_q_label` parent `field_q_rows`, parent `field_q_grp`, parent `group_q`, `acf_get_field( 'group_q' )` false; stored: `field_db_t` parent `473` = the group's ID, `acf_get_field( 473 )` false |
| A seamless clone's sub-field stores the original sub-field's key as its reference (`acf-gallery-clone-options.md`, "Already covered"), so its path is the original field's path. | (from that spec) |

## Polylang hooks and functions used
None beyond those in `docs/specs/acf-sync-text.md`. The same `pll_copy_post_metas` callback (priority
150) and `update_post_meta` / `updated_post_meta` actions. ACF `acf_get_field()` is now also called on a
field's `parent`, through the module's `FieldResolver`, only when the function exists.

## Settings
None. Applies when the ACF module is on and `text_sync` is `'keep'`.

## Data stored
None.

## The rule
This replaces how ACF-30 and ACF-33 of `acf-sync-text.md` find a key's field. It only adds protection:
every key that 1.3.0 keeps is still kept, and the outcomes for a top-level field of an active, matching
group are unchanged.

1. **Field.** The field of a key `K` is found as in ACF-13 (`FieldResolver`): `_K` on the source holds a
   field key, else the nearest parent whose reference is on the source, else the top-level fields of
   the groups that apply to the source, followed through sub-field names. New: when this finds nothing
   and `_K` on the target holds a field key, that field.
2. **ACF key.** `K` is an ACF key when rule 1 finds a field; or when `_K` on the source or the target
   holds a field key that ACF cannot find (owner decision 1); or, as in 1.3.0, when its name is, or
   starts with `<name>_` of, a top-level field of the groups that apply to the source (the longest such
   name), even though rule 1 found no field (an ambiguous name, ACF-13 rule 3). Any other key is not ACF
   and is unchanged (ACF-33).
3. **Path.** The field's ancestors are found by following `parent` with `acf_get_field()` until it
   returns no field. The current field groups of either post are not consulted, so a field of an
   inactive group or of a group whose location does not match is handled like any other.
4. **Rows field.** The *outermost* repeater or flexible content field on the path (the field itself
   included) that has a text sub-field at any depth is the key's rows field. When rule 1 found no field,
   the path is the top-level field that rule 2 matched by name, as in 1.3.0. ACF-30 then applies to it
   as written: when `K` is that field's own key (row count or layout list), it syncs only when it grows
   by appending; any other key `T` has is kept, whatever its type. A key with no such rows field is kept
   when its field is a text field (ACF-28), and syncs otherwise.
5. A key that is ACF by rule 2 but whose field is not found, and that has no rows field, is treated as
   text and kept, as in the edge case "A text field whose type cannot be resolved" of `acf-sync-text.md`.

Outermost, not nearest (issue #124 suggests the nearest): a key inside a row of an outer field with text
belongs to that row, and the outer row is what a reorder moves. 1.3.0 already decides by the outermost
field for a top-level one (`blocks_0_inner_…`), so this keeps that behaviour and extends it below a group.

## Acceptance criteria
Fixtures: those of `docs/specs/acf-sync-text.md` (languages en, fr and ne, SCF, the field group on `post`
of `docs/specs/acf.md`, the attachments `A` and `A2` with fr translations `A_fr` and `A2_fr`). Polylang's
`post_meta` sync is on and `text_sync` is `'keep'` unless stated. The fixtures gain, so the fixtures of
the implemented tests stay as they are:

- in the field group on `post`: `nest`, a group with sub-field `items`, a repeater with sub-fields
  `item_img` (image, ID) and `item_label` (text);
- a second local field group, `G_off`, on `post` with `active` false: `old_text` (text) and `old_rows`, a
  repeater with sub-fields `old_img` (image, ID) and `old_label` (text);
- a third local field group, `G_cat`, active, whose only location rule is `post_category` `==` `C`
  (an en category with fr translation `C_fr`): `cat_text` (text).

Values of `G_off` and `G_cat` are written by field key (`update_field( 'field_old_text', … )`), which
ACF accepts whatever the post's groups are. Before the copy, `S` (en, in `C`) has `nest` with rows
`[ ( A, 'Hats' ), ( A2, 'Scarves' ) ]`, `old_text` `Hello`, `old_rows` with the same two rows, and
`cat_text` `Hello`. `S` is copied to `T` (fr, in `C_fr`), so `T` has every value and reference. After the
copy, `T`'s labels are changed to `Chapeaux` and `Echarpes` (in `nest_items` and in `old_rows`), its
`old_text` and `cat_text` to `Bonjour`.

- **ACF-35** A repeater or flexible content field below a group (issue #124). Given the fixtures, in this
  order, in one test:
  - when the rows of `nest`'s `items` are swapped on `S` (`update_field( 'nest', [ 'items' => [ ( A2,
    'Scarves' ), ( A, 'Hats' ) ] ], S )`), then `T` is unchanged: `nest_items` `2`,
    `nest_items_0_item_img` `A_fr` with `nest_items_0_item_label` `Chapeaux`, and
    `nest_items_1_item_img` `A2_fr` with `nest_items_1_item_label` `Echarpes`;
  - then, when a row `( A, 'Gloves' )` is appended to `items` on `S`, `T` has `nest_items` `3`,
    `nest_items_2_item_img` `A_fr` and `nest_items_2_item_label` `Gloves`, each with its reference, and
    its first two rows still as above;
  - then, when `items` on `S` is set to its first row only, `T` keeps its three rows and `nest_items` `3`.

  Control with `text_sync` `'polylang'`: the swap gives `T` `nest_items_0_item_img` `A2_fr`.
- **ACF-36** A field whose group does not apply to the source (issue #125). Given the fixtures:
  - when `update_field( 'field_old_text', 'Hello!', S )` runs and the rows of `old_rows` are swapped on
    `S` by field key, then `T` keeps `old_text` `Bonjour`, and `old_rows_0_old_img` `A_fr` with
    `old_rows_0_old_label` `Chapeaux`, each with its reference;
  - when `update_field( 'field_cat_text', 'Coucou', T )` runs (`G_cat` does not apply to `T`, which is in
    `C_fr`), then `S` keeps `cat_text` `Hello`;
  - when `S` is removed from `C` and `update_field( 'field_cat_text', 'Hello!', S )` runs, then `T` keeps
    `cat_text` `Bonjour`.

  Control with `text_sync` `'polylang'`: the first write gives `T` `old_text` `Hello!`.
- **ACF-37** [coexistence] Keys that are not ACF still sync under `'keep'`, as ACF-33 says, now that a
  reference alone makes a key ACF. Given the fixtures, `S` and `T` also have `extra` (`one` on `S`,
  `un` on `T`) with `_extra` `yes` on both (another plugin's protected meta, not a field key), and
  `price` (`10` on `S`, `12` on `T`) with no `_price`. When `S` is saved with `extra` `two` and `price`
  `11`, then `T` has `extra` `two` and `price` `11`. Control in the same test: the swap of ACF-35 leaves
  `T`'s `nest_items_0_item_img` `A_fr` (1.3.0 moves it to `A2_fr`).

No new `[security]` criterion: no new setting or user input; ACF-32 covers the setting. No new
`[performance]` criterion: ACF-34 applies as written. Following `parent` looks up each distinct field
(by key or ID) at most once per request through `FieldResolver`'s field cache, and a key whose
reference resolves needs no field group lookup.

## Edge cases
| Input | Expected |
|---|---|
| A repeater in a group in a group (`a_b_rows_0_label`) | Same as ACF-35: the path is followed to any depth. No test (the fixture has one level). |
| A repeater with text inside a flexible content row with text (`blocks_0_inner_1_x`) | The outermost rows field is `blocks`, so the key is a row position of `blocks` and is kept when `T` has it, as in 1.3.0. The inner row count `blocks_0_inner` is kept too, even when it grows: a source row that the translation's row at the same position no longer matches (after an unfollowed reorder) must not receive the source's new rows. A new inner row's keys still reach `T` (ACF-29) but stay hidden until the inner count changes on `T`. |
| A repeater without text inside a group (`box`-like, images only) | No rows field (rule 4): it syncs as in ACF-13. |
| A seamless clone of a group that holds a repeater with text | Rule 1 finds the original sub-field through the stored reference, and rule 3 follows the original's path, so ACF-35 applies. No test. |
| A group-display clone with `prefix_name` on, value without a reference on either post | Resolved only once ACF-18 (`acf-gallery-clone-options.md`) is implemented; until then not ACF by rule 2, unchanged. |
| `_K` holds a field key on the target only (the source value was written with `update_post_meta()`) | ACF by rule 1, resolved through the target's reference. |
| `_K` holds a field key of a deleted field on either post | ACF of unknown type: treated as text and kept (rule 5, owner decision 1). |
| A key under a top-level field of an applying group that rule 1 cannot resolve (no reference on either post, or an ambiguous name) | As in 1.3.0: ACF by name (rule 2), kept as text, or as a row position when that top-level field is a rows field with text. |
| The field group is deleted, and no reference is on either post | Not ACF (rule 2): unchanged, as in 1.3.0. |
| `text_sync` `'polylang'`, module off, or neither ACF nor SCF active | Unchanged (ACF-33). |

## Non-goals
- Moving a translation's text along with reordered rows (owner decision 3 of `acf-sync-text.md`).
- Protecting term meta, options pages or user meta (out of scope, as in `acf.md`).
- Changing how ACF-13 maps IDs: rule 1's new target-reference step is used only to decide what is kept.

## Owner decision (2026-12-13)
1. **A reference to a field ACF cannot find.** `_K` holds a field key, but the field was deleted (or
   its local group is no longer registered). (A) The key is ACF of unknown type, treated as text and
   kept, as the existing edge case "A text field whose type cannot be resolved" does for a field that
   cannot be resolved. (B) Not ACF: it syncs. **Recommendation (chosen): A.** A
   reference is the only sign ACF leaves that a value is a field, and the spec's rule is that an ACF key
   of unknown type never overwrites a translation. The data of a deleted field is no longer shown, so
   keeping it costs nothing on the site.
