# Regression test suite

Automated tests that guard the critical end-to-end workflows before major
deploys. Runs on **PHPUnit** against a real **MySQL** test database (the schema
uses MySQL-specific migrations, so SQLite can't be used).

## Layers

| Layer | Location | Purpose |
|-------|----------|---------|
| **Smoke** | `tests/Feature/Smoke` | Every parameter-less GET page renders without a 5xx error (auto-covers new routes). |
| **Feature / E2E** | `tests/Feature/**` | Critical workflows through HTTP + asserted DB side effects. |
| **Unit** | `tests/Unit/**` | Pure logic (currency, terms, posting, resolvers) — no DB. |

## One-time local setup

1. Create the test database:
   ```sql
   CREATE DATABASE container_yard_testing;
   ```
2. Copy the env template and set your DB credentials + an app key:
   ```bash
   cp .env.testing.example .env.testing
   php artisan key:generate --env=testing
   ```
   (`phpunit.xml` already forces `DB_CONNECTION=mysql` and
   `DB_DATABASE=container_yard_testing`; `.env.testing` supplies host/user/pass.)

## Running

```bash
php artisan test                     # whole suite
php artisan test --testsuite=Unit    # fast, no DB
php artisan test tests/Feature/Smoke # smoke only
php artisan test --filter=UserRole   # a single test
```

The feature suite migrates the schema fresh and runs the full `DatabaseSeeder`
once per run (baseline master data, roles, permissions, sample records), then
wraps each test in a transaction that rolls back — so tests stay isolated.
Base class: `Tests\Support\FeatureTestCase`.

> If the full seeder makes the suite slow, swap `protected bool $seed = true;`
> in `FeatureTestCase` for a lean seeder that only loads the master/reference
> data your tests need.

## CI

`.github/workflows/tests.yml` spins up MySQL 8, installs dependencies, and runs
the suite on every push / PR. **A red build blocks the change** — this is what
keeps the suite honest per commit.

## The convention: a test per change

Automated tests don't write themselves. The rule of thumb:

- **New screen / route** → the smoke test covers it automatically. If it needs
  setup to render, add its URI to `$skipUris` (or give it a feature test).
- **New or changed workflow / business rule** → add or update a feature test
  asserting the new behaviour and its side effects (status, GL entries, balances).
- **New pure helper / calculation** → add a unit test.

Keep the suite green: never merge with a failing test — either fix the code or
update the test to match the intended new behaviour.

## Writing a feature test

```php
use Tests\Support\FeatureTestCase;

class MyFlowTest extends FeatureTestCase
{
    public function test_something(): void
    {
        $this->actingAsSystemAdmin();          // or actingAsRole('yard_supervisor')
        $response = $this->post(route('...'), [...]);
        $response->assertRedirect(route('...'));
        $this->assertDatabaseHas('...', [...]);
    }
}
```

### Fixture names that collide with the base class

`Illuminate\Foundation\Testing\TestCase` declares public helpers, and PHP
forbids narrowing an inherited method's visibility — so a `private function`
of the same name is a **fatal error at class load**, not a test failure. No
test in the file runs, and the message points at the fixture rather than the
collision:

```
Access level to Tests\...\MyTest::session() must be public
(as in class Illuminate\Foundation\Testing\TestCase)
```

Two have actually bitten, and both are words this domain uses constantly:

| Fixture name | What it collides with | Call it |
| --- | --- | --- |
| `session()` | seeds session data for a request | `makeSession()` |
| `seed()` | runs database seeders | `seedBoxes()`, `seedSource()` |

`session()` is the obvious name for a fixture that builds a reefer plug
session; `seed()` is the obvious name for one that builds the rows a test needs
— which is exactly what the framework's own `seed()` does, from a different
angle. The same applies to `get`, `post`, `put`, `patch`, `delete`, `json`,
`call`, `from`, `withHeaders`, `followingRedirects`, `artisan`, `travel` and
`app`.

The pattern worth internalising: the framework already owns the plain verb for
anything a test does to set itself up. **Say what the fixture builds, not what
it does** — `seedBoxes`, `makeSession`, `arriveEmptyReefer` — and the collision
cannot arise.

**A second, separate trap: PHPUnit's own `final` methods.** These fail for a
different reason and with a different message, so the fix above does not
help — making the fixture public changes nothing:

```
Cannot override final method PHPUnit\Framework\TestCase::status()
```

`status()` is the one seen in practice: it is the natural name for a fixture
that resolves a container's M&R status, a job status or an invoice status.
Prefix it with what it is about — `mrStatus()`, `jobStatus()` — rather than
reaching for the bare noun.

The general shape of both: **a fatal at class load, naming your fixture rather
than the collision.** If a whole test file dies before a single test runs and
the message mentions a method you wrote, the name is the problem — rename it
and move on.

#### The same collision with a *trait* is silent, and much worse

The two above at least stop the run. A class's own method simply wins over a
trait's — no error, no signature check, no warning — so a test that already has
a private `workbookText()` keeps it, and the trait's other methods calling
`$this->workbookText()` reach the test's version instead of their own.

That is not theoretical. `ReadsWorkbooks::workbookTextFromResponse()` called
`$this->workbookText($path)`; `MovementPartySurfacesTest` had a private
`workbookText()` that fetched the export and called the trait back. Mutual
recursion about 2,670 levels deep, which surfaced first as a 1 GB memory
exhaustion on the whole file and then, on a single test, as `tempnam()`
complaining — the temp directory had filled with files the `finally` never got
to delete, because the call never returned. 465 seconds for one test.

Two habits that avoid it:

- **Before adding a trait to an existing test, grep for its method names in
  that file.** One line, and it is the only reliable check.
- **Inside a trait, route internals through a name no test would pick.** The
  public helpers are `workbookText()` and `workbookTextFromResponse()`; both
  delegate to `readXlsxParts()`, which nothing is going to shadow by accident.

### Sign in before creating anything audited

`setUp()` commonly builds a customer or two before calling
`actingAsSystemAdmin()`, and that is fine — those models have no required
author. It is not fine for anything carrying a **NOT NULL `created_by`**:
`gate_movements`, `yard_jobs`, `reefer_plug_sessions`, `yard_storage` and the
hire records. `auth()->id()` is null until the acting call, so the insert fails
with a message about the column rather than about the ordering:

```
SQLSTATE[HY000]: General error: 1364 Field 'created_by' doesn't have a default value
```

Call `actingAsSystemAdmin()` first when the fixture creates any of those, and
pass `'created_by' => auth()->id()` explicitly — the models do not fill it for
you.

### Reading a generated .xlsx

Use `Tests\Support\ReadsWorkbooks` — `workbookText($path)` or
`workbookTextFromResponse($response)`. Do not write the zip loop by hand; there
are two traps in it and a hand-written loop usually falls into both.

**Read every XML part, not just shared strings.** openspout writes cell text
*inline* into `xl/worksheets/sheet1.xml` and leaves `xl/sharedStrings.xml` an
empty stub, so a test reading only the latter gets an empty haystack and every
`assertStringContainsString` against it fails.

**Decode the entities.** The parts are XML, so a customer called `O'Kon LLC` is
written `O&#039;Kon LLC` and asserting the raw name against the raw bytes fails.
This one hides: it only bites when a fixture happens to contain an apostrophe or
an ampersand, which Faker company names produce regularly — so the test passes
for months and then fails on a run that changed nothing.

It is worse for a **negative** assertion. `assertStringNotContainsString("'=1+1",
...)` over raw bytes can never find what it is looking for, so it passes whether
or not the writer does the thing it forbids. A guard over an encoding that
cannot produce the string it searches for is not a guard.

## Coverage map

**Phase 1** — harness + factories + CI, smoke across all screens, and E2E for
user↔role linkage.

**Phase 2** — critical money + movement workflows (all green):

| Flow | Test | Asserts |
|------|------|---------|
| Gate-out releasability | `Yard/GateOutReleasabilityTest` | in-repair blocked at lookup + on POST; in-yard releasable |
| Gate-in | `Yard/GateInFlowTest` | container in-yard + movement + yard job + share code; minimal-payload variant |
| General invoice → GL | `Billing/GeneralInvoiceFlowTest` | draft → issue → posted `invoice_postings`; minimal-payload variant |
| Repair chain → GL | `Billing/RepairInvoiceFlowTest` | approved estimate → repair invoice → issue → posted |
| Reefer billing → GL | `Billing/ReeferBillingFlowTest` | completed session → invoice → session billed → issue → posted |
| Survey → Estimate | `Repair/SurveyToEstimateFlowTest` | record survey → generate estimate (lines + link) |
| Estimate → Work Order | `Repair/WorkOrderFlowTest` | approve estimate; generate WO → lines copied + container in-repair |
| AR settlement | `Finance/ReceiptSettlementTest` | confirm receipt → invoice paid / partially_paid + cash journal posted |
| AR aging buckets | `Finance/ArAgingTest` | issued invoices bucketed current / 31-60 / 90+ by due date |
| Storage & Handling → GL | `Billing/StorageHandlingFlowTest` | generate storage invoice → issue → posted (storage revenue → AR) |
| Container hire lifecycle | `Yard/ContainerHireFlowTest` | on-hire → storage split + gate-out blocked; off-hire → resumed + completed |
| Cargo substitution (cross-stuff) | `Yard/CargoTransferFlowTest` | laden box in → reefer/dry substitute; empty box out; 0-free-day storage + reefer session, one job; completion gates substitute out + closes storage/reefer; guards |
| Gate-out from the visit | `Yard/GateOutFromVisitTest` | seal / Laden corrected on the gate-in edit reach the gate-out (master left stale as precondition); seal pre-filled by lookup; changed seal needs a reason (gate + edit), audited; no-seal reason on edit; cargo-transfer and master fallbacks; `movements:cargo-mismatch` report |
| Container identity (8a) | `Yard/ContainerIdentityTest` | master renumbered mid-visit: Inquiry history, list pairing and M&R status read one visit; former-number records stay with the box; no-id rows fall back to the current number |
| Job life cycle (2a) | `Yard/JobLifecycleTest` | gate-in + job + stay one record (rolls back when the job fails); final gate-out completes (job screen shows the departure and its time; main job lists its sub jobs, a sub job names its main job), open lease → awaiting → completes on close; rental departure completes nothing; deleting the gate-out reopens; no completing over open sub jobs; no lease off-hire over an open letting; a lease on a box that has left off-hires on or before the departure and its resumed storage ends there; reopen refused once billed; complete permission; sub-job numbering; cancelled rental cancels its job; backfill report then `--fix` |
| On-Hire In: picking a container (2a) | `Yard/LessorOnHireScreenTest` | lookup shows the visit, main job, storage and the next job number, lessor defaults to the visit customer; laden warns only; main job not open or an open sub job blocks; backdating allowed, future / before gate-in / inside invoiced storage refused; a lease after a returned rental sits under the stay |
| Hire terms (Rules 6.5 – 6.7) | `Yard/HireTermsTest` | terms saved with a lease or later, warning without; only the last rate open-ended; bad terms create nothing; a billed lease's terms lock; USD terms on the P&L in LKR with the USD amount; missing exchange rate flagged; a rental keeps its own terms; preview prices like billing; old per-diem accrues, then `leases:per-diem-to-tiers` report / `--fix` |
| Rent Out: what can be let (Rule 6.4) | `Yard/RentOutScreenTest` | only leased-in and yard-owned (owner = internal customer) boxes listed, the yard never offered as renter; a line box on its stay, a laden box, a yard-owned box with no stay refused; customer required; future date / before the lease refused; lookup shows the lease, the job it sits under and the next sub-job number |
| M&R codes: IICL import | `Repair/MrCodeIiclImportTest` | seeded IICL codes carry equipment families and combinations (all 1,749 dry-van); `PAA` worded per equipment; the report writes nothing; a re-import changes nothing; new codes arrive inactive while old codes remain; a yard code with an IICL code's code is left alone; masters screen filters; IICL codes and location faces cannot be recoded or deleted; the extractor reads the dry-van layout |
| M&R codes: switch to CEDEX (Phase 2) | `Repair/MrCedexSwitchTest`, `Repair/MrCodeCatalogTest` | purge report deletes nothing, `--fix` removes surveys, estimates and portal links and keeps containers, masters and tariffs, refuses over an issued repair invoice; align refuses while a record uses an old code, `--fix` retires old codes and rules and switches IICL on; every seeded assessment rule is an IICL dry-van combination, floorboard rule on `B` and severe; charge, category and tariff rules on IICL codes; locations are the ten ISO faces; a face is written `DXXX` in the CEDEX string; `SN` imports as weld |
| M&R tariff and pricing (R1) | `Unit/Services/TariffRateCalculatorTest`, `Repair/MrTariffTest` | the agreed and workbook price examples; between sizes never more than the next; full or part blocks; pieces together, other units one at a time; flat prices; no labour rate, no price; the yard's file is valid (249 workbook items, 77 reefer defaults, 3 off); defaults are used and marked until changed or confirmed; the washing seeder only adds; a file with an error is refused whole; the import reports first, deletes nothing and does not repeat; location, box size and type choose the item; unclear matches are reported; customer rates; Get Rate agrees with the import; an imported line saves |
| Survey sizes and dimensions (R1) | `Unit/Support/DamageSizeTest`, `Repair/SurveyDimensionsTest`, `Repair/SurveyDamageSizesMigrationTest` | number x size of one = total; the default and each survey's own choice; Yes needs length and width for sq ft only and works out the area; same estimate quantity and price either way; switching both ways; locked once there is an estimate; editing keeps each damage's record, an approved one cannot be removed, another survey's cannot be taken; old damages keep their totals |
| Estimate safeguards (R0) | `Repair/EstimateSafeguardsTest` | a rejected line reaches no work order, invoice or periodic bill; part approval settles and can be repaired; older approved estimates still work; the invoice is the approved amount; decisions only while with the customer, by portal or staff; no edit, resend or delete loses one; the survey is marked on sending; the box matches the survey; every offered currency saves; nothing approved on one estimate goes on another |
| Survey status | `Repair/SurveyStatusTest`, `Unit/Support/MrStatusResolutionTest`, Playwright `survey-status.spec.js` | deleting a draft updates its survey; Estimate Sent and Approved cannot be chosen; a closed survey reopens to what its estimates say; saving something else never puts an old status back; the box follows its estimate, also one made the day it arrived, and not one from an earlier visit that day; the list shows each estimate's status; the command reports first, skips closed and unexplained surveys, and updates boxes |
| The new estimate (R2) | `Repair/EstimateRedesignTest`, Playwright `estimates.spec.js` | browser prices are ignored and the preview is what gets saved; the estimate date chooses the tariff; when a reason is needed; an item chosen for a line keeps its damage; coded washing; each damage charged once, also across two sent estimates; lines keep their records; an incomplete or unconfirmed-default estimate is not sent; sent without an e-mail; versions kept, decisions belong to theirs, drafts hidden from the customer; revise, cancel, delete; the survey's status; boxes released from repair |
| The customer's estimate documents (R3) | `Repair/EstimateDocumentsTest`, Playwright `estimate-portal.spec.js` | nothing internal reaches the customer; everything stays as sent; codes and sizes on every document; the approved total's own tax; planned hours not charged; PDF files for drafts and versions, attached when asked; the link's time zone; reminders only while deciding; one decision window; the QR code checks its own version and never an unsent one |
| Responsible parties (R3) | `Repair/EstimatePartiesTest`, Playwright YES-009 and YEP-002 | IICL codes, damages moved; who is suggested, never the yard; the rest chosen by hand; the yard's own cost; **nothing of one customer's part reaches another, and no link acts for another**; each decides once and repairs wait for all; signed copies, photos, links, contacts and QR codes are each customer's own; staff decide one party at a time; authorisations; one failed e-mail; nobody invoiced for another's lines |
| Repair invoices and work orders (R4) | `Billing/RepairInvoicePartiesTest`, Playwright `repair-billing.spec.js` (needs a USD rate) | an invoice for each customer and none for the yard; terms, tax status, changed tax; never twice by either route, and again after a cancel; none for nothing; quantity x price; authorisations kept on issue; consolidated billing on another's estimate, ready by this customer's work; cancelled work orders give lines back; **each line posts to its own job**, billed jobs, P&L and history in LKR |
| M&R reefer assessment rules (Phase 6) | `Repair/ReeferAssessmentRulesTest` | machinery rules on face F in machinery wording; T-floor on B, replace severe; a combination in several families has one rule; `mr-rules:add-iicl` reports without writing, `--fix` adds only the missing rules after the existing ones, keeps a hand-edited rule, a second run adds nothing |
| Survey measure and pricing | `Repair/SurveyMeasureTest`, `Unit/Support/MeasureUnitTest` | a damage saves its measure and figure (no length × width); half inches accepted, other fractions refused; pieces whole; the tariff suggests the measure; a slab-priced line charges the slab total once; LFT priced by an inch tariff; a unit mismatch flagged and left unpriced; a rule line breakdown adds up to its total; LFT ↔ IN conversion, quantity rules, display |
| Survey per gate-in | `Repair/SurveyGateInTest` | the picker offers the current gate-in with its job (sub job marked) and party; the lookup says a rental-return survey is for the sub job, with its main job and the renter; the save links the gate-in, the sub job and the renter; a container-only link uses its current gate-in; an earlier gate-in refused; inspection date from the gate-in to today; a second survey, a job type without surveys and a laden box warned, not refused |

Bugs these tests surfaced and fixed: repair-invoice route-model binding
(issue/cancel/payment silently failed); undefined-key fatals on partial
payloads in the gate-in / general-invoice / repair-invoice / **work-order** /
**storage-handling** stores; and silently-swallowed GL-posting failures (now
visible + retryable).

### Still to add

All critical money + movement flows are now covered. Candidates for deeper
coverage (not blocking): AR/AP credit notes, payment vouchers (AP side),
multi-line/foreign-currency billing variants, and period close / FX
revaluation.

### Resolved finding — GL-posting failures now visible + retryable

Previously all invoice observers caught-and-logged posting failures, so an
invoice could reach `issued` with no ledger entry (e.g. no open accounting
period) — silently. Now `InvoicePostingService::postSafely()` records a durable
`failed` posting, the issue action flashes a warning, every invoice show page
carries a "Not posted to GL — Retry" banner, and `billing.postings.retry`
re-attempts posting. The success path is unchanged (non-breaking). Covered by
`GeneralInvoiceFlowTest::test_posting_failure_is_recorded_warned_and_retryable`.
