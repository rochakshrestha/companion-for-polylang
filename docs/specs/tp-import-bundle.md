# TranslatePress import: bundles, ACF sub-fields, misses, page chrome, verify (TPI-25 to TPI-39)

Status: implemented

Owner approval: 2026-12-13. The owner approved the spec text in the task, as amended in PR #127. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answers to the open questions are under "Open questions".

<!-- An amendment to docs/specs/tp-import.md, whose tests are in PR #101 and whose code is not written
yet. It is a separate file so that spec and its tests stay as they are while this part goes through its
own spec, tests and code PRs (the dup-password.md and acf-late-load.md precedent). No text in
tp-import.md changes. TPI-33 and TPI-34 narrow what TPI-07 copies unchanged: ACF sub-fields
are translated, and relational ACF values are mapped when the ACF module is on. TPI-07's own
case (top-level fields) still holds as written.

Drafted from the same live-site migration as tp-import.md (7 languages, 49 posts and pages, 343
translations), after it was re-run against Companion 1.2.0 and 1.3.0. Open questions at the end must be
answered before approval. -->

Delta over free Polylang: free Polylang has no importer, and `tp-import.md` adds one that runs only from WP-CLI, on the site that holds TranslatePress's tables. This spec closes five gaps found when that import was used on a real site:
1. **No shell on production.** Many hosts give no SSH or WP-CLI on production, and the database only flows from production to staging. An import that only runs from WP-CLI on the site itself cannot reach production. This spec splits the import in two: `export` runs on a copy that has a shell and writes a bundle, and the bundle is applied on production from WP-CLI or from an admin screen, in batches.
2. **ACF text below the top level.** TPI-07 translates only top-level textarea and WYSIWYG fields. Real sites keep most text in repeater, flexible content and group sub-fields.
3. **ACF IDs.** TPI-07 copies relational ACF values unchanged, so imported images, galleries and post links point at English objects. The ACF module (`acf.md`) already maps them on a Polylang copy; the import does not use it.
4. **Misses.** TPI-09 counts misses per post. Fixing them by hand needs each field's path.
5. **Page chrome and `verify`.** Menus, template parts and theme strings stay a non-goal, but `plan` should show how much of that work is left. `verify` reports curly quotes and dashes as errors, and misses a Rank Math variable printed literally.

Nothing Polylang, SLUG, ACF or `tp-import.md` already does is rebuilt. TPI-33 and TPI-34 narrow TPI-07's "copied unchanged" for ACF sub-fields and, with the ACF module on, relational ACF values; TPI-07's own top-level case still holds. The bundle carries exactly what `run` would write. Applying it runs `run`'s own write steps, so TPI-04 to TPI-19 hold for an applied bundle as they do for `run`.

## Polylang hooks and functions used
Those of `tp-import.md`, plus:

| Hook or function | Why |
|---|---|
| `pll_translate_post_meta` (applied, not hooked) | Final ACF pass (TPI-34): each relational ACF value of an imported translation is passed through it, so the ACF module maps it by its own rules (ACF-02, ACF-03). Listed in `docs/polylang-api.md`. |
| `cfpll_duplicate_field` (Companion's own filter, applied) | Final pass (TPI-34): each imported `post_content` goes through it once, as DUP and BULK apply it, so the callbacks of ACF-09, ACF-10 and BLK-01 to BLK-09 map IDs inside blocks. DUP's own replacements (DUP-03's `core/block` refs, image classes) run before that filter in DUP and are not part of it (Open question 4). |
| WordPress `admin_menu`, `admin_post_cfpll_tpi_bundle`, `wp_ajax_cfpll_tpi_bundle` | The bundle screen and its batches (TPI-29). Only while the `tpi_bundle` module is on. |
| ACF `acf_get_field()`, `acf_format_value()`, `acf_the_content` filter | Find and render ACF sub-fields (TPI-33). Read in the TranslatePress context only, when ACF is active. Pinned under "Third-party code used". |

## Third-party code used
Read from SCF 6.9.11 (`secure-custom-fields`), the version `acf.md` pins, and checked against ACF PRO 6.8.13. To be pinned with file paths and line numbers in the spec-change PR, as `tp-import.md` pins Rank Math and Yoast (see "Before approval").

| Function or filter | Why |
|---|---|
| `acf_get_field( $key )` | Resolve the field behind a stored reference `_<name>` (TPI-33). |
| `acf_format_value( $value, $post_id, $field )` | Render a text or textarea sub-field the way the front end prints it, with the textarea's `new_lines`. |
| `acf_the_content` filter | Render a WYSIWYG sub-field. |

## Settings
A new module, **TranslatePress bundle** (id `tpi_bundle`), off by default, with its own switch. It holds only the admin screen of TPI-29. The commands of this spec (`export`, `apply`, the `plan`, `run` and `verify` additions) belong to the `tpi` module and need only that one on.

| Key | Type | Default | What |
|---|---|---|---|
| `cfpll_settings[modules][tpi_bundle]` | bool | `false` | The bundle screen (TPI-29). |
| `cfpll_settings[tpi_bundle][batch]` | int, 1 to 100 | `10` | Source posts applied per request on the bundle screen. |

## Data stored
| Key | Kind | What |
|---|---|---|
| `cfpll_tpi_bundle` | option, not autoloaded | State of the bundle being applied on the screen: header, run ID, next source, phase, user, time. |
| `cfpll_tpi_bundle_<n>` | options, not autoloaded | The uploaded bundle, split into chunks of at most 512 KB. The uploaded file itself is never moved into `uploads` or any served directory. |

Both are deleted when the apply finishes, when it is cancelled, by `undo` of its run, and by uninstall. Runs, `_cfpll_tpi_run` and the rest are those of `tp-import.md`.

## Commands
Added to `wp cfpll tp-import`:

- `export --file=<path> [--post_type=…] [--ids=…] [--status=…]`: on a site that has TranslatePress's data, computes everything `run` would write and writes it to a bundle file. Writes nothing to the database.
- `apply <file> [--overwrite-edited] [--dry-run]`: on any site with Companion and Polylang, applies a bundle. TranslatePress need not be installed.
- `export-strings --dir=<path>`: on a site that has TranslatePress's data, writes the page-chrome strings of TPI-36 as plain pairs (TPI-39). Writes nothing to the database.
- `run`, `export` and `apply` take `--misses=<file.csv>` (TPI-35) and `--misses-summary=<file.txt>`, which writes the compact grouped misses summary also printed by the command (issue #257). `run` and `apply` take `--skip-cache-purge` to suspend known cache plugins' per-object purges and purge once at the end (issue #254). `verify` takes `--strict` (TPI-37).

## Acceptance criteria
Fixtures: those of `tp-import.md`. Where ACF is needed: SCF active with the field group of TPI-33. Where two sites are needed ("the copy" and "production"), the second is the same test site after `undo` of the first run, or a fresh install with the same Polylang languages and the same posts at the same IDs.

**Bundles (no shell on production)**
- **TPI-25** Given the TPI fixtures on the copy, when `export --file=bundle.json` runs, then it exits 0 and writes one JSON file holding:
  - a header: format version `1`, the Companion version, the copy's home URL, the time, the Polylang languages (slug, locale, name) and a SHA-256 checksum of the body;
  - for each source post: its ID, post type, `post_name`, `post_modified_gmt`, and for each language every field, term, meta value and slug `run` would write;
  - the terms, the slug bases of TPI-15, the pagination words of TPI-13, the URL changes `plan` lists and the misses of TPI-35.

  No row in `wp_posts`, `wp_postmeta`, `wp_terms`, `wp_termmeta` or `wp_options` changes, and no `trp_*` table changes (TPI-22's checksum). The file is created with mode `0600`. Given a TPI-02 language mismatch, it exits 1 and writes no file.
- **TPI-26** Given a bundle exported from the copy, when `apply bundle.json` runs on production, then production ends with the same posts, terms, meta rows (`_cfpll_tpi_run` aside), slug bases, pagination words and term links as `run` gives on the copy. That holds with TranslatePress absent from production. Before writing, `apply` runs the checks of TPI-02, TPI-03 and TPI-22 against production and stops the same way. `--dry-run` prints `run`'s summary table and writes nothing. TPI-18 (re-runs, `--overwrite-edited`) and TPI-19 (`undo`) apply to a run made by `apply`.
- **TPI-27** Given production changed after the export, when `apply` runs, then a source post is skipped and listed, with the reason, when:
  - its `post_modified_gmt` differs from the bundle's;
  - its post type or `post_name` differs;
  - it does not exist.

  Every other source is applied. The summary counts the skipped sources, and `--dry-run` lists them too. A term that does not exist on production is skipped and listed the same way.
- **TPI-28** [security] Given a bundle that fails a check, when `apply` or the bundle screen reads it, then nothing is written and the message names the check. The checks are:
  - the file is not valid JSON;
  - the format version is not `1`;
  - the checksum does not match the body;
  - a meta key is one TPI-07 excludes (`_edit_lock`, `_edit_last`, `_wp_old_slug`, `_pll_*`, `_cfpll_*` other than `_cfpll_tpi_legacy_slug`, cache keys);
  - a post type or taxonomy is not translated in Polylang (`pll_is_translated_post_type()`, `pll_is_translated_taxonomy()`);
  - a language is not a Polylang language.

  A meta value is written only through `update_post_meta()` or `update_term_meta()`. So a value that is a PHP-serialized string reads back with `get_post_meta()` as that same string, never as an object. Control: a valid bundle with the same values is applied.

**The bundle screen**
- **TPI-29** Given the `tpi` and `tpi_bundle` modules on and an administrator, then Tools has a page "Apply TranslatePress bundle". On it:
  - uploading a bundle validates it (TPI-28) and shows `--dry-run`'s summary, including the sources TPI-27 would skip;
  - "Apply" applies the sources in batches of `cfpll_settings[tpi_bundle][batch]`, one request each, and shows progress;
  - after the last batch it runs `run`'s second pass (parents) and the final pass of TPI-34.

  The result equals `apply` from WP-CLI with the same bundle (TPI-26). ID mapping (TPI-34) uses the same no-read-check rule as WP-CLI, so the logged-in administrator does not change it. Given the page is closed, or a request times out, after some batches, then opening the page again offers to continue. Continuing applies each remaining source once and creates no duplicate, including a source whose batch was cut off midway. "Undo" on the page runs TPI-19 for that run. "Cancel" deletes the stored bundle and keeps what was applied.
- **TPI-30** [security] Given a request to the bundle screen's upload, apply, continue, undo or cancel action, when it lacks a valid nonce or comes from a user without `manage_options`, then it is refused with status 403 and nothing is written. Control: the same request from an administrator with the nonce writes. Given an administrator without `unfiltered_html` (multisite), then each post's title, content and excerpt go through the same KSES filtering as that user's own save. Control: the same bundle applied by a user with `unfiltered_html` keeps the markup byte-identical (TPI-05).
- **TPI-31** [coexistence] The `tpi_bundle` module is off by default and registers no hook while off. TPI-21 holds as written for the `tpi` module: no route, action or form of the `tpi` module starts an import, and the only web entry points are this module's. Given `tpi_bundle` on and `tpi` off, the page says the TranslatePress import module must be on and applies nothing, because the imported content needs `tpi`'s literal SEO and legacy redirects (TPI-10, TPI-12, TPI-13). Given `POLYLANG_PRO` defined, it works as TPI-23 says for `tpi`.
- **TPI-32** [performance] Given `tpi_bundle` on, then a front-end request and an admin request for any other screen add no database query and load no file of the module. Its options are not autoloaded.

**ACF text below the top level**
- **TPI-33** Given ACF is active and a source post holds:
  - a repeater with a text sub-field;
  - a flexible content layout with a textarea sub-field (`new_lines` = `wpautop`);
  - a group with a WYSIWYG sub-field;
  - a repeater inside that group with a text sub-field;

  each with a dictionary translation of its rendered value, when `run` completes, then the French post holds every translated value at the same meta key (`sections_1_quote`), in ACF's stored format, without the markup the rendering adds. Fields are found from their stored reference `_<name>` and `acf_get_field()`, starting at the top-level fields and walking every row, layout and group, at any depth. They are not found from meta key names. A value is rendered as ACF prints it (`acf_format_value()`; WYSIWYG through `acf_the_content`), and a text value is also looked up after `wptexturize()`. A meta key with no reference, or whose reference names no field, is copied unchanged and not translated. Rows, layouts and the row counts are copied as stored. TPI-07 still holds for top-level fields.

**ACF and block IDs**
- **TPI-34** Given the ACF module on, and a source post with an image field, a gallery field and a post object field whose targets all have French translations made by the same run, when `run` (or `apply`) completes, then the French post's values point at the French image, gallery images and post. This holds also when a target was imported after the post that points at it. The mapping runs once, after every post and term of the run exists. The mapping rules are those of ACF-02 and ACF-03 for meta values, with no read check, as for a copy without a logged-in user (BLK-13). Given the ACF module or BLK on, IDs in the imported `post_content` are mapped by the rules of ACF-09, ACF-10 and BLK-01 to BLK-09, and the content is otherwise byte-identical (ACF-11, BLK-17). With the ACF module off, values are copied unchanged (TPI-07), and `plan` counts the relational values per language that will keep pointing at source-language objects, saying that the ACF module maps them.

**Misses**
- **TPI-35** Given a source post whose title, a paragraph of its content and an ACF sub-field (`sections_1_quote`) have no French translation, when `run --misses=misses.csv` completes, then the file holds one line per miss: source post ID, language, field path (`post_title`, `post_content` with the node's position, `acf:sections.1.quote`, `rank_math_title`), and the English text cut to 200 characters. The bundle of TPI-25 holds the same list, and the bundle screen offers it as a CSV download. A compact summary is printed and can be written with `--misses-summary`: counts by field type, expected relational ACF rows when the ACF module is off, substantive misses to review, and the most frequent source strings with their languages; a dictionary row that translates a string to itself is not counted as a miss (issue #257). Without `--misses`, the summary still counts the misses per post and language (TPI-09).

**Page chrome**
- **TPI-36** Given dictionary rows of status 1, 2 or 3 whose original text appears in no rendered field of any post in the run's scope (a footer line, a menu label), and translated gettext rows, when `plan` runs, then it prints per language the number of such dictionary rows and of gettext rows, under "page chrome and theme strings, not imported". The import still writes none of them; menus, template parts, patterns and theme strings stay a non-goal (`tp-import.md`).

- **TPI-39** [security] Given the dictionary and gettext rows of TPI-36 for fr and ne, when `export-strings --dir=out` runs, then it exits 0 and writes `out/fr_FR.php` and `out/ne_NP.php`, mode `0600`, each a PHP file that only returns an array of original → translation, holding exactly the rows `plan` counts for that language. Strings are written with `var_export()`, so a translation containing `'`, `\`, `?>` or `<?php` reads back unchanged with `include` and runs no code. No row in the database and no `trp_*` table changes. Given `--dir` does not exist or is not writable, it exits 1 and writes nothing. Numbered strings are written as they are, not folded into patterns. The import never reads these files.

**verify**
- **TPI-37** Given a translated URL whose TranslatePress and Polylang titles differ only in typography (`'` and `’`, `"` and `“”` or `„“`, `-` and `–` or `—`, `...` and `…`, a space and a non-breaking space), when `verify` runs, then the difference is printed under "typography" and not counted. `verify` exits 0 when only typography differs. With `--strict` it counts them and exits 1. Any other difference in the same value is counted as before (TPI-20).
- **TPI-38** [seo] Given an imported post whose rendered `<title>`, meta description, `og:title` or `og:description` contains an unreplaced variable (`%date%`, `%sep%` or Yoast's `%%sitename%%`), when `verify` runs, then it prints a difference naming the URL, the value and the variable, and exits 1. It does so even when the TranslatePress version printed the same text. A literal percent sign (`5% mérinos`) is not a variable. Control: the same post with the variable replaced passes.

## Fixtures
None beyond `tp-import.md`'s. TPI-33 uses one ACF field group, created in the test.

## Edge cases
| Input | Expected |
|---|---|
| A bundle exported on a copy that is behind production by a few edits | TPI-27: those sources are skipped and listed; export again from a fresh copy, or fix them by hand. |
| A bundle whose posts exist on production at other IDs (production was not cloned to make the copy) | Every source fails TPI-27's post type and `post_name` check and is skipped; nothing is written to the wrong post. Matching posts by slug across sites is out of scope. |
| A bundle larger than `upload_max_filesize` | The screen says the file is too large and names the PHP limit; WP-CLI `apply` has no such limit. |
| Two administrators applying bundles at once | The second upload is refused while `cfpll_tpi_bundle` holds an unfinished apply; the page offers to continue or cancel the first. |
| `apply` of the same bundle twice | The second is a re-run (TPI-18): nothing is created, unchanged translations stay. |
| An ACF field whose stored reference names a field of a deleted or inactive field group | `acf_get_field()` still resolves an inactive group's field, so it is translated. A deleted group's field does not resolve, so its value is copied unchanged. |
| An ACF clone field | Its sub-fields are walked like a group's. |
| A miss in content that the TranslatePress site printed in English as well | Listed in the miss file, as TPI-09 counts it. |

## Non-goals
- Running TranslatePress code on production, or reading `trp_*` tables there. Only `export` reads them.
- Matching posts between two sites by slug or GUID when their IDs differ.
- Importing the page-chrome strings of TPI-36 (a separate string-translation feature, Phase 2).
- `verify` on production without a shell. Run it on the copy after `apply`-ing the bundle there too, or use HEALTH.
- A pairing fallback that recovers misses from rendered pages (Open question 2).
- Folding numbered strings into printf patterns (`Step 1`, `Step 2` → `Step %d`) in `export-strings` (Open question 3).

## Open questions (answer before approval)
Whoever works on this spec records each answer here, under its question, as `Answer (owner, YYYY-MM-DD): …`, changes the criteria the answer affects in the same PR, and ticks the matching box in the PR description. The owner approves only once every question has an answer.

1. **A web entry point at all.** `tp-import.md` says "An admin screen. v1 is WP-CLI only" (Non-goals), and TPI-21 says the module registers no route, action or form that starts an import. The bundle screen is a web entry point that writes posts. Two ways to square it:
   - (a) **A separate module, `tpi_bundle`, off by default** (as drafted). TPI-21 and its test in #101 stay true, because they boot only the `tpi` module. The screen is something a site owner turns on for the cutover and off again. `tp-import.md`'s non-goal is read as "the TranslatePress import itself has no screen".
   - (b) **Change TPI-21 and the non-goal in `tp-import.md`**, and the TPI-21 test in #101 (a protected-path change), and put the screen in the `tpi` module.

   Recommendation: (a). It changes no approved text and no test, and keeps the web entry point off unless asked for.
   Answer (owner, 2026-12-13): (a), the recommendation. A separate `tpi_bundle` module, off by default; TPI-21, its test in #101 and `tp-import.md`'s non-goal stay as written. TPI-29 to TPI-32 stay as drafted.
2. **Recovering misses from rendered pages.** On the live site, one multi-paragraph field was missed by `translate_page()` and recovered by pairing the rendered English page with TranslatePress's `/fr/` page. Should `run` try that pairing for each miss (rendering every page twice in the TranslatePress context, and matching text nodes by position)? Or should it only list misses (TPI-35)? Recommendation: only list them in this version. Pairing by position is a heuristic that can put the wrong text into a field silently; the miss list makes each one a small hand fix.
   Answer (owner, 2026-12-13): Only list them, the recommendation. TPI-35 stays as written; no pairing fallback in this version (Non-goals).
3. **Exporting page-chrome strings.** TPI-36 only counts them. Should a command `export-strings --dir=<path>` also write them, one `<locale>.php` file per language returning `original => translation`, for a theme or plugin to use until the Phase 2 string import exists? Should it fold numbered variants into printf patterns (`Step 1`, `Step 2` → `Step %d`)? Recommendation: export the plain pairs, without folding. Folding is a guess about the theme's code. If the answer is no, drop the command from "Commands".
   Answer (owner, 2026-12-13): Export the plain pairs, without folding, the recommendation. Added as TPI-39; the command is in "Commands".
4. **IDs in imported content.** TPI-34 maps IDs in `post_content` by applying Companion's `cfpll_duplicate_field` filter once, so ACF and BLK map their blocks when they are on. TPI-05's fixtures run with both off, so they are unaffected. Two choices:
   - Keep that, or map only ACF meta? Recommendation: keep it. A translated page whose navigation and ACF blocks point at English posts is the same bug as an English image in a French field.
   - DUP's own replacements (`core/block` refs to translated synced patterns, `wp-image-N` classes) happen in DUP before that filter, so the final pass would not do them. Add them, or leave them to a later spec? Recommendation: leave them out of this version. They change markup TPI-05 pins as byte-identical, and the live site's synced patterns are page chrome (TPI-36).
   Answer (owner, 2026-12-13): Both recommendations: keep the `cfpll_duplicate_field` pass, and leave DUP's own replacements out of this version. TPI-34 stays as written.

## Before approval
- [ ] Pin the SCF functions and filter in "Third-party code used" with file paths and line numbers, as `tp-import.md` does for Rank Math and Yoast.
- [x] Answer the open questions.
