# Item Bank Format

NELT Meetinghouse does not ship with a pre-built question bank. Customers import their own banks into Moodle's standard question bank, following the conventions below, so that `mod_mhcat` can read each item's strand, level and IRT parameters.

## Delivery format

Moodle XML (Moodle's native question export and import format), imported with "Get category from file" on. The CAT engine reads Moodle's question bank tables; it keeps no separate copy of the questions.

Only multiple-choice questions with a single correct answer enter the adaptive pool. Other types, and hidden or draft versions, are counted as skipped in the import summary on the items page.

## Tags: the machine-readable carrier

Each question carries its metadata as tags of the form `key:value` (or `key=value`). Keys are matched without regard to case; values keep their case. Tags come first because a calibration refit rewrites them and they do not pass through HTML.

| Tag | Example | Used for |
|---|---|---|
| `strand:X` | `strand:R` | The strand the quotas balance. Stored upper case, at most 20 of letters, digits, `_` and `-`. |
| `gse:N` | `gse:43` | The item's level on the Global Scale of English (10 to 90). Decides the pool limit under a reporting ceiling and is the fallback for b. |
| `irt_a:N`, `irt_b:N`, `irt_c:N` | `irt_b:-0.7` | The 3PL parameters. |
| `calibration_status:X` | `calibration_status:author_seed` | An item counts as calibrated only when the value ends in `_calibrated`. |
| `bucket:X` | `bucket:B1lo` | Display and the calibration export. |
| `exposure_group:X` | `exposure_group:core` | Recorded; no rule reads it yet. |
| `passage:X` | `passage:market-notice` | Optional. Questions sharing a passage key never appear together in one sitting. |

Fallbacks, in order:

- Strand: `strand:`, else `skill:`, else the name of the question's own category (so an untagged bank in folders `.../Reading`, `.../Grammar` still balances).
- Parameters: the tags; else the `a=`, `b=`, `c=` anchors in the general feedback; else b = (GSE minus 50) / 10 when a GSE is known, a = 1.0, and c = 1 / number of answers.
- Passage: `passage:`; else a fingerprint of the longest span between double quotes (straight or curly) that has 12 or more words.

When tags and feedback both carry a parameter and differ by more than 0.001, the tags win and the items page lists the item as a disagreement.

**Tag storage.** Moodle cleans tags on import: it strips `<`, `>` and backticks and lowercases the stored name (the raw name keeps its case). So a tag such as `pearson_cefr:<A1` arrives as `pearson_cefr:A1`. The engine never reads the CEFR level from a tag; it takes it from the GSE.

## General feedback

Feedback is a human-readable fallback for the parameters, read with the anchors `b=`, `a=` and `c=`:

```
IRT (3PL seed): a=1.0, b=-0.7, c=0.25 | GSE 43
```

Only well formed HTML tags are removed before the anchors are read. Write a bare `<` as `&lt;` in rationale text all the same: the validator reports any bare `<` in an HTML field, because Moodle's own `strip_tags()` elsewhere would swallow the text after it.

## Levels

The CEFR level and sub-level come from the GSE through the shared table in `local_meetinghouse_core\cefr_mapper`:

```
Pre-A1-, Pre-A1, Pre-A1+,
A1-, A1, A1+,
A2-, A2, A2+,
B1-, B1, B1+,
B2-, B2, B2+,
C1, C2
```

An activity with a reporting ceiling (B1, B2 or C1) reports everything past it as "Above" that level, for example "Above B2" from GSE 76, and uses no item above the top of the next band (GSE 84 for a B2 ceiling). Items above that limit stay imported and are marked on the items page.

## Strands and quotas

An activity's "Strand quotas" setting (for example `G:17, V:17, R:17`) names the strands it uses and how many questions each gets. Every strand code in the quotas must match the `strand:` tags (or the fallback) of enough usable items; the form refuses a code with fewer usable items than its quota. Reading items are part of the adaptive pool like any other strand; a strand left out of the quotas is not used. A blank setting keeps one pool with no balancing.

## Validator

`cli/validate_item_bank.php` checks a Moodle XML file for:

- Well-formedness, and no literal `<n>` tags (a common copy-paste corruption of `<name>`)
- A parameter carrier on every item: `irt_b:` tags or a `b=` anchor in the general feedback
- `b` within -5.0 to +4.0 and `a` within 0.1 to 3.0
- A strand carrier (`strand:` or `skill:`) and a level carrier (`gse:`, or `cefr:` when no GSE is given)
- GSE values within 10 to 90; CEFR tag values, when present, drawn from the sub-level list above
- Disagreements between tag and feedback parameters
- A bare `<` in an HTML field (question text, answers, feedback)
- Answer position balance for multiple-choice items

It also reports the count per strand and the shared-passage groups.

```bash
php mod/mhcat/cli/validate_item_bank.php path/to/bank.xml
php mod/mhcat/cli/validate_item_bank.php path/to/bank.xml --json
```

Exit code 0 when there are no errors, 1 when there are, 2 on an invocation problem.

## Smoke-test bank

`samples/smoke-test-bank.xml` holds ten made-up items between GSE 22 and 64, used only to check the pipeline end to end on a fresh install: import, parameter parsing, a sitting, estimation and the reported level. Run it on an activity with blank quotas and the full scale. It is not for real placement.

## Theta to GSE

The engine reports GSE = 50 + 10 x theta, held to 10 to 90, through `mod_mhcat\cefr_mapper::theta_to_gse()`. Seeds written as b = (GSE minus 50) / 10 put an item's difficulty on the same scale as its GSE tag.

## Authoring guidance

For writing items at each level (format, distractors, text characteristics, common pitfalls), use the EFL item-writing guide kept with the authoring toolkit. NELT Meetinghouse does not author content; it stores, delivers and scores it.
