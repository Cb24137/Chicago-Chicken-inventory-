<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\Storage\StorageActivityController;
use App\Http\Controllers\Storage\StorageAssignmentController;
use App\Http\Controllers\Storage\StorageLocationController;
use App\Http\Controllers\Storage\StorageMonitoringController;
use App\Http\Controllers\Storage\StorageTransferController;
use App\Http\Controllers\Purchasing\SupplierController;
use App\Http\Controllers\Purchasing\PurchaseController;
use App\Http\Controllers\Purchasing\PurchaseStatusController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\SupplierAccountController;
use App\Http\Controllers\Admin\SupplierApprovalController;
use App\Http\Controllers\Inventory\InventoryItemController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\SupplierPortal\DashboardController as SupplierDashboardController;
use App\Http\Controllers\SupplierPortal\OrderController as SupplierOrderController;
use App\Http\Controllers\SupplierPortal\ProfileController as SupplierProfileController;
use App\Http\Controllers\WasteExpiry\WasteAuditController;
use App\Http\Controllers\WasteExpiry\WasteExpiryRecordController;
// ========================================
// HOME PAGE
// ========================================

Route::get('/', function (Request $request) {
    return $request->user()
        ? redirect()->route($request->user()->homeRoute())
        : redirect()->route('login');
});

// ========================================
// GUEST ROUTES
// ========================================

Route::middleware('guest')->group(function () {

    // Show Login Page
    Route::get('/login', [
        LoginController::class,
        'showLoginForm'
    ])->name('login');

    // Process Login
    Route::post('/login', [
        LoginController::class,
        'login'
    ]);
});

// ========================================
// AUTHENTICATED ROUTES
// (disabled accounts are signed out by the "active" middleware)
// ========================================

Route::middleware([
    'auth',
    'active',
    \App\Http\Middleware\NoCacheMiddleware::class
])->group(function () {

    // ========================================
    // INTERNAL MODULES: ADMINISTRATORS AND STAFF ONLY
    // (suppliers use the supplier portal below)
    // ========================================

    Route::middleware('role:admin,staff')->group(function () {


        Route::get('/inventory', [InventoryItemController::class, 'index'])
            ->name('inventory.index');

        // Show Add Inventory Form
        Route::get('/inventory/create', [InventoryItemController::class, 'create'])
            ->name('inventory.create');

        // Save New Inventory Item
        Route::post('/inventory', [InventoryItemController::class, 'store'])
            ->name('inventory.store');

        // View Inventory Item Details
        Route::get('/inventory/{id}', [InventoryItemController::class, 'show'])
            ->whereNumber('id')
            ->name('inventory.show');

        // Show Edit Inventory Form
        Route::get('/inventory/{id}/edit', [InventoryItemController::class, 'edit'])
            ->name('inventory.edit');

        // Update Inventory Item
        Route::put('/inventory/{id}', [InventoryItemController::class, 'update'])
            ->name('inventory.update');

        // Delete Inventory Item
        Route::delete('/inventory/{id}', [InventoryItemController::class, 'destroy'])
            ->name('inventory.destroy');

        // ========================================
        // MODULE 2: SUPPLIER & PURCHASE MANAGEMENT
        // ========================================

        // Supplier Management CRUD (with View Details)
        Route::resource(
            'suppliers',
            SupplierController::class
        );

        // Confirm a purchase order was received (adds stock once)
        Route::patch('/purchases/{purchase}/receive', [
            PurchaseStatusController::class,
            'receive'
        ])->name('purchases.receive');

        // Delivery progress: placed with the supplier, or cancelled
        Route::patch('/purchases/{purchase}/ordered', [
            PurchaseStatusController::class,
            'markOrdered'
        ])->name('purchases.ordered');

        Route::patch('/purchases/{purchase}/cancel', [
            PurchaseStatusController::class,
            'cancel'
        ])->name('purchases.cancel');

        // Correct a received delivery's expiry date
        Route::patch('/purchases/{purchase}/expiry', [
            PurchaseStatusController::class,
            'updateExpiry'
        ])->name('purchases.expiry');

        // Purchase Order Management CRUD
        Route::resource(
            'purchases',
            PurchaseController::class
        );


        // ========================================
        // MODULE 3: FOOD STORAGE & INVENTORY LOCATION MANAGEMENT
        // (checked again by the "manage-storage" gate)
        // ========================================

        Route::middleware('can:manage-storage')->group(function () {

            // Storage overview and location CRUD (with View Details)
            Route::resource(
                'storage-locations',
                StorageLocationController::class
            )
                ->parameters([
                    'storage-locations' => 'storageLocation'
                ])
                // A repeated Delete click finds the location already gone;
                // any other page for a missing location is still "not found"
                ->missing(fn (\Illuminate\Http\Request $request) => $request->isMethod('DELETE')
                    ? redirect()->route('storage-locations.index')->with('success', 'This storage location was already deleted. Nothing else was changed.')
                    : abort(404));

            // Retire a legacy item count once real products are assigned
            Route::patch('/storage-locations/{storageLocation}/legacy-count', [StorageLocationController::class, 'clearLegacyCount'])
                ->name('storage-locations.legacy.clear');

            Route::prefix('storage')->name('storage.')->group(function () {

                // Inventory assignments: which items are kept where
                Route::get('/assignments', [StorageAssignmentController::class, 'index'])
                    ->name('assignments.index');

                Route::get('/assignments/create', [StorageAssignmentController::class, 'create'])
                    ->name('assignments.create');

                Route::post('/assignments', [StorageAssignmentController::class, 'store'])
                    ->name('assignments.store');

                // Correct the quantity recorded in one location
                Route::get('/assignments/{assignment}/edit', [StorageAssignmentController::class, 'edit'])
                    ->name('assignments.edit');

                Route::put('/assignments/{assignment}', [StorageAssignmentController::class, 'update'])
                    ->name('assignments.update');

                // Remove an item from one location (its inventory stock is kept);
                // a repeated click finds nothing left to remove
                Route::delete('/assignments/{assignment}', [StorageAssignmentController::class, 'destroy'])
                    ->name('assignments.destroy')
                    ->missing(fn () => back()->with('success', 'This item was already removed from the location. Nothing else was changed.'));

                // Transfers between locations (total stock unchanged)
                Route::get('/transfers', [StorageTransferController::class, 'index'])
                    ->name('transfers.index');

                Route::get('/transfers/create', [StorageTransferController::class, 'create'])
                    ->name('transfers.create');

                Route::post('/transfers', [StorageTransferController::class, 'store'])
                    ->name('transfers.store');

                // Capacity, manual temperature records and storage alerts
                Route::get('/monitoring', [StorageMonitoringController::class, 'index'])
                    ->name('monitoring.index');

                Route::get('/locations/{storageLocation}/temperatures/create', [StorageMonitoringController::class, 'createReading'])
                    ->name('temperatures.create');

                Route::post('/locations/{storageLocation}/temperatures', [StorageMonitoringController::class, 'storeReading'])
                    ->name('temperatures.store');

                // Storage activity history (from the shared activity log)
                Route::get('/activity', [StorageActivityController::class, 'index'])
                    ->name('activity.index');
            });
        });

        // ========================================
        // MODULE 4: WASTE & EXPIRY MANAGEMENT
        // ========================================

        // Undo a delete, or restore a deleted record (checked by
        // WasteExpiryRecordPolicy; a deleted record is still found here)
        Route::patch('/waste-expiry/{wasteExpiryRecord}/restore', [WasteExpiryRecordController::class, 'restore'])
            ->withTrashed()
            ->name('waste-expiry.restore');

        // Every action is checked again by WasteExpiryRecordPolicy
        Route::resource('waste-expiry', WasteExpiryRecordController::class)
            ->parameters(['waste-expiry' => 'wasteExpiryRecord']);

        // ========================================
        // REPORTS & ANALYTICS
        // (staff: inventory, storage and waste reports; admins: all)
        // ========================================

        Route::get('/reports', [ReportController::class, 'index'])
            ->name('reports.index');

        Route::get('/reports/{report}', [ReportController::class, 'show'])
            ->name('reports.show');

        Route::get('/reports/{report}/export/{format}', [ReportController::class, 'export'])
            ->name('reports.export');
    });

    // ========================================
    // DASHBOARD
    // (suppliers are sent to the supplier dashboard)
    // ========================================

    Route::get('/dashboard', [
        DashboardController::class,
        'index'
    ])->name('dashboard');

    // ========================================
    // NOTIFICATION CENTER
    // (every role; each user only sees their own notifications)
    // ========================================

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');

    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');

    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])
        ->name('notifications.open');

    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
        ->name('notifications.read');




    // ========================================
    // LOGOUT
    // ========================================

    Route::post('/logout', [
        LoginController::class,
        'logout'
    ])->name('logout');


    // ========================================
    // SUPPLIER PORTAL
    // (supplier accounts only; every order is checked against the
    // signed-in supplier by App\Policies\PurchasePolicy)
    // ========================================

    Route::middleware('role:supplier')
        ->prefix('supplier')
        ->name('supplier.')
        ->group(function () {

            Route::get('/', [SupplierDashboardController::class, 'index'])
                ->name('dashboard');

            Route::get('/orders/pending', [SupplierOrderController::class, 'pending'])
                ->name('orders.pending');

            Route::get('/orders/history', [SupplierOrderController::class, 'history'])
                ->name('orders.history');

            Route::get('/orders/{purchase}', [SupplierOrderController::class, 'show'])
                ->name('orders.show');

            Route::patch('/orders/{purchase}/approve', [SupplierOrderController::class, 'approve'])
                ->name('orders.approve');

            Route::patch('/orders/{purchase}/reject', [SupplierOrderController::class, 'reject'])
                ->name('orders.reject');

            Route::get('/profile', [SupplierProfileController::class, 'show'])
                ->name('profile');

            Route::patch('/profile/contact', [SupplierProfileController::class, 'updateContact'])
                ->name('profile.contact');

            Route::put('/profile/password', [SupplierProfileController::class, 'updatePassword'])
                ->name('profile.password');
        });


    // ========================================
    // ADMIN ONLY ROUTES
    // ========================================

    Route::middleware('admin')
        ->prefix('admin')
        ->name('admin.')
        ->group(function () {

            // Test Admin Access
            Route::get('/check', function () {
                return 'Admin access granted!';
            })->name('check');

            // View Staff List
            Route::get('/staff', [
                StaffController::class,
                'index'
            ])->name('staff.index');

            // Add Staff Form
            Route::get('/staff/create', [
                StaffController::class,
                'create'
            ])->name('staff.create');

            // Save New Staff
            Route::post('/staff', [
                StaffController::class,
                'store'
            ])->name('staff.store');

            // Edit Staff
            Route::get('/staff/{staff}/edit', [
                StaffController::class,
                'edit'
            ])->name('staff.edit');

            // Update Staff
            Route::put('/staff/{staff}', [
                StaffController::class,
                'update'
            ])->name('staff.update');

            // Delete Staff
            Route::delete('/staff/{staff}', [
                StaffController::class,
                'destroy'
            ])->name('staff.destroy');

            // Supplier portal accounts
            Route::get('/supplier-accounts', [SupplierAccountController::class, 'index'])
                ->name('supplier-accounts.index');

            Route::get('/supplier-accounts/create', [SupplierAccountController::class, 'create'])
                ->name('supplier-accounts.create');

            Route::post('/supplier-accounts', [SupplierAccountController::class, 'store'])
                ->name('supplier-accounts.store');

            Route::get('/supplier-accounts/{account}/edit', [SupplierAccountController::class, 'edit'])
                ->name('supplier-accounts.edit');

            Route::put('/supplier-accounts/{account}', [SupplierAccountController::class, 'update'])
                ->name('supplier-accounts.update');

            // Enable or disable sign-in
            Route::patch('/supplier-accounts/{account}/status', [SupplierAccountController::class, 'updateStatus'])
                ->name('supplier-accounts.status');

            // Supplier approval monitor and response history
            Route::get('/supplier-approvals', [SupplierApprovalController::class, 'index'])
                ->name('supplier-approvals.index');

            // Module 4: waste audit trail and deleted records (read-only)
            Route::get('/waste-audit', [WasteAuditController::class, 'index'])
                ->name('waste-audit.index');
        });


});
