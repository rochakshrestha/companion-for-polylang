# Compatibility with SEO plugins (COMPAT, part 2)

Status: draft

<!-- Part of COMPAT, in its own file so docs/specs/compat.md can reach `implemented` before SLUG
ships: gate 5 tracks status per file. IDs continue after compat.md. To be written to the template
once SLUG base slugs (M2a) are implemented. -->

Delta over free Polylang: free Polylang 3.9.1 integrates Yoast SEO (language filtering of its sitemap queries, archive URLs per language, a front-page canonical fix; `integrations/wpseo/`) and has no Rank Math integration. `slug.md` covers WordPress core sitemaps, hreflang and the canonical (SLUG-03 to SLUG-05) and leaves Yoast and Rank Math to this file.

## Acceptance criteria (placeholders, to be rewritten with exact values)
- **COMPAT-06** [seo] With SLUG on and Yoast SEO active, Yoast's sitemaps and its `rel=canonical` use each post's and term's translated URL.
- **COMPAT-07** [seo] With SLUG on and Rank Math active, Rank Math's sitemaps and its `rel=canonical` use each post's and term's translated URL.
