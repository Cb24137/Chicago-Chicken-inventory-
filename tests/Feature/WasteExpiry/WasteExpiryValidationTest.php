<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Module 4: validation and missing-record handling for waste records
// (tactic S3 "validate input"; SQAP TC-02, TC-03, TC-04 and TC-13).
class WasteExpiryValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
    }

    private function validRecord(array $overrides = []): array
    {
        return array_merge([
            'item_name' => 'Milk',
            'quantity' => '2',
            'unit' => 'litre',
            'reason' => 'expired',
            'expiry_date' => '2026-10-01',
            'record_date' => '2026-10-05',
            'description' => 'Past expiry date',
        ], $overrides);
    }

    private function savedRecord(): WasteExpiryRecord
    {
        // Recorded by the staff member, who may therefore still edit it
        return WasteExpiryRecord::factory()->ownedBy($this->staff)->create($this->validRecord());
    }

    private function unchanged(WasteExpiryRecord $record): void
    {
        $fresh = $record->fresh();

        $this->assertSame(
            ['Milk', '2.00', 'litre', 'expired', '2026-10-01', '2026-10-05', 'Past expiry date'],
            [$fresh->item_name, $fresh->quantity, $fresh->unit, $fresh->reason,
                $fresh->expiry_date->toDateString(), $fresh->record_date->toDateString(), $fresh->description],
        );
    }

    public function test_required_fields(): void
    {
        $this->actingAs($this->staff)->post(route('waste-expiry.store'), [])
            ->assertSessionHasErrors(['item_name', 'quantity', 'unit', 'reason', 'record_date'])
            ->assertSessionDoesntHaveErrors(['expiry_date', 'description']);

        $this->assertSame(0, WasteExpiryRecord::count());
    }

    public function test_invalid_values_are_rejected_when_creating(): void
    {
        $invalid = [
            'item_name' => [str_repeat('x', 256)],
            'quantity' => ['0', '-1', 'lots', '2.555', '100000'],
            'unit' => [str_repeat('u', 31), 'banana', 'KG'],
            'reason' => ['stolen', 'Expired'],
            'expiry_date' => ['not-a-date', '2026-02-31'],
            'record_date' => ['yesterday-ish', '2026-13-01', '2999-01-01'],
            'description' => [str_repeat('d', 2001)],
        ];

        foreach ($invalid as $field => $values) {
            foreach ($values as $value) {
                $this->actingAs($this->staff)
                    ->post(route('waste-expiry.store'), $this->validRecord([$field => $value]))
                    ->assertSessionHasErrors($field);
            }
        }

        $this->assertSame(0, WasteExpiryRecord::count());
    }

    public function test_every_reason_and_optional_fields_are_accepted(): void
    {
        foreach (['expired', 'spoiled', 'damaged', 'other'] as $reason) {
            $this->actingAs($this->staff)
                ->post(route('waste-expiry.store'), $this->validRecord([
                    'reason' => $reason, 'quantity' => '0.01', 'expiry_date' => '', 'description' => '',
                ]))
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('waste-expiry.index'));
        }

        $this->assertSame(['expired', 'spoiled', 'damaged', 'other'], WasteExpiryRecord::orderBy('id')->pluck('reason')->all());
        $this->assertSame(0, WasteExpiryRecord::whereNotNull('expiry_date')->count());
    }

    // TC-04: the unit is an allow-list on the server. A tampered request
    // cannot store a unit that the form does not offer.
    public function test_only_units_from_the_configured_list_are_accepted(): void
    {
        foreach (config('waste.units') as $unit) {
            $this->actingAs($this->staff)
                ->post(route('waste-expiry.store'), $this->validRecord(['unit' => $unit]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(config('waste.units'), WasteExpiryRecord::orderBy('id')->pluck('unit')->all());

        foreach (['banana', 'barrel', str_repeat('u', 30)] as $unit) {
            $this->post(route('waste-expiry.store'), $this->validRecord(['unit' => $unit]))
                ->assertSessionHasErrors(['unit' => 'Please choose a unit from the list.']);
        }

        $this->assertSame(count(config('waste.units')), WasteExpiryRecord::count());
    }

    // TC-03: quantity boundaries
    public function test_quantity_boundaries(): void
    {
        foreach (['0.01', '1', '2.5', '99999.99'] as $accepted) {
            $this->actingAs($this->staff)
                ->post(route('waste-expiry.store'), $this->validRecord(['quantity' => $accepted]))
                ->assertSessionHasNoErrors();
        }

        foreach (['0', '0.00', '-0.01', '0.001', '2.555', '100000', 'two', ''] as $rejected) {
            $this->post(route('waste-expiry.store'), $this->validRecord(['quantity' => $rejected]))
                ->assertSessionHasErrors('quantity');
        }

        $this->assertSame(['0.01', '1.00', '2.50', '99999.99'], WasteExpiryRecord::orderBy('id')->pluck('quantity')->all());
    }

    // The record date may be today but never a future day
    public function test_the_record_date_cannot_be_in_the_future(): void
    {
        $this->travelTo('2026-12-01 23:30:00');

        $this->actingAs($this->staff)
            ->post(route('waste-expiry.store'), $this->validRecord(['record_date' => '2026-12-01']))
            ->assertSessionHasNoErrors();

        $this->post(route('waste-expiry.store'), $this->validRecord(['record_date' => '2026-12-02']))
            ->assertSessionHasErrors(['record_date' => 'The record date cannot be in the future.']);

        // The expiry date is free: an item can be wasted before or after it
        $this->post(route('waste-expiry.store'), $this->validRecord(['expiry_date' => '2027-01-15', 'record_date' => '2026-12-01']))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, WasteExpiryRecord::count());
    }

    public function test_invalid_updates_are_rejected_and_change_nothing(): void
    {
        $record = $this->savedRecord();

        foreach ([
            ['item_name' => ''],
            ['quantity' => '0'],
            ['reason' => 'stolen'],
            ['record_date' => ''],
            ['expiry_date' => '2026-02-31'],
            ['description' => str_repeat('d', 2001)],
        ] as $change) {
            $this->actingAs($this->staff)
                ->put(route('waste-expiry.update', $record), $this->validRecord(array_merge(['item_name' => 'Renamed'], $change)))
                ->assertSessionHasErrors(array_key_first($change));

            $this->unchanged($record);
        }
    }

    public function test_missing_records_give_not_found_and_change_nothing(): void
    {
        $record = $this->savedRecord();
        $missing = $record->id + 100;

        $this->actingAs($this->staff);
        $this->get(route('waste-expiry.show', $missing))->assertNotFound();
        $this->get(route('waste-expiry.edit', $missing))->assertNotFound();
        $this->put(route('waste-expiry.update', $missing), $this->validRecord())->assertNotFound();
        $this->delete(route('waste-expiry.destroy', $missing))->assertNotFound();

        // A missing record is reported before the submitted data is validated
        $this->put(route('waste-expiry.update', $missing), ['item_name' => '', 'quantity' => '-1'])
            ->assertNotFound()
            ->assertSessionDoesntHaveErrors();
        $this->put(route('waste-expiry.update', $missing), [])->assertNotFound();

        $this->assertSame(1, WasteExpiryRecord::count());
        $this->unchanged($record);
    }

    // Failed validation goes back to the form it came from, with Laravel's
    // default messages and the typed values kept (create and edit alike).
    public function test_failed_validation_returns_to_the_form_with_the_same_messages_and_input(): void
    {
        $record = $this->savedRecord();
        $invalid = $this->validRecord([
            'item_name' => 'Cheese', 'quantity' => '0', 'unit' => str_repeat('u', 31), 'reason' => 'stolen',
        ]);
        $messages = [
            'quantity' => 'The quantity field must be greater than 0.',
            'unit' => 'The unit field must not be greater than 30 characters.',
            'reason' => 'The selected reason is invalid.',
        ];

        $this->actingAs($this->staff)
            ->from(route('waste-expiry.create'))
            ->post(route('waste-expiry.store'), $invalid)
            ->assertRedirect(route('waste-expiry.create'))
            ->assertSessionHasErrors($messages)
            ->assertSessionHasInput('item_name', 'Cheese');

        $this->from(route('waste-expiry.edit', $record))
            ->put(route('waste-expiry.update', $record), $invalid)
            ->assertRedirect(route('waste-expiry.edit', $record))
            ->assertSessionHasErrors($messages)
            ->assertSessionHasInput('item_name', 'Cheese');

        $this->assertSame(1, WasteExpiryRecord::count());
        $this->unchanged($record);
    }

    public function test_fields_outside_the_form_are_ignored(): void
    {
        $extra = ['id' => 999, 'created_at' => '2000-01-01 00:00:00', 'created_by' => 12345, 'stock_deducted' => 50];

        $this->actingAs($this->staff)
            ->post(route('waste-expiry.store'), $this->validRecord($extra))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('waste-expiry.index'));

        $record = WasteExpiryRecord::sole();
        $this->assertNotSame(999, $record->id);
        $this->assertNotSame('2000-01-01', $record->created_at->toDateString());
        $this->assertSame([$this->staff->id, null], [$record->created_by, $record->stock_deducted]);

        $this->put(route('waste-expiry.update', $record), $this->validRecord($extra + ['item_name' => 'Cream']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('waste-expiry.index'));

        $this->assertSame(['Cream', 1], [$record->fresh()->item_name, WasteExpiryRecord::count()]);
        $this->assertNull(WasteExpiryRecord::find(999));
    }

    public function test_the_create_form_ignores_invalid_prefill_values(): void
    {
        $this->actingAs($this->staff)
            ->get(route('waste-expiry.create', [
                'item_name' => 'Yoghurt', 'unit' => 'banana', 'reason' => 'stolen', 'expiry_date' => '2026-02-31',
            ]))
            ->assertOk()
            ->assertViewHas('wasteExpiryRecord', fn (WasteExpiryRecord $record) => $record->item_name === 'Yoghurt'
                && $record->unit === null && $record->reason === null && $record->expiry_date === null);
    }
}
