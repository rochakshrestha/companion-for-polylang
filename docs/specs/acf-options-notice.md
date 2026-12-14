# ACF: notice when options page values belong to one language (ACF-38 to ACF-42)

Status: draft

Owner approval: 2026-12-14. The owner approved the spec text in the task, as opened in PR #152. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/acf-gallery-clone-options.md, which is implemented. It is a separate file so
that spec stays `implemented` while this part goes through its own spec, tests and code PRs (the
dup-password.md precedent). Issue #149, third point only. -->

Delta over free Polylang: free Polylang has no ACF integration and does not keep options per language.
The ACF module does (ACF-20): saving an options page while the admin language is not the default writes
that language's own values. It says so only when "all languages" is selected or the slug contains `_`
(ACF-22). This spec adds a notice for the ordinary case, so an editor knows before saving that the values
belong to one language. It changes nothing about where values are saved or read.

## Polylang hooks and functions used

| Hook or function | Why |
|---|---|
| `pll_current_language()`, `pll_default_language()` | Whether the page is edited in a language other than the default. |
| `pll_languages_list()` | The current language's name. |
| `admin_notices` (WordPress core) | Where the notice is printed. |

ACF `acf_get_options_page()` finds the page being shown, as the ACF-22 notice does.

## Settings
None beyond the ACF module's on/off switch.

## Data stored
None.

## Acceptance criteria
Fixtures: those of `acf-gallery-clone-options.md` (languages en, fr and ne; default en; options page
`site` with `post_id` `options`). The notice text is:

> The values on this page are saved for %1$s only. After you save, changes made in other languages no longer appear in %1$s.

`%1$s` is the name of the current language. It is translatable and printed as an information notice
(`notice notice-info`). It does not name the default language.

- **ACF-38** Given the module is on and the admin language is `fr`, when the options page `site` is shown, then exactly one information notice with the text above and the name of `fr` is printed. It is printed before the first save in `fr` and after it.
- **ACF-39** Given the module is on, then the notice of ACF-38 is not printed when: the admin language is the default (`en`); "all languages" is selected or the slug contains `_` (only the ACF-22 notice shows); the screen is not an ACF options page; or the options page has a `post_id` other than `options` or `option`, whose values are not kept per language. Control for each: `site` with admin language `fr` prints the notice.
- **ACF-40** [security] Given the name of `fr` is `Français & "Co"`, when the notice is printed, then the name is HTML-escaped. The language comes from `pll_current_language()` only: a `lang` request parameter naming another language does not change the name in the notice.
- **ACF-41** [coexistence] Given the module is off, or `POLYLANG_PRO` is defined, when `site` is shown in `fr`, then no notice is printed. Control: with the module on and no Pro, `site` in `fr` prints the notice.
- **ACF-42** [performance] Given the module is on, when an admin screen that is not an ACF options page runs `admin_notices`, then the notice runs no database query from Companion code. Control: `site` in `fr` prints the notice.

## Fixtures
None.

## Edge cases
| Input | Expected |
|---|---|
| ACF or SCF is not active, or has no `acf_get_options_page()` | No notice, no PHP notice or error. |
| Polylang has no name for the current language | The slug is shown, as in the ACF-22 notice. |
| Several options pages with `post_id` `options` | Each shows the notice. |

## Non-goals
The rest of issue #149, which needs its own decision and spec:
- a setting to keep the same values in every language, for all options pages or per page;
- changing what sites upgraded from 1.3.0 do;
- a warning on any screen other than the options page itself.
