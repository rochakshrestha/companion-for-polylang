# Improved media (MEDIA)

Status: implemented

Owner approval: 2026-11-29. The owner also approved these changes made while writing the tests (2026-11-29):
- MEDIA-01 names the exact sentence the module's tab shows while media translation is off.
- MEDIA-09: the bulk action's handler verifies the `bulk-media` nonce itself, as well as `upload.php`.

Delta over free Polylang: with `media_support` on (Polylang's default is off), free Polylang creates a media translation only one at a time, from the "+" link of the Media screen (`admin.php?action=translate_media`, handled on `admin_init`). `create_media_translation()` then copies title, caption, description and alt text once, and the translation shares the source's file. Free has no bulk action for media translations and does not create them on upload: it never applies `pll_enable_duplicate_media`, it only forces it off while it creates a translation. Its live sync keeps only the file keys (`_wp_attached_file`, `_wp_attachment_metadata`, `_wp_attachment_backup_sizes`, `_wp_attachment_is_custom_header`) and the sync-option terms and metas equal across a media group. Title, caption and description are post fields it never syncs, and `_wp_attachment_image_alt` is protected meta, which its meta sync skips. So a later edit of those four values stays on the edited item. MEDIA adds three things:
- It propagates edits of those four values to the translations that still hold the previous value.
- An optional setting creates translations in every other language on upload, sharing the file.
- A bulk "Create missing translations" action on the Media list reports how many translations it created.

It creates every translation through Polylang's own `create_media_translation()`. It copies nothing that call or Polylang's sync already copies, and never copies or writes a file.

## Polylang hooks and functions used
Every Polylang entry is in `docs/polylang-api.md` (3.9.1).

| Hook or function | Why |
|---|---|
| `PLL()->options['media_support']` (through `Adapter`) | The module does nothing while it is off (MEDIA-01). |
| `PLL()->model->post->create_media_translation( $post_id, $lang )` (through `Adapter`) | The only way the module creates a media translation (MEDIA-05, MEDIA-08). It copies the post, file, metadata and alt text, sets the language, links the translation and fires `pll_translate_media`, which Polylang's sync uses to copy terms and metas. It checks neither capability nor existing translations, so the module checks both first. |
| `pll_get_post_translations`, `pll_get_post_language`, `pll_get_post`, `pll_languages_list` | The translation group of an attachment, its language, and the languages that are missing. |
| WordPress `add_attachment` (priority 20) | Auto-create (MEDIA-05). It runs after Polylang's `set_default_language` (priority 10), so the upload already has its language. `_wp_attached_file` and the `language` term are set before `add_attachment` fires (`wp-includes/post.php`, `wp_insert_post()`). |
| WordPress `attachment_updated` `( $post_id, $post_after, $post_before )` | The previous and new title, caption (`post_excerpt`) and description (`post_content`) for MEDIA-02. |
| WordPress `update_post_metadata` (to read the previous alt before the write), `added_post_meta`, `updated_post_meta` | The previous and new `_wp_attachment_image_alt` for MEDIA-02. |
| WordPress `bulk_actions-upload`, `handle_bulk_actions-upload`, `removable_query_args`, `admin_notices` | The bulk action and its notice (MEDIA-08, MEDIA-09). `upload.php` runs `check_admin_referer( 'bulk-media' )` before it applies `handle_bulk_actions-upload`. |

The module never applies or adds a callback to `pll_enable_duplicate_media`. Polylang Pro's behaviour behind that filter is unknown here, so MEDIA-06 states the result as a count of attachments.

## Settings
These are stored under `tkpll_settings[media]` through `HasSettings` (CORE-11/12) and shown on the module's tab:

| Key | Type | Default | Meaning |
|---|---|---|---|
| `propagate` | `bool` | `true` | Propagate edits of title, alt, caption and description (MEDIA-02 to MEDIA-04). |
| `auto_create` | `bool` | `false` | On upload, create a translation in every other language (MEDIA-05 to MEDIA-07). |

The bulk action (MEDIA-08) has no setting. It is present whenever the module is on.

## Data stored
Only `tkpll_settings[media]`. Media translations are ordinary attachments and Polylang translation groups, created by Polylang. The bulk action's count travels in the redirect's query arg `tkpll_media_created` and is never stored.

## Acceptance criteria
Fixtures used below:
- Languages: en (default), fr and ne, with Polylang's `media_support` on.
- Image `A` (en) is a JPEG with title `Chair`, alt `A red chair`, caption `Our chair` and description `Oak, 2024`.
- `A_fr` is its French translation, made with Polylang's "+" link, so its four values equal `A`'s.
- `A` has no ne translation.
- "The four values" means `post_title`, `_wp_attachment_image_alt`, `post_excerpt` and `post_content`.

**Scope and switches**
- **MEDIA-01** [coexistence]
  - Positive path: given the module is on and `media_support` is on, when an administrator edits `A`'s alt, then `A_fr`'s alt changes (MEDIA-02).
  - Given the module is on but `media_support` is off, when `A`'s alt is edited, a file is uploaded with `auto_create` on, or the Media list is opened, then:
    - no translation changes;
    - no attachment is created other than the upload itself;
    - the bulk actions dropdown has no "Create missing translations" entry;
    - the module's tab shows "Turn on media translation in Languages → Settings → Media first. Until then this module does nothing."

**Propagation**
- **MEDIA-02** Given `propagate` is on, an administrator edits one of the four values of `A` from `old` to `new`, through any of these:
  - the Edit Media screen (`post.php`);
  - the media modal (`wp_ajax_save-attachment`);
  - `wp_update_post()` with `update_post_meta()`;
  - REST `POST /wp/v2/media/<id>`.

  Then every other member of `A`'s translation group whose value for that field equals `old` (exact string comparison) now holds `new`, and a member with any other value is unchanged.

  Translations are peers: an edit of `A_fr` propagates to `A` the same way. The same rule covers empty values, with no special case:
  - an empty `old` fills members that are still empty;
  - an empty `new` clears members that held `old`.
- **MEDIA-03** Given one edit of `A` that changes the alt and the caption, then:
  - each member of the group gets at most one write of each changed field;
  - fields that did not change are not written;
  - a write made by propagation never propagates again: no loop, and `A` is not written back.

  This holds while Polylang's `edit_attachment` sync re-saves the group. Given `propagate` is off, the same edit changes `A` only.
- **MEDIA-04** [security] Given a user with the `author` role who uploaded `A`, so can `edit_post` on `A`, and `A_fr` belongs to another user, so the author cannot `edit_post` on it, when that author edits `A`'s alt, then `A`'s alt changes and `A_fr`'s alt is unchanged. Control assertion: an administrator's same edit changes `A_fr`'s alt.

**Auto-create on upload**
- **MEDIA-05** Given `auto_create` and `propagate` are on, when an administrator uploads one JPEG, with Polylang's admin language filter set to French, through `async-upload.php` (Media → Add New) or REST `POST /wp/v2/media`, then once the request has finished:
  - the upload is in French, and has exactly one translation in en and one in ne;
  - each translation has the same `_wp_attached_file`, `_wp_attachment_metadata` and four values as the upload;
  - its `post_parent` is the translation of the upload's parent, or `0` when that parent has no translation in its language;
  - the uploads folder holds exactly the files WordPress writes for that upload with the module off.

  Values written after the insert, such as REST's `alt_text`, reach the translations through MEDIA-02. Given `propagate` is off, the translations keep the values `create_media_translation()` copied at insert, and the file keys still match through Polylang's sync.
- **MEDIA-06** [coexistence] Given `auto_create` is on, when one file is uploaded with languages en, fr and ne, then the site has exactly 3 new attachments, forming one translation group, and `pll_translate_media` fired exactly 2 times. No attachment that `create_media_translation()` inserts triggers another auto-create. Given `auto_create` is off, the same upload adds exactly 1 attachment.
- **MEDIA-07** [coexistence] Given Polylang's sync options for taxonomies and custom fields are on, then each of these is identical, row for row, to a translation made with Polylang's "+" link of the same source:
  - a translation created by MEDIA-05 or MEDIA-08;
  - its `post_*` fields other than `ID`, `guid`, `post_name` and dates;
  - its meta rows (each meta key exists exactly once);
  - its term relations;
  - its language and translation group.

  The module copies nothing itself.

**Bulk action**
- **MEDIA-08** Given the Media list view (`upload.php?mode=list`), with `A` and image `B` (en, no translations) selected, when an administrator applies the bulk action "Create missing translations", then:
  - `A` gets an ne translation;
  - `B` gets an fr and an ne translation;
  - no other attachment is created;
  - the page redirects back with `tkpll_media_created=3` and shows the notice "3 media translations created." (singular "1 media translation created.", and "No media translations were missing." for 0).

  Applying it again to the same selection creates nothing and reports 0. The query arg is in `removable_query_args` and is printed with `absint()` and escaped.
- **MEDIA-09** [security]
  - Given a request to `upload.php` with the bulk action and a missing or invalid `bulk-media` nonce, then no attachment is created. The handler verifies the nonce itself, so this holds even when `handle_bulk_actions-upload` is applied outside `upload.php`.
  - Given a user without `upload_files`, or an attachment the user cannot `edit_post`, then that attachment gets no translation, and the count covers only the translations actually created.
  - Control assertion: the administrator's same request creates them (MEDIA-08).
  - The action's handler ignores any `action` value other than its own, and post IDs that are not attachments.

**Settings, Polylang Pro, cost**
- **MEDIA-10** [security] Given the module's tab is saved, then `tkpll_settings[media]` holds exactly `propagate` and `auto_create`:
  - each value is `true` only for the checkbox value `1`, and `false` for anything else or when the key is missing;
  - unknown keys are dropped;
  - `sanitize_settings()` returns its own output unchanged.

  A save without the `tkpll-options` nonce, or by a user without `manage_options`, changes nothing (CORE-12).
- **MEDIA-11** [coexistence]
  - The module is off by default, and `overlaps_pro()` is true, so it does not boot while `POLYLANG_PRO` is defined.
  - With the module off, editing `A`'s alt leaves `A_fr` unchanged, an upload adds exactly 1 attachment, and the bulk actions dropdown has no "Create missing translations" entry, exactly as without the toolkit.
  - Control assertion: with the module on, the dropdown has the entry.
- **MEDIA-12** [performance] Given the module is on with both settings on, then each of these runs no database query from the module:
  - a front-end request;
  - an admin request that neither writes an attachment nor applies the bulk action;
  - an attachment save that changes none of the four values.

  The bulk action runs a bounded number of queries per selected attachment that does not grow with the number of attachments on the site.

## Edge cases
| Input | Expected |
|---|---|
| An attachment with no language (uploaded before `media_support` was turned on) | Auto-create and propagation skip it. The bulk action skips it and does not count it. |
| A non-image upload (PDF, MP4) | Same as an image. The alt field doesn't apply, and the other three values follow MEDIA-02. |
| A language added after the upload | Auto-create does not run again; the bulk action creates the missing translation. |
| Deleting one member of a group | The shared file stays on disk while another member uses it (Polylang's `wp_delete_file` guard). Deleting the last member removes it. The module adds nothing. |
| An image's alt or caption changed inside an image block in a post | Only the post's content changes; no attachment is written, so nothing propagates. |
| Values with HTML, quotes, backslashes or multibyte characters | Propagated byte for byte: no added or lost slashes, and no double escaping. |
| `wp_update_post()` that changes only `post_date` or `menu_order` | No propagation (MEDIA-12). |
| Upload through `media_sideload_image()` or `wp media import` | `add_attachment` fires, so `auto_create` applies as in MEDIA-05. |
| A WXR import (WordPress Importer, `WP_IMPORTING` defined) | Auto-create is skipped: the export already holds each translation as its own item, and Polylang's `wp-importer` integration re-links them after `process_posts()` (`integrations/wp-importer/wp-import.php:98,193`). |
| Selected attachment is in the trash | Skipped by the bulk action; not counted. |

## Non-goals
- Translating the text of title, alt, caption or description. Propagation copies values; AI add-ons can translate them afterwards.
- Choosing the target languages of the bulk action or of auto-create: both always cover every missing language in this version.
- A bulk action in the Media grid view (it has no bulk actions UI for plugins).
- Copying, resizing or regenerating files, or any per-language file.
- Changing Polylang's sync of file keys, terms or metas, or adding meta keys to `pll_copy_post_metas`.
- Propagating values when `media_support` is turned on later, for groups created before the module was on.
