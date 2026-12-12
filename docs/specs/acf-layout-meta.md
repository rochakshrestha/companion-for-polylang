# ACF: flexible content layout meta (ACF-LAYOUT-META)

Status: implemented

Owner approval: 2026-12-12. The owner approved the spec text in the task. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answer to the open question is under "Owner decision (2026-12-12)".

Delta over free Polylang: free Polylang copies and syncs only public meta keys, plus the protected keys a `pll_copy_post_metas` callback adds (`sync-post-metas.php:47-79`). The ACF module (`docs/specs/acf.md`) adds each ACF reference `_K`. SCF (and ACF PRO since 6.5) also keeps a flexible content field's disabled rows and custom row labels in a protected key, `_<name>_layout_meta`, which has no reference of its own, so neither Polylang nor the ACF module copies it. A translation without it shows on the front end every row that is disabled on the source, and loses the row labels in the editor. This spec adds that key to the list the ACF module gives Polylang. Polylang still does every write, deletion and sync. It is a separate file so `acf.md` stays `implemented` while this part goes through its own spec, tests and code PRs; the code PR #88 named the gap.

## What SCF does (read from source)
Read from Secure Custom Fields 6.9.11 on 2026-12-12. ACF free 6.8.13 has no flexible content field, so it stores no layout meta.

| Fact | Where |
|---|---|
| A flexible content field stores `_<name>_layout_meta`: `[ 'disabled' => [ row indexes ], 'renamed' => [ row index => label ] ]`, with no reference key of its own. `update_value()` writes it on every save, even with nothing disabled or renamed, after the rows and before the field's own value and reference. A nested flexible content field has its own key, for example `_blocks_0_inner_layout_meta`. | `includes/fields/class-acf-field-flexible-content.php:1349-1442`, `:1327-1331` |
| Outside the editor a disabled row is hidden: `load_value()` skips it, so `get_field( 'blocks' )` returns the other rows, and `pre_load_any_value()` makes `get_field()` of one of its sub-fields by name return `false`. Both read the disabled rows from `_<name>_layout_meta`. The custom labels are shown in the editor only. | `class-acf-field-flexible-content.php:547-571`, `:625-645`, `:657-716`, `:1012-1045` |
| Deleting a flexible content value deletes `_<name>_layout_meta` first: `delete_value()` runs on the `acf/delete_value` action, which fires before `K` and `_K` are deleted. | `class-acf-field-flexible-content.php:1476-1484`, `includes/acf-value-functions.php:348-352` |
| SCF marks the layout meta functions `@since ACF 6.5`, so ACF PRO 6.5 and later stores the same key. Not checked against ACF PRO, which is not installed (`acf.md`, decision 1). | `class-acf-field-flexible-content.php:1003-1115` |

## Polylang hooks and functions used
None beyond those in `docs/specs/acf.md`. The key is added by the ACF module's existing `pll_copy_post_metas` callback (priority 200). Its field is found with the resolution rules of ACF-13 (`FieldResolver`).

## Settings
None. Part of the ACF module's switch.

## Data stored
None. The layout meta it causes on a translation is written by Polylang.

## Acceptance criteria
Fixtures: those of `docs/specs/acf.md` (languages, field group, objects and the source post `S`). The rows of `S`'s flexible content field `blocks` are a `media` row (index 0) and a `quote` row (index 1). "Copy" means Polylang's own copy to a new translation, as in `acf.md`.

- **ACF-14** Given the ACF module is on, it also lists `_K_layout_meta` when all of these hold:
  - `_K_layout_meta` is on the source and holds an array;
  - `K` resolves to a flexible content field by the rules of ACF-13;
  - `K` is still in the key list at priority 200, or, in sync mode, `K` is on neither post. The second case is a first save: SCF writes the layout meta before `K`.

  Polylang then copies, syncs and deletes it like any other listed key. The module never changes its value: it holds row indexes and labels, no IDs, and the labels are copied untranslated. Given `S` is saved with its `media` row labelled `Intro` and its `quote` row disabled, so that `S` stores `_blocks_layout_meta` `[ 'disabled' => [ 1 ], 'renamed' => [ 0 => 'Intro' ] ]`:
  - When `S` is copied to `T` (fr), `T`'s `_blocks_layout_meta` equals `S`'s. Outside the editor, `get_field( 'blocks', T )` returns the `media` row only, and `get_field( 'blocks_1_quote_text', T )` returns `false`. Control: with the module off, `T` has no `_blocks_layout_meta`, and `get_field( 'blocks_1_quote_text', T )` returns `Hi`.
  - Given Polylang's `post_meta` sync is on and `S` and `T` exist as in ACF-13: when `S` is saved again with the `media` row disabled too, `T`'s `_blocks_layout_meta` becomes `[ 'disabled' => [ 0, 1 ], 'renamed' => [ 0 => 'Intro' ] ]`. When `delete_field( 'blocks', S )` then runs, `T` has neither `blocks` nor `_blocks_layout_meta`.
- **ACF-15** [coexistence] A layout meta follows its field's value key: given a callback at priority 99 on `pll_copy_post_metas` removes `blocks`, when `S` is copied, then `T` has neither `blocks` nor `_blocks_layout_meta`. Control: without that callback, the same copy gives `T` both. This adds a third exception to the "only" of ACF-05: the layout meta of ACF-14, listed only with its field.

No new `[security]` criterion: the module reads and writes nothing itself, and no user input is involved. No new `[performance]` criterion: the key is found among the source keys `copy()` and Polylang's live sync have already loaded, and ACF-12 still applies to the module as a whole.

## Edge cases
| Input | Expected |
|---|---|
| `_K_layout_meta` holds a string, for example the field key of a field that is itself named `K_layout_meta` | Handled as that field's reference (ACF-01), not as layout meta. |
| `_K_layout_meta` on the source, but `K` resolves to no flexible content field (a deleted field group, a field of another type, an ambiguous name) | Not listed, so Polylang neither copies nor deletes it. |
| A nested flexible content field (`_blocks_0_inner_layout_meta`) | Same rule, with `K` resolved through its parent (ACF-13). The fixture group has no nested flexible content, so no test covers it. |
| Polylang's `post_meta` sync is on, and the editor disables or renames a row on `T` | Synced to `S` and every other translation, as Polylang syncs any listed key. `disabled` and `renamed` share one value, so one cannot sync without the other (owner decision 1). |
| Layout meta written before ACF 6.5, or by ACF free | There is none. Nothing to copy. |

## Owner decision (2026-12-12)
1. **Under live sync, every language shares one row layout: sync it.** Polylang's `post_meta` sync keeps the flexible content rows themselves identical across translations, so their disabled state and labels are synced too. Disabling or renaming a row on any translation changes all of them. The alternative was to copy the layout meta to a new translation only, so each language could disable and label rows on its own. Without live sync (the default), both behave the same: the layout meta is copied once, when the translation is made.

## Non-goals
- Translating the custom row labels.
- Layout meta of options pages, terms or users (`acf.md`, Non-goals).
