# Deploying: migrations & seeders on a live instance

## The one thing to know first

**Laravel tracks migrations. It does not track seeders.**

There is a `migrations` table and a `migrate:status` command. There is no `seeders`
table and no `seed:status`. So "which seeders are pending?" is not a question the
framework can answer — it has to come from the change log plus the judgement below.

**`php artisan db:seed` must never be run on a live instance.** `DatabaseSeeder`
calls `UserSeeder`, `CustomerSeeder`, `ContainerSeeder`, `SurveySeeder` and
`EstimateSeeder`, which insert sample staff, customers, containers, surveys and
estimates. On live that is fabricated business data mixed into real records.
Always run individual seeders with `--class=`.

## Finding what is actually pending

Migrations are authoritative — ask the live server, not the repo:

```bash
php artisan migrate:status                     # full list, Ran / Pending
php artisan migrate:status | grep -i pending   # just the outstanding ones
```

Seeders have no equivalent. Work from the release notes / commit range, then check
each candidate against the classification below before running it.

## Seeder classification

### Safe to re-run on live — idempotent reference data

All use `updateOrCreate` / `firstOrCreate`, so re-running updates in place and adds
nothing duplicate. These carry the master data the app needs to function.

| Seeder | Contents |
| --- | --- |
| `CountrySeeder`, `CountryStateSeeder` | Countries, provinces, districts |
| `CurrencySeeder`, `BankSeeder` | Currency master, licensed banks |
| `TaxCodeSeeder`, `ChargeCodeSeeder` | Tax codes, charge codes |
| `EquipmentTypeVentilationSeeder` | Ventilation defaults on equipment types |
| `ContainerGradeSeeder`, `YardJobTypeSeeder`, `YardLocationSeeder` | Yard masters |
| `ChecklistMasterItemSeeder` | Inspection checklist items |
| `MrCodeSeeder` | M&R codes: ten ISO location faces, the IICL codes from `database/data/iicl`, material, responsibility. **On a database that still holds the old codes, run `mr-codes:align-cedex` instead** (the seeder would add the IICL codes beside them) |
| `MrCodeChargeMappingSeeder` | M&R code → charge code rules on IICL codes (upsert) |
| `RepairCategorySeeder` | Repair categories |
| `ReeferElectricityTariffSeeder` | Default tariffs |
| `WashingTariffSeeder` | **Only from the 000333 release on.** Adds missing default washing rates and changes none. **Before that it overwrites the yard's rates: never run it on live** |
| `WorkingHourSeeder`, `HolidaySeeder`, `OtTariffSeeder` | Overtime masters |
| `Finance\DefaultCoaSeeder`, `Finance\AccountMappingSeeder` | Chart of accounts, GL mappings |
| `PermissionSeeder`, `RoleSeeder`, `SystemAdminSeeder` | Access control baseline |

**`RolePermissionSeeder` is not in that list, and must not be run on live.** It
`sync()`s each role's permissions to exactly what it declares, revoking anything
granted by hand. Use `permissions:sync` plus the Roles & Permissions screen.

### Never on live — demo / sample transaction data

Idempotent or not, these fabricate business records.

`UserSeeder` · `CustomerSeeder` · `ContainerSeeder` · `SurveySeeder` ·
`EstimateSeeder` · `OptionalDemoDataSeeder` and everything it calls
(`GateMovementSeeder`, `YardStorageSeeder`, `StorageInvoiceSeeder`,
`StorageHandlingInvoiceSeeder`, `WorkOrderSeeder`, `RepairInvoiceSeeder`).

### Destructive — wipes the table before rebuilding

These delete rows the customer may have configured through the UI. Only run on a
deliberate reset, never as part of a routine deploy.

| Seeder | What it deletes |
| --- | --- |
| `RepairCategoryMappingSeeder` | **All** rows in `repair_category_mappings` |
| `DamageAssessmentRuleSeeder` | **All** rows in `damage_assessment_rules`; rebuilds one rule per IICL dry-van, reefer-box and reefer-machinery combination (4,929). To add reefer rules on live use `mr-rules:add-iicl` |
| `EquipmentTypeSeeder` | Merges duplicate equipment types, repoints FKs, deletes the loser |

### Duplicates on re-run — no upsert guard

Safe the first time, doubles the rows every time after. Run once per instance.

`HandlingTariffSeeder` · `StorageTariffSeeder`

`MrTariffItemSeeder` does nothing when any M&R tariff exists. On live use
`mr-tariff:import`.

### One-time backfills — run once, then never again

Rewrite existing rows to a new shape. Harmless when already applied, but they scan
the whole table; skip them once the release that introduced them is live.

`NormalizeCargoStatusSeeder` · `FixBlankCargoStatusSeeder` ·
`TariffCargoStatusSeeder` · `TariffChargeCodeBackfillSeeder` ·
`InvoiceValueBackfillSeeder` · `ContainerVentilationBackfillSeeder` ·
`DriverBackfillSeeder` · `CustomerTypeShortCodeSeeder` · `UserProfileSeeder`

## Permissions

Permissions are generated from `config/modules.php`. Whenever that file changes,
sync it — do not run `PermissionSeeder` by hand:

```bash
php artisan permissions:sync --dry-run   # preview what would be added
php artisan permissions:sync             # apply
```

It only adds missing permissions; it never revokes. New permissions still have to
be granted to roles in **Access Control**, except for super-users, who bypass the
gate entirely.

## Standard deploy sequence

```bash
php artisan down

git pull origin <branch>
composer install --no-dev --optimize-autoloader

php artisan migrate --force        # --force is required in production
php artisan permissions:sync       # only if config/modules.php changed

# Only the specific idempotent seeders the release needs, e.g.:
# php artisan db:seed --class=WorkingHourSeeder --force

php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

php artisan up
```

Take a database backup before `migrate`. Blade-only releases (print layouts,
templates) need no migration or seeder at all — just `view:clear`.

## Release notes

### Overtime (OT) module

Migrations `000287`–`000291`: OT master tables, the `require_ot_receipt` company
setting, the `OTR` number sequence, `ot_receipts`, and the OT columns on
`gate_movements`.

```bash
php artisan migrate --force
php artisan permissions:sync                                    # ot.* permissions
php artisan db:seed --class=WorkingHourSeeder --force           # Mon-Fri 08:00-17:00, Sat 08:00-13:00
php artisan db:seed --class=HolidaySeeder --force               # 2026 mercantile holidays
php artisan db:seed --class=OtTariffSeeder --force              # ACDO-OT-2026-04 + 6 rate rules
php artisan db:seed --class="Database\Seeders\Finance\DefaultCoaSeeder" --force   # adds 4009 OT Revenue
php artisan optimize:clear
```

All four seeders are idempotent. `DefaultCoaSeeder` upserts the whole chart of
accounts by code — existing accounts are updated in place, none are removed, and
balances are untouched.

Afterwards, in the app: review **Settings → Overtime → OT Setup**, adjust the
working hours and holiday calendar to the site, and turn on *Require an overtime
receipt for out-of-hours gate-ins* in **Company Settings** only once the tariff is
confirmed. The setting ships **off**, so nothing is enforced until it is enabled.

### Gate pass & OT receipt print layouts

Blade only — no migration, no seeder.

```bash
php artisan view:clear
```

### Container hire / rental — the gate (2d-ii)

No new migration. The change is code plus one seeder, and the seeder is the part
that must not be skipped: the rental gate flow selects job types by code, and
two existing types change direction.

```bash
php artisan db:seed --class=YardJobTypeSeeder --force
php artisan view:clear && php artisan route:clear && php artisan config:clear
chown -R nginx:nginx storage bootstrap/cache
systemctl restart php-fpm
```

`YardJobTypeSeeder` upserts by `job_type_code`, so it is idempotent and removes
nothing. It makes three changes:

| Code | Change |
| --- | --- |
| `HIRE_RETURN_IN` | **new** gate-in type — the renting customer brings a let container back |
| `LESSOR_ONHIRE` | `gate_in` → `commercial`; it leaves the gate-in dropdown |
| `CONTAINER_RELET` | `gate_in` → `commercial`; likewise |

`commercial` is a third value for `movement_direction`, meaning *never a gate
purpose*. Both of those job types are agreements rather than movements — they
are opened by their own screens, which also handle the storage split and the
parent job — and offering them at a gate invited an operator to record an
arrival that never happened. Existing `yard_jobs` rows pointing at either type
are unaffected; only which dropdowns the type appears in changes.

**Never run a bare `php artisan db:seed`** on this database: `HandlingTariffSeeder`
has no guard and would duplicate every tariff.

### The yard's own contact (migration 000318)

A lease-in is the one job where the counterparty and the holder differ: the
shipping line is still who the agreement is with, but for the length of the
lease the yard holds the box. Until now the yard was represented by a contact
the system created for itself, with the reserved code `SELF`.

```bash
php artisan migrate --force        # 000318 — company_settings.internal_customer_id
php artisan view:clear && php artisan route:clear && php artisan config:clear
```

**Nothing is required afterwards.** Left unset, the behaviour is exactly what it
was: the placeholder is created the first time a container is taken on hire.

**On an installation that already has one**, go to *Settings → Company →
This Yard's Contact* and pick the contact you already use for the company.
Saving moves the existing on-hire history to it and reports how many jobs
moved; the previous record loses its *Internal* tag and becomes an ordinary
contact again. Only `LESSOR_ONHIRE` jobs are repointed, so a contact that also
rents containers keeps its own rentals.

Two related guards ship with it:

- the managed placeholder no longer appears in customer dropdowns (a contact
  you map yourself still does — you chose a party you already trade with);
- the contact representing the yard can no longer be deleted. It holds no
  containers, so the old guard let it through, and `held_by_customer_id` is
  `nullOnDelete` while `holder()` falls back to the counterparty — deleting it
  turned every lease-in from *held by the yard* into *held by the shipping
  line*, across the whole history, with nothing said at the time.

### Container hire charges — the payable side (migration 000319)

The AP half of the rental trade. A lease has carried its own job since it was
written and `JobPnlService` accrues the per-diem as WIP cost, but nothing ever
turned that into a bill — a completed lease produced no payable at all.

```bash
php artisan migrate --force                              # 000319
php artisan db:seed --class=ChargeCodeSeeder --force     # adds the `hire` category
php artisan view:clear && php artisan route:clear && php artisan config:clear
```

`ChargeCodeSeeder` upserts by code and is idempotent. It adds two codes, kept
apart on purpose — netted into one, the margin on a lease could not be read at
all, because the cost and the revenue would land in the same bucket:

| Code | Direction | Meaning |
| --- | --- | --- |
| `LHIRE` | payable | what the yard pays a line for a box it holds on hire |
| `SHIRE` | receivable | what the yard is paid for letting that box out (phase 5) |

**Idempotent is not the same as non-destructive.** The upsert rewrites
`description`, `category`, `rate_type`, `tax_code_id` and `sort_order` on *every*
code it lists, so a description or tax code an operator changed on the master
screen goes back to the seeder's value. On an instance where those were tuned,
add the two codes by hand instead — *Masters → Charge Codes*, category **Hire &
Rental**, rate type **Per Day** — and skip the seeder. Check first:

```bash
php artisan tinker --execute="\App\Models\ChargeCode::whereIn('code',['LHIRE','SHIRE'])->get(['code','category'])->each(fn(\$c)=>print(\$c->code.' '.\$c->category.PHP_EOL));"
```

**One manual step, and the screen refuses to raise anything without it:** map an
expense account to `LHIRE` under *Finance → Account Mappings* (`charge_expense`).
A cost with nowhere to post is refused rather than raised half-formed.

Then *Finance → Payables → Container Hire Charges*: pick a period, review what
is owed on each open lease, and raise one **draft** supplier invoice per
shipping line. Draft, never posted — agreeing a debt is a person's decision, and
the existing approve-and-post flow applies unchanged from there.

### Empty reefers reading "PTI due"

Code only — no migration, no seeder.

```bash
php artisan view:clear && php artisan route:clear && php artisan config:clear
systemctl restart php-fpm
```

Two defects, which compounded:

- The gate form hard-coded **Operating** as the checked reefer-machinery radio
  whatever the cargo status was. The controller has always defaulted an *empty*
  reefer to NOR, but only when the field is absent — and the form always sent
  one, so the server's rule never ran. Only the browser corrected it, so any
  path that did not fire that sync recorded an empty box as running, and it
  then sat on the board demanding a PTI for machinery nobody was going to
  switch on.
- `LessorOnHire` was missing from the M&R projection observer, so taking a
  container on hire from its line recomputed nothing. The container kept
  whatever the gate-in had written — which is why the wrong status was still
  showing on the Container Hires screen, and why the "On hire" label never
  appeared.

Both are fixed going forward. For containers already recorded:

```bash
php artisan reefer:empty-operating                  # report — check against the paperwork
php artisan reefer:empty-operating --fix            # then rewrite and refresh the status
php artisan containers:reconcile-mr-status          # report any other drift
php artisan containers:reconcile-mr-status --fix
```

`reefer:empty-operating` **reports by default and does not repair.** An empty
reefer genuinely can be running — a feeder movement, or pre-cooling before
stuffing — and those look identical in the data to the ones the form got wrong.
Only the yard knows which is which.

### Lessor On-Hire recorded a gate-in that never happened

Code only — no migration, no seeder.

```bash
php artisan view:clear && php artisan route:clear && php artisan config:clear
systemctl restart php-fpm
```

`LessorOnHireService::onHire()` models a box turning up *already* on hire, so it
fabricates a gate-in to anchor the job. `onHireInYard()` was written for the
real case — a container already on the ground — and creates no movements, but
**the controller was never pointed at it**. So every lease raised through the
screen recorded a second arrival for a movement that never happened: Container
Inquiry showed two movements for one stay, and the stock reports read the
phantom as the start of a new one.

The screen now calls `onHireInYard()`, and off-hire dispatches on
`on_hire_mode` so a lease recorded in the old shape is still unwound the old way
— its fabricated arrival needs its matching departure, or the visit never
closes.

For leases already recorded:

```bash
php artisan leases:phantom-movements          # report
php artisan leases:phantom-movements --fix    # delete the arrivals, convert to in-yard
```

It skips any movement something else references (a storage row, a reefer
session) and names what blocked it.

**The arrival is only half of it.** An `arrival` lease never suspended the
shipping line's storage, so the yard has been billing that line for storing a
container it is simultaneously paying them rent for. Removing the movement does
not undo that — check what was invoiced for the affected period and raise a
credit if it was.

### Phase 4b — who is billed for the lift

Code only — no migration, no seeder.

```bash
php artisan view:clear && php artisan route:clear && php artisan config:clear
systemctl restart php-fpm
```

Handling selected gate movements by `customer_id`. A rental release correctly
records the *visit* customer there — the box is on the shipping line's stay, and
`containers:fix-gate-custody` exists to force that back when it drifts — so the
yard lifted a container onto a renting customer's truck and invoiced the
shipping line for it.

**The party holding the container now pays for the lift**, read from the job's
`held_by_customer_id`: the renter on a re-let, null on everything else. Null
falls through to `customer_id`, so every ordinary movement is billed exactly as
it was.

| Movement | Handling billed to |
| --- | --- |
| ordinary gate-in / gate-out | the visit customer — unchanged |
| rental release (`ONHIRE_OUT`) | the renter |
| rental return (`HIRE_RETURN_IN`) | the renter |

The storage selection on the same screen also gained the explicit
`nonHire()` filter the other three billing readers already had. It was correct
before, but only because a lease's storage row happens to carry a null customer
— an accident of one column, on the query that decides what a shipping line is
invoiced.

For leases recorded before the in-yard fix, storage was never suspended at all:

```bash
php artisan leases:phantom-movements --fix --fix-storage
```

`--fix-storage` closes the line's stay at `on_hire_date − 1` and opens the
zero-rated lease row. **It refuses any lease whose period is already invoiced**
and names it: rewriting a storage row behind an issued invoice would leave the
document describing days the ledger says were never stored. Raise the credit
first, then re-run.

### The gate pass names the party at the barrier

Blade and model only — no migration, no seeder.

```bash
php artisan view:clear
systemctl restart php-fpm
```

The pass printed `$movement->customer` as the Customer, which is the *visit*
customer — on a rental release, the shipping line whose stay the box is on. The
renter, whose driver is holding the document, appeared nowhere on it.

Two fields answering two different questions, and both are kept:

| Field | Question | On a rental release |
| --- | --- | --- |
| Owner / Shipping Line | whose container is it | the line — unchanged |
| Customer | who is taking delivery | **the renter** |

When they differ the pass adds a line reading *"On hire from &lt;line&gt;"*, so
the guard can see why rather than query it.

Applied to all three outward formats and both inward formats, and to the driver
view as well as the printable one. The rule is `GateMovement::holdingParty()` —
the job's holder falling back to the visit customer, the same rule the handling
charge uses — so on every ordinary movement the two are the same party and the
pass reads exactly as it always did.

### Phase 4c — the party at the gate, on every surface

Code and blade only — no migration, no seeder.

```bash
php artisan view:clear && php artisan route:clear && php artisan config:clear
systemctl restart php-fpm
```

Eleven surfaces read `gate_movements.customer_id` directly. That is the *visit*
customer — whose stay the container is on — and it is right for every ordinary
movement, because the party at the gate is the same party. A rental release is
where they come apart: the box goes out with a renting customer on the re-let's
job, while the visit stays the shipping line's.

`GateMovement::holdingParty()` states the rule once — the job's `held_by`,
falling back to the visit customer — and the screens ask for it through a
shared `<x-movement-party>` component. `held_by` is null on everything except a
hire, so every ordinary movement renders exactly as it did.

| Surface | Change |
| --- | --- |
| Movement edit | shows the party at the gate and the full job chain; the editable Customer select is now labelled *(whose visit this is)* |
| Container Inquiry — cycles | party + job chain on **both** halves; the departure named no party at all before |
| Container Inquiry — list | party at the gate |
| Container detail — history | party at the gate |
| Gate screen — recent movements | party at the gate |
| Gate pass verify | party at the gate |
| **Daily Movements** | **grouped by the party at the gate**, with the customer filter following. A container's arrival and its rental departure now land in different blocks — they are different parties, and the block agrees with the handling invoice |
| Daily Movements CSV | **appends** `Party At Gate`; `Container Operator` keeps meaning the shipping line |
| Gate log workbook / CSV | **appends** `Rented To` and `Rent Job`; `Customer` and `Job No` keep their meaning |
| CODECO export | **unchanged, deliberately** — it is an EDI message to the line about their container, and the line is the right party |

Both exports append rather than repurpose, so a file someone already has keeps
its column positions and its columns keep their meanings.

### Sidebar: the Yard section reorganised

```bash
php artisan permissions:sync                                  # masters.drivers.*
php artisan view:clear && php artisan route:clear && php artisan config:clear
systemctl restart php-fpm
```

Then grant **Drivers** to the roles that should have it, in *Settings → Roles &
Permissions*. `yard_supervisor` and `administrator` are the ones the old role
check allowed.

> ### Do not run `RolePermissionSeeder` on a live instance
>
> An earlier version of this note said to. It is wrong, and the reason is
> `sync()`:
>
> ```php
> $role->permissions()->sync($ids);
> ```
>
> That **replaces** each role's permission set with exactly what the seeder
> declares, so every grant made by hand since the install is revoked. On this
> instance that includes at least `container-stock.view`, `weekly-revenue.view`
> and `gate-check.view` — all present in `config/modules.php`, none named in the
> seeder, and matched by none of its wildcards. `administrator` survives because
> it holds `*`; every other role loses them silently, and the first anyone knows
> is a 403 on a report that worked yesterday.
>
> The seeder is for establishing a fresh install's baseline. On a running
> instance, add new permissions with `permissions:sync` — which is additive —
> and grant them through the UI.

**Operations → Yard**, in the order the work happens:

```
Gate In / Gate Out
Yard Overview
On-Hire In          (was "Lessor On-Hire")
Rent Out            (was "Container Hires")
Cargo Transfers
Reefer Plug Sessions
Yard Jobs
```

The two hire modules are named for the **direction** now. Both are hires,
opposite ways round — the yard pays its line for the first and is paid by a
renter for the second — and side by side in a menu the old labels
distinguished nothing. The page titles, breadcrumbs and headings follow; the
index heading keeps its *(yard as lessee)* note, because on a page there is
room to spell it out.

**Two items moved out**, and the permission work is the part that matters:

| Item | To | Why the gate changed |
| --- | --- | --- |
| Storage Calculator | Billing, first | Gated `yard.view`, but the Billing section is gated on `billing.*`. The section gate now includes `yard.view` and `$billingActive` includes `yard.storage*`, or a gate clerk would lose a screen they may use and the section would snap shut when they opened it |
| Drivers | Setup → Gate Operations | It is master data — the routes are already `masters.drivers.*` — and the group's gate now admits either permission |

**`DriverController` no longer gates on `users.role`.** It checked that column
against a list because the granular permissions had never been seeded; that
column is a *label*, while permissions resolve from the `user_roles` pivot, so
the two could disagree — and the menu is drawn from permissions while the
controller was not. It now uses `masters.drivers.view` / `.edit` / `.delete`,
granted to `yard_supervisor` explicitly and to `administrator` through `*`.
`system_administrator` bypasses RBAC as before, so the three roles the old list
allowed are exactly the three that still have it.

`StorageReportController` still carries the same `users.role` pattern. Left
alone here — it is a different screen and not part of this change — but it is
the same latent inconsistency.

### Substitution under hire (migration 000320)

```bash
php artisan migrate --force        # 000320 — cargo_transfers.lessor_on_hire_id
php artisan view:clear && php artisan route:clear && php artisan config:clear
```

No seeder, no manual step.

A substitution can use a container the yard holds on hire from a shipping line:
the yard bills the cargo customer storage on it and pays the line rent for it,
and the margin is the difference. `substitute_source` has had an `on_hired`
value since the table was written, but nothing ever wrote the link beside it —
so the value was whatever the operator picked on the form, and ticking the wrong
box hid the cost side of that margin. It is derived from the lease now.

Completing a transfer that **releases** a leased box warns that the box has left
the yard while the lease is still running: the per-diem does not stop because
the cargo was collected, and it keeps accruing until the box is off-hired on the
On-Hire In screen.

Existing `cargo_transfers` rows keep whatever `substitute_source` they were
given; the new column is null on them. Nothing reads it retrospectively.

### A seal number on an empty container (migration 000321)

```bash
php artisan migrate --force        # 000321 — two company_settings flags
php artisan cache:clear            # the settings model is memoised for an hour
php artisan view:clear && php artisan config:clear
```

No seeder. No permission.

An empty box has nothing to seal, so a seal number on one is either a seal typed
into the wrong row or a cargo status left at **Empty** on a box that is actually
loaded. The second is the costly reading: `cargo_status` selects the storage and
handling tariff rows, so a laden container recorded as empty bills at the empty
rate for its whole stay, and the seal beside it is the only sign anything is
wrong. The save is refused rather than the seal quietly cleared — clearing it
would destroy the one hint that the cargo status is the thing at fault.

Two flags, **both shipping on**: `block_seal_on_empty_in` and
`block_seal_on_empty_out`, under *Settings → Company Settings*. Separate per
gate, because an arrival's cargo status drives the billing while a departure is
usually made against a release order that already says what is inside.

**Count what is already there before anyone meets the rule.** It reads what is
submitted, so an existing empty-with-a-seal movement is refused the first time
somebody saves it from the edit screen:

```sql
SELECT movement_type, COUNT(*) FROM gate_movements
WHERE cargo_status = 'empty' AND seal_no IS NOT NULL AND seal_no <> ''
GROUP BY movement_type;
```

The fix is in the same form — clear the seal, or set Laden — and clearing it now
works, which it did not before: `updateMovement` built its payload through a
null filter, so a blank seal was read as "not submitted" and the stored seal
survived a save that reported success.

Two rules reach the edit screen for the first time in this change. The laden
rule (`require_seal_for_laden`) was enforced at both gates and not there, so it
could be stepped around by saving a movement and then editing it.

### Correcting an equipment type picked wrongly at the gate

No migration, no seeder. One permission, and one manual grant.

```bash
php artisan permissions:sync --dry-run    # expect yard.equipment-type-change
php artisan permissions:sync
php artisan view:clear && php artisan route:clear && php artisan config:clear
chown -R nginx:nginx storage bootstrap/cache
systemctl restart php-fpm
```

Then grant **Yard Gate Operations → Equipment type change** in *Settings → Roles
& Permissions*, to the roles that should hold it. It is separate from
`movement-edit` on purpose: this one reaches the container master and re-prices
every unbilled stay, which editing a movement does not.

Do **not** run `RolePermissionSeeder` — see the warning near the top of this
file. `permissions:sync` is additive and is the whole automated part.

An edit icon appears beside **Size / Type** on a gate-in movement. It opens a
modal that checks the correction before offering to apply it, and refuses when:

| Refused because | |
| --- | --- |
| Storage & Handling, Storage, or a washing line on a repair estimate exists for the cycle | those were priced from the old size |
| The change crosses the reefer boundary and plug sessions exist for the visit | `GP → RF` changes what the box *is*, not what it costs |

Applied, it writes the container master, the gate-in and the paired gate-out, in
one transaction, with the before and after on the audit trail. Nothing else:
`yard_storage` carries no equipment columns, and an unbilled stay re-prices by
itself the next time a bill is previewed, because storage resolves the type from
the master.

**Two doors closed in the same change.** `updateMovement` accepted
`equipment_type_id` and rewrote the movement's size from it — no form posted it,
nothing checked whether the visit had been billed, and the container master was
left behind. And the Container Master screen changed the same field freely, with
no billing check and no movement sync, so a master and its own movements could
silently disagree. That screen now redirects the operator to the gate-in for a
container that has movements; a container that has never been to the gate is
still freely editable.

### Gate-out reads cargo status and seal from the visit (migration 000322)

Phase 1 of `docs/architecture-gap-plan.md`. One migration, no seeder, no
permission, no manual UI step.

```bash
php artisan migrate --force        # 000322 — gate_movements.seal_change_reason
php artisan view:clear && php artisan route:clear && php artisan config:clear
chown -R nginx:nginx storage bootstrap/cache
systemctl restart php-fpm
```

**What changes at the gate.**

- **Laden / Empty is read from the visit.** Gate-out used to read it from the
  container master, which gate-in writes once and the movement edit screen
  never reaches. So a gate-in corrected on the edit screen (Empty → Laden, or a
  seal added) still left under the old values. Gate-out now reads the arrival
  movement, or the cargo transfer since, through `App\Support\ContainerVisitState`.
  A box with no recorded arrival still falls back to the master.
- **The seal is pre-filled** from the gate-in, marked *From Gate In …*.
- **A different seal needs a reason.** If the clerk changes the seal, the form
  asks *Reason the seal is different*. The save refuses without one. The reason
  is stored on the departure (`seal_change_reason`), printed on the gate pass
  under the seal, and written to the audit trail as *Seal changed at gate-out*.
  Retyping the same seal in another case or with spaces is not a change. Giving
  a seal to a box that arrived without one needs no reason.
- **The movement edit screen** can now record a *No-seal reason*. Before, an
  Empty → Laden correction on a box with no seal was a dead end when
  `require_seal_for_laden` is on. On a gate-out, changing the seal away from
  the arrival's asks for the same reason as the gate.

Condition, grade and yard location are still read from the master. Each is
changed mid-visit only there today (repair, yard shift, master edit), and they
move to the job in Phase 3.

**After deploying, run the report** (read-only; there is no `--fix`):

```bash
php artisan movements:cargo-mismatch                      # every visit
php artisan movements:cargo-mismatch --since=2026-10-01
php artisan movements:cargo-mismatch --container=FFAU6736115
```

It lists visits whose departure's Laden / Empty disagrees with the arrival,
with the cargo-status edits from the audit trail. On the reference copy of live
(24 Nov 2026) it lists **15**, including FFAU6736115, CRXU9897525, ONEU7537739
and EGSU8156383. Someone who knows the boxes decides which end is wrong and
corrects it on the movement edit screen. Where a CODECO went out for the
departure, re-send it. The *CODECO* column reads `codeco_exported_at`, which is
not set on any of the 15, so check the EDI log as well.

### Containers found by their record, not their number text (Phase 8a)

No migration, no seeder, no permission, no manual step. Code only.

```bash
php artisan view:clear && php artisan route:clear && php artisan config:clear
systemctl restart php-fpm
```

Nothing changes on screen. Container Inquiry and the M&R status used to collect
a box's movements, surveys, estimates, work orders and invoices by the number
text, so a box whose number was changed on the Container Master read as two
boxes: a visit that never closed and a departure with no arrival. They now go
through `container_id`, which every one of those rows carries (none is missing
on live). Exact lookups at the gate, OCR and the Container Master go through one
resolver, `App\Support\ContainerNumbers`, where renumbering (8c) will add
former numbers.

### Job life cycle, part 2a (migration 000323)

Phase 2a of `docs/architecture-gap-plan.md`. One migration, one permission
sync with a manual grant, and a backfill to run after reading its report. No
seeder.

```bash
mysqldump --single-transaction -u <user> -p <database> > /root/before-000323-$(date +%F-%H%M).sql
php artisan migrate:status | grep -i pending      # expect only 000323
php artisan migrate --force                       # yard_jobs: awaiting_sub_jobs status, closed_reason
php artisan permissions:sync --dry-run            # expect yard.jobs.complete, yard.jobs.reopen
php artisan permissions:sync
php artisan view:clear && php artisan route:clear && php artisan config:clear
chown -R nginx:nginx storage bootstrap/cache
systemctl restart php-fpm
```

**Grant the new permissions** under *Settings → Roles & Permissions →
Yard Jobs*: **Complete** (complete or cancel a job) and **Reopen**. Give them
to the roles that should close jobs by hand. Until granted, only Administrator
and System Administrator can do it. Holding *Edit* alone no longer completes a
job. Do **not** run `RolePermissionSeeder`.

**What changes:**

- **Gate-in** saves the container, the movement, its job and its stay together,
  or nothing. Before, a failed job creation was only logged and left a movement
  with no job. The stay now carries its job (`yard_storage.yard_job_id`).
- **Final gate-out completes the main job**, dated at the departure, with
  *How it closed: Final gate-out <EIR>* on the job. If a lease-in or rental
  beneath it is still open, the job becomes **Awaiting Sub Jobs** instead, and
  completes itself when the last one closes. The gate-out is never blocked.
  The Gate Out form lists the open sub jobs before confirming.
- A **rental departure** does not complete anything: the box is out on a round
  trip.
- **Deleting a final gate-out** reopens the job it completed.
- **Completing or cancelling a job by hand is refused while any job beneath it
  is open**, and **reopening is refused once anything is billed** against it.
- **A lease cannot be off-hired while a letting under it is still open.** The
  screen names the open rental; off-hire it first. Before, the lease closed and
  the rental's job was left open forever.
- **A lease on a box that has already left the yard** (the final gate-out
  went ahead with the lease open) is off-hired **on or before the departure
  date**; the screen defaults the date to it and says why. The line's storage
  then resumes from the off-hire and **ends at the departure**. Before, the
  off-hire opened a resumed storage row with no end date, billing a box that
  was gone.
- **On-Hire In (new lease)**: picking a container shows its visit (gate-in,
  EIR, days, visit customer), its main job and sub jobs, the storage and how
  far it is invoiced, and the job number the lease will get. The lessor
  defaults to the visit customer (a different one is warned about). **Refused:**
  already leased, rented out, not in the yard, a main job that is not Open / In
  Progress, or any open sub job; an on-hire date in the future, before the
  gate-in, or inside storage already invoiced (backdating otherwise allowed).
  A laden box is warned about only. Boxes in repair or reserved are now listed.
  A lease after a returned rental now sits under the main job, not the old
  rental. *Expected Off-Hire* is on the form.
- **Cancelling a rental** cancels its job.
- **New sub jobs are numbered under their main job**: `CCD-ER-00571/LH1`,
  `CCD-ER-00571/RL1`. Main jobs and the 11 existing sub jobs keep their
  numbers.

**Then the backfill** (on live, every main job is still open, including those
for boxes that left months ago):

```bash
php artisan jobs:close-ended-visits           # report: what would be completed / marked waiting
php artisan jobs:close-ended-visits --fix     # after reading it
```

On the reference copy of live (24 Nov 2026) the report showed 1,680 to
complete, 1 to mark awaiting, 374 still in the yard, and 9 jobs with no gate-in
(their gate-in movement was deleted; cancel them by hand on the job screen).

### Hire terms on leases and rentals (Rules 6.5 – 6.7)

Code only: **no migration** (the columns and `hire_rate_tiers` came with
000313 / 000314), **no seeder, no new permission**. One data step after the
deploy, report first.

**What changes:**

- **On-Hire In** and **Rent Out** have a *Hire Terms* section: currency, rates in
  order (monthly or daily, each for a number of months or days, the last
  open-ended), how a part month is charged, and a price check worked out by
  the same code that bills. Optional when the agreement is made; a lease or
  rental without terms shows a warning and can take them later from its own
  screen. Entering or changing terms uses the existing *Create* permission
  (`yard.lessor-hire.create` / `yard.hire.create`).
- **The lessor's terms and each customer's terms are separate** (Rule 6.6). A
  rental never inherits the lease's rates.
- **A lease's terms lock** once the lessor has billed against it.
- **Job P&L**: the lease's cost and the rental's revenue build up daily from
  their terms, less what has been invoiced, in LKR at the day's exchange rate,
  with the original amount and rate beside it (e.g. *LKR 37,800.00*, *USD
  126.00 @ 300.00*). A missing exchange rate is shown, not treated as 1.
- **Per-Diem Rate** is gone from the lease form. Existing per-diem rates still
  accrue until converted.
- **Container Hire Charges** (Finance → Payables) can now price leases, because
  their tiers can finally be entered.

**After the deploy:**

```bash
php artisan leases:per-diem-to-tiers          # report: leases with only a per-diem rate
php artisan leases:per-diem-to-tiers --fix    # one open-ended daily tier each, base currency
```

**Manual step:** under *Finance → Exchange Rates*, make sure a current rate
exists for every currency used in hire terms (e.g. USD → LKR).

### Rent Out: only yard-owned and leased-in boxes (Rule 6.4)

Code only: **no migration, no seeder, no new permission.** One manual check
before the deploy, report only.

**What changes:**

- **Rent Out → New Rent Out** lists only boxes the yard may let: held under an
  active **On-Hire In**, or **yard-owned** (the Container Master's owner is the
  Company Settings *Internal customer*). A shipping line's box on an ordinary
  stay is no longer offered, and the save refuses it.
- Picking a box shows where it comes from (lease and lessor, or yard-owned), the
  job the rental will sit under, its sub jobs, storage invoiced-to, and the
  sub-job number to be created. Blockers disable the Rent Out button.
- **Refused:** a laden box (a rental goes out empty); a box already rented out;
  a parent job that is not open or has open sub jobs; a yard-owned box with no
  open stay; an on-hire date in the future, before the lease start (or the end
  of its last rental), or inside storage already invoiced.
- **Hire Customer is required.** The *Internal Use* option is gone: every rental
  has a customer and so a sub job. The yard using its own box is a Cargo
  Transfer.
- The screens say *New Rent Out* / *Rent Out* instead of *New On Hire*.

**Before the deploy (report only):** active rentals the new rule would have
refused, so they can be reviewed. Nothing is changed by it.

```sql
SELECT ch.id, c.container_no, ch.on_hire_date, owner.name AS owner, renter.name AS renter
FROM container_hires ch
JOIN containers c          ON c.id = ch.container_id
LEFT JOIN customers owner  ON owner.id = c.customer_id
LEFT JOIN customers renter ON renter.id = ch.hire_customer_id
WHERE ch.status = 'active'
  AND ch.lessor_on_hire_id IS NULL
  AND NOT (c.customer_id <=> (SELECT internal_customer_id FROM company_settings LIMIT 1))
  AND (owner.code IS NULL OR owner.code <> 'SELF');
```

Existing rentals keep working (off-hire and cancel are unchanged).

**Manual step:** for yard-owned boxes, set *Settings → Company → Internal
customer* and make that customer the owner on each box's Container Master.

### M&R codes: IICL Equipment Code Standards, Phase 1 (migration 000324)

**Needs:** a migration (000324), **no seeder**, no new permission. One data
command after the deploy, report first. Plan: `docs/mr-cedex-plan.md`.

**What changes:**

- `mr_codes` gains `is_iicl` and `iicl_revision`; new tables
  `mr_code_families` (which equipment a code applies to: DV, OT, PW, RB, RM)
  and `mr_code_combinations` (IICL's allowed component → damage → repair).
- The IICL codes are loaded **inactive**: no survey, estimate or rule screen
  offers them until Phase 2 retires the old codes. Nothing users pick changes.
- *Setup → M&R Codes*: IICL badge, *Applies to* column, filters (search,
  standard, equipment, status). An IICL code's name can be edited, not its
  code, and it cannot be deleted (deactivate it instead).
- Equipment types are not touched.

**After the deploy:**

```bash
php artisan migrate --force                 # 000324
php artisan mr-codes:import-iicl            # report: 424 components, 40 damage, 45 repair, 6,282 combinations
php artisan mr-codes:import-iicl --fix      # load them (inactive)
```

The report names one collision, left alone on purpose: component `FLB` (ours
"Floor Board", IICL "Laminated planks"). Phase 2 resolves it.

Re-running the import is safe; a new IICL revision is extracted with
`mr-codes:iicl-extract` and imported the same way (`database/data/iicl/README.md`).

### M&R codes: switch to IICL / CEDEX, Phase 2 (no migration)

**Needs:** no migration, **three seeders** (named below, after the commands),
no new permission. Two data commands, each report first, and an M&R status
reconcile. Apply after Phase 1 (migration 000324 and `mr-codes:import-iicl --fix`).
Plan: `docs/mr-cedex-plan.md`.

**What changes:**

- **All surveys, estimates and work orders are deleted** (the yard confirmed
  they are test data), with their documents and photos, approvals and
  estimate portal links. Containers, gate movements, jobs, tariffs and other
  masters stay.
- **Location** is now the ten ISO 9897 faces: L, R, F, D, T, B (floor),
  U (underside), I, E, X (whole container).
- **Component, damage and repair** are the IICL codes only; the yard's old
  codes are deleted. Material and responsibility are unchanged.
- **Rules** (assessment rules, charge mappings, category mappings, tariff
  rules) are cleared and re-created on the IICL codes by the seeders.
- A CEDEX string writes a face as the whole face: `DXXX/PAA/DT/GS`.
- The survey → estimate import maps IICL repair codes to the estimate's
  repair type (`RP` replace, `WD`/`SN`/`IT` weld, `GS` straighten, `PS` paint,
  `WW`/`SC`/`CC` clean...).

**On live, after `git pull` and the cache clears, in this order:**

```bash
mysqldump --single-transaction <db> > ~/backup-before-mr-cedex.sql   # and back up storage/ and public/
php artisan mr:purge-transactions            # report
php artisan mr:purge-transactions --fix
php artisan mr-codes:align-cedex             # report: old codes, rules to clear
php artisan mr-codes:align-cedex --fix
php artisan db:seed --class=MrCodeChargeMappingSeeder --force
php artisan db:seed --class=RepairCategoryMappingSeeder --force
php artisan db:seed --class=DamageAssessmentRuleSeeder --force
php artisan containers:reconcile-mr-status   # report
php artisan containers:reconcile-mr-status --fix
php artisan cache:clear
```

`mr:purge-transactions` refuses while any repair invoice is past draft or
posted. `mr-codes:align-cedex` refuses while any record still uses an old code.

**Tariff rules:** `align-cedex` clears every M&R tariff rule (headers stay).
Simple rules are no longer priced from 000332 on, and `MrTariffSeeder` (the
sample rows) is gone: load the yard's tariff with `mr-tariff:import`. The old rules are listed in the review workbook
(`E:\CYMS DEPLOYMENTS6-11-25_M&R CEDEX - mapping for review`).

### Survey: one module, and damages measured by unit (migrations 000325, 000326)

**Needs:** two migrations, **no seeder**, no new permission. Apply after the
M&R Phase 2 folder (its purge empties the survey tables first, so nothing old
has to be converted).

**What changes:**

- **Inquiry → Survey.** The old Inquiry screens (`/inquiries`) are removed;
  Surveys was already the same module under a second name. Links on the
  dashboard, estimates, user profile and yard page now open Surveys. 000325
  renames `inquiries` → `surveys`, `inquiry_checklists` / `inquiry_photos` →
  `survey_*`, the `inquiry_no` / `inquiry_type` / `inquiry_id` columns, and the
  class names stored in documents, file assets, audit log, approvals and
  portal links. *Container Inquiry* is a different screen and keeps its name.
- **Measuring a damage.** The survey's *Dim. L / W* column is gone. A
  **Measure** column (Pieces, Linear ft, Inches, Sq ft) is chosen per damage,
  suggested from the M&R tariff for the component and repair, and the figure
  goes in **Qty** (pieces whole, inches whole or half). 000326 adds
  `measure_unit` to damages and to estimate, work-order and repair invoice
  lines, makes the estimate unit price 4 decimals, and adds linear feet to the
  tariff units.
- **Estimate pricing.** The survey → estimate import prices each damage in
  the tariff's unit: the slab tariff item first, then the simple rule;
  linear feet and inches convert, any other mismatch is shown on the line and
  left unpriced. The breakdown (labour + material + ancillary) is the line
  total.
- **Fixed: "Get Rate" overcharged.** A slab price for a quantity was stored
  as the unit price and multiplied by the quantity again. The unit price is
  now total ÷ quantity. Estimates already saved with that error are not
  changed by the deploy; on live the survey and estimate data is purged in
  Phase 2 anyway.
- **Settings:** the *M&R Dimension Input Unit* option is removed.

**On live:**

```bash
php artisan migrate --force        # 000325 rename, 000326 measure unit
php artisan view:clear && php artisan route:clear && php artisan cache:clear
```

### Survey per gate-in movement, with its job and party (migration 000327)

**Needs:** a migration, **no seeder**, no new permission. Apply after the
Survey folder (000325, 000326).

**What changes:**

- **New survey:** the picker lists each in-yard box with its **current gate-in**:
  date, days in yard, the job it arrived under (marked *sub job* for a rental
  return), its purpose and the party at the gate; search by container number.
- **On picking a box**, a panel shows the gate-in (date, EIR), the job the
  survey will sit under and, for a sub job, its main job with a note that the
  survey is for the sub job; the survey's customer; earlier surveys of the
  same gate-in.
- **The survey's customer is the party at the gate**: on a rental return the
  **renter** (the rental job's customer), so its estimate bills the renter.
- **Refused:** a box not in the yard, an earlier gate-in than the current one,
  a main job that is closed, an inspection date before the gate-in or in the
  future. **Warned only:** a second survey of the same gate-in, a job type not
  marked for surveys, a laden box.
- **The link is stored** (`surveys.gate_movement_id`). Before, nothing linked a
  survey to its gate-in, so the gate-in delete check, the equipment-type
  correction and the billing-cycle repair check never saw a survey; they do
  now. `gate_movements.survey_id`, never written, is dropped (its values, if
  any, are copied first).
- **Survey view and edit:** the gate-in with its date, and *Sub job … of …*
  when the survey belongs to a sub job.
- The survey screen loads in a few queries instead of about three per box.

**On live:**

```bash
php artisan migrate --force        # 000327: surveys.gate_movement_id, backfilled
php artisan view:clear && php artisan route:clear
```

### Survey: earlier gate-ins of the visit, existing surveys, wider search (no migration)

**Needs:** code and views only. No migration, no seeder, no new permission.
Apply after *Survey per gate-in* (000327).

**What changes:**

- **Earlier gate-ins of the same visit are listed** while they have no survey:
  a box that arrived for the line, was leased in, rented out and returned has
  two gate-ins under one main job. The earlier one is marked *Earlier gate-in ·
  before {date}* and can be surveyed for the line (its job and party), with an
  **inspection date no later than the day the box next left the yard**: an
  inspection after the rental cannot describe the box as the line returned it.
  Once surveyed it drops off the list. A gate-in of an **earlier visit** (a
  closed or different main job) is refused.
- **A gate-in that already has surveys** stays listed with a *Surveyed* badge;
  the panel lists each with **Open** and, while open or in progress,
  **Continue editing**. Picking a survey type that gate-in already has asks
  *Continue SRV-… instead?* A new survey can still be made (warning only).
- **Search** matches the container number, the job number (a sub job's number
  carries its main job's) or the party.
- The Survey, Rent Out, On-Hire In and Gate Out pickers show the picked box
  with the option's badges, on one line (separate folder, views only).
- Menu: Surveys moved under *Operations → M&R*, before Repair Estimates
  (separate folder, view only).

**On live:** `php artisan view:clear` after the pull.

### M&R Phase 3: four-character damage location (migration 000328)

**Needs:** a migration, **no seeder**, no new permission. Apply after the
Survey "earlier gate-ins" folder.

**What changes:**

- **Survey damage rows:** *Location* is the ISO 9897 code (face, row,
  section from the door end), e.g. `RB23` right side bottom half sections
  2-3, `DH2N` door high position 2, `IXXX` interior. Type it, or click the
  grid button: face → row → sections on a strip sized to the box (5 on a
  20', 10 on a 40'/45', 4 positions across an end), one click for a section,
  two for a range, *XX* for the full length. The plain description shows
  under the field, or the error in red; the save checks it again.
- **Pull From Rules** gives the rule's face as the whole face (`DXXX`);
  narrow it to row and section.
- The location is carried survey → estimate → work order → repair invoice
  (`location_cedex`) and shown on the survey view and PDF, the estimate's
  damage list, the work order and the customer portal. The CEDEX string
  (`cedex_code`) now starts with it (`RB23/PAA/DT/GS`).
- `location_code_id` keeps the face, set from the first letter, so the
  assessment rules, tariffs and reports that work on faces are unchanged.
- `damages.location`, an old enum that every damage silently filled with
  `floor`, becomes nullable and stays unused.

**On live:**

```bash
php artisan migrate --force        # 000328
php artisan view:clear && php artisan cache:clear
```

### M&R Phase 4: code search, narrowing, combination warnings, quick entry (no migration)

**Needs:** code and views. No migration, no seeder, no new permission.
Apply after M&R Phase 3 (000328).

**What changes (survey new and edit, damage rows):**

- **Component, Damage and Repair** are searched on the server as you type:
  by CEDEX code (`PAA`) or name (`panel`), only from the box's IICL
  equipment family (from its equipment type: reefer → reefer box +
  machinery, open top → open top, GP / HC → dry van; flat rack and tank →
  every code), in that family's wording (`PAA` reads *Subfloor* on a
  reefer). On a reefer, components are marked *Box* or *Machinery*.
- **Narrowing:** after the component, Damage lists *Allowed by IICL* first;
  after component and damage, Repair does the same. Other codes stay
  pickable under *Other codes (not an IICL combination)*.
- **Warn, never refuse:** a row outside IICL's combinations gets a yellow
  note; after saving, a warning names those rows.
- **Pull From Rules** lists only the rules IICL allows for the box's
  equipment (a dry box: all 1,749; a reefer: the 1,108 that fit a reefer
  box plus 9 machinery); *Include rules outside this box's IICL codes*
  adds the rest, marked. Search matches word by word (`PAA DT`); the
  component and damage filters search the box's codes.
- **Open top** uses dry-van plus open-top codes (IICL's open-top list
  holds only the open-top parts).
- **Quick entry** above the table: `RB23 PAA DT GS 2 lft` (location
  optional, then component, damage, repair, quantity and measure) fills a
  row; Enter adds it. Problems are listed; what was read is kept.

- **Speed:** the screen loads the box's codes and combinations once
  (`surveys/codes/catalog`) and searches in the browser: no request per
  keystroke.
- **Fixed:** the first damage row's pickers showed *No results found*: the
  layout's global `$('.select2').select2()` stacked an empty widget on them.
  It now matches only `<select class="select2">`.

**On live:** `composer dump-autoload` (new classes), then
`php artisan route:clear && php artisan view:clear`.

### App-wide tooltips (no migration)

**Needs:** the layout and one survey partial. No migration, seeder or
permission. Apply after M&R Phase 4.

**What changes:** every `title=""` in the app (about 400 in the screens, plus
ones pages add while you work) now shows as one styled tooltip on hover (dark
slate, small text, wraps, short delay) instead of the browser's plain box. One
at a time; hidden on click or scroll; a title a page changes (a picker, the
location description) shows fresh. Tooltips a screen started itself (customers,
dashboard, container inquiry) use the same style and placement. Bootstrap's
default placement was hundreds of pixels off on these pages; it is fixed for
every tooltip and popover.

**On live:** `php artisan view:clear`.

### Survey: severity chips, Pull From Rules filters instantly (no migration)

**Needs:** code and views. No migration, seeder or permission. Apply after
App-wide tooltips.

- **Severity** on the damage rows shows as the rules list's coloured chip
  (Severe red, Moderate amber, Minor grey); no search, no clear.
- **Pull From Rules** loads all rules once (`surveys/codes/rules`, in the
  background when the container is picked) and filters in the browser: the
  search box, CEDEX box, filters and IICL switch answer at once instead of one
  server request per keystroke.

**On live:** `php artisan route:clear && php artisan view:clear`.

### M&R Settings: show or hide damage severity (migration 000329)

**Needs:** a migration, **no seeder**, a **new permission** (`settings.mr`
view / edit: run `permissions:sync`), and optionally granting it to an M&R
role under *Settings → Roles & Permissions*. Apply after the Survey severity
chips folder.

**What changes:**

- **Settings → M&R Settings** (Admin and System Administrator; others with
  `settings.mr.view` / `.edit`): **Show damage severity**, on by default, so
  nothing changes until it is switched off. Changes are written to the audit
  log.
- **Off:** the Severity column is hidden on the survey's damage rows and in
  Pull From Rules (a pulled rule sets no severity), and severity is left out
  of the survey view, the survey PDF and the estimate. New damages are saved
  without one (`damages.severity` becomes nullable). Damages already graded
  keep their grade, also when a survey is edited while off. The assessment
  rules keep their default severity. The customer portal, emails, work orders
  and invoices never showed severity.
- The survey PDF shows "-" (not a made-up "Minor") for a damage without one.

**On live:**

```bash
php artisan migrate --force          # 000329
php artisan permissions:sync --dry-run && php artisan permissions:sync
php artisan cache:clear && php artisan route:clear && php artisan view:clear
```

### Survey: the damage location may be the face alone (no migration)

**Needs:** no migration, seeder or permission; code and `view:clear`.

A surveyor can type only the face (`R`) in Location, pick only a face in the
location picker, or start a quick-entry line with one (`L PAA DT GS`). It is
saved as the face only (`location_code_id`, no `location_cedex`), like damages
made before Phase 3, and reads as the whole face (`RXXX`) on the survey view,
PDF, estimate, portal and work order, so the CEDEX string stays four
characters.

### M&R Phase 6: reefer assessment rules (no migration)

**Needs:** no migration, no permission; **a command** (`mr-rules:add-iicl`,
report then `--fix`), not a seeder. Code, then `composer dump-autoload` (new
classes).

**What changes:** one assessment rule for each IICL reefer-box (RB) and
reefer-machinery (RM) combination that has no rule yet: about **3,180** new
rules (RB 672, RM 2,508) beside the 1,749 dry-van ones; 1,108 reefer-box
combinations are already dry-van rules. Pull From Rules on a reefer box then
offers 4,289 rules, on a dry van still 1,749 (the reefer ones are behind
*show all*).

- Faces: machinery on **F** (front end); T-floor parts on B, door gaskets on
  D, markings on E, gen-set socket and front baffle support on F; parts on
  several faces have none (the surveyor gives it).
- Severity by repair, as for dry van; new reefer repairs: air clean, inspect,
  running test, pre-trip, pickle, test / calibrate are minor; rebuild severe;
  the rest moderate (recharge, refit, rewire, re-foam...). A rule of thumb,
  editable per rule.
- Names in the reefer wording of IICL; description `IICL RB …` / `IICL RM …`.

The command never changes or deletes a rule, and skips a combination that
already has one (active or not), so hand edits survive and a second run adds
nothing. **Do not** use `DamageAssessmentRuleSeeder` on live for this: it
deletes and rebuilds every rule (it now builds dry van + reefer, 4,929).

**On live:**

```bash
composer dump-autoload                 # NOT --no-dev
php artisan cache:clear && php artisan view:clear
php artisan mr-rules:add-iicl          # report: RB 672, RM 2508 to add
php artisan mr-rules:add-iicl --fix
```

Check: *Masters → Assessment Rules* shows about 4,929 rules; Surveys → New
on a reefer box → Pull From Rules: *Rules for Reefer box + Reefer machinery*.

### Demo database rebuild: `demo:build` (no migration)

**Needs:** no migration, seeder or permission; code and `composer dump-autoload`
(new classes in `app/Services/Demo`). For the **demo instance only**.

`php artisan demo:build --force` (`--dry-run` first) rebuilds a demonstration
database. It refuses unless the database name contains `demo`.

1. `cyms:reset-transactions --reset-containers`: every transaction cleared.
   The reset now also covers leases, rate tiers, cargo transfers, holds,
   bookings, gate-check reviews, PTI inspections, OT receipts, general
   invoices, and the `file_assets` rows of cleared uploads (company, user and
   customer files kept).
2. The old customers, containers, drivers, storage / handling tariffs and
   exchange rates are deleted.
3. M&R switched to IICL / CEDEX: `align-cedex --fix` and the rule, mapping
   and sample tariff seeders.
4. Fresh masters: 14 fictional Sri Lankan parties (e-mail on example.com),
   tariffs, daily USD → LKR rates, two bank accounts.
5. From `--from` (default 1 Aug 2026) to now, `--boxes` (default 140) plus 16
   hire boxes are played through the app's own routes, each step at its date:
   gate in / out, surveys on IICL codes, estimates, approvals, work orders,
   QC, repair invoices, reefer plug-in / temperature logs / plug-out, leases,
   rentals, returns, off-hire, month-end storage & handling invoices, issue
   (posting to the GL) and receipts.

E-mail goes to a null transport, nothing is broadcast, outside HTTP is faked,
and nothing is uploaded, so neither the SMTP account nor Dropbox is reached.
The same `--seed` gives the same story.

The demo's roles do not hold every permission: the run lists the steps the
System Administrator did instead (issuing invoices, receipts by the billing
clerk).

### Estimate safeguards, R0 (migration 000330)

> **Do not deploy on its own.** It goes out in one release with the rest of
> the survey and estimate changes (`docs/estimate-iicl-plan.md`, decision 9).

**Needs:** a migration, **no seeder**, **no permission**, no manual UI step.
`composer dump-autoload` for the new classes. Deploy the code and the migration
together: every approval writes the new `line_snapshot` column.

**What changes** (why: `docs/estimate-iicl-plan.md`, sections 2 and 8):

- **Only lines the customer approved** go to work orders, repair invoices and
  periodic repair billing. **Partially approved** estimates can now have them.
- **The invoice is the approved amount.** Saving refuses a line whose quantity
  x unit price disagrees with its breakdown. When a line has a breakdown, its
  unit price is read-only and is changed in the breakdown.
- **Approve and reject** (portal and staff) work only while the estimate is
  *Sent* or *Under Review*, so staff send an estimate before recording its
  approval. Staff decisions are logged per line. On the portal, *Approve
  Remaining Lines* leaves out lines already refused, and *Reject Estimate* also
  declines lines approved earlier.
- **Editing:** Draft, Sent, Returned or Rejected only, never with a work order
  or invoice. An estimate that holds decisions cannot be deleted.
- A refused line goes on a **new estimate of the same survey**. What is already
  approved is left out of the import and refused at save.
- Estimates can be saved in EUR, GBP and AUD. The survey shows *Estimate Sent*
  only once the estimate is sent. The estimate's box must match its survey's.

**Before deploying**, this lists rejected lines already on a work order or an
invoice. Nothing changes them, so review each one (read-only):

```sql
SELECT e.estimate_no, l.id AS line_id, l.component, l.line_amount,
       (SELECT COUNT(*) FROM work_order_lines w WHERE w.estimate_line_item_id = l.id) AS on_work_orders,
       (SELECT COUNT(*) FROM repair_invoice_lines r WHERE r.estimate_line_item_id = l.id) AS on_invoices
FROM estimate_line_items l JOIN estimates e ON e.id = l.estimate_id
WHERE l.approval_status IN ('rejected', 'amended')
HAVING on_work_orders > 0 OR on_invoices > 0;
```

**On live:**

```bash
composer dump-autoload                       # NOT --no-dev
php artisan migrate:status | grep -i pending # 000330
php artisan migrate --force
php artisan cache:clear && php artisan view:clear
```

**Rollback:** `migrate:rollback --step=1` drops the line copies saved with
decisions. It refuses, changing nothing, if any estimate uses a currency the
old column cannot hold.

### Survey damage sizes and "Dimensions required?", R1 (migration 000331)

> **Same single release as R0 above.** Do not deploy on its own.

**Needs:** a migration (it also converts existing damages), **no seeder**, **no
permission**, `composer dump-autoload`. Optional, in the app: *Settings → M&R
Settings → Dimensions required by default* (off).

**What changes** (`docs/estimate-iicl-plan.md`, section 9):

- Each damage row has a **number** and the **size of one**, with its total. A
  size in feet, inches or square feet must now be entered (it used to start
  at 1). Prices do not change.
- **Dimensions required? Yes / No** on the survey. Yes asks for length and
  width, in feet, on square-feet damages and works out the area. It locks once
  the survey has an estimate.
- Quick entry also takes `2x3 lft` (two of 3 ft).
- Editing a survey keeps its damage records. A damage approved on an estimate
  cannot be removed from the survey.

A survey page opened before the release still saves a **new** survey. Editing
one from such a page replaces its damages, as before, and is refused if any of
them is approved, so **ask users to reload open surveys after the release**.

**After migrating** (read-only; expect 0):

```sql
SELECT COUNT(*) FROM damages WHERE ABS(quantity - repeats * COALESCE(size, 1)) > 0.005;
```

A row it finds was saved before pieces had to be whole numbers (e.g. 1.5
pieces). Its total is unchanged until the survey is next saved.

**Rollback:** `migrate:rollback --step=1` drops the number, the size and each
survey's choice. Totals stay in `quantity`.

### M&R tariff, pricing and default rates, R1 (migrations 000332 and 000333)

> **Same single release as R0 above.** Do not deploy on its own.

**Needs:** two migrations, a **data command** (`mr-tariff:import`, report
first), **one seeder** (`WashingTariffSeeder`, **only from this release on**: it
used to overwrite the yard's washing rates), **no permission**, `composer dump-autoload`, and manual steps in
*Setup → Tariffs → M&R*. **Do not run `MrTariffItemSeeder`.**

**What changes** (`docs/estimate-iicl-plan.md`, section 12):

- The yard's tariff (249 workbook items) and 77 default reefer machinery prices
  replace the 88 sample items. Old tariffs
  are switched off, not deleted. Existing estimates keep their prices.
- Simple rules are no longer used. Items price survey damages by component,
  repair, box and location, or are picked by hand with *Choose item*.
- **For rails, headers, sills and corner posts, record the location**: both face
  and row for rails, headers and sills; the front or door face for corner posts.
- Labour rates are set on the tariff page: a general rate, and rates for
  individual customers. Without a rate, nothing with labour hours is priced by
  size.
- **92 items and the labour rate are defaults, not agreed prices**
  (`docs/estimate-iicl-plan.md`, section 13). They are used and marked
  *Default*. Review them in *Setup → Tariffs → M&R* (filter *Default prices*),
  **starting with reefer machinery**, before estimates are sent to customers.

**Before the import, settle with the yard** (section 12, *Still open*): the
labour rate and the component matches if possible (`--details` lists them). What
is not settled goes in as a default, to change later.

**Check for tariffs entered by hand** (read-only). The import switches off every
active general tariff, and every customer tariff with no items, **including one
with only simple rules**:

```sql
SELECT h.id, h.name, h.customer_id, h.is_active,
       (SELECT COUNT(*) FROM mr_tariff_items i WHERE i.mr_tariff_header_id = h.id) AS items,
       (SELECT COUNT(*) FROM mr_tariff_rules r WHERE r.mr_tariff_header_id = h.id) AS rules
FROM mr_tariff_headers h;
```

**On live, after the migrations** (the IICL codes must already be in use):

```bash
php artisan mr-tariff:import --details                          # report: read it first
php artisan mr-tariff:import --fix                              # 3.50, marked as a default
# or, with a rate the yard has agreed:
#   php artisan mr-tariff:import --labour-rate=<rate> --fix

# Washing: adds missing steam and chemical rates; changes none. Check this
# release's seeder is the one on the server first (expect a match):
grep -c "NEVER changes an existing rate" database/seeders/WashingTariffSeeder.php
php artisan db:seed --class=WashingTariffSeeder --force
```

Then, in *Setup → Tariffs → M&R*, add the customer labour rates, and change or
confirm the defaults. Check the new rates in *Setup → Tariffs → Washing* too. Ask users to reload any open estimate pages.

**Rollback:** switch the old tariff on and the new one off on the tariff page.
That does not bring back the old pricing: simple rules stay unused, and the 88
sample items have no component or repair, so they are only picked by hand.
`migrate:rollback --step=2` also drops the default marks, labour rates on
tariffs, flat prices and item limits. Flat-price items are then left with no
price. It keeps the items, so roll back the code with it. Customer labour
rates and washing rates stay.

### The new estimate screen, versions and Revise, R2 (migration 000334)

> **Same single release as R0 above.** Do not deploy on its own. Where this
> differs from the R0 notes, this is right.

**Needs:** a migration (it also fills in the new fields on existing lines),
**no seeder**, **no permission** (*Cancel* uses the existing estimate delete
permission), `composer dump-autoload`. No manual step.

**What changes** (`docs/estimate-iicl-plan.md`, section 14):

- **One screen** for new and edit. Each line has a location, component, damage,
  repair, number, size, hours, labour rate and material. Repair type, unit price
  and ancillary are no longer entered. *New Estimate* from the list asks for a
  survey or container first.
- **The server sets every price**, using the tariff for the estimate date. A
  changed tariff price needs a reason. *Choose item* replaces *Get Rate* and
  sets the item on the line. *Import from Survey* adds what is missing and leaves
  the lines already there.
- **A draft can be saved incomplete, but not sent.** Each line needs its location
  (a face is enough), component, damage, repair, work category and price.
  Default prices and labour rates are confirmed with a tick when sending.
- **Only a draft can be edited.** Each version sent is kept. *Revise* (with a
  reason) makes the next one. A returned or rejected estimate must be revised
  before it is sent again. *Send the Link Again* keeps the same version.
- **Mark as Sent (no e-mail)** is for sharing the customer's link another way. A
  draft's link now only says the estimate is not ready.
- **Anything that was sent is cancelled (with a reason), not deleted.**
- The survey's status follows its estimates. A box that a survey put in repair
  returns to *In Yard* when its estimate is rejected or cancelled, or the survey
  is deleted, unless other repair work is waiting.

**After migrating** (read-only; expect 0 for both):

```sql
SELECT COUNT(*) FROM estimate_line_items
WHERE ABS(qty - repeats * COALESCE(size, 1)) > 0.005;

SELECT COUNT(*) FROM estimate_line_items WHERE price_source = 'none' AND line_amount > 0;
```

A row the first one finds has an unusual old quantity, such as 1.5 pieces. Its
amount is unchanged until that draft is next saved. Estimates already sent get
their version copy the first time they are decided, revised, cancelled or sent
again.

**Boxes already stuck in repair** (report only; read it before using `--fix`).
It lists every box in repair with no open work order, **including any still
waiting for an estimate or a work order**, so fix only the boxes you have
checked, one at a time with `--container=`:

```bash
php artisan containers:fix-repair-status
```

**On live:**

```bash
composer dump-autoload                       # NOT --no-dev
php artisan migrate:status | grep -i pending # 000330 to 000334
php artisan migrate --force
php artisan cache:clear && php artisan route:clear && php artisan view:clear
```

Ask users to **reload open estimate pages**. One opened before the release
cannot save.

**Rollback:** roll back the code with the migrations. `migrate:rollback --step=1`
drops every kept version, the reasons for revising and cancelling, and each
line's number, size and price details. Amounts stay. **Back up first: the kept
versions cannot be rebuilt.** The step numbers in the R0 and R1 notes count from
their own migration as the newest. For the whole release, count from 000334:
1 = 000334, 3 = down to 000332, 4 = 000331, 5 = 000330.

### The customer's estimate documents, R3 part 1 (no migration)

> **Same single release as R0 above.** Do not deploy on its own.

**Needs:** `composer dump-autoload` for the new class. **No migration, no
seeder, no permission**, no manual step. It uses the PDF package the invoices
already use, so `composer install` is not needed.

**What changes** (`docs/estimate-iicl-plan.md`, section 15):

- The estimate PDF is now a real file. When *Attach the estimate as a PDF* is on
  (the default for new estimates), **it is attached to the e-mail**. That switch
  did nothing before, so e-mails will now be larger.
- The customer's page, approval form and e-mails show IICL codes and sizes, read
  from the version that was sent. Charge codes and other internal details are
  not shown.
- The QR code checks the version it is printed on. Codes already printed show
  the latest version sent, and nothing for an estimate never sent.
- Reminders can be sent only while the customer is deciding.

**After deploying:** open one estimate's PDF and scan its QR code. Then send an
estimate to yourself, and check the attachment and the link's end time, which
names the time zone in `APP_TIMEZONE` (default Asia/Colombo). The PDF's font comes
with the package: no font or folder has to be added (tested without
`storage/fonts`).

**Rollback:** the code only. Kept versions may hold a few more details, which the
earlier code ignores.

### Responsible parties, customer links and authorisation, R3 part 2 (migration 000335)

> **Same single release as R0 above.** Do not deploy on its own: it needs R4
> (below), which invoices each billed customer.

**Needs:** a migration (it also adds codes and converts damages), **no seeder**,
**no permission**, `composer dump-autoload`.

**What changes** (`docs/estimate-iicl-plan.md`, section 17):

- **Every line needs a responsible party, and every party a customer to bill,
  before sending.** Existing drafts need one too. `D` is the yard's own cost.
- **Each billed customer has their own link** and sees, decides and authorises
  only their own lines. Existing links keep working, as the estimate customer's.
- With several parties, staff record one decision at a time. Repairs start once
  every party has decided.
- Photos open from a customer's link only when the estimate includes them.
- Surveys offer IICL's responsibility codes, then *Cargo Damage*, *Unknown* and
  *Not Applicable*. `OWN`, `LSE`, `OPR` and `3PY` become `O`, `U`, `U` and `T`.
  **This is not undone by a rollback**, as `U` comes from two codes.

**Before migrating** (read-only). First, the damages that will be converted.
Then the yard's own codes that use an IICL letter: **expect none, or the
migration stops without changing anything**. Rename any it finds under
*Setup > M&R Codes*:

```sql
SELECT c.code, c.name, COUNT(d.id) AS damages
FROM mr_codes c LEFT JOIN damages d ON d.responsibility_code_id = c.id
WHERE c.type = 'responsibility' GROUP BY c.id, c.code, c.name;

SELECT type, code, name FROM mr_codes WHERE is_iicl = 0 AND (
  (type = 'responsibility' AND code IN ('U','O','D','I','T','J','R','S')) OR
  (type = 'material' AND code IN ('AU','AP','PM','PP','RU','SU','ST','SK','SG','WU','LH','WH','LS','WS')));
```

**After migrating** (read-only; expect `U O D I T J R S CRG UNK N/A`, then any
others the yard has added, and 0):

```sql
SELECT code FROM mr_codes WHERE type = 'responsibility' AND is_active = 1 ORDER BY sort_order;

SELECT COUNT(*) FROM damages d JOIN mr_codes c ON c.id = d.responsibility_code_id
WHERE c.code IN ('OWN', 'LSE', 'OPR', '3PY');
```

**Set the owner on container profiles where it is known** (*Container Master*).
Without it, `O` suggests the visit's customer, who may not be the owner.

**Do not run an older `MrCodeSeeder` after this:** it switches the four old codes
back on. This release's version does not. Ask users to **reload open survey and
estimate pages**.

**Rollback:** roll back the code with it. **The older code ignores who each link
and line belongs to, so any customer's link would show the whole estimate. First
revoke the links of every estimate with more than one party**, and back up.
`migrate:rollback --step=2` (000336 first, then 000335) drops who pays, the authorisations, and whose each
link and signed copy is. It switches the four old codes back on and keeps
IICL's. For the whole release, count from 000336: 1 = 000336, 2 = 000335,
3 = 000334, 5 = down to 000332, 6 = 000331, 7 = 000330. These replace the
numbers in the R2 notes.

```sql
-- Before rolling back: the links to revoke. Review the SELECT, then run the UPDATE.
SELECT t.id, e.estimate_no, t.customer_id FROM portal_tokens t JOIN estimates e ON e.id = t.tokenable_id
WHERE t.tokenable_type = 'App\\Models\\Estimate' AND t.revoked_at IS NULL AND EXISTS (
  SELECT 1 FROM estimate_line_items l WHERE l.estimate_id = e.id
    AND (l.is_yard_cost = 1 OR (l.bill_to_customer_id IS NOT NULL AND l.bill_to_customer_id <> e.customer_id)));

UPDATE portal_tokens t JOIN estimates e ON e.id = t.tokenable_id SET t.revoked_at = NOW()
WHERE t.tokenable_type = 'App\\Models\\Estimate' AND t.revoked_at IS NULL AND EXISTS (
  SELECT 1 FROM estimate_line_items l WHERE l.estimate_id = e.id
    AND (l.is_yard_cost = 1 OR (l.bill_to_customer_id IS NOT NULL AND l.bill_to_customer_id <> e.customer_id)));
```

### Repair invoices by customer, work orders and job P&L, R4 (migration 000336)

> **The last part of the single release that starts with R0.** All of it is
> deployed together, after the checks in each part's notes.

**Needs:** a migration, **no seeder**, **no permission**,
`composer dump-autoload`. An exchange rate for each foreign currency invoiced,
as before.

**What changes** (`docs/estimate-iicl-plan.md`, section 18):

- **Each billed customer has their own repair invoice**, with their own tax
  status, payment terms and authorisation number. The yard's own cost is never
  invoiced.
- **Tax-exempt customers are never charged tax on repairs**, on estimates or
  invoices, whatever the line's tax code. **Check the tax-exempt setting of each
  customer with repairs first** (query below).
- An approved estimate with a cancelled invoice, or a cancelled work order, can
  be invoiced or repaired again. **Some old ones may appear** on *New Repair
  Invoice* and *New Work Order*. Look at these before using them: some may have
  been settled another way.
- Consolidated invoices are posted to each line's job and container, and count
  as billing that job. **Ones already posted are not changed in the ledger**, so
  their revenue stays off the job P&L (second query).
- Invoice lines are 1 x the whole price, with the size in the description.
- A work order's *Edit* screen no longer changes its status. Use its buttons;
  only QC closes it.
- The job P&L and container history show repairs in LKR. **Their repair totals
  go up wherever USD was counted as LKR.**

**Before migrating** (read-only): the tax-exempt customers with estimates, and
the consolidated invoices already posted. Then the old estimates and work
orders that may appear again:

```sql
SELECT DISTINCT c.id, c.name FROM customers c JOIN estimates e ON e.customer_id = c.id WHERE c.tax_exempt = 1;

SELECT i.invoice_no, i.invoice_date, i.currency, i.grand_total FROM repair_invoices i
JOIN invoice_postings p ON p.invoice_type = 'repair' AND p.invoice_id = i.id AND p.status = 'posted'
WHERE i.billing_mode = 'periodic';

SELECT 'invoice' AS what, invoice_no AS no, container_no FROM repair_invoices WHERE status IN ('cancelled', 'void')
UNION ALL
SELECT 'work order', wo_no, container_no FROM work_orders WHERE status = 'cancelled';
```

**After migrating** (read-only; expect 0, or only lines whose estimate never
had a job):

```sql
SELECT COUNT(*) FROM repair_invoice_lines WHERE yard_job_id IS NULL;
```

Ask users to **reload open billing and estimate pages**.

**Rehearsed on 1 Dec 2026** on a copy of Abans at 000329 (no M&R transactions):
000330 to 000336, the tariff import (326 items, 92 defaults) and the washing
rates (6 to 18), then all 7 rolled back and run again. No new permission.

**Rehearsed again with records** made by live's own code (YARD `d7fc9b8`): 123
surveys, 75 estimates, 79 work orders, 39 invoices and awkward cases. Every
amount, status, link and posting compared was the same afterwards; only the
responsibility codes changed. Each record opened, and the unfinished ones could
be carried on. An estimate the old code left `under_review` with every line
decided needs staff to **Approve** it (or **Reject** it, if no line was approved):
the customer can do nothing more, and Revise and Cancel are refused.

**To undo the whole release, restore the backup taken before it, with the old
code.** `migrate:rollback` past 000333 drops the *Default* mark of the 92 prices.
**Neither migrating again nor the import (*Already imported*) restores it, so
unagreed prices look agreed.** If it was already done, make no
estimates until the marks are back.

**Rollback of this part only:** roll back the code with it. `migrate:rollback --step=1` drops each
line's job and authorisation number. Migrating again restores the jobs, but
**not the authorisation numbers on invoices**. **If you go back further than R3
(the 000335 notes), the older code would bill every line left on an estimate,
including other customers' and the yard's own, to the estimate's customer.** Do
not make repair invoices on it for estimates with more than one party.

### Survey status follows its estimates (after R4, no migration)

| Needs | |
| --- | --- |
| Migration, seeder, permission | None |
| Command | `surveys:fix-status` (report, then `--fix`), on each site |
| Manual step | Check the report with the yard before `--fix` |

Surveys from before R0 can say *Estimate Sent* for a draft, or after the
customer decided. Some boxes' M&R status is wrong with them. The report lists both,
and surveys to check by hand, which it never changes. **Ask whether a draft's
link was shared outside the system before `--fix`.** Closed surveys, estimates,
invoices and where a box is (`containers.status`) are not changed.

Do not use `containers:reconcile-mr-status --fix` for this: it would also change
rental rows (`CLAUDE.md`, hard rules).

**Rollback:** roll back the code. Corrected surveys stay as they are, and are
right. The older code can show the wrong M&R status again.
