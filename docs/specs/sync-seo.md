# Sync: SEO plugin fields (SYNC-SEO)

Status: draft

Owner approval: 2026-12-10. The status line changes to `approved` in the tests PR, which adds the pending tests that gate 5 requires for an approved spec. The owner's answers to the open questions are under "Owner decisions (2026-12-10)".

Delta over free Polylang: free Polylang's Yoast SEO integration (`integrations/wpseo/`) decides on its own which Yoast metas it copies or syncs through `pll_copy_post_metas`, and free Polylang has no Rank Math integration. SYNC (`docs/specs/sync.md`) lets an administrator add any custom field as a rule key, including SEO fields that must differ per language. A rule for such a field would give every translation the same SEO title, description, focus keyword or canonical URL, so search engines would see duplicate or wrong-language metadata, and a synced canonical would point every translation at one URL. This spec adds a second blocklist to SYNC for those fields. It is a separate file so `sync.md` stays `implemented` while this part goes through its own spec, tests and code PRs.

## Polylang hooks and functions used
None beyond those in `docs/specs/sync.md`. The check runs in `Rules::sanitize()` (tab save) and `Rules::from_stored()` (runtime), where SYNC-08's blocklist already runs.

## Settings
No new settings. Uses `cfpll_settings[sync][rules]` from SYNC.

## Data stored
Nothing new.

## Acceptance criteria
Fixtures: as in `docs/specs/sync.md` (languages `en`, `fr`, `ne`; linked posts `P_en`, `P_fr`, `P_ne`; Polylang's `options['sync']` is `[]`).

The SEO keys are:
- Yoast SEO: `_yoast_wpseo_title`, `_yoast_wpseo_metadesc`, `_yoast_wpseo_focuskw`, `_yoast_wpseo_canonical`, `_yoast_wpseo_bctitle`, `_yoast_wpseo_opengraph-title`, `_yoast_wpseo_opengraph-description`, `_yoast_wpseo_twitter-title`, `_yoast_wpseo_twitter-description`.
- Rank Math: `rank_math_title`, `rank_math_description`, `rank_math_focus_keyword`, `rank_math_canonical_url`, `rank_math_breadcrumb_title`, `rank_math_facebook_title`, `rank_math_facebook_description`, `rank_math_twitter_title`, `rank_math_twitter_description`.

- **SYNC-11** [security] Given the SYNC tab is saved through `options.php` with a rule for any SEO key and a rule for `color`, then the `color` rule is stored (control) and the SEO rule is not, and an admin notice (`add_settings_error()`) names the key and says it holds the page's SEO text or canonical URL for one language, so each translation keeps its own. The notice differs from SYNC-08's "WordPress, Polylang or Companion manages it" notice.
- **SYNC-12** [security] Given rules for `price` and `_yoast_wpseo_title` are already stored (saved before this change), when an administrator saves `P_en` with `price = '25'` and a new `_yoast_wpseo_title`, then `P_fr` gets `price = '25'` (control) and keeps its own `_yoast_wpseo_title`. Given Polylang's Yoast integration is not loaded, the SEO key gets no row on `P_fr` that it did not have before.

## Edge cases
| Input | Expected |
|---|---|
| A rule for an SEO key saved before this change | Ignored at runtime (SYNC-12); dropped with the SYNC-11 notice on the next save of the SYNC tab. |
| A Yoast or Rank Math key not in the list (robots, schema, primary term) | Allowed as a rule key, as today. |
| SEO plugin not installed | Same behaviour: the keys are blocked by name, whether or not the plugin is active. |

## Non-goals
- Changing what Polylang's own Yoast integration copies or syncs.
- SEOPress, All in One SEO (stores its data in its own table, not post meta), The SEO Framework and other SEO plugins: possible later additions.
- Robots, schema and primary-term keys, which a site may reasonably keep the same across languages.
- Translating SEO fields.

## Owner decisions (2026-12-10)
The owner approved the text as written, so the open questions take the defaults the draft proposed:
1. **Robots keys** (`_yoast_wpseo_meta-robots-noindex`, `rank_math_robots`) stay syncable.
2. **SEOPress keys** are left for later (see Non-goals).
