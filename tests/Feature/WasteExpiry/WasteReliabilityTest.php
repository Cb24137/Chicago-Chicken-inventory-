<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\WasteExpiryRecord;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 reliability and data-integrity scenario QAS-REL-01 (tactics R1 to R4):
// TC-17 delete / undo / restore and TC-18 fault injection.
class WasteReliabilityTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    private bool $injectFault = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();

        // Fault injection point: the audit entry is the last write of every
        // unit of work, so failing here leaves the earlier writes to roll back.
        AuditLog::creating(function () {
            if ($this->injectFault) {
                throw new QueryException('mysql', 'insert into `audit_logs` ...', [], new Exception('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded (injected)'));
            }
        });
    }

    private function chicken(float $stock = 100): InventoryItem
    {
        return InventoryItem::create([
            'item_name' => 'Chicken Breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => $stock, 'minimum_stock' => 5, 'unit_price' => 13,
        ]);
    }

    // TC-18: a fault after the first write, 50 times, across all four actions
    public function test_tc18_fifty_injected_faults_leave_no_partial_write(): void
    {
        config(['waste.deduct_stock' => true]);
        Log::spy();

        $item = $this->chicken(100);

        // Committed starting state: one live record (2 kg taken from stock) and one deleted record
        $this->actingAs($this->staff)->post(route('waste-expiry.store'), $this->wasteForm())->assertSessionHasNoErrors();
        $live = WasteExpiryRecord::sole();
        $this->post(route('waste-expiry.store'), $this->wasteForm(['quantity' => '1']))->assertSessionHasNoErrors();
        $trashed = WasteExpiryRecord::whereKeyNot($live->id)->sole();
        $this->delete(route('waste-expiry.destroy', $trashed))->assertSessionHasNoErrors();

        $state = fn () => [
            'records' => DB::table('waste_expiry_records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'audit' => AuditLog::count(),
            'stock' => (float) $item->fresh()->quantity,
        ];

        $before = $state();
        $this->assertSame(98.0, $before['stock']);

        $partialWrites = 0;
        $form = $this->wasteForm(['item_name' => 'Chicken Breast', 'quantity' => '7', 'description' => 'Typed by the user']);

        for ($run = 1; $run <= 50; $run++) {
            $this->injectFault = true;

            $response = match ($run % 4) {
                1 => $this->from(route('waste-expiry.create'))->post(route('waste-expiry.store'), $form),
                2 => $this->from(route('waste-expiry.edit', $live))->put(route('waste-expiry.update', $live), $form),
                3 => $this->from(route('waste-expiry.index'))->delete(route('waste-expiry.destroy', $live)),
                0 => $this->from(route('admin.waste-audit.index'))->patch(route('waste-expiry.restore', $trashed->id)),
            };

            $this->injectFault = false;

            // R4: back to where the user was, with a clear message and their input
            $response->assertRedirect()
                ->assertSessionHas('error', 'The waste record could not be saved, so nothing was changed. Please try again.');

            if (in_array($run % 4, [1, 2], true)) {
                $response->assertSessionHasInput('description', 'Typed by the user');
            }

            // R2: nothing of the unit of work remains
            if ($state() !== $before) {
                $partialWrites++;
            }
        }

        $this->assertSame(0, $partialWrites, '0 partially written units of work in 50 fault-injection runs');

        // R4: every fault was logged with its context
        Log::shouldHaveReceived('error')
            ->times(50)
            ->withArgs(fn (string $message, array $context) => $message === 'Waste record write failed and was rolled back.'
                && $context['user_id'] === $this->staff->id
                && isset($context['route'], $context['exception']));

        // The user can simply try again: the same form now succeeds
        $this->post(route('waste-expiry.store'), $form)->assertSessionHasNoErrors()->assertRedirect(route('waste-expiry.index'));

        $this->assertSame(91.0, (float) $item->fresh()->quantity);
        $this->assertSame($before['audit'] + 1, AuditLog::count());
    }

    // R2: waste quantity and Module 1 stock stay consistent through every action
    public function test_stock_and_waste_stay_consistent_when_stock_deduction_is_enabled(): void
    {
        config(['waste.deduct_stock' => true]);
        $item = $this->chicken(10);
        $stock = fn () => (float) $item->fresh()->quantity;

        // Create: 2 kg leaves stock
        $this->actingAs($this->staff)->post(route('waste-expiry.store'), $this->wasteForm(['item_name' => 'chicken breast']));
        $record = WasteExpiryRecord::sole();
        $this->assertSame([$item->id, '2.00', 8.0], [$record->inventory_item_id, $record->stock_deducted, $stock()]);

        // Update to 500 g: the 2 kg come back and 0.5 kg leaves
        $this->put(route('waste-expiry.update', $record), $this->wasteForm(['quantity' => '500', 'unit' => 'g']))->assertSessionHasNoErrors();
        $this->assertSame(['0.50', 9.5], [$record->fresh()->stock_deducted, $stock()]);

        // Delete gives the stock back; undo takes it again
        $this->delete(route('waste-expiry.destroy', $record));
        $this->assertSame(10.0, $stock());
        $this->patch(route('waste-expiry.restore', $record->id));
        $this->assertSame(9.5, $stock());

        // More than the stock on hand: refused, nothing saved, nothing deducted
        $this->post(route('waste-expiry.store'), $this->wasteForm(['quantity' => '50']))->assertSessionHasErrors('quantity');
        // A unit that cannot be converted to the item's unit: refused
        $this->post(route('waste-expiry.store'), $this->wasteForm(['unit' => 'box']))->assertSessionHasErrors('unit');

        $this->assertSame([1, 9.5], [WasteExpiryRecord::count(), $stock()]);

        // Items that are not in the inventory are recorded without touching stock
        $this->post(route('waste-expiry.store'), $this->wasteForm(['item_name' => 'Kitchen towel', 'unit' => 'box']))->assertSessionHasNoErrors();
        $this->assertSame([null, null], [WasteExpiryRecord::latest('id')->first()->inventory_item_id, WasteExpiryRecord::latest('id')->first()->stock_deducted]);
    }

    // By default (not yet agreed with Module 1) no stock is changed
    public function test_stock_is_not_touched_by_default(): void
    {
        $item = $this->chicken(10);

        $this->actingAs($this->staff)->post(route('waste-expiry.store'), $this->wasteForm());

        $record = WasteExpiryRecord::sole();
        $this->assertSame([$item->id, null, 10.0], [$record->inventory_item_id, $record->stock_deducted, (float) $item->fresh()->quantity]);
    }

    // R1: the database itself refuses invalid rows, whatever the code does
    public function test_database_constraints_refuse_invalid_rows(): void
    {
        $row = [
            'item_name' => 'Direct insert', 'quantity' => 1, 'unit' => 'kg', 'reason' => 'other',
            'record_date' => today()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ];

        $refused = 0;

        foreach ([
            ['quantity' => 0],
            ['quantity' => -5],
            ['created_by' => 999999],
            ['inventory_item_id' => 999999],
        ] as $invalid) {
            try {
                // A savepoint, so the refused insert does not end the test's transaction
                DB::transaction(fn () => DB::table('waste_expiry_records')->insert($invalid + $row));
            } catch (QueryException) {
                $refused++;
            }
        }

        $this->assertSame(4, $refused);
        $this->assertSame(0, DB::table('waste_expiry_records')->count());

        // Removing an inventory item or a user keeps the waste evidence
        $item = $this->chicken();
        $record = $this->wasteRecordOf($this->otherStaff, ['inventory_item_id' => $item->id]);

        $item->delete();
        $this->otherStaff->delete();

        $this->assertSame([null, null, 'Chicken Breast'], [$record->fresh()->inventory_item_id, $record->fresh()->created_by, $record->fresh()->item_name]);
    }

    // TC-17: delete, undo within 10 minutes, and administrator restore afterwards
    public function test_tc17_a_delete_can_be_undone_by_its_owner_and_restored_by_an_administrator(): void
    {
        $record = $this->wasteRecordOf($this->staff);

        $response = $this->actingAs($this->staff)->delete(route('waste-expiry.destroy', $record));
        $response->assertSessionHas('undo', ['id' => $record->id, 'label' => 'Chicken Breast - 2 kg']);

        $this->assertSoftDeleted($record);
        $this->assertSame(0, $this->get(route('waste-expiry.index'))->viewData('summary')['total']);
        $this->get(route('waste-expiry.show', $record))->assertNotFound();

        // One click, 9 minutes later, without an administrator
        $this->travel(9)->minutes();
        $this->patch(route('waste-expiry.restore', $record->id))
            ->assertRedirect(route('waste-expiry.index'))
            ->assertSessionHas('success', 'Restored the waste record “Chicken Breast - 2 kg”.');

        $this->assertNotSoftDeleted($record);
        $this->assertSame(1, $this->get(route('waste-expiry.index'))->viewData('summary')['total']);

        // A second click finds nothing left to restore
        $this->patch(route('waste-expiry.restore', $record->id))
            ->assertSessionHas('success', 'This waste record was already restored. Nothing else was changed.');

        // After the undo period only an administrator can restore
        $this->delete(route('waste-expiry.destroy', $record));
        $this->travel(11)->minutes();
        $this->patch(route('waste-expiry.restore', $record->id))->assertForbidden();
        $this->assertSoftDeleted($record);

        $this->travel(29)->days();
        $this->actingAs($this->admin)->get(route('admin.waste-audit.index'))
            ->assertOk()
            ->assertSee(route('waste-expiry.restore', $record->id), false);

        $this->patch(route('waste-expiry.restore', $record->id))->assertRedirect(route('waste-expiry.index'));
        $this->assertNotSoftDeleted($record);
        $this->assertSame(
            ['deleted', 'restored', 'deleted', 'denied', 'restored'],
            AuditLog::orderBy('id')->pluck('action')->all(),
        );
    }

    // R3: deleted records are restorable for 30 days and purged afterwards
    public function test_deleted_records_are_purged_only_after_thirty_days(): void
    {
        $recent = $this->wasteRecordOf($this->staff, ['item_name' => 'Deleted 29 days ago']);
        $old = $this->wasteRecordOf($this->staff, ['item_name' => 'Deleted 31 days ago']);
        $live = $this->wasteRecordOf($this->staff, ['item_name' => 'Never deleted']);

        $this->travel(-31)->days();
        $old->delete();
        $this->travelBack();

        $this->travel(-29)->days();
        $recent->delete();
        $this->travelBack();

        $this->artisan('model:prune', ['--model' => [WasteExpiryRecord::class]])->assertSuccessful();

        $this->assertSame(
            ['Deleted 29 days ago', 'Never deleted'],
            WasteExpiryRecord::withTrashed()->orderBy('item_name')->pluck('item_name')->all(),
        );
        $this->assertNotSoftDeleted($live);
    }

    // R4: a fault is not shown to the user as a server error page
    public function test_a_failed_save_returns_to_the_form_with_the_typed_values(): void
    {
        $this->injectFault = true;

        $this->actingAs($this->staff)
            ->from(route('waste-expiry.create'))
            ->post(route('waste-expiry.store'), $this->wasteForm(['item_name' => 'Burger Buns', 'quantity' => '24', 'unit' => 'pcs']))
            ->assertRedirect(route('waste-expiry.create'))
            ->assertSessionHasInput(['item_name' => 'Burger Buns', 'quantity' => '24', 'unit' => 'pcs'])
            ->assertSessionHas('error');

        $this->assertSame(0, WasteExpiryRecord::withTrashed()->count());

        $this->injectFault = false;

        // The create form shows the message and still holds what was typed
        $this->get(route('waste-expiry.create'))
            ->assertSee('The waste record could not be saved, so nothing was changed. Please try again.')
            ->assertSee('value="Burger Buns"', false);
    }
}
