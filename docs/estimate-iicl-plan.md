# Repair estimate: redesign on the IICL model

Proposal of 30 Nov 2026, **agreed the same day** (section 7). **Built: R0**
(section 8), the **survey sizes** (section 9) and the **tariff and pricing**
(sections 12 and 13) of R1, **R2** (section 14), and **R3's documents**
(section 15), and **the rest of R3 with the responsibility list** (section
17), and **R4** (section 18). R5 is not: it needs an EDI partner. The yard's
own materials still need checking.
**Nothing is deployed until the survey and estimate changes are complete**: one
release (decision 9). Section 2 describes the module before R0. It replaces
the 28 Nov review (phases E1-E5), which patched the existing estimate and had
errors, listed in section 6.

## 1. Recommendation

**Redesign the core of the estimate: lines, pricing, versions and approval.
Keep the modules around it and adapt them.**

| Option | Verdict |
| --- | --- |
| A. Patch the estimate (old E1-E5) | No. It adds IICL fields to a price model and an approval flow that are themselves wrong (section 2) |
| **B. Redesign the core, adapt the rest** | **Recommended** |
| C. Rewrite all of M&R | No. Survey codes, location, work orders, QC, tax and GL posting work |

**Why now:** the copy of Abans taken on 26 Nov 2026 (data to 14:09) holds **no**
surveys, estimates, work orders or repair invoices, and no tariff rules. There
is nothing to convert, and the rates have still to be entered. Check live again
before starting: it may have been used since.

## 2. What is wrong today

### Proven on the testing database (throwaway test, rolled back, deleted)

| # | What happens |
| --- | --- |
| 1 | The customer rejects one line and approves the other: the status stays `under_review`, and work orders need `approved`. If the customer then presses *Approve*, the estimate becomes `approved` while the line stays `rejected`. **The rejected line goes on the work order and the repair invoice.** |
| 2 | **Approved at 300.00, invoiced at 100.00.** The estimate totals `qty x unit_price`; the invoice adds up labour + material + ancillary. The save accepts both figures from the browser and never compares them. |
| 3 | A rejected estimate can be approved internally: its lines stay `pending` and no approval is logged. An approved estimate with an open work order can be rejected. |
| 4 | Editing after a line was approved deletes and recreates the lines. The approved line is gone, and its approval record no longer points to any line. |
| 5 | EUR fails at save (`Data truncated for column 'currency'`). GBP and AUD are also offered but missing from the column. |
| 6 | Saving a **draft** sets the survey to `estimate_sent`. Two estimates can be made for one survey, and an estimate can name a different box from its survey. |

### Read in the code (not run)

- Nothing after approval reads `approval_status`: not work orders, the repair
  invoice, periodic repair billing or `CycleBilling`.
- A resend adds 1 to `version_no` and resets every line to pending. The version
  the customer saw is not kept. `parent_estimate_id` is never set to a parent.
- *Amended* records no amount. `is_override` and its reason are never written.
- On the screen, changing the quantity of a line that has a breakdown changes
  the unit price so that the total stays the same. Typing a unit price leaves
  the breakdown alone, which is how problem 2 can arise in normal use.
- Tariff choice ignores the damage code, the box size (`applicable_sizes`),
  `valid_from` and the estimate date (it uses today). Slab items are tried
  before rules, so a general slab beats an exact rule.
- A rule's minimum / maximum applies per unit, then is multiplied by quantity.
- Slab labour uses a customer rate (`mr_tariff_customer_rates`) that no screen
  or seeder writes. Without one, labour is priced at 0.

### Pricing data

- Demo (rebuilt 27 Nov): none of the 88 slab items has an IICL component, and
  all 41 rules are priced per piece. 42 of the 95 damages are in feet.
  **42 of the 106 estimate lines are priced at 0**, so the demo's M&R amounts
  are not realistic.
- Abans copy (26 Nov): 88 slab items, no rules, no customer labour rates.

## 3. What the standard says

**Source read:** IICL TB 002, *Preferred EDIS for the Container Industry*,
**February 2003**, reproduced in Florens' *Procedure to Transmit EDI*
(https://www.florens.com/data/Procedure_to_Transmit_EDI.pdf). Florens is a
container lessor; its own required fields come first in the document.

**The 12 May 2022 revision was read on 1 Dec 2026: the lists below have not
changed** (section 16).

**Limits.** ISO 9897
itself (Annexes E to H) and the IICL inspection guides were not read either.
Some field positions in the extracted file layout are visibly misaligned:
check those against a clean copy. Component, damage and repair codes keep
coming from the current IICL ECS files. TB 002's 2003 lists of those are older,
so do not import them.

**A line** (WESTIMDT, TB 002 section 4.3) has: line number, repair, repeats,
damage, component, location, length, width, unit, hours, material cost, party
responsible and labour rate. The full file also has component material, height
and work scale.

- There is **no unit price and no ancillary amount**. Hours and material cost
  are described as "for line item", read here as the whole line. Confirm that
  with the first EDI partner when repeats is above 1.
- **Repeats** is the number of damages of the same type, size and cost in the
  same location area. It is separate from the size.
- The size units are CMT, FOT, INH, MTR and MMT. **There is no area unit**: an
  area is length x width.
- The EDIFACT material cost may instead hold a **"repair flat rate per damage
  line"**. This fits the decision to price reefer machinery per repair.
- Material is the **component's** material, not a spare part.

**Totals** are kept **per responsible party**: labour (hours x rate), material,
handling, tax and total, then a grand total.

**Header** fields include estimate number, revision, estimate date and original
date, ISO equipment code, build date, CSC, condition, owner, lessee, depot,
currency, labour rate, DPP amount, and work authorisation (number, amount,
party, date). IICL's preferred minimum set is shorter, and authorisation is
used only once the estimate is approved.

| Responsibility (TB 002 section 5.3) | |
| --- | --- |
| `O` Owner / lessor | `U` User / lessee |
| `D` Depot | `I` DPP / insurance |
| `T` Third party | `J` Joint survey allocation assigned |
| `R` Lessee refused | `S` Central billing |

**Material (section 5.5):** AU aluminium, AP aluminium pre-painted, PM plymetal,
PP plywood, RU rubber, SU steel, ST carbon steel, SK corten, SG galvanised,
WU wood, LH hard laminated plank, WH hard plank, LS soft laminated plank,
WS soft plank.

**Messages:** TB 002 defines WESTIM in EDIFACT and as a pair of fixed-width text
files (WESTIM header, WESTIMDT lines). DESTIM is the separate UN/EDIFACT
*damage and repair estimate* message. Each partner chooses a format and tests
it first (Florens accepts EDIFACT or the text files).

## 4. Proposed design

1. **One line is one IICL repair**: location, component, damage, repair,
   component material (optional), repeats, size of one (ft, in or sq ft), hours,
   material cost, responsible party.
   `line total = hours x the line's labour rate + material cost`. No typed unit price, no
   ancillary. `repair_type` is no longer entered; a category still groups the
   work, worked out from component and repair code.
2. **A labour rate on each line** (decision 12), copied from the tariff on the
   estimate date. A missing rate or price blocks sending until
   it is entered, or deliberately set to 0 with a reason.
3. **The server sets every price** in one pricing service. An estimator's
   change to hours or material is an override with a reason. Totals, PDF,
   portal and invoice all read the same stored amounts.
4. **One tariff model**: a header (customer, validity, currency, labour rate)
   and entries by component + repair, narrowed where needed by damage, box
   family and size. Each entry has size steps giving hours and material cost,
   or a flat price per repair. The most specific entry wins, and the line
   records which one priced it. This replaces both rules and slab items.
5. **Versions.** A draft can be edited. Sending freezes that version. Any later
   change is a new version with a reason, and all earlier versions stay
   readable. Each decision belongs to one version.
6. **Approval by line and party.** Each line is approved or rejected; a request
   for a change leads to a new version. Authorisation number, amount, party and
   date are recorded. **Only approved lines go to work orders and invoices**,
   so part approval works.
7. **Each party maps to a customer to bill**, proposed from the job and custody
   (architecture Rules 1 and 8) and confirmed on the estimate. A responsibility
   code alone never decides who is billed. Depot (`D`) lines are proposed as
   the yard's own cost, not invoiced.
8. **One lifecycle service** makes every status change, as
   `JobLifecycleService` does for jobs. It also sets the survey's status and
   releases a box held only by a rejected estimate or a deleted survey.
9. **Local tax stays**: SSCL and VAT per line, totalled per party, with the
   existing tax codes and GL posting.
10. **Washing** becomes coded lines on `MCO` (cargo container), e.g. `DY` / `WW`,
    which IICL allows on dry vans and reefer boxes. Location `IXXX` is proposed
    for interior washing and `EXXX` for exterior. Washing tariffs still set the
    flat price.

### Survey changes this needs

- **Size.** Today one quantity holds either pieces or length, so "2 dents of
  3 ft" cannot be recorded. Record how many, plus the size of one in feet,
  inches or square feet. No length or width is entered (decision 3, section 7),
  so the 25 Nov decision "measured, not dimensioned" still holds.
- **Responsibility and material** move to the IICL lists, once the 2022
  revision has been checked. The seven yard responsibility codes need an
  agreed mapping (Cargo Damage, N/A and Unknown have no direct match). The
  spare-part "materials" (hinge, locking rod...) have no IICL material code.

### Keep, adapt, replace

| Keep | Adapt | Replace |
| --- | --- | --- |
| IICL codes, families, combinations; location; code pickers; assessment rules | Survey size, responsibility, material | Estimate line and price model |
| Customer links (tokens), e-mail, approver evidence | Portal decisions; PDF, view and e-mail as one coded layout | Create and edit screens (1,601 and 1,490 lines), as one shared screen |
| Work order steps and QC | Work orders: approved lines only | Tariff rules and slab items, as one tariff |
| Tax codes, numbering, GL posting | Both repair billing routes: approved lines, stored amounts, per party | Resend in place, as frozen versions |

Keep the `estimates` and `estimate_line_items` tables. Add versions beside them
(17 files under `app/` refer to the lines), so existing links still work.

## 5. Phases

| Phase | What |
| --- | --- |
| **R0 Safeguards, now** | Fixes to today's module, needed whatever is decided: rejected lines never reach a work order or either billing route, and part approval can proceed; saving refuses a price that disagrees with its breakdown; status checks on approve and reject; no edit that destroys a decision; a draft no longer marks the survey as sent; the estimate's box must match its survey; currency column. Each with a test |
| **R1 Foundation** | Read the 2022 bulletin; responsibility and material lists; survey size; the tariff model and pricing service, tested on worked examples agreed with the yard. **Then** the tariff Excel import (CEDEX plan Phase 7), built for this model |
| **R2 Estimate** | Versions, lines, lifecycle service, the single screen |
| **R3 Approval and documents** | Portal decisions by line and party, authorisation, coded PDF / view / e-mail |
| **R4 Work orders and invoices** | Approved lines only; invoices per party; periodic billing; job P&L checks |
| **R5 Exchange** | WESTIM / WESTIMDT files, or WESTIM in EDIFACT, tested with the first partner |

**Cut-over:** R0 to R4 go live in one release (decision 9), so live never runs
half of each. Until then live keeps the module it has, **without R0**. If real estimates
exist by then, they finish in the old flow and stay readable. The demo is
rebuilt after R4 (`demo:build` updated).

**Do not enter M&R rates on live in today's rule / slab format** unless
estimates are needed before R4: they would have to be entered again.

## 6. Corrections to the 28 Nov review

| It said | Correct |
| --- | --- |
| Responsibility and material lists can only come from a line's EDI spec (also decision 12 of `mr-cedex-plan.md`) | IICL publishes both. A line's spec is still needed for its own EDI variations |
| WESTIM / DESTIM are the estimate and its approval | Both are estimate messages. TB 002's WESTIM also exists as text files |
| Quantity and unit are "aligned" | They are not: repeats and size are separate, and there is no area unit |
| Hours, material and **ancillary** are "aligned" | An IICL line has no ancillary; handling is a total per party |
| Inspection criteria (IICL-6, UCIRC) are a standard header field | They are not in the WESTIM layout read. They can be an optional yard field |
| Slab items use the customer's labour rate, or 0 | The code reads that rate, but nothing writes it, so slab labour is 0 unless rates are put straight into the database |
| Per-line portal approval was listed with no gap | It is recorded, but nothing afterwards uses it (problem 1) |

## 7. Decisions (30 Nov 2026)

| # | Question | Decision |
| --- | --- | --- |
| 1 | Redesign (B) or patch (A)? | **B, redesign the core** |
| 2 | Do R0 now? | **Yes** (built 30 Nov, section 8) |
| 3 | Survey size | **Square feet entered as one figure; no length or width.** The number of damages stays separate from the size (see below) |
| 4 | Responsibility and material codes | **IICL's lists**, confirmed in the 2022 revision on 1 Dec (section 16). **Cargo Damage, N/A and Unknown are kept for now** as the yard's own choices |
| 5 | Who is billed? | **`O` and `U` proposed from the job; `I`, `T`, `J`, `R`, `S` chosen by hand; `D` is the yard's own cost** |
| 6 | Invoices | **One per billed party** |
| 7 | Reefer machinery | **Fixed price per repair**, as a flat-price tariff entry. Confirmed again on 1 Dec, for now. It can be changed on an estimate line, with a reason |
| 8 | Minimum charge | **Replaced by decision 14**: none for now. If minimums return, they apply per line, not per unit |
| 9 | Release | **One release** for the whole survey and estimate update, R0 included |
| 10 | Length and width | **Optional per survey**: "Dimensions required?", default No (M&R Settings). Yes asks for them on square-feet damages only. Extends decision 3 (section 9) |
| 11 | Which tariff | **The existing general M&R tariff.** Customer tariffs only if needed later |
| 12 | Labour | **Each line has its own hours and rate**, so an estimate can have several rates. Replaces "one labour rate per estimate" (section 4, item 2). Where the tariff keeps the rates is still open (section 10) |
| 13 | Size between two steps, and repeats | **The lower step plus the extra**: with 3 ft and 6 ft steps, 4 ft is 3 ft plus one extra foot. **Each damage is priced on its own**: two 3 ft dents are 3 ft priced twice (pieces: see section 10). To be refined with real examples |
| 14 | Minimum and maximum charges | **Ignored for now** |
| 15 | Tariff structure and rates | **Redefined from the yard's workbook**, replacing the seeded sample rates in the demo and the Abans copy (section 12) |
| 16 | What the workbook does not say | **Default rates the yard can change**, until it sends real samples. **M&R tariffs are in USD** (section 13) |

### Size without length x width (decision 3)

A damage records **how many** (repeats, default 1) and **the size of one**:
feet, inches or square feet, or no size for a part counted in pieces. "2 dents
of 3 ft" is 2 x 3 ft; "2 patches of 4 sq ft" is 2 x 4 sq ft. Tariffs price in
the same units, so nothing in the yard needs a length or a width.

Only the R5 files do, because IICL has no area unit. A survey with dimensions
(section 9) sends its real length and width. On any other, an area can go out
as **length = the square feet, width = 1 ft** (`FOT`): 4 sq ft becomes 4 x 1.
The area stays exact, but the shape is not the real one, so **agree this with
each partner while testing**. A partner that validates real dimensions would
need them entered for its estimates only.

## 8. R0 as built (30 Nov 2026)

Migration 000330, `App\Services\EstimateApprovalService`, and
`EstimateSafeguardsTest` (21 tests).

| Problem (section 2) | Now |
| --- | --- |
| 1 Rejected lines repaired and billed; part approval stuck | Work orders and both billing routes read `EstimateLineItem::clearedForRepair()` (approved lines only). When the last line is decided, the status follows from the lines: approved, partially approved, returned or rejected. A partially approved estimate can have work orders and invoices |
| 2 Invoice differs from the approved amount | Saving refuses a line whose quantity x unit price disagrees with its breakdown (unit-price rounding allowed). Invoices bill `billableAmount()`, the approved line amount. On both screens a breakdown makes the unit price read-only |
| 3 No status checks | Portal and staff use one service. Only a sent or under-review estimate can be decided, each line once, and not once it has a work order or invoice. Staff decisions are logged per line |
| 4 Edits lose decisions | No edit or delete while the customer is deciding or after approval. An estimate that holds decisions cannot be deleted. Each decision keeps a copy of its line (`line_snapshot`). Sending again mid-review keeps the decisions; after a return or rejection it starts a new round. Editing saves all or nothing |
| 5 EUR, GBP and AUD fail | `estimates.currency` is `CHAR(3)` |
| 6 Draft marks the survey; wrong box | The survey is marked when the estimate is sent. The estimate's box must be its survey's |

**Added because part approval now works:** the refused lines go on a second
estimate of the same survey, so a damage or wash already approved on another
estimate is left out of the import and refused at save.

**Older data:** on an estimate already `approved`, lines still `pending` count
as approved, because staff approval did not record lines before. Rejected lines
already on a work order or invoice are not changed.

**Not in R0** (the first three were done in R1 and R2; section 14):

- A *sent* estimate can still be edited before the customer decides, and
  earlier versions are still not kept.
- Pricing itself: the tariff match, missing rates, and minimum charges, which
  still apply per unit.
- A box can still be stuck `in_repair` after a rejected estimate or a deleted
  survey.
- *Amended* still records no amount.

## 9. Survey sizes and dimensions as built (R1, 30 Nov 2026)

Migration 000331, `App\Support\DamageSize` (the only place sizes are checked
and worked out), `DamageSizeTest`, `SurveyDimensionsTest`,
`SurveyDamageSizesMigrationTest`, and Playwright `survey-sizes.spec.js`.

- **Damages** record `repeats` (how many) and `size` (of one; none for pieces).
  `quantity` is kept as the total. It is what the estimate import prices, so
  prices did not change. Existing damages keep their totals.
- **"Dimensions required?"** is saved per survey
  (`surveys.dimensions_required`). New surveys start from
  `company_settings.mr_dimensions_required` (M&R Settings, default No).
- **Yes** affects square feet only: length and width in feet (up to 60 each)
  are required, and the save works out the area, whatever was sent. They are
  stored in `dim_length` / `dim_width` (`dim_uom` = `ft`).
- **No to Yes** needs the sides before saving. **Yes to No** warns, keeps the
  area and clears the sides.
- **Locked** while the survey has any estimate, a draft included. A changed
  choice sent anyway is ignored.
- Quick entry: `3 lft` is one of 3 ft, `2x3 lft` two of 3 ft, and a number
  alone is pieces.
- The survey view and PDF, and *Surveyed ...* on New Estimate, show e.g.
  `2 × 5 SQFT (2.5 × 2 ft) = 10 SQFT`. The estimate's own view and PDF follow
  in R2 / R3, when each version keeps its own copy of the sizes.

**Also fixed, because R0's double-charging check depends on it:** editing a
survey deleted and recreated every damage. The database then blanked
`estimate_line_items.damage_id`, so a damage already approved could be charged
again. Damages are now updated in place by `damages.*.id`, and one approved on
an estimate cannot be removed.

**For the R1 pricing service:** the total is still priced in one step, so two
3 ft dents are priced as 6 ft. The new service prices 3 ft twice (decision 13). A later idea (R5) is a default
for "Dimensions required?" per customer.

## 10. The general tariff, checked before building R1 pricing (30 Nov 2026)

**Superseded by section 11.** The 88 items below are sample data, not the
yard's tariff. Read on the demo database; the Abans copy (26 Nov) holds the
same items and prices.

- **Labour rates are not set by repair category.** Each simple rule has its own
  (demo: 41 rules, USD 12 to 25). **The slab items have hours but no rate.**
  Repair categories are areas of the box (Structural, Doors, Floor...), while
  the demo's rates mostly follow the kind of work: cleaning 12, paint 15,
  general 18, weld / insert / section 20, recondition 25, with a few exceptions
  (corner post work 20 or 22, resecuring a locking bar handle 15).
- **None of the 88 items has a component or repair code** (both databases), so
  importing a survey never finds one. They can only be picked by hand. Codes
  have to be added before the general tariff can price a survey.
- **Some steps are ranges, but only their start is stored.** *Floor weld*,
  "2-5 spots" = 1.0 h + 8.00; today 5 spots price as 1.45 h + 12.50, because
  the extra is added from 2 instead of after 5.
- **An extra can be a block.** *Floor board* adds 22.00 per extra 5 sq ft;
  today 7 sq ft adds 2/5 of that (38.80 material).
- **Some steps are box sizes** (*full exterior paint* 20' / 40' / 45'). All
  start at 1, so today the last one, 45', is always used.

- **Pieces have steps of their own** ("1 pc / 2 pcs / 3 pcs"). Two cross
  members together are 1.5 h + 85.00; one priced twice is 2.0 h + 90.00.
  Decision 13's "each damage on its own" was asked about dents in feet. Applied
  to pieces, it would leave these steps unused.

**Proposed, not yet agreed:** pieces on one line priced together, and only
feet, inches and square feet priced one damage at a time; labour rates by kind of work on the tariff, with
an optional rate on an entry; steps that store both ends; part blocks charged
in proportion; one entry per box size where the price depends on it.

## 11. The yard's tariff workbook (30 Nov 2026)

*Repair Tarrif New.xlsx*, which the yard's rates are based on (kept outside the
repository). Every sheet was read. It has no hidden sheets, rows or columns.

**CYMS does not hold this tariff.** The workbook has **249 items** (479 price
rows); CYMS has 88. Only 16 tariff codes are in both, and most of those name a
different part (`WD-01-01` is a cross member in the workbook, a floor weld in
CYMS). **No item has the same prices.** The note in `MrTariffItemSeeder` that
its data comes from the yard's Excel is wrong.

| Question | What the workbook shows |
| --- | --- |
| Labour rates | Items have hours and material, no rate. The *WASHING* sheet has one `LR` per customer (3.00 or 3.50), most likely the labour rate: CYMS's unused `mr_tariff_customer_rates` also uses the code `LR`, and a side note works out 3.5 x 20. **Nothing varies by kind of work**, so the proposal in section 10 is dropped. No currency is given |
| Pieces | Priced by count: 69 of the 96 items that price both 1 and 2 pieces charge less for two than for one twice (hours, material or both). Supports pricing pieces together |
| Dents in feet | No evidence for pricing together or one at a time. Decision 13 stands |
| Ranges | None. Every quantity is one figure, so no range ends are needed |
| Extras | "Each additional" is always the last row, so it clearly covers sizes above the last one. The *PAINT* side note confirms first + extras: 10 sq ft = 1.0 h + 5.00 |
| Between two listed sizes | Not stated. Lower size + extra (decision 13) can cost more than the next listed size (`IT-15-05`, 0.75 sq ft). Some measured items have no extra at all |
| Part of an extra block | Not stated. Blocks are 0.5 or 1 ft, 0.5 or 1 sq ft, 1 or 6 inches, and 1, 5 or 10 pieces |
| Box length | Where the price depends on it, 20' and 40' are separate items |
| Minimum / maximum | None (the first listed size acts as one) |
| Flat price, reefer machinery | Neither. Three items have 0 hours and a material cost, so **0 hours can be correct**. No planned hours |

**`LIFT` is linear feet, not a crane lift** (the sizes are 0.5, 1, 4 and 8, and
the material is gasket, rails and timber). CYMS counts its `lift` unit as
pieces. Import it as `lft`.

**Codes.** The first part is the repair, as in IICL: GS, IT, SN, RP, WD, RM, PS,
RE, FR, PT (older rows use 30, 31 and 33 for straighten, insert and replace).
The middle part is the yard's own part number, not an IICL component. Its 114
numbers are mostly consistent between sheets, but a few name different parts
(15, 35, 54), so map each part number **and** name.

**To correct or confirm before import:** two prices for `CORNER FITTINGS`
replace (`33-10-04`, `RP-10-04`) and for `PANEL BEHIND VENTILATOR (1X1)` insert
(`IT-54-17`, `IT-BA-15`); similar pairs such as side panel 8x4 (`RP-15-09`,
`RP-BG-09`); `RP-28-06`, where each extra costs more material than the first;
`1..0` in `WD-52-01`, whose next row is not marked as an extra; no extra
quantity on `30-AL-01`, `PS-69-03`, `PS-70-03`, `PS-78-04` and `PS-BB-06`; a
different unit on the extra in `WD-24-06` and `PS-BB-06`; missing units in
`FR-23-06`; an unlabelled last row in `PT-33-10`; two items with no code; sizes
out of order in `IT-86-07`; KG and SET units; a stray `#REF!` beside
`IT-50-11`. *SANDINGD* is empty. This is not a full price check.

**Proposed, then built on the user's instruction (30 Nov, section 12):**

1. Replace the 88 sample items with the workbook's items, through a report and
   then a separate, deliberate import.
2. One general labour rate, with an optional rate per customer (also on the
   general tariff). Each line keeps its own copy, which can be changed with a
   reason.
3. Pieces priced together by count.
4. Below the first size: the first price. Between sizes: lower size + extra,
   but never more than the next listed size; if there is no extra, the next
   listed size. Above the last size with no extra: not priced, the estimator
   enters it. Only exact counts are priced for pieces with no extra.
5. A part of a block is charged as a whole block.
6. Reefer machinery prices entered separately, with optional planned hours.

## 12. Tariff and pricing as built (R1, 30 Nov 2026)

Migration 000332, `MrTariffMatcher` (which item), `TariffRateCalculator` (what
price), `MrTariffImporter` / `mr-tariff:import`, and the yard's tariff in
`database/data/mr-tariff/`. Tests: `TariffRateCalculatorTest`, `MrTariffTest`,
Playwright `mr-tariff.spec.js`.

**One kind of entry.** An item (`mr_tariff_items`) has sizes and at most one
"each additional" (`mr_tariff_slabs`), **or** a flat price with optional planned
hours that are not charged. The simple rules (`mr_tariff_rules`) are no longer
priced or shown. Their rows stay, because old estimate lines link to them.

**Which item.** Component **and** repair must match; an item without both is
only picked by hand (*Get Rate*). It can be limited to a damage, box type, box
size, location face and location row. The item with the most limits that fits
wins.

- IICL's `RLA` covers every rail, header and sill, and `CPA` every corner post,
  so **the location chooses**: a top side rail is faces `L,R` row `H`, a bottom
  side rail row `G`, headers and sills faces `F` or `D`, front and rear posts
  faces `F` or `D`.
- **A survey with only the face cannot choose between rails.** The line is left
  at 0 with the choices. Faces X, E and I, and row X, count as not recorded.
- Items that fit equally at different prices are listed, not chosen.

**What price.** A listed size has its listed price. Otherwise:

| Size | Price |
| --- | --- |
| Below the first | The first |
| Between two | Lower + extra, at most the next size's total; the next size if there is no extra |
| Above the last | Last + extra; no price if there is no extra |

Pieces are priced together, by count (only listed counts when there is no
extra). Other units price one damage, times how many. Part of a block is a full
block (`mr_tariff_headers.charge_full_block`; pieces always). Hours are rounded
to 2 decimals before the rate is applied, as estimates store them.

**Labour rate.** Each line keeps its own. On the general tariff, the customer's
rate (`mr_tariff_customer_rates`, `LR`) comes before the tariff's; on a
customer's own tariff, that tariff's rate comes first. **Without a rate, an item
that has any hours is not priced at all**, not even its material. An item
without hours needs no rate.

**Which tariff.** The customer's own, else the general one. It must be active,
within its dates **today** (not yet the estimate's date), right for the box
size, and have items in use. `applicable_sizes` is a MySQL SET column that the
old array cast could not write; it can now be saved.

**The import** makes a new tariff and switches off the old general one, and any
customer tariff with no items. It deletes nothing. A file with any error is
refused whole.

| Workbook items | 249 |
| --- | --- |
| Price survey damages by themselves | 162 |
| Picked by hand: no certain IICL component, or a whole floor, roof or side that must not price one part | 69 |
| Held (switched off) until the yard confirms them (7 of them also have no component) | 18 |

Every imported price was compared with the workbook. They all match, apart from
held rows: the incomplete ones, the second rows of `WD-24-06` and `WD-52-01`
(left out), and the `1..0` in `WD-52-01` (read as 1). Two repairs differ from
their sheet: *remove & refit* items are `RR`, not `RE`, and *container number
set* has none. 15 items have a repair IICL does not list for their component.

**First import, 30 Nov (replaced the same evening, section 13):** demo (labour rate 3.50, a placeholder for the demo only) and
the Abans copy (**no labour rate**; only 000332 was run there, so 000330 and
000331 are still pending). Both were backed up first. Live is unchanged.

**Still open**

- *From the yard (defaults in section 13 until then):* is `LR` the labour rate; the general rate; the
  customers' rates; the 18 held items; the component matches; a full or part
  block; reefer machinery prices. *SW* on the WASHING sheet is probably steam
  washing (user, 30 Nov). Washing prices have their own tariff and were not
  changed.
- The points left for R2 here are done (section 14).

## 13. Default rates (30 Nov 2026)

Decision 16. Migration 000333 (`mr_tariff_items.is_default_price`,
`mr_tariff_headers.labour_rate_is_default`). Tests are in `MrTariffTest`.

A default is used like any other price, **but it is not agreed with the yard**.
It shows as *Default* on the tariff page (filter *Default prices*), in *Get
Rate* and on imported estimate lines. Changing the price removes the mark, and
so does confirming it (*Confirm this default price* / *rate*). A change of
notes, codes or limits does not.

| Subject | Default |
| --- | --- |
| Currency | USD (decided, not a default) |
| General labour rate | 3.50, as for four of the workbook's five customers. No customer rates: the workbook is another yard's, and only an inactive, seeded ZIM record is in the Abans copy |
| Part of a block | A full block. A setting on the tariff, with no default mark |
| 18 unclear workbook items | 15 used with a default. Of each pair of prices one is used and the other is off: `RP-10-04` (not `33-10-04`), `IT-54-17` (not `IT-BA-15`), `RP-15-09` (not `RP-BG-09`). Each item's note says what was assumed |
| Reefer machinery | 77 flat prices with planned hours (`REEFER-<component>-<repair>`, box types RF and RH), each an IICL combination. **These are starting figures with no source in the workbook or any quotation**, and parts prices vary most. Other repairs are left unpriced |
| Washing, standard (WW) | 5 / 10 / 10 for 20' / 40' / 45', internal and external, as the Abans copy already had |
| Washing, steam (SW) | 20.00, the higher of the workbook's two rates (12 and 20). SW as steam is likely, not confirmed |
| Washing, chemical (CC) | 25.00, a starting figure: the workbook's column is empty |

Washing rates have no default mark: the new ones say so in their notes.

**The yard's file is now 326 items:** 249 from the workbook and 77 for reefer
machinery. 249 price damages by themselves (172 workbook, 77 reefer), 74 are
picked by hand and 3 are off; 92 have default prices. (249 is a coincidence.)
Figures in section 12 are from before the defaults.

**`WashingTariffSeeder` could overwrite the yard's own rates.** It was listed as
safe for live, but put its sample rates (25 to 65) back over them, such as the
5 and 10 set by hand in the Abans copy on 13 Jul. It now only adds what is
missing and never changes a rate.

**Applied 30 Nov** to the demo and the Abans copy, both backed up first. The
first import, unused and unedited, was removed from both. In the demo, the six
sample standard washing rates became 5 / 10 / 10. In the Abans copy no existing
washing rate changed. 000330 and 000331 are still pending there. Live is
unchanged.

## 14. The new estimate as built (R2, 1 Dec 2026)

Migration 000334. Tests: `EstimateRedesignTest`, and Playwright
`estimates.spec.js` (YES-001 to 008). `EstimateSafeguardsTest` still covers
decisions, work orders and invoices.

| Part | Where |
| --- | --- |
| Every price: preview, import and save | `EstimatePricing`, priced on an `EstimateBasis` |
| Saving a draft; a survey's lines | `EstimateDraftService`, `SaveEstimateRequest` |
| Send, revise, cancel, delete; versions; the survey and the box | `EstimateLifecycleService` |
| The customer's decisions | `EstimateApprovalService` |
| One screen for new and edit | `estimates/form`, `_form_js`, `_form_css` |
| Lines, read only (the estimate and its versions) | `estimates/_lines`, from `EstimateLineItem::snapshot()` |

**Lines.** One line is one IICL repair: location, component, damage, repair,
how many, the size of one, hours, labour rate, material. `qty` is the total **in
the unit it was measured in**: it is no longer converted to the tariff's unit.
`line_amount` is labour + material. `unit_price` is worked out from it, and the
customer's documents no longer show it (section 15). `repair_type` comes from the repair code
(`RepairType`). There is no ancillary amount: older ones become part of the
material when the line is edited. Length and width are copied from the damage
while the size is the same.

**Prices.** Nothing the browser worked out is used. Hours, rate and material
count only on a line marked `price_typed`. Typing any of the three marks it
(there is no button first); *Use the tariff price* clears it. The tariff's own figures stay beside
a typed price (`tariff_hours`, `tariff_labor_rate`, `tariff_material`), and
`price_source` says where the price came from.

- **The estimate date chooses the tariff**, its labour rate and the washing
  rates. A draft is priced again each time it is opened or saved, and says when
  a line's price has moved. A sent version never changes.
- The box's size and type come from the container master, not from the screen.
- **Hours and material are for the whole line** (confirmed by the user on
  1 Dec 2026, over one damage or one foot), so a typed price is not
  multiplied by the number or size. Each line shows how its total is made up,
  and warns when its number or size changes after its price was typed. A tariff
  price follows both. A typed total shows at once; the server still decides.
- Hours typed where the tariff has no price start at its labour rate. It is
  still marked as a default if the yard has not agreed it.
- **Tax codes follow *Tax Applicable*.** With *No*, no line shows one. A line for
  the yard's own cost or a tax-exempt customer says why it has no tax (`no_tax`).
  The code is kept, so it is there again if tax applies later.
- **A reason is needed** to change a tariff price, to choose another item than
  the one that matches, to charge nothing, or to charge no rate for hours. The
  save refuses a line without it. Pricing by hand what the tariff cannot price
  needs none.
- *Choose item* (was *Get Rate*) sets the item **on the line**, so the line keeps
  its damage. Items for another box type or size are not offered.
- A tariff in a currency with no rate to the estimate's gives no price. It used
  to be taken as if it were in the estimate's currency.
- Typed amounts follow a change of currency or exchange rate on the screen.

**Washing** lines are coded: `IXXX` or `EXXX`, `MCO`, `DY`, and `WW` (standard,
food grade), `SC` (steam) or `CC` (chemical). Degas has no clear code, so the
estimator picks one. The washing tariff sets a flat price. `DY` with `SC` or `CC` is
not an IICL combination on a dry van: the screen notes it, as for any line.

**A draft can be incomplete. It cannot be sent** until every line has its four
codes (a face alone is enough for the location), a work category (a line
without one could never go on a work order) and a price, and nothing on it is
already approved on another estimate. **Default prices and labour rates have to
be confirmed** with a tick when sending, so they do not reach a customer
unnoticed. Default washing rates have no mark, so they are not included.

**Import** adds what is missing and leaves the lines already there. Each damage
or wash can be on an estimate once, and a damage must be the survey's own.

**Life.** Only a draft can be edited.

| From | To | How |
| --- | --- | --- |
| Draft | Sent | *Send*, or *Mark as Sent (no e-mail)* to share the link another way. The version is kept whole (`estimate_versions`) |
| Sent, returned, rejected | Draft, the next version | *Revise*, with a reason |
| Draft, sent, returned, rejected | Cancelled | *Cancel*, with a reason. Needs the delete permission. The customer's link stops working |
| Draft never sent | Deleted | Anything sent is cancelled instead |

- Sending a sent estimate again is only a new link: same version, same
  decisions, same sent date. **A returned or rejected estimate must be revised
  first.** It used to be sent again unchanged, as a new version.
- Each decision keeps its version (`estimate_approval_actions.version_no`). While
  revising, each line shows what the customer said about it.
- An estimate sent before versions were kept gets its copy before its next
  change or decision.
- **The customer's link shows nothing while the estimate is a draft**, new or
  being revised. R0 already refused decisions on one, but still showed it.
- If the e-mail fails, nothing is sent and the draft stays a draft.

**Also fixed**

- Two estimates of one survey could both be sent, and both approve the same
  damage. The second approval is now refused.
- **The survey's status follows its estimates:** *Estimate Sent*, *Approved*, or
  back to *In Progress*. *Closed* is never changed.
- **Boxes stuck in repair.** A survey that recommends repair puts its box in
  repair. Nothing released it when the estimate was refused or the survey
  deleted, and a box in repair cannot be gated out. It now returns to *In Yard*
  when the estimate is rejected or cancelled, or the survey is deleted, unless
  something else on the visit still has to be priced, decided or repaired.
  Boxes already stuck: `containers:fix-repair-status` (report first).
- *New Estimate* from the list opened with no box and could never be saved. It
  now asks for a survey or a container.
- **A refused save keeps everything on the screen.** The form saves in the
  background, as New Survey does. It used to reload without its lines, and after a
  reload the page's other requests can use up the messages and entries first. A cancelled estimate no longer affects
  what a box is waiting for.

**Older estimates:** 000334 gives each line its number and size from its old
quantity, and marks its price as typed, or as missing. Amounts do not change.

**Local databases:** 000334 was run on the demo (backed up first; all 47
estimates open with their own totals) and on the Playwright database, which now
has the survey `SRV-PW-0001` for the tests. The Abans copy is unchanged:
000330, 000331 and 000334 are pending there.

**Left for later**

- *R3:* approval by party; authorisation. (The documents: section 15.)
- *R3 / R4:* the responsible party on each line, once the lists are settled.
- *`demo:build`:* run after R4 (section 18).
- The two databases above hold test data only, so none of this has been tried
  with a yard's own estimates.

## 15. The customer's documents as built (R3, part 1, 1 Dec 2026)

No migration. `App\Services\EstimateDocument`, `EstimateDocumentsTest`, and
Playwright `estimate-portal.spec.js` (YEP-001).

**One source.** The PDF, the customer's page, the approval form and all three
e-mails are drawn from `EstimateDocument::build()`.

- **A sent estimate is read from its kept version**, not from the live lines or
  the survey. Only the decisions are current. The version now also keeps the
  damage notes, contact, e-mail, job, ISO code and who prepared it.
- **Only what is listed there reaches the customer.** Reasons for a price, the
  tariff's figures, pricing notes, default marks, charge codes and why a version
  was made stay with the yard. Charge codes used to be shown.

| Document | What changed |
| --- | --- |
| PDF | **A real file** (dompdf, as the invoices use), for downloads and e-mail. Coded columns, headings repeated on each page, page numbers, what is approved. Each version has its own. A draft says so and has no QR code |
| Customer's page | Coded lines that fit a phone. One window for every decision, not two per line. The name and position are remembered until the browser tab is closed. Photos are offered when the estimate includes them |
| Approval form | The same codes and sizes, for the version decided |
| E-mails | Coded lines. A revised estimate says so in the subject. **Reminders go only while the customer is deciding.** The yard's e-mail shows how many lines were approved and for how much, and links to the estimate |

**Also fixed**

- **The approved total's tax** was a share of the whole tax, which is wrong when
  lines have different tax codes. It is now the approved lines' own tax. Older
  estimates that kept tax only as a total still use a share.
- **"Attach PDF estimate" attached nothing.** It now attaches the PDF. "Attach
  inspection photos" only ever added a link, so it now says so.
- **The link's end time** was the yard's time labelled UTC: 5.5 hours later than
  the real end. It now names the yard's time zone.
- **The QR code** showed whatever the estimate held now, so during a revision it
  confirmed an unsent draft's total as authentic. It now checks the version it
  is printed on and says if that was replaced, withdrawn or cancelled. Nothing
  unsent is confirmed. Codes printed earlier show the latest version sent.
- A flat price's planned hours were added to the charged hours.
- An estimate showed as expired on its last valid day.
- A face alone reads *Right side*, not *all rows · full length*. Its code is
  still `RXXX`.
- Line text was put into the approval window as HTML.

**Totals by responsible party, approval by party and authorisation:** section 17. dompdf's font has no Sinhala or Tamil letters.

## 16. IICL TB 002, 12 May 2022 revision (read 1 Dec 2026)

The user supplied the PDF (42 pages). It is IICL's copyright, so **it is kept
outside the repository**. Sections 2.1.3, 2.1.4 and 4 to 8, and the EDIFACT
line and cost segments, were read. Both lists were checked against the page
itself.

**Responsibility (5.3) and material (5.5) are the same as in 2003** (section 3):
`S D I J R O T U`, and 14 materials. Component, damage and repair codes have
moved to IICL's ECS files, which CYMS already uses.

| Point | What the revision says |
| --- | --- |
| Not specified | The EDIFACT line cost (COS) also allows `X` = not specified. It is not in the 5.3 list. The text file lists no codes and its `X_` totals are marked as deleted, so **do not assume `X` is valid there** |
| Material | Not an IICL preferred code, **so it need not be filled in** (section 8). It stays optional |
| Party totals | The WESTIM text file has them only for U, I, O, D and S, **not for T, J or R**. EDIFACT totals (CTO) are per responsibility, with no such limit given. Ask each partner what to do with T, J and R |
| `S` | *Central Billing* in 5.3, but *Special billing ... SURVEYOR* in the text file. Check its meaning with the partner |
| Hours and material | For the whole line, as built. EDIFACT material cost may also be a flat rate for the line |
| Size | **The size of the repair, not of the damage** (section 8). The estimate's size starts from the survey and can be changed |
| Several cross members or roof bows | With the same damage and repair: one line, one location, with their numbers in the comments (`CMA 1, 3, 6, 9`). The line description can hold them |
| Authorisation | Number, amount, party and date, only once approved |
| Every field filled in? | "Not all customers need this much detail" (section 8). **CYMS is stricter:** it needs all four codes before sending |

The sample on page 35 does not add up (material), so **do not use it as a test**.

**Yard codes.** Neither the demo nor the Abans copy has a damage with a
responsibility or material code. Check live before converting.

| Yard code now | IICL code |
| --- | --- |
| `OWN` Owner | `O` |
| `LSE` Lessee | `U` |
| `OPR` Operator | `U` (confirmed 1 Dec) |
| `3PY` Third Party | `T` |
| `CRG` Cargo Damage, `UNK` Unknown, `N/A` | **Kept** as yard choices, not IICL codes |
| (new) | `D`, `I`, `J`, `R`, `S` |

**The three kept codes (agreed 1 Dec).** They stay selectable on
surveys and estimates, and never choose who pays: the estimator picks the
customer to bill before sending. For EDIFACT, `UNK` and `N/A` would go as `X`, if
the partner accepts it. **`CRG` has no equivalent:** it says how the damage
happened, not who is responsible, so a responsibility code has to be chosen
before the estimate goes by EDI.

The ten yard materials mix materials with parts and supplies (paint, electrodes,
hinges). Only materials can become IICL codes, so each needs its own check.

## 17. Responsible parties as built (R3, part 2, 1 Dec 2026)

Migration 000335. `EstimateParties` (who is billed), `EstimatePartiesTest`, and
Playwright YES-009 and YEP-002. It serves Rules 1 and 8: the visit's customer
and the box's owner are separate parties, and neither is assumed to pay.

**Codes.** 000335 adds IICL's 8 responsibility and 14 material codes, moves
damages from `OWN`, `LSE`, `OPR` and `3PY` to `O`, `U`, `U` and `T`, and switches
those four off. It stops before changing anything if the yard has a code of its
own with an IICL letter. The yard's materials are unchanged, and no screen asks
for a material yet.

**Who pays.** Each line has a responsible party (from the survey, or chosen on
the estimate). The **Who Pays** panel has one customer to bill for each party:

| Party | Customer |
| --- | --- |
| `U` | Suggested: the survey's customer, so the renter on a rental return |
| `O` | Suggested: the owner on the container profile, else the visit's customer. The panel says which. The gate-in customer can be another party (Rule 1), so check it when no owner is recorded |
| `D` | **The yard's own cost:** no customer, no tax. Never shown to a customer or invoiced, but still approved and repaired |
| The rest, and `CRG`, `UNK`, `N/A` | Chosen by hand |

- A suggestion can always be changed. **The yard itself is never billed** (a box
  it owns gets no suggestion for `O`). Sending needs a party on every line and
  its customer.
- Stored on the line: `responsibility_code_id`, `bill_to_customer_id`,
  `is_yard_cost`. The save works out the last two. **Null `bill_to_customer_id`
  is the estimate's customer**, as on all older lines: use `partyKey()` and
  `forParty()`, not the column.
- Tax: one switch for the whole estimate. If it does not suit a customer, the
  panel says how to set it: *Yes*, with the tax code set to none on a tax-exempt
  customer's lines. It is a warning, not a block.

**Each customer sees and decides only their own part.**

- **Each has their own link** (`portal_tokens.customer_id`). **The customer comes
  only from the link, never from the request**, on every page, PDF, decision
  and signed copy. If they are no longer billed, the link stops working.
- **`EstimateDocument::build(..., $party)`** removes everything else *before*
  adding anything up. Their copy has their own name, line numbers, totals,
  decisions, notes, signatory and authorisation, and shows nothing about who
  else is billed. **Anything a customer gets must pass `$party`.** Without it,
  it is the whole estimate, for staff. The QR code confirms only that copy.
- **The scope of work, terms, message and photos are shared.** The panel says
  so. The photo pages now open only when the estimate includes them.
- **Signed copies** (`documents.customer_id`) are one customer's, and a new one
  replaces only their own.
- **E-mails:** one each, copying in only that customer's saved contacts. Leave
  one blank to share the link by hand. If the first e-mail fails, nothing is
  sent. If a later one fails, the estimate stays sent (the first customer already
  has a working link) and the screen says who was missed.

**Deciding.** A party decides once, even while others are still deciding.
**Repairs start once every party has decided**, so one that never answers holds
up the rest until staff record its decision. Staff record **one party at a
time**: with several, approving or rejecting the whole estimate is refused, on
the list too. The yard's own lines need the approve permission.

**Authorisation** (`estimate_authorisations`): one for each customer and
version, with their number (optional, up to 35 characters), amount, who and
when. **The amount is always their approved lines with tax.** Staff can correct
the rest (audited). Rejecting everything removes it. The yard needs none. The
WESTIM text file takes only 14 characters of the number.

**Totals by party** (labour, material, tax) are on the PDF, as IICL suggests.
Staff also see who is billed. **The estimate's total includes the yard's own
cost.** No customer's copy does.

**Invoices (replaced by R4, section 18).** Until then, both billing routes use `billableTo()`: only the
estimate customer's own approved lines. **Other customers' lines cannot be
invoiced until R4**, so they are not billed to the wrong one. R4 is in the same
release.

**Also fixed**

- The estimate customer's saved contacts would have been copied in on every
  customer's e-mail.
- A message shown again after a refresh had stray backslashes
  (`customer\'s`), on every page.
- The audit trail named an e-mail address when nothing had been e-mailed.

**Checked on the demo:** an older rejected estimate, whose lines were never
decided, would have asked its customer to decide again. When one customer has
the whole estimate, its own status is used. All 47 estimates then matched.

**Local databases:** 000335 was run on the demo (backed up first) and the
Playwright database, where YEP-002 leaves a partly approved estimate each run.
The Abans copy is unchanged: 000330, 000331, 000334 and 000335 are pending.

**Left for later**

- *R4:* one invoice for each customer, in both routes, with their own tax
  status and payment terms.
- *R5:* a responsibility code in place of `CRG`, and `X` for `UNK` and `N/A`, as
  agreed (section 16). Nothing is sent by EDI yet.
- The yard's ten materials: check each before any become IICL codes.

## 18. Work orders and invoices as built (R4, 1 Dec 2026)

Migration 000336. `App\Services\Billing\RepairInvoiceService`,
`RepairInvoicePartiesTest`, and Playwright `repair-billing.spec.js` (YRB-001).
It serves Rules 1 and 8 (the party who pays is not assumed) and keeps each
job's revenue on that job.

**One service makes every repair invoice**, for one estimate or consolidated:
which lines, tax, totals and records. It locks the estimates and reads the
lines again when saving, so a line cannot be invoiced twice, nor while its
estimate is being revised.

**Each billed customer has their own invoice**

- *New Repair Invoice* lists each estimate once for each customer still to be
  invoiced. The estimate has an **Invoices** panel: what is invoiced
  (consolidated too), what is left, and a button for each customer.
- Consolidated billing finds a customer's lines on **any** customer's estimate
  and says whose it is. *Only completed work orders*, the work order status
  and the completion date look only at that customer's lines. Each needs a work
  order, and cancelled ones do not count.
- The due date follows that customer's payment terms (the billing party's, if
  one is chosen on a consolidated invoice, as before).
- The customer's **authorisation number** is on each line and the tax invoice.
  It is read again on issue, then kept.
- **An invoice cannot be made for nothing**: the ledger cannot post one. Lines
  charged at nothing can still be included with others on a single invoice.
- A cancelled or void invoice gives its lines back. Before, any invoice, even
  a cancelled one, hid its estimate from *New Repair Invoice* for good.

**Tax.** The net amount is what was approved, with **today's rates** of the
line's tax code. **A tax-exempt customer has no tax, on the estimate or the
invoice**, even beside one who pays it, so there is no need to clear the tax
codes as section 17 said. This cannot be overridden. If the tax on a single
invoice differs from what was approved (a changed rate or exemption), the user
is told. *Tax Applicable: No* still means no tax for anyone on the estimate.

**Quantity and price.** New lines are 1 x the whole price, with the size in the
description (`Cross member · 2 × 1 LFT = 2 LFT`). Before, the whole price was
shown as the price of one, so a quantity of 2 at 13.00 came to 13.00 on the tax
invoice. Older invoices are unchanged.

**Work orders** take every approved line, including the yard's own cost, and
now show each repair's size. **Cancelling one gives its lines back**
(`awaitingWorkOrder()`). Before, they could never be put on another.

**Jobs and P&L**

- Each invoice line has its job (`repair_invoice_lines.yard_job_id`): its
  estimate's. **Consolidated invoices post each line to its own job and
  container.** Before, they were posted to neither, so no job's P&L had them.
- **A job billed only on a consolidated invoice now counts as billed**, for
  reopening a job and correcting a container. So does a part-paid or overdue one.
- The job P&L adds draft repair invoices to *Pending* (and to the margin report).
  It shows **approved repairs not invoiced**, and **repairs at the yard's own
  cost**. That is the estimate's price, not money spent, so it is never in the
  margin: real costs come from supplier invoices and vouchers. Both use today's
  rate. With no rate, the amount is named and left out, never counted at 1.
- *Repair* under *Invoiced* (P&L) and the container history now convert USD to
  LKR and count only that container's lines. Before, USD was added as if it
  were LKR.
- The invoice's receipts panel also showed USD as LKR.

**Checked on the demo.** Its 27 invoices matched what was approved, and the
ledger by job. Four were for nothing and had failed to post; these are now
refused. `demo:build` now has hauliers (`T`) and the yard's cost, some refused
parts, authorisation numbers, and one line invoiced monthly. It was then run
(3 minutes): 22 invoices (3 consolidated), all posted, none billing a line
twice, and all 28 jobs matching the ledger. 13 of its 47 estimates have two
parties.

**Local databases:** 000336 was run on the demo (backed up first) and the
Playwright one, which also has a USD rate of 300 for YRB-001. YRB-001 leaves an
approved estimate and two cancelled invoices each run. The Abans copy has no
repair invoices or work orders and is unchanged: 000330, 000331 and
000334-000336 are pending.

**A work order's status** changes only with its own buttons, and only QC closes
it (agreed 1 Dec). Its *Edit* screen could set any status:
closed without QC, or cancelled with the box still in repair.

**Not changed**

- **Billing party on a consolidated invoice:** it chooses the ledger's
  receivable account and the due date, but statements, receipts and the tax
  invoice use the customer. If one is chosen who is not the customer, they
  disagree. This was so before R4, and storage, handling and reefer invoices
  also have a billing party. The two are normally the same, so it stays as it is
  (1 Dec).

## 19. Survey status as built (1 Dec 2026)

**Found on live:** two surveys said *Estimate Sent* with drafts that were never
sent. Until R0, creating an estimate set it. R0 to R4 set it on sending but did
not correct the old ones.

**One rule, `SurveyStatusService`.** An estimate with the customer makes it
*Estimate Sent*; otherwise one fully or partly approved makes it *Approved*.
Otherwise it is *Open*, *In Progress* or *Closed*, by hand; one that said
*Estimate Sent* or *Approved* goes to *In Progress*. Closed stays closed.

- **Deleting a draft** now applies it too, as sending, deciding, revising and
  cancelling did.
- **On Edit,** *Estimate Sent* and *Approved* cannot be chosen. While one is
  right, it can only be kept or closed. Reopening a closed survey takes its
  status from its estimates. The page sends the status it opened with
  (`status_shown`), so saving something else never puts an old one back.
- **Nothing to go by:** *Estimate Sent* or *Approved* with no estimate, or only
  cancelled ones, is kept and listed to check.
- **The list** shows each estimate with its own status.

**The box's M&R status comes from its estimates, never the survey's status.**
That check also hid a fault: an estimate date has no time, so on the day a box
arrived it read as before the gate-in, and the estimate was left out of the
visit. Boxes already repaired or washed still said *awaiting approval* or *in
preparation*. A visit now has the estimates of its surveys, whatever their date,
and those dated in it; on the day it arrived, the time they were made decides.

**`surveys:fix-status`** (report, then `--fix`; `--survey=` for one) corrects the
surveys and the saved M&R status of boxes where an estimate decides it. Tried on
48 surveys made by the old code: 39 became *Approved*, 8 *In Progress*, and 7
boxes changed. One changed to match live (a draft never sent) became *In
Progress*. No estimate, work order, invoice, link, ledger entry or box location
changed.
