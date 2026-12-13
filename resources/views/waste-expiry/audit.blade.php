@extends('layouts.app')

@section('title', 'Waste Audit Trail')

@section('content')
    @php
        $actionTones = [
            'created' => 'is-success', 'updated' => 'is-neutral', 'deleted' => 'is-warning',
            'restored' => 'is-success', 'denied' => 'is-danger',
        ];
        $fieldLabel = fn (string $field) => ucfirst(str_replace('_', ' ', $field));
    @endphp

    <x-page-header
        eyebrow="Administration · Admin only"
        title="Waste Audit Trail"
        description="Who created, changed, deleted or restored each waste record, every refused attempt, and the deleted records that can still be restored. Entries cannot be edited or removed."
        :back="route('waste-expiry.index')"
        back-label="Back to waste records" />

    {{-- R3: deleted records stay restorable --}}
    <section class="ccc-card ccc-card-clip ccc-mb" aria-labelledby="deleted-records-title">
        <div class="ccc-card-header">
            <h2 id="deleted-records-title" class="ccc-card-title">
                <x-icon name="trash" /> Deleted records
            </h2>
            <span class="ccc-muted">Kept for {{ $restoreDays }} days, then removed for good</span>
        </div>

        @if ($deletedRecords->isEmpty())
            <x-empty-state icon="check-circle" title="No deleted waste records">
                Deleted records appear here and can be restored for {{ $restoreDays }} days.
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table">
                    <thead>
                        <tr>
                            <th scope="col">Item Name</th>
                            <th scope="col" class="is-num">Quantity</th>
                            <th scope="col">Reason</th>
                            <th scope="col">Record Date</th>
                            <th scope="col">Recorded By</th>
                            <th scope="col">Deleted</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($deletedRecords as $record)
                            <tr>
                                <td class="ccc-cell-title">{{ $record->item_name }}</td>
                                <td class="is-num">{{ (float) $record->quantity }} {{ $record->unit }}</td>
                                <td><span class="ccc-badge {{ $record->reasonTone() }}">{{ $record->reasonLabel() }}</span></td>
                                <td class="ccc-nowrap">{{ $record->record_date->format('d M Y') }}</td>
                                <td>{{ $record->creator?->name ?? 'Not recorded' }}</td>
                                <td class="ccc-nowrap">{{ $record->deleted_at->format('d M Y, g:i A') }}</td>
                                <td class="is-actions">
                                    <form method="POST" action="{{ route('waste-expiry.restore', $record->id) }}"
                                          class="ccc-inline-form"
                                          data-confirm="Restore the waste record “{{ $record->summaryLine() }}”?">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" class="ccc-btn ccc-btn-soft ccc-btn-sm">
                                            <x-icon name="refresh" /> Restore
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- S4: insert-only audit trail --}}
    <section class="ccc-card ccc-card-clip" aria-labelledby="audit-entries-title">
        <div class="ccc-card-header">
            <h2 id="audit-entries-title" class="ccc-card-title">
                <x-icon name="shield" /> Audit entries
            </h2>
        </div>

        <form method="GET" action="{{ route('admin.waste-audit.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field">
                <label for="action" class="ccc-label">Action</label>
                <select id="action" name="action" class="ccc-input">
                    <option value="">All actions</option>
                    @foreach (\App\Models\AuditLog::ACTIONS as $value => $label)
                        <option value="{{ $value }}" @selected($action === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary">
                    <x-icon name="filter" /> Filter
                </button>
                <a href="{{ route('admin.waste-audit.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
            </div>
        </form>

        @if ($entries->isEmpty())
            <x-empty-state icon="shield" title="No audit entries yet">
                Every change to a waste record, and every refused attempt, is listed here.
            </x-empty-state>
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table">
                    <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">User</th>
                            <th scope="col">Role</th>
                            <th scope="col">Action</th>
                            <th scope="col">Record</th>
                            <th scope="col">Details</th>
                            <th scope="col">IP Address</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            <tr>
                                <td class="ccc-nowrap">{{ $entry->created_at?->format('d M Y, g:i:s A') }}</td>
                                <td>{{ $entry->user?->name ?? 'Removed account' }}</td>
                                <td>{{ $entry->role ? ucfirst($entry->role) : '-' }}</td>
                                <td>
                                    <span class="ccc-badge {{ $actionTones[$entry->action] ?? 'is-neutral' }}">{{ $entry->actionLabel() }}</span>
                                </td>
                                <td class="ccc-nowrap">{{ $entry->subject_id ? '#' . $entry->subject_id : '-' }}</td>
                                <td class="ccc-cell-wrap">
                                    {{ $entry->description }}
                                    @if ($entry->action === 'updated')
                                        @foreach ($entry->changedFields() as $field)
                                            <br>
                                            <span class="ccc-muted">
                                                {{ $fieldLabel($field) }}:
                                                {{ $entry->before[$field] ?? '(empty)' }} → {{ $entry->after[$field] ?? '(empty)' }}
                                            </span>
                                        @endforeach
                                    @endif
                                </td>
                                <td class="ccc-nowrap">{{ $entry->ip_address ?? '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $entries->links() }}
        @endif
    </section>
@endsection
