# Compatibility with AI translation add-ons (COMPAT)

Status: draft

<!-- Yoast SEO and Rank Math (sitemaps, canonicals) are in docs/specs/compat-seo.md, written after
SLUG ships: those criteria need SLUG's translated URLs, and gate 5 tracks status per file. -->

Delta over free Polylang: free Polylang does not duplicate content. DUP does, and AutoPoly (`automatic-translations-for-polylang` 1.6.5), EPICWP AI (`epicwp-ai-translation-for-polylang` 4.27.0) and PolyTranslate AI (`polytranslate-ai` 6.0.1) translate content in their own ways. COMPAT changes DUP in two ways, so that a value another plugin supplies always wins over a plain copy.

1. **DUP gives way to a value another plugin has already set (COMPAT-01).** This is defensive. None of the three add-ons, nor `duplicate-content-addon-for-polylang` 2.3.1, fills `default_*` today. DUP's `fill()` currently replaces whatever value it receives, so any plugin that does fill it at an earlier priority would lose its value.
2. **DUP gets one filter, `cfpll_duplicate_field`, so that an add-on can change the copied text on the server before the editor opens.** WordPress's `default_*` filters at priority 11 or later already receive DUP's value. The new filter adds four things:
   - It receives the source ID, the auto-draft ID and the target language as arguments, without the add-on parsing `$_GET`.
   - It runs only after DUP's checks have passed (new-translation request, `read_post` on the source, translated post type).
   - It runs only for fields DUP actually filled.
   - It receives the value after the DUP-02 and DUP-03 replacements.

   `cfpll_after_duplicate` (DUP-07) cannot do this job: when it fires, the filled fields exist only on the post object that is given to the editor, and the auto-draft in the database is still empty.

COMPAT is not a module of its own. It has no switch, no settings and no data. Its criteria constrain DUP, and its code lands in `src/Modules/Dup/`. With DUP off, COMPAT does nothing.

## How the listed add-ons meet our modules (read from their free wp.org code, 2026-11-30)
| Add-on | Where it touches what we touch | Result today |
|---|---|---|
| AutoPoly | On `post-new.php?from_post=…&new_lang=…` it loads its own editor script, which fetches the source through AJAX (`atfp_fetch_post_content`). It filters `pll_copy_post_metas` at priority 99, from its bulk-translation clone class (`ATFP_Posts_Clone`). It does not use `default_*`. | Its translation is made from the source, not from DUP's copy, and it replaces what the editor holds (see edge cases). No conflict. |
| EPICWP AI | Filters `pll_copy_post_metas` at 10 (adds `_elementor_`/`_bricks_` keys on creation) and at 100 (removes WordPress internals). While it writes a translation it suspends Polylang's meta sync (`suspend_meta_sync()`, which also removes `save_object` from `pll_save_post`). Uses `wp_insert_post_data` only to pin a future status. | SYNC writes only through Polylang's copy, so it is suspended too. No overwrite. |
| PolyTranslate AI | Filters `pll_copy_post_metas` and `pll_copy_term_metas` at priority 30 with its per-field choices (`ptai_apply_meta_sync_choices()`: a key whose choice resolves to `remove` or `skip` is dropped, and a `sync` or `copy once` choice can add a key). It translates through its own AJAX action. | It runs after SYNC (priority 10), so its per-field choices have the last word over SYNC's keys. |

Already guaranteed by implemented specs, so this spec does not restate them: DUP-05 (DUP fills only the new auto-draft), SYNC-05 (SYNC never alters title, content, excerpt, status, slug, author or language), and MEDIA-02 (MEDIA changes a media field only where it still equals the previous source value). These contracts, and the fact that SYNC contributes at priority 10, are written up for add-on authors in the readme by the code PR.

## Polylang hooks and functions used
| Hook or function | Why |
|---|---|
| WordPress `default_title`, `default_content`, `default_excerpt` | Where DUP fills a new translation (unchanged). COMPAT reads the incoming value to decide whether to give way (COMPAT-01). |
| `pll_copy_post_metas` | Not hooked by COMPAT. Listed because the readme documents SYNC's priority (10) on it for add-on authors. |

## Hooks added
| Hook | Arguments | Applied |
|---|---|---|
| `cfpll_duplicate_field` (filter) | `string $value, string $field, int $source_id, int $target_id, string $lang` | Once for each field DUP fills, after the DUP-02 and DUP-03 replacements, before the value goes back to WordPress. `$field` is `post_title`, `post_content` or `post_excerpt`. |

## Settings
None. COMPAT follows DUP's on/off switch.

## Data stored
None.

## Acceptance criteria
"A new-translation request" has the meaning given in `dup.md`. "An earlier callback" is a callback on the same `default_*` filter at a priority below 10.

- **COMPAT-01** [coexistence] Given DUP is on and an earlier callback on `default_content` returns `<p>Already translated</p>` for a new-translation request, when the editor opens, then the content is `<p>Already translated</p>`, `cfpll_duplicate_field` is not applied to `post_content`, and the title and excerpt still equal the source's (DUP-01). A field counts as already set when the incoming value is a string other than `''`.
- **COMPAT-02** Given DUP is on and a callback on `cfpll_duplicate_field` returns `strtoupper( $value )` for `post_title`, when a new-translation request opens for a source titled `Chaise`, then the new post's title is `CHAISE`, and the callback received `post_title`, the source ID, the auto-draft ID and the target language slug. When it returns `''`, the field stays empty. When it returns a non-string, DUP's own value is used. `cfpll_after_duplicate` fires (DUP-07) only if at least one field is non-empty after the filter.
- **COMPAT-03** [security] Given a user who can `read_post` the source gets `cfpll_duplicate_field` applied on a new-translation request, when a user who cannot `read_post` the source (another author's private post) opens a new-translation request for it, then `cfpll_duplicate_field` is not applied and the source text reaches no callback.
- **COMPAT-04** [performance] Given DUP is on, when a new-translation request opens for a source with a title, content and excerpt, then `cfpll_duplicate_field` is applied exactly three times, and Companion code runs the same number of database queries with a `cfpll_duplicate_field` callback attached as without one (queries attributed to Companion code as in SYNC-10). On an admin request that is not a new-translation request, and on any front-end request, it is never applied.
- **COMPAT-05** [coexistence] Given `cfpll_duplicate_field` is applied on a new-translation request with DUP on, when DUP is switched off, or `POLYLANG_PRO` is defined, then on the same request `cfpll_duplicate_field` is never applied and an earlier callback's `default_*` values reach the editor unchanged.

A criterion that says something does not happen pairs its test with the positive path first, in the same test (see "Red first" in AGENTS.md).

## Fixtures
None. COMPAT-02 uses DUP's existing `tests/fixtures/dup/` cases only through the DUP tests.

## Edge cases
- An earlier callback returns whitespace only (`' '`): that counts as set (COMPAT-01). DUP does not judge the content.
- An earlier callback sets only the title: the title is kept, and content and excerpt are filled and filtered as usual.
- Earlier callbacks set all three fields: DUP fills nothing, `cfpll_duplicate_field` is never applied and `cfpll_after_duplicate` does not fire (nothing was duplicated, DUP-07).
- A `cfpll_duplicate_field` callback throws: the exception is not caught. A broken add-on must be visible, not silently masked.
- An empty source field (`''`): DUP fills nothing, so `cfpll_duplicate_field` is not applied for it (same as DUP today).
- AutoPoly and DUP on the same new-translation request: the editor opens with DUP's copy. When the user runs AutoPoly's translation, its editor script (`assets/automatic-translate/index.js`, 1.6.5, read 2026-12-03) records the blocks already in the editor, inserts the translated blocks and then removes the recorded ones. It sets the title and excerpt with `editPost()` only where the translation is not empty. The result is AutoPoly's translation alone, with no copy left behind, so COMPAT adds no criterion for it. This was read from the built script, not run on wp-env.
- A second `use_block_editor_for_post` call on the same request: `cfpll_after_duplicate` still fires once (DUP-07).

## Non-goals
- Running an add-on's own translate flow in CI. Those flows need paid API keys. The CI job `ai-addons` (benchmark gate 9) installs each add-on next to Companion and fails on a PHP notice from Companion. It is not cited by these criteria.
- Translating anything ourselves (machine translation is Phase 2).
- Hooks for SYNC or MEDIA writes. Both write only through Polylang's own copy or guard on the previous value, which add-ons can already steer through `pll_copy_post_metas`.
- Yoast SEO and Rank Math output: `compat-seo.md`.
- Detecting a specific add-on by name and changing behaviour for it (see open question 2 for the one exception under discussion).

## Open questions for the owner
1. **Narrowing DUP-01 and DUP-07.** COMPAT-01 is an exception to DUP-01 ("the new post's title, content and excerpt equal the source's"). COMPAT-02 changes when `cfpll_after_duplicate` fires (only if a field is non-empty after the filter). Proposed: add one sentence to DUP-01 and one to DUP-07 in `dup.md`, each pointing at the COMPAT criterion, in the COMPAT tests PR.
2. **Whether to add the filter at all, and its shape.** `cfpll_duplicate_field( $value, $field, $source_id, $target_id, $lang )` is new public API. Once released it cannot change without a deprecation. The alternative is to add nothing and document that add-ons hook `default_*` at priority 11. That is simpler, but each add-on then repeats the request parsing and the `read_post` check.
