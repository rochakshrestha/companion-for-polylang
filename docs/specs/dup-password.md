# Content duplication: password-protected sources (DUP-PASSWORD)

Status: implemented

Owner approval: 2026-12-10. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answer to the open question is under "Owner decisions (2026-12-10)".

Delta over free Polylang: free Polylang's "+" link accepts a source post the user can `read_post` (since 3.9.2, `PLL_Admin_Links::get_objects_from_new_post_translation_request()`), and it copies only terms, selected metas and the featured image, never the title, content or excerpt. DUP (`docs/specs/dup.md`) copies the title, content and excerpt, and checks the same `read_post` (DUP-09). WordPress grants `read_post` on a published post whether or not it has a password (`map_meta_cap()` ignores `post_password`), so a user who could not see a password-protected post's content on the front end without the password gets it in their new draft. This spec closes that gap. It is a separate file so `dup.md` stays `implemented` while this part goes through its own spec, tests and code PRs.

## Polylang hooks and functions used
None beyond those in `docs/specs/dup.md`. The check runs where DUP-09's `read_post` check already runs (`DupModule::request()`).

| Hook or function | Why |
|---|---|
| WordPress `current_user_can( 'edit_post', $source_id )` | A user who can edit the source can already see its content in the editor, so the password does not hide anything from them. |

`post_password_required()` is not used: it reads the visitor's password cookie, a front-end concern. The decision is made on capabilities only.

## Settings
None.

## Data stored
None.

## Acceptance criteria
"A new-translation request" means the same as in `docs/specs/dup.md`. Fixtures: languages `en` and `fr`; a published English post `S` with title, content and excerpt and `post_password = 'secret'`, authored by an administrator.

- **DUP-14** [security] Given a user with the `contributor` role (who can `read_post` `S` but not `edit_post` it), when that user opens a new-translation request for `S`, then the new post's title, content and excerpt stay empty and `cfpll_after_duplicate` does not fire. Control assertions in the same test:
  - an administrator's request for `S` fills all three fields and fires `cfpll_after_duplicate` once;
  - the same contributor's request for a published English post `S2` without a password, authored by an administrator, fills all three fields as in DUP-01. Authors and contributors keep duplicating other people's public posts; only the password changes the outcome.

## Edge cases
| Input | Expected |
|---|---|
| Password-protected source the user authored (a contributor's own pending post, an author's own published post) | The user can `edit_post` it, so it is duplicated. |
| Password-protected source and an `editor` | Can `edit_post` others' posts, so it is duplicated. |
| A private source | Unchanged: DUP-09's `read_post` check decides. |
| The password is removed from the source later | From then on, it is duplicated like `S2`. |

## Non-goals
- What free Polylang itself copies from a password-protected source (terms, metas, featured image): its behaviour, unchanged.
- Copying the post password to the new translation: DUP-06 already keeps everything but the three fields from the source.
- A notice telling the user why the fields stayed empty.

## Owner decisions (2026-12-10)
1. For a password-protected source the user cannot edit, Dup copies nothing: title, content and excerpt all stay empty.
