# Chicago Chicken City — System Architecture

This document describes how the Food & Beverage Inventory Management System is organised, which part of the code is responsible for what, and how to add a feature without breaking that structure. For installation and day-to-day use, see [README.md](README.md). For the evidence that the reorganisation changed no behaviour, and for the later concurrency fixes, see [REFACTORING_VERIFICATION.md](REFACTORING_VERIFICATION.md).

It describes the code as of 10 December 2026, after stage C (296 tests; see [§13](#13-automated-tests)). Where the code does not yet follow one of the principles below, the exception is stated in the section concerned.

Contents:

1. [Overview and technology stack](#1-overview-and-technology-stack)
2. [Users and roles](#2-users-and-roles)
3. [Modules and responsibilities](#3-modules-and-responsibilities)
4. [Directory structure](#4-directory-structure)
5. [MVC responsibilities by module](#5-mvc-responsibilities-by-module)
6. [Models and relationships](#6-models-and-relationships)
7. [Controllers](#7-controllers)
8. [Form Requests and validation](#8-form-requests-and-validation)
9. [Services and business logic](#9-services-and-business-logic)
10. [Shared components](#10-shared-components)
11. [Routes, middleware and authorization](#11-routes-middleware-and-authorization)
12. [Database tables and cross-module dependencies](#12-database-tables-and-cross-module-dependencies)
13. [Automated tests](#13-automated-tests)
14. [Adding a new feature](#14-adding-a-new-feature)

---

## 1. Overview and technology stack

The system manages the stock, suppliers, purchase orders, storage locations and waste records of a fried-chicken restaurant. Staff run the daily operations, administrators also see management analytics and manage accounts, and suppliers use a separate portal to approve or reject the purchase orders placed with them.

| Layer | Technology |
| --- | --- |
| Language and framework | PHP 8.2, Laravel 12 (verified on PHP 8.2.12, Laravel 12.69.3) |
| Database | MySQL / MariaDB from XAMPP, the only supported connection |
| Views | Blade templates with plain CSS and JavaScript served from `public/` (no front-end build step is used by the application pages) |
| PDF export | `barryvdh/laravel-dompdf` |
| Notifications | Laravel database notifications, shown in the app only (no email or SMS) |
| Tests | PHPUnit 11, on the separate MySQL database `chicago_chicken_inventory_test`: most tests use `RefreshDatabase`; the concurrency tests run a second request in a separate PHP process and rebuild the test database instead (see [§13](#13-automated-tests)) |

Architectural principles:

- **Thin controllers.** Controllers receive the request, call the model or service that does the work, and return a view or redirect. *Exception:* the transactions that lock a purchase order or an inventory item are still written in their controllers (`Purchasing\PurchaseController`, `Purchasing\PurchaseStatusController`, `Inventory\InventoryItemController`). They were deliberately left in place by the reorganisation and extended there by the concurrency fixes; see [§9.1](#91-concurrent-changes-and-out-of-date-forms).
- **Validation in Form Requests.** Field rules live in `app/Http/Requests/<Module>/`. Checks that need the database state or several records at once live in a service. A few small forms are still validated in the controller; they are listed in [§8](#8-form-requests-and-validation).
- **Business rules in services and models.** Anything that changes several records, must run in a transaction or is reused by more than one controller should be a service in `app/Services/<Module>/` (`SupplierApproval` and `StorageAllocation` are examples). Rules about a single record (for example "can this order be received?") are model methods.
- **Server-side truth.** Prices, totals, dates and statuses are always worked out on the server; values sent by the browser for them are ignored.
- **Views only display.** Blade views show the data their controller gives them; they do not resolve or call services. Values a view needs that come from a service, such as the version of each purchase order on a supplier page, are worked out by the controller and passed to the view (stage C; see [§9.1](#91-concurrent-changes-and-out-of-date-forms)).
- **Safe under simultaneous use.** A change that depends on a record's current state re-checks it on a locked row inside a transaction. Edit forms send what they were opened on, so a save never silently undoes someone else's change ([§9.1](#91-concurrent-changes-and-out-of-date-forms)).
- **One folder per module** for controllers, requests, services, views and tests. Models stay together in `app/Models` (see [§6](#6-models-and-relationships)).

## 2. Users and roles

`users.role` holds one of three roles (`App\Models\User::ROLES`):

| Role | Can use | Home page after sign-in |
| --- | --- | --- |
| `admin` (Administrator) | All internal modules, every report, the executive dashboard, Staff Management, Supplier Accounts, Supplier Approvals | `/dashboard` (executive dashboard) |
| `staff` (Staff) | All internal modules, the Inventory, Storage and Waste reports, the staff dashboard | `/dashboard` (staff dashboard) |
| `supplier` (Supplier) | The supplier portal only, limited to the orders of the supplier record the account is linked to (`users.supplier_id`) | `/supplier` |

Every role can use the Notification Center and sign out. An account with `is_active = false` is signed out on its next request (`EnsureAccountIsActive`).

## 3. Modules and responsibilities

| Module | Responsibility |
| --- | --- |
| **Authentication** | Sign-in, sign-out, sending each role to its own home page, blocking disabled accounts. |
| **Module 1 — Food & Beverage Inventory** | Inventory items with category, unit (`kg`, `litre`, `pcs`), stock quantity, minimum stock and unit price; stock status and low-stock alerts. |
| **Module 2 — Supplier & Purchase Management** | Supplier records; multi-item purchase orders priced from the inventory; the supplier approval workflow; delivery progress (ordered, cancelled, received); receiving stock into inventory once; delivery expiry dates. |
| **Supplier Portal** (part of Module 2) | Suppliers read their own orders, approve or reject the ones waiting for them, and update their contact details and password. |
| **Module 3 — Food Storage & Inventory Location** | Storage locations with capacity and temperature limits; assigning inventory stock to locations, transferring it and correcting it; manual temperature readings; capacity and storage alerts; storage activity history. |
| **Module 4 — Waste & Expiry** | Records of wasted or expired food with reason, quantity and dates. |
| **Reports & Analytics** | Six reports (Inventory, Purchases, Suppliers, Storage, Waste & Expiry, Operational Summary) with filters, CSV and PDF export. |
| **Dashboards** | Staff dashboard (today's work) and the administrators' executive dashboard (key figures, charts and insights for a reporting period). |
| **Administration** | Staff accounts, supplier portal accounts and a read-only monitor of supplier approvals. |
| **Notifications** | In-app alerts for low stock, expiry, purchase order events, waste records and account changes, with a daily check. |

## 4. Directory structure

Only project files are shown (not `vendor/`, `node_modules/` or `storage/`).

```
app/
├── Http/
│   ├── Controllers/
│   │   ├── Controller.php                     base controller
│   │   ├── DashboardController.php            staff and executive dashboards (shared)
│   │   ├── NotificationController.php         Notification Center (shared)
│   │   ├── Admin/                             StaffController, SupplierAccountController, SupplierApprovalController
│   │   ├── Auth/                              LoginController
│   │   ├── Inventory/                         InventoryItemController
│   │   ├── Purchasing/                        PurchaseController, PurchaseStatusController, SupplierController
│   │   ├── Reports/                           ReportController
│   │   ├── Storage/                           StorageActivity-, StorageAssignment-, StorageLocation-,
│   │   │                                      StorageMonitoring-, StorageTransferController
│   │   ├── SupplierPortal/                    DashboardController, OrderController, ProfileController
│   │   └── WasteExpiry/                       WasteExpiryRecordController
│   ├── Middleware/                            AdminMiddleware, EnsureAccountIsActive, NoCacheMiddleware, RoleMiddleware
│   └── Requests/
│       ├── Admin/                             StaffAccountRequest, SupplierAccountRequest
│       ├── Inventory/                         InventoryItemRequest
│       ├── Purchasing/                        PurchaseOrderRequest, SupplierRequest
│       ├── Storage/                           AssignInventory-, CorrectAssignment-, StorageLocation-,
│       │                                      TemperatureReading-, TransferInventoryRequest
│       └── WasteExpiry/                       WasteExpiryRecordRequest
├── Models/                                    all Eloquent models (one folder, see §6)
├── Notifications/                             InventoryAlert
├── Observers/                                 ActivityObserver, AlertObserver
├── Policies/                                  PurchasePolicy (supplier portal)
├── Providers/                                 AppServiceProvider (observers, gates, view composer, pagination view)
├── Reports/                                   one builder per report, plus ReportExporter, ReportFilters, ReportFormat
├── Services/
│   ├── AlertService.php                       shared: who is notified about what
│   ├── Analytics/                             BusinessMetrics, ExecutiveDashboard
│   ├── Purchasing/                            PurchaseOrderLines, SupplierApproval
│   └── Storage/                               StorageAllocation, StorageMonitor
└── Support/                                   small shared value objects and helpers
                                               (CapacityUsage, ChartScale, MonthlyTotals, Quiet,
                                               ReportingPeriod, WasteCostEstimator)
bootstrap/app.php                              routing, middleware aliases, "database unavailable" page
database/
├── migrations/                                24 migrations
├── seeders/                                   ChicagoChickenDemoSeeder and the per-module demo seeders
└── factories/                                 UserFactory
public/
├── css/                                       ccc-app.css (shared), ccc-storage.css (Module 3)
├── images/                                    chicago-logo-transparent.png (the logo)
└── js/                                        ccc-app.js, auth-history.js (shared), purchase-form.js,
                                               storage-forms.js, supplier-orders.js
resources/views/
├── layouts/app.blade.php                      the signed-in page layout
├── partials/                                  sidebar, top bar, flash messages, pagination
├── components/                                <x-...> Blade components (icons, stat cards, charts, badges, ...)
├── auth/                                      login page
├── dashboard/                                 admin.blade.php, staff.blade.php and their partials (admin/ holds the
│                                              executive dashboard's sections)
├── inventory/                                 Module 1
├── suppliers/                                 Module 2: supplier records
├── purchases/                                 Module 2: purchase orders
├── supplier-portal/                           Module 2: supplier portal (orders/ and profile)
├── storage/                                   Module 3: locations/, assignments/, transfers/, monitoring/, activity/
├── waste-expiry/                              Module 4
├── reports/                                   on-screen report and the PDF template
├── admin/                                     staff/, supplier-accounts/, supplier-approvals/
├── notifications/                             Notification Center
└── errors/                                    database-unavailable page
routes/
├── web.php                                    every page route (one file, grouped by module)
└── console.php                                inventory:check-alerts command and its schedule
tests/                                         see §13
```

The unused files found by the unused-file audit were deleted on 10 December 2026: the old `dashboard`, `welcome` and `partials/navbar` views, the stylesheets `dashboard.css`, `staff.css` and `storage.css`, and the image `chicago-image.png`; see [REFACTORING_VERIFICATION.md §15](REFACTORING_VERIFICATION.md#15-addendum-unused-file-deletion). Laravel's front-end build files (`vite.config.js`, `package.json`, `resources/css/app.css`, `resources/js/`) are kept, although no page loads them since `welcome.blade.php` was removed; the pages use the plain files in `public/`.

## 5. MVC responsibilities by module

| Module | Routes (name prefix) | Controllers | Form Requests | Services / helpers | Models | Views |
| --- | --- | --- | --- | --- | --- | --- |
| Authentication | `login`, `logout` | `Auth\LoginController` | — (validated in the controller) | — | `User` | `auth/` |
| Inventory | `inventory.*` | `Inventory\InventoryItemController` | `Inventory\InventoryItemRequest` | `AlertService` (stock alerts, through `AlertObserver`) | `InventoryItem` | `inventory/` |
| Suppliers | `suppliers.*` | `Purchasing\SupplierController` | `Purchasing\SupplierRequest` | — | `Supplier` | `suppliers/` |
| Purchase orders | `purchases.*` | `Purchasing\PurchaseController` (create, edit, delete, list, show); `Purchasing\PurchaseStatusController` (ordered, cancel, receive, expiry date) | `Purchasing\PurchaseOrderRequest` (receive and expiry date: inline rules) | `Purchasing\PurchaseOrderLines` (pricing, lines, order version), `AlertService` | `Purchase`, `PurchaseItem` | `purchases/` |
| Supplier portal | `supplier.*` | `SupplierPortal\DashboardController`, `OrderController`, `ProfileController` | — (small inline rules) | `Purchasing\SupplierApproval`, `Purchasing\PurchaseOrderLines` (order versions, worked out in the controllers); `PurchasePolicy` | `Purchase`, `Supplier`, `User` | `supplier-portal/` |
| Storage | `storage-locations.*`, `storage.*` | `Storage\StorageLocationController`, `StorageAssignmentController`, `StorageTransferController`, `StorageMonitoringController`, `StorageActivityController` | `Storage\StorageLocationRequest`, `AssignInventoryRequest`, `CorrectAssignmentRequest`, `TransferInventoryRequest`, `TemperatureReadingRequest` | `Storage\StorageAllocation`, `Storage\StorageMonitor`, `Support\CapacityUsage` | `StorageLocation`, `StorageAssignment`, `StorageMovement`, `StorageTemperatureReading` | `storage/` |
| Waste & Expiry | `waste-expiry.*` | `WasteExpiry\WasteExpiryRecordController` | `WasteExpiry\WasteExpiryRecordRequest` | `AlertService` (waste alerts) | `WasteExpiryRecord` | `waste-expiry/` |
| Reports | `reports.*` | `Reports\ReportController` | — (filters validated in `ReportController::filters()` into an `App\Reports\ReportFilters` value object) | `app/Reports/*Report`, `ReportExporter`, `Analytics\BusinessMetrics`, `Support\ReportingPeriod`, `Support\WasteCostEstimator` | all module models (read-only) | `reports/` |
| Dashboards | `dashboard` | `DashboardController` | — (`ReportingPeriod::fromRequest`) | `Analytics\ExecutiveDashboard`, `Analytics\BusinessMetrics`, `AlertService` (daily check) | all module models (read-only) | `dashboard/` |
| Administration | `admin.*` | `Admin\StaffController`, `Admin\SupplierAccountController`, `Admin\SupplierApprovalController` | `Admin\StaffAccountRequest`, `Admin\SupplierAccountRequest` | — | `User`, `Supplier`, `Purchase` | `admin/` |
| Notifications | `notifications.*` | `NotificationController` | — | `AlertService`, `Notifications\InventoryAlert`, `Observers\AlertObserver` | Laravel `DatabaseNotification` | `notifications/`, `components/notification-icon` |

## 6. Models and relationships

All models are in `app/Models`. They are deliberately not split into module folders: the database stores model class names (`activity_logs.subject_type` and `notifications.notifiable_type` hold values such as `App\Models\Purchase`), so moving a model would break existing records.

| Model | Table | Relationships | Notable rules |
| --- | --- | --- | --- |
| `User` | `users` | belongsTo `Supplier` (supplier accounts only) | `ROLES`, `isAdmin()`, `isStaff()`, `isSupplier()`, `homeRoute()` |
| `InventoryItem` | `inventory_items` | hasMany `PurchaseItem`, hasMany `StorageAssignment` | `CATEGORIES`, `UNITS`, stock status; `assignedQuantity()`, `unassignedQuantity()` |
| `Supplier` | `suppliers` | hasMany `Purchase`; hasOne `User` (`account`, role `supplier`) | `approvalStats()` |
| `Purchase` | `purchases` | belongsTo `Supplier`; hasMany `PurchaseItem` (`items`, ordered by id); belongsTo `User` (`approvalResponder`) | `STATUSES` (pending, ordered, received, cancelled), `APPROVAL_STATUSES` (pending, approved, rejected; `NULL` for orders made before supplier approval existed); `canBeMarkedOrdered()`, `canBeReceived()`, `canBeCancelled()`, `addReceivedStock()`, `createWithItems()`; scopes `notCancelled`, `forSupplier`, `unpriced`, `awaitingApproval`, `open`, `expiryWatch` |
| `PurchaseItem` | `purchase_items` | belongsTo `Purchase`, belongsTo `InventoryItem` | `calculateSubtotal()`, `sumAmounts()` |
| `StorageLocation` | `storage_locations` | hasMany `StorageAssignment`, hasMany `StorageTemperatureReading`, hasOne latest reading | capacity and temperature limit labels |
| `StorageAssignment` | `storage_assignments` | belongsTo `InventoryItem`, belongsTo `StorageLocation` | changed only through `StorageAllocation` |
| `StorageMovement` | `storage_movements` | belongsTo `InventoryItem`, `StorageLocation` (`fromLocation`, `toLocation`), `User` | `TYPES` (assigned, transferred, corrected, removed); written only by `StorageAllocation`, never edited |
| `StorageTemperatureReading` | `storage_temperature_readings` | belongsTo `StorageLocation`, belongsTo `User` | `STATUSES`, `isWarning()` |
| `WasteExpiryRecord` | `waste_expiry_records` | — (the item is stored by name, see §12) | — |
| `ActivityLog` | `activity_logs` | belongsTo `User`; morphTo `subject` | `MODULES`; `record()` |

**Purchase order life cycle.** A new order is `pending` with approval `pending` and waits for the supplier. The supplier approves or rejects it in the portal (`SupplierApproval`). Staff can mark an approved order as `ordered`, and receive it (`received`), which adds every linked line's quantity to inventory exactly once (`Purchase::addReceivedStock`, guarded by `stock_added_at`). A `pending` or `ordered` order can be cancelled. Staff revising a rejected order sends it back to the supplier. Orders with no approval record (made before the approval step existed) can still be ordered and received. Every one of these changes is checked again on the locked order row, and edits or supplier decisions made from a page that no longer shows the order as it is are refused ([§9.1](#91-concurrent-changes-and-out-of-date-forms)).

## 7. Controllers

| Controller | Public actions | Responsibility |
| --- | --- | --- |
| `Auth\LoginController` | `showLoginForm`, `login`, `logout` | Sign-in and sign-out |
| `DashboardController` | `index` | Sends suppliers to the portal; for admins and staff, runs the daily alert check, then shows the executive dashboard (admins) or the staff dashboard (staff) |
| `NotificationController` | `index`, `open`, `markAsRead`, `markAllAsRead` | The signed-in user's own notifications only |
| `Inventory\InventoryItemController` | resource actions | Module 1 CRUD. `update` locks the item row and saves the edit field by field against the values the form was opened with (C8, [§9.1](#91-concurrent-changes-and-out-of-date-forms)); on the same locked row it refuses a unit change or a stock quantity below what is assigned to storage. `destroy` refuses to delete an item that is still assigned (checked without a lock; see I4 in [REFACTORING_VERIFICATION.md](REFACTORING_VERIFICATION.md#13-addendum-stages-d3-to-h5)) |
| `Purchasing\SupplierController` | resource actions | Supplier records; refuses to delete a supplier with purchase orders |
| `Purchasing\PurchaseController` | `index`, `create`, `store`, `show`, `edit`, `update`, `destroy` | Purchase order create/edit/delete and listing; uses `PurchaseOrderRequest` and `PurchaseOrderLines`. `edit` gives the form the order's version. `update` owns the update transaction: it locks the order row, refuses the save if the approval or stock state changed (D3), locks the lines and refuses it if the order is no longer the version the form was opened on (C5), then saves and handles the rejected-order resubmission. `destroy` re-checks on the locked row that no stock was added (D3) |
| `Purchasing\PurchaseStatusController` | `markOrdered`, `cancel`, `receive`, `updateExpiry` | Delivery progress. `markOrdered`, `cancel` and `receive` re-check the order on a locked row (`lockForUpdate`) inside a transaction. `receive` and `updateExpiry` validate the expiry date inline, after their status check; `updateExpiry` takes no lock (C7) |
| `SupplierPortal\DashboardController` | `index` | Supplier home page: counts and orders waiting for an answer. Passes the version of each listed order (`orderVersions`, order id → version) for their Approve and Reject buttons |
| `SupplierPortal\OrderController` | `pending`, `history`, `show`, `approve`, `reject` | The supplier's own orders; every action is checked by `PurchasePolicy`. `pending` passes the version of each order on the current page (`orderVersions`), and `show` the order's version (`version`); `approve` and `reject` pass the version sent with the decision to `SupplierApproval` and turn its result into a message. The rejection reason is validated inline and its errors are shown on the order page |
| `SupplierPortal\ProfileController` | `show`, `updateContact`, `updatePassword` | The supplier's phone, address and password |
| `Storage\StorageLocationController` | resource actions, `clearLegacyCount` | Locations, overview and details |
| `Storage\StorageAssignmentController` | `index`, `create`, `store`, `edit`, `update`, `destroy` | Which items are kept where (through `StorageAllocation`) |
| `Storage\StorageTransferController` | `index`, `create`, `store` | Transfers between locations (through `StorageAllocation`) |
| `Storage\StorageMonitoringController` | `index`, `createReading`, `storeReading` | Capacity, temperature readings and storage alerts |
| `Storage\StorageActivityController` | `index` | Storage history from the activity log |
| `WasteExpiry\WasteExpiryRecordController` | resource actions | Module 4 CRUD |
| `Reports\ReportController` | `index`, `show`, `export` | Authorises the report (`view-report` gate), validates filters, builds it, and sends the CSV/PDF download produced by `ReportExporter` |
| `Admin\StaffController` | `index`, `create`, `store`, `edit`, `update`, `destroy` | Staff accounts |
| `Admin\SupplierAccountController` | `index`, `create`, `store`, `edit`, `update`, `updateStatus` | Supplier portal accounts (linked to one supplier record; can be disabled) |
| `Admin\SupplierApprovalController` | `index` | Read-only monitor of orders awaiting suppliers and the response history |

## 8. Form Requests and validation

| Request | Used by | Notes |
| --- | --- | --- |
| `Inventory\InventoryItemRequest` | inventory store/update | The same field rules for create and edit (`FIELDS`). An edit must also send `original[...]`, the values the form was opened with (C8). If they are missing or invalid, nothing is saved: the browser is sent back to a freshly loaded edit form with the `OUTDATED_FORM` message (a JSON request gets a normal 422). |
| `Purchasing\SupplierRequest` | supplier store/update | Only the name is required |
| `Purchasing\PurchaseOrderRequest` | purchase store/update | Supplier (must exist and, when newly assigned, have an active portal account), notes, and item rows (at most 50; quantity > 0, at most 2 decimals, at most 1,000,000). Orders that are approved or have added stock accept no item changes, and an approved order always keeps its supplier. An edit must also send `version`, the version of the order the form was opened on (C5): a missing or malformed version gives `OUTDATED_FORM`, and `after()` compares it with the order's current version. A version error sends the browser back to a freshly loaded edit form (`failedValidation()`); a JSON request gets a normal 422. |
| `Storage\StorageLocationRequest` | location store/update | Capacity and temperature limits |
| `Storage\AssignInventoryRequest`, `CorrectAssignmentRequest`, `TransferInventoryRequest` | storage assignment, correction, transfer | Stock limits are checked again by `StorageAllocation` inside a transaction |
| `Storage\TemperatureReadingRequest` | temperature reading | Manual thermometer readings |
| `WasteExpiry\WasteExpiryRecordRequest` | waste store/update | Reason from a fixed list; the unit is free text (max 30 characters) |
| `Admin\StaffAccountRequest` | staff store/update | Editing a non-staff account gives 404 before validation |
| `Admin\SupplierAccountRequest` | supplier account store/update | Editing a non-supplier account gives 404 before validation |

Small forms that are still validated in the controller (no Form Request):

| Where | Input | Notes |
| --- | --- | --- |
| `Auth\LoginController::login` | email, password | Laravel's usual sign-in validation |
| `Purchasing\PurchaseStatusController::receive`, `updateExpiry` | `expiry_date` | Validated **after** the order's status is checked, so an order that cannot be received gives the status message, not a date error. Moving this into a Form Request would change that order. |
| `SupplierPortal\OrderController::reject` | `rejection_reason` (5 to 1,000 characters) | Checked by `PurchasePolicy` first; errors go back to the order page's reject form (`#respond`) |
| `Reports\ReportController::filters` | dates and the report's filters | Produces an `App\Reports\ReportFilters` value object |
| `WasteExpiry\WasteExpiryRecordController::create` | optional starting values in the URL | Invalid values are ignored, not reported |

Conventions:

- **Order of checks.** Middleware (sign-in, role) runs first, then route model binding (a missing record is a 404), then the Form Request, then the controller. Form Requests that must give 404 for the wrong kind of record read the already-bound model in `authorize()` and override `failedAuthorization()`; they never query the database just to decide the response order.
- **Two-stage purchase validation.** `PurchaseOrderRequest` checks the fields. Only when they pass does `PurchaseOrderLines::price()` check each row against the inventory (item chosen, no duplicates, supported unit, saved price, whole pieces) and the order total. Each row reports only its first problem. The controller turns those problems into a normal validation error response.
- **Server-side values.** Purchase prices, subtotals, totals, purchase dates and statuses are never taken from the form.
- **Edit forms say what they were opened on.** The inventory edit form sends `original[...]` and the purchase order edit form sends `version`. The Form Request requires them; the authoritative comparison is made again on the locked row in the controller ([§9.1](#91-concurrent-changes-and-out-of-date-forms)).

## 9. Services and business logic

| Service | Responsibility |
| --- | --- |
| `Services\AlertService` (shared) | Decides when an in-app notification is due and who receives it (never the person who acted). Low stock (once per drop), delivery expiry, purchase order events, supplier decisions, waste, staff accounts. `runDailyChecks()` is called on the first dashboard visit each day and by `php artisan inventory:check-alerts`. |
| `Services\Purchasing\PurchaseOrderLines` | Checks submitted purchase order rows against the inventory, prices them on the server (existing lines keep their ordered price, new items use the current inventory price), checks the order total, saves the lines (`sync()`, inside the controller's transaction) and tells whether they changed (`signature()`). Also gives the order's version (`version()`, `isVersion()`, `VERSION_PATTERN`; see [§9.1](#91-concurrent-changes-and-out-of-date-forms)). Returns problems as messages; never throws; opens no transaction. |
| `Services\Purchasing\SupplierApproval` | `decide()` records a supplier's approve/reject decision in a transaction. It locks the order row (only if the order still waits for this supplier), checks the version the supplier's page showed, records the decision and an activity-log entry, and notifies staff only when the decision was recorded. Returns `DECIDED`, `NOT_WAITING`, `CHANGED` or `NO_VERSION`; `SupplierPortal\OrderController` turns these into messages. Never changes the delivery status. |
| `Services\Storage\StorageAllocation` | All changes to storage assignments: assign, transfer, correct, remove. Runs in transactions with row locks, rejects over-allocation, writes `storage_movements` and activity-log entries, and ignores repeated submissions of the same form (`request_token`). |
| `Services\Storage\StorageMonitor` | Read-only storage figures: summary cards, capacity meters, storage alerts, unit totals (kg, litres and pieces are never added together). |
| `Services\Analytics\BusinessMetrics` | The business figures behind the executive dashboard and the Operational Summary report (inventory value, expenditure, orders by status, waste cost, supplier spend, alerts, monthly series). |
| `Services\Analytics\ExecutiveDashboard` | Assembles everything on the executive dashboard for one reporting period. |
| `app/Reports/*Report` | One builder per report (`InventoryReport`, `PurchaseReport`, `SupplierReport`, `StorageReport`, `WasteReport`, `OperationalSummaryReport`). |
| `app/Reports/ReportExporter` | Turns a built report into a PDF document or CSV text (formula-like cells are escaped). |

Rules kept on models because they concern one record: `Purchase::canBeReceived()`, `canBeMarkedOrdered()`, `canBeCancelled()`, `addReceivedStock()`, `incompatibleItems()`; `InventoryItem::assignedQuantity()`; `PurchaseItem::calculateSubtotal()`.

### 9.1 Concurrent changes and out-of-date forms

Two people, or two browser tabs, can change the same record at the same moment, or save a page opened before someone else changed it. Every change that depends on a record's current state is therefore made inside a transaction on a row locked with `lockForUpdate()`, and is checked again on that locked row. A refused change saves nothing and sends no notification.

| Action | Where | Locks | Refused (on the locked row) when |
| --- | --- | --- | --- |
| Edit a purchase order | `PurchaseController::update` | the `purchases` row, then its `purchase_items` rows | the approval status changed, stock was added while the items were editable, or the order started or stopped waiting for the supplier (D3: back to the order page); or the order is no longer the version the form was opened on (C5: back to a freshly loaded edit form) |
| Delete a purchase order | `PurchaseController::destroy` | the `purchases` row | stock has been added (D3) |
| Mark as ordered | `PurchaseStatusController::markOrdered` | the `purchases` row | `canBeMarkedOrdered()` is false |
| Cancel | `PurchaseStatusController::cancel` | the `purchases` row | `canBeCancelled()` is false (D3) |
| Receive | `PurchaseStatusController::receive` | the `purchases` row; `addReceivedStock()` then updates the inventory rows | `canBeReceived()` is false. Stock is added once (`stock_added_at`). The unit-compatibility check runs before the transaction (see I2 in [REFACTORING_VERIFICATION.md](REFACTORING_VERIFICATION.md#13-addendum-stages-d3-to-h5)) |
| Correct the expiry date | `PurchaseStatusController::updateExpiry` | none | — (C7: two corrections at once keep the last one) |
| Supplier approves or rejects | `SupplierApproval::decide` | the `purchases` row, then its `purchase_items` rows | the order no longer waits for this supplier (`NOT_WAITING`); no valid version was sent (`NO_VERSION`); or the order is no longer the version the supplier's page showed (C6: `CHANGED`) |
| Edit an inventory item | `InventoryItemController::update` | the `inventory_items` row | someone else changed a field that this edit also changed (C8), or the stock or unit would no longer match what is assigned to storage |
| Delete an inventory item | `InventoryItemController::destroy` | none | (still assigned to storage: checked without a lock, see I4) |
| Assign, transfer, correct or remove storage | `StorageAllocation` | the rows involved | the stock limits would be exceeded |

**Lock order.** Every change to a purchase order locks its `purchases` row first, then its lines. Staff edits, supplier decisions, receiving, cancelling and deleting therefore wait for each other instead of overlapping, and they do not deadlock on the order (before D3, a legacy-order edit and a receive could). Two receives of *different* orders that share items can still deadlock on the inventory rows (I1); the database then rolls one back completely, and that person sees an error page and can retry.

**Purchase order version (C5, C6).** `PurchaseOrderLines::version()` is a SHA-256 fingerprint of what the person was shown and is answering: the supplier, the notes, and every line (id, inventory item, name, quantity, unit and unit price, sorted by line id). It deliberately leaves out the status, approval, expiry and stock fields, so ordering or receiving an order does not make an open form out of date; those changes are covered by the D3 checks instead. The version is calculated on each request; there is no database column.

- The purchase order edit form (`purchases/_form.blade.php`) sends it as the hidden field `version`. The field keeps the version the form was opened on through ordinary validation errors (`old('version')`), so correcting a typo cannot hide someone else's change.
- In the supplier portal, the order page and the pending lists put the version on each Approve and Reject button (`data-version`). `public/js/supplier-orders.js` copies it into the dialog's hidden `version` field. The versions are worked out by the controllers with `PurchaseOrderLines::version()`, never in a view: `OrderController::show` passes `version`, and `OrderController::pending` and `SupplierPortal\DashboardController::index` pass `orderVersions` (order id → version) for the orders they list. `supplier-portal/orders/_pending-table.blade.php`, the list shared by the pending page and the dashboard, only reads each row's version from `orderVersions` (stage C).
- A refused staff edit is sent back to the edit form with the order as it is now and its new version; a refused supplier decision is sent back to the order page.

**Inventory edits (C8).** The edit form sends the values it was opened with (`original[...]`, one per field in `InventoryItemRequest::FIELDS`). On the locked row, each field is treated on its own: a field the user did not change keeps its current value (so stock received meanwhile is never overwritten); a field the user changed is saved if nobody else changed it; if someone else also changed that same field, the whole save is refused, even when both chose the same value, and the edit form is shown again with a message naming the field, its current value and the value it had when the form was opened.

## 10. Shared components

| Component | Purpose |
| --- | --- |
| `resources/views/layouts/app.blade.php` | Layout of every signed-in page; loads `public/css/ccc-app.css`, `public/js/ccc-app.js` and `public/js/auth-history.js` |
| `resources/views/partials/` | `app-sidebar` (menu per role), `app-topbar` (notification bell), `flash-messages`, `pagination` (default paginator view) |
| `resources/views/components/` | `<x-icon>`, `<x-page-header>`, `<x-stat-card>`, `<x-status-badge>`, `<x-approval-badge>`, `<x-empty-state>`, `<x-field-error>`, `<x-order-items>`, `<x-delta>`, `<x-bar-chart>`, `<x-column-chart>`, `<x-line-chart>`, `<x-notification-icon>` |
| `App\Providers\AppServiceProvider` | Registers the observers, the `manage-storage` and `view-report` gates, the layout view composer (unread count, latest notifications, supplier pending count) and the pagination view |
| `App\Observers\ActivityObserver` | Writes create/update/delete entries to `activity_logs` for inventory items, suppliers, purchases, storage locations and waste records |
| `App\Observers\AlertObserver` | Passes real business events on inventory items, purchases, waste records and users to `AlertService` |
| `App\Notifications\InventoryAlert` | The single notification class (database channel only) |
| `App\Support\*` | `CapacityUsage`, `ChartScale`, `MonthlyTotals`, `ReportingPeriod`, `WasteCostEstimator`, and `Quiet` (runs code without activity-log entries or notifications, used by the demo seeder) |
| `bootstrap/app.php` | Middleware aliases and the "Cannot connect to the MySQL database" page (HTTP 503) shown when MySQL is unreachable |

## 11. Routes, middleware and authorization

All page routes are in `routes/web.php` (91 routes, including Laravel's `/up` health check). They are layered like this:

| Group | Middleware | Routes |
| --- | --- | --- |
| Anyone | — | `/` (sends a signed-in user to their home page, others to the login page), `/up` (Laravel health check) |
| Guest | `guest` | `GET/POST /login` |
| Signed in (every role) | `auth`, `active`, `NoCacheMiddleware` | `/dashboard`, `/notifications/*`, `POST /logout` |
| Internal modules | + `role:admin,staff` | `/inventory/*`, `/suppliers/*`, `/purchases/*`, `/waste-expiry/*`, `/reports/*` |
| Storage | + `role:admin,staff`, `can:manage-storage` | `/storage-locations/*`, `/storage/*` |
| Supplier portal | + `role:supplier` | `/supplier/*` |
| Administration | + `admin` | `/admin/staff/*`, `/admin/supplier-accounts/*`, `/admin/supplier-approvals`, `/admin/check` |

| Mechanism | Where | Rule |
| --- | --- | --- |
| `RoleMiddleware` (`role:...`) | route groups | Only the listed roles |
| `AdminMiddleware` (`admin`) | `/admin` group | Administrators only (403 otherwise) |
| `EnsureAccountIsActive` (`active`) | every signed-in route | Disabled accounts are signed out |
| `NoCacheMiddleware` | every signed-in route | Pages are not cached by the browser (back button after sign-out) |
| Gate `manage-storage` | storage routes | Administrators and staff |
| Gate `view-report` | `ReportController` | Administrators: every report. Staff: `inventory`, `storage`, `waste`. Suppliers: none |
| `PurchasePolicy::viewAsSupplier` / `respond` | supplier portal orders | A supplier sees only orders of their own supplier record (others are "not found") and can answer only orders still waiting |

Two tests pin this contract: `tests/Feature/System/RouteContractTest.php` (method, URI, name, action method and middleware of all 91 routes) and `tests/Feature/System/PageAccessMatrixTest.php` (which role can open which page).

## 12. Database tables and cross-module dependencies

The schema comes from the 24 migrations in `database/migrations`. The database has 20 tables: 12 used by the application (including the shared `activity_logs` and `notifications`) and 8 Laravel framework tables.

| Table | Module | Key foreign keys (on delete) |
| --- | --- | --- |
| `users` | Authentication / Administration | `supplier_id` → `suppliers` (restrict) |
| `inventory_items` | 1 | — |
| `suppliers` | 2 | — (`quantity`, `unit`, `total_cost` are kept historical columns, no longer shown) |
| `purchases` | 2 | `supplier_id` → `suppliers` (restrict); `approval_responded_by` → `users` (set null); `inventory_item_id` → `inventory_items` (set null). The single-item columns (`item_name`, `quantity`, `unit`, `unit_price`, `inventory_item_id`) are a read-only copy for orders made before multi-item orders |
| `purchase_items` | 2 | `purchase_id` → `purchases` (cascade); `inventory_item_id` → `inventory_items` (set null) |
| `storage_locations` | 3 | — (`quantity` is a legacy item count that can be cleared once real products are assigned) |
| `storage_assignments` | 3 | `inventory_item_id` → `inventory_items` (restrict); `storage_location_id` → `storage_locations` (restrict) |
| `storage_movements` | 3 | `inventory_item_id`, `from_location_id`, `to_location_id`, `user_id` (all set null; names are copied so history survives) |
| `storage_temperature_readings` | 3 | `storage_location_id` → `storage_locations` (restrict); `user_id` → `users` (set null) |
| `waste_expiry_records` | 4 | — |
| `activity_logs` | shared | `user_id` → `users` (set null); polymorphic `subject_type` / `subject_id` |
| `notifications` | shared | polymorphic `notifiable_type` / `notifiable_id` (users) |
| `migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens` | framework | — |

Cross-module dependencies:

| From | To | How |
| --- | --- | --- |
| Purchasing (receive) | Inventory | `Purchase::addReceivedStock()` adds each linked line's quantity to `inventory_items.quantity` once (units are converted; incompatible units block receiving) |
| Purchasing (create/edit) | Inventory | Item names, units and prices are read from `inventory_items` when lines are priced |
| Storage | Inventory | Assigned quantities can never exceed an item's stock; Module 1 refuses edits or deletions that would break this |
| Waste & Expiry | Inventory | No foreign key: waste cost in reports is estimated from the inventory item with the same name (`WasteCostEstimator`) |
| Supplier portal / Administration | Purchasing | Supplier accounts (`users.supplier_id`) decide which orders a supplier sees; new orders need a supplier with an active account |
| Dashboards, Reports | every module | Read-only queries (`BusinessMetrics`, report builders) |
| Every module | Notifications, Activity log | Through `AlertObserver` / `AlertService` and `ActivityObserver` |

## 13. Automated tests

Tests mirror the module folders. `phpunit.xml` defines two suites, `Unit` (`tests/Unit`) and `Feature` (`tests/Feature`); both include their subfolders.

```
tests/
├── TestCase.php                 safety guard (below)
├── Concerns/                    shared helper traits:
│                                  CreatesPurchaseOrders   builds orders with their lines
│                                  EditsInventoryItems     submits the inventory edit form with original[...] (C8)
│                                  ReadsOrderVersions      reads the order version from the real pages (C5, C6)
├── Support/concurrent-request.php   runs one request in a separate PHP process (concurrency tests)
├── Unit/Storage/                CapacityUsageTest
└── Feature/
    ├── Admin/                   StaffManagementTest, SupplierAccountManagementTest
    ├── Analytics/               DashboardTest, ExecutiveDashboardTest
    ├── Authentication/          AccessControlTest, ExampleTest
    ├── Integration/             DemoDataSeederTest, ExistingModulesTest, ViewDetailsTest  (cross-module)
    ├── Inventory/               InventoryValidationTest, InventoryStaleEditTest,
    │                            InventoryConcurrencyTest*
    ├── Notifications/           NotificationTest
    ├── Purchasing/              PurchaseOrderTest, PurchaseOrderLinesTest, PurchaseOrderValidationTest,
    │                            PurchaseOrderVersionTest, PurchaseOrderConcurrencyTest*,
    │                            PurchaseOrderStaleVersionTest*,
    │                            QA02APurchaseCalculationTest, QA02BSupplierApprovalRequiredTest,
    │                            SupplierManagementTest, SupplierPortalTest, SupplierValidationTest
    ├── Reports/                 ReportTest, ReportExportContractTest
    ├── Storage/                 StorageManagementTest
    ├── System/                  DatabaseConnectionTest, PageAccessMatrixTest, RouteContractTest
    └── WasteExpiry/             WasteExpiryValidationTest

* concurrency tests (separate processes, see below)
```

Baseline (stage C, 10 December 2026): **296 tests, 4,429 assertions**, 0 failures, 0 skipped. The full run takes about 2½ minutes, mostly in the three concurrency classes. Per-folder counts are in [REFACTORING_VERIFICATION.md](REFACTORING_VERIFICATION.md#135-test-baseline-after-h5) (H5) and [§14](REFACTORING_VERIFICATION.md#14-addendum-stage-c) of that report (stage C).

**Database safety.** `phpunit.xml` forces `DB_DATABASE=chicago_chicken_inventory_test`. `tests/TestCase.php` additionally refuses to run any test unless the connection is MySQL/MariaDB and the database name ends in `_test`, because the tests empty the database. `tests/Support/concurrent-request.php` makes the same check before it handles a request. Never point tests at `chicago_chicken_inventory`.

Run tests with `php artisan test`, or one module with, for example, `php artisan test tests/Feature/Purchasing`.

Test types used:

- **Feature tests** drive real HTTP requests through routes, middleware, Form Requests and controllers, and check the database and responses.
- **Contract tests** (`System/RouteContractTest`, `System/PageAccessMatrixTest`, `Reports/ReportExportContractTest`) pin the routes, page access and exact export output, so a refactor that changes them fails.
- **Stale-form tests** (`Inventory/InventoryStaleEditTest`, `Purchasing/PurchaseOrderVersionTest`) open the real edit or order page, change the record as someone else would, then submit what the browser would have sent. The traits in `tests/Concerns` read the hidden fields from the page, so the tests send exactly what a person would.
- **Concurrency tests** (`Purchasing/PurchaseOrderConcurrencyTest` for D3, `Purchasing/PurchaseOrderStaleVersionTest` for C5 and C6, `Inventory/InventoryConcurrencyTest` for C8) make two real requests overlap:
  - The test's own request is paused at an exact point: before it first locks or writes the record, before it first writes it, or when its transaction begins. The pause is set with `DB::connection()->beforeExecuting()`, a model event or the `TransactionBeginning` event.
  - While it is paused, a second real request runs in a separate PHP process through `tests/Support/concurrent-request.php`, with its own database session. The test either lets it commit first, or waits until MySQL shows it blocked by the paused request's row lock (`information_schema.PROCESSLIST`), then lets the paused request continue.
  - The second session can only see committed rows, so these classes do **not** use `RefreshDatabase`: they rebuild the test database with `migrate:fresh` before and after every test, and leave it empty.
  - Before the rebuild in `tearDown()`, they reconnect with `DB::purge()`, which discards the statement pause points; the two purchase classes also forget their `TransactionBeginning` listener. A pause point that was never reached therefore cannot interrupt the rebuild (stages H4 and H5).
  - The three classes each keep their own copy of these helpers.
- **Characterization tests** (`test_characterization_*`) pin current behaviour exactly, including known defects that are parked, so that it can only change on purpose: `Purchasing/PurchaseOrderValidationTest` (D1, row numbering), `Admin/StaffManagementTest` (D4, 5-character staff passwords) and `WasteExpiry/WasteExpiryValidationTest` (D5, free-text waste unit). When a defect is fixed, its characterization test is replaced by tests of the intended behaviour that fail on the old code.

## 14. Adding a new feature

Example: adding "supplier delivery ratings" to Module 2.

1. **Database.** Add a new migration (`php artisan make:migration ...`). Never edit a migration that others have already run. Add the model to `app/Models` (not a module subfolder).
2. **Route.** Add the route to the right module section of `routes/web.php`, inside the correct middleware group (internal modules: `role:admin,staff`; portal: `role:supplier`; administration: `admin`). Give it a name with the module prefix (`suppliers.ratings.store`).
3. **Form Request.** Put field validation in `app/Http/Requests/<Module>/` (here `Purchasing/SupplierRatingRequest`). Keep `authorize()` returning `true` when the route middleware already decides access.
4. **Service (only if needed).** If the action changes several records, needs a transaction or row lock, or is shared by more than one controller, put it in `app/Services/<Module>/`. Keep HTTP concerns (redirects, flash messages) out of services.
5. **Controller.** Add a thin controller or action in `app/Http/Controllers/<Module>/`: take the Form Request, call the model or service, and redirect or return a view.
6. **View.** Add Blade views under the module's view folder (`resources/views/suppliers/`), extend `layouts.app`, and reuse the existing components (`<x-page-header>`, `<x-field-error>`, ...). Pass everything the view shows from the controller; do not call services from a view (no `@inject`). Page-specific JavaScript goes in `public/js/` and is included only by the views that need it.
7. **Alerts and history.** If staff should be notified, add a method to `AlertService` and call it from the observer or the service. Activity history comes from `ActivityObserver` for the observed models.
8. **Simultaneous use.** If the action depends on a record's current state, re-check that state on a locked row inside a transaction, as in [§9.1](#91-concurrent-changes-and-out-of-date-forms). A change to a purchase order must lock its `purchases` row first. An edit form for a record that others may change at the same time should send what it was opened on and refuse a save that would undo someone else's change.
9. **Tests.** Add feature tests in `tests/Feature/<Module>/`, using `RefreshDatabase` and `Tests\TestCase`. Update `System/RouteContractTest` and `System/PageAccessMatrixTest` for every new route, because they list all routes on purpose. Edits of purchase orders, supplier decisions and inventory edits must send the hidden values the real pages send: use the traits in `tests/Concerns`. To test two requests at the same moment, follow one of the concurrency test classes ([§13](#13-automated-tests)).
10. **Verify.** Run `php artisan test` and confirm the full suite passes before sharing the change.
