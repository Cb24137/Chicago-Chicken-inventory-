<?php

namespace App\Reports;

use App\Models\Purchase;
use App\Support\MonthlyTotals;
use Illuminate\Support\Collection;

// Purchase orders, spending and the most purchased products for a period.
// Spent = received orders. Committed = pending + ordered. Cancelled orders
// are listed but never counted as spending.
class PurchaseReport
{
    public function build(ReportFilters $filters): array
    {
        $orders = Purchase::with(['supplier', 'items'])
            ->whereDate('purchase_date', '>=', $filters->from->toDateString())
            ->whereDate('purchase_date', '<=', $filters->to->toDateString())
            ->when($filters->get('supplier_id'), fn ($query, $supplierId) => $query->where('supplier_id', $supplierId))
            ->when($filters->get('status'), fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->get();

        $received = $orders->where('status', 'received');
        $open = $orders->whereIn('status', ['pending', 'ordered']);
        $active = $orders->where('status', '!=', 'cancelled');
        $counts = $orders->countBy('status');
        $total = fn (Collection $rows) => round($rows->sum(fn ($order) => (float) $order->total_cost), 2);
        // New orders are priced when received, so open orders may have no price yet
        $openUnpriced = $open->whereNull('total_cost')->count();

        $bySupplier = $active->groupBy('supplier_id')
            ->map(fn (Collection $rows) => [
                'name' => $rows->first()->supplier?->name ?? 'Unknown supplier',
                'orders' => $rows->count(),
                'received' => $rows->where('status', 'received')->count(),
                'spent' => $total($rows->where('status', 'received')),
                'committed' => $total($rows->whereIn('status', ['pending', 'ordered'])),
            ])
            ->sortByDesc('spent')
            ->values();

        // Products come from the order lines (an order can hold several);
        // spending per product is the received lines' subtotals
        $lines = $active->flatMap(fn (Purchase $order) => $order->items->map(fn ($line) => [
            'order' => $order,
            'line' => $line,
        ]));

        $products = $lines->groupBy(fn ($row) => mb_strtolower(trim($row['line']->item_name)) . '|' . $row['line']->unit)
            ->map(fn (Collection $rows) => [
                'name' => $rows->first()['line']->item_name,
                'unit' => $rows->first()['line']->unit,
                'orders' => $rows->pluck('order.id')->unique()->count(),
                'quantity' => round($rows->sum(fn ($row) => (float) $row['line']->quantity), 2),
                'spent' => round($rows->where('order.status', 'received')->sum(fn ($row) => (float) $row['line']->subtotal), 2),
            ])
            ->sortBy([['orders', 'desc'], ['spent', 'desc']])
            ->take(10)
            ->values();

        return [
            'title' => 'Purchase Report',
            'period' => $filters->period(),
            'uses_dates' => true,
            'summary' => [
                [
                    'label' => 'Purchase orders',
                    'value' => number_format($orders->count()),
                    'meta' => sprintf('%d pending · %d ordered · %d received', $counts['pending'] ?? 0, $counts['ordered'] ?? 0, $counts['received'] ?? 0),
                ],
                ['label' => 'Spent', 'value' => 'RM ' . number_format($total($received), 2), 'meta' => 'Received orders'],
                ['label' => 'Committed', 'value' => 'RM ' . number_format($total($open), 2), 'meta' => $openUnpriced > 0
                    ? "Priced pending and ordered orders · {$openUnpriced} not priced yet"
                    : 'Pending and ordered orders'],
                ['label' => 'Cancelled orders', 'value' => number_format($counts['cancelled'] ?? 0), 'meta' => 'Not counted as spending'],
            ],
            'charts' => [
                [
                    'type' => 'columns',
                    'title' => 'Monthly purchasing (received orders)',
                    'points' => MonthlyTotals::series($received, 'purchase_date', $total, $filters->from, $filters->to),
                    'prefix' => 'RM ',
                    'decimals' => 2,
                    'label_heading' => 'Month',
                    'value_heading' => 'Spent (RM)',
                ],
                [
                    'type' => 'bars',
                    'title' => 'Spending by supplier',
                    'items' => $bySupplier->take(8)->map(fn ($row) => ['label' => $row['name'], 'value' => $row['spent']])->all(),
                    'prefix' => 'RM ',
                    'decimals' => 2,
                    'label_heading' => 'Supplier',
                    'value_heading' => 'Spent (RM)',
                ],
            ],
            'tables' => [
                [
                    'title' => 'Purchases by supplier',
                    'columns' => ['Supplier' => 'text', 'Orders' => 'number', 'Received' => 'number', 'Spent (RM)' => 'money', 'Committed (RM)' => 'money'],
                    'rows' => $bySupplier->map(fn ($row) => array_values($row))->all(),
                    'empty' => 'No purchase orders in this period.',
                ],
                [
                    'title' => 'Most frequently purchased products',
                    'columns' => ['Product' => 'text', 'Unit' => 'text', 'Orders' => 'number', 'Total quantity' => 'number', 'Spent (RM)' => 'money'],
                    'rows' => $products->map(fn ($row) => array_values($row))->all(),
                    'empty' => 'No purchase orders in this period.',
                ],
                [
                    'title' => 'Purchase orders',
                    'columns' => [
                        'PO number' => 'code', 'Purchase date' => 'date', 'Supplier' => 'text', 'Items' => 'number',
                        'Products' => 'text', 'Grand total (RM)' => 'money', 'Status' => 'text',
                    ],
                    'rows' => $orders->map(fn (Purchase $order) => [
                        $order->po_number,
                        $order->purchase_date,
                        $order->supplier?->name ?? '—',
                        $order->items->count(),
                        $order->items->pluck('item_name')->implode(', '),
                        // Not priced: shown as "—" (blank in CSV), never 0.00
                        $order->total_cost === null ? null : (float) $order->total_cost,
                        $order->statusLabel(),
                    ])->all(),
                    'empty' => 'No purchase orders match these filters.',
                ],
                [
                    'title' => 'Order items',
                    'columns' => [
                        'PO number' => 'code', 'Product' => 'text', 'Quantity' => 'number', 'Unit' => 'text',
                        'Unit price (RM)' => 'money', 'Subtotal (RM)' => 'money', 'Status' => 'text',
                    ],
                    'rows' => $orders->flatMap(fn (Purchase $order) => $order->items->map(fn ($line) => [
                        $order->po_number,
                        $line->item_name,
                        (float) $line->quantity,
                        Purchase::unitShort($line->unit),
                        $line->unit_price === null ? null : (float) $line->unit_price,
                        $line->subtotal === null ? null : (float) $line->subtotal,
                        $order->statusLabel(),
                    ]))->all(),
                    'empty' => 'No purchase orders match these filters.',
                ],
            ],
            'notes' => [
                'Spent counts received orders only. Committed is the value of pending and ordered orders.',
                'Each item is priced from Food & Beverage Inventory when it is ordered. An order\'s grand total is the sum of its item subtotals, so totals are counted once per order.',
                'Cancelled orders are listed but never counted as spending.',
            ],
        ];
    }
}
