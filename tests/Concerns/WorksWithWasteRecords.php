<?php

namespace Tests\Concerns;

use App\Models\Supplier;
use App\Models\User;
use App\Models\WasteExpiryRecord;

// Shared set-up for the Module 4 (Waste & Expiry) tests
trait WorksWithWasteRecords
{
    protected User $admin;
    protected User $staff;
    protected User $otherStaff;
    protected User $supplier;

    protected function createWasteUsers(): void
    {
        $this->admin = User::factory()->admin()->create(['name' => 'Alya Admin']);
        $this->staff = User::factory()->staff()->create(['name' => 'Sam Staff']);
        $this->otherStaff = User::factory()->staff()->create(['name' => 'Olivia Other']);
        $this->supplier = User::factory()->supplier()->create([
            'name' => 'Fresh Farm portal',
            'supplier_id' => Supplier::create(['name' => 'Fresh Farm'])->id,
        ]);
    }

    // Values of a valid waste record form
    protected function wasteForm(array $overrides = []): array
    {
        return array_merge([
            'item_name' => 'Chicken Breast',
            'quantity' => '2',
            'unit' => 'kg',
            'reason' => 'spoiled',
            'expiry_date' => '',
            'record_date' => today()->toDateString(),
            'description' => 'Left out of the chiller',
        ], $overrides);
    }

    // A saved record that the given user recorded just now
    protected function wasteRecordOf(User $user, array $attributes = []): WasteExpiryRecord
    {
        return WasteExpiryRecord::factory()->ownedBy($user)->create($attributes + [
            'item_name' => 'Chicken Breast', 'quantity' => 2, 'unit' => 'kg', 'reason' => 'spoiled',
        ]);
    }

    // Every stored column of a record, to prove that nothing changed
    protected function stored(WasteExpiryRecord $record): array
    {
        return (array) \Illuminate\Support\Facades\DB::table('waste_expiry_records')->where('id', $record->id)->first();
    }
}
