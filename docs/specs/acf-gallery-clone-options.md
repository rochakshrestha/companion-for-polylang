# ACF: clone fields and options pages (ACF-18 to ACF-24)

Status: implemented

Owner approval: 2026-12-12. The owner approved the spec text in the task, as merged in PR #94, and re-approved the amended text (ACF-17 withdrawn) in the task on the same day, as changed in PR #102. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

Delta over free Polylang: free Polylang has no ACF integration, and it never copies or syncs options, because an options page's values are not stored on any post or term. This spec amends `docs/specs/acf.md` (implemented) for two field kinds, clone fields and options pages. It adds no new Polylang hook. Its criteria cover only what fails on `main` today, so every new test can be red-first (AGENTS.md).

**Already covered, no new criteria.**
- **Gallery.** `FieldResolver::POST_TYPES` already lists `gallery`, `MetaFilter::translate_post_meta` maps a list item by item and keeps its order and keys, and `IdMapper` keeps an untranslated ID. So `[A, B]` (with `B` untranslated) gives `["A_fr", "B"]` today. That is ACF-02 (list shape and order) with ACF-02's `pics [ "A_fr" ]` fixture and ACF-09 for gallery values inside ACF block `data`. Its tests belong to `acf.md`. The owner's "gallery" request needs no change in this module.
- **Seamless clone (copy, live sync, ACF block `data`).** Every SCF write path stores a seamless sub-field's reference as the sub-field's *original* key, not the combined key: the clone's `update_value()` passes each sub-field through `acf/prepare_field`, which restores `__key` before `acf_update_value()`. Probed on 2026-12-12 with SCF 6.9.11 in the PHPUnit stack, on `main`:
  - the edit form (values nested under the clone key, `acf[field_seo][field_seo_field_seo_img]`), `update_field( 'seo_img', A, S )` and ACF block data (`acf_setup_meta()`) all store `_seo_img` = `field_seo_img`; with `prefix_name` on, the form and block data store `_pseo_seo_img` = `field_seo_img` too;
  - that key resolves, so rule 1 of ACF-13 maps the value: a copy gives `seo_img` and `pseo_seo_img` `A_fr`, and so does live sync of a new value.

  So seamless clones need no change, and the former ACF-17 is withdrawn (its ID is not reused). A combined key (`<clone key>_<sub key>`) appears only in field definitions (`acf_get_fields()`), never in stored data; a hand-written one is the first edge case below.
- **Clone group rows referenced on the source (copy).** A group clone's sub-field keeps its own key, so `_<name>` holds the original sub-field key, and rule 1 of ACF-13 already maps it (see ACF-18 for what does not work yet).
- **Clone field itself.** Its `K` is `''` and `_K` is the clone's key. No mapping applies, and both are copied as they are today (`acf.md` edge case "Flexible content layout list … copied unchanged" and the pure-copy path of ACF-01). No criterion.

## What ACF does (read from source)
Read from Secure Custom Fields 6.9.11 (the copy in the wp-env dev stack, `secure-custom-fields/`) on 2026-12-12. ACF free 6.8.13 has no clone field and no options page. SCF and ACF PRO share the same `acf_*` functions. No row was run on a site yet; open question 4 names the check.

| Fact | Where |
|---|---|
| Clone `update_value()` writes no value of its own. It calls `acf_update_value()` once for each sub-field under the sub-field's prepared key and name, so each sub-field has its own reference. It returns `''`, so the clone's `K` is `''` and `_K` is the clone's key. | SCF `includes/fields/class-acf-field-clone.php:566-620` |
| Seamless clone: `acf_clone_field()` gives the sub-field the key `<clone key>_<sub key>` and keeps the original in `__key`. Its name changes only with `prefix_name`. The clone is then replaced by its sub-fields in `acf_get_fields()` (the `acf/get_fields` filter). On save, `acf/prepare_field` restores `__key`, so `_<name>` holds the original sub-field key (probed, see "Already covered"). | SCF `class-acf-field-clone.php:257-318`, `:124-180`, `:566-620`, `:1148-1162` |
| Group clone: the sub-field keeps its own key. With `prefix_name` its name is `<clone name>_<sub name>`, otherwise its own name. The clone itself is **not** replaced in `acf_get_fields()`, so the top level of ACF-13 sees only the clone field (`type` `clone`), not its sub-fields. | SCF `class-acf-field-clone.php:257-318`, `:101-110` |
| `acf_get_field()` looks a key up in the field store, then the local fields, then the database. A combined key (`<clone key>_<sub key>`) is no field, so `acf_get_field()` returns false for it (probed). No SCF write path stores one, so this matters only for a hand-written reference (first edge case). | SCF `includes/acf-field-functions.php:20-50`, `:124-160` |
| Options page `post_id` defaults to `options`. The decoder reads a string without `_` as type `options` and then falls to `default:`, which treats an unknown format as type `option` with id = the whole string. So `options` gives `wp_options` `options_<name>` and `_options_<name>`. | SCF `includes/class-acf-options-page.php:82`, `includes/acf-wp-functions.php:122-225`, `includes/acf-meta-functions.php:299-325` |
| **A language suffix is already native.** `options_fr` decodes to type `option`, id `options_fr`, so the value goes to `options_fr_<name>` with its reference `_options_fr_<name>`. For any option ID other than `options`, ACF reads a value only when its reference matches the field key. So with no reference, `get_field()` returns no value. | SCF `acf-wp-functions.php:200-225`, `acf-value-functions.php:111-117`, `:117-124` |
| `acf/decode_post_id` (filter on the decoded `type` and `id`) and `acf/validate_post_id` are applied to the post ID arguments. They are the hooks the module can use to send `option` to `option_<lang>` (open question 1). | SCF `acf-wp-functions.php:225`; `includes/revisions.php:24` (the filter's name, its call site to confirm) |

Polylang side: its copy and sync (`pll_copy_post_metas`, `pll_translate_post_meta`) run only for posts and terms, so none of them sees an option. The module reads the language with `pll_current_language()` and the default with `pll_default_language()`, both in `docs/polylang-api.md`.

## Polylang hooks and functions used
| Hook or function | Why |
|---|---|
| `pll_current_language()`, `pll_default_language()` (`docs/polylang-api.md`) | The language an option value belongs to (ACF-20 to ACF-22). |
| `pll_admin_current_language` (filter, `docs/polylang-api.md`, Settings / admin) | Read through `pll_current_language()` in the admin (ACF-22). |
| ACF `acf/decode_post_id` (SCF `acf-wp-functions.php:225`) | Maps the post ID `option` to `option_<lang>` for a non-default language (ACF-20). Called only when the function exists. This is an ACF filter, so it is not in `docs/polylang-api.md`; it is listed here and in the spec PR. |
| ACF `acf_get_field()`, `acf_get_field_groups()`, `acf_get_fields()` | Resolve a clone sub-field by name for live sync (ACF-18). Called only when the function exists. |

## Settings
None beyond the module's on/off switch (ACF module, `acf.md`).

Amended by `acf-option-values.md` (issue #149): ACF-20 to ACF-24 apply only when the ACF module's `option_values` setting is `'language'`. The default, `'shared'`, keeps one set of values for every language.

## Data stored
None written by the module. The option rows of a non-default language (ACF-20) are the `options_<lang>_<name>` rows that ACF's own form and `update_field()` write.

## Acceptance criteria
Fixtures: those of `acf.md` (languages en, fr and ne; objects `A`, `A_fr`, `R`, `R_fr`, `C`, `C_fr`). This spec adds to the same field group:
- `seo` (clone, seamless, `prefix_name` off) of a group `seo_group` with `seo_title` (text) and `seo_img` (image, ID);
- `pseo` (clone, seamless, `prefix_name` on) of the same group, stored as `pseo_seo_title` and `pseo_seo_img`;
- `card` (clone, group display, `prefix_name` on) of `card_group` with `img` (image, ID) and `caption` (text), stored as `card_img` and `card_caption`;
- `plain` (clone, group display, `prefix_name` off) of the same `card_group`, stored as `img` and `caption`. Its `img` must not clash with another field of the group;
- options page `site` (`post_id` `options`, the default) with `footer_img` (image, ID) and `footer_text` (text).

**Clone fields**
ACF-17 is withdrawn: seamless clones already work on `main` (see "Already covered").

- **ACF-18** Given the module is on and `S` has `card_img` `A` and `plain`'s `img` `A` (`_card_img` and `_img` the sub-field key `img`, from `card` and `plain`):
  - When `S` and `T` exist with references, Polylang's `post_meta` sync is on, and `card` is saved with `img` `A` through the clone's key, as the edit form posts it (`update_field( 'field_card', [ 'field_card_img' => A ], S )`), for a row not yet referenced, then `T`'s `card_img` is `A_fr` and `_card_img` is set. The same holds for `update_field( 'img', A, S )` and `T`'s `img` (through `plain`). `update_field( 'card_img', A, S )` by name is not the path: SCF 6.9.11 then stores an empty `_card_img` (probed).
  - The module treats a group clone as a container in rule 2 of ACF-13: with `prefix_name` on it strips the prefix `card_`, and with it off it looks at the clone's sub-field names directly. The two candidates are the same kind (image), so rule 3 does not apply.
  - Control: with the module off, `T`'s `card_img` and `img` are `A`.

  Expected to fail on `main`: `acf_get_fields()` returns the clone, which is not a container in `FieldResolver`, so no candidate is found. Only the live-sync path is new. The copy path (`_card_img` set on the source) already works (rule 1, see "Already covered").
- **ACF-19** [coexistence] Given `POLYLANG_PRO` is defined and the module is on, when a user saves `site` in fr (as ACF-20 with the same values), then the module does not boot, and the values go to the default names (`options_footer_text`) with no `options_fr_` row. Control: without `POLYLANG_PRO`, the same save writes `options_fr_footer_text` as ACF-20 requires, which fails on `main`.

**Options pages**
- **ACF-20** Given the module is on, the default language is `en`, and a user saves `site` with the current language `fr`, `footer_img` `B` (a fr image) and `footer_text` `Bonjour`, then `wp_options` holds `options_fr_footer_img` `B`, `_options_fr_footer_img` (the field key of `footer_img`), `options_fr_footer_text` `Bonjour` and its reference. The default language's `options_footer_text` is unchanged. Control: with the module off, the same save writes `options_footer_text` and nothing for fr.
- **ACF-21** Given the module is on and `site` was saved in `en` only (`options_footer_text` `Hello`, `options_footer_img` `A`), when a front-end request runs in `fr`:
  - `get_field( 'footer_text', 'option' )` returns `Hello` and `get_field( 'footer_img', 'option' )` returns `A`. The fr option has no reference, so ACF's native reference check (`acf-value-functions.php:117-124`) would return nothing, and the module must fall back to the default name for the read.
  - After the fr save of ACF-20, the same calls return `Bonjour` and `B`.
  - When the fr form saved `footer_text` as `''`, then `get_field( 'footer_text', 'option' )` returns `''`. An empty value saved in fr is a value and does not fall back.
  - Control: with the module off, all three calls return the default values.

  Expected to fail on `main`: `get_field( …, 'option' )` in fr reads `options` and returns the default value because no `option_fr` mapping exists; the fr save writes the default names. This is the state the spec changes, so the tests are red on `main` as ACF-20 requires.
- **ACF-22** [security] Given a request that names a language (a parameter `lang=de`, or a hidden field `acf_lang`) when `site` is saved, then the module ignores it: the language is `pll_current_language()`, which in the admin follows the admin language filter. The write still goes through ACF's own capability check (`manage_options` or the page's `capability`). A user without that capability writes nothing, and the fr names stay as they were. Control: a user with the capability and admin language `fr` writes `options_fr_footer_text` (as ACF-20). When the admin language is "all languages" (`pll_current_language()` returns false), the save goes to the default language and the options page shows the notice of open question 3.
- **ACF-23** [coexistence] Given the module is on and an `en` save of `site` (`footer_text` `Hello`), then `options_footer_text` is written and no `options_fr_` row appears. Control: the same save with admin language `fr` writes `options_fr_footer_text` (ACF-20), which fails on `main`.
- **ACF-24** [performance] Given the module is on, a request that reads no ACF option and no clone field runs no database query from the module (queries attributed to Companion code, ACF-12). The language suffix of an options page is resolved once per request. Control: a fr request that reads two options (ACF-21) resolves the suffix once, which fails on `main`.

## Fixtures
None. The former case `acf-block-clone-seamless` went with ACF-17: ACF block `data` stores a seamless sub-field's original key, which `main` already maps.

## Edge cases
| Input | Expected |
|---|---|
| A seamless clone's `_K` holds a combined key (`<clone key>_<sub key>`), written by hand or by an importer; SCF never stores one | Does not resolve, so copied unchanged, no PHP notice (`acf.md`'s first edge case). |
| A clone field itself (`K` `''`, `_K` the clone key) | Copied unchanged (see "Already covered"). |
| A group clone whose `prefix_name` is on and whose sub-field name matches another field of the group | Resolved only when the kind matches (ACF-13, rule 3). Otherwise copied unchanged. |
| A seamless clone inside a repeater or flexible content layout | Outside this version. It resolves through rule 2 as any nested field does, and rule 3 applies when the name is ambiguous. |
| A language slug that contains `_` | `options_<slug>_<name>` is ambiguous with a nested name, so the suffix is not used for that language. The options page then shows an admin notice and the default names apply. |
| The fr options page before any save | Every fr read returns the default-language value (ACF-21). |

## Non-goals
- **Lifts the non-goal in `acf.md`:** "ACF options pages and `acf/options` values" is in scope for option *values* (ACF-20 to ACF-24). Options-page layout meta stays out (`acf-layout-meta.md`, Non-goals).
- Translating the options page title, menu label or capability. Free Polylang does not translate them, and this module adds no strings.
- Relational values of the options (a fr relationship points at whatever the editor picked). There is no copy step, so no mapping applies, as ACF-02 does not apply to options.
- Term-level clone fields on categories and tags (`acf.md`, decision 4).
- Bidirectional relationship values in clones (`acf.md`, edge cases).
- A bulk tool for translating option values.

## Decisions taken while drafting (2026-12-12)
The owner said to take the recommended option for each question. The criteria above already follow these. The spec stays `Status: draft` with no `Owner approval:` line until the owner approves the text.

1. **How the module selects the option name.** Options:
   - (A) map the post ID `option` to `option_<lang>` through `acf/decode_post_id` for a non-default language (recommended). ACF then writes and reads `options_<lang>_<name>` natively, with its reference check. The module adds only the redirect and the fallback of ACF-21.
   - (B) store the whole page as one option per language. Simpler to back up, but one save rewrites every field, and it bypasses ACF's per-field references. Not recommended.
   - Decided: (A).
2. **Fallback when a translation has never been saved.** Options:
   - (A) read the default-language value when the fr option has no reference (recommended, ACF-21). A logo or phone number then shows without a second save. An explicit empty value stays empty.
   - (B) no fallback: an untranslated option shows empty. Matches posts, but every new option looks broken in other languages.
   - Decided: (A).
3. **The admin with "all languages" selected, and which language an options form saves to.** Options:
   - (A) save to the default language and show a notice that names it (recommended, ACF-22).
   - (B) refuse to save until a language is chosen. Stricter, but it blocks a site admin who never uses translations.
   - Decided: (A). The notice is new UI on the options page.
4. **Seamless clone keys (former ACF-17).** The probe this decision asked for ran on 2026-12-12 (SCF 6.9.11, PHPUnit stack, `main`). `acf_get_field()` does return false for a combined key, but no SCF write path stores one: the reference holds the original sub-field key, which `main` already resolves (see "Already covered"). The owner chose on 2026-12-12 to withdraw ACF-17 and its fixture rather than test a state SCF never writes.
5. **Every options page, or a per-page switch (ACF-20 to ACF-24).** Options:
   - (A) every options page is per-language once the module is on (recommended). The module has one switch and no Settings UI (`acf.md`, Settings), and the default names stay as they are, so no value moves.
   - (B) a per-page choice in the options page settings. More control, but it adds a UI this spec does not describe.
   - Decided: (A).
   - Replaced by decision 2 of `acf-option-values.md` (issue #149): one setting, shared values by default.
