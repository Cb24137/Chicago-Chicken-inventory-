{{-- Shared purchase order form (create + edit): one supplier and one or more
     inventory items. Units, unit prices, subtotals, the grand total and the
     purchase date are shown read-only; the server works them all out again
     from the saved inventory prices (see PurchaseOrderLines::price; the date
     is set by PurchaseController::store). --}}
@php
    $stockLocked = $purchase->exists && $purchase->hasAddedStock();
    $termsLocked = $purchase->exists && $purchase->isApproved();
    // Received or approved orders keep their items exactly as they are
    $itemsLocked = $stockLocked || $termsLocked;
    $isRejected = $purchase->exists && $purchase->isRejected();

    $lines = $purchase->exists ? $purchase->items->keyBy('id') : collect();
    $rows = old('items', $rows);
    $money = fn ($value) => 'RM ' . number_format((float) $value, 2);

    // Unit, price and subtotal shown for a row: an item already on the order
    // keeps the price it was ordered at; any other item uses today's price
    $rowView = function (array $row) use ($lines, $itemCatalogue) {
        $line = isset($row['id']) ? $lines->get((int) $row['id']) : null;
        $itemId = $row['inventory_item_id'] ?? null;
        $sameItem = $line && (string) $line->inventory_item_id === (string) $itemId;
        $item = $itemId ? ($itemCatalogue[$itemId] ?? null) : null;

        $unit = $sameItem ? \App\Models\Purchase::unitShort($line->unit) : ($item['unit'] ?? null);
        $price = $sameItem ? $line->unit_price : ($item['price'] ?? null);
        $quantity = is_numeric($row['quantity'] ?? null) ? (float) $row['quantity'] : null;

        return [
            'line' => $line,
            'unit' => $unit,
            'price' => $price,
            'subtotal' => $price !== null && $quantity !== null
                ? \App\Models\PurchaseItem::calculateSubtotal($quantity, $price)
                : null,
            'whole' => $sameItem ? $line->unit === 'pieces' : ($item['whole'] ?? false),
        ];
    };

    $duplicateNames = $suppliers->countBy('name')->filter(fn ($count) => $count > 1);
    $selectedSupplier = (string) old('supplier_id', $purchase->supplier_id);
@endphp

<form method="POST"
      action="{{ $action }}"
      class="ccc-card ccc-form-card is-wide"
      data-purchase-form
      data-catalogue="{{ json_encode($itemCatalogue) }}"
      data-max-items="{{ $maxItems }}">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    {{-- The version of the order this form was opened on (C5): a save from
         an older form is refused. After a validation error it stays the
         version first opened, so changes made by others meanwhile are never
         overwritten. --}}
    @if ($purchase->exists)
        <input type="hidden" name="version" value="{{ old('version', $version) }}">
    @endif

    @if ($stockLocked || $termsLocked || $isRejected)
        <div class="ccc-form-section">
            @if ($stockLocked)
                <div class="ccc-alert is-info ccc-mb-0">
                    <x-icon name="lock" />
                    <div class="ccc-alert-content">
                        <strong>Stock already received</strong> on {{ $purchase->stock_added_at->format('d M Y') }}, so the items are locked to keep stock levels correct.
                    </div>
                </div>
            @elseif ($termsLocked)
                <div class="ccc-alert is-success ccc-mb-0">
                    <x-icon name="lock" />
                    <div class="ccc-alert-content">
                        <strong>Approved by the supplier</strong> on {{ $purchase->approval_responded_at?->format('d M Y') }}.
                        The supplier and items are locked to match what they approved.
                    </div>
                </div>
            @else
                <div class="ccc-alert is-error ccc-mb-0">
                    <x-icon name="close" />
                    <div class="ccc-alert-content">
                        <strong>Rejected by the supplier:</strong> {{ $purchase->rejection_reason }}
                        <br>Change the order and save to send it back to the supplier for approval.
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- 1. Supplier information --}}
    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Supplier information</h2>
        @unless ($purchase->exists)
            <p class="ccc-form-section-text">The supplier receives the whole order and approves or rejects it.</p>
        @endunless

        <div class="ccc-form-grid">
            <div class="ccc-field">
                <label for="supplier_id" class="ccc-label">Supplier <span class="ccc-required">*</span></label>
                <select id="supplier_id" name="supplier_id" required @disabled($termsLocked)
                        class="ccc-input @error('supplier_id') is-invalid @enderror">
                    <option value="">Select a supplier</option>
                    @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}" @selected($selectedSupplier === (string) $supplier->id)>
                            {{ $supplier->name }}{{ $duplicateNames->has($supplier->name) ? ' (ID ' . $supplier->id . ')' : '' }}
                        </option>
                    @endforeach
                </select>
                <x-field-error name="supplier_id" />
            </div>

            {{-- Set by the server when the order is created; never editable --}}
            <div class="ccc-field">
                <span class="ccc-label" id="purchase-date-label">Purchase date</span>
                <div class="ccc-static-field" aria-labelledby="purchase-date-label">
                    <x-icon name="calendar" />
                    <span>{{ ($purchase->purchase_date ?? today())->format('d M Y') }}</span>
                    <span class="ccc-static-note">{{ $purchase->exists ? 'Original order date' : 'Today · set automatically' }}</span>
                </div>
            </div>
        </div>
    </div>

    {{-- 2. Order items --}}
    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Order items</h2>
        <p class="ccc-form-section-text">
            @if ($itemsLocked)
                These items can no longer be changed.
            @else
                Choose each item and its quantity. The unit and price come from Food &amp; Beverage Inventory.
            @endif
        </p>

        @error('items')
            <p class="ccc-field-error ccc-mb">{{ $message }}</p>
        @enderror

        <div class="ccc-po-items-wrap">
            <table class="ccc-po-items">
                <thead>
                    <tr>
                        <th scope="col">Inventory item</th>
                        <th scope="col" class="is-qty">Quantity</th>
                        <th scope="col">Unit</th>
                        <th scope="col" class="is-num">Unit price</th>
                        <th scope="col" class="is-num">Subtotal</th>
                        @unless ($itemsLocked)
                            <th scope="col" class="is-actions"><span class="ccc-visually-hidden">Remove</span></th>
                        @endunless
                    </tr>
                </thead>

                <tbody data-po-rows>
                    @if ($itemsLocked)
                        @foreach ($purchase->items as $line)
                            <tr>
                                <td data-label="Item"><strong>{{ $line->item_name }}</strong></td>
                                <td data-label="Quantity">{{ (float) $line->quantity }}</td>
                                <td data-label="Unit">{{ \App\Models\Purchase::unitShort($line->unit) }}</td>
                                <td data-label="Unit price" class="is-num">{{ $line->unit_price !== null ? $money($line->unit_price) : '—' }}</td>
                                <td data-label="Subtotal" class="is-num">{{ $line->subtotal !== null ? $money($line->subtotal) : '—' }}</td>
                            </tr>
                        @endforeach
                    @else
                        @foreach ($rows as $key => $row)
                            @php $view = $rowView($row); @endphp
                            <tr data-po-row
                                @if ($view['line']) data-line-item="{{ $view['line']->inventory_item_id }}"
                                    data-line-price="{{ $view['line']->unit_price }}"
                                    data-line-unit="{{ \App\Models\Purchase::unitShort($view['line']->unit) }}"
                                    data-line-whole="{{ $view['line']->unit === 'pieces' ? 1 : 0 }}" @endif>
                                <td data-label="Item">
                                    @if (! empty($row['id']))
                                        <input type="hidden" name="items[{{ $key }}][id]" value="{{ $row['id'] }}">
                                    @endif
                                    <label for="item-{{ $key }}" class="ccc-visually-hidden">Inventory item</label>
                                    <select id="item-{{ $key }}" name="items[{{ $key }}][inventory_item_id]"
                                            data-po-item
                                            @unless ($view['line'] && ! $view['line']->inventory_item_id) required @endunless
                                            class="ccc-input @error('items.' . $key . '.inventory_item_id') is-invalid @enderror">
                                        @if ($view['line'] && ! $view['line']->inventory_item_id)
                                            <option value="">Not linked · {{ $view['line']->item_name }}</option>
                                        @else
                                            <option value="">Select an item</option>
                                        @endif
                                        @foreach ($inventoryItems as $item)
                                            <option value="{{ $item->id }}" @selected((string) ($row['inventory_item_id'] ?? '') === (string) $item->id)>
                                                {{ $item->item_name }} — {{ $money($item->unit_price) }}/{{ $itemCatalogue[$item->id]['unit'] }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <x-field-error :name="'items.' . $key . '.inventory_item_id'" />
                                </td>
                                <td data-label="Quantity" class="is-qty">
                                    <label for="quantity-{{ $key }}" class="ccc-visually-hidden">Quantity</label>
                                    <input type="number" id="quantity-{{ $key }}" name="items[{{ $key }}][quantity]"
                                           min="{{ $view['whole'] ? 1 : 0.01 }}" step="{{ $view['whole'] ? 1 : 0.01 }}" required
                                           value="{{ $row['quantity'] ?? '' }}"
                                           placeholder="0"
                                           data-po-quantity
                                           class="ccc-input @error('items.' . $key . '.quantity') is-invalid @enderror">
                                    <x-field-error :name="'items.' . $key . '.quantity'" />
                                </td>
                                <td data-label="Unit" data-po-unit>{{ $view['unit'] ?? '—' }}</td>
                                <td data-label="Unit price" class="is-num" data-po-price>
                                    {{ $view['price'] !== null ? $money($view['price']) . ($view['unit'] ? ' / ' . $view['unit'] : '') : '—' }}
                                </td>
                                <td data-label="Subtotal" class="is-num" data-po-subtotal>
                                    {{ $view['subtotal'] !== null ? $money($view['subtotal']) : '—' }}
                                </td>
                                <td class="is-actions">
                                    <button type="button" class="ccc-btn ccc-btn-soft ccc-btn-sm ccc-btn-icon" data-po-remove title="Remove this item">
                                        <x-icon name="trash" />
                                        <span class="ccc-visually-hidden">Remove this item</span>
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    @endif
                </tbody>
            </table>
        </div>

        @unless ($itemsLocked)
            <button type="button" class="ccc-btn ccc-btn-secondary ccc-po-add" data-po-add>
                <x-icon name="plus" /> Add Another Item
            </button>

            {{-- Copied by public/js/purchase-form.js for each new row --}}
            <template data-po-template>
                <tr data-po-row>
                    <td data-label="Item">
                        <label for="item-__KEY__" class="ccc-visually-hidden">Inventory item</label>
                        <select id="item-__KEY__" name="items[__KEY__][inventory_item_id]" data-po-item required class="ccc-input">
                            <option value="">Select an item</option>
                            @foreach ($inventoryItems as $item)
                                <option value="{{ $item->id }}">{{ $item->item_name }} — {{ $money($item->unit_price) }}/{{ $itemCatalogue[$item->id]['unit'] }}</option>
                            @endforeach
                        </select>
                    </td>
                    <td data-label="Quantity" class="is-qty">
                        <label for="quantity-__KEY__" class="ccc-visually-hidden">Quantity</label>
                        <input type="number" id="quantity-__KEY__" name="items[__KEY__][quantity]" min="0.01" step="0.01" required
                               placeholder="0" data-po-quantity class="ccc-input">
                    </td>
                    <td data-label="Unit" data-po-unit>—</td>
                    <td data-label="Unit price" class="is-num" data-po-price>—</td>
                    <td data-label="Subtotal" class="is-num" data-po-subtotal>—</td>
                    <td class="is-actions">
                        <button type="button" class="ccc-btn ccc-btn-soft ccc-btn-sm ccc-btn-icon" data-po-remove title="Remove this item">
                            <x-icon name="trash" />
                            <span class="ccc-visually-hidden">Remove this item</span>
                        </button>
                    </td>
                </tr>
            </template>
        @endunless
    </div>

    {{-- 3. Grand total (read-only) --}}
    <div class="ccc-form-section">
        @php
            $previewTotal = $itemsLocked
                ? $purchase->total_cost
                : \App\Models\PurchaseItem::sumAmounts(collect($rows)->map(fn ($row) => $rowView($row)['subtotal'] ?? 0));
        @endphp
        <div class="ccc-total-box is-grand" aria-live="polite">
            <span>
                <strong class="ccc-total-label">Grand total</strong>
                Sum of the item subtotals · calculated automatically, cannot be edited
            </span>
            <strong data-po-total>{{ $previewTotal !== null ? $money($previewTotal) : '—' }}</strong>
        </div>
    </div>

    {{-- 4. Order details --}}
    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Order details</h2>

        <div class="ccc-field">
            <label for="notes" class="ccc-label">Notes <span class="ccc-optional">(optional)</span></label>
            <textarea id="notes" name="notes" rows="2" maxlength="2000"
                      placeholder="Delivery instructions for the supplier, invoice number, etc."
                      class="ccc-input @error('notes') is-invalid @enderror">{{ old('notes', $purchase->notes) }}</textarea>
            <x-field-error name="notes" />
        </div>
    </div>

    {{-- 5. Submit and cancel --}}
    <div class="ccc-form-actions">
        <button type="submit" class="ccc-btn ccc-btn-primary">
            <x-icon name="check" /> {{ $submitLabel }}
        </button>
        <a href="{{ $purchase->exists ? route('purchases.show', $purchase) : route('purchases.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
    </div>
</form>

@push('scripts')
    <script src="{{ asset('js/purchase-form.js') }}?v={{ filemtime(public_path('js/purchase-form.js')) }}" defer></script>
@endpush
