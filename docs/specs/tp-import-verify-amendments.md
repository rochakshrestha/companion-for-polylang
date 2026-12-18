# TranslatePress import: parity fixes for `verify` (TPI-57 to TPI-59)

Status: implemented

Owner approval: 2026-12-18. The owner approved the spec text in the task ("Yes do amendment"), including the recommendations under "Decisions". The status line changes to `approved` in the tests PR, which also changes the tests of TPI-43 and TPI-46 that this spec amends.

<!-- An amendment to docs/specs/tp-import.md (TPI-20) and docs/specs/tp-import-field-fixes.md
(TPI-43, TPI-46), both implemented. It adds new IDs, and it supersedes two parts of the existing
tests, which the tests PR changes with the owner's approval recorded above. Source: GitHub issues
#180, #181 and #182, found on a real migration. -->

Delta over free Polylang: free Polylang has no importer; the TPI specs already add one and the
`verify` command of TPI-20. This spec makes `verify` compare what TranslatePress really served, so a
correct migration is not reported as different: the TranslatePress hreflang set is built by free
TranslatePress from the translated path it is currently rendering, which is not what production
served (#180); a field both sides print identically is not a difference only because a dictionary
entry matches it (#181); and after `run`, the TranslatePress render can resolve the imported
translation instead of the source post, so TranslatePress translates already-translated content
(#182). The in-process comparison, the address map, the old-address check and the SEO variable check
of TPI-20, TPI-44 and TPI-38 stay as written.

Only `verify` changes. No new input, route, option, meta key or write is added, so this spec adds no
`[security]`, `[coexistence]` or `[performance]` criterion.

## Polylang hooks and functions used

Those of `tp-import.md`, all already listed in `docs/polylang-api.md`. No new one.

| Hook or function | Why |
|---|---|
| `pll_get_post()`, `pll_get_term()` | The existing address map (TPI-20, TPI-44), unchanged. |

## Settings

None beyond the existing ones.

## Data stored

None. `verify` only reads.

## Acceptance criteria

Fixtures as in `tp-import.md`: en (default), fr and ne; a post with translations; the TranslatePress
dictionary seeded where a criterion needs it.

- **TPI-57** [seo] Given free TranslatePress builds its hreflang URLs from the translated path it is rendering, in every language, when `verify` compares the hreflang set and a TranslatePress URL is not one TranslatePress served (it is not a key of the TPI-20 address map), then that language is compared by its language code only, and its URL is not a difference. A language present in one set and absent in the other is still a difference, and a TranslatePress URL that is in the map is still compared by URL. Control: with the SEO Pack active (every TranslatePress hreflang URL is in the map), a changed URL for a language is still a difference, as TPI-20 requires.
- **TPI-58** [seo] Given a field whose value TranslatePress printed and Polylang printed are identical, when `verify` runs, then it is no difference, unless that value is the source-language value and the dictionary holds another translation for it (TPI-46): then it is a difference, and its line names the expected translation rather than printing the same value twice. Control: the TPI-46 fixture still reports its title and description, and the TPI-20 fixture of a genuinely different title is still a difference.
- **TPI-59** [seo] Given `run` has imported translations, when `verify` renders a TranslatePress address, then the TranslatePress context resolves the source post that TranslatePress served, not an imported translation: posts carrying the run marker (`_cfpll_tpi_run`) are hidden from that render's main query, so TranslatePress translates the source content with its dictionary. A baseline without imported translations renders the same fields. Control: a page whose TranslatePress output differs from its Polylang output is still a difference.

## Fixtures

None. The existing TPI fixture site is enough.

## Edge cases

| Input | Expected |
|---|---|
| A TranslatePress hreflang URL for a language that Polylang does not have | Still a difference (the language sets differ). |
| Both sides print an empty title | Not a difference (identical values). |
| Both sides print the source title and the dictionary has no translation | Not a difference: nothing could have translated it. |
| An imported translation in the trash | Hidden from the TranslatePress render like any other imported post; the old-address check reports it as TPI-44 does. |
| `_cfpll_tpi_run` post meta on a post not created by the import | Not hidden: the marker is written by the import on its translations only (TPI-14). |

## Decisions

1. **How #180 is compared.** Keep the URL comparison for URLs that exist in the map, compare by language code otherwise, and never drop a language. The alternative (ignoring hreflang whenever free TranslatePress is active) would hide real differences in the set of languages.
2. **When identical values are a difference (#181).** Only the TPI-46 case stays: the value is the source value and the dictionary holds another translation. A value that is itself a dictionary translation is not treated as source.
3. **How #182 is avoided.** Hide the imported posts (the run marker) from the TranslatePress render's main query, rather than rendering a separate database or a pre-import copy. It is the same site TranslatePress ran on before the import, minus the posts the import added, and needs no extra data.

## Non-goals

- Changing `run`, `apply`, the bundle or the written translations.
- Making the TranslatePress context run with Polylang active, or changing `tp-context.php`'s load order.
- Detecting that production changed since the TranslatePress data was captured (that is `tp-import-baseline.md`, TPI-53 to TPI-56).
