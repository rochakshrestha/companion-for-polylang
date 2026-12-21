# TranslatePress import: baseline snapshot and parity verify (TPI-53 to TPI-56)

Status: implemented

Owner approval: 2026-12-17. The owner approved the spec text in the task, including all recommendations under "Open questions". The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec.

<!-- An amendment to docs/specs/tp-import.md (TPI-20, TPI-37, TPI-38) and
docs/specs/tp-import-bundle.md, both implemented. It adds new IDs so existing tests stay as they are.
Source: GitHub issue #187.

Today `verify` renders TranslatePress and Polylang from the same database after the import. That
compares the imported site with TranslatePress running on the imported database, not with what
production actually served before the cutover. This spec adds a snapshot of production before the
import and a `verify --baseline` mode that compares Polylang against that snapshot without needing
the TranslatePress context, and separates content differences from known non-goals and planned URL
changes. -->

Delta over free Polylang: free Polylang has no importer, and the TPI specs already add one and a `verify` command. This spec closes #187: `verify` cannot detect that production drifted before cutover, cannot prove parity against the pages production really served, and counts known non-goals (unimported page chrome, typography, planned redirects) as failures that block sign-off. It adds a read-only snapshot command and a baseline comparison mode. It does not change the existing in-process TranslatePress comparison of TPI-20, the typography rules of TPI-37, the unreplaced-variable check of TPI-38, or the redirect and URL-change rules of TPI-44.

All new behaviour is in WP-CLI commands. No new route, option, meta key, block or front-end hook is added, and the snapshot writes only the baseline file the user names, not the database. TPI-23 and TPI-24 stay as written; the snapshot and baseline verify run only from WP-CLI, so no new `[coexistence]` or `[performance]` criterion is added. The one new input, a baseline or URL-list file, has the `[security]` criterion TPI-56.

## Polylang hooks and functions used

Those of `tp-import.md`, all already listed in `docs/polylang-api.md`. No new one. The snapshot fetches public URLs concurrently with `curl_multi` (`HttpFetcher`, `--http-jobs`) and falls back to WordPress `wp_remote_get()` sequentially when `--http-jobs=1` or curl is unavailable; `verify --baseline` renders the Polylang site with the existing `pll-context.php` child (TPI-20, TPI-44).

| Hook or function | Why |
|---|---|
| `pll_get_post()`, `pll_get_term()`, `get_permalink()`, `get_term_link()` | The existing map from TranslatePress addresses to Polylang addresses used to match baseline URLs (TPI-20, TPI-44). |
| WordPress `wp_remote_get()` | Snapshot fetches the public pages as a logged-out visitor, like HEALTH does for its sample. |

## Third-party code used

Nothing new. Core sitemap URLs (`wp-sitemap.xml`) are read as XML with `SimpleXMLElement` or WordPress's sitemap providers; an SEO plugin's sitemap URL can be passed with `--sitemap=<url>` and is read as XML data, without reading that plugin's code.

## Settings

None beyond the existing ones.

## Data stored

A baseline file only, at the path given with `--file`, mode `0600` (written with the existing private file helper of TPI-25):

```json
{
  "format": 1,
  "time": "2026-12-17T10:00:00Z",
  "home": "https://example.com",
  "pages": [
    {
      "url": "https://example.com/fr/journal/",
      "status": 200,
      "location": "",
      "lang": "fr-FR",
      "title": "Le Journal",
      "description": "…",
      "h1": "Le Journal",
      "canonical": "https://example.com/fr/journal/",
      "robots": "noindex",
      "hreflang": { "en": "https://example.com/journal/", "fr": "https://example.com/fr/journal/" }
    }
  ]
}
```

`robots` is the value of `<meta name="robots">` or the `X-Robots-Tag` response header, joined when both exist; an empty string means none. No database option, meta or transient is written.

## Commands

- `wp cfpll tp-import snapshot --file=<path> [--urls=sitemap|<list.txt>] [--sitemap=<url>] [--base=<url>] [--limit=<n>] [--taxonomies] [--http-jobs=<n>]`: fetches the URLs and writes the baseline file. `--urls` defaults to `sitemap`. `sitemap` reads the sitemap index at `--sitemap` or `home_url( '/wp-sitemap.xml' )` and follows its child sitemaps. `list.txt` holds one URL per line, blank lines and `#` comments ignored. `--base` defaults to `home_url()`. `--limit` defaults to 2000; URLs over the limit are counted, listed by URL and reported, not silently dropped (issue #268). `--http-jobs` defaults to 8 concurrent HTTP requests (`1` forces sequential WordPress HTTP API requests; sequential fallback is also used when curl is unavailable). Redirects are not followed: a 301/302 is recorded with its status and `location`, and the snapshot's head fields come from that response (issue #272). `--taxonomies` appends translated category, tag and other public taxonomy archive URLs and reports counts by URL type (issue #256); when TranslatePress settings and slug tables exist, those URLs come from TranslatePress's slug tables and translated bases (so production's translated archive URLs are included before the import), and same-host hreflang targets found on fetched pages are also included. Writes no database data.
- `wp cfpll tp-import verify [--baseline=<path>] [--content-only] [--verbose] [--compare-text] [--cache-renders[=<dir>]] [--cache-ttl=<seconds>] [--http-render] [--http-jobs=<n>]`: with `--baseline`, compares the current Polylang site against that baseline and does not run the TranslatePress child render. Without `--baseline`, TPI-20's mode is unchanged. With `--content-only`, only content differences fail the command. `--verbose` lists every staging noindex canonical/robots line instead of a grouped summary (issue #252). `--compare-text` compares the stored visible-text hash (issue #260). `--cache-renders[=<dir>]` shares the TPI-20 render cache between normal and baseline verify; persistent forked Polylang render workers are enabled by default when `--jobs` is above 1 (disable with `--no-workers`). `--http-render` fetches Polylang pages over HTTP in parallel (`--http-jobs`, default 8) and only requests `http`/`https` URLs on the current site origin, refusing another host, scheme, port or credentialed URL; it sends no cookies, so password-protected staging pages still need the in-process renderer.

## Acceptance criteria

Fixtures as in `tp-import.md`: en (default, no prefix), fr and ne, directory URLs; a post `P` with translations, a category, and a term archive; baseline JSON written by `snapshot` or built in the test from the same shape.

- **TPI-53** Given a list of URLs or a sitemap index, when `wp cfpll tp-import snapshot --file=baseline.json --urls=list.txt` runs, then it fetches each URL once as a logged-out visitor (concurrently with `curl_multi` by default, bounded by `--http-jobs`; sequentially with `wp_remote_get()` when `--http-jobs=1` or curl is unavailable), and writes one `pages` entry per URL holding `status`, `lang`, `title`, `description`, first `h1`, `canonical`, `robots`, the `hreflang` map and a `text_hash` of the normalized visible text, plus an empty-string value for a field the page does not print. A non-200 page is recorded with its status and whatever head fields it has. The file is mode `0600`, no database row changes, and the command exits 0 and prints the counted, skipped (other host) and over-limit URLs. Given `--urls=sitemap`, it reads the sitemap index at `--sitemap` or `home_url( '/wp-sitemap.xml' )`, follows its `<sitemap><loc>` children and fetches each page `<loc>`; duplicates are fetched once. Given `--taxonomies`, it also appends every translated public taxonomy archive URL on the `--base` origin (from TranslatePress's slug tables when available, else the current translated terms; so staging-to-production snapshots keep the production host and include production's translated archive URLs before the import) and same-host hreflang targets on fetched pages, and reports taxonomy versus other URL counts (issues #256, #262, #272). A 301/302 response is recorded with its status and `location`, not followed (issue #272). Control: the baseline holds one entry per fetched URL and `--limit=1` reports the over-limit count and the omitted URL (issues #268). A default snapshot of 504 URLs writes all 504.
- **TPI-54** [seo] Given a baseline file and a finished import, when `wp cfpll tp-import verify --baseline=baseline.json` runs, then it renders the current Polylang site in-process for every baseline URL, matching each baseline URL to the Polylang URL by the TPI-20/TPI-44 address map (and by path when the baseline host differs from the current home URL), and compares status, `<html lang>`, `<title>`, meta description, first H1, canonical, robots and the hreflang set (language codes, URLs mapped as in TPI-20). It works with TranslatePress absent or inactive. It exits 0 and prints the number of matched URLs when there is no content difference, and exits 1 when a content difference exists. With `--compare-text`, it also compares the current visible-text hash with the baseline's `text_hash`; a difference (or an older baseline without a hash) is a content difference (issue #260). Control: a baseline built from the current Polylang site gives 0 differences and the same number of URLs as the file's `pages` entries.
- **TPI-55** Given differences between a baseline and the current site, when `verify --baseline=baseline.json` runs, then its output has four sections with those names: `Content differences`, `Expected term-archive differences (not counted)`, `Expected non-goals` and `Planned URL changes`, each with a count in the summary. A typography-only difference (the TPI-37 comparison) and an unimported page-chrome difference (the baseline value equals a `plan->chrome()` dictionary or gettext translation for that language while Polylang prints the source original) are listed under `Expected non-goals`. Staging noindex canonical and robots differences are collapsed into one `Staging environment noise` summary line under `Expected non-goals`; robots still collapse when both baseline and Polylang are noindex, for example `follow, noindex` vs `nofollow, noindex`; `--verbose` lists every URL instead (issues #252, #267). Taxonomy archive URLs keep only wording/suffix differences under that section (case-insensitive translated term names and archive label/suffix wording); a baseline taxonomy/hreflang target that returns 404 or 301 on Polylang, a term-archive hreflang URL change, a baseline status difference and a baseline that captured the source term archive are content differences (issue #272). Baseline hreflang targets not already in the baseline pages are rendered too and a non-200 target is a content difference; a baseline 3xx page also compares its `location` with Polylang's redirect target. Taxonomy archive wording uses the hardened anchored classifier of TPI-50: extra label words and short term-name substrings outside the structure stay content differences, and dictionary checks read only rows relevant to the comparison (issues #269, #270). A baseline URL whose planned URL change of `plan` is a 301 to the current URL is listed under `Planned URL changes`. Every other difference, including an unreplaced SEO variable (TPI-38), a non-term canonical or hreflang difference and a status difference, is a content difference; an unrelated title difference on a term archive stays a content difference. Exits 1 when any content difference or expected non-goal exists; with `--content-only`, exits 0 when `Content differences` is empty even if `Expected non-goals` is not, and still exits 1 when a content difference exists. Control: a content difference makes both the default and `--content-only` exit 1, and a run with only expected non-goals exits 0 only with `--content-only`.
- **TPI-56** [security] Given `snapshot` or `verify --baseline`, when the baseline file or URL list is missing, unreadable, not valid JSON or XML, has a `format` other than `1`, has no `pages` array, or holds a non-scalar field, then the command exits 1 and writes nothing; no PHP notice or fatal occurs. `snapshot` sends requests only to `http` or `https` URLs on the host of `--base` (default `home_url()`): URLs on another host, `file://`, `ftp://`, `javascript:` and other schemes are skipped and reported, and a sitemap on another host is refused. The snapshot writes no cookies, no logged-in user data and no database row; the baseline file is mode `0600`. Control: the same commands with a valid file on the same host succeed and produce TPI-53 and TPI-54 results.

## Fixtures

None. The baseline is JSON data built in each test; page HTML comes from the existing TPI fixture site or inline test responses.

## Edge cases

| Input | Expected |
|---|---|
| Baseline URL exists but now answers 404 or 301 | Recorded as a content difference (status), not skipped; a planned 301 listed by `plan` goes under `Planned URL changes` instead. |
| Baseline has a URL that no longer exists in the import scope | Compared by path; a 404 or another page is a content difference unless `plan` lists it as a planned URL change. |
| Baseline host differs from the current site's home URL (production baseline checked on a staging copy) | URLs are matched by path; the baseline `home` is kept in the file and reported in the summary. |
| Baseline has more than `--limit` URLs | First `--limit` fetched, the rest counted, each named and reported as over limit; no silent drop. |
| Sitemap index has invalid XML or a child sitemap is unreachable | Command exits 1 with the reason; no baseline file is written. |
| A page has both `<meta name="robots">` and `X-Robots-Tag` | Both values are joined with `, ` in `robots`; comparison is exact. |
| Baseline JSON from a future or unknown format | Exits 1, nothing written or rendered. |
| `verify --baseline` on a site where TranslatePress is active | Works without entering the TranslatePress context; no TranslatePress code is loaded. |
| `verify --baseline --content-only` with only typography differences | Exits 0; typography is under `Expected non-goals`. |

## Non-goals

- Taking a baseline automatically on import, or changing production during the snapshot. The snapshot only reads.
- Detecting that production changed after the snapshot; that is what a fresh snapshot is for.
- Comparing pages that are not in the baseline, or crawling links found on pages.
- Replacing the existing in-process `verify` (TPI-20) or the TranslatePress context.
- Storing baselines in the database, uploading them through the admin, or adding a baseline tab to the bundle screen.
- Translating page chrome, typography or URLs; those remain CHROME, TPI-37 and TPI-12/TPI-13.

## Open questions (answer before approval)

1. **How the snapshot reads pages.** Draft fetches public URLs with `wp_remote_get()` as a logged-out visitor, from the site or from `--base`. That works while TranslatePress is active and captures what visitors saw. The alternative is to render the TranslatePress context in a child process, which needs the child and TranslatePress data but avoids loopback failures. Recommendation: HTTP fetch, because production parity means the rendered public page, and it does not load TranslatePress code.
   Answer (owner, 2026-12-17): HTTP fetch, the recommendation.
2. **Sitemap input.** Draft reads the WordPress core sitemap at `home_url( '/wp-sitemap.xml' )` by default and lets `--sitemap=<url>` name Rank Math's or Yoast's sitemap index. It reads the XML only as data and does not read plugin code. Is core sitemap plus an explicit `--sitemap` URL enough for the production sitemap set? Recommendation: yes.
   Answer (owner, 2026-12-17): yes, core sitemap plus an explicit `--sitemap` URL, the recommendation.
3. **Default exit code with expected non-goals.** Draft exits 1 by default when `Expected non-goals` is not empty, and `--content-only` makes only `Content differences` fail. Should the default instead already ignore expected non-goals, and have `--strict` count them? Recommendation: keep the explicit `--content-only` switch, so a default baseline run still shows every visible difference as a failure unless the user accepts non-goals.
   Answer (owner, 2026-12-17): keep the explicit `--content-only` switch, the recommendation.
4. **Recognising unimported page chrome.** Draft puts a chrome difference under `Expected non-goals` only when the baseline value equals a dictionary or gettext translation from `plan->chrome()` for that language and Polylang prints the source original. A chrome difference that cannot be matched that way stays a content difference. Is that strict enough, or should every difference in a known chrome string be a non-goal? Recommendation: keep the dictionary/gettext match, so a real content difference is not hidden as chrome.
   Answer (owner, 2026-12-17): keep the dictionary/gettext match, the recommendation.
5. **Baseline host matching.** Draft matches baseline URLs to the current site by path after the TPI-20/TPI-44 map. Should a baseline from another host be accepted only with an explicit flag, to avoid comparing the wrong site? Recommendation: keep path matching but report the baseline `home` in the summary and require `format` 1; add a flag only if the owner wants one.
   Answer (owner, 2026-12-17): keep path matching, report the baseline `home` and require `format` 1; no extra flag, the recommendation.
