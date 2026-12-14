# Block IDs in duplicated content (BLK)

Status: implemented

Owner approval: 2026-12-12. The owner approved the spec text in the task, as merged in PR #93. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!--
Draft written from docs/specs/_template.md on 2026-12-12. Not approved. No tests may cite these IDs
until the owner approves the text and adds the `Owner approval:` line in the session.
Block shapes checked on 2026-12-12 against WordPress 7.2 in the wp-env copy (block.json and render
code of core/navigation-link, core/navigation-submenu and core/site-logo).
-->

Delta over free Polylang: free Polylang never changes post content when it copies a translation; it copies taxonomies, metas and the featured image only, and its block code is the language switcher. DUP maps the post, attachment and term IDs in the core media blocks, `core/block` `ref`, `wp-image-N` classes, `[gallery ids]` and same-site `<a href>` links (`dup.md`, "References replaced"). ACF maps the IDs in ACF block data and in `core/query`, `core/latest-posts` and `core/page-list` (`acf.md`, ACF-09 and ACF-10). This module adds the one gap left: the `id` and `url` attributes of `core/navigation-link` and `core/navigation-submenu`, which WordPress renders as the link's `href`. It changes nothing DUP or ACF already maps, and it writes to no post other than the new translation.

## Polylang hooks and functions used
Every Polylang entry is listed in `docs/polylang-api.md`.

| Hook or function | Why |
|---|---|
| `cfpll_duplicate_field` (Companion's filter, see `compat.md`), `post_content`, priority **5** | The one place where the content DUP and BULK duplicate is changed (same as ACF-09). Priority 5 runs before the default 10, so add-ons see the mapped content. |
| `pll_get_post( $id, $lang )` | Translation of a post (or page) named by a navigation link. |
| `pll_get_term( $id, $lang )` | Translation of a term named by a navigation link. |
| `pll_is_translated_post_type( $type )`, `pll_is_translated_taxonomy( $tax )` | Whether the object's type or taxonomy takes part at all. |
| WordPress `get_permalink()`, `get_term_link()`, `get_post()`, `get_term()` | The URL of a translation, and whether the object exists. |
| WordPress `current_user_can( 'read_post', $id )` | The read rule of BLK-12. |

## Settings
None beyond the module's on/off switch.

## Data stored
None. The IDs and URLs it changes are block attributes in the content of the new translation.

## Acceptance criteria
Fixtures used below:
- Languages: en (default), fr and ne. Media support on (it makes no difference to this module, see BLK-07).
- Source page `S` (en, published) that contains the blocks named in each criterion. Translated page `N` (en) with `N_fr`; page `P` (en) with no translation.
- Term `C` (category, en) with translation `C_fr`; term `D` (category, en) with no translation.
- Reusable block `R` (a `wp_block` post, en) with translation `R_fr`.
- The copy is a DUP "+" request, or a BULK copy; both call `cfpll_duplicate_field` for `post_content`.
- An administrator unless a criterion names another user.
- WordPress core renders `core/navigation-link` and `core/navigation-submenu` on the server from their attributes. Their saved markup is a self-closing comment with no inner HTML, so the `href` is built from `url` at render time. The `id` attribute is a JSON **number**, and `kind` is `post-type` or `taxonomy` (`type` holds the post type or taxonomy slug).

**Navigation links and submenus**
- **BLK-01** Given `S` contains `<!-- wp:navigation-link {"label":"About","type":"page","kind":"post-type","id":N,"url":"<permalink of N>"} /-->` inside a `core/navigation` block, and `N` has translation `N_fr`, when `S` is copied to fr, then the attribute `id` is the number `N_fr` (still a JSON number), and the attribute `url` equals `get_permalink( N_fr )`. Control: the same copy with `N` untranslated leaves both attributes unchanged (BLK-06).
- **BLK-02** Given `S` contains a navigation link with `"kind":"taxonomy","type":"category","id":C` and `url` equal to `get_term_link( C )`, and `C` has translation `C_fr`, when `S` is copied to fr, then `id` is the number `C_fr` and `url` equals `get_term_link( C_fr )`.
- **BLK-03** Given a navigation link or submenu whose `url` is not the link of its `id` (an external URL, a hand-typed URL, or a `url` that no longer matches its object), when `S` is copied, then the block's attributes are unchanged, even if `id` has a translation. The link is treated as a custom link. Control: the same copy with the `url` set to the link of `N` maps it (BLK-01). Open question 2 gives the alternative.
- **BLK-04** Given a navigation link whose `kind` and `type` name a post type or taxonomy that is not translated (`pll_is_translated_post_type()` or `pll_is_translated_taxonomy()` is false), when `S` is copied, then the block is unchanged. Control: the same copy with a translated type maps the link.
- **BLK-05** Given `core/navigation-submenu` with the same attributes as BLK-01 and BLK-02, when `S` is copied, then it is mapped by the same rules as the navigation link. Control: a submenu whose `url` is custom is unchanged (BLK-03).

**Untranslated targets**
- **BLK-06** Given a navigation link to `N` where `N` has no translation in fr, when `S` is copied to fr, then the block keeps `id` and `url` unchanged. Control: the same copy into fr, with `N_fr` present, maps the link. (Open question 1 asks whether to drop the ID instead.)
- **BLK-07** The module maps no attachment ID. Given `S` contains `core/image`, `core/cover`, `core/media-text`, `core/file`, `core/gallery`, `core/video` or `core/audio` with a translated attachment, then its output is the one DUP-02 gives, whether Polylang's media support is on or off. Media mapping stays with DUP (`dup.md`).
- **BLK-08** Given a navigation link whose `id` is already the ID of an object in the target language (for example `N_fr` written into `S`), when `S` is copied to fr, then the attributes are unchanged. `pll_get_post( N_fr, 'fr' )` returns `N_fr` itself, and the module treats that as no translation. Control: the same link with `N` maps to `N_fr`.

**Nesting and reusable blocks**
- **BLK-09** Given a navigation link inside `core/navigation`, inside `core/group`, inside `core/columns`, when `S` is copied, then the link is mapped at any depth. The `ref` of `core/navigation` (a `wp_navigation` post) is unchanged (non-goal). Control: the top-level link of the same page is mapped too.
- **BLK-10** Given `S` contains `<!-- wp:block {"ref":R} /-->` and the content of `R` contains a navigation link to `N` with translation `N_fr`, when `S` is copied to fr, then the new page's `ref` is `R_fr` (DUP-03) and no post other than the new page is written: `R`, `R_fr` and `N` keep their content and their `post_modified` values. The IDs inside `R_fr` change only when `R_fr` itself is duplicated. Control: a navigation link placed directly in `S` is mapped in the same copy.
- **BLK-11** Given a reusable block `R` whose content has a `core/block` `ref` back to `S`, when `S` is copied, then the copy finishes in one pass with the output of BLK-01 to BLK-10 (no loop, no recursion, no fatal error). The module does not follow `ref` attributes. Control: a navigation link in `S` is mapped in the same copy.

**Security**
- **BLK-12** [security] Given a user who can `read_post` `N` but not `N_fr` (for example `N_fr` is another author's private page), when that user creates the fr translation of `S` with BULK or the "+" link, then the navigation link keeps `id` `N` and `url` unchanged. Control: the administrator's copy stores `N_fr`. Term IDs are mapped without this check, because terms have no read capability (ACF-08).
- **BLK-13** [security] Given no logged-in user (WP-CLI, cron or an import), when `S` is copied, then IDs are mapped without the read check, as Polylang's own sync does (SYNC-07).

**Coexistence**
- **BLK-14** [coexistence] The module is off by default. `overlaps_pro()` is true, so it does not boot while `POLYLANG_PRO` is defined. With the module off, a copy gives the same content as DUP and BULK alone. Control: with it on, the navigation link of BLK-01 has `id` `N_fr`.
- **BLK-15** [coexistence] With the module on, the callback changes no attribute that DUP maps (the blocks and `wp-image-N` classes of BLK-07, `core/block` `ref`, classic `wp-image-N`, `[gallery]` and `<a href>`) and no attribute that ACF-10 maps (`core/query`, `core/latest-posts`, `core/page-list`). Control: one navigation link in the same fixture does change (BLK-01), so the test fails if the module is absent.
- **BLK-16** [coexistence] Given an add-on's `cfpll_duplicate_field` callback at priority 10, when `S` is copied, then that callback receives content in which the IDs of BLK-01 and BLK-02 are already mapped. Control: at priority 5 the same callback would see the unmapped content.

**Output shape and edge cases**
- **BLK-17** Given content in which nothing can be mapped (unregistered blocks, unicode, escaped JSON, HTML comments, invalid JSON in a block opener, an `id` that is `0`, negative, a string or missing, or the `id` of a deleted post), when it is copied, then the output equals the input byte for byte, and no PHP notice or warning appears. Only a block opener whose attributes change is re-encoded. Control: the same fixture with a valid link to `N` maps that link and nothing else.
- **BLK-18** [performance] Given the module is on, then a front-end request, and an admin request that copies no content, runs no database query from the module. During one copy, the module calls `pll_get_post()` or `pll_get_term()` at most once for each distinct `id` in the content. Control: the query recorder sees the copy's own queries.
- **BLK-19** Given content larger than 1 MB, when it is copied, then the copy finishes without a fatal error or timeout in the test environment.

## Fixtures
`tests/fixtures/blocks/<case>.input.html` and `<case>.expected.html`, with the placeholders DUP uses (`{{post:n}}`, `{{post:n:fr}}`, `{{term:c}}`, `{{term:c:fr}}`). One data-provider test runs them for the target language fr.

| Case | Covers |
|---|---|
| `nav-link-post` | BLK-01: navigation link to a translated page, inside `core/navigation` |
| `nav-link-taxonomy` | BLK-02: navigation link to a translated category |
| `nav-link-custom-url` | BLK-03: `url` that is not the link of `id`, and an external link |
| `nav-link-untranslated-type` | BLK-04: `kind` and `type` of a type that is not translated |
| `submenu` | BLK-05: `core/navigation-submenu` with a translated page |
| `untranslated` | BLK-06: links to a page with no translation |
| `nested-navigation` | BLK-09: navigation inside group inside columns, with `core/navigation` `ref` |
| `reusable-block` | BLK-10: `core/block` `ref` to a reusable block that contains a navigation link |
| `dup-and-acf-attributes` | BLK-15: `core/image`, `core/gallery`, `core/query`, `core/latest-posts`, `core/page-list` (all with translations) unchanged by this module, plus one navigation link that changes |
| `untouched` | BLK-17: unregistered and third-party blocks, unicode, escaped JSON, invalid JSON, `id` that is `0`, negative, string or deleted |

## Edge cases
| Input | Expected |
|---|---|
| A navigation link with no `kind` (older markup) | Unchanged. No object to map. |
| A navigation link whose `id` is a post that no longer exists | Unchanged, no notice (as BLK-17). |
| `url` with a trailing-slash difference from `get_permalink()` | Treated as not equal, so BLK-03 applies (unchanged). |
| Malformed attributes in one opener and valid ones in the next | Only the valid one is mapped. The malformed one is copied unchanged. |
| A navigation link whose `id` is a string (`"12"`) instead of a number | Mapped, and written as the number `N_fr`, which is the type core writes. Open question 6. |
| A navigation link and a `core/image` that name the same post and attachment | The image is mapped by DUP, the link by this module; both use the same translation lookup. |

## Non-goals
- Core blocks that DUP or ACF already map (see the Delta). This module does not repeat them.
- `core/site-logo`. Its attributes are `width`, `isLink`, `linkTarget` and `shouldSyncIcon` (no `id`). The logo comes from the site's logo option, which is not post content, so there is no ID in translated content to map (checked in WordPress 7.2 `block.json` and render code).
- `core/navigation` `ref` and `wp_navigation` posts. `wp_navigation` is not a translated type in free Polylang (`polylang-api.md`, "Posts, sync, duplication").
- Blocks whose attributes hold taxonomy slugs, not IDs: `core/post-terms`, `core/tag-cloud` and `core/categories`. Free Polylang filters their queries by the current language, so they already show the right terms.
- `core/avatar` `userId`, and `core/query` `author`. Users are not translated objects.
- File URLs (`src`, `href` to an upload). A media translation shares its file.
- Changing DUP's own mapping, or ACF's. Any change to `dup.md` or `acf.md` needs its own approval (see Open question 4).
- Site Editor templates and template parts (Phase 3; `core/template-part` references a slug).
- Live sync of content. Polylang never syncs post content, so this module works only when a copy or BULK duplicates content.
- Translating text (AI add-ons use `cfpll_after_duplicate` and `cfpll_after_bulk_translation`).

## Decisions (owner, 2026-12-12)
The owner accepted every recommendation below as written. The spec stays `Status: draft` until the owner approves the spec text in the session.

1. **Untranslated target: keep the source ID, or drop it?** Decision: keep it (BLK-06). This matches DUP-02, DUP-03 and ACF-02. A link that still points at the source-language page keeps working, and the editor shows it so the translator can replace it. Dropping the ID would leave a link with no target.
2. **A navigation link whose `url` is not its `id`'s link.** Decision: leave the whole block unchanged (BLK-03). Mapping `id` alone would give a block whose two attributes disagree, and the rendered `href` would still be the source page.
3. **Module home: a new module with its own switch, or ACF-10 moved here.** Decision: a new module, `BlockIds`, with its own switch, off by default. It works without ACF. Today ACF-10 works without ACF only because the ACF module boots on core blocks too (ACF-07), so ACF's switch covers core blocks by accident. If the owner agrees, ACF-10 moves into this spec, and `acf.md` needs its own owner-approved change to remove it. Until then BLK-15 keeps the two apart.
4. **Read rule for DUP's own mapping.** DUP maps post and attachment IDs (`DUP-02`, `DUP-03`; `ContentTranslator::media()` and `post()`) without the read check that BLK-12 and ACF-08 apply. A translator who cannot read a private translation can still get its ID written into a copy. Decision: add the same check to DUP's mapping in a `dup.md` change that the owner approves separately. This spec does not change DUP.
5. **Navigation links in a block-theme template or a navigation menu.** Links in `wp_navigation` posts (the Site Editor's menus) are outside this spec because that type is not translated (non-goal). Decision: menus stay out of scope. Open a Phase 3 spec if users need translated menus.
6. **String `id` values.** A navigation link saved by an old or third-party tool may hold `id` as a string. Decision: map it and write the number, as core does, so the attribute type matches the core schema.
