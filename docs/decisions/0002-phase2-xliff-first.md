# 0002 — XLIFF is the next Phase 2 module

Date: 2026-12-15

## Context

Phase 2 items still unbuilt (`docs/ROADMAP.md`): string translation management, basic XLIFF
export/import, bulk translation for taxonomies, page builder compatibility, optional machine
translation with the site's own API key, plus translatable archive/author/search/feed slug bases
(deferred from Phase 1, `docs/PLAN.md`). None has a spec yet.

## Decision

Draft `docs/specs/xliff.md` (basic XLIFF 1.2 export/import for posts) first. It is the only
remaining Phase 2 item with a standard file format to implement against, a clear delta over free
Polylang (no file exchange exists there), and no dependency on a third party's API key or editor
internals. String translation management risks rebuilding what free Polylang already ships;
machine translation needs API-key UX and cost decisions that belong with the owner; page builder
compatibility needs a named builder first.

## Consequences

- The spec stays `Status: draft` with no `Owner approval:` line until the owner approves the text;
  tests and code follow only after that, per the usual three-PR workflow.
- Basic XLIFF deliberately does not create missing translations (BULK does) and never touches
  slugs (SLUG owns them). Creating translations on import is Phase 3 "advanced XLIFF" material.
