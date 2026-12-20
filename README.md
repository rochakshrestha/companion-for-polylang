# Companion for Polylang

**Speak your visitors' language, without a premium budget.**

Companion for Polylang is a free add-on for the free [Polylang](https://wordpress.org/plugins/polylang/) plugin. It adds the everyday extras a multilingual WordPress site needs, so a small business, blogger or non-profit can reach customers in their own language.

> Not affiliated with or endorsed by WP SYNTEX, the makers of Polylang. For official premium support and advanced features see [Polylang Pro](https://polylang.pro/). Official documentation: [polylang.pro/documentation](https://polylang.pro/documentation/).

**Status: 1.6.1.** One-click duplication, bulk translations, translated media details, field sync, ACF field and block support, translated URL slugs, a multilingual health check with an SEO audit screen, a translation status report, block theme chrome translation, XLIFF exchange, optional machine translation and an import from TranslatePress are ready to use. Download the zip from [Releases](https://github.com/rochakshrestha/companion-for-polylang/releases). **See what's planned next in the [roadmap](docs/ROADMAP.md).**

**Renamed:** this plugin was called Toolkit for Polylang up to 0.1.0. If you installed that release, activate Companion for Polylang first (your settings move over), then delete Toolkit for Polylang.

**Requirements:** WordPress 6.8+, PHP 8.3+ and free Polylang 3.9+.

## Why a multilingual site matters

People trust and buy from sites in their own language. A site in your visitors' language helps you:

- **Reach new markets.** Show up in search results in each country and language you serve.
- **Convert more visitors.** Visitors stay longer and act more often when they don't have to translate the page in their head.
- **Build trust.** Local words in the address bar, the menus and the content tell visitors the site was made for them.

## Why we built this

Polylang is an excellent way to make a WordPress site multilingual, and its free version already does a lot. Running a site on free Polylang day to day still leaves some jobs to do by hand: translating URLs, copying content into each new language, keeping fields in step, and retyping image details for every language.

Not every site has the budget for a premium licence. Personal sites, small shops, local clubs and non-profits often don't. Companion for Polylang is for sites that want to stay on free Polylang and still save time on these everyday jobs.

**Running a commercial or business-critical site? Use [Polylang Pro](https://polylang.pro/).** It's the official, supported choice from the people who make Polylang, and it helps fund the plugin the whole community relies on.

## What you'll get

| | Feature | What it does for you |
|---|---|---|
| 🔗 | **Translated URLs** | Addresses in each visitor's language, like `/en/products/` and `/fr/produits/`. Better for local search and easier to share. |
| 📄 | **One-click duplication** | Start a new translation with the content already in place, images and links included, then just translate. |
| 📚 | **Bulk translations** | Select many posts and create their missing translations as drafts in one step, content already in place. |
| 📊 | **Translation status** | One screen that shows which posts still miss a translation, by post type and language, with a link to add each one. |
| 🧩 | **ACF fields and blocks** | Advanced Custom Fields and Secure Custom Fields keep working in translations, with images, posts and terms pointing to their translated versions. |
| 🔄 | **Field sync you choose** | Keep opening hours, phone numbers or other custom fields the same across languages, one field at a time. |
| 🖼️ | **Translated media details** | Alt text, captions and descriptions carried over to every language, for better accessibility and image search. |
| 🔍 | **SEO audit** | Languages → SEO audit turns the multilingual health scan into readiness checks, per-language cards and a URL table with a configuration summary. |
| 🌐 | **Block theme chrome** | Translate template parts, menus, synced patterns and theme strings with a per-language dictionary, plus a server-rendered language switcher block and shortcode. |
| 🗂️ | **Translation exchange** | Export posts as XLIFF 1.2 for a translator and import the translated file back into the existing translations. |
| 🤖 | **Machine translation** | An optional post-list action creates draft translations with Google Cloud Translation or Gemini using your own API key. |
| 🤝 | **Plays well with others** | Works alongside Yoast SEO, Rank Math and popular AI translation add-ons for Polylang. |

## Our promises

- **Free and open source**, GPL-licensed, made for WordPress.org.
- **Switch on only what you need.** Every feature has its own switch. Turn them all off and your site is exactly as it was.
- **Safe for your site.** If Polylang is missing, Companion waits quietly and shows a notice. If you move to Polylang Pro, overlapping features step aside automatically.
- **Respectful of Polylang.** Built only on free Polylang's public tools, with no Polylang Pro code inside.

## Coming later

Page builder support and more are planned in the [roadmap](docs/ROADMAP.md).

## TranslatePress migration

Moving from TranslatePress to Polylang? The TranslatePress import module has a production cutover checklist in Languages → Companion → TranslatePress import and a read-only readiness command:

```bash
wp cfpll tp-import readiness --baseline=baseline.json
```

The checklist covers a fresh `snapshot --taxonomies`, `verify --baseline --content-only --compare-text`, term-archive spot checks, browser checks for page chrome, language switcher and forms, cache/noindex checks (including `--skip-cache-purge`), backup/restore and `undo` rehearsal, and the production database cutover method. See the [WordPress.org readme](readme.txt) for the full steps.

## Privacy and external services

Companion for Polylang collects no telemetry or usage data and loads no external assets. The optional Machine translation module sends a selected post's title, content and excerpt to Google Cloud Translation or Gemini only when you configure your own API key and run its bulk action. The health check and the TranslatePress baseline snapshot only request pages from your own site (or the `--base` host you provide). See the [WordPress.org readme](readme.txt) for the full external-services and privacy details.

## Get involved

Running free Polylang on a real site? Your feedback shapes what we build first: open an issue and tell us what slows you down.

Developers and contributors: start with [AGENTS.md](AGENTS.md) for the rules, commands and how work is checked, and [docs/PLAN.md](docs/PLAN.md) for the full plan.

## License

[GPL-2.0-or-later](LICENSE).
