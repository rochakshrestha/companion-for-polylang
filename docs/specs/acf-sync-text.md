# ACF: live sync keeps translated text (ACF-28 to ACF-34)

Status: implemented

Owner approval: 2026-12-13. The owner approved the spec text in the task, as opened in PR #118, with the answers recorded under "Owner decisions (2026-12-13)". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. At the owner's request (2026-12-13, PR #119), the hooks table gained the WordPress `update_post_meta` row.

<!-- An amendment to docs/specs/acf.md, which is implemented. It is a separate file so that spec stays
`implemented` while this part goes through its own spec, tests and code PRs (the dup-password.md
precedent). Issue #110. -->

Delta over free Polylang: free Polylang's `post_meta` sync is all or nothing. With it on, every public
custom field of a translated post is written to every translation on each change and on each save of the
post (`pll_save_post` runs `copy()` in sync mode for every listed key), in every direction. ACF keeps
text, media and structure in the same kind of meta, so the ACF module's live sync (ACF-04, ACF-13 and
ACF-15 of `docs/specs/acf.md` and `acf-layout-meta.md`) cannot be used on a site whose ACF fields hold
text: fixing a typo in an English text sub-field overwrites the French translation, and a French edit
overwrites the English. SYNC cannot help: its rules only add exact meta keys (`sync.md`, owner decision 4)
and list "ACF repeater sub-field mapping" as a non-goal. This spec adds one ACF module setting that keeps
ACF text fields out of Polylang's live sync once a translation has its own value, while media,
relational, choice and structure values keep syncing as today.

Evidence (issue #110, 2026-12-12, ACF PRO 6.8.13, `post_meta` sync on, ACF module on, a real field group
with repeaters and a 15-layout flexible content field):

| Action on the en post | Result on fr |
|---|---|
| `add_row` repeater with an image | row added, image mapped to the fr attachment, reference copied |
| `add_row` flexible row with an image | layout list, image and reference correct |
| change an image in a flexible row | fr follows with the fr attachment |
| `delete_row` | value and reference removed |
| reorder flexible rows | correct |
| fix a typo in a text sub-field | **fr translation overwritten with English** |

A French caption edited on the fr post was also synced back onto the en post.

## Polylang hooks and functions used
None beyond those in `docs/specs/acf.md`.

| Hook or function | Why |
|---|---|
| `pll_copy_post_metas` `( array $keys, bool $sync, int $from, int $to, string $lang )`, priority **150** | In sync mode only, removes from the list a text key `K` that `$to` already has (ACF-28, ACF-31), and the keys of a field with text that `$to` already has, except an appended row count or layout list (ACF-30). The priority is after SYNC (10) and the AI add-ons (up to 100, `compat.md`), and before the module's reference callback (200), so a removed `K` takes its `_K` with it. Copy mode (`$sync` false, a new translation) is never filtered. |
| ACF/SCF `acf_get_field()` through the module's `FieldResolver` | The type of the field behind `K`, found as in ACF-13 (reference first, then the parent's sub-field names). Called only when the function exists. |
| WordPress `get_metadata()` (meta already loaded by `copy()` and the meta hooks) | Whether `$to` already has `K`. |
| WordPress `update_post_meta` action `( int $meta_id, int $object_id, string $meta_key, mixed $meta_value )`, priority **5** | The source's new layout list or row count (ACF-30). Polylang's live sync runs on this action at priority 10, before WordPress writes the value, so during `pll_copy_post_metas` the source still holds its old value. The module notes the new value here, for that post and key only, and forgets it once the write is done (`updated_post_meta`). |

## Settings
Under `cfpll_settings[acf]`. `AcfModule` implements `HasSettings` (`module-settings.md`), so it gets its own tab, `admin.php?page=cfpll&tab=acf` (CORE-11, CORE-12):

| Key | Type | Default | Meaning |
|---|---|---|---|
| `text_sync` | `'polylang'` \| `'keep'` | `'polylang'` | `'polylang'`: text fields sync as Polylang's `post_meta` sync decides (today's behaviour). `'keep'`: a translation's own text is never overwritten by live sync; text reaches a translation only where it has none yet. |

## Data stored
Only `cfpll_settings[acf][text_sync]`.

## Acceptance criteria
Fixtures: those of `docs/specs/acf.md` (languages en, fr and ne, SCF, the field group on `post`, `S` and
its fr translation `T` made by a copy, so `T` has every value and reference). Polylang's `post_meta` sync
is on and `text_sync` is `'keep'` unless stated. "Text field" means a field of type `text`, `textarea`,
`wysiwyg` or `link`, at any depth. `T`'s `subtitle` and `blocks_1_quote_text` were changed to
`Bonjour` and `Salut` after the copy.

- **ACF-28** Given the fixtures, when `update_field( 'subtitle', 'Hello!', S )` and
  `update_field( 'blocks', <same rows, quote_text 'Hi!'>, S )` run, and when `S` is then saved with
  `wp_update_post()`, then `T` keeps `subtitle` `Bonjour` and `blocks_1_quote_text` `Salut`, each with
  its reference. In the other direction, `update_field( 'subtitle', 'Coucou', T )` leaves `S`'s `subtitle`
  `Hello!`. Control in the same test: `update_field( 'hero', A2, S )` (an attachment with fr translation
  `A2_fr`) gives `T` `hero` `A2_fr`. Control with `text_sync` `'polylang'`: the first write gives `T`
  `subtitle` `Hello!`.
- **ACF-29** Text reaches a translation that has none. The fixture group gets one more field, so the
  fixtures of the implemented ACF tests stay as they are: `notes`, a repeater with sub-fields `note_text`
  (text) and `note_img` (image, ID), with one row (`Note`, `A`) on `S` before the copy. Given the
  fixtures, when `add_row( 'notes', [ 'note_text' => 'New', 'note_img' => A ], S )` runs, then `T` gets
  `notes` `2`, `notes_1_note_text` `New` and `notes_1_note_img` `A_fr`, each with its reference. A copy
  to a new translation (`T_ne`) copies every text field, as in ACF-01: `text_sync` changes live sync
  only.
- **ACF-30** Rows of a repeater or flexible content field that has a text sub-field ("a field with
  text"). (Owner decision 3.) Once `T` has the
  field: a sub-field key at a row position `T` already has is kept, whatever its type; a key `T` lacks
  (a new row) is copied as in ACF-29; and the row count or layout list syncs only when it grows by
  appending (for flexible content, `T`'s layout list is the start of the source's; for a repeater, the
  count grows). Given the fixtures:
  - when the rows of `blocks` on `S` are swapped (as in ACF-13), then `blocks`, `blocks_0_…` and
    `blocks_1_…` on `T` are unchanged, so every text stays in the row it was translated in;
  - when a `media` row is appended to `blocks` on `S`, then `T` has `blocks` `[ "media", "quote", "media" ]`
    and the new row's keys, mapped as in ACF-13;
  - when `delete_row( 'blocks', 1, S )` runs, then `T` keeps both rows;
  - when `blocks_0_media_img` changes to `A2` on `S`, then `T` keeps `A_fr`: an in-place change inside a
    field with text no longer syncs. This is the price of owner decision 3.

  A field without text (the fixture's `pics`, `related`, and a repeater whose sub-fields are all media
  or relational) syncs as in ACF-13. Control with `text_sync` `'polylang'`: the swap reorders `T`.
- **ACF-31** A deleted text value. Given `T` has its own `subtitle`, when `delete_field( 'subtitle', S )`
  runs, then `T` keeps `subtitle` `Bonjour` and its reference (a translation's text is never deleted by
  sync either). Control: `delete_field( 'hero', S )` deletes `hero` and `_hero` on `T`.
- **ACF-32** [security] The setting is saved through the module's tab (`options.php`) with the
  `cfpll-options` nonce by a user with `manage_options` (CORE-12). Any value other than `'polylang'` or
  `'keep'` is stored as the default. A save without the nonce or capability changes nothing. Control: a
  valid save stores `'keep'`.
- **ACF-33** [coexistence]
  - With `text_sync` `'polylang'`, with the module off, or with neither ACF nor SCF active, every write
    syncs exactly as without this spec (the same meta rows on `T` as in ACF-04 and ACF-13). Control: with
    `'keep'`, ACF-28's first write leaves `T`'s `subtitle`.
  - A non-ACF public meta (`price`, no reference and no resolvable field) still syncs.
- **ACF-34** [performance] Given `text_sync` `'keep'`, a front-end request and an admin request that
  writes no meta run no database query from the module (as ACF-12). During one sync, the module looks up
  each distinct field key at most once per request, and reads only meta `copy()` or the meta hook already
  loaded to know whether `$to` has `K`. Control: the query recorder sees the sync's own queries.

## Edge cases
| Input | Expected |
|---|---|
| `T` has `K` with an empty string | `T` has `K`, so it is kept. (An empty translation is a choice; owner decision 5.) |
| A text field whose type cannot be resolved at the moment of the write (ACF-13, rule 3, for example an ambiguous flexible sub-field name) | Treated as text and kept: unknown keys of an ACF field never overwrite a translation. A non-ACF key (no reference on either post and no resolvable name) is not affected. |
| `select`, `checkbox`, `radio`, `true_false`, `number`, `date`, `color_picker`, `user` | Not text: they sync as today. |
| `link` (`{ url, title, target }`) | Text: its title is text and its URL is often language-specific (owner decision 2). |
| `url`, `email`, `oembed` | Not text: they sync as today. |
| Polylang's `post_meta` sync is off | Nothing changes: the module only removes keys from Polylang's list, and with `post_meta` off ACF keys are not on it unless a SYNC rule adds them. |
| A SYNC rule names a text key (`{ key: 'subtitle' }`) | Kept like any text (owner decision 4): at priority 150 the module cannot tell a key added by a SYNC rule from one Polylang listed. |
| The post is a TranslatePress import (TPI-03 keeps `post_meta` off) | Unchanged. Turning `post_meta` on with `'keep'` becomes safe for imported text; `tp-import.md` is not changed by this spec. |
| ACF options pages, term meta | Out of scope, as in `docs/specs/acf.md`. |

## Non-goals
- Moving a translation's text along when rows are reordered or deleted in the middle (owner decision 3).
- Per-field choices (field keys that always or never sync). This spec chooses by field type only (owner
  decision 6).
- Translating text. New text arrives in the source language, for a translator or an AI add-on.
- Changing Polylang's behaviour for non-ACF custom fields.

## Owner decisions (2026-12-13)
The owner chose the recommended answer to each of the six open questions. The questions are kept with
their options, so the trade-offs stay on record.
1. **Default of `text_sync`.** (A) `'polylang'`: no change for any site until someone opts in. (B)
   `'keep'`: the safer behaviour for most sites, but it changes live sync on every site that has the ACF
   module and `post_meta` on. **Recommendation (chosen): A**, as rule 6 asks ("all off = zero behaviour change")
   and the module is already live on sites; the readme and the setting's description explain when to
   pick `'keep'`.
2. **Which field types count as text.** `text`, `textarea` and `wysiwyg` for sure. Also `link` (its
   title is text, its URL may be language-specific), `url`, `email`, `oembed`? **Recommendation (chosen):**
   `text`, `textarea`, `wysiwyg` and `link`. `url`, `email` and `oembed` keep syncing.
3. **Rows of a repeater or flexible content field with a text sub-field. The recommended answer turns
   off most of the live sync that issue #110 reports as working for such fields** (reorder, delete, and
   image changes inside a row). On a site whose big flexible content field has text in every layout, that
   is most of its live sync. ACF stores rows by position
   (`blocks_0_…`, `blocks_1_…`). A reorder or a deletion in the middle rewrites the rows by position on
   the source, so if structure syncs while text stays, a translation's text ends up in the wrong row.
   (A) Once a translation has the field, its existing rows are its own: keys at positions it already
   has are kept, whatever their type; only appended rows reach it, and the row count or layout list
   syncs only when it grows by appending. A reorder, a middle deletion or an in-place change (even of
   an image) on the source does not reach the translation (ACF-30). (B) The module moves the translation's text along with the rows. ACF rewrites rows one
   key at a time without saying which row moved where, so this would mean guessing a permutation from
   the values. (D) A middle way: a non-text sub-field at position *i* syncs while the layout at *i* is
   the same on both posts; appended rows sync; the row count or layout list syncs only when it grows by
   appending. Image changes in untouched rows keep syncing, but after two rows with the same layout
   are swapped, their images move and their texts do not. (C) No special case: structure syncs and text stays, accepting misplaced text after a
   reorder. **Recommendation (chosen): A.** It never puts text in the wrong row. A reorder, a deletion or an image
   change inside such a field is then redone by hand on the translation, as the readme will say.
   Fields without text keep the full live sync of ACF-13.
4. **SYNC rules naming a text key.** Should an explicit SYNC rule still sync a text key under `'keep'`?
   **Recommendation (chosen): no.** The key list the module filters does not say which plugin added a key, so
   "yes" means the ACF module reads SYNC's settings and matches each key against its rules (post type
   and source language included), coupling the two modules. A site that wants one text field synced
   leaves `text_sync` on `'polylang'`, or waits for per-field choices (question 6).
5. **Empty text on the translation.** Should an empty `T` value count as "has its own text" (kept) or as
   "no text" (filled from the source)? **Recommendation (chosen): kept.** An empty value can be deliberate, and
   filling it would bring source-language text back without anyone asking.
6. **By field type, or also by field.** Issue #110 asks for rules "chosen by field key or field type".
   This draft chooses by type only, with one setting. Per-field choices (a list of field keys that
   always sync, or never do) would need a field picker on the tab and their own criteria.
   **Recommendation (chosen): type only in this spec;** per-field choices in a follow-up if sites ask for them.
