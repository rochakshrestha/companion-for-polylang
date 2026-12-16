# Content duplication: blocks after an invalid block opener (DUP-15, ACF-25)

Status: implemented

Owner approval: 2026-12-12. The owner approved the spec text in the task, as in PR #104. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

Delta over free Polylang: free Polylang copies no post content, so it maps no IDs in blocks. DUP (`docs/specs/dup.md`) and ACF (`docs/specs/acf.md`) map IDs in the block openers of copied content. Both find an opener with a regex in the shape of WordPress 6.8's block parser delimiter (`ContentTranslator::OPENER`, `BlockMapper::OPENER`). When one opener holds invalid JSON, that pattern does not stop at the opener's own `-->`. It runs on to the first `}` that is followed by `-->`, which is usually the end of the *next* opener. Both openers then form one match, the JSON does not decode, and the match is copied unchanged. So a valid block after a broken one keeps its source-language IDs. This spec makes the blocks after an invalid opener map as they would without it. It is a separate file so `dup.md` and `acf.md` stay `implemented` while this change goes through its own spec, tests and code PRs.

Probed on 2026-12-12 on `main` (WordPress 7.2), with the module regex and with WordPress's PHP `parse_blocks()`, on three cases:
- `<!-- wp:image {"id":5,"sizeSlug": -->` … `<!-- /wp:image -->` followed by a valid `<!-- wp:image {"id":7} -->` block: `ContentTranslator::OPENER` makes one match whose `attrs` run from `{"id":5,` to the end of `{"id":7}`. `parse_blocks()` returns the whole content as one freeform (null) block, so WordPress does not read the valid image as a block either.
- `<!-- wp:acf/a {"data":{"x": -->` … followed by a valid `<!-- wp:acf/b {"data":{"img":5,"_img":"field_img"}} /-->`: `BlockMapper::OPENER` makes one match, `acf/a`, that ends after `acf/b`'s attributes. `parse_blocks()` again returns one freeform block.
- A broken `navigation-link` opener inside a navigation block, followed by a paragraph and a valid `navigation-link`: one regex match, from the broken opener to the valid link's attributes. Here `parse_blocks()` returns the navigation block, the paragraph and the valid link as a `core/navigation-link` block with its attributes.

WordPress 6.8's PHP `WP_Block_Parser::next_token()` uses the same delimiter pattern as the module regex, so on 6.8 `parse_blocks()` reads the two openers as one in all three cases. The block editor's own JavaScript parser was not checked. The block editor never saves invalid JSON in an opener; such content comes from hand edits, imports or damaged data. Mapping the valid block changes only its IDs, never other bytes, so it does no harm where WordPress reads it as freeform HTML, and it is right where WordPress reads it as a block. The owner chose to map it ("Owner decisions" below).

## Polylang hooks and functions used
None beyond those in `docs/specs/dup.md` and `docs/specs/acf.md`.

## Settings
None.

## Data stored
None.

## Acceptance criteria
Fixtures as in `docs/specs/dup.md` and `docs/specs/acf.md`: languages `en` and `fr`; attachment `A` with translation `A_fr`. "Broken opener" means a block opener whose attributes are not valid JSON and contain no `}` before their own `-->`, for example `<!-- wp:image {"id":5,"sizeSlug": -->`.

- **DUP-15** Given source content with a broken `core/image` opener, followed by its inner HTML and closer, and then a valid `core/image` block whose `id` is `A` and whose HTML has the class `wp-image-A`, when the content is duplicated into `fr`, then the valid block's `id` is `A_fr` and its class is `wp-image-A_fr` (as DUP-02), and the broken block's opener, inner HTML and closer are copied byte for byte. The same content without the broken block maps the same way, so the broken block changes nothing that follows it.
- **ACF-25** Given ACF is active and source content with a broken ACF block opener, followed by a valid ACF block whose `data` holds an image field with value `A` and its `_` reference, when the content is copied into `fr`, then the valid block's value is `A_fr` (as ACF-09) and the broken opener is copied byte for byte. Likewise, a valid `core/query` block after a broken opener has its `taxQuery` term IDs mapped (as ACF-10).

Each criterion's test is red on `main` through its positive assertion (the valid block is not mapped there), so it needs no separate control.

## Fixtures
None. DUP's and ACF's fixture data providers run every case in `tests/fixtures/dup/` and `tests/fixtures/acf/` without `@group pending`, so a new case there would fail CI before the code PR. The tests PR builds the content inline in pending tests instead.

## Edge cases
| Input | Expected |
|---|---|
| A broken opener as the last block of the content | Copied unchanged, no PHP warning (as today). |
| Several broken openers in a row, then a valid block | Each broken one copied unchanged; the valid block mapped. |
| An opener whose invalid JSON does contain `} -->`, such as `{"id":5,} -->` | It still ends at that `-->`: one match, invalid JSON, copied unchanged. Nothing after it is affected (as today). |
| Valid attributes that contain `}` or `-->` inside a string | `serialize_block_attributes()` writes `--` as `--`, so valid saved attributes never hold `-->`. A `}` inside a string does not end the attributes, as today. |
| BULK (`docs/specs/bulk.md`) | It copies content through DUP's `ContentTranslator`, so it gets the same behaviour with no change of its own. |
| BLK (`docs/specs/block-ids.md`) | Its edge case "Malformed attributes in one opener and valid ones in the next: only the valid one is mapped" already asks for this. The BLK code PR uses the same pattern. |
| Content larger than 1 MB | Mapped without a fatal error or timeout in the test environment, as DUP and ACF require today. |

## Owner decisions (2026-12-12)
1. **Map the valid block, or match WordPress's parser?** WordPress itself does not agree with itself here: 6.8's PHP parser never reads the valid block after a broken opener, and 7.2's reads it in the navigation case only (see the probe above). The options were (a) map it, as DUP-15 and ACF-25 say, or (b) match the module regex to WordPress 6.8's parser, keep today's behaviour, withdraw DUP-15 and ACF-25 and change BLK's edge case instead. **The owner chose (a):** the valid block is mapped. The only change is to IDs that would otherwise keep pointing at the source language, and BLK's edge case "Malformed attributes in one opener and valid ones in the next" already asks for the same.

## Non-goals
- Repairing or re-encoding the broken opener. It is copied as it is.
- Matching WordPress's parser for every kind of damaged markup. Only an opener with invalid JSON is in scope.
