<!-- markdownlint-disable MD013 -->
# Refactoring Verification Report

Chicago Chicken City — Food & Beverage Inventory Management System
Verification date: 10 December 2026

This report records how the Laravel MVC reorganisation of the whole system was carried out and verified, what was deliberately left unchanged, and what is still known to be wrong or untested. It separates **behaviour verified by executed tests or measurements** from **assumptions that were not tested**.

For the resulting structure, see [ARCHITECTURE.md](ARCHITECTURE.md).

> **Note added after stage H5 (10 December 2026).** Sections 1 to 12 are the record of the reorganisation as it stood at the end of stage F3 (242 tests). They have not been rewritten. Later, separately approved stages fixed defect D3 and the related defects C5, C6 and C8, and changed the test baseline to 295 tests: see the [addendum (§13)](#13-addendum-stages-d3-to-h5). Where the addendum and an earlier section differ, the addendum describes the current code.
>
> **Note added after stage C (10 December 2026).** Stage C moved the calculation of the supplier portal's order versions out of a Blade view into the controllers, without changing behaviour. The test baseline is now 296 tests and 4,429 assertions: see the [stage C addendum (§14)](#14-addendum-stage-c). Where §14 and an earlier section differ, §14 describes the current code.
>
> **Note added after the unused-file deletion (10 December 2026).** The unused files listed in the audit (§8) were deleted, and the §8 entry for `public/css/storage.css` was found to be wrong: the file was not in use, and it was deleted too. See the [unused-file deletion addendum (§15)](#15-addendum-unused-file-deletion).

Contents:

1. [Scope and method](#1-scope-and-method)
2. [Completed stages](#2-completed-stages)
3. [Final test baseline](#3-final-test-baseline)
4. [Route preservation](#4-route-preservation)
5. [Main database integrity](#5-main-database-integrity)
6. [Behaviour intentionally left unchanged](#6-behaviour-intentionally-left-unchanged)
7. [Known remaining defects and limitations](#7-known-remaining-defects-and-limitations)
8. [Unused-file audit](#8-unused-file-audit)
9. [SQAD test traceability](#9-sqad-test-traceability)
10. [Verified behaviour versus untested assumptions](#10-verified-behaviour-versus-untested-assumptions)
11. [Recommended manual checks](#11-recommended-manual-checks)
12. [Evidence](#12-evidence)
13. [Addendum: stages D3 to H5](#13-addendum-stages-d3-to-h5) (added 10 December 2026)
14. [Addendum: stage C](#14-addendum-stage-c) (added 10 December 2026)
15. [Addendum: unused-file deletion](#15-addendum-unused-file-deletion) (added 10 December 2026)

---

## 1. Scope and method

**Goal.** Reorganise controllers, form requests, services, views and tests into module folders, and move validation and business logic out of controllers, **without changing what the application does**.

**Rules applied at every stage:**

- One module or concern per stage, each approved before it started and stopped for review after it finished.
- A verified checkpoint before any file was changed: file copies or a full archive (restore tested), `git status`, SHA-256 hashes of every project file, a route snapshot and checksums of all 20 main-database tables.
- Tests ran only against `chicago_chicken_inventory_test`. The main database `chicago_chicken_inventory` was never written to.
- Moved code was copied mechanically and compared line by line with the original; old files were deleted only after the new copy was verified.
- Where existing tests did not pin a behaviour that a stage would touch, **characterization tests were written first and shown to pass on the original code** before anything moved.
- After each stage: the module's tests, the route contract and page-access tests, the full suite, a route comparison, the database checksums, a search for stale references and a scan of the application log.
- Existing defects found during the work were reported and **not fixed** (see [§7](#7-known-remaining-defects-and-limitations)).
- No database schema change, no new migration, and nothing staged, committed, stashed or reset in Git.

## 2. Completed stages

Earlier SQAD corrections (QA-02A quantity precision, QA-02B supplier approval before fulfilment) and the QA-03A/QA-03B regression tests were completed and approved **before** this reorganisation. They are intended behaviour changes and are the baseline the refactoring preserved.

| # | Stage | What changed | Tests after the stage |
| --- | --- | --- | --- |
| 0 | Preparation | Full project archive (restore tested). 27 safety-net tests added: route contract (all routes), page-access matrix, inventory, waste and staff validation. | 209 tests, 3,251 assertions |
| 1 | Module 1 Inventory | `InventoryItemController` → `Controllers/Inventory/`; `InventoryItemRequest` created | 209, 3,254 |
| 2 | Module 3 Storage | Five storage controllers → `Controllers/Storage/`; location views → `storage/locations/` | 209, 3,254 |
| 3 | Module 4 Waste & Expiry | Controller → `Controllers/WasteExpiry/`; `WasteExpiryRecordRequest` created | 211, 3,283 |
| 4 | Reports & Analytics | Controller → `Controllers/Reports/`; CSV/PDF generation extracted into `App\Reports\ReportExporter`; export contract test (exact CSV bytes and headers) and a byte-level comparison of 38 export files | 215, 3,312 |
| 5 | Administration | Staff views → `admin/staff/`; `StaffAccountRequest`, `SupplierAccountRequest` created | 220, 3,400 |
| 6 | M2-A Suppliers | `SupplierController` → `Controllers/Purchasing/`; supplier portal controllers → `Controllers/SupplierPortal/`; `SupplierRequest` created | 224, 3,507 |
| 7 | M2-B1 Purchase status | `PurchaseController` → `Controllers/Purchasing/`; `markOrdered`, `cancel`, `receive`, `updateExpiry` moved unchanged into `PurchaseStatusController` | 224, 3,507 |
| 8 | M2-B2 Purchase validation | Field rules and messages → `PurchaseOrderRequest`; 10 characterization tests added (found defect D1, §7) | 234, 3,623 |
| 9 | M2-B3 Purchase lines | Row checks, server-side pricing, line saving and change detection → `Services/Purchasing/PurchaseOrderLines`; 8 characterization tests added | 242, 3,673 |
| 10 | F1 Services and views | `SupplierApproval` → `Services/Purchasing/`; `StorageAllocation`, `StorageMonitor` → `Services/Storage/`; `BusinessMetrics`, `ExecutiveDashboard` → `Services/Analytics/`; views `supplier/` → `supplier-portal/`, `admin-dashboard`/`staff-dashboard` → `dashboard/admin`, `dashboard/staff` | 242, 3,673 |
| 11 | F2 Tests | All tests moved into module folders; only the `namespace` line of each moved file changed | 242, 3,673 |
| 12 | F3 Documentation | `ARCHITECTURE.md`, this report, README update. No code changed. | 242, 3,673 |

The test and assertion counts only ever increased: no stage removed a test. The increases in stages 1, 3, 4, 5, 6, 8 and 9 come from tests added or extended in those stages to pin the behaviour being moved.

## 3. Final test baseline

Run on 10 December 2026 against `chicago_chicken_inventory_test` (PHP 8.2.12, Laravel 12.69.3, PHPUnit 11.5):

**242 tests passed, 3,673 assertions, 0 failures, 0 errors, 0 skipped.**

| Test folder | Tests | Assertions |
| --- | ---: | ---: |
| `Feature/Admin` | 14 | 147 |
| `Feature/Analytics` | 18 | 207 |
| `Feature/Authentication` | 8 | 53 |
| `Feature/Integration` | 20 | 647 |
| `Feature/Inventory` | 6 | 103 |
| `Feature/Notifications` | 12 | 129 |
| `Feature/Purchasing` | 100 | 1,142 |
| `Feature/Reports` | 17 | 154 |
| `Feature/Storage` | 26 | 385 |
| `Feature/System` | 7 | 582 |
| `Feature/WasteExpiry` | 9 | 106 |
| `Unit/Storage` | 5 | 18 |
| **Total** | **242** | **3,673** |

- JUnit logs from before the test move (stage F2) and from this final run were compared test by test: every one of the 242 tests (class and method) is present exactly once, with the same assertion count and a pass.
- `RouteContractTest`: 3 tests, 376 assertions. `PageAccessMatrixTest`: 2 tests, 197 assertions.
- **Application log:** each full run adds exactly one `ERROR` entry, written on purpose by `DatabaseConnectionTest`, which simulates MySQL being unreachable (port 1). No other new log entries.
- **Test database guard:** verified active. A run with a scratch configuration pointing at a database named `guard_probe_db` was refused by `tests/TestCase.php` before any connection (`Refusing to run tests against "guard_probe_db"`), and no such database was created. `phpunit.xml` itself was not modified.
- **Code references:** all 323 `use App\...` imports in 250 PHP files resolve to existing classes, all 161 view references (`view()`, `@include`, `@extends`, `assertViewIs`) resolve to existing Blade files, and every PHP file passes `php -l`.

## 4. Route preservation

The final route list was compared with the snapshot taken **before the reorganisation began**:

| Check | Result |
| --- | --- |
| Number of routes | 91 before, 91 after |
| Routes missing or added | none |
| URI, HTTP method, route name, middleware | identical for all 91 |
| Controller **method** of each action | identical for all 91 |
| Controller **class** of each action | changed for 65 routes, all intended moves (below) |

| Old controller | New controller | Routes |
| --- | --- | ---: |
| `InventoryItemController` | `Inventory\InventoryItemController` | 7 |
| `PurchaseController` | `Purchasing\PurchaseController` | 7 |
| `PurchaseController` | `Purchasing\PurchaseStatusController` | 4 |
| `SupplierController` | `Purchasing\SupplierController` | 7 |
| `Supplier\DashboardController`, `OrderController`, `ProfileController` | `SupplierPortal\...` (same class names) | 9 |
| `StorageLocationController`, `StorageAssignmentController`, `StorageTransferController`, `StorageMonitoringController`, `StorageActivityController` | `Storage\...` (same class names) | 21 |
| `WasteExpiryRecordController` | `WasteExpiry\WasteExpiryRecordController` | 7 |
| `ReportController` | `Reports\ReportController` | 3 |

`RouteContractTest` pins the URI, method, name, action method and middleware of every route, and `PageAccessMatrixTest` pins which role can open each page. Both pass.

## 5. Main database integrity

`CHECKSUM TABLE` of all 20 tables of `chicago_chicken_inventory` was recorded at every checkpoint. The values at the end of stage F3 are **identical to those recorded before the reorganisation began**:

| Table | Checksum | Table | Checksum |
| --- | ---: | --- | ---: |
| activity_logs | 834225608 | purchases | 955657871 |
| cache | 2359376240 | purchase_items | 2468005856 |
| cache_locks | 0 | sessions | 4200609626 |
| failed_jobs | 0 | storage_assignments | 0 |
| inventory_items | 3906743167 | storage_locations | 3824889402 |
| jobs | 0 | storage_movements | 0 |
| job_batches | 0 | storage_temperature_readings | 0 |
| migrations | 1648821244 | suppliers | 472871896 |
| notifications | 1477259253 | users | 279255844 |
| password_reset_tokens | 0 | waste_expiry_records | 3382704053 |

No migration was added or edited, so the schema is unchanged. Model classes were deliberately kept in `app/Models`, because `activity_logs.subject_type` and `notifications.notifiable_type` store their class names.

## 6. Behaviour intentionally left unchanged

The following were preserved exactly, including where they may be undesirable:

- **Every URL, route name, HTTP method, middleware assignment and route parameter** (for example `/inventory/{id}`).
- **All validation rules, error keys and messages**, including:
  - the order of checks (middleware, then 404 for a missing record, then validation)
  - redirects back with the typed input
  - JSON 422 responses
- **Purchase order behaviour:**
  - server-side prices, totals and purchase date
  - existing lines keep their ordered price, and items are locked once an order is approved or has added stock
  - an approved order keeps its supplier, and new orders need a supplier with an active portal account
  - the 50-item, 1,000,000-quantity and RM 99,999,999.99 limits
  - the rejected-order resubmission and the supplier alerts on item changes
- **Transactions and row locks** exactly where they were (`markOrdered`, `receive`, inventory update, storage allocation, supplier decisions). The update transaction stayed in `PurchaseController`; no transaction was moved into a service.
- **Report output:** CSV bytes and headers are identical; PDF files differ only in their creation and modification dates and document ID, which change on every export.
- **The parked defects in §7**, the 5-character staff password minimum, the free-text waste unit, and the `/admin/check` route.
- **Seeders, factories and the default `DatabaseSeeder`.**
- **Files suspected to be unused**, which were audited (see §8) but not deleted.

## 7. Known remaining defects and limitations

These were found during verification and deliberately **not fixed**, so that the refactoring changed no behaviour. Each needs its own approval.

| ID | Defect or limitation | Evidence | Effect |
| --- | --- | --- | --- |
| D1 | **Row numbering in purchase validation messages.** Field-rule messages number a row by its form key + 1 (Laravel's `:position`), but the inventory checks count the rows. The order form keeps keys after "Remove", so the same row can be "Item 6" in one message and "Item 1" in another. | Confirmed by the characterization test `test_characterization_field_rule_messages_number_rows_by_key_not_by_count` (`tests/Feature/Purchasing/PurchaseOrderValidationTest.php`) | Misleading item number in some error messages; the error is still shown beside the correct row |
| D2 | **Supplier approval counts do not add up.** `Supplier::approvalStats()` excludes cancelled orders from *pending* but includes them in *approved* and *rejected*; orders cancelled before the supplier answered (badge "No response needed") and orders from before supplier approval are in no group. | Read from the code; no dedicated test | Counts on the supplier details page and the supplier portal can differ from the total and from the badges shown in the lists |
| D3 | **No row lock on purchase update, cancel and delete.** `markOrdered` and `receive` re-check the order on a locked row; `update`, `cancel` and `destroy` do not. | Read from the code; concurrency not tested | Two simultaneous requests could act on an order that the other has just changed |
| D4 | **Staff password minimum is 5 characters** (supplier accounts need 8). | `StaffAccountRequest` (`Password::min(5)`) and its tests | Weaker staff passwords allowed |
| D5 | **Waste unit is free text** (max 30 characters) rather than the inventory units. | `WasteExpiryRecordRequest` and its tests | Inconsistent units; waste cost can only be estimated when the unit converts |
| D6 | **`/inventory/abc` returns 405 instead of 404.** The `GET /inventory/{id}` route only accepts numbers, but the `PUT`/`DELETE` routes do not. | Found in the earlier audit | Unexpected status code for a mistyped URL |
| D7 | **`/admin/check` debug route** returns the plain text "Admin access granted!" to administrators. | `routes/web.php`; pinned by both system tests | No functional harm; not a real page |
| L1 | `php artisan db:seed` runs Laravel's default `DatabaseSeeder`, which creates a "Test User" account. The README tells users to run `ChicagoChickenDemoSeeder` instead. | `database/seeders/DatabaseSeeder.php` | Confusing if run by mistake |
| L2 | The scheduled `inventory:check-alerts` (07:00) does not run under XAMPP; the daily check runs on the first dashboard visit instead. | `routes/console.php`, `DashboardController` | Alerts are delayed until someone opens the dashboard |

## 8. Unused-file audit

Read-only audit. Each file was searched for in `app`, `routes`, `resources`, `tests`, `config`, `bootstrap`, `database`, `public`, `vite.config.js`, `package.json` and `composer.json` (views by name, components by tag, assets by file name). **Nothing has been deleted.**

| Item | Referenced by | Finding | Recommendation |
| --- | --- | --- | --- |
| `resources/views/dashboard.blade.php` | Nothing renders it (`'dashboard'` is used only as a route name) | Old standalone dashboard page (Bootstrap from a CDN), replaced by `dashboard/admin` and `dashboard/staff` | **REMOVE** |
| `resources/views/welcome.blade.php` | Nothing; `/` redirects to the login page or home page | Laravel's default welcome page; the only file using `@vite` | **REMOVE** |
| `resources/views/partials/navbar.blade.php` | Nothing | Old navigation bar, replaced by `partials/app-sidebar` and `partials/app-topbar` | **REMOVE** |
| `public/css/dashboard.css` | Nothing (no `<link>`, no `@import`) | Styles for the old dashboard | **REMOVE** |
| `public/css/staff.css` | Nothing | Styles for the old staff pages | **REMOVE** |
| `public/css/storage.css` | `resources/views/storage/_styles.blade.php` | **In use** by every storage page (earlier suspected unused, but the audit found it is still loaded) | **KEEP** — *Corrected 10 December 2026: this finding was wrong. `_styles.blade.php` loads `ccc-storage.css`, not this file; the search matched the longer file name. The file was unused and was deleted (§15.2).* |
| `ystem and MySQL database setup` (repository root; the name ends in an invisible character, U+F022, that looks like a quote) | Nothing; not tracked by Git | A saved list of changed file paths from an earlier command, probably created by a typing slip | **REMOVE** (delete with care because of the unusual character) |
| `/admin/check` route (`admin.check`) | `routes/web.php`; `RouteContractTest` and `PageAccessMatrixTest` list it | Debug route with no link in the interface | **REMOVE**, together with its two test entries (route count becomes 90); a separate, approved change |
| `database/seeders/StorageLocationSeeder.php` | Nothing calls it | Early sample locations, superseded by `StorageLocationDemoSeeder` (part of `ChicagoChickenDemoSeeder`) | **REMOVE**, after the team confirms nobody runs it by hand |
| `database/seeders/StorageLocationQuantityDemoSeeder.php` | Nothing calls it | Fills the legacy `storage_locations.quantity` count with random numbers, which the app now treats as a legacy count to be cleared | **REMOVE**, after the same confirmation |
| `database/seeders/DatabaseSeeder.php` | Run by `php artisan db:seed` (Laravel's default entry point) | Creates a "Test User" (see L1) | **KEEP** (framework entry point); possibly change it later to call `ChicagoChickenDemoSeeder` |
| `resources/css/app.css`, `resources/js/app.js`, `resources/js/bootstrap.js`, `vite.config.js`, `package.json` | Only `welcome.blade.php` (through `@vite`) | Laravel's front-end build scaffolding; the application pages use plain files from `public/` | **KEEP** for now (harmless; removing build configuration is a separate decision once `welcome.blade.php` is removed) |
| `tests/Feature/Authentication/ExampleTest.php` | PHPUnit | A real test (`/` sends guests to the login page) with Laravel's default class name | **KEEP** (class name preserved for traceability; renaming is optional) |

*Status, 10 December 2026:* the three views, `dashboard.css`, `staff.css`, `storage.css` and the stray root file have been deleted, together with two files found later; see §15. The `/admin/check` route, the two storage seeders and the front-end build files are unchanged.

## 9. SQAD test traceability

No SQAD document is stored in the repository, and none of the project's Markdown files cite test-file paths. The only SQAD file found on this computer (`Downloads/DOFI SQAD Presentation.pdf`) does not mention test paths or this system. **The SQAD report was not modified.**

All test **class and method names are unchanged**; only folders changed. If the SQAD report cites test files, use this mapping:

| Scenario | Old path | New path | Class and methods (unchanged) |
| --- | --- | --- | --- |
| QA-02A Accurate purchase-order calculations | `tests/Feature/QA02APurchaseCalculationTest.php` | `tests/Feature/Purchasing/QA02APurchaseCalculationTest.php` | `QA02APurchaseCalculationTest`, 11 tests |
| QA-02B Supplier decisions and order status | `tests/Feature/QA02BSupplierApprovalRequiredTest.php` | `tests/Feature/Purchasing/QA02BSupplierApprovalRequiredTest.php` | `QA02BSupplierApprovalRequiredTest`, 12 tests |
| QA-02B (portal side) | `tests/Feature/SupplierPortalTest.php` | `tests/Feature/Purchasing/SupplierPortalTest.php` | `SupplierPortalTest` (27 tests, including the receive-before-approval check) |
| QA-03A Item swap uses the new item's current price | `tests/Feature/PurchaseOrderTest.php` | `tests/Feature/Purchasing/PurchaseOrderTest.php` | `test_changing_an_existing_line_to_another_item_uses_that_items_current_price` |
| QA-03B Purchase date near Malaysian midnight | `tests/Feature/PurchaseOrderTest.php` | `tests/Feature/Purchasing/PurchaseOrderTest.php` | `test_purchase_date_uses_the_malaysian_calendar_date_near_midnight` |

No test file names QA-01A or QA-01B, so there is nothing to map for them.

Full mapping of every moved test file:

| Old path | New path |
| --- | --- |
| `tests/Feature/AccessControlTest.php` | `tests/Feature/Authentication/AccessControlTest.php` |
| `tests/Feature/ExampleTest.php` | `tests/Feature/Authentication/ExampleTest.php` |
| `tests/Feature/DashboardTest.php` | `tests/Feature/Analytics/DashboardTest.php` |
| `tests/Feature/ExecutiveDashboardTest.php` | `tests/Feature/Analytics/ExecutiveDashboardTest.php` |
| `tests/Feature/DemoDataSeederTest.php` | `tests/Feature/Integration/DemoDataSeederTest.php` |
| `tests/Feature/ExistingModulesTest.php` | `tests/Feature/Integration/ExistingModulesTest.php` |
| `tests/Feature/ViewDetailsTest.php` | `tests/Feature/Integration/ViewDetailsTest.php` |
| `tests/Feature/NotificationTest.php` | `tests/Feature/Notifications/NotificationTest.php` |
| `tests/Feature/PurchaseOrderTest.php` | `tests/Feature/Purchasing/PurchaseOrderTest.php` |
| `tests/Feature/QA02APurchaseCalculationTest.php` | `tests/Feature/Purchasing/QA02APurchaseCalculationTest.php` |
| `tests/Feature/QA02BSupplierApprovalRequiredTest.php` | `tests/Feature/Purchasing/QA02BSupplierApprovalRequiredTest.php` |
| `tests/Feature/SupplierManagementTest.php` | `tests/Feature/Purchasing/SupplierManagementTest.php` |
| `tests/Feature/SupplierPortalTest.php` | `tests/Feature/Purchasing/SupplierPortalTest.php` |
| `tests/Feature/ReportTest.php` | `tests/Feature/Reports/ReportTest.php` |
| `tests/Feature/StorageManagementTest.php` | `tests/Feature/Storage/StorageManagementTest.php` |
| `tests/Feature/DatabaseConnectionTest.php` | `tests/Feature/System/DatabaseConnectionTest.php` |
| `tests/Unit/CapacityUsageTest.php` | `tests/Unit/Storage/CapacityUsageTest.php` |

## 10. Verified behaviour versus untested assumptions

**Verified by executed tests or measurements:**

- All 242 tests pass. They exercise every module through real HTTP requests, including validation messages, redirects, permissions, purchase calculations, the supplier approval workflow, stock receiving, storage allocation and reports.
- The routes, their middleware and the page access by role are unchanged.
- The main database was not changed at any point.
- CSV report exports are byte-identical, and PDF exports are identical apart from their creation and modification dates and document ID (checked at stage 4).
- Every moved file differs from its original only in the intended lines.
- Imports and view names resolve, and every PHP file is syntactically valid.
- The test-database safety guard refuses non-test databases.

**Assumed, not tested:**

- **Appearance and browser behaviour.** Tests check the HTML the server sends, not how pages look. The JavaScript is not covered by automated tests: live totals on the purchase form, the storage forms, the supplier decision dialogs, and the back-button handling in `auth-history.js`.
- **PDF layout.** Its visual appearance was not compared; only its structure and content were.
- **Simultaneous use.** No test runs two requests at the same time, so the row locks have not been tested under concurrency (see D3).
- **Other machines.** Other team members' environments (another MySQL port or PHP version, a cached configuration) were not tested.
- **Scheduled alerts.** `inventory:check-alerts` at 07:00 has not been run by a real scheduler.
- **Load.** Performance with large amounts of data has not been tested, except the storage pages' query count, which does not grow with the number of locations.

## 11. Recommended manual checks

Before submission, on a copy of the data or the demo data (`php artisan db:seed --class=ChicagoChickenDemoSeeder` on a fresh database), sign in as each role and check in a browser:

1. **Administrator:**
   - The executive dashboard: change the reporting period and check the charts render.
   - Staff Management, Supplier Accounts and Supplier Approvals.
2. **Staff:**
   - The staff dashboard.
   - Inventory create, edit and delete.
   - A purchase order: add and remove rows, and watch the live totals.
   - Storage: assign, transfer and record a temperature.
   - A waste record.
   - Open each report and download its CSV and PDF.
3. **Supplier:**
   - The portal dashboard.
   - Approve one order and reject another (check the dialogs work).
   - Change the phone number and password.
4. **Notifications:** the bell count and the Notification Center after the actions above.
5. **After pulling these changes on another computer:** run `composer dump-autoload`, `php artisan view:clear` and `php artisan test`, and expect 242 passing tests.

## 12. Evidence

Checkpoints are kept outside the repository in `C:\Users\user\Documents\Chicago-Chicken-City-backups\`:

| Checkpoint | Contents |
| --- | --- |
| `2026-12-10-before-mvc-refactor` | Full project archive (restore tested), route snapshot, main-database checksums and row counts before any refactoring |
| `2026-12-10-mvc-step1-inventory` … `2026-12-10-mvc-step10-m2b3-purchase-lines` | Each stage's original files, before and after hashes, `git status`, route snapshots and database checksums |
| `2026-12-10-mvc-step5-reports/export-capture` | Byte-level export comparison |
| `2026-12-10-mvc-stepF1-final-organization` | Archive of `app`, `resources`, `tests`, `routes` (restore tested) |
| `2026-12-10-mvc-stepF2-test-organization` | Archive of `tests`, `phpunit.xml`, `composer.json`; JUnit logs and per-test inventories before and after the move |
| `2026-12-10-mvc-stepF3-documentation` | README copy, hashes of every project file, final JUnit log, route comparison with the pre-refactor snapshot, final database checksums |

## 13. Addendum: stages D3 to H5

*Added 10 December 2026 (stage A, documentation only). Sections 1 to 12 above are unchanged.*

### 13.1 Scope

After stage F3, defect D3 (§7) and three related defects found while investigating it were fixed. Unlike the reorganisation, these stages **changed behaviour on purpose**: each defect was first investigated and confirmed by a test, then fixed only after approval. Each stage was approved on its own and stopped for review afterwards.

The same safety rules as §1 applied: a verified checkpoint before any change; tests only on `chicago_chicken_inventory_test`; no database schema change or migration; no route change; nothing staged, committed, stashed or reset in Git. In stages H1 and H3 the main database was not accessed at all, so no checksums were taken; in stage A the database was not accessed either.

The D… IDs are those of §7. C5 to C8 and I1 to I6 were assigned in the later investigations and audits (stages D3 to H1).

### 13.2 Stages

| Stage | Kind | What changed | Tests after the stage |
| --- | --- | --- | --- |
| D3 investigation | Investigation | Added `tests/Feature/Purchasing/PurchaseOrderConcurrencyTest.php` (10 tests that pinned the defects) and `tests/Support/concurrent-request.php`. No application change. | 252 tests, 3,749 assertions |
| D3 fix | Defect fix | `PurchaseController` (`update`, `destroy`) and `PurchaseStatusController` (`cancel`). The investigation tests were replaced by 15 tests of the intended behaviour. | 257, 3,789 |
| G | Read-only audit | Audit of D1, D2, D4 to D7 and C5 to C7. Found C8. No files changed. | 257, 3,789 |
| H1 | Read-only investigation | Root cause of C8; found I1 to I6. No files changed. | 257, 3,789 |
| H2 | Defect fix (C8) | `InventoryItemController`, `InventoryItemRequest`, `inventory/_form.blade.php`. New `InventoryStaleEditTest` (8), `InventoryConcurrencyTest` (7) and trait `tests/Concerns/EditsInventoryItems.php`. Five existing test files send the new hidden values (payload only). | 272, 3,958 |
| H3 | Investigation | Added `PurchaseOrderStaleVersionTest` with 6 tests that pinned C5 and C6. No application change. | 278, 4,034 |
| H4 | Defect fix (C5, C6) | `PurchaseOrderLines`, `SupplierApproval`, `PurchaseOrderRequest`, `PurchaseController`, `SupplierPortal\OrderController`, four views, `public/js/supplier-orders.js`. `PurchaseOrderStaleVersionTest` rewritten (12), new `PurchaseOrderVersionTest` (11) and trait `tests/Concerns/ReadsOrderVersions.php`. Nine existing test files send the order version (payload only); three assertions on `decide()` changed from `assertTrue`/`assertFalse` to the matching result constant (`DECIDED`, `NOT_WAITING`), because `decide()` now returns a result instead of true or false. | 295, 4,397 |
| H5 | Test harness | `tearDown()` of `PurchaseOrderConcurrencyTest` and `InventoryConcurrencyTest` hardened (13.4). No application change. | 295, 4,397 |
| A | Documentation | `ARCHITECTURE.md`, `README.md`, this addendum. No code changed. | 295, 4,397 (13.5) |

### 13.3 Defects fixed

| ID | Defect | Evidence before the fix | Fix |
| --- | --- | --- | --- |
| D3 | Purchase order `update`, `cancel` and `destroy` did not re-check the order on a locked row. Confirmed by tests: a cancel overwrote a receive that finished at the same moment (order cancelled, stock added); a delete removed an order that had just been received; an edit changed the items after the supplier approved them, and changed a legacy order's items while it was received. A legacy-order edit and a receive could also deadlock (MySQL error 1213). | Separate-process tests; a parallel probe without pauses also reproduced the cancel and delete cases. The final 15 tests, run against the original code: 8 failed. | `cancel` and `destroy` lock the order row and re-check it. `update` locks the row first and refuses the save if the approval status changed, stock was added while the items were editable, or the order started or stopped waiting for the supplier. |
| C8 | A stale inventory edit form overwrote stock received after it was opened. | 15 new tests, run against the original code: 12 failed. | The edit form sends the values it was opened with. On the locked row, a field the user did not change keeps its current value; a field changed both by the user and by someone else refuses the whole save. Missing or invalid opening values are refused (decided when the fix was approved). |
| C5 | A purchase order edit form opened before someone else's edit silently undid that edit (lines, notes, supplier). Overlapping edits could leave `total_cost` different from the sum of the lines (107.50 against 93.50). | H3 tests pinned the behaviour. | Each edit form carries the order's version. The save is refused as a whole, and the form reloaded, when the order is no longer that version. Checked in `PurchaseOrderRequest` and again on the locked order and lines. |
| C6 | A supplier could approve or reject an order that staff had changed after the supplier's page was shown, even when the decision had waited behind the staff edit's lock. | H3 tests pinned the behaviour. | Every Approve and Reject carries the version the page showed. `SupplierApproval::decide()` refuses it on the locked order when the version differs (`CHANGED`) or is missing (`NO_VERSION`). |

Decisions recorded with the fixes:

- Missing or invalid versions and opening values are **refused**, not accepted as before.
- Stale purchase order edits are refused **as a whole**; there is no per-field merge for purchase orders. Inventory edits keep the strict same-field rule: the save is refused even when both people chose the same value.
- The version covers the supplier, notes and lines only. Status, approval, expiry and stock changes are handled by the D3 checks, so ordering or receiving an order does not invalidate an open form.

C5/C6 evidence on the original code: of the 23 new tests, 19 failed or errored, and the 4 that passed check behaviour that had to stay the same (for example, a double click still records one decision). Of the 120 existing tests that only gained the version in their payloads, 118 passed on the original code; the other 2 call the new `decide()` signature.

The full design is described in [ARCHITECTURE.md §9.1](ARCHITECTURE.md#91-concurrent-changes-and-out-of-date-forms).

### 13.4 Test-harness fix (H5)

This was not an application defect. In the concurrency tests, a pause point that a test armed but never reached stayed attached to the database connection. During `tearDown()`'s `migrate:fresh`, it could fire on a migration's own query and stop the rebuild part-way, leaving a broken test database for the tests that follow. The fix reconnects before the rebuild (`DB::purge()`), and the purchase classes also forget their `TransactionBeginning` listener. It was first applied to the new C5/C6 class (H4), then to the D3 and C8 classes (H5).

| Probe (a test that arms a pause point and never reaches it) | Before the fix | After the fix |
| --- | --- | --- |
| D3 class, statement pause point | rebuild stopped after 17 of 24 migrations | 24 of 24 |
| D3 class, transaction pause point | rebuild stopped after 19 of 24 migrations | 24 of 24 |
| C8 class, statement pause point | 24 of 24 (its pause points fire only when `inventory_items` is locked or written, and the migrations only read that table) | 24 of 24 (fix is preventive) |

### 13.5 Test baseline after H5

Run at the end of stage H5 against `chicago_chicken_inventory_test` (PHP 8.2.12, Laravel 12.69.3, PHPUnit 11.5): **295 tests passed, 4,397 assertions, 0 failures, 0 errors, 0 skipped**, in about 2 minutes 25 seconds.

| Test folder | Tests | Assertions | Change since F3 (§3) |
| --- | ---: | ---: | --- |
| `Feature/Admin` | 14 | 147 | — |
| `Feature/Analytics` | 18 | 207 | — |
| `Feature/Authentication` | 8 | 53 | — |
| `Feature/Integration` | 20 | 648 | +1 assertion (H4: one test now opens a real page to read the order version) |
| `Feature/Inventory` | 21 | 272 | +15 tests (H2) |
| `Feature/Notifications` | 12 | 129 | — |
| `Feature/Purchasing` | 138 | 1,696 | +38 tests (D3: 15, H4: 12 + 11) |
| `Feature/Reports` | 17 | 154 | — |
| `Feature/Storage` | 26 | 385 | — |
| `Feature/System` | 7 | 582 | — |
| `Feature/WasteExpiry` | 9 | 106 | — |
| `Unit/Storage` | 5 | 18 | — |
| **Total** | **295** | **4,397** | +53 tests, +724 assertions |

New test classes:

| Class | Tests | Assertions | Covers |
| --- | ---: | ---: | --- |
| `Purchasing/PurchaseOrderConcurrencyTest` | 15 | 123 | D3, separate processes |
| `Purchasing/PurchaseOrderStaleVersionTest` | 12 | 216 | C5 and C6, separate processes |
| `Purchasing/PurchaseOrderVersionTest` | 11 | 160 | C5 and C6 within one process |
| `Inventory/InventoryConcurrencyTest` | 7 | 63 | C8, separate processes |
| `Inventory/InventoryStaleEditTest` | 8 | 106 | C8 within one process |

- No test was removed and no assertion was weakened. Tests that pinned a defect (`test_characterization_*` in the D3 and H3 investigations) were replaced by tests of the intended behaviour when the defect was fixed.
- Per-test comparison: between H3 and H4, 227 tests kept their assertion count, 45 gained exactly one (the helper that opens the real page asserts it loads) and none lost any. Between H4 and H5 every test is identical.
- Repeated runs: the concurrency classes passed in 5 of 5 runs in H4 (together with `PurchaseOrderTest` after them, to show the database is left usable) and the D3 and C8 classes in 3 of 3 independent runs in H5.
- **Stage A did not run the tests**, because it was not allowed to access any database. It changed only the three Markdown files, shown by comparing the hashes of every project file before and after; the baseline above therefore still applies.

### 13.6 Routes and main database

- **Routes:** 91. The declared-route snapshot (URI, methods, name, middleware, action) is byte-identical at the end of F3 and in every later checkpoint, before and after each stage (D3 investigation, D3 fix, H2, H3, H4, H5, and before stage A). The read-only stages G and H1 had no checkpoint.
- **Main database:** `CHECKSUM TABLE` of all 20 tables was identical before and after each stage that took it (D3 investigation, D3 fix, H2, H4, H5). No checksums were taken in G and H1 (read-only, no checkpoint), H3 or A; H1, H3 and A were not allowed to access the main database.
- **Difference from §5:** 19 tables still have the checksums listed in §5. `sessions` differs: 4200609626 up to the end of H2, 2956761125 from the start of H4. No checksums were taken in between (H3 was not allowed to access the main database). The tests cannot write to the main database (§3), and every stage's own before-and-after checksums match. The most likely cause is that the application was used through the development server, which uses the main database and stores sign-in sessions there; this has not been verified.

### 13.7 Earlier statements now superseded

| Section | Earlier statement | Now |
| --- | --- | --- |
| §3, §10, §11 item 5 | 242 tests, 3,673 assertions | 295 tests, 4,397 assertions (13.5) |
| §6 | Transactions and row locks only in `markOrdered`, `receive`, inventory update, storage allocation and supplier decisions | Also in purchase order `update`, `destroy` and `cancel` (D3); the purchase order update and supplier decisions also lock the order's lines |
| §7 | D3 is open | D3 fixed (13.3) |
| §10 | "No test runs two requests at the same time" | 34 tests (the three concurrency classes in 13.5) send a second real request from a separate PHP process, with its own database session, while the test's own request is paused or holding a lock |
| §5 | All 20 checksums identical to before the reorganisation | 19 identical; `sessions` changed (13.6) |

### 13.8 Known remaining defects and limitations

Still open from §7, unchanged: **D1, D2, D4, D5, D6, D7, L1, L2**. Found later and parked, each needing its own approval:

| ID | Defect or limitation | Effect |
| --- | --- | --- |
| C7 | `PurchaseStatusController::updateExpiry` takes no lock. Its status check is stable (a received order cannot become un-received). | Two simultaneous corrections of the same expiry date keep the last one saved. Low impact. |
| I1 | Two receives of different orders containing the same items in opposite line order lock the inventory rows in opposite order. | MySQL rolls one back (error 1213) and that person sees an error page; the data stays consistent and a retry works. |
| I2 | `receive` checks unit compatibility before its transaction. If an item's unit changes in that gap, `addReceivedStock` skips the line. | The order is marked received but that line's stock is never added. |
| I3 | An inventory item deleted while an order containing it is being received. | Error page and full rollback; no data damage; a retry works. |
| I4 | `InventoryItemController::destroy` checks storage assignments without a lock. | An assignment made at the same moment makes the delete fail on the foreign key (error 1451): an error page, no data damage. |
| I5 | An inventory item deleted between the order form's validation and the pricing of its lines. | Error page; nothing saved. |
| I6 | The daily alert check reads every item first and checks stock on that copy. | A receive in between can produce a false "low stock" alert, which then suppresses the next real one for that item. |

Test-suite limitations:

- The three concurrency classes each keep their own copy of the pause-point and second-process helpers.
- The header comment of `tests/Support/concurrent-request.php` names only `PurchaseOrderConcurrencyTest`, although all three classes use it.
- The concurrency classes take most of the suite's running time.

Architecture follow-ups proposed after H5 and **not approved**: moving the controller transactions of §9.1 into services; computing the supplier portal's order versions in the controllers instead of with `@inject` in `_pending-table.blade.php`; sharing the concurrency helpers in one trait; moving the remaining inline validation into Form Requests. Models stay in `app/Models` (§5); any proposal to group them by module needs its own compatibility investigation and approval.

*Status update (10 December 2026): the second of these follow-ups, computing the order versions in the controllers, was approved and completed as stage C ([§14](#14-addendum-stage-c)). The others are still not approved.*

### 13.9 Verified behaviour versus untested assumptions (update to §10)

**Verified by executed tests:** each scenario listed in 13.3, with real requests overlapping in separate database sessions, on this computer's MariaDB 10.4 with its default isolation level (REPEATABLE READ).

**Assumed, not tested:**

- **Other overlaps.** Only the scenarios in the concurrency tests are covered; I1 to I6 and C7 have no tests.
- **Timing.** A blocked request is recognised when MySQL shows it waiting for more than 250 ms. A very slow or heavily loaded computer could make these tests unreliable; none has failed so far.
- **Browser behaviour.** The tests post the version and opening values read from the server's HTML. `public/js/supplier-orders.js`, which copies each button's version into the decision dialog, is not covered by automated tests.
- **Other database servers and settings** (MySQL 8, another isolation level) were not tested.

**Recommended manual checks, in addition to §11:**

1. Open the same purchase order's edit page in two tabs, save one, then save the other: the second must be refused and the form reloaded with the first tab's changes.
2. As a supplier, open an order; as staff, change that order; then approve it from the supplier's page: the approval must be refused and the order page reloaded. Try it from the pending list as well as from the order page.
3. Open an inventory item's edit page, receive a purchase order containing that item, then save the edit without changing the quantity: the received stock must be kept.

### 13.10 Evidence

Checkpoints in `C:\Users\user\Documents\Chicago-Chicken-City-backups\`:

| Checkpoint | Contents |
| --- | --- |
| `2026-12-10-d3-concurrency-investigation` | Tests before, the tests that pinned D3, a parallel probe without pauses, hashes, routes, main-database checksums |
| `2026-12-10-d3-concurrency-fix` | Controller diffs, the new tests run against the original code, JUnit log, hashes, routes, main-database checksums |
| `2026-12-10-h2-c8-inventory-fix` | Archive (app, resources, tests, routes), diffs, new and updated tests run against the original code, repeated concurrency runs, JUnit log, routes, main-database checksums |
| `2026-12-10-h3-c5-c6-investigation` | Archive, the tests that pinned C5 and C6 and their repeated runs, JUnit log, hashes, routes (no database checksums) |
| `2026-12-10-h4-c5-c6-version-fix` | Archive (restore tested), diffs, new and updated tests run against the original code, per-test comparison with H3, repeated concurrency runs, harness probe, JUnit log, routes, main-database checksums |
| `2026-12-10-h5-test-harness-teardown` | Archive (restore tested), diffs, probe results before and after the fix and the probe files, independent class runs, JUnit log, routes, main-database checksums |
| `2026-12-10-stageA-documentation-refresh` | The three documents before stage A (archive, restore tested), `git status`, hashes of every project file before and after, route snapshot (no database access) |

## 14. Addendum: stage C

*Added 10 December 2026. Sections 1 to 13 above are unchanged, apart from the dated notes that point here.*

### 14.1 Scope

Stage C was one of four architecture follow-ups proposed after stage H5 (§13.8). It was approved on its own; the others (B, D and E below) were not started. Like the reorganisation in §1 to §12, it was meant to **change no behaviour**: the supplier portal sends the same pages, with the same order versions, as before.

The same safety rules applied: a verified checkpoint before the change; tests only on `chicago_chicken_inventory_test`; the main database only read, for checksums; no route, schema or data change; nothing staged, committed, stashed or reset in Git.

### 14.2 Architectural improvement

**Before.** The supplier portal's pending-order list (`resources/views/supplier-portal/orders/_pending-table.blade.php`), shown on the pending page and on the supplier dashboard, resolved the `PurchaseOrderLines` service itself with `@inject` and called `version()` for each row. It was the only view in the application that called a service.

**After.** The controllers that render the list work out the versions and pass them to the view:

- `SupplierPortal\OrderController::pending` passes `orderVersions` (order id → version) for the orders on the current page of the list.
- `SupplierPortal\DashboardController::index` passes `orderVersions` for the 10 orders the dashboard lists.
- The view only reads `$orderVersions[$order->getKey()]` for each row. No view resolves or calls a service any more. A list shown without its versions fails with an error instead of sending an empty version.

The version is still calculated only by `PurchaseOrderLines::version()`, on the same orders with the same loaded lines. Nothing else changed: the hidden `version` fields, the `data-version` attributes, `public/js/supplier-orders.js`, `SupplierApproval`, and the D3, C5 and C6 checks. The principle "views only display" is now in [ARCHITECTURE.md §1](ARCHITECTURE.md#1-overview-and-technology-stack).

### 14.3 Files changed

| File | Lines added / removed | Change |
| --- | ---: | --- |
| `app/Http/Controllers/SupplierPortal/OrderController.php` | +11 / −6 | `pending()` receives `PurchaseOrderLines` (method injection, as `show()` already did) and passes `orderVersions`; the query and the pagination (10 per page) are unchanged |
| `app/Http/Controllers/SupplierPortal/DashboardController.php` | +8 / −2 | `index()` receives `PurchaseOrderLines` and passes `orderVersions`; the pending-orders query is unchanged but now runs before the approval-count query (both only read) |
| `resources/views/supplier-portal/orders/_pending-table.blade.php` | +3 / −3 | `@inject` removed; each row reads its version from `orderVersions`; the comment says the controller must provide it |
| `tests/Feature/Purchasing/PurchaseOrderVersionTest.php` | +48 / −0 | One new test (14.4) |

### 14.4 Evidence

**HTML equivalence.** A scratch test, kept in the checkpoint and not part of the suite, rendered three pages: the pending list (pages 1 and 2) and the supplier dashboard. It used fixed data: 12 orders waiting for one supplier, each with its own lines and so its own version, plus an answered order and another supplier's waiting order. The clock and the CSRF token were fixed.

- On the original code, two runs gave byte-identical pages, so the capture is deterministic.
- After the change, every page is **byte-identical** to the original:

| Page | Size | `data-version` attributes |
| --- | ---: | ---: |
| Pending list, page 1 | 61,765 bytes | 20 (10 orders × Approve and Reject) |
| Pending list, page 2 | 26,784 bytes | 4 (2 orders) |
| Supplier dashboard | 71,154 bytes | 20 (10 orders) |

**New test.** `PurchaseOrderVersionTest::test_the_pending_list_and_dashboard_get_each_rows_version_from_the_controller` (32 assertions). On each of the three pages above, it checks that:

- the controller passes exactly the versions of the orders the page lists, in list order;
- each row's Approve and Reject buttons carry that row's own version;
- there are no other decision buttons.

Run against the original code, it **errored** (`Undefined array key "orderVersions"`); with the change it passes.

**Relevant classes,** run on their own after the change:

| Class | Tests | Assertions | Compared with H5 |
| --- | ---: | ---: | --- |
| `Purchasing/SupplierPortalTest` | 27 | 319 | identical |
| `Purchasing/PurchaseOrderVersionTest` | 12 | 192 | +1 test, +32 assertions (the new test) |
| `Purchasing/QA02BSupplierApprovalRequiredTest` | 12 | 163 | identical |
| `Purchasing/PurchaseOrderStaleVersionTest` (C5, C6) | 12 | 216 | identical |
| `Purchasing/PurchaseOrderConcurrencyTest` (D3) | 15 | 123 | identical |
| `Inventory/InventoryConcurrencyTest` (C8) | 7 | 63 | identical |
| `System/RouteContractTest` | 3 | 376 | identical |
| `System/PageAccessMatrixTest` | 2 | 197 | identical |

The concurrency classes passed twice: on their own and in the full suite.

**Full suite:**

- **296 tests passed, 4,429 assertions, 0 failures, 0 errors, 0 skipped**, no risky tests, in about 2 minutes 19 seconds.
- The JUnit log was compared test by test with H5: all 295 earlier tests are present with the same assertion count and result, and the only addition is the new test.
- The application log gained only the deliberate entry written by `DatabaseConnectionTest` (§3).
- The test database was left with its 24 migrations and no data.

**Routes and main database:**

- Routes: 91, with the declared-route snapshot identical before and after.
- Main database: `CHECKSUM TABLE` of all 20 tables (read-only) was identical before and after, and identical to the end of H5.

**Working tree:** hashes of every project file before and after show only the four files in 14.3 changed, plus `.phpunit.result.cache`, which PHPUnit rewrites on every run. The `git status` entries, HEAD, the stash and the staged list are unchanged.

### 14.5 Test baseline after stage C

**296 tests, 4,429 assertions.** Compared with the per-folder table in §13.5, only `Feature/Purchasing` changed: **139 tests, 1,728 assertions** (+1 test, +32 assertions). All other folders are unchanged.

### 14.6 Status of the architecture follow-ups

| Stage | Proposal | Status |
| --- | --- | --- |
| A | Documentation refresh | Done (§13) |
| B | Move the controller transactions of [ARCHITECTURE.md §9.1](ARCHITECTURE.md#91-concurrent-changes-and-out-of-date-forms) into services | Not approved |
| C | Compute the supplier portal's order versions in the controllers | **Done** (this section) |
| D | Share the concurrency test helpers in one trait | Not approved |
| E | Move the remaining inline validation into Form Requests | Not approved |

Models stay in `app/Models`. Any proposal to group them by module needs its own compatibility investigation and approval (§6 of [ARCHITECTURE.md](ARCHITECTURE.md#6-models-and-relationships)).

The known defects and limitations in §7 and §13.8 are unchanged by stage C.

**Untested:** the browser itself. The HTML is identical and `public/js/supplier-orders.js` did not change, so the decision dialogs should behave as before. Manual check 2 in §13.9, which includes approving from the pending list, still applies; rejecting from the pending list and from the dashboard is worth checking the same way.

### 14.7 Checkpoints

Kept in `C:\Users\user\Documents\Chicago-Chicken-City-backups\`:

| Checkpoint | Contents |
| --- | --- |
| `2026-12-10-stageC-pending-versions-in-controllers` | Archive of the code before the change (restore tested: 278 files), `git status`, hashes, routes and main-database checksums before and after, diffs of the four files, the captured HTML before and after with the capture test, the new test's run against the original code, the class runs, the full-suite log, the JUnit log and the per-test comparison with H5 |
| `2026-12-10-stageC-documentation` | The three documents before this documentation update (archive, restore tested), `git status`, hashes of every project file before and after, route snapshot (no database access, no test run) |

## 15. Addendum: unused-file deletion

*Added 10 December 2026. Sections 1 to 14 are unchanged, except for the dated correction and status line added to §8.*

### 15.1 Scope

A new read-only audit repeated the §8 search for every view, public asset, class, seeder and configuration file. Views were searched by name and by `<x-…>` tag; every match that could be a route name, or part of a longer file name, was checked by reading the file. No view name is built from a variable. The approved deletion stage then removed the files below. No application code, test, route or database record was changed.

### 15.2 Correction to §8: `public/css/storage.css`

§8 marked this file **KEEP** because `resources/views/storage/_styles.blade.php` was thought to load it. That was wrong. The partial loads `css/ccc-storage.css`, and the earlier search matched `storage.css` inside that longer name. Every checkpoint archive, back to the one taken before the reorganisation (`2026-12-10-before-mvc-refactor`), shows the same partial loading only `ccc-storage.css`. The only file that ever linked `storage.css` is an old copy of a storage view kept in an ignored local backup folder (`storage/app/storage-quantity-backup-20261012-151116/`), which no page uses. The file was therefore unused before the reorganisation began, and it was deleted.

### 15.3 Files deleted

| File | Size | Purpose | Evidence that nothing uses it |
| --- | ---: | --- | --- |
| `resources/views/dashboard.blade.php` | 8,795 bytes | Old standalone dashboard (Bootstrap from a CDN) | No `view()`, `@include`, `@extends` or route renders it; `'dashboard'` is only a route name. Replaced by `dashboard/admin` and `dashboard/staff` |
| `resources/views/welcome.blade.php` | 82,540 bytes | Laravel's default welcome page | Nothing renders it; `/` redirects to the login page or home page |
| `resources/views/partials/navbar.blade.php` | 2,550 bytes | Old navigation bar | Not included anywhere (the old dashboard drew its own navbar). Replaced by `partials/app-sidebar` and `partials/app-topbar` |
| `public/css/dashboard.css` | 4,245 bytes | Styles for the old dashboard | No `<link>`, `@import` or `asset()` |
| `public/css/staff.css` | 2,981 bytes | Styles for the old staff pages | Same as above |
| `public/css/storage.css` | 3,406 bytes | First storage stylesheet | See §15.2 |
| `public/images/chicago-image.png` | 8,158 bytes | Unused picture (new finding) | Its name appears nowhere: not in views, CSS `url()`, scripts or tests, and no image path is built dynamically. Only `chicago-logo-transparent.png` is used |
| `tests/Unit/.gitkeep` | 0 bytes | Kept the empty `tests/Unit` folder in Git (new finding) | The folder now holds `Storage/CapacityUsageTest.php` |
| `ystem and MySQL database setup` + U+F022 (repository root) | 5,482 bytes | A saved list of file paths from 15 October 2026, probably from a typing slip | Never tracked by Git and not used by anything. It was deleted by its exact name, not by a wildcard |

The front-end build files (`vite.config.js`, `package.json`, `package-lock.json`, `resources/css/app.css`, `resources/js/app.js`, `resources/js/bootstrap.js`) were **kept**. Since `welcome.blade.php` was the only page using `@vite`, no page loads them now; removing them is a separate decision.

**Not changed in this stage** (each needs its own approval): `StorageLocationSeeder` and `StorageLocationQuantityDemoSeeder` (unused by code, but they can be run by hand), the `/admin/check` route (D7), the build files above, and the other known defects.

### 15.4 Verification

| Check | Result |
| --- | --- |
| References left in code | None: no file in `app`, `routes`, `resources`, `config`, `bootstrap`, `database`, `tests` or `public` names a deleted file |
| Compiled views | `php artisan view:clear` run (137 compiled views removed); pages were recompiled from the remaining views by the test run |
| Full test suite (dedicated test database) | **300 tests, 4,475 assertions**, all passing. Every test has the same name, assertion count and result as before the deletion. (300 = the 296 of §14 plus the 4 class-name compatibility tests in `tests/Feature/System/ModelClassNameCompatibilityTest.php`, added in a later, separately approved stage) |
| Routes | 91, identical to the snapshot taken before the deletion |
| Main database | `CHECKSUM TABLE` (read-only) of all 20 tables identical before and after |
| `git diff --check` | No whitespace errors |

### 15.5 Checkpoint

| Checkpoint | Contents |
| --- | --- |
| `2026-12-10-unused-file-deletion` | Archive of the project before the deletion, including the stray root file (restore tested: 289 files), a separate copy of the stray file, the size and hash of every deleted file, `git status` and hashes of every project file before and after, routes and main-database checksums before and after, the full-suite log, the JUnit log and the per-test comparison |
