<?php

namespace Tests\Feature\System;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use App\Models\StorageTemperatureReading;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use App\Notifications\InventoryAlert;
use App\Support\Quiet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPurchaseOrders;
use Tests\TestCase;

/**
 * Stage 4M-1: the PHP class names the database already stores.
 *
 * activity_logs.subject_type and notifications.notifiable_type / type hold
 * class names. The main database holds App\Models\InventoryItem, Purchase,
 * StorageLocation, Supplier and WasteExpiryRecord (activity log), and
 * App\Models\User with App\Notifications\InventoryAlert (notifications)
 * (stage 4M-0). StorageMovement and StorageTemperatureReading are written
 * by Module 3 too.
 *
 * These tests pin those exact strings. They are written as text, not as
 * ::class, so that moving a model to another namespace can neither change
 * what is stored for new records nor stop existing records from finding
 * the record they are about. They pass on the code before any model moves
 * and must keep passing after each move.
 */
class ModelClassNameCompatibilityTest extends TestCase
{
    use CreatesPurchaseOrders;
    use RefreshDatabase;

    // Each model => the class name the activity log stores for it
    private const STORED_NAMES = [
        InventoryItem::class => 'App\Models\InventoryItem',
        Supplier::class => 'App\Models\Supplier',
        Purchase::class => 'App\Models\Purchase',
        StorageLocation::class => 'App\Models\StorageLocation',
        StorageMovement::class => 'App\Models\StorageMovement',
        StorageTemperatureReading::class => 'App\Models\StorageTemperatureReading',
        WasteExpiryRecord::class => 'App\Models\WasteExpiryRecord',
    ];

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Sam Staff']);
    }

    // New activity entries, written by the application's own code paths
    // (the activity observer, storage allocation, temperature readings),
    // store each model under its established class name
    public function test_new_activity_entries_store_the_established_class_name_of_each_model(): void
    {
        $this->actingAs($this->staff);

        $item = InventoryItem::create(['item_name' => 'Frozen Chicken', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 30, 'minimum_stock' => 5, 'unit_price' => 12]);
        $supplier = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test']);
        $order = $this->orderWithItems(
            ['supplier_id' => $supplier->id, 'status' => 'pending', 'approval_status' => 'pending'],
            [['inventory_item_id' => $item->id, 'item_name' => 'Frozen Chicken', 'quantity' => 10, 'unit' => 'kg', 'unit_price' => 12]]
        );
        $freezer = StorageLocation::create(['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => true, 'min_temperature' => -25, 'max_temperature' => -15]);
        $waste = WasteExpiryRecord::create(['item_name' => 'Frozen Chicken', 'quantity' => 2, 'unit' => 'kg', 'reason' => 'expired', 'record_date' => today()]);

        $this->post(route('storage.assignments.store'), [
            'inventory_item_id' => $item->id,
            'storage_location_id' => $freezer->id,
            'quantity' => 12,
            'request_token' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $this->post(route('storage.temperatures.store', $freezer), [
            'temperature' => '-18',
            'recorded_at' => now()->format('Y-m-d\TH:i'),
        ])->assertSessionHasNoErrors();

        $subjects = [
            InventoryItem::class => $item->id,
            Supplier::class => $supplier->id,
            Purchase::class => $order->id,
            StorageLocation::class => $freezer->id,
            StorageMovement::class => StorageMovement::sole()->id,
            StorageTemperatureReading::class => StorageTemperatureReading::sole()->id,
            WasteExpiryRecord::class => $waste->id,
        ];

        foreach ($subjects as $class => $id) {
            $this->assertTrue(
                ActivityLog::where('subject_type', self::STORED_NAMES[$class])->where('subject_id', $id)->exists(),
                "An activity entry for {$class} #{$id} is stored as " . self::STORED_NAMES[$class]
            );
        }

        // ...and nothing is stored under any other name
        $stored = ActivityLog::query()->distinct()->orderBy('subject_type')->pluck('subject_type')->all();
        $expected = array_values(self::STORED_NAMES);
        sort($expected);
        $this->assertSame($expected, $stored);
    }

    // Activity entries already in the database, stored under the
    // established class names, still find the record they are about
    public function test_existing_activity_entries_find_their_records_through_the_established_class_names(): void
    {
        $records = Quiet::run(fn () => $this->oneRecordOfEachModel());

        foreach ($records as $class => $record) {
            $this->storedEntry('storage', 'updated', self::STORED_NAMES[$class], $record->getKey(), "Entry about {$class}");
        }

        $logs = ActivityLog::with('subject')->orderBy('id')->get();
        $this->assertCount(count(self::STORED_NAMES), $logs);

        foreach ($logs as $log) {
            $class = array_search($log->subject_type, self::STORED_NAMES, true);

            $this->assertNotFalse($class, "{$log->subject_type} is one of the established names");
            $this->assertInstanceOf($class, $log->subject, "{$log->subject_type} resolves to {$class}");
            $this->assertTrue($log->subject->is($records[$class]), "{$log->subject_type} finds its own record");
        }
    }

    // The Storage Activity page, the page that loads each entry's record,
    // shows entries stored under the established class names (one per kind
    // of storage record) with the details it reads from those records
    public function test_the_storage_activity_page_shows_existing_entries_stored_under_the_established_class_names(): void
    {
        $records = Quiet::run(fn () => $this->oneRecordOfEachModel());
        $location = $records[StorageLocation::class];
        $movement = $records[StorageMovement::class];
        $reading = $records[StorageTemperatureReading::class];

        $this->storedEntry('storage', 'created', 'App\Models\StorageLocation', $location->id, 'Added storage location “Freezer A”');
        $this->storedEntry('storage', 'assigned', 'App\Models\StorageMovement', $movement->id, 'Assigned 12 kg of Frozen Chicken');
        $this->storedEntry('storage', 'temperature', 'App\Models\StorageTemperatureReading', $reading->id, 'Freezer A at -18 °C (manual reading)');

        $this->actingAs($this->staff)
            ->get(route('storage.activity.index'))
            ->assertOk()
            ->assertSee('Added storage location “Freezer A”')
            ->assertSee('Assigned 12 kg of Frozen Chicken')
            ->assertSee('Freezer A at -18 °C (manual reading)')
            // Read from the records themselves, through subject
            ->assertSee($movement->changeLabel())
            ->assertSee($reading->temperatureLabel())
            ->assertSee(route('storage-locations.show', $location), false);
    }

    // Notifications are stored for App\Models\User with the type
    // App\Notifications\InventoryAlert, and existing ones stay readable
    public function test_notifications_keep_the_established_user_and_notification_class_names(): void
    {
        $this->staff->notify(new InventoryAlert('stock', 'warning', 'Low stock: Frozen Chicken', 'Only 4 kg left.', '/inventory'));

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => 'App\Models\User',
            'notifiable_id' => $this->staff->id,
            'type' => 'App\Notifications\InventoryAlert',
        ]);
        $this->assertSame(['App\Models\User'], DB::table('notifications')->distinct()->pluck('notifiable_type')->all());
        $this->assertSame(['App\Notifications\InventoryAlert'], DB::table('notifications')->distinct()->pluck('type')->all());

        // A notification already in the database, stored under those names
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\Notifications\InventoryAlert',
            'notifiable_type' => 'App\Models\User',
            'notifiable_id' => $this->staff->id,
            'data' => json_encode(['category' => 'expiry', 'severity' => 'critical', 'title' => 'Delivery expires tomorrow', 'message' => 'PO-1 expires tomorrow.', 'url' => null]),
            'read_at' => null,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $this->assertSame(2, $this->staff->notifications()->count());

        $this->actingAs($this->staff)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Low stock: Frozen Chicken')
            ->assertSee('Delivery expires tomorrow');
    }

    // ---------- Helpers ----------

    // One record of each model the activity log refers to
    private function oneRecordOfEachModel(): array
    {
        $item = InventoryItem::create(['item_name' => 'Frozen Chicken', 'category' => 'Food', 'unit' => 'kg', 'quantity' => 30, 'minimum_stock' => 5, 'unit_price' => 12]);
        $supplier = Supplier::create(['name' => 'Fresh Farm', 'email' => 'orders@freshfarm.test']);
        $order = $this->orderWithItems(
            ['supplier_id' => $supplier->id, 'status' => 'pending', 'approval_status' => 'pending'],
            [['inventory_item_id' => $item->id, 'item_name' => 'Frozen Chicken', 'quantity' => 10, 'unit' => 'kg', 'unit_price' => 12]]
        );
        $freezer = StorageLocation::create(['name' => 'Freezer A', 'type' => 'Freezer', 'is_active' => true, 'min_temperature' => -25, 'max_temperature' => -15]);

        return [
            InventoryItem::class => $item,
            Supplier::class => $supplier,
            Purchase::class => $order,
            StorageLocation::class => $freezer,
            StorageMovement::class => StorageMovement::create([
                'type' => 'assigned', 'inventory_item_id' => $item->id, 'item_name' => 'Frozen Chicken', 'unit' => 'kg',
                'to_location_id' => $freezer->id, 'to_location_name' => 'Freezer A',
                'quantity' => 12, 'quantity_before' => 0, 'quantity_after' => 12,
            ]),
            StorageTemperatureReading::class => StorageTemperatureReading::create([
                'storage_location_id' => $freezer->id, 'temperature' => -18, 'recorded_at' => now(),
                'min_limit' => -25, 'max_limit' => -15, 'status' => 'within',
            ]),
            WasteExpiryRecord::class => WasteExpiryRecord::create(['item_name' => 'Frozen Chicken', 'quantity' => 2, 'unit' => 'kg', 'reason' => 'expired', 'record_date' => today()]),
        ];
    }

    // An activity entry as it is already stored in the database, written
    // directly so that the stored class name is exactly the one given
    private function storedEntry(string $module, string $action, string $subjectType, int $subjectId, string $description): void
    {
        DB::table('activity_logs')->insert([
            'user_id' => $this->staff->id,
            'module' => $module,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'description' => $description,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
