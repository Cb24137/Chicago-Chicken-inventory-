@extends('layouts.app')

@section('title', 'Waste & Expiry Management')

@section('content')
    @php
        $isFiltered = request()->filled('search') || request()->filled('reason');
        $undo = session('undo');
        $undoMinutes = (int) config('waste.undo_window_minutes');
    @endphp

    <x-page-header
        title="Waste & Expiry Management"
        description="Track expired, spoiled, damaged and wasted food items.">
        <x-slot:actions>
            @if (auth()->user()->isAdmin())
                <a href="{{ route('admin.waste-audit.index') }}" class="ccc-btn ccc-btn-secondary">
                    <x-icon name="shield" /> Audit Trail
                </a>
            @endif
            <a href="{{ route('waste-expiry.create') }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="plus" /> Record Waste
            </a>
        </x-slot:actions>
    </x-page-header>

    {{-- U1: one-click undo straight after a delete --}}
    @if (is_array($undo) && isset($undo['id'], $undo['label']))
        <div class="ccc-alert is-info" role="status">
            <x-icon name="info" />
            <div class="ccc-alert-content">
                Deleted “{{ $undo['label'] }}” by mistake?
                You can undo this for the next {{ $undoMinutes }} minutes.
                <form method="POST" action="{{ route('waste-expiry.restore', $undo['id']) }}" class="ccc-inline-form">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="ccc-help-action">Undo delete</button>
                </form>
            </div>
        </div>
    @endif

    <div class="ccc-stat-grid is-four ccc-mb">
        @foreach ($summaryCards as $card)
            <x-stat-card :label="$card['label']" :value="number_format($card['value'])" :icon="$card['icon']"
                         :meta="$card['meta']" :title="$card['hint']" />
        @endforeach
    </div>

    <section class="ccc-card ccc-card-clip" aria-label="Waste records">
        <form method="GET" action="{{ route('waste-expiry.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input"
                           placeholder="Search item name..." maxlength="100"
                           value="{{ old('search', request('search')) }}">
                </div>
            </div>

            <div class="ccc-field">
                <label for="reason" class="ccc-label">Reason</label>
                <x-waste-reason-select :selected="request('reason')" placeholder="All reasons" />
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary">
                    <x-icon name="filter" /> Filter
                </button>
                <a href="{{ route('waste-expiry.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
            </div>
        </form>

        @if ($records->isEmpty())
            @if ($isFiltered)
                <x-empty-state icon="search" title="No waste records match your filters">
                    Try a different item name or reason.
                </x-empty-state>
            @else
                <x-empty-state icon="waste" title="No waste records found">
                    Select "Record Waste" to add your first record.
                    <x-slot:action>
                        <a href="{{ route('waste-expiry.create') }}" class="ccc-btn ccc-btn-primary">
                            <x-icon name="plus" /> Record Waste
                        </a>
                    </x-slot:action>
                </x-empty-state>
            @endif
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table">
                    <thead>
                        <tr>
                            <th scope="col">Item Name</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">Reason</th>
                            <th scope="col">Expiry Date</th>
                            <th scope="col">Record Date</th>
                            <th scope="col">Description</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($records as $record)
                            @php
                                // U3: the delete confirmation names the exact record
                                $confirmDelete = implode("\n", [
                                    'Delete this waste record?',
                                    '',
                                    'Item: ' . $record->item_name,
                                    'Quantity: ' . (float) $record->quantity . ' ' . $record->unit,
                                    'Reason: ' . $record->reasonLabel(),
                                    'Record date: ' . $record->record_date->format('d M Y'),
                                    '',
                                    "You can undo this for {$undoMinutes} minutes.",
                                ]);
                            @endphp
                            <tr>
                                <td>
                                    <a href="{{ route('waste-expiry.show', $record) }}" class="ccc-cell-title">{{ $record->item_name }}</a>
                                </td>
                                <td class="is-num">{{ (float) $record->quantity }} {{ $record->unit }}</td>
                                <td>
                                    <span class="ccc-badge {{ $record->reasonTone() }}">{{ $record->reasonLabel() }}</span>
                                </td>
                                <td class="ccc-nowrap">{{ $record->expiry_date ? $record->expiry_date->format('d M Y') : '-' }}</td>
                                <td class="ccc-nowrap">{{ $record->record_date->format('d M Y') }}</td>
                                <td class="ccc-cell-wrap">{{ $record->description ?: '-' }}</td>
                                <td class="is-actions">
                                    <div class="ccc-table-actions">
                                        <a href="{{ route('waste-expiry.show', $record) }}" class="ccc-btn ccc-btn-secondary ccc-btn-sm">
                                            <x-icon name="eye" /> View
                                        </a>
                                        {{-- Edit and Delete are shown only to users the policy allows;
                                             the server checks again on every request (S2) --}}
                                        @can('update', $record)
                                            <a href="{{ route('waste-expiry.edit', $record) }}" class="ccc-btn ccc-btn-soft ccc-btn-sm">
                                                <x-icon name="edit" /> Edit
                                            </a>
                                        @endcan
                                        @can('delete', $record)
                                            <form method="POST"
                                                  action="{{ route('waste-expiry.destroy', $record) }}"
                                                  class="ccc-inline-form"
                                                  data-confirm="{{ $confirmDelete }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="ccc-btn ccc-btn-danger ccc-btn-sm">
                                                    <x-icon name="trash" /> Delete
                                                </button>
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $records->links() }}
        @endif
    </section>

    <p class="ccc-help">
        “Expired items” counts records whose expiry date is before today, whatever their waste reason.
        Staff can edit or delete the records they recorded themselves for {{ (int) config('waste.edit_window_hours') }} hours;
        after that, please ask an administrator.
    </p>
@endsection
