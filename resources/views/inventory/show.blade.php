@extends('layouts.app')

@section('title', 'View Inventory Item')

@section('content')
    <x-page-header
        title="Inventory Details"
        description="View the selected inventory item's information.">
        <x-slot:actions>
            <a href="{{ route('inventory.index') }}"
               class="ccc-btn ccc-btn-secondary">
                Back to Inventory
            </a>
        </x-slot:actions>
    </x-page-header>

    <section class="ccc-card">
        <div style="padding: 24px;">

            <h3>{{ $inventoryItem->item_name }}</h3>

            <table class="table">
                <tbody>
                    <tr>
                        <th>Item Name</th>
                        <td>{{ $inventoryItem->item_name }}</td>
                    </tr>

                    <tr>
                        <th>Category</th>
                        <td>{{ $inventoryItem->category }}</td>
                    </tr>

                    <tr>
                        <th>Measurement Unit</th>
                        <td>{{ $inventoryItem->unit }}</td>
                    </tr>

                    <tr>
                        <th>Current Quantity</th>
                        <td>{{ number_format((float) $inventoryItem->quantity, 2) }}</td>
                    </tr>

                    <tr>
                        <th>Minimum Stock Level</th>
                        <td>{{ number_format((float) $inventoryItem->minimum_stock, 2) }}</td>
                    </tr>

                    <tr>
                        <th>Unit Price</th>
                        <td>RM {{ number_format((float) $inventoryItem->unit_price, 2) }}</td>
                    </tr>

                    <tr>
                        <th>Stock Status</th>
                        <td>
                            @if ($inventoryItem->quantity <= 0)
                                Out of Stock
                            @elseif ($inventoryItem->quantity <= $inventoryItem->minimum_stock)
                                Low Stock
                            @else
                                In Stock
                            @endif
                        </td>
                    </tr>
                </tbody>
            </table>

            <a href="{{ route('inventory.edit', $inventoryItem->id) }}"
               class="ccc-btn ccc-btn-primary">
                Edit Inventory
            </a>
        </div>
    </section>
@endsection
