<?php

namespace App\Services\Storage;

use App\Models\ActivityLog;
use App\Models\InventoryItem;
use App\Models\StorageAssignment;
use App\Models\StorageLocation;
use App\Models\StorageMovement;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Module 3: puts inventory stock into storage locations, moves it between
 * locations and corrects recorded quantities.
 *
 * Rules enforced here, whatever form or test calls it:
 *  - quantities are greater than zero, with at most 2 decimal places, and
 *    whole numbers for items counted in pieces;
 *  - an item's assignments never add up to more than its stock in Module 1;
 *  - new stock only goes into active locations;
 *  - a transfer never takes more than the source location holds;
 *  - the item's total stock in Module 1 is never changed here. Storage only
 *    records where the stock is kept.
 *
 * Every operation runs in one database transaction that first locks the
 * inventory item row. Operations on the same item therefore run one after
 * another, and a failed check leaves every record unchanged. Each form
 * carries a request token: submitting the same form twice returns the first
 * result instead of moving stock twice.
 *
 * Problems are thrown as ValidationException, so forms show the message
 * next to the field that caused it.
 */
class StorageAllocation
{
    public function assign(
        InventoryItem $item,
        StorageLocation $location,
        string|float|int $quantity,
        ?string $notes = null,
        bool $addToExisting = false,
        ?string $token = null,
    ): StorageMovement {
        $amount = $this->toHundredths($quantity);

        return $this->run($item, $token, function (InventoryItem $item) use ($location, $amount, $notes, $addToExisting, $token) {
            $this->ensureValidAmount($item, $amount);
            $location = $this->lockActiveLocation($location, 'storage_location_id');

            $assignments = $item->storageAssignments()->lockForUpdate()->get();
            $assigned = $assignments->sum(fn (StorageAssignment $assignment) => $this->toHundredths($assignment->quantity));
            $available = max(0, $this->toHundredths($item->quantity) - $assigned);

            if ($amount > $available) {
                $this->fail('quantity', $available === 0
                    ? "All {$this->format($item->quantity, $item)} of {$item->item_name} is already assigned to storage locations. Transfer it instead, or receive more stock first."
                    : "Only {$this->format($available, $item, true)} of {$item->item_name} is unassigned "
                        . "(stock {$this->format($item->quantity, $item)}, already assigned {$this->format($assigned, $item, true)}). Enter {$this->format($available, $item, true)} or less.");
            }

            $existing = $assignments->firstWhere('storage_location_id', $location->id);

            if ($existing && ! $addToExisting) {
                $this->fail('storage_location_id', "{$location->name} already holds {$this->format($existing->quantity, $item)} of {$item->item_name}. "
                    . 'Tick “Add to the existing quantity” to combine them, or correct that assignment instead.');
            }

            $before = $existing ? $this->toHundredths($existing->quantity) : 0;
            $after = $before + $amount;

            if ($existing) {
                $existing->update(['quantity' => $this->toDecimal($after), 'notes' => $notes ?: $existing->notes]);
            } else {
                StorageAssignment::create([
                    'inventory_item_id' => $item->id,
                    'storage_location_id' => $location->id,
                    'quantity' => $this->toDecimal($after),
                    'notes' => $notes ?: null,
                ]);
            }

            return $this->record('assigned', $item, null, $location, $amount, $before, $after, $notes, $token);
        });
    }

    public function transfer(
        InventoryItem $item,
        StorageLocation $from,
        StorageLocation $to,
        string|float|int $quantity,
        ?string $reason = null,
        ?string $token = null,
    ): StorageMovement {
        $amount = $this->toHundredths($quantity);

        if ($from->is($to)) {
            $this->fail('to_location_id', 'Choose a different destination. Stock cannot be transferred to the location it is already in.');
        }

        return $this->run($item, $token, function (InventoryItem $item) use ($from, $to, $amount, $reason, $token) {
            $this->ensureValidAmount($item, $amount);
            $to = $this->lockActiveLocation($to, 'to_location_id', "{$to->name} is inactive. Stock cannot be transferred to an inactive location.");

            // Both rows belong to the same inventory item, so the source and
            // destination quantities always use the same unit.
            $source = $item->storageAssignments()->where('storage_location_id', $from->id)->lockForUpdate()->first();
            $target = $item->storageAssignments()->where('storage_location_id', $to->id)->lockForUpdate()->first();
            $held = $source ? $this->toHundredths($source->quantity) : 0;

            if ($held === 0) {
                $this->fail('from_location_id', "{$item->item_name} is not stored in {$from->name}.");
            }

            if ($amount > $held) {
                $this->fail('quantity', "Only {$this->format($held, $item, true)} of {$item->item_name} is stored in {$from->name}. Enter {$this->format($held, $item, true)} or less.");
            }

            if ($amount === $held) {
                $source->delete();
            } else {
                $source->update(['quantity' => $this->toDecimal($held - $amount)]);
            }

            if ($target) {
                $target->update(['quantity' => $this->toDecimal($this->toHundredths($target->quantity) + $amount)]);
            } else {
                StorageAssignment::create([
                    'inventory_item_id' => $item->id,
                    'storage_location_id' => $to->id,
                    'quantity' => $this->toDecimal($amount),
                ]);
            }

            return $this->record('transferred', $item, $from, $to, $amount, null, null, $reason, $token);
        });
    }

    // Remove Assignment: takes the item out of this location only. The
    // inventory item and its stock stay in Module 1 (now unassigned);
    // nothing is deleted or recorded as waste.
    public function remove(StorageAssignment $assignment, ?string $reason = null): StorageMovement
    {
        return $this->correct($assignment, 0, $reason);
    }

    // Set the recorded quantity after a physical count. 0 removes the item
    // from the location.
    public function correct(
        StorageAssignment $assignment,
        string|float|int $quantity,
        ?string $reason,
        ?string $token = null,
    ): StorageMovement {
        $target = $this->toHundredths($quantity);
        $assignmentId = $assignment->id;

        return $this->run($assignment->inventoryItem, $token, function (InventoryItem $item) use ($assignmentId, $target, $reason, $token) {
            if ($target < 0) {
                $this->fail('quantity', 'The quantity cannot be negative. Enter 0 to remove the item from this location.');
            }

            if ($target > 0) {
                $this->ensureValidAmount($item, $target);
            }

            $assignments = $item->storageAssignments()->lockForUpdate()->get();
            $current = $assignments->firstWhere('id', $assignmentId);

            if (! $current) {
                $this->fail('quantity', 'This assignment was changed by someone else in the meantime. Go back to the location and try again.');
            }

            $location = $current->storageLocation;
            $before = $this->toHundredths($current->quantity);

            if ($target === $before) {
                $this->fail('quantity', "{$this->format($before, $item, true)} is already the recorded quantity. Enter the new amount.");
            }

            if ($target > $before) {
                // Adding stock to the location: same rules as a new assignment
                $this->lockActiveLocation($location, 'quantity', "{$location->name} is inactive, so its quantity can only be lowered. Transfer the stock to an active location instead.");

                $elsewhere = $assignments->where('id', '!=', $current->id)
                    ->sum(fn (StorageAssignment $assignment) => $this->toHundredths($assignment->quantity));
                $maximum = $this->toHundredths($item->quantity) - $elsewhere;

                if ($target > $maximum) {
                    $this->fail('quantity', "At most {$this->format(max(0, $maximum), $item, true)} can be recorded here: {$item->item_name} has "
                        . "{$this->format($item->quantity, $item)} in stock and {$this->format($elsewhere, $item, true)} is assigned to other locations.");
                }
            }

            if ($target === 0) {
                $current->delete();
            } else {
                $current->update(['quantity' => $this->toDecimal($target)]);
            }

            $decrease = $target < $before;

            return $this->record(
                $target === 0 ? 'removed' : 'corrected',
                $item,
                $decrease ? $location : null,
                $decrease ? null : $location,
                abs($target - $before),
                $before,
                $target,
                $reason,
                $token,
            );
        });
    }

    // ---------- Shared steps ----------

    // Lock the item, skip repeated submissions, run the operation, and turn
    // a simultaneous duplicate submission into "already processed".
    private function run(InventoryItem $item, ?string $token, callable $operation): StorageMovement
    {
        try {
            return DB::transaction(function () use ($item, $token, $operation) {
                $locked = InventoryItem::whereKey($item->getKey())->lockForUpdate()->first();

                if (! $locked) {
                    $this->fail('inventory_item_id', 'This inventory item no longer exists.');
                }

                if ($token && ($processed = StorageMovement::firstWhere('request_token', $token))) {
                    return $processed;
                }

                return $operation($locked);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($token && ($processed = StorageMovement::firstWhere('request_token', $token))) {
                return $processed;
            }

            throw $exception;
        }
    }

    // Read the location's latest status, holding a shared lock so it cannot
    // be deactivated until this transaction finishes.
    private function lockActiveLocation(StorageLocation $location, string $field, ?string $inactiveMessage = null): StorageLocation
    {
        $fresh = StorageLocation::whereKey($location->getKey())->sharedLock()->first();

        if (! $fresh) {
            $this->fail($field, 'This storage location no longer exists.');
        }

        if (! $fresh->is_active) {
            $this->fail($field, $inactiveMessage ?? "{$fresh->name} is inactive. Choose an active storage location.");
        }

        return $fresh;
    }

    private function ensureValidAmount(InventoryItem $item, int $amount, string $field = 'quantity'): void
    {
        if ($amount <= 0) {
            $this->fail($field, 'Enter a quantity greater than zero.');
        }

        if ($item->unit === 'pcs' && $amount % 100 !== 0) {
            $this->fail($field, "{$item->item_name} is counted in pieces, so enter a whole number.");
        }
    }

    private function record(
        string $type,
        InventoryItem $item,
        ?StorageLocation $from,
        ?StorageLocation $to,
        int $amount,
        ?int $before,
        ?int $after,
        ?string $reason,
        ?string $token,
    ): StorageMovement {
        $movement = StorageMovement::create([
            'type' => $type,
            'inventory_item_id' => $item->id,
            'item_name' => $item->item_name,
            'unit' => $item->unit,
            'from_location_id' => $from?->id,
            'from_location_name' => $from?->name,
            'to_location_id' => $to?->id,
            'to_location_name' => $to?->name,
            'quantity' => $this->toDecimal($amount),
            'quantity_before' => $before === null ? null : $this->toDecimal($before),
            'quantity_after' => $after === null ? null : $this->toDecimal($after),
            'reason' => $reason ?: null,
            'user_id' => auth()->id(),
            'request_token' => $token,
        ]);

        // The shared activity log (dashboard and Storage Activity History)
        ActivityLog::record('storage', $type, $movement, $movement->summary() . ($reason ? " – {$reason}" : ''));

        return $movement;
    }

    // Quantities are compared as whole hundredths, so 0.1 + 0.2 is exactly 0.3
    private function toHundredths(string|float|int|null $quantity): int
    {
        return (int) round((float) $quantity * 100);
    }

    private function toDecimal(int $hundredths): string
    {
        return number_format($hundredths / 100, 2, '.', '');
    }

    // "20 kg" from a stored decimal, or from hundredths when $isHundredths is true
    private function format(string|float|int $quantity, InventoryItem $item, bool $isHundredths = false): string
    {
        return StorageAssignment::formatQuantity($isHundredths ? $quantity / 100 : $quantity, $item->unit);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
