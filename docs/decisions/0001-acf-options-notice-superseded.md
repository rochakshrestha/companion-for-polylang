# 0001 — ACF options-page notice spec superseded by ACF-42

Date: 2026-12-15

## Context

`docs/specs/acf-options-notice.md` (ACF-38 to ACF-42, PR #152, closed unmerged) was drafted against
`acf-gallery-clone-options.md`: it assumed per-language options values are always on, and added a
notice for the ordinary case. In parallel, `acf-option-values.md` took the same IDs (ACF-38 to
ACF-44) and implemented the ordinary-case notice as its ACF-42 (shipped in 1.4.1): with
`option_values` `'language'`, `OptionLanguage::notice()` has printed "saved for %1$s only…" in a
non-default admin language ever since, tested before and after a save by
`AcfOptionValuesTest::test_per_language_options_page_says_where_values_are_saved`.

Running the draft spec through its own spec → tests → code cycle would duplicate IDs ACF-38…42
with different meanings and re-implement existing behaviour.

## Decision

Do not merge the draft spec. Treat its still-missing parts as coverage gaps under the implemented
ACF-42 and cover them with tests citing ACF-42 (language-name escaping → `@group security`;
module off → `@group coexistence`; the no-query-on-other-screens part is already ACF-44 in
`acf-option-values.md`). The draft's exact notice wording is not adopted: the shipped wording also
names the default language, which ACF-42's test asserts.

## Consequences

- `spec/acf-options-notice` and `tests/acf-options-notice` branches can be deleted.
- Future parallel spec drafts must check `docs/specs/` for ID collisions before approval
  (gate 5 catches duplicates only once tests cite them).
