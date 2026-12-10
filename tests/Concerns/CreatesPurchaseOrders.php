<?php

namespace Tests\Concerns;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Arr;

// Builds purchase orders for tests. Orders hold their products in
// purchase_items; these helpers keep test set-up short.
trait CreatesPurchaseOrders
{
    // Product fields that belong to an order line rather than the order
    private array $lineFields = ['inventory_item_id', 'item_name', 'quantity', 'unit', 'unit_price'];

    /**
     * An order with one item, from single-item style attributes, e.g.
     * ['supplier_id' => 1, 'item_name' => 'Milk', 'quantity' => 10,
     *  'unit' => 'litres', 'unit_price' => 7, 'total_cost' => 70, 'status' => 'received'].
     * A given total_cost is used as-is for both the order and its line.
     */
    protected function orderWithItem(array $attributes): Purchase
    {
        return $this->orderWithItems(
            Arr::except($attributes, [...$this->lineFields]),
            [Arr::only($attributes, $this->lineFields)]
        );
    }

    /**
     * An order with several items. Each line needs item_name, quantity and
     * unit (unit_price optional); subtotals and the total are worked out
     * unless the order sets total_cost.
     */
    protected function orderWithItems(array $order, array $lines): Purchase
    {
        $lines = array_map(function (array $line) use ($order, $lines) {
            $line += ['item_name' => 'Chicken', 'quantity' => 1, 'unit' => 'kg', 'unit_price' => null];

            $line['subtotal'] = count($lines) === 1 && array_key_exists('total_cost', $order)
                ? $order['total_cost']
                : ($line['unit_price'] === null ? null : PurchaseItem::calculateSubtotal($line['quantity'], $line['unit_price']));

            return $line;
        }, $lines);

        if (! array_key_exists('total_cost', $order)) {
            $order['total_cost'] = in_array(null, array_column($lines, 'subtotal'), true)
                ? null
                : PurchaseItem::sumAmounts(array_column($lines, 'subtotal'));
        }

        $order += ['purchase_date' => today()->toDateString()];

        $purchase = Purchase::forceCreate($order);
        $purchase->items()->createMany($lines);

        return $purchase->fresh('items');
    }

    /**
     * A supplier portal login for the supplier. New purchase orders need a
     * supplier with an active account, because the supplier must approve an
     * order before it can be ordered or received.
     */
    protected function supplierPortalAccount(Supplier $supplier, bool $active = true): User
    {
        $user = User::factory()->create(['name' => $supplier->name . ' portal']);
        $user->forceFill(['role' => 'supplier', 'supplier_id' => $supplier->id, 'is_active' => $active])->save();

        return $user->fresh();
    }
}
