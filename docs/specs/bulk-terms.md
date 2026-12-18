# Bulk create term translations (BULK-18 to BULK-27)

Status: implemented

Owner approval: 2026-12-18. The owner approved the spec text in the task ("approce and do whatis best for future").

<!-- An amendment to docs/specs/bulk.md (BULK-01 to BULK-17), which is implemented. It adds a
separate file so the post bulk spec stays implemented while terms go through their own spec, tests
and code PRs. -->

Delta over free Polylang: free Polylang creates term translations one at a time from the term list
and has no bulk action for terms. `docs/specs/bulk.md` adds the bulk action only to post lists. This
amendment adds the same "Create missing translations" bulk action to the list table of every
translated taxonomy. For each selected term it creates a term translation in every language the
term is missing, using Polylang's `pll_insert_term()` and `pll_save_term_translations()`. The new
term copies the source term's name, and its description when the existing BULK `copy_content`
setting is on; its parent is the source parent's translation in the target language. It does not
translate text, copy term meta, or choose languages. The hook `cfpll_after_bulk_term_translation`
lets AI add-ons translate or fill the new terms afterwards.

## Polylang hooks and functions used

Every entry is already listed in `docs/polylang-api.md` (Public API functions, and
`Capabilities::get_user()->can_translate()` through `Adapter::can_translate()`).

| Hook or function | Why |
|---|---|
| `pll_insert_term( $termarr, $language )` | The only way the module creates a term translation. It runs `wp_insert_term()` and assigns the term language. |
| `pll_save_term_translations( $translations )` | Link the new term into the source term's translation group after it exists. |
| `pll_get_term_translations`, `pll_get_term_language`, `pll_languages_list`, `pll_is_translated_taxonomy` | Read the source term's group, language and the languages that are missing; check the taxonomy takes part. |
| `Capabilities::get_user()->can_translate()` (through `Adapter::can_translate()`) | Polylang's per-user language restriction: skip a language the user may not translate into. |
| WordPress `bulk_actions-edit-{$taxonomy}`, `handle_bulk_actions-edit-{$taxonomy}`, `check_admin_referer( 'bulk-tags' )`, `removable_query_args`, `admin_notices`, `get_current_screen()` | The action on term lists and its result notice (BULK-18, BULK-20, BULK-22). WordPress checks the `bulk-tags` nonce before applying the handler filter; the handler checks it itself too. |

## Settings

No new setting. The term action uses `cfpll_settings[bulk][copy_content]` (default `true`, BULK-11):
with it on, a new term copies the source name and description; with it off, only the name is copied
and the description is empty. The per-action limit is `BulkAction::LIMIT` (100), the same constant as
the post action.

## Data stored

Only the existing `cfpll_settings[bulk]`. New terms are ordinary WordPress terms with Polylang's
term language and translation group, and carry no `cfpll_` meta. The counts travel in the existing
redirect query args `cfpll_bulk_created` and `cfpll_bulk_skipped` and are never stored.

## Acceptance criteria

Fixtures: languages en (default), fr and ne; translated taxonomies `category` and `post_tag`; an
untranslated taxonomy `product_cat`; and a translated hierarchical taxonomy `topic` with rewrite
rules (the same test fixtures as `bulk.md`). Terms `Materials` (en, `category`, parent 0,
description `Natural fibres.`), `Raw materials` (en, `category`, parent `Materials`) and `Wool` (en,
`post_tag`, parent 0) exist. `Materials` has an fr translation `Matériaux` and no ne translation;
`Raw materials` and `Wool` have no translations. An administrator unless a criterion says another
user.

**Action and result**

- **BULK-18** [security] Given the module is on, when an administrator opens the term list of a
  translated taxonomy, then the bulk actions dropdown has the entry "Create missing translations".
  It has no such entry on an untranslated taxonomy, on a taxonomy of a user who cannot
  `manage_terms` for it, or when no languages are configured. Control: the administrator's same
  request has the entry.
- **BULK-19** Given `Materials` and `Raw materials` selected on the `category` term list and
  `copy_content` on, when an administrator applies the action, then:
  - `Materials` gets an ne translation; its existing fr translation is not touched;
  - `Raw materials` gets fr and ne translations, each with the translated parent of `Materials`
    (`Matériaux` for fr, and the ne translation created earlier in the same action);
  - every new term has the source name and description byte for byte (no added or lost slashes),
    is in the target language, and its translation group lists the source and every translation;
  - exactly 3 terms are created, the redirect carries `cfpll_bulk_created=3` and
    `cfpll_bulk_skipped=0`, and the notice says "3 translations created."; the same action for
    `Wool` on the `post_tag` list creates its fr and ne translations (2 terms);
  - the new term slugs follow Polylang's term slug behavior: with `share_slugs` off, a collision
    gets Polylang's `<slug>-<lang>` suffix; with `share_slugs` on (and the SLUG module on in
    directory mode), the translation keeps the source slug.
- **BULK-20** Applying the action again to the same selection creates nothing and reports 0 created.
  The term-list notice uses the same escaping and plural rules as BULK-03 and counts a skipped
  source term, not each language. The two query args are removable on a term list as on a post
  list. The post-list action and notice of BULK-01 to BULK-17 are unchanged when the term action is
  also registered.
- **BULK-21** Given `copy_content` is off, then each new term has the source name and an empty
  description.

**Ordering and parent**

- **BULK-22** Given a hierarchical taxonomy and a selection holding both a parent term and its
  child, when the action runs, then the parent is processed before the child, so the child can get
  its parent's translation created earlier in the same action. Given a selected child whose parent
  is not selected and has no translation in a target language, then the child is not created in
  that language and its source term counts as skipped; the other languages and terms continue.
  Given a source term whose translation group lists a term ID that no longer exists in the target
  language, then it is treated as missing and the translation is created.

**Security**

- **BULK-23** [security] Given a user who cannot `manage_terms` for the taxonomy, or who cannot
  translate into a language, then no term is created in that language and the source counts as
  skipped. Given a request with the action and a missing or invalid `bulk-tags` nonce, then no term
  is created; this also holds when the handler filter is applied outside `edit-tags.php`. The
  handler ignores an `action` value other than its own, IDs that are not terms of the screen's
  taxonomy, nonexistent term IDs and terms with no language; each such ID counts as skipped.
  Control: the administrator's same request creates the translations of BULK-19.

**Coexistence and cost**

- **BULK-24** [coexistence] The module is off by default and `overlaps_pro()` is true, so it does
  not boot while `POLYLANG_PRO` is defined. With it off the term lists have no action and nothing
  is created, exactly as without Companion. With it on, the post bulk action, ACF, SLUG and other
  modules behave as before; Polylang's own term slug behavior and term meta hooks are not replaced.
  Control: with it on, the entry exists and the action creates the terms of BULK-19.
- **BULK-25** [performance] Given the module is on, then a front-end request, an admin request that
  is not a term list, and a term-list request that does not apply the action run no database query
  from the module. The action runs a number of queries per created term that does not grow with
  the number of terms on the site.
- **BULK-26** Given a selection of more than 100 terms, then only the first 100 (in the order
  WordPress sends them, parents before their children within that set) are processed; the rest
  count as skipped and the notice says so as BULK-03.
- **BULK-27** The action
  `cfpll_after_bulk_term_translation( int $source_term_id, int $target_term_id, string $lang )`
  fires exactly once per created term, after the term, its language, its parent and its translation
  group exist, and never for a skipped term. It does not fire `cfpll_after_bulk_translation`, which
  stays the post hook of BULK-12.

## Fixtures

None. The term fixtures are built by the tests; the copy behavior uses no HTML transformation.

## Edge cases

| Input | Expected |
|---|---|
| A selected source term already has every translation | Not touched, not counted as skipped. |
| A selected term already has a translation in one language | That existing translation stays; only missing languages are created. |
| A selected term has no language | Skipped, counted as skipped. |
| A term of a taxonomy Polylang does not translate | Skipped; the dropdown has no entry on that screen, so this only arises from a forged request. |
| A selected term is in a non-default language | Treated as the source for the other missing languages, like a post in any language in BULK. |
| A parent term is also selected | Parent's missing translations are created first, then children's translations use them (BULK-22). |
| A parent term is not selected and has no translation in a target language | Child is skipped for that language and counts as skipped (BULK-22). |
| `pll_insert_term()` returns a `WP_Error` (for example an invalid name) | That translation is not created, its source term counts as skipped, and other terms/languages continue without a PHP warning. |
| A term name with quotes, backslashes, entities or multibyte text | Copied byte for byte: no added or lost slashes, no double escaping. |
| A taxonomy that is not hierarchical | Parent is always 0; the same action works. |

## Non-goals

- Translating term names or descriptions. Add-ons use `cfpll_after_bulk_term_translation`.
- Choosing target languages or status in this version: every missing language.
- Copying or translating term meta (including ACF term fields).
- Bulk translations for media and menu items (MEDIA covers media).
- Re-creating or overwriting an existing term translation.
- Background or scheduled processing, progress bars, and selections above the limit.
- Renaming existing term slugs or forcing shared slugs.
