<?php

namespace App\Providers;

use App\Http\Controllers\Reports\ReportController;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use App\Observers\ActivityObserver;
use App\Observers\AlertObserver;
use App\Services\Health\SystemHealth;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Shared pagination design used by every module table
        Paginator::defaultView('partials.pagination');
        Paginator::defaultSimpleView('partials.pagination');

        // Log activity from all four inventory modules
        foreach ([
            InventoryItem::class,
            Supplier::class,
            Purchase::class,
            StorageLocation::class,
            WasteExpiryRecord::class,
        ] as $model) {
            $model::observe(ActivityObserver::class);
        }

        // In-app notifications from real business actions
        foreach ([InventoryItem::class, Purchase::class, WasteExpiryRecord::class, User::class] as $model) {
            $model::observe(AlertObserver::class);
        }

        // /up health page (ping/echo): "up" only when MySQL answers, and, if
        // the scheduler is expected to run, the heartbeat is recent. The
        // messages are fixed text: no connection details are ever shown.
        Event::listen(DiagnosingHealth::class, function () {
            $health = $this->app->make(SystemHealth::class);

            if (! $health->database()['ok']) {
                throw new RuntimeException('Database unavailable');
            }

            if (config('health.heartbeat.required') && $health->heartbeat()['status'] !== 'ok') {
                throw new RuntimeException('Heartbeat missing or delayed');
            }
        });

        // Module 3 storage management: administrators and staff, never suppliers
        Gate::define('manage-storage', fn (User $user) => in_array($user->role, User::INTERNAL_ROLES, true));

        // Admins can open every report; staff only the operational ones; suppliers none
        Gate::define('view-report', fn (User $user, string $report) => $user->isAdmin()
            || ($user->isStaff() && in_array($report, ReportController::STAFF_REPORTS, true)));

        // Notification bell and sidebar counts on every signed-in page
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();

            $view->with([
                'unreadNotificationCount' => $user ? $user->unreadNotifications()->count() : 0,
                'latestNotifications' => $user ? $user->notifications()->latest()->take(6)->get() : collect(),
                'supplierPendingCount' => $user?->isSupplier() && $user->supplier_id
                    ? Purchase::forSupplier($user->supplier_id)->awaitingApproval()->count()
                    : 0,
            ]);
        });
    }
}
