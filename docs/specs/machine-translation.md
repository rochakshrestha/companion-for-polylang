# Optional machine translation with the site's own API key (MT)

Status: implemented

Owner approval: 2026-12-18. The owner approved the spec text in the task ("approce and do whatis best for future").

<!-- New module: machine translation. The spec is a draft until the owner approves its text and
proposed decisions. -->

Delta over free Polylang: free Polylang translates posts through the editor or a separate AI add-on
and has no built-in machine translation. Companion's DUP and BULK copy the source text and leave
translation to add-ons (`cfpll_duplicate_field` / `cfpll_after_bulk_translation`), and XLIFF exchanges
text with a CAT tool. This module is an optional workflow for sites that want Companion
itself to call a machine-translation provider with the site's own API key. It adds the post-list
bulk action "Create machine translations": for each selected source post and each missing language
it sends the post's non-empty title, content and excerpt to Google Cloud Translation or Gemini and
creates a **draft** translation filled with the returned text, linked into the post's translation
group with Polylang's normal copy of terms, metas, page template, featured image and sticky state.
The module also has an opt-out automatic translation setting (on by default), so while the module is
on and an API key is saved, saving a post creates its missing draft translations and refreshes the
title, content and excerpt of translations that automatic translation itself created and that have
not been edited by hand since. It never edits translations created by the bulk action or by hand,
never overwrites them, never runs on duplicate, page view or cron, and does not translate terms,
menus, page chrome, ACF fields or page-builder data.

## Third-party APIs used

Both providers are optional choices under the module's `provider` setting; the module calls the one
selected for the bulk action and for automatic save translation, and never falls back automatically
to the other.

| Provider | Fixed request | Authentication |
|---|---|---|
| Google Cloud Translation v2 | HTTPS `POST https://translation.googleapis.com/language/translate/v2`, JSON body with `q` (the non-empty source fields in order title, content, excerpt), `source`, `target`, `format` = `html`, and `key` | API key in the request body, never in a URL, log or output |
| Gemini | HTTPS `POST https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`, JSON body with a prompt holding the non-empty source fields and target language and asking for a JSON object `{title, content, excerpt}`, plus `generationConfig.responseMimeType` = `application/json` | API key in the `x-goog-api-key` request header, never in a URL, log or output |

Language codes sent to either provider are the WordPress locale in lower case with the region
removed: `fr_FR` → `fr`, `ne_NP` → `ne`, `en_US` → `en`. Responses are read through WordPress's HTTP
API (`wp_remote_post()`), with a finite timeout (60 seconds); tests mock HTTP with
`pre_http_request` and never call a real provider. A Google response is JSON
`data.translations[]` with one `translatedText` per sent field in the same order; a Gemini response
is JSON `candidates[0].content.parts[0].text` holding a JSON object with string keys `title`,
`content` and `excerpt`.

## Polylang hooks and functions used

Every Polylang entry is in `docs/polylang-api.md`; those marked **to add** are added by the spec PR.

| Hook or function | Why |
|---|---|
| `pll_is_translated_post_type`, `pll_get_post_language`, `pll_get_post_translations`, `pll_languages_list`, `pll_default_language` | Scope selected posts, read their language and existing translations, and iterate target languages. |
| `pll_insert_post`, `pll_save_post_translations` (through `Adapter::insert_post()` and `Adapter::link_translation()`) | Create each draft translation in its language and link it into the source's translation group. |
| `Capabilities::get_user()->can_translate()` (through `Adapter::can_translate()`) | Skip a target language the current user may not translate into. |
| Polylang's normal copy of terms, metas, page template, featured image and sticky state (through `Adapter::copy_to_translation()`, the existing BULK-07 Adapter method) | Give a machine-translated draft the same copied metadata as a BULK draft; the module owns no copy logic. |

WordPress core: `bulk_actions-edit-{$post_type}`, `handle_bulk_actions-edit-{$post_type}`,
`check_admin_referer( 'bulk-posts' )`, `removable_query_args`, `admin_notices`,
`wp_after_insert_post`, `wp_is_post_revision()`, `wp_is_post_autosave()`, `DOING_AUTOSAVE`,
`wp_update_post()`, `get_post_meta()`/`update_post_meta()`, `current_user_can()`,
`get_current_screen()`, `wp_remote_post()`, `get_option()`/`update_option()`/`delete_option()`,
settings nonce and capability checks (`CORE-12`), and escaping/translatable strings.

## Settings

Stored under `cfpll_settings[mt]` (`HasSettings`):

| Key | Type | Default | Meaning |
|---|---|---|---|
| `provider` | `google` \| `gemini` | `google` | The provider called by the action. Anything else falls back to `google`. |
| `model` | string | `gemini-4-helium` | Gemini model name, sanitized to `[a-z0-9.-]`; ignored for Google. |
| `max_requests` | int, 1 to 1000 | `100` | Maximum provider requests one bulk action or one automatic save run may make; extra translations are stopped and reported (issue #258). |
| `cache` | bool | `true` | Reuse cached translations for unchanged provider, model, language and fields so no duplicate paid request is made (issue #258). |
| `auto_translate` | bool | `true` | When the module is on and a key is saved, saving a post creates missing draft translations and refreshes untouched auto-created translations. Unchecking it stops save-time translation. |

The API key is **not** stored in `cfpll_settings`. It is a write-only field on the module's tab,
stored in the existing non-autoloaded secrets option `cfpll_secrets` under the key `mt` (`Options::SECRETS_NAME`).
Saving a non-empty key updates that key and keeps other modules' secrets; saving an empty key keeps
the existing key; a "Remove saved API key" checkbox deletes only that key (and deletes the option
when no secret remains). The saved key is never printed back into the settings screen or any other output.

## Data stored

- `cfpll_settings[mt]`: `provider`, `model`, `max_requests`, `cache` (autoloaded with the other settings).
- `cfpll_secrets` (existing option): the MT entry `mt` holds the site's provider API key, one string, **not autoloaded**; deleted by uninstall together with the option.
- `cfpll_mt_cache` (not autoloaded): response cache keyed by a hash of provider, Gemini model, source
  and target language and exact source fields, holding translated title/content/excerpt strings, at
  most 200 entries; cleared when the API key is removed and by uninstall (issue #258).
- `cfpll_mt_last_run` (not autoloaded): local last-run counts (time, provider, requests, characters
  sent, cache hits, created, skipped, capped, rate-limited) shown on the settings tab (issue #258).
- `_cfpll_mt_auto` (post meta on translations created automatically on save): a hash of the title,
  content and excerpt automatic translation wrote. It is absent on translations created by hand or
  by the bulk action; a changed hash means the translation was edited by hand and must not be
  overwritten automatically. Uninstall removes all `_cfpll_*` post meta.
- `_cfpll_mt_source` (post meta on translations created automatically on save): the source post ID.
  Used to restore the translation group link if a later save overwrites the source's group with
  stale hidden fields (for example the block editor's legacy metabox save).
- Ordinary posts for created translations. The action's counts travel in the redirect query args
  `cfpll_mt_created`, `cfpll_mt_skipped`, `cfpll_mt_capped` and `cfpll_mt_rate_limited` and are never
  stored in the redirect args.

## Acceptance criteria

Fixtures: languages en (default), fr and ne; translated post type `post` with rewrite rules; an
administrator unless a criterion names another user; a configured API key `test-key`; mocked HTTP
responses for the two providers. `P` is an en post with title `Wool`, content
`<p>Warm wool.</p>` and excerpt `Soft.`; `P_fr` exists when a criterion says so. Default provider is
`google`. "Created like a BULK draft" means the new post uses the same creation rules as BULK-02:
draft status, current author, empty slug, linked into the source group, parent translation rules of
BULK-17, and Polylang's normal copy of terms, metas, page template, featured image and sticky state.

**Settings and key**

- **MT-01** [security] Given an administrator saves the MT tab with provider `gemini`, model
  `gemini-test`, maximum requests `25`, cached translations on, automatic translation on, and API key `test-key`, then `cfpll_settings[mt]` holds exactly
  `provider => gemini`, `model => gemini-test`, `max_requests => 25`, `cache => true`, `auto_translate => true`; the default for `auto_translate` is true; `cfpll_secrets['mt']` holds `test-key`, other secret keys are kept, and the option is not
  autoloaded. Given the tab is saved again with an empty key field and automatic translation unchecked, the saved key stays and `auto_translate` becomes false; given the
  "Remove saved API key" checkbox is checked, the `mt` key is deleted, the cached translations are cleared, and the option is deleted when no other secret remains. Given an invalid provider or
  model, they are sanitized to `google` and `gemini-4-helium`; max requests is clamped to 1..1000. Unknown keys are dropped. A save
  without the `cfpll-options` nonce or by a user without `manage_options` changes nothing (CORE-12).
  Control: a valid save persists the values and the settings screen never contains the saved key.
- **MT-02** [security] Given the module is on, the MT tab is rendered, then the HTML contains a
  password field (`type="password"`) with no value attribute carrying the stored key and no
  placeholder equal to the stored key; the saved key does not appear in the output. A plain
  translation with `&`, `<` or `'` in the provider/model values is escaped and reads back unchanged.

**Action and provider calls**

- **MT-03** Given the module is on, a key is configured and an administrator opens the post list of
  a translated post type, then the bulk actions dropdown has "Create machine translations". It has
  no such entry for an untranslated post type, when no API key is configured, or for a user who
  cannot create posts of that type. Control: with provider `google` and a key, the entry exists.
- **MT-04** Given provider `google`, the mocked Google response returns `Laine` and
  `Pauvre laine.` for `P` in fr and `ऊन` / `नरम ऊन।` in ne, and `P` is selected, when an
  administrator applies the action, then `P` gets fr and ne draft translations with title, content
  and excerpt equal to those responses, each created like a BULK draft (BULK-02, BULK-07, BULK-17),
  and the notice reports 2 created and 0 skipped with the query args
  `cfpll_mt_created`/`cfpll_mt_skipped`. Exactly one HTTPS POST is made to
  `https://translation.googleapis.com/language/translate/v2` per target language (two total), with
  source `en`, targets `fr` and `ne`, the API key in the body, `format` `html`, and `q` holding
  `Wool`, `<p>Warm wool.</p>` and `Soft.` in that order.
- **MT-05** Given provider `gemini` and model `gemini-test`, the mocked Gemini response
  returns a JSON object with French `title`/`content`/`excerpt`, and `P` is selected, when the
  action runs, then a French draft with those fields is created like a BULK draft, exactly one POST
  is made to
  `https://generativelanguage.googleapis.com/v1beta/models/gemini-test:generateContent` with the key
  in the `x-goog-api-key` header and not in the URL, the JSON body asks for a JSON
  `{title, content, excerpt}` object in `application/json`, and the returned fields are written.
  Control: selecting provider `google` does not call the Gemini endpoint.
- **MT-06** Given `P_fr` already exists and `P` has no ne translation, then only `P`'s ne translation
  is created; `P_fr` is unchanged and not sent to a provider. A post that already has every
  translation is left alone and is not counted as skipped. Given a selected source post in French,
  the action creates its missing en/ne translations from the French source fields.
- **MT-07** Given a source post has an empty excerpt, the provider request includes only the
  non-empty fields (title and content) in the fixed order; the created translation's excerpt is
  empty. Given a provider response omits a non-empty source field or returns an empty string for it,
  that language is treated as a failed request, no translation is created, and its source post
  counts as skipped.
- **MT-08** Given the provider returns a `WP_Error`, a non-2xx status, a body that is not the
  provider's JSON shape, a wrong number of Google translations, or invalid JSON for Gemini, then no
  translation is created for that language, the source post counts as skipped, other languages and
  selected posts continue, no PHP warning is raised, and no partial draft post remains. Control:
  with a valid response the translation is created (MT-04).

**Security and limits**

- **MT-09** [security] Given the action request has a missing or invalid `bulk-posts` nonce, an
  action key other than its own, IDs that are not posts of the screen's post type, posts in the
  trash or `auto-draft`, no `read_post` on the source, a password-protected source without
  `edit_post`, a user who cannot create posts of the type, or a user who cannot translate into a
  target language, then no translation is created for the refused post/language and no HTTP request
  is made for it. The handler checks the nonce itself, so this also holds when the handler filter is
  applied outside `edit.php`. With no API key configured, a forged action request makes no HTTP
  request and creates nothing. Control: the administrator's valid request creates the translations
  of MT-04.
- **MT-10** [security] Given a provider request or a failed provider response, then the API key is
  sent only over HTTPS to the selected provider's fixed endpoint (Google body `key` or Gemini
  `x-goog-api-key` header), never to another host, never in a URL/query string, never in a post
  field, option other than `cfpll_secrets`, admin notice, error output or settings HTML. A
  provider error response's body is not printed in the notice. Control: the mocked request of
  MT-04/MT-05 carries the key only in its allowed location and the created post does not contain it.
- **MT-11** Given a selection of more than 10 posts, then only the first 10 (in the order WordPress
  sends them) are processed; the rest count as skipped and the notice says so, with the same
  escaping, removable query args and singular/plural rules as BULK-03. A post counts as skipped
  when it is refused (MT-09) or when at least one of its missing translations could not be created
  (MT-06 to MT-08). Given `max_requests`, no more than that many provider requests are made in one
  action; translations stopped by the cap are counted as capped and named in the notice. Cached
  translations make no provider request and do not consume the cap; an unchanged content hash is
  served from cache and counted as a cache hit (issue #258). The post list shows a pre-run estimate
  of selected posts' requests and characters up to the cap, and the settings tab shows the last
  run's local counts. A 429/503 response is retried once with a short backoff; a persistent rate
  limit is counted and named in the notice without printing the response body or key.

**Coexistence, hook and cost**

- **MT-12** [coexistence] The module is off by default and `overlaps_pro()` is true, so it does not
  boot while `POLYLANG_PRO` is defined. With it off or while Pro is defined, the post list has no
  machine-translation entry, no provider request is made and no other behavior changes. With it on,
  BULK's action, DUP, COMPAT and AI add-ons' hooks are unchanged; an existing translation created by
  hand or by BULK is never overwritten, and the module does not hook `cfpll_duplicate_field` or
  `cfpll_after_bulk_translation`. Control: with it on and a key, the entry exists and MT-04 creates
  translations.
- **MT-13** The action
  `cfpll_after_machine_translation( int $source_id, int $target_id, string $lang, string $provider )`
  fires exactly once per created translation (bulk action or automatic save), after the post, its
  language, its translation group and Polylang's copy exist, and never for a skipped, failed or
  updated one. `$provider` is the setting used (`google` or `gemini`). It does not fire
  `cfpll_after_bulk_translation`.
- **MT-14** [performance] Given the module is on, then a front-end request, an admin request that is
  not a post list, and a post-list request that does not apply the action make no HTTP request and
  run no database query from the module; `cfpll_secrets` is not autoloaded. Applying the action
  makes exactly one HTTP request per target language per processed post and no more than 10 posts'
  requests; a save with automatic translation on makes at most one request per missing or
  auto-created target language and never requests from the drafts it creates or updates; the module
  does not cron, schedule or retry in the background.

**Automatic translation on save**

- **MT-15** Given the module is on, a key is configured, `auto_translate` is on, and an administrator
  with the needed capabilities saves a new post in a translated post type, then the provider is
  called once per missing target language and missing draft translations are created and linked as
  in MT-04/MT-05, each marked `_cfpll_mt_auto`; saving the drafts the module created makes no further
  provider request. Saving a post with automatic translation off, the module off, no key, an
  untranslated post type, an `auto-draft`, revision, autosave or trashed post, or as a user who cannot
  create posts or read the source makes no provider request and creates no translation. Control:
  with automatic translation on, creating an English post yields fr and ne drafts and the
  created-translation hook fires for each.
- **MT-16** Given automatic translation is on and a source post with an auto-created translation is
  saved with a changed title, content or excerpt, then that translation's title, content and excerpt
  are translated and updated, its status and slug are kept, its `_cfpll_mt_auto` marker is refreshed,
  and no created-translation hook fires; saving without a change to those three fields makes no
  provider request. A translation created by hand or by the bulk action (no marker), or an
  auto-created translation whose current fields no longer match its marker because it was edited by
  hand, is left unchanged and makes no provider request; editing such an auto-created translation
  itself does not trigger automatic translation into other languages. A missing target language is
  still created and marked during the same save. Control: the untouched auto-created translation is
  updated on a source edit.

## Fixtures

None. Provider responses are mocked through `pre_http_request` in the tests; no test calls a real
API or needs a real API key.

## Edge cases

| Input | Expected |
|---|---|
| Provider returns text identical to the source | Stored as returned in the draft; not treated as an error. |
| Provider key is invalid/expired (401/403) | No translation created, source counted as skipped, generic notice, no key or response body printed. |
| Network timeout | Same failure path as MT-08; other languages and posts continue. |
| Selection contains a post with a parent whose translation is missing in a target language, and Polylang syncs `post_parent` | That language is skipped as BULK-17 does, not created with parent 0. |
| Selection contains a post with no language | Skipped, counted as skipped. |
| Selection contains a post in the trash or `auto-draft`, or an ID of another type | Skipped; no provider request. |
| Provider returns extra fields or unknown JSON keys for Gemini | Ignored; only string `title`, `content`, `excerpt` are read. |
| Provider returns non-string values for a field | Treated as invalid JSON shape/failed response (MT-08). |
| Google returns HTML entities in `translatedText` | Stored as returned; the provider controls its output format. |
| Post content has block comments, shortcodes, quotes or multibyte text | The source string is sent as stored; the returned value is stored byte for byte as returned, and markup is not rebuilt by the module. |
| API key is blank on save | Existing saved key stays; if none was saved, the action remains unavailable. |
| Both providers are configured? | Only one `provider` value exists; the selected one is called, with no fallback. |
| Source edited while automatic translation is on and a translation was created by the bulk action or by hand | The existing translation is left unchanged; only missing languages are created. |
| Source edited after someone edited an auto-created translation by hand | The edited translation is left unchanged; other untouched auto-created translations are refreshed. |
| Saving a post only to change its slug, featured image or a meta value | Title, content and excerpt are unchanged, so no provider request is made. |
| Status changes from `auto-draft` to `draft`/`publish` on first save | Treated as a save: missing translations are created once. |
| A new automatic translation draft cannot be linked into the source's translation group | The partial draft is deleted; no unlinked draft remains. |
| The block editor's legacy metabox save sends stale empty translation fields after a REST save created auto translations | The next save of the source restores the links of its `_cfpll_mt_source` targets without creating posts or calling the provider again. |

## Non-goals

- Translating terms, taxonomies, menus, widgets, page chrome, site strings, ACF fields or page-builder
  data. ACF and page-builder compatibility are separate Phase 2 items.
- Translating comments, media captions, user profiles or WooCommerce data.
- Automatic translation on duplicate, page load, cron, or any background/retry queue.
- Overwriting translations created by hand or by the bulk action, or overwriting a manually edited
  auto-created translation; selecting target languages or a different status on save; a UI for
  editing provider text before it is saved.
- Glossary management, a user-editable translation memory UI, or exact Google Cloud billing/cost
  figures (the module shows request/character counts, a per-run cap and local last-run counts, and
  links to Google Cloud usage pages).
- DeepL or any provider other than Google Cloud Translation and Gemini; fallback between providers.
- Real provider calls in CI or requiring an API key for the existing test suite.
