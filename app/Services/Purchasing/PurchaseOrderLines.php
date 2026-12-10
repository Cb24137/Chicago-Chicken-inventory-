<?php

namespace App\Services\Purchasing;

use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The item lines of a purchase order: checking the submitted rows against
 * the inventory, pricing them on the server, saving them, telling whether
 * they changed, and the version of the order a page showed (C5/C6).
 *
 * Problems come back as messages keyed by form field; PurchaseController
 * turns them into the validation response. Nothing here opens a
 * transaction: sync() runs inside the controller's.
 */
class PurchaseOrderLines
{
    // What a version looks like (see version())
    public const VERSION_PATTERN = '/^[0-9a-f]{64}$/';

    /**
     * Check the item rows against the inventory and price them.
     *
     * The rows have already passed PurchaseOrderRequest's field rules. The
     * browser only sends each row's inventory item and quantity. The product
     * name, unit, unit price, subtotals and total all come from the server,
     * so prices or totals sent by the browser are ignored. Items already on
     * the order keep the price they were ordered at; newly added items use
     * the current inventory price.
     *
     * Each row reports only its first problem. The order total is checked
     * only once every row is valid.
     *
     * Returns ['lines' => [...], 'total' => '123.45'|null, 'errors' => [field => message]].
     * When there are errors, there are no lines to save.
     */
    public function price(array $rows, ?Purchase $purchase = null): array
    {
        $existing = $purchase ? $purchase->items->keyBy('id') : collect();

        $inventory = InventoryItem::whereIn('id', collect($rows)->pluck('inventory_item_id')->filter())
            ->get()
            ->keyBy('id');

        $errors = [];
        $lines = [];
        $seen = [];
        $position = 0;

        foreach ($rows as $key => $row) {
            $position++;
            $line = isset($row['id']) ? $existing->get((int) $row['id']) : null;
            $quantity = (float) $row['quantity'];
            $itemId = isset($row['inventory_item_id']) ? (int) $row['inventory_item_id'] : null;

            // An older line whose inventory item was deleted keeps its product
            if (! $itemId && $line && ! $line->inventory_item_id) {
                $lines[] = $this->line($line->id, null, $line->item_name, $quantity, $line->unit, $line->unit_price);

                continue;
            }

            if (! $itemId) {
                $errors["items.{$key}.inventory_item_id"] = "Item {$position}: choose an inventory item, or remove this row.";

                continue;
            }

            $item = $inventory->get($itemId);

            if (isset($seen[$itemId])) {
                $errors["items.{$key}.inventory_item_id"] = "Item {$position}: “{$item->item_name}” is already item {$seen[$itemId]} of this order. Change that quantity instead.";

                continue;
            }

            $seen[$itemId] = $position;

            // Items already on the order keep the unit and price they were ordered at
            if ($line && (int) $line->inventory_item_id === $itemId) {
                [$unit, $price, $name] = [$line->unit, $line->unit_price, $line->item_name];
            } else {
                [$unit, $price, $name] = [Purchase::ORDER_UNIT_FOR_STOCK_UNIT[$item->unit] ?? null, $item->unit_price, $item->item_name];

                if ($unit === null) {
                    $errors["items.{$key}.inventory_item_id"] = "Item {$position}: “{$name}” is stocked in {$item->unit}, which purchase orders do not support.";

                    continue;
                }

                if ($price === null || (float) $price <= 0) {
                    $errors["items.{$key}.inventory_item_id"] = "Item {$position}: “{$name}” has no unit price. Set its price in Food & Beverage Inventory first.";

                    continue;
                }
            }

            // Pieces are counted, so they must be whole numbers
            if ($unit === 'pieces' && floor($quantity) != $quantity) {
                $errors["items.{$key}.quantity"] = "Item {$position}: “{$name}” is counted in pieces, so enter a whole number.";

                continue;
            }

            $lines[] = $this->line($line?->id, $itemId, $name, $quantity, $unit, $price);
        }

        if ($errors !== []) {
            return ['lines' => [], 'total' => null, 'errors' => $errors];
        }

        $priced = ! in_array(null, array_column($lines, 'subtotal'), true);
        $total = $priced ? PurchaseItem::sumAmounts(array_column($lines, 'subtotal')) : null;

        if ($total !== null && (float) $total > 99999999.99) {
            return ['lines' => [], 'total' => null, 'errors' => [
                'items' => 'The order total is too large. Please check the quantities.',
            ]];
        }

        return ['lines' => $lines, 'total' => $total, 'errors' => []];
    }

    // Save the submitted lines: update kept rows, add new ones, delete removed ones
    public function sync(Purchase $purchase, array $lines): void
    {
        $keep = [];

        foreach ($lines as $line) {
            $attributes = Arr::except($line, ['id']);
            $model = $line['id'] ? $purchase->items->firstWhere('id', $line['id']) : null;

            if ($model) {
                $model->fill($attributes)->save();
                $keep[] = $model->id;
            } else {
                $keep[] = $purchase->items()->create($attributes)->id;
            }
        }

        $purchase->items()->whereNotIn('id', $keep)->delete();
        $purchase->setRelation('items', $purchase->items()->get());
    }

    /**
     * The version of the order a person sees: its supplier, notes and lines
     * (each line's id, inventory item, product name, quantity, unit and unit
     * price). Edit forms and supplier decisions send the version the page
     * showed, and are refused when the order is no longer that version.
     *
     * Status, approval and stock fields are not part of it: they are checked
     * separately (PurchaseController::changedSinceChecked, SupplierApproval),
     * so receiving an order does not make an open edit form out of date.
     *
     * Deterministic: the same order always gives the same 64-character hex string.
     */
    public function version(Purchase $purchase): string
    {
        $amount = fn ($value) => $value === null ? null : number_format((float) $value, 2, '.', '');

        $lines = $purchase->items->sortBy('id')->map(fn (PurchaseItem $line) => [
            (int) $line->id,
            $line->inventory_item_id === null ? null : (int) $line->inventory_item_id,
            (string) $line->item_name,
            $amount($line->quantity),
            (string) $line->unit,
            $amount($line->unit_price),
        ])->values()->all();

        return hash('sha256', json_encode([
            'supplier' => $purchase->supplier_id === null ? null : (int) $purchase->supplier_id,
            'notes' => (string) $purchase->notes,
            'lines' => $lines,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    // Whether a submitted value has the form of a version
    public function isVersion(mixed $value): bool
    {
        return is_string($value) && preg_match(self::VERSION_PATTERN, $value) === 1;
    }

    // "itemId:quantity" for every line, to tell whether the items changed
    public function signature(Collection $lines): string
    {
        return $lines->map(fn ($line) => ($line->inventory_item_id ?? 'x') . ':' . number_format((float) $line->quantity, 2, '.', ''))
            ->sort()
            ->implode('|');
    }

    // One validated order line (subtotal worked out on the server). The
    // subtotal is calculated from exactly the quantity and unit price that
    // are saved, so the stored line always satisfies quantity × price = subtotal.
    private function line(?int $id, ?int $itemId, string $name, float $quantity, string $unit, $price): array
    {
        $savedQuantity = number_format($quantity, 2, '.', '');   // validated: at most 2 decimals
        $savedPrice = $price === null ? null : number_format((float) $price, 2, '.', '');

        return [
            'id' => $id,
            'inventory_item_id' => $itemId,
            'item_name' => $name,
            'quantity' => $savedQuantity,
            'unit' => $unit,
            'unit_price' => $savedPrice,
            'subtotal' => $savedPrice === null ? null : PurchaseItem::calculateSubtotal($savedQuantity, $savedPrice),
        ];
    }
}
