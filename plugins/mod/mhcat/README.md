# CAT Quiz (mod_mhcat)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

CAT Quiz is an activity module for computer adaptive testing using a 3-parameter logistic (3PL) IRT model, reporting each result on the Global Scale of English (GSE) with its CEFR level and IELTS and TOEFL iBT equivalents.

## Features

- **Strands and quotas.** An ordered list such as `G:17, V:17, R:17` sets how many questions each strand gets; a deficit rule picks the strand due next, so the strands never differ by more than one question at any point. A blank list keeps one pool and `maxitems`.
- **One question per shared passage.** Questions on the same passage (a `passage:` tag, or the same long quoted span) never appear together in one sitting.
- **Randomesque exposure control.** The next question is drawn at random from the top k by Fisher information (k is the "Randomization pool" setting); questions a candidate answered in an earlier attempt are left out while k fresh ones remain.
- **EAP estimation.** Expected a posteriori on a fixed grid with a wide normal prior (SD 3 logits, 30 GSE points) and the correct 3PL information function.
- **Reporting ceiling and the Pre-A1 sub-levels.** "Highest level reported" (B1, B2, C1 or the full scale) reports everything past it as "Above" that level, with the GSE shown as "76+"; questions more than one level above it are not used. GSE 10 to 21 reads Pre-A1-, Pre-A1 or Pre-A1+.
- **Fixed length with a time limit and a guard.** The server owns the clock; no question is served that the candidate is unlikely to finish in the time left; a scheduled task closes sittings left open past their deadline.
- **Effort-moderated scoring and the effort check.** Answers faster than anyone could read the question are left out of the score when 20 or more others remain; rapid answers, long pauses, very fast sittings, few answers and sittings ended by the clock are flagged for staff only.
- **Attempt statuses.** Every attempt with at least one answer gets a level (`completed`); one with none is `abandoned` and does not count; staff can set an attempt aside (`superseded`) and allow a new sitting.
- **Retakes, labels and progress.** A minimum gap between sittings, entry and exit labels, and a progress page per student and per cohort with change judged against measurement error.
- **Strand check.** An optional staff-only check that marks a strand clearly lower or higher than the overall level predicts; off by default.
- **Response export and parameter upload.** A response CSV keyed by question name for calibration, and a parameter CSV upload that writes a, b, c and calibration status to one activity or to every CAT Quiz using those questions.

### Who sees what

Staff see the GSE with its 95% range, the CEFR level and sub-level, the IELTS and TOEFL iBT equivalents, the effort check and, when on, the strand check. Students see their own CEFR sub-level label only (for example B1+), never a GSE, range or strand detail; the grade item is created hidden.

IELTS and TOEFL iBT are not measured separately: both follow the reported CEFR level. The GSE to CEFR table and the equivalents live in `local_meetinghouse_core\cefr_mapper`; `classes/cefr_mapper.php` here adds the theta to GSE step (GSE = 50 + 10 x theta, held to 10 to 90) and the ceiling.

### Item tags

Each question carries its metadata as tags (`key:value`): `strand:` (else `skill:`, else the question's own category name), `gse:`, `irt_a:`, `irt_b:`, `irt_c:`, `calibration_status:`, `bucket:`, `exposure_group:` and optionally `passage:`. Parameters fall back to `a=`, `b=`, `c=` anchors in the general feedback. The full format is in `docs/item-bank-format.md` in this plugin; validate a bank with `cli/validate_item_bank.php` before importing.

## Score Mapping Reference

A level runs from its lowest GSE score up to the next level's, so 29.6 is still A1+.

| CEFR | CEFR sub-level | GSE | IELTS | TOEFL iBT (1 to 6) | TOEFL iBT (0 to 120) |
|------|----------------|-----|-------|--------------------|----------------------|
| Pre-A1 | Pre-A1- | 10 to 13 | Below the IELTS concordance range | < 1.0 (below test range) | Below test range |
| Pre-A1 | Pre-A1 | 14 to 17 | Below the IELTS concordance range | < 1.0 (below test range) | Below test range |
| Pre-A1 | Pre-A1+ | 18 to 21 | Below the IELTS concordance range | < 1.0 (below test range) | Below test range |
| A1 | A1- | 22 to 25 | Below the IELTS concordance range | 1.0 - 1.5 | 0 - 23 |
| A1 | A1 | 26 to 27 | Below the IELTS concordance range | 1.0 - 1.5 | 0 - 23 |
| A1 | A1+ | 28 to 29 | Below the IELTS concordance range | 1.0 - 1.5 | 0 - 23 |
| A2 | A2- | 30 to 32 | Below the IELTS concordance range | 2.0 - 2.5 | 24 - 43 |
| A2 | A2 | 33 to 35 | Below the IELTS concordance range | 2.0 - 2.5 | 24 - 43 |
| A2 | A2+ | 36 to 42 | Below the IELTS concordance range | 2.0 - 2.5 | 24 - 43 |
| B1 | B1- | 43 to 46 | 4.0 - 5.0 | 3.0 - 3.5 | 44 - 71 |
| B1 | B1 | 47 to 50 | 4.0 - 5.0 | 3.0 - 3.5 | 44 - 71 |
| B1 | B1+ | 51 to 58 | 4.0 - 5.0 | 3.0 - 3.5 | 44 - 71 |
| B2 | B2- | 59 to 62 | 5.5 - 6.5 | 4.0 - 4.5 | 72 - 94 |
| B2 | B2 | 63 to 66 | 5.5 - 6.5 | 4.0 - 4.5 | 72 - 94 |
| B2 | B2+ | 67 to 75 | 5.5 - 6.5 | 4.0 - 4.5 | 72 - 94 |
| C1 | C1 | 76 to 84 | 7.0 - 8.0 | 5.0 - 5.5 | 95 - 113 |
| C2 | C2 | 85 to 90 | 8.5 - 9.0 | 6.0 | 114 - 120 |
| Above B2 (ceiling B2) | Above B2 | 76 and up, shown as 76+ | 7.0 or higher | 5.0 or higher | 95 or higher |

With a ceiling the "Above" row replaces every row past the ceiling's band; its equivalents are the lower ends of the next band's published ranges.

Sources:
- GSE and CEFR: Pearson, *Developing Global Scale of English Learning Objectives aligned to the Common European Framework* (2016), Table 2. Pearson labels GSE 10 to 21 "Below A1".
- Pre-A1 sub-levels: Pearson leaves GSE 10 to 21 undivided; the cuts at 14 and 18 are NELT's own, placed at Pearson's first reading objectives in context (GSE 14: menus, plural forms) and in sentences (GSE 18).
- Sub-levels: the plus cut points for A2, B1 and B2 (36, 51, 67) are Pearson's. Pearson publishes no minus levels and no A1+, so the minus and middle splits follow the NELTCAT placement bank's lo and hi buckets inside each Pearson band, and A1 and A1+ divide NELTCAT's A1hi bucket (26 to 29). IELTS and TOEFL figures are published per CEFR level, so every sub-level of a level shares them.
- IELTS: the IELTS partners' *IELTS and the CEFR* comparison (ielts.org). No IELTS band is mapped below B1, and nothing finer than the CEFR level is published.
- TOEFL iBT: ETS, *TOEFL iBT Score Scale Update* (January 2026). ETS validates the test at B1 to C1; the A1 and A2 ranges are published but the test measures poorly there.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Check your item bank with `cli/validate_item_bank.php` (optional, and the only command line step), import it into a question bank as Moodle XML with the category from the file, then add a CAT Quiz activity that points at its top category with subcategories included. The plugin ships no test questions; `samples/smoke-test-bank.xml` is a ten-item sample for checking that the activity works.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
