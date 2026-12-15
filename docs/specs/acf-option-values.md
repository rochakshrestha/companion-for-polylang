# ACF: options pages share their values unless the site chooses per-language values (ACF-38 to ACF-44)

Status: implemented

Owner approval: 2026-12-14. The owner approved the spec text in the task, as opened in PR #150, and chose the recommended answer to decisions 1 to 3 (recorded under "Owner decisions (2026-12-14)"). The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/acf-gallery-clone-options.md, which is implemented. It is a separate file so
that spec stays `implemented` while this part goes through its own spec, tests and code PRs (the
acf-sync-text-nested.md precedent). Issue #149. -->

Delta over free Polylang: free Polylang never stores or translates options, so an ACF options page has one
set of values for every language. `docs/specs/acf-gallery-clone-options.md` (ACF-20 to ACF-24, released in
1.4.0) gave every options page separate values per language as soon as the ACF module is on, with no way
to turn it off and no notice on update. This spec adds one setting to the ACF module's tab. Its default,
**shared values**, is the behaviour of free Polylang and of Companion before 1.4.0. Separate values per
language (ACF-20 to ACF-24, unchanged) apply only when the site chooses them. The spec also tells the
editor where a per-language value goes, and tells the admin when values saved per language in 1.4.0 are
being ignored.

Why (issue #149, Companion 1.4.0, Polylang 3.9.3, ACF PRO 6.8.13): on many sites an options page holds
settings that are the same in every language (colours, layout switches, logos, IDs). Polylang keeps the
admin language filter between visits, so an editor who saves such a page while the admin bar shows a
non-default language writes `options_<lang>_<name>`, usually without noticing. From then on that language
no longer follows later changes saved in the default language. The ACF-22 notice appears only for "all
languages" and for slugs with `_`, so nothing on the page warns the editor.

## Polylang hooks and functions used
None beyond those in `docs/specs/acf-gallery-clone-options.md`. `pll_languages_list()`, `pll_current_language()`
and `pll_default_language()` (`docs/polylang-api.md`) name the languages in the notices (ACF-41, ACF-42).
ACF `acf_get_field()` checks a stored reference (ACF-41), and is called only when it exists. The setting
is saved through the module's tab like `text_sync` (`module-settings.md`, CORE-11, CORE-12).

## Settings
Under `cfpll_settings[acf]`, next to `text_sync` (`acf-sync-text.md`):

| Key | Type | Default | Meaning |
|---|---|---|---|
| `option_values` | `'shared'` \| `'language'` | `'shared'` | `'shared'`: an options page has one set of values for every language, as with the module off. `'language'`: separate values per language, as in ACF-20 to ACF-24. |

A site whose stored settings have no `option_values` key (every site that ran 1.4.0, and every new
install) gets `'shared'`. The tab shows the setting as a select labelled "Options pages", with the choices
"Same values in every language" and "Separate values for each language" and a description of what each
does.

## Data stored
Only `cfpll_settings[acf][option_values]`. The module still writes no option rows of its own. The
`options_<lang>_<name>` rows that ACF wrote in per-language mode are never deleted, moved or changed by
this spec, in either mode. Uninstall removes `cfpll_*` data only, as before.

## Acceptance criteria
Fixtures: those of `acf-gallery-clone-options.md` (languages en, the default, fr and ne; options page
`site` with `post_id` `options`, fields `footer_img` (image, ID) and `footer_text` (text)).

**ACF-20 to ACF-24 under the new setting.** They hold as written when `option_values` is `'language'`.
Their tests, and the control of ACF-19, set `option_values` `'language'` in their setup. That changes
existing tests, so it is part of the tests PR, not the code PR (which may only remove pending markers). On
`main` the key is ignored, so those tests stay green there.

**Default: shared values**
- **ACF-38** Given the module is on with its default settings, and a stored `cfpll_settings[acf]` that has
  only `text_sync` (as 1.4.0 stored it), when a user saves `site` with the admin language `fr`,
  `footer_text` `Bonjour` and `footer_img` `B`, then `wp_options` holds `options_footer_text` `Bonjour`
  and `options_footer_img` `B` with their references, and no `options_fr_` row exists. A front-end request
  in `fr` and one in `en` then both get `Bonjour` from `get_field( 'footer_text', 'option' )`. The module's
  settings read `option_values` `'shared'`. Control: with `option_values` `'language'`, the same save writes
  `options_fr_footer_text` (ACF-20).

  Expected to fail on `main`: every fr save writes `options_fr_` rows.
- **ACF-39** Values saved per language are kept, and ignored while values are shared. Given `site` was
  saved in `en` (`options_footer_text` `Hello`) and in `fr` with `option_values` `'language'`
  (`options_fr_footer_text` `Bonjour` and its reference), when `option_values` is set to `'shared'`:
  - a front-end request in `fr` gets `Hello`;
  - a save of `site` with the admin language `fr` and `footer_text` `Salut` writes `options_footer_text`
    `Salut`, and `options_fr_footer_text` is still `Bonjour` with its reference;
  - after `option_values` is set back to `'language'`, a front-end request in `fr` gets `Bonjour` again,
    and one in `en` gets `Salut`.

  Expected to fail on `main`: the setting does not exist, so the fr request gets `Bonjour` and the fr save
  writes `options_fr_footer_text`.

**The setting**
- **ACF-40** [security] `option_values` is saved through the module's tab (`options.php`) with the
  `cfpll-options` nonce by a user with `manage_options` (CORE-12). Any value other than `'shared'` or
  `'language'` is stored as `'shared'`. Saving it leaves `text_sync` as submitted (`'keep'` stays `'keep'`).
  A save without the nonce, or by a user without `manage_options`, changes nothing. Control: a valid save
  stores `'language'`.

**Notices**
- **ACF-41** Given `option_values` `'shared'` and a reference row `_options_fr_footer_text` whose value is
  the field key of `footer_text` (written in per-language mode), when the ACF tab
  (`admin.php?page=cfpll&tab=acf`) is shown, then it shows an info notice. The notice names Français, says
  that the options-page values saved separately for it are not used while values are shared, that nothing
  was deleted, and that choosing "Separate values for each language" uses them again. It names no other
  language. A row counts for a language only when its value is the key of a field whose name is the rest
  of the row name (`footer_text`), so a default-language field named `fr_title` (`_options_fr_title`) does
  not count for fr. With no such row, or with `option_values` `'language'`, the tab shows no such notice.
  The same holds on the options page: when `site` opens with the admin language `fr` and values shared,
  it shows an info notice that values saved separately for Français are not used, that the page shows and
  saves the values every language shares, and that the setting is on the ACF tab of Companion's settings.
  With the admin language `en`, or `ne` (no row), the page shows no such notice. So a site that translated
  its options on purpose in 1.4.0 is told where an editor looks, not only on the settings tab.
  Control: the notice with the fr row, shown first in the same test.
- **ACF-42** Given `option_values` `'language'` and the admin language `fr`, when a user opens `site`,
  then the page shows an info notice that names Français and English: its values are saved for Français
  only, other languages keep their own values, and a field never saved in Français shows the English
  value. The notice is shown when the page opens, before any save, and again after a save. With the admin
  language `en`, or with `option_values` `'shared'` and the admin language `fr`, the page shows no such
  notice. The "all languages" notice of ACF-22 is unchanged. Control: the fr notice, shown first in the
  same test.

**Coexistence and cost**
- **ACF-43** [coexistence] Given the module is on and `option_values` `'shared'`, the module adds no
  `acf/decode_post_id` or `acf/load_value` callback and shows neither the ACF-22 nor the ACF-42 notice,
  so ACF reads and writes options exactly as with the module off. The only addition is ACF-41's notice. The module's other behaviour is unchanged:
  ACF-13's reference copy for posts, and `text_sync` `'keep'` (ACF-28). With `POLYLANG_PRO` defined the
  module still does not boot (ACF-19). Control: with `'language'`, the `acf/decode_post_id` callback is
  registered.
- **ACF-44** [performance] The check for stored per-language rows (ACF-41) runs only while the ACF tab or
  an ACF options page is shown, and runs at most one query of its own there (one `LIKE` query on
  `wp_options`, its pattern escaped with `$wpdb->esc_like()`). Field lookups through `acf_get_field()` are
  ACF's own and are not counted. A front-end request, and an admin request for any other page, run no query
  from the module for it (queries attributed to Companion code, ACF-12). Control: showing the tab with the
  fr row of ACF-41 runs that one query.

## Fixtures
None.

## Edge cases
| Input | Expected |
|---|---|
| `option_values` `'shared'` and a language slug that contains `_` | No notice about the slug: values are shared, so the slug is never used in an option name. |
| `option_values` `'language'` and a language slug that contains `_` | As in `acf-gallery-clone-options.md`: the ACF-22 notice, default names. ACF-42's notice is not shown for that language. |
| An options page with its own `post_id` (not `options`) | Unchanged in both modes. The module never maps it (ACF-20), and ACF-41 does not look at its rows. |
| Per-language rows for a language that no longer exists in Polylang | Not named in ACF-41's notice and never read. Left in `wp_options`. |
| An option whose name matches `_options_fr_` only because `_` is a `LIKE` wildcard (`_options-fr-x`) | Does not count for fr (ACF-41, ACF-44). |
| `option_values` switched while an editor has the options page open | The next save follows the setting in force when the save request runs. |

## Non-goals
- A per-options-page choice. One setting covers every options page. A per-page choice can be a later
  amendment if sites ask for it.
- Moving, merging or deleting the `options_<lang>_` rows written in 1.4.0, in either direction. The admin
  decides by choosing the mode; nothing is lost.
- Release notes and the upgrade note. They belong to the code PR (the 1.4.1 changelog says that options
  pages share their values again by default, and how to turn per-language values back on).

## Owner decisions (2026-12-14)
The owner chose answer (A) to each decision on 2026-12-14 (decision 1 first, then decisions 2 and 3 with
the approval of the text). The criteria above follow these answers.

1. **Default.** Options:
   - (A) `'shared'` on every site, including sites that ran 1.4.0. Per-language rows are kept and ignored,
     and the ACF tab and the options page name the languages that have them (ACF-38, ACF-39, ACF-41)
     (recommended). A row written by accident in 1.4.0 looks exactly like one written on purpose, so the
     module cannot tell them apart, and (A) stops the accidental case everywhere. Its cost: a site that
     translated its options on purpose in 1.4.0 shows the default values in those languages after the
     update until an admin switches to per-language values. Nothing is lost, and the notices say how to get
     the values back, but the front end changes without an admin action. 1.4.0 was released on 2026-12-14,
     so few sites can be in this case.
   - (B) `'shared'`, except on sites that already have per-language rows when they update, which get
     `'language'` stored once (the owner's first proposal). Its upside: a site that translated its options
     on purpose keeps working with no admin action and no front-end change. Its cost: a site like the one
     in issue #149, whose rows were written by accident, keeps the problem; it then needs the ACF-42 notice
     and an admin who switches to shared. It also needs a one-time migration step on update, with its own
     criteria.
   - Decided: (A), by the owner on 2026-12-14.
2. **Scope.** Options:
   - (A) one setting for every options page (recommended).
   - (B) a choice per options page. More control, but it needs UI on ACF's options-page settings.
   - Decided: (A), by the owner on 2026-12-14. This replaces decision 5 of `acf-gallery-clone-options.md` ("every options page is
     per-language once the module is on").
3. **The "saved for this language only" notice.** Options:
   - (A) in this amendment, shown whenever the page opens in a non-default language with per-language
     values (ACF-42) (recommended). One spec, tests and code cycle, and the shared default is the actual
     fix; the notice alone would not stop the accidental save.
   - (B) ship the notice first, on its own. Needs its own spec, tests and code PRs and release.
   - Decided: (A), by the owner on 2026-12-14.
