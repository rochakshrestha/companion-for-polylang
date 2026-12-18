# Translation exchange via XLIFF (XLIFF)

Status: implemented

Owner approval: 2026-12-16. The owner approved the spec text in the task. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

Delta over free Polylang: free Polylang has no file exchange for translations, so a translator using a
CAT tool must copy text through the editor by hand. This module adds a basic XLIFF 1.2 export and
import for posts: the site exports the title, content, excerpt and an allow-list of custom fields of
posts in one language, a translator returns the file with `<target>` text filled in, and the import
writes those texts to the matching posts' translations. It creates no posts (BULK already creates
draft translations), never touches slugs, status, language assignments or dates, and stores nothing.

## Polylang hooks and functions used

| Hook or function | Why |
|---|---|
| `pll_languages_list()` | Language choices on the export screen, with names. |
| `pll_get_post_types()` (filter result) | Only post types Polylang translates can be exported. |
| `pll_is_translated_post_type()` | The same check per post type. |
| `pll_get_post_translations()` | On import, the translation of a source post in the target language. |
| `pll_get_post_language()` | On export, posts belonging to the chosen source language. |
| `pll_default_language()` | Preselecting the source language on the export screen. |

WordPress core: `get_post()`, `get_post_meta()`, `update_post_meta()`, `wp_verify_nonce()`,
`current_user_can()`, `add_action()`/`admin_post_*` handlers on a Companion screen, and PHP's
`DOMDocument` for reading XLIFF (no other XML library is added).

## Settings

- The module on/off switch (as every module has).
- `meta_keys`: a text setting, one custom-field key per line, default empty. Only these keys are
  exported and imported. Empty means no custom fields travel in the file.

## Data stored

None. The export is streamed as a download; an imported upload is parsed from the request and
discarded. No option, transient or meta key is written by this module, so uninstall has nothing
extra to remove.

## Acceptance criteria

Fixtures: languages `en` (default) and `fr`. Source posts are `en` posts of a translated post type;
their `fr` translations exist except where a criterion says otherwise. Field keys in trans-units are
`{post_id}:{field}` with field one of `title`, `content`, `excerpt`, or a key from the `meta_keys`
setting. The export is one XLIFF 1.2 document: `source-language` and `target-language` on the file,
one `trans-unit` per field, fields in the order title, content, excerpt, then meta keys in setting
order, posts in ascending ID order.

- **XLIFF-01** Given `en` posts P1 and P2 of a translated post type with title, content and excerpt,
  when an administrator exports `en` → `fr` with no meta keys set, then the file holds one trans-unit
  per field of P1 and P2 with the field's current text in `<source>`, an empty `<target>`, and
  `source-language="en"` and `target-language="fr"`. Control: the same export with `meta_keys`
  holding `price` includes a `price` trans-unit per post that has that field.
- **XLIFF-02** Given posts in other languages, posts of a post type Polylang does not translate, and
  a post with an empty excerpt, when `en` → `fr` is exported, then only the `en` posts of translated
  types appear, and the post with the empty excerpt still gets an excerpt trans-unit with empty
  source and target.
- **XLIFF-03** Given an `en` post with meta `price` (in `meta_keys`) and meta `secret_note` (not in
  it), when exported, then `price` appears in the file and `secret_note` and its value do not appear
  anywhere in the file.
- **XLIFF-04** Given an export file whose targets hold French title, content, excerpt and `price` for
  a post and its existing `fr` translation, when it is imported by an administrator, then the `fr`
  post's title, content, excerpt and `price` meta equal the targets, and the `en` post is unchanged
  field for field.
- **XLIFF-05** Given a file with units for a post whose `fr` translation does not exist and units for
  a post whose translation exists, when imported, then the existing translation is updated (control),
  no post is created for the missing one, and the import report counts the missing one's units as
  skipped.
- **XLIFF-06** Given a file where one unit's target is empty and another's holds text, when imported,
  then the translation's field with the empty target keeps its current value and the other field
  takes the target text.
- **XLIFF-07** [security] Given an upload that is not well-formed XML, a well-formed document whose
  root is not XLIFF, and a document declaring an external entity, when import is attempted, then no
  post or meta is written in any of the three cases, no external resource is fetched, and an error is
  reported instead of an import count.
- **XLIFF-08** [security] Given a user who cannot edit posts (export) or a request with a missing or
  stale nonce (both directions), when export or import is attempted, then no file is downloaded and
  nothing is written. Control: an administrator with a valid nonce exports and imports as in
  XLIFF-01 and XLIFF-04.
- **XLIFF-09** [security] Given a file with a duplicate trans-unit id whose targets differ, when
  imported, then the first target wins and the later unit is counted as skipped in the report.
- **XLIFF-10** [coexistence] Given the module switched off, or `POLYLANG_PRO` defined, when the
  Companion settings are shown, then no XLIFF screen or handler is offered and an upload to the
  module's address changes nothing. Control: with the module on and no Pro, the screen is offered.
- **XLIFF-11** [performance] Given the module on, when the front page is requested, then Companion
  adds no database query for this module (the module registers no front-end hook). Control: the
  export in XLIFF-01 runs and holds the expected units.
- **XLIFF-12** Given the same posts, languages and settings exported twice with nothing saved in
  between, then the two files are byte-identical.

## Fixtures

Golden cases in `tests/fixtures/xliff/`, run by one data-provider test in the tests PR:

| Case | Input | Expected |
|---|---|---|
| `basic` | `en` post P1 (title/content/excerpt) and its export | The import writes the French title/content/excerpt to P1's `fr` translation (`.expected.html` is the translation's content) |
| `meta-allow-list` | Export input post with `price` in settings and `secret_note` not in it | The exported document (`.expected.html`) holds `price` and nowhere `secret_note` |
| `html-content` | Content with tags, entities and a translatable-block opener | Text round-trips byte for byte through export and import |

## Edge cases

| Input | Expected |
|---|---|
| A post whose translation is in the target language but was since trashed | Its units are skipped and counted; nothing is restored. |
| A field holding invalid UTF-8 | That unit's text is replaced by an empty source/target pair on export; the post's other fields still export. |
| `meta_keys` naming a key no exported post has | No trans-unit for it; no error. |
| A target text with markup, quotes and newlines | Stored verbatim as the field value on import. |
| Very large selection (thousands of posts) | The export completes in the test environment without a fatal error; streaming the download is a Phase 3 concern, memory use is not measured in basic. |

## Non-goals

- Creating missing translations on import (BULK's job), or importing terms, media or menus.
- Slugs, status, dates, author, language assignment and post parent: never in the file, never written.
- XLIFF 2.x, segmentation inside a field, formatting tags inside `<source>`/`<target>`, or TMX.
- Machine translation: targets are whatever the returned file holds.
- Anything in the Phase 3 "advanced XLIFF" line of the roadmap.
