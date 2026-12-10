{{-- Actions for one stored item ($assignment with inventoryItem and storageLocation loaded).
     Remove only takes the item out of this location: its inventory stock is kept. --}}
@php
    $itemName = $assignment->inventoryItem->item_name;
    $locationName = $assignment->storageLocation->name;
@endphp

<div class="ccc-table-actions">
    <a href="{{ route('inventory.show', $assignment->inventory_item_id) }}"
       class="ccc-btn ccc-btn-secondary ccc-btn-sm"
       title="View {{ $itemName }} in Food & Beverage Inventory">
        <x-icon name="eye" /> View Item
    </a>

    <a href="{{ route('storage.assignments.edit', $assignment) }}"
       class="ccc-btn ccc-btn-soft ccc-btn-sm"
       title="Edit the quantity of {{ $itemName }} in {{ $locationName }}">
        <x-icon name="edit" /> Edit Quantity
    </a>

    <a href="{{ route('storage.transfers.create', ['inventory_item_id' => $assignment->inventory_item_id, 'from_location_id' => $assignment->storage_location_id]) }}"
       class="ccc-btn ccc-btn-secondary ccc-btn-sm"
       title="Move {{ $itemName }} to another location">
        <x-icon name="arrow-right" /> Transfer
    </a>

    <form method="POST"
          action="{{ route('storage.assignments.destroy', $assignment) }}"
          class="ccc-inline-form"
          data-confirm="Remove {{ $itemName }} ({{ $assignment->quantityLabel() }}) from {{ $locationName }}? The item stays in inventory; its stock just becomes unassigned.">
        @csrf
        @method('DELETE')
        <button type="submit" class="ccc-btn ccc-btn-danger ccc-btn-sm" title="Remove {{ $itemName }} from {{ $locationName }}">
            <x-icon name="trash" /> Remove
        </button>
    </form>
</div>
