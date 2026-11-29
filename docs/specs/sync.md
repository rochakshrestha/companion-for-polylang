# Basic synchronization (SYNC)

Status: draft

Delta over free Polylang: free Polylang's synchronization (`options['sync']` in `modules/sync/`) is global and all-or-nothing: `post_meta` syncs **every** non-protected custom field (`! is_protected_meta()`) across **every** translated post type, always bidirectionally, and never syncs protected (`_`-prefixed) custom fields except `_wp_page_template`, `_thumbnail_id` (each with its own global checkbox) and media file keys when `media_support` is on. SYNC adds per-field synchronization rules on top of Polylang through `pll_copy_post_metas`: the administrator chooses individual custom fields (including protected `_`-prefixed fields such as `_sku` or `_price`), optionally scoped to one translated post type and optionally restricted to one source language (unidirectional) instead of bidirectional. SYNC also adds a tab under Languages → Toolkit that shows what currently syncs (both Polylang's active global sync options and Toolkit's per-field rules) and from which language. It delegates every meta write, deletion, value translation (`pll_translate_post_meta`) and initial copy to Polylang's `PLL_Sync_Post_Metas`, never copies fields Polylang already syncs a second time, and never touches post status, slug, content or language.

## Polylang hooks and functions used
Every Polylang entry is in `docs/polylang-api.md` (3.9.1).

| Hook or function | Why |
|---|---|
| `pll_copy_post_metas` `( array $keys, bool $sync, int $from, int $to, string $lang )` | Adds matching rule keys for `$from` → `$to` on both ongoing sync (`$sync = true`, via `pll_save_post`, `added_post_meta`, `update_post_meta`, `deleted_post_meta`) and initial `+` copy (`$sync = false`, so protected rule keys are also copied on creation). Polylang wraps the result in `array_unique()`. |
| `pll_save_post` `( int $post_id, WP_Post $post, array $translations )` (priorities 9 and 11, wrapping Polylang's `save_object` at priority 10) | Re-entrancy guard: tracks active post saves so a third-party hook triggered during sync cannot recurse into SYNC again (SYNC-05). |
| `PLL()->options['sync']` (through `Adapter::polylang_sync_keys()`) | Read-only display of Polylang's own active global sync options on the SYNC tab (SYNC-08). |
| `pll_get_post_language( $post_id )`, `pll_is_translated_post_type( $post_type )`, `pll_languages_list()` | Check the source post's language against a rule's `source`, validate translated post types, and populate settings UI choices. |
| WordPress `current_user_can( 'edit_post', $post_id )` | Polylang's `pll_pre_current_user_can_synchronize_post` defaults to `true`, so SYNC checks `edit_post` on both `$from` and `$to` before adding its keys (SYNC-07). |
| WordPress `get_post_type()`, `sanitize_text_field()`, `add_settings_error()` | Scope rules per post type, sanitize meta keys (preserving case, underscores, dots and hyphens), and report rejected blocked keys on save. |

## Settings
Stored under `tkpll_settings[sync]` through `HasSettings` (CORE-11/12) and shown on the module's tab:

| Key | Type | Default | Meaning |
|---|---|---|---|
| `rules` | `list<array{key: string, post_type: string, source: string}>` | `[]` | Each rule names a custom field meta `key`, a `post_type` (`""` for all translated post types, or a translated post type slug), and a `source` language (`"any"` for bidirectional sync from any translation, or a Polylang language slug for unidirectional sync from that language only). |

## Data stored
Only `tkpll_settings[sync]`. No extra options, transients or post meta are written.

## Acceptance criteria
Fixtures used below:
- Languages: `en` (default), `fr` and `ne`.
- Translated post types: `post` (built-in) and `product` (custom post type with `pll_is_translated_post_type( 'product' ) === true`), plus an untranslated custom post type `internal_log`.
- `P_en`, `P_fr`, `P_ne` are linked translations of `post`; `Prod_en`, `Prod_fr` are linked translations of `product`.
- Polylang's `options['sync']` is `[]` (all global sync options off) unless stated otherwise.

**Per-field rules, scoping and direction**
- **SYNC-01** Given Polylang's `post_meta` sync is off and `rules` contains `{ key: 'price', post_type: '', source: 'any' }` and `{ key: '_sku', post_type: '', source: 'any' }`, when an administrator sets `price` to `'25'`, `_sku` to `'CH-01'` and an unconfigured field `local_note` to `'Draft'` on `P_en` through any of:
  - the Edit Post screen (`post.php`);
  - `update_post_meta()` / `add_post_meta()` / `delete_post_meta()`;
  - `wp_update_post()` (triggering `pll_save_post`);
  - REST `POST /wp/v2/posts/<id>` (with a `register_post_meta()` field);

  then `P_fr` and `P_ne` receive `price = '25'` and `_sku = 'CH-01'`, while `local_note` on `P_fr` and `P_ne` is untouched. Empty string values (`''`), multi-value arrays, special characters (`"`, `'`, `\`, multibyte) and deletions (`delete_post_meta()`) propagate the same way.
- **SYNC-02** Given `rules` contains `{ key: 'sku', post_type: 'product', source: 'any' }` and `{ key: 'subtitle', post_type: '', source: 'any' }`, when an administrator saves `Prod_en` and `P_en` each with both `sku` and `subtitle`, then:
  - `Prod_fr` receives both `sku` and `subtitle` (control);
  - `P_fr` receives `subtitle` (control) and its `sku` is unchanged.

  Posts of an untranslated post type (`internal_log`) are never touched.
- **SYNC-03** Given `rules` contains `{ key: 'price', post_type: '', source: 'en' }`:
  - Positive path: when an administrator saves `P_en` with `price = '30'`, then `P_fr` and `P_ne` become `'30'`.
  - Negative path (control above): when an administrator then edits `P_fr` and sets `price = '99'`, `P_en` and `P_ne` remain `'30'`.
  - Given `source` is `'any'`, edits on `P_fr` sync to `P_en` and `P_ne` as peers.
  - SYNC only adds keys, so the direction is enforced only for keys Polylang does not already sync. Given Polylang's `post_meta` sync is on and the key is public (`! is_protected_meta()`), Polylang keeps syncing it from every language, and the tab warns about it (SYNC-08).
- **SYNC-04** Given `rules` contains a protected field `{ key: '_sku', post_type: '', source: 'any' }` and `P_en` has `_sku = 'CH-01'`, when an administrator creates a new French translation via Polylang's "+" link (`PLL()->links->get_data_from_new_post_translation_request()`, then Polylang's `copy()` on `use_block_editor_for_post` priority 5000) and then publishes `P_fr`, then `P_fr` receives `_sku = 'CH-01'` on creation (`$sync = false`) and publishing `P_fr` keeps `_sku = 'CH-01'` on both `P_en` and `P_fr` (does not delete `_sku` on `P_en`).

**Guards and coexistence**
- **SYNC-05** Syncing never alters `post_status`, `post_name` (slug), `post_title`, `post_content`, `post_excerpt`, `post_author`, or a post's language or translation group. Given a third-party callback hooked to `updated_post_meta` or `added_post_meta` calls `wp_update_post()` on the target post `P_fr` while `P_en` is being synced, SYNC's re-entrancy guard prevents any write back to `P_en` and any recursive loop: the save ends, `P_en` keeps the values it was saved with, and each rule key on `P_fr` ends with exactly the rows it would have with the third-party callback removed.
- **SYNC-06** [coexistence] Given Polylang's `options['sync']` already contains `post_meta`, `taxonomies` and `_thumbnail_id`, and `rules` contains `{ key: 'price', post_type: '', source: 'any' }` and `{ key: '_sku', post_type: '', source: 'any' }`, when `P_en` is saved or `price` is updated, then:
  - `price`, `_sku`, `_thumbnail_id` and any other public meta each have **exactly one** row on `P_fr` (no duplicate meta rows);
  - the number of `added_post_meta`, `updated_post_meta` and `deleted_post_meta` events on `P_fr` for `price` equals the number with the module off (SYNC adds no write of its own; `price` is already synced by Polylang, and Polylang's `copy()` deletes and re-adds multi-value keys on every save either way);
  - Polylang's taxonomy sync and `_thumbnail_id` translation via `pll_translate_post_meta` work identically to Polylang without the toolkit.

**Security and settings**
- **SYNC-07** [security] Given a user with the `author` role who can `edit_post` on `P_en` and `P_ne`, while `P_fr` belongs to another user so the author cannot `edit_post` on `P_fr`, when that author saves `P_en` or updates `price` on `P_en`, then `P_en` and `P_ne` get the new `price` (control) and `P_fr` is unchanged. Control assertion: an administrator's same edit updates `P_fr`.
- **SYNC-08** [security]
  - On `admin.php?page=tkpll&tab=sync`, the tab displays a summary of what currently syncs and from which source (Polylang's active `options['sync']` items labelled as Polylang global settings, and each Toolkit rule showing meta key, post type scope and source language), plus accessible form controls (`<label>` for every input/select) to manage `rules`. Given Polylang's `post_meta` sync is on, a rule whose `source` is a language slug and whose key is public is shown with the warning "Polylang's Custom fields sync is on, so this field also syncs from every other language." Control assertion: with `post_meta` off, the same rule shows no warning.
  - Given the tab is saved through `options.php`, `sanitize_settings()` stores only clean `rules` entries:
    - `key` is `trim( sanitize_text_field( ... ) )`; rows with an empty `key` are dropped;
    - blocked internal keys (`_edit_lock`, `_edit_last`, `_wp_old_slug`, `_wp_old_date`, `_wp_trash_meta_status`, `_wp_trash_meta_time`, `_wp_desired_post_slug`, `_encloseme`, `_pingme`, `_wp_attached_file`, `_wp_attachment_metadata`, `_wp_attachment_backup_sizes`, `_wp_attachment_is_custom_header`, `_wp_attachment_image_alt`, and any `_tkpll_*` prefix) and keys Polylang syncs through its own checkboxes (`_thumbnail_id`, `_wp_page_template`) are rejected with an admin notice (`add_settings_error()`) and not stored;
    - rules whose `post_type` is neither `""` nor a translated post type (`pll_is_translated_post_type()`) are dropped;
    - `source` outside `'any'` or active Polylang language slugs falls back to `'any'`;
    - duplicate `(key, post_type)` entries are deduplicated (keeping the first);
    - unknown top-level or row keys are dropped, and `sanitize_settings()` returns its own output unchanged.
  - A save without the `tkpll-options` nonce, or by a user without `manage_options`, changes nothing (CORE-12).

**Module lifecycle and performance**
- **SYNC-09** [coexistence]
  - The module is off by default, and `overlaps_pro()` is `true`, so it does not boot while `POLYLANG_PRO` is defined.
  - With the module off (even if rules are saved in `tkpll_settings[sync]`), saving `P_en` or updating `price` leaves `P_fr` unchanged when Polylang's `post_meta` sync is off, and behaves identically to a site without the toolkit when `post_meta` sync is on.
  - Control assertion: with the module on and the rule configured, the same edit syncs `price` to `P_fr`.
- **SYNC-10** [performance] Given the module is on with configured rules, then each of these runs no database query from the module (`ToolkitForPolylang\` outside tests on the query call stack) and writes no option:
  - a front-end request;
  - an admin request that neither saves a post nor writes post metadata;
  - saving a post of an untranslated post type, or saving a post with no translations.

  `pll_copy_post_metas` is not told which key is being written, so on a meta write to a translated post the callback runs its checks for every rule. It checks in this order and stops at the first mismatch: rule list empty, post type of `$from` against each rule's `post_type`, language of `$from` against `source`, then `current_user_can( 'edit_post' )` on `$from` and `$to`. The first three use only data already in the object cache; the capability check may load `$to`.
  - Control assertion: the query recorder observes queries during the request, and a matching sync save updates the target translation.

## Edge cases
| Input | Expected |
|---|---|
| A post with no language assigned yet, or with no translations | SYNC adds no keys; nothing fails. |
| A rule scoped to a post type later unregistered (plugin deactivated) | Ignored at runtime while missing; dropped on the next save of the SYNC tab. |
| A rule with `source` set to a language later deleted in Polylang | Ignored at runtime (does not match any post language); falls back to `'any'` on the next tab save (SYNC-08). |
| `WP_IMPORTING` is defined (WXR import) | SYNC adds no keys, so imported translations keep their imported meta values regardless of import order. |
| Polylang's `copy()` runs on `pll_save_post` when a rule key exists on `P_fr` but is absent on a saved `P_en` (matching rule direction) | Polylang deletes the key on `P_fr`, matching Polylang's native `post_meta` sync behaviour. |
| Meta value is an object or nested serialized array | Handled by Polylang's `PLL_Sync_Metas` via `pll_copy_post_metas` without extra serialization or slashing by SYNC. |
| No logged-in user (WP-CLI, cron, an import script) | `current_user_can( 'edit_post' )` is false, so SYNC adds no keys and only Polylang's own sync runs (see open question 8). |
| Multisite blog switched (`is_multisite() && ms_is_switched()`) with no languages on switched site | Polylang has no sync context; SYNC adds no behaviour and triggers no notice. |

## Non-goals
- Term meta synchronization rules (`pll_copy_term_metas`): deferred to Phase 3 ("Advanced sync rules").
- Excluding specific keys when Polylang's global `post_meta` sync is enabled (rules are additive in this version).
- Conditional rules, ACF repeater sub-field mapping, or post-object ID remapping inside arbitrary meta values (Phase 2/3).
- Retroactive / bulk sync of existing posts when a new rule is saved.
- Syncing `_wp_attachment_image_alt` or attachment title/caption/description (owned by MEDIA, so `_wp_attachment_image_alt` is a blocked key).
- Re-syncing `_thumbnail_id` or `_wp_page_template`: Polylang's own checkboxes own them, so both are blocked keys.

## Open questions (for owner approval)
1. **Direction default & dynamic `'default'` language:** Should new rules default to `'any'` (bidirectional, matching Polylang's own sync) or unidirectional from the site's default language? And should `source` support only `'any'` + specific language slugs (e.g. `'en'`), or also a dynamic `'default'` option? (Draft defaults to `'any'` + specific language slugs.)
2. **Initial copy (`$sync = false`) for protected keys:** Free Polylang copies all non-protected keys on `+` (`$sync = false`), but skips protected (`_`-prefixed) keys. Should SYNC include matching rule keys on `$sync = false` as well (draft default, preventing bidirectional sync from deleting `_sku` on `P_en` when `P_fr` is first saved), or only on `$sync = true`?
3. **Deleted/omitted keys on `pll_save_post`:** When `$sync = true`, Polylang's `PLL_Sync_Metas::copy()` deletes a synced key on target posts if it is absent from the saved source post. Confirm keeping Polylang's native behaviour (especially important when adding a bidirectional rule for already-existing translations where one side lacks the field).
4. **Additive-only vs exclude rules:** Confirm Phase 1 SYNC rules are strictly additive (select fields to sync when Polylang's global `post_meta` is off, or add protected fields), rather than also offering an "exclude" list when Polylang's global `post_meta` is on. Without one, a one-way rule on a public key does nothing while `post_meta` is on (SYNC-03, warning in SYNC-08); an exclude mode (removing the key from `pll_copy_post_metas` when `$from` is not in the rule's `source`) would make it work.
5. **Protected (`_`-prefixed) custom fields:** Confirm allowing user-specified protected meta keys (like `_price`, `_sku`) while blocking WordPress internal state keys (`_edit_lock`, `_wp_old_slug`, etc.), Polylang media keys, `_wp_attachment_image_alt` (MEDIA), `_thumbnail_id` and `_wp_page_template` (Polylang's own checkboxes), and `_tkpll_*`.
6. **`overlaps_pro()`:** Confirm `SyncModule::overlaps_pro()` should return `true` (switch off when `POLYLANG_PRO` is defined, consistent with `DUP`, `SLUG`, and `MEDIA`) rather than `false`.
7. **AI add-on coexistence (`COMPAT`):** If an AI add-on translates a custom field on a translation, a bidirectional SYNC rule on that same field would push the translated value back to the source. Confirm relying on unidirectional rules + non-translatable field usage for M4, and deferring any programmatic AI-addon pause hook to `COMPAT` (M5) if needed.
8. **No logged-in user:** with the `edit_post` check of SYNC-07, rules never sync from WP-CLI, cron or import scripts. Keep that (draft), or skip the check when there is no current user, as Polylang's own sync does by default?
