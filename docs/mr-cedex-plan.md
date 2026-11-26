# M&R codes aligned with IICL / CEDEX

Design record for replacing the yard's own M&R codes (location, component,
damage, repair) with the IICL Equipment Code Standards, ISO/CEDEX 9897.
Started 25 Nov 2026.

## Why

Surveys, estimates and rules used codes the yard made up (`DEN` dent, `RPL`
replace, `PNL` panel). Shipping lines and lessors work in CEDEX codes (`DT`,
`RP`, `PAA`), so every estimate had to be translated, and the yard's lists
were far coarser than the standard (12 components against IICL's 91 for dry
boxes and 396 for reefers).

## The standard (as published by IICL)

Source: https://www.iicl.org/technical-documents/iso-cedex-codes-css-ecs/

| | Dry van / open top / palletwide (14 Nov 2025) | Reefer box & machinery (4 Jun 2026) |
| --- | --- | --- |
| Components (3 letters) | 91 | 171 box + 225 machinery |
| Damage (2 letters) | 33 | 36 |
| Repair (2 letters) | 30 | 42 |
| Allowed component → damage → repair | 2,051 distinct | 1,780 box + 2,519 machinery |

- Codes form one namespace across the files; wording differs slightly, and
  one code means something else: `PAA` is "Panel assembly" on a dry box,
  "Subfloor" on a reefer. Wording is kept per equipment family.
- **Location codes are not in ECS.** IICL leaves depots on the ISO/CEDEX 9897
  four-character location (IICL "Overview of ISO Location Codes", 5 Apr 2026):
  1. face: `R` right, `L` left, `T` roof, `B` floor, `F` front, `D` door,
     `U` understructure, `X` whole, `I` interior, `E` exterior;
  2. row: sides and ends `H` high, `T` top half, `B` bottom half, `G` ground,
     `X` all; roof / floor / understructure `R` right half, `L` left half,
     `X` both;
  3. and 4. section, counted from the door end: 1–5 on a 20', 1–9 and 0 (=10)
     on a 40'. A range (`RB23`) or one section plus `N` (`RT2N`); `XX` = full
     length. Examples: `DH2N`, `TX9N`, `BL0N`, `UR8N`, `IXXX`.
- **Material and responsibility codes are not in ECS**, and no authoritative
  public list was found. They stay as they are.
- The reefer file changes often (Oct 2025, Feb, Apr and Jun 2026; three codes
  deleted in April), so the import must be repeatable.

## Decisions (25 Nov 2026)

| # | Question | Decision |
| --- | --- | --- |
| 1 | Keep or replace the old rules (assessment rules, tariff rules, charge and category mappings)? | Clear them and define them again on the new codes. The old ones are exported first (tariff rules carry prices). |
| 2 | Yard codes with no IICL equivalent (`WOR`, `INS`, `PLG`, `OTH`, `INO`)? | Retire. Old codes are removed and the masters redefined. Records that use an old code are moved to the approved new code first, so nothing is blanked. |
| 3 | A combination outside IICL's table? | Warn, never refuse. |
| 4 | Material and responsibility? | Unchanged for now. |
| 5 | Reefer? | Reefer codes in this change; reefer machinery rules and rates follow as data entry by the M&R team. |
| – | Equipment types | Not touched. The pickers will only read a box's equipment type to choose dry or reefer codes. |
| 6 | Location master (25 Nov) | The ten ISO 9897 faces: `L` left side, `R` right side, `F` front, `D` door, `T` roof, `B` floor, `U` underside, `I` interior, `E` exterior, `X` whole container. The yard proposed eight; `B` (floor, distinct from `U` understructure in CEDEX) and `X` were added. A face alone is written `DXXX` in the CEDEX string until Phase 3. |
| 7 | Existing M&R records (25 Nov) | All surveys, estimates and work orders on live are test data: delete them (`mr:purge-transactions`). No mapping of old records; the mapping spreadsheet is no longer needed. Old component, damage, repair and location codes are deleted outright. |
| 8 | Seeders (25 Nov) | New seeders on the new data: codes from the IICL files; assessment rules generated from IICL's dry-van combinations; charge, category and tariff rules re-written on IICL codes. |
| 9 | Four-character location (26 Nov) | Keep `location_code_id` (the face) and add `location_cedex` (e.g. `RB23`) beside it; the face is filled from its first letter, so face-based rules, tariffs and reports keep working. |
| 10 | Code family (26 Nov) | Chosen in code from the box's equipment type (reefer → RB + RM, open top → OT, else DV). The Equipment Types master is not changed. |
| 11 | Reefer machinery pricing (26 Nov) | **Fixed price per repair, for now** (not labour hours × rate + parts). The yard will review it; **raise it again when planning next developments**. |
| 12 | Material and responsibility source (26 Nov) | Preferred: the shipping lines' M&R EDI specs (WESTIM / DESTIM). None in hand, so **for now the yard's own list, tidied** (materials that are materials). Switch when a line's spec is obtained; **raise it again when planning next developments**. Responsibility may later drive billing (user / renter vs owner / line). |

## Phases

| Phase | What | State |
| --- | --- | --- |
| 1 | IICL codes imported beside the old ones, **inactive**: `mr_codes.is_iicl` / `iicl_revision`, `mr_code_families` (applies to DV / OT / PW / RB / RM, wording per family), `mr_code_combinations`. Data files in `database/data/iicl`, `mr-codes:iicl-extract` (xlsx → JSON) and `mr-codes:import-iicl` (report; `--fix`). Masters screen: IICL badge, applies-to, filters; an IICL code cannot be recoded or deleted. Migration 000324. | **built 25 Nov** |
| 2 | Switch over. `mr:purge-transactions` (report; `--fix`) deletes every survey, estimate, work order and draft repair invoice with their documents, photos, approvals and portal links; refuses over an issued or posted repair invoice. `mr-codes:align-cedex` (report; `--fix`) refuses while a record still uses an old code, then clears the four rule tables, deletes the old codes, creates the ten faces, re-imports (IICL `FLB` now goes in) and switches every IICL code on. The rules come back from the rewritten seeders. `containers:reconcile-mr-status` afterwards. | **built 25 Nov** |
| 3 | Four-character location stored on survey damages and estimate, work-order and invoice lines; picker face → row → section from/to, sections set by box length; typing `RB23` works. | **built 26 Nov**: `location_cedex` (migration 000328) beside the face; `App\Support\CedexLocation` (rules, plain description) and the same rules in `surveys/_location_js`; `HasCedexLocation` on the four models (falls back to the face as `DXXX`); a rule pulled into a survey row gives its face as `DXXX`. `damages.location` (old enum, silently `floor`) made nullable. |
| 4 | Pickers search by CEDEX code or name on the server, filtered by the box's equipment family; component narrows damage, damage narrows repair; warning outside the IICL combinations; quick entry `RB23 PAA DT GS`. Survey, estimate, rules, tariff and mapping screens. | **Survey screens built 26 Nov**: `App\Services\MrCodes\MrCodeCatalog` (families from the equipment type: RF/RH → RB+RM, OT → DV+OT (IICL's open-top list holds only the 12 open-top parts), GP/HC → DV, FR/TK → all; search; narrowing into *Allowed by IICL* / *Other codes*; `outside()`; `parse()`), `MrCodePickerController` (`surveys/codes/search`, `/check`, `/quick`), `surveys/_codes_js`; row note and a warning after save. **Pull From Rules** shows only the rules IICL lists for the box's family (a switch adds the rest, marked *Not IICL for this box*); words are matched one by one (`PAA DT`); names in the family wording; component and damage filters are the same family pickers. All 1,749 seeded rules are dry-van combinations; 1,108 also fit a reefer box, 9 reefer machinery; reefer rules followed in Phase 6. Estimates take their codes from the survey (no pickers). **4b, still to do:** the same pickers on the assessment-rule, tariff and mapping masters. |
| 5 | Seeders rebuilt on IICL data, tests, docs. | **built 25 Nov** (with Phase 2) |
| 6 | Reefer assessment rules generated from IICL's RB / RM combinations, as for dry van (report; `--fix`). | **built 26 Nov**: `App\Services\MrCodes\AssessmentRuleGenerator` (one rule per combination not yet ruled, DV → RB → RM; faces, severity by repair, reefer wording), used by `DamageAssessmentRuleSeeder` (destructive, 4,929 rules) and by `mr-rules:add-iicl` (additive, for live: RB 672 + RM 2,508). Machinery rules on face F. |
| 7 | Tariff Excel import: one row per component + damage + repair with unit, slab quantities and a fixed price; template pre-filled with the reefer combinations; report, then `--fix`. | |
| 8 | Material and responsibility: the yard's own list tidied (decision 12). | |

Order agreed 26 Nov: 3 → 4 → 6 → 7 → 8.

## The mapping

*Superseded on 25 Nov by decision 7: the old records are deleted, not
mapped. Kept as the record of how the old codes compared with IICL.*

`E:\CYMS DEPLOYMENTS\2026-11-25_M&R CEDEX - mapping for review\MR-CEDEX-mapping-review.xlsx`
(built from the live-database copy): every old code with a proposed CEDEX code,
confidence (exact / close / review), and how many records of each kind use it;
the old location areas with a proposed four-character code; the four rule
tables as they stand, each row with the proposed new codes beside the old.

Nine old codes need a decision: components `SIL`, `PLG`; damage `WOR`, `STN`,
`WTR`, `INO`, `OTH`; repair `CLN`, `INS`.

On live the old codes are used by 13 survey damages, 21 estimate lines and 3
work-order lines (no repair invoice lines), and by 112 assessment rules, 47
tariff rules, 61 charge mappings and 38 category mappings.

## The seeded rules (Phase 2)

| Seeder | What it now holds |
| --- | --- |
| `MrCodeSeeder` | Ten location faces (flagged standard, revision 5 Apr 2026); the IICL codes from `database/data/iicl`, active, with families and combinations; material and responsibility unchanged. |
| `DamageAssessmentRuleSeeder` | One rule per IICL dry-van combination (1,749). Location only where the component lives on one face (floor boards `B`, door parts `D`, understructure `U`, markings `E`...). Severity from the repair: cleaning, cosmetic, adjustment, inspection and test minor; repair in place moderate; replace / section / recondition / rebuild severe. Since Phase 6 also reefer box and machinery (4,929 in all; machinery on F; `AssessmentRuleGenerator`). Open-top and palletwide rules are not generated. |
| `RepairCategoryMappingSeeder` | Every IICL dry-van component grouped into Structural, Doors, Floor, Roof, Mechanical or Painting (markings), with the clean / paint overrides and global fallbacks. |
| `MrCodeChargeMappingSeeder` | Repair-only fallbacks for every IICL repair, and component + repair rules for floor, door, wall, roof, corner and understructure work. |
| `MrTariffSeeder` | The same headers and prices, the rows moved to valid IICL combinations (e.g. panel `PAA` cracked `CK` section `SN`); the yard's old door-leaf, hinge-refit and floor-plug rows had no IICL equivalent and were dropped. |

## Notes for later phases

- Every module stores codes by id (`*_code_id` → `mr_codes`), with
  `nullOnDelete`. Deleting a code blanks the field on old records, which is
  why Phase 2 moves records before deleting.
- `Damage::buildCedexCode()` stores a text snapshot (`cedex_code`) on surveys,
  estimate lines, work-order and invoice lines. Phase 2 rebuilds it for open
  records only; billed records keep theirs.
- `RepairCategoryMappingSeeder` and `DamageAssessmentRuleSeeder` wipe their
  tables; `MrCodeSeeder`, `MrCodeChargeMappingSeeder`, `MrTariffSeeder` look
  codes up by text. All five are rewritten in Phase 5; live uses commands.
