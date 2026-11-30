# The general M&R tariff

`general-tariff.csv` (326 items, USD) has 249 items taken on 30 Nov 2026 from the
workbook *Repair Tarrif New.xlsx*, and 77 default flat prices for reefer
machinery that are **not** from it (`REEFER-...`). `php artisan mr-tariff:import`
reports what it would change; `--fix` imports it. How prices are worked out is
in `docs/estimate-iicl-plan.md`, sections 12 and 13.

Each item starts on the row with its description. The rows below it, with the
first twelve columns blank, hold the rest of its prices.

| Column | Meaning |
| --- | --- |
| `tariff_code`, `description` | As in the workbook. Two items have no code |
| `operation` | The workbook's sheet |
| `repair`, `component` | IICL codes. With either one blank, the item is only picked by hand |
| `unit` | `nos` (pieces), `lft`, `inches`, `sqft`. The workbook's `LIFT` is linear feet (`lft`) |
| `box_type`, `box_size` | Only for these boxes (`OT`; `20`, `40`, `45`). Blank = any |
| `faces`, `rows` | Only for these location letters: `RLA` is every rail, so a top side rail is faces `L,R`, row `H`. Blank = any |
| `status` | `active`; `default` (used, but marked as not confirmed by the yard; `note` says what was assumed); or `held` (imported switched off) |
| `price_for` | `size` (a listed size or count), `each additional`, or `flat` (one price per repair; no other rows) |
| `quantity`, `hours`, `material` | The size, with the labour hours and material cost of the whole size. For `flat`: 1, the planned hours (not charged) and the price |

**Component codes were matched by part name and have not been checked by the
yard.** A part that could be priced wrongly by itself (a complete floor, roof or
side) has none on purpose. Likely codes are in `note` as *suggested*.

Labour rates are not in this file. They are set on the tariff page (*Setup →
Tariffs → M&R*). Without `--labour-rate` the import uses 3.50, marked as a
default.

A changed file imports as a new tariff and switches the old one off, **including
anything changed on the tariff page** (prices, confirmed defaults, the labour rate).
Give the labour rate again with `--labour-rate`. Customer labour rates are kept.
