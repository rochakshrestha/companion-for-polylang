# Shared slugs: posts and other non-hierarchical post types (SLUG-SHARE-POSTS)

Status: implemented

Owner approval: 2026-12-13. The owner approved the spec text in the task, with the answers recorded under "Owner decisions (2026-12-13)". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/slug-share.md, which is implemented. It is a separate file so that spec
stays `implemented` while this part goes through its own spec, tests and code PRs (the dup-password.md
precedent). -->

Delta over free Polylang: free Polylang keeps post slugs unique across languages, and so does WordPress
core (`chaise` and `chaise-2`). `docs/specs/slug-share.md` lets translations keep the same slug and says
that "each URL resolves in its own language". The readme says "posts, pages and other non-hierarchical
post types can share slugs". Today only the saving part holds for posts: the French post keeps the shared
slug (`wp_unique_post_slug`, SLUG-12), but its URL never opens. SLUG-12 tests only pages, and only page
paths are resolved in the language of the URL (`SharedSlugs::page_in_language()`, which reads the
`pagename` query var). This spec makes a shared post slug open in the language of its URL too.

Evidence (2026-12-12):
- **A real site's staging copy:** Companion 1.0.0, `hide_default` on, `/%postname%/`. A French post saved
  with the same slug as its English translation answers 301 to the English post. The site serves its
  shared-slug posts with its own workaround plugin instead.
- **Dev site, main (1.2.0 code):** languages en and fr, `hide_default` on, `/%postname%/`, `share_slugs`
  on. An English post and its French translation are both saved as `cfpll-probe-shared`. `/cfpll-probe-shared/`
  answers 200. `/fr/cfpll-probe-shared/` answers 301 to `/cfpll-probe-shared/`, with `X-Redirect-By: Polylang`.

## Polylang hooks and functions used
None beyond those in `docs/specs/slug-share.md`. The post is looked up in the language of the request,
as `page_in_language()` already does for pages (WordPress `parse_query`, `pll_get_post_language`).

## Settings
None. The behaviour is part of the existing `cfpll_settings[slug][share_slugs]`.

## Data stored
None.

## Acceptance criteria
Fixtures: languages en (default) and fr, directory URL mode, the SLUG module on, `share_slugs` on,
permalinks `/%postname%/`. An English post `P` and its French translation `P_fr`, both published and both
saved with the slug `shared-post`. "Answers 200 in language X" means the response is the post of
language X, not a redirect and not a 404.

- **SLUG-16** [seo] Given `P` and `P_fr` as above, with `hide_default` on, then `/shared-post/` answers 200
  with `P`, and `/fr/shared-post/` answers 200 with `P_fr`. With `hide_default` off, `/en/shared-post/`
  answers 200 with `P`, and `/fr/shared-post/` with `P_fr`. In each case, the language switcher, hreflang
  and canonical point to that language's own URL. The test runs with permalinks `/%postname%/` and again
  with `/%year%/%monthnum%/%postname%/` (URLs then carry the posts' date).
- **SLUG-17** [seo] Given a translated, non-hierarchical, public custom post type `book` with rewrite slug
  `book`, an English book and its French translation both saved as `shared-book`, and `hide_default` on,
  then `/book/shared-book/` answers 200 with the English book, and `/fr/book/shared-book/` with the French
  one. With a translated base from `docs/specs/slug.md` (`livre` in French), the French URL is
  `/fr/livre/shared-book/`.
- **SLUG-18** [coexistence] Given `share_slugs` is off, and a French post whose slug `shared-post` was
  shared while the option was on, then requests for that post behave exactly as on a site without
  Companion. Control assertion in the same test: with the option on, `/fr/shared-post/` answers 200 with
  `P_fr`.

## Edge cases
| Input | Expected |
|---|---|
| A post slug used only in one language (no sharing) | Unchanged: WordPress and Polylang resolve it as today. |
| `/fr/shared-post/` when no French post has that slug, but the English one does | Unchanged: Polylang's own behaviour (today a redirect to the English post). |
| A page and a post in the same language with the same slug | Unchanged: WordPress's own order (`/%postname%/` tries the page first). |
| Date-based permalinks (`/%year%/%monthnum%/%postname%/`) | The post of the URL's language with that slug and date opens. (Tested in SLUG-16.) |
| A paged post (`/fr/shared-post/2/`), its feed or its embed | Opens the French post's page 2, feed or embed. |
| A draft or private French post, visitor logged out | Same as for any draft or private post: 404, not the English post. |
| Attachments and hierarchical custom post types | Out of scope, as in `docs/specs/slug-share.md` (they never share a slug). |

## Owner decisions (2026-12-13)
The owner chose the proposed answers to both open questions:
1. **Permalink structures.** SLUG-16 is tested with `/%postname%/` and with `/%year%/%monthnum%/%postname%/`.
   The post is resolved from the `name` query var, so other structures that end in `%postname%` are
   expected to work, but they are not tested.
2. **Readme.** The readme's shared-slugs FAQ also says that shared slugs work only in Polylang's directory
   URL mode (`/fr/`). The code PR makes that change, along with the fix.

## Non-goals
- Sharing slugs across post types, or between a post and a page.
- Renaming existing `-2` slugs when the option is switched on.
- The health check that tests every translated URL answers in its own language (report finding F). It is
  a separate HEALTH proposal.
