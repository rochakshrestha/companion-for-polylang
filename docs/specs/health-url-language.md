# Multilingual health check: each page opens in its own language (HEALTH-18 to HEALTH-20)

Status: implemented

Owner approval: 2026-12-13. The owner approved the spec text in the task, as amended in PR #128. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answers to the open questions are under "Open questions".

<!-- An amendment to docs/specs/health.md, which is implemented. It is a separate file so health.md stays
`implemented` while this part goes through its own spec, tests and code PRs (the dup-password.md and
acf-late-load.md precedent). Field report, 2026-12-12: on a live site, translated posts with a shared slug
answered 301 to the English post (issue #108, fixed in 1.3.0 by SLUG-16 to SLUG-18), and the
health check did not report it. -->

Delta over free Polylang: free Polylang has no check of the pages a site serves. HEALTH (`health.md`) fetches a sample of them, but it reads only the sampled pages that answer 2xx. A sampled page that answers with a redirect or a 4xx is dropped from the report without an issue, so a test can come back `good` while a French post redirects to its English version. HEALTH-07 reports such a redirect only when the page is also an hreflang target of another checked page, and it does not say which language the redirect leads to. Pages that share their slug with a translation (SLUG-12, SLUG-16) are the ones most likely to resolve to the wrong language, and the sample of HEALTH-02 picks them only by chance. This spec adds one check to the existing `cfpll_canonical` test: every sampled page answers 200 in its own language, without a redirect. It also makes the sample include a shared-slug post when there is one. It adds no test, no fetch and no setting, and it changes no output.

## Polylang hooks and functions used
Those of `health.md`. No new ones: `pll_home_url()` and `pll_get_post_translations()` already give each language's home URL and each sampled post's group.

## Settings
None. The switch is HEALTH's own (HEALTH-13).

## Data stored
None beyond `cfpll_health_last` (`health.md`), which holds the new issues like any other.

## Acceptance criteria
Fixtures and the way fetches are tested are those of `health.md`: languages `en` (default), `fr`, `ne`; `P_en`, `P_fr`, `P_ne`; every fetch answered by a `pre_http_request` filter.

- **HEALTH-18** [seo] Given the served `P_fr` answers 301 with `Location` set to `P_en`'s URL, when `cfpll_canonical` runs, then its status is `recommended` and the issue for `P_fr`'s URL says the French page redirects to the English version (with that URL), so search engines may not index the French page. The same holds for 302, 307 and 308. The language a redirect leads to is found like this:
  - when `Location` (made absolute against the page URL, normalized as HEALTH-08 compares canonicals) is the URL of another translation in the sampled post's group, it is that translation's language;
  - otherwise, the language whose `pll_home_url()` is the longest prefix of `Location`; when that is the page's own language, the issue says the page redirects to another address (with the URL);
  - otherwise, the issue says the page redirects to another address.

  Given the served `P_fr` answers 404 or 410, the issue says the page returns an error (with the status code). A 5xx or a `WP_Error` stays HEALTH-09's "could not be checked". These checks apply to every sampled URL of HEALTH-02, including each language's home URL, and not to hreflang targets, which HEALTH-07 checks. HEALTH-07 is unchanged: when another checked page lists the redirecting page in its hreflang set, `cfpll_hreflang` reports it too. Control: with `P_fr` served 200 with `<html lang="fr-FR">`, its own canonical and the HEALTH-05 hreflang set, `cfpll_canonical` is `good`.
- **HEALTH-19** [seo] Given `P_fr`'s slug equals `P_en`'s (a shared slug), and four other French posts, each translated, were modified more recently than `P_fr`, when a test runs, then `P_fr`'s URL is in the run's sample. For each language, one of its three posts (HEALTH-02) is the most recently modified post of that language whose `post_name` equals the `post_name` of a translation in its group, when one exists among the 200 most recently modified published posts the sample already reads. The other places are filled as before. The number of posts per language (3) and of fetches per run (30) are unchanged. Control: with no shared slug, the sample is exactly HEALTH-02's.
- **HEALTH-20** [security] Given a sampled page answers 301 with `Location: "><script>alert(1)</script>`, when the result is built and when the Companion page (HEALTH-15) shows it, then neither has unescaped markup from the header. The URL is shown through `esc_url()` when it is absolute, and through `esc_html()` otherwise, as HEALTH-10 does.

HEALTH-14 still holds: these checks read only responses the run has already fetched, so they add no HTTP request. HEALTH-19's check of slugs runs only during a run, on the posts the sample already reads, with the translation groups it already loads.

## Edge cases
| Input | Expected |
|---|---|
| The default language's home with `hide_default` off: Polylang redirects the site root to `/en/` | Not sampled: HEALTH-02 samples `pll_home_url()` of each language, which is `/en/` there, not the root. |
| A redirect to the same URL with or without a trailing slash, or from `http` to `https` | An issue that the page redirects to another address: the sampled URL is the permalink WordPress prints, so a redirect from it means links and hreflang point at a redirect. |
| A plugin that redirects visitors by browser language | The run sends no `Accept-Language`; the redirect is reported with the language it leads to. |
| A shared-slug post whose own page answers 200 in its language | Sampled (HEALTH-19), no issue. |
| Two languages whose home URLs are prefixes of each other (directory mode, `hide_default` on: `/` and `/fr/`) | The longest prefix wins, so `/fr/x/` is French and `/x/` English. |
| Subdomain or domain mode | Each language's home has its own host; the prefix match uses the full URL, so the host decides. |

## Non-goals
- Following redirects or fetching the redirect's target. The run makes no extra fetch.
- Checking that the page's content is in the right language beyond `<html lang>` (HEALTH-08).
- Fixing anything; HEALTH only reports.
- A third Site Health test. The check belongs to `cfpll_canonical`, whose good label already promises that page languages match (Open question 1, answered).

## Open questions (answer before approval)
Whoever works on this spec records each answer here, under its question, as `Answer (owner, YYYY-MM-DD): …`, changes the criteria the answer affects in the same PR, and ticks the matching box in the PR description. The owner approves only once every question has an answer.

1. **Which test reports it.** In `cfpll_canonical` (drafted), or in a third test, such as `cfpll_language_urls` with the good label "Translated pages open in their own language"? A third test runs its own sample, so up to 30 more self-requests per run and per weekly check. Recommendation: `cfpll_canonical`. It adds no fetch, and its good label, "Canonical links and page languages match", already covers it.
   Answer (owner, 2026-12-13): `cfpll_canonical`, the recommendation. HEALTH-18 stays as written; no third test.
2. **Sampling shared slugs (HEALTH-19).** Give one of the three places per language to a shared-slug post, or leave HEALTH-02's sample as it is? Recommendation: give it the place. Shared slugs are where the field report's redirect came from, and three most-recent posts on a busy site will rarely include one.
   Answer (owner, 2026-12-13): Give it the place, the recommendation. HEALTH-19 stays as written.
