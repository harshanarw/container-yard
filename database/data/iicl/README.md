# IICL Equipment Code Standards (data files)

The M&R code masters are aligned with the IICL Equipment Code Standards
(ISO/CEDEX 9897). These JSON files are what `php artisan mr-codes:import-iicl`
loads; they are committed so that a new IICL revision arrives as a reviewable
diff. See `docs/mr-cedex-plan.md`.

| File | IICL source | Revision | Families |
| --- | --- | --- | --- |
| `dry.json` | IICL ECS: Dry Van, Palletwide & Open Top (`IICL_ECS_14_November_2025.xlsx`) | 14 Nov 2025 | DV, OT, PW |
| `reefer.json` | IICL Refrigerated Container ECS, box & machinery (`reefer_code_standard_4_june_2026.xlsx`) | 4 Jun 2026 | RB, RM |

Source page: https://www.iicl.org/technical-documents/iso-cedex-codes-css-ecs/

Location codes are not part of ECS. IICL leaves depots to use the ISO/CEDEX
9897 four-character location code (face, row, section from/to); see the plan.

## A new IICL revision

1. Download the new workbook from the source page.
2. Extract it (writes nothing to the database):

   ```bash
   php artisan mr-codes:iicl-extract path/to/file.xlsx --kind=dry    --revision=YYYY-MM-DD
   php artisan mr-codes:iicl-extract path/to/file.xlsx --kind=reefer --revision=YYYY-MM-DD
   ```

   `--revision` is the date printed on the workbook. Warnings name codes the
   workbook uses but does not list.
3. Review the diff of the JSON file, commit it.
4. On each environment: `php artisan mr-codes:import-iicl` (report), then
   `--fix`. Codes IICL drops lose their equipment family and are reported;
   rows are never deleted, because old records may point at them.

Known quirks of the current files, handled by the extractor:

- The dry-van combination sheet lists 182 combinations twice; IICL's own
  "Count of Code Combinations" (2,251) counts them, the import keeps 2,051.
- The reefer combination sheets use five components missing from the reefer
  component lists (`DSP`, `FLT`, `BPR`, `SAM`, `VEE`); they are added from the
  combination sheet.
- `PAA` is "Panel Assembly" on a dry box and "Subfloor" on a reefer: the
  wording is kept per equipment family (`mr_code_families`).
