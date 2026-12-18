# TranslatePress import: ACF relational values in plan and misses (TPI-47 to TPI-48)

Status: implemented

Owner approval: 2026-12-17. The owner approved the spec text in the task, including all recommendations under "Open questions". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/tp-import-bundle.md (TPI-33 to TPI-39), which is implemented. It adds
new IDs so existing tests stay as they are. Source: GitHub issue #185.

TPI-34 already maps relational ACF values in the final pass of `run` and `apply` when the ACF module
is on, and stores the mapped IDs with update_post_meta() (Writer::map_ids(), tested by the TPI-34 e2e
test with image, gallery and post_object fields). This spec does not claim to add that mapping. It
closes the two remaining gaps in #185: `plan` prints the warning as a generic section instead of a
recommended setting, and with the ACF module off the misses report does not list the relational
values that stay in the source language. -->

Delta over free Polylang: free Polylang has no importer, and `tp-import.md` / `tp-import-bundle.md` already add one, including the final ID pass of TPI-34. This spec makes the ACF module requirement explicit in `plan` and makes the relational values that remain unmapped visible in the misses CSV and bundle when the ACF module is off. Nothing Polylang, ACF, DUP or the earlier TPI specs already do is rebuilt, and the mapping, field types, nested field walk and final pass of TPI-33 and TPI-34 stay as written.

Every change is in `plan`, the misses list and `run`/`export` output. No new input, route, option, meta key or write target is added. TPI-23 and TPI-24 stay as written, so this spec adds no `[security]`, `[coexistence]` or `[performance]` criterion.

## Polylang hooks and functions used

Those of `tp-import.md` and `tp-import-bundle.md`, all already listed in `docs/polylang-api.md`. No new one.

| Hook or function | Why |
|---|---|
| `pll_get_post()`, `pll_get_term()` | Existing final pass of TPI-34 (unchanged); the misses list only reads the same field walk as `AcfFields::relational()`. |

## Third-party code used

Nothing new. `acf_get_field()` and ACF's field types are those pinned for TPI-33; no ACF function is called by the new `plan` or misses code beyond the same `AcfFields::relational()` walk.

## Settings

None beyond the existing ones. The ACF module keeps its own on/off switch.

## Data stored

Nothing new. The misses CSV and bundle body already have their format (TPI-25, TPI-35); this spec only adds rows to the same lists.

## Acceptance criteria

Fixtures as in `tp-import.md` and `tp-import-bundle.md`: en (default), fr and ne; SCF active with the field group of TPI-33, extended with a relationship field and a taxonomy field. Where ACF is needed, SCF is active.

- **TPI-47** Given ACF is active and a source post in scope has at least one non-empty relational ACF value (image, file, gallery, post object, relationship, page link or taxonomy, including a value in a repeater, flexible content layout or group), when the ACF module is off and `plan` runs, then the section headed `Recommended settings:` includes one line naming the ACF module, saying the values keep pointing at source-language objects, and giving the number of affected values per language. The line is not printed when the ACF module is on, or when there are no such values. Control: with the ACF module off, `run` still exits 0 and copies the values unchanged (TPI-34).
- **TPI-48** Given the same setup with the ACF module off, when `run --misses=misses.csv` completes (and `export --misses=misses.csv`), then for each source post, each language and each non-empty relational ACF field, the file holds one row with the source post ID, the language slug, the field path as `acf:<field path>` (for example `acf:hero`, `acf:sections.0.photos`, `acf:extra.related`), and the stored value rendered as text (a single ID, or a comma-separated list of IDs for a gallery, relationship or taxonomy field), cut to 200 characters. The `run` summary's `with misses` count includes those rows, the bundle's `misses` list holds the same rows, and the bundle screen's CSV download holds them. Existing TPI-35 rows for untranslated text are unchanged, and no row is added for a field whose value is empty (`''`, `0`, `null`, `false` or an empty array). Control: with the ACF module on, `run` stores the mapped values and no relational miss row is written.

## Fixtures

None. No content transformation changes; the existing TPI fixtures and the ACF field group of TPI-33 are enough.

## Edge cases

| Input | Expected |
|---|---|
| An ACF relational field with an empty gallery, no selected post or no selected term | Not listed in `plan` and not a miss row. |
| A relational field inside a repeater, flexible content layout, group or clone | Its sub-field path is the path of TPI-33/TPI-35, e.g. `acf:sections.0.photos`; the row is still one per field and language. |
| A relational value that points at an object with no translation | Listed as a miss when the ACF module is off; when the ACF module is on, TPI-34 keeps the source ID and does not create a translation. |
| `run` or `export` with `--no-meta` | Custom fields are not imported; no relational miss rows are written, as for other meta misses. |
| `apply` of a bundle exported with the ACF module off on a site where the ACF module is on | The bundle's misses list is still written to `--misses` as exported; the apply site maps the stored values by TPI-34. |
| ACF active but no relational field exists on the posts in scope | No recommendation line, no rows. |

## Non-goals

- Changing TPI-34's mapping rules, adding new ACF field types, or mapping values when the ACF module is off.
- Blocking `run` when the ACF module is off (Open question 1).
- Translating ACF text fields (TPI-33 already does that), options pages (ACF module) or media files.
- Listing relational values in the bundle screen UI outside the misses CSV (TPI-35's existing download holds them).

## Open questions (answer before approval)

1. **Blocking or recommended.** When ACF relational fields exist and the ACF module is off, should `run` stop, or only print the recommendation and continue? The issue allows either. Recommendation: recommendation only, because TPI-34's existing test expects `run` to succeed with the module off and copy values unchanged, and a site may import text first.
   Answer (owner, 2026-12-17): recommendation only, the recommendation.
2. **Miss row path and text.** Draft uses one row per relational field per post and language, field path `acf:<path>` (same path style as TPI-35) and the stored ID or ID list as text. Should the row instead use the meta key, or a fixed phrase such as `(relational value)`? Recommendation: `acf:<path>` and the stored ID/list, so the row names the field and shows what points where.
   Answer (owner, 2026-12-17): `acf:<path>` and the stored ID/list, the recommendation.
3. **`--no-meta`.** Draft writes no relational rows with `--no-meta`. Should they still be listed because the values are not mapped, even though no custom fields are imported? Recommendation: no; `--no-meta` already leaves all custom fields alone.
   Answer (owner, 2026-12-17): no; `--no-meta` already leaves all custom fields alone, the recommendation.
