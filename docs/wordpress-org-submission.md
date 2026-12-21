# Submitting to WordPress.org

Owner-only from step 2 onwards. Everything before it can be checked by anyone with `bin/benchmark`.

## Already in place

- **Slug and name:** `companion-for-polylang`, "Companion for Polylang". WordPress.org rejects names
  that *start* with another product's trademark; the "… for Polylang" form is accepted and credits
  Polylang (`docs/PLAN.md`, Decisions).
- **Non-affiliation disclaimer** in `readme.txt`, `README.md` and the settings page (CORE-08).
- **`readme.txt`**: description, installation, FAQ, seven screenshot captions that match the seven
  images in `.wordpress-org/`, changelog, `Requires at least: 6.8`, `Requires PHP: 8.3`,
  `Tested up to`, `Stable tag: 1.6.0`.
- **Plugin Check and packaging** are CI gates: gate 14 (`wp plugin check` on the built zip) and
  gate 15 (the zip installs on a fresh site; uninstall leaves no `cfpll_` rows).
- **Deploy pipeline:** `.github/workflows/release.yml` builds the zip on every tag, smoke-tests it,
  attaches it to the GitHub release, and deploys to the WordPress.org SVN repository only once the
  repository variable `WPORG_DEPLOY` is `true`.

## Before submitting (10 minutes)

```sh
bin/benchmark --gate 14,15   # Plugin Check on the zip + install/uninstall smoke
npx wp-env start && bin/benchmark --gate 13   # .pot is current, no untranslatable strings
```

Check the zip's contents (`bash bin/build-zip.sh`): `vendor/`, `node_modules/`, `tests/`, `bin/`,
`build/` and `.github/` must not be inside it (`.distignore`).

## Submit (owner)

1. Create the plugin at <https://wordpress.org/plugins/developers/add/> with the zip from the latest
   GitHub release and the slug `companion-for-polylang`. This reserves the name; review follows by
   email, often a few weeks.
2. Answer the reviewer's questions by reply. The two most likely ones:
   - *Trademark:* point at the "… for Polylang" naming rule and the non-affiliation disclaimer.
   - *External services:* none are used by default. The optional Machine translation module sends a
     selected or saved post's title, content and excerpt to Google Cloud Translation or Gemini when
     the site owner saves an API key and runs its explicit bulk action or saves a post with automatic
     translation on (on by default for the module, which is off by default); this is documented under
     "External services" and "Privacy" in `readme.txt`, together with the providers' terms and
     privacy links.
     The health check and TranslatePress baseline snapshot only fetch the site's own URLs (or the
     `--base` host the user provides), and there is no telemetry or usage tracking.
3. When accepted, the reviewer creates the SVN repository.
4. Add the secrets `SVN_USERNAME` and `SVN_PASSWORD` (Settings → Secrets → Actions) and set the
   repository variable `WPORG_DEPLOY` to `true` (Settings → Variables → Actions).
5. Tag the next release (`1.6.0` after this release). The release workflow deploys the same zip it
   attached to the GitHub release, so the two never drift.

## After approval

- `Stable tag` in `readme.txt` is what WordPress.org serves: a tag is only live once the SVN deploy
  for it finished. Check the plugin page after the workflow is green.
- Optional, and worth doing before the first release: a banner (772×250) and an icon (128×128 and
  256×256) in `.wordpress-org/`; the seven screenshots already there are used as they are.
- Updates reach users from WordPress.org, so the GitHub release is for people who install the zip by
  hand. Keep both in step; `readme.txt`'s changelog is the source of truth for both.

## Not part of submission

- WordPress.org does not read GitHub issues. Support requests arrive in the plugin's forum, so watch
  it after the first release and route real bugs into GitHub issues.
