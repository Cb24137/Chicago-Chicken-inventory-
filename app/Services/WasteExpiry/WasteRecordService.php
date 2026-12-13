<?php

namespace App\Services\WasteExpiry;

use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Module 4: the business rules for changing waste records (tactic M1).
//
// R2 "transactions": every change is one unit of work - the waste row, its
// audit entry (S4) and, when enabled, the stock adjustment in Module 1 are
// committed together or not at all. Any exception rolls everything back.
class WasteRecordService
{
    public function create(array $data, User $user): WasteExpiryRecord
    {
        return DB::transaction(function () use ($data, $user) {
            $record = new WasteExpiryRecord($data);
            $record->created_by = $user->id;
            $record->inventory_item_id = $this->matchingInventoryItemId($record->item_name);

            $this->deductStock($record);
            $record->save();

            $this->audit($user, 'created', $record, before: null, after: $record->snapshot());

            return $record;
        });
    }

    public function update(WasteExpiryRecord $record, array $data, User $user): WasteExpiryRecord
    {
        return DB::transaction(function () use ($record, $data, $user) {
            $before = $record->snapshot();

            // Give back what the old values took from stock, then take the new amount
            $this->returnStock($record);

            $record->fill($data);
            $record->inventory_item_id = $this->matchingInventoryItemId($record->item_name);

            $this->deductStock($record);
            $record->save();

            $this->audit($user, 'updated', $record, $before, $record->snapshot());

            return $record;
        });
    }

    // R3: a soft delete, so the record can be restored
    public function delete(WasteExpiryRecord $record, User $user): void
    {
        DB::transaction(function () use ($record, $user) {
            $before = $record->snapshot();

            if ($this->returnStock($record)) {
                $record->saveQuietly();
            }

            $record->delete();

            $this->audit($user, 'deleted', $record, $before, after: null);
        });
    }

    public function restore(WasteExpiryRecord $record, User $user): void
    {
        DB::transaction(function () use ($record, $user) {
            $this->deductStock($record);
            $record->restore();

            $this->audit($user, 'restored', $record, before: null, after: $record->snapshot());
        });
    }

    private function audit(User $user, string $action, WasteExpiryRecord $record, ?array $before, ?array $after): void
    {
        AuditLog::record(
            $user,
            $action,
            WasteExpiryRecord::class,
            $record->getKey(),
            $before,
            $after,
            AuditLog::ACTIONS[$action] . " waste record for “{$record->item_name}”"
        );
    }

    // Waste records keep the item name as text. When an inventory item has
    // exactly that name, the record is linked to it (case is ignored).
    private function matchingInventoryItemId(?string $itemName): ?int
    {
        $name = mb_strtolower(trim((string) $itemName));

        if ($name === '') {
            return null;
        }

        return InventoryItem::whereRaw('LOWER(item_name) = ?', [$name])->orderBy('id')->value('id');
    }

    // Optional stock deduction in Module 1 (config('waste.deduct_stock')).
    // The item row is locked first, so two staff recording waste for the
    // same item at the same moment cannot both read the old stock value.
    // The amount taken is remembered on the record (not yet saved here).
    private function deductStock(WasteExpiryRecord $record): void
    {
        if (! config('waste.deduct_stock') || ! $record->inventory_item_id) {
            return;
        }

        $item = InventoryItem::whereKey($record->inventory_item_id)->lockForUpdate()->first();

        if (! $item) {
            return;
        }

        [$unit, $factor] = config("waste.unit_conversions.{$record->unit}", [null, null]);

        if ($unit !== $item->unit) {
            throw ValidationException::withMessages([
                'unit' => "{$item->item_name} is kept in {$item->unit}, so its waste cannot be recorded in {$record->unit}.",
            ]);
        }

        $amount = round((float) $record->quantity * $factor, 2);

        if ((float) $item->quantity < $amount) {
            throw ValidationException::withMessages([
                'quantity' => 'This is more than the stock on hand (' . (float) $item->quantity . " {$item->unit} of {$item->item_name}).",
            ]);
        }

        $item->decrement('quantity', $amount);
        $record->stock_deducted = $amount;
    }

    // Gives back exactly what this record took earlier. Returns true when
    // the record changed (the caller saves it).
    private function returnStock(WasteExpiryRecord $record): bool
    {
        $amount = (float) $record->stock_deducted;

        if ($amount <= 0) {
            return false;
        }

        $item = $record->inventory_item_id
            ? InventoryItem::whereKey($record->inventory_item_id)->lockForUpdate()->first()
            : null;

        $item?->increment('quantity', $amount);
        $record->stock_deducted = null;

        return true;
    }
}
