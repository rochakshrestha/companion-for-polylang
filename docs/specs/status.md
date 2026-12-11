# Translation status report (STATUS)

Status: implemented

Owner approval: 2026-12-11. The owner approved the spec text after answering its three open questions (see "Owner decisions"). The status line changes to `approved` in the tests PR.

Delta over free Polylang: free Polylang shows, in each post list, one column per language with a pencil (translation exists) or a "+" (missing), and it can filter a list by one language. To answer "what is still untranslated?" the owner has to open every list of every post type, language by language. Nothing shows the whole site at once. STATUS adds one read-only screen, Languages → "Translation status". It has a summary table (post types by languages, with the number of posts missing a translation) and, for any cell, the list of those posts with Polylang's own "+" link to create the translation. It never creates or changes a post, never adds a column to Polylang's lists, and has no setting beyond the on/off switch. Bulk creation is BULK's job; the screen only points to the right place.

## Polylang hooks and functions used
Every entry is in `docs/polylang-api.md`; the PR that lands this spec adds the section "Reading translation status (3.9.1)".

| Hook or function | Why |
|---|---|
| `pll_languages_list( [ 'fields' => '' ] )`, `pll_default_language()` | The columns, and which member of a group is shown as the source (the default language's). |
| `pll_is_translated_post_type( $type )` | Which post types get a row. |
| `pll_get_post_translations( $id )`, `pll_get_post_language( $id )` | The group of a post, and the language it is in. |
| `new WP_Query( [ 'lang' => '' ] )` | All languages in one query. A `lang` key of any value stops Polylang adding its own language filter (`PLL_Query::is_already_filtered()`). The query returns full posts, which primes the term caches Polylang's functions read (STATUS-13). |
| `PLL_Admin_Links::get_new_post_translation_link()` (through `Adapter::new_translation_link()`) **to add** | The "+" link. Polylang's own method checks `can_translate()` and `create_posts` and returns `''` when the user may not, so STATUS adds no capability logic of its own for it. |
| WordPress `admin_menu`, `add_submenu_page()`, `current_user_can()`, `get_post_types()`, `get_post_type_object()` | The page and its checks. |

## Settings
None beyond the on/off switch, which is **on by default** (`EnabledByDefault`, as HEALTH; STATUS-11). The module id is `status` (no other module uses it).

## Data stored
None. Nothing is cached: every view reads the posts again. Uninstall has nothing to remove.

## Acceptance criteria
Fixtures: languages `en` (default), `fr`, `ne`. Post type `post`; a translated custom post type `book` registered with `capability_type => 'book'` and `map_meta_cap => true` (so no role has its capabilities until a test grants them); an untranslated custom post type `note`. Groups of type `post`: `A` (en, fr, ne; complete), `B` (en, fr; no ne), `C` (en only), `D` (a fr post with no other member), `E` (en draft, no other member), `F` (a trashed en post). Groups of type `book`: `K1` (en, fr, ne; complete) and `K2` (en only). An administrator who holds the `book` capabilities unless a criterion says otherwise.

**Definitions.** A *group* is a post and its translations (a post with no translation is a group of one). A group *misses* language `L` when no member has language `L`. A group is counted when at least one member has a status among `publish`, `future`, `draft`, `pending` and `private`; trashed, `auto-draft` and `inherit` posts are ignored. A post with no language is not part of any group (Polylang's Site Health already reports those). With the fixtures and `type=post`: `ne` is missed by `B`, `C`, `D`, `E` (4); `fr` by `C`, `E` (2); `en` by `D` (1). `F` is ignored.

**Page and summary**
- **STATUS-01** Given the module is on (the default) and the user has `manage_options` (the capability of Polylang's own Languages menu and of Companion's settings page), then Languages has the submenu "Translation status" (`admin.php?page=cfpll-status`). Given the module is off, or the user lacks `manage_options`, there is no such submenu and opening the URL gives WordPress's "not allowed" response. Control for the negative half: the same request with the module on and an administrator shows the page.
- **STATUS-02** Given the fixtures, when an administrator opens the page, then a table lists one row per translated post type (`post`, `book`; not `note`) and one column per language, plus a "Groups" column with the number of counted groups. For `post` the cells are `en` 1, `fr` 2, `ne` 4 and Groups 5 (`A`, `B`, `C`, `D`, `E`); for `book`, `en` 0, `fr` 1, `ne` 1 and Groups 2. A cell above 0 is a link to the detail view of STATUS-04; a cell at 0 is the text "0" with the words "Complete" (not only a color or icon).
- **STATUS-03** Given a site with fewer than two languages, then the page says a second language is needed and shows no table. Given no translated post types, it says so. Given every cell at 0, it says "Every post has a translation in every language."

**Detail view**
- **STATUS-04** Given `admin.php?page=cfpll-status&type=post&lang=ne`, then the page lists the groups of `post` that miss `ne` (`B`, `C`, `D`, `E`), one row each. A row shows the source post's title (linked to its edit screen), its language, its status and its last-modified date, and the action "Add translation". The source is the group's member in the default language and, when there is none (`D`), the member with the lowest ID. A title that is empty shows "(no title)". Rows are ordered by the source's last-modified date, newest first, then ID descending. The list holds 20 rows per page and takes `paged`; a page number beyond the last shows the last page.
- **STATUS-05** The number of rows over all pages of a detail view equals the number in its summary cell (control: STATUS-02 shows the cell).
- **STATUS-06** The "Add translation" link of a row is exactly the string Polylang's `get_new_post_translation_link( $source, $language )` returns for it: `post-new.php` with `post_type`, `from_post`, `new_lang` and a valid `new-post-translation` nonce. Given Polylang returns `''` for the user and the row (a user who cannot create posts of the type, or who is restricted to other languages), the row has no "Add translation" action and no empty link. STATUS adds no capability check of its own for it.
- **STATUS-07** The number of posts read per type is limited to 5000, filterable through `cfpll_status_limit( int $limit, string $type )` (a value below 1 or a non-integer is ignored and 5000 is used). Given a type with more counted posts than the limit, then only the first posts by ID are read, the numbers refer to them, and the page says "Checked the first L of N posts of this type" (N from a count query that reads no posts). Below the limit no such sentence is shown. The test sets the limit to 3.

**Security**
- **STATUS-08** [security] Given an administrator who lacks the `book` capabilities (`edit_others_books`, as registered in the fixtures), then `book` has no row, its posts are in no number, and `type=book` shows the summary instead (control: after the test grants the same administrator those capabilities, the `book` row and its numbers appear). A row's source title and link are shown only for a post the user can `edit_post`; for any other the row shows "(not available)" with no link and no "Add translation".
- **STATUS-09** [security] Given the query arguments `type`, `lang` and `paged`, then each is validated before use: `type` must be a translated post type the user may see (STATUS-08), `lang` a language slug from `pll_languages_list()`, `paged` a positive integer (`absint`). Anything else is ignored and the summary shows. Nothing from the request reaches the output unescaped (`esc_html()`, `esc_url()`, `esc_attr()`); `type=<script>alert(1)</script>` is shown nowhere. The screen is read-only, so it needs no nonce of its own, and the links it prints are built with `add_query_arg()` and `esc_url()`.

**Coexistence**
- **STATUS-10** [coexistence] Given the module is on, then viewing the summary and a detail view changes nothing: posts, post meta, terms, options and transients are identical before and after (control: the page rendered the expected numbers). STATUS adds no column to the post lists and no filter to Polylang's language filter or to `pll_get_post_types`.
- **STATUS-11** [coexistence] The module is on by default and implements `EnabledByDefault`. Given `cfpll_settings[modules]` has no `status` key, the module boots and the submenu exists; given an administrator saves the Modules tab with its switch unticked, `false` is stored, and the menu and every hook of the module are gone (control: before saving, they exist). `overlaps_pro()` is false: it only reads and adds a screen of its own, so it also boots while `POLYLANG_PRO` is defined. With it off the Languages menu is exactly Polylang's plus Companion's.
- **STATUS-12** [coexistence] Given Polylang's admin language filter is set to `fr` (the admin bar filter), then the numbers on the page are the same as with "all languages" selected: STATUS reads every language whatever the filter says (control: a plain `WP_Query` for `post` under the same filter returns only the `fr` posts).

**Cost**
- **STATUS-13** [performance] Given the module is on, then a front-end request, an admin request for any other screen, and an AJAX or REST request make no database query from the module (it adds only the `admin_menu` registration). The page reads posts in batches of 200 with a `WP_Query` that returns full posts (`lang` => `''`, `no_found_rows`, term caches on, never `fields=ids`, which would leave the caches empty and cost one query per post), so the number of queries for a batch does not depend on how many posts it holds: the same page for 5 and for 60 posts makes the same number of queries (a probe measured 8 queries for 9 and for 69 posts).

**Presentation**
- **STATUS-14** Given any view, then tables have a caption, header cells with `scope`, text that states the meaning of every number ("5 groups, 4 without an ne translation") and no information by color alone; every string is translatable (text domain `companion-for-polylang`).

## Fixtures
None: the criteria use data the tests create.

## Edge cases
| Input | Expected |
|---|---|
| A group has two members in the same language | Impossible in Polylang (one per language); if it occurs, the group counts as having that language. |
| A group holds a member in a language that no longer exists | That member is ignored; the group is judged on the languages in `pll_languages_list()`. |
| The default language is deleted or changes | The source shown is the member in the current default language, else the lowest ID. |
| A translation is trashed | It no longer counts, so the group now misses that language (the trashed member is ignored by the status rule). |
| A draft translation exists | It counts. A draft is a translation that someone has started. |
| A source post is `private` and the user cannot `edit_post` it | STATUS-08. |
| A post type is registered with `show_ui` false | It still gets a row if it is translated and the user may edit others' posts of it. |
| Two administrators open the page while posts change | Each view is its own read; there is no cache. |

## Non-goals
- Creating or editing any post, including bulk creation (BULK) and machine translation.
- Terms, menus, strings and media (MEDIA has its own list). Terms get a separate report when they get a bulk spec.
- Percentages, charts, exports, e-mail digests, a dashboard widget or a Site Health test.
- Filtering by author, status or date; a search box.
- Per-user languages as a filter: Polylang's `can_translate()` only controls the "+" link.
- Counting posts with no language (Polylang's Site Health does).

## Owner decisions (2026-12-11)
1. **Default:** on by default, because the module only reads (STATUS-11).
2. **Who sees it:** administrators only (`manage_options`) in this version. Lower capabilities need a test of WordPress's access to a submenu of Languages first.
3. **Scale:** 5000 posts per type is enough (STATUS-07).
