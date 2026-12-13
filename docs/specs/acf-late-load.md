# ACF: ACF loaded late, and fresh reads after a sync (ACF-26, ACF-27)

Status: implemented

Owner approval: 2026-12-13. The owner approved the spec text in the task, as opened in PR #113. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/acf.md and docs/specs/acf-layout-meta.md, both implemented. It is a separate
file so they stay `implemented` while this part goes through its own spec, tests and code PRs (the
dup-password.md precedent). Issue #111. -->

Delta over free Polylang: free Polylang copies and syncs post meta but knows nothing of ACF.
`docs/specs/acf.md` adds ACF's reference keys to the copy and maps relational IDs, but only when ACF is
already loaded at `pll_init`: `AcfModule::register()` checks `function_exists( 'acf_get_field' )` once, at
boot, and otherwise adds no meta callback (ACF-07). ACF bundled inside a theme is loaded from the theme's
`functions.php`, after `pll_init`, so on those sites the module never attaches and every copy loses the
ACF references with no notice. Separately, when Polylang's sync writes a translation's meta directly
(`update_post_meta()`), ACF's in-request value cache (`acf_get_store( 'values' )`) still holds the
translation's old values, so `get_field()` on the translation in the same request returns stale rows.
This spec makes the module attach to a late ACF, and makes reads after a sync see the new values.

Evidence (issue #111, 2026-12-12, ACF PRO 6.8.13):
- ACF loaded after Polylang has booted (the timing of a theme include): after an `image` field is saved on
  an English post and copied to French, the module is not booted and the French post has no reference
  (`_hero` is empty).
- Live sync on, a flexible content field's rows reordered on the source: in the same request,
  `get_field( 'blocks', T, false )` returned `[ null, A_fr, B_fr ]`. After
  `acf_get_store( 'values' )->reset()` it returned the correct `[ B_fr, B_fr, null ]`. A normal page load
  is not affected; a script or hook that reads the translation in the same request is.

## Polylang hooks and functions used
None beyond those in `docs/specs/acf.md`. ACF hooks and functions added:

| Hook or function | Why |
|---|---|
| ACF/SCF `acf/init` action | Fired by ACF on WordPress `init`, whether ACF is a plugin or included by a theme. When `acf_get_field()` does not exist at `pll_init`, the module adds its meta callbacks here instead (ACF-26). |
| ACF/SCF `acf_get_store( 'values' )` | ACF's in-request value cache. The module clears the target post's entries after Polylang writes its meta (ACF-27). Called only when the function exists. |
| WordPress `added_post_meta`, `updated_post_meta`, `deleted_post_meta` | Know when Polylang's copy or sync has written a target post's meta (ACF-27). |

## Settings
None.

## Data stored
None.

## Acceptance criteria
Fixtures: those of `docs/specs/acf.md` (languages en and fr, SCF, the field group on `post`, attachment
`A` with translation `A_fr`, source post `S`).

- **ACF-26** [coexistence] Given the module is on and SCF is loaded only after `pll_init` (as a theme's
  `functions.php` loads it) but before WordPress `init`, when `init` has run and `S` (with `hero` = `A`)
  is copied to a new French translation `T`, then `T` has the reference `_hero` and `hero` = `A_fr`, as in
  ACF-01 and ACF-02. ACF-07 still holds: with no ACF at all, no callback is added to
  `pll_copy_post_metas` or `pll_translate_post_meta`, before or after `init`.
- **ACF-27** Given Polylang's `post_meta` sync is on and `S` and its translation `T` have the `blocks`
  flexible content field of ACF-13, and `get_field( 'blocks', T, false )` has been read once in the
  request, when the rows of `S` are reordered and `S` is saved in the same request, then
  `get_field( 'blocks', T, false )` returns `T`'s new rows (the same order as `S`, with IDs mapped to
  French). The same holds for a new translation made by a copy after a read of `T`'s values.

## Edge cases
| Input | Expected |
|---|---|
| ACF is an active plugin (loaded before `pll_init`) | Unchanged: the callbacks are added at boot, as today. |
| ACF is loaded after `init` has already run (for example from a `wp_loaded` callback) | Out of scope: ACF itself does not fully work then. The module does not attach. |
| The module is switched off | Nothing is attached, early or late, and ACF's cache is never touched. |
| A meta write to a post that is not a copy or sync target (an editor saving a field) | The module does not touch ACF's cache; ACF manages its own writes. |
| `acf_get_store()` does not exist (an old ACF) | ACF-27 does nothing; no PHP notice. |

## Non-goals
- ACF options pages and term meta (as in `docs/specs/acf.md`).
- Clearing other plugins' caches, or ACF's caches other than the values store.
- A notice telling the site owner that ACF was loaded late.
