@extends('layouts.app')

@section('title', 'Supplier Accounts')

@section('content')
    <x-page-header
        eyebrow="Administration · Admin only"
        title="Supplier Accounts"
        description="Portal logins for suppliers. Each account is linked to one supplier record and only sees that supplier's purchase orders.">
        <x-slot:actions>
            <a href="{{ route('admin.supplier-approvals.index') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="check-circle" /> Supplier Approvals
            </a>
            <a href="{{ route('admin.supplier-accounts.create') }}" class="ccc-btn ccc-btn-primary">
                <x-icon name="plus" /> Add Supplier Account
            </a>
        </x-slot:actions>
    </x-page-header>

    <div class="ccc-stat-grid is-four ccc-mb">
        <x-stat-card label="Supplier accounts" :value="number_format($summary['accounts'])" icon="lock" meta="Portal logins" />
        <x-stat-card label="Active" :value="number_format($summary['active'])" icon="check-circle" tone="success" meta="Can sign in" />
        <x-stat-card label="Disabled" :value="number_format($summary['disabled'])" icon="close" meta="Cannot sign in" />
        <x-stat-card label="Suppliers without an account" :value="number_format($summary['withoutAccount'])" icon="supplier"
                     :tone="$summary['withoutAccount'] > 0 ? 'warning' : null"
                     meta="Their orders wait until an account is linked" />
    </div>

    <section class="ccc-card ccc-card-clip" aria-label="Supplier accounts">
        <form method="GET" action="{{ route('admin.supplier-accounts.index') }}" class="ccc-filters" role="search">
            <div class="ccc-field is-search">
                <label for="search" class="ccc-label">Search</label>
                <div class="ccc-input-icon-wrap">
                    <x-icon name="search" />
                    <input type="search" id="search" name="search" class="ccc-input"
                           value="{{ $search }}"
                           placeholder="Account name, email or supplier">
                </div>
            </div>

            <div class="ccc-filter-actions">
                <button type="submit" class="ccc-btn ccc-btn-primary">
                    <x-icon name="search" /> Search
                </button>
                @if ($search !== '')
                    <a href="{{ route('admin.supplier-accounts.index') }}" class="ccc-btn ccc-btn-secondary">Reset</a>
                @endif
            </div>
        </form>

        @if ($accounts->isEmpty())
            @if ($search !== '')
                <x-empty-state icon="search" title="No supplier accounts match your search">
                    Try a different name, email or supplier.
                </x-empty-state>
            @else
                <x-empty-state icon="lock" title="No supplier accounts yet">
                    Create an account so a supplier can sign in, see the orders placed with them and approve or reject them.
                    <x-slot:action>
                        <a href="{{ route('admin.supplier-accounts.create') }}" class="ccc-btn ccc-btn-primary">
                            <x-icon name="plus" /> Add Supplier Account
                        </a>
                    </x-slot:action>
                </x-empty-state>
            @endif
        @else
            <div class="ccc-table-wrap">
                <table class="ccc-table is-compact">
                    <thead>
                        <tr>
                            <th scope="col">Account</th>
                            <th scope="col">Linked supplier</th>
                            <th scope="col" class="is-num">Awaiting</th>
                            <th scope="col" class="is-num">Approved</th>
                            <th scope="col" class="is-num">Rejected</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="is-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($accounts as $account)
                            <tr>
                                <td>
                                    <span class="ccc-cell-title">{{ $account->name }}</span>
                                    <span class="ccc-cell-sub">{{ $account->email }}</span>
                                </td>
                                <td class="ccc-cell-min">
                                    @if ($account->supplier)
                                        <a href="{{ route('purchases.index', ['supplier_id' => $account->supplier_id]) }}" class="ccc-text-link">
                                            {{ $account->supplier->name }}
                                        </a>
                                        <span class="ccc-cell-sub">Supplier ID {{ $account->supplier_id }}</span>
                                    @else
                                        <span class="ccc-badge is-warning"><x-icon name="alert" /> Not linked</span>
                                    @endif
                                </td>
                                <td class="is-num">
                                    @if ($account->supplier?->awaiting_count)
                                        <a href="{{ route('admin.supplier-approvals.index', ['approval' => 'pending', 'supplier_id' => $account->supplier_id]) }}" class="ccc-text-link">
                                            {{ $account->supplier->awaiting_count }}
                                        </a>
                                    @else
                                        0
                                    @endif
                                </td>
                                <td class="is-num">{{ $account->supplier?->approved_count ?? 0 }}</td>
                                <td class="is-num">{{ $account->supplier?->rejected_count ?? 0 }}</td>
                                <td>
                                    @if ($account->is_active)
                                        <span class="ccc-badge is-success"><x-icon name="check-circle" /> Active</span>
                                    @else
                                        <span class="ccc-badge is-neutral"><x-icon name="lock" /> Disabled</span>
                                    @endif
                                </td>
                                <td class="is-actions">
                                    <div class="ccc-table-actions">
                                        <a href="{{ route('admin.supplier-accounts.edit', $account) }}" class="ccc-btn ccc-btn-soft ccc-btn-sm">
                                            <x-icon name="edit" /> Edit
                                        </a>

                                        <form method="POST"
                                              action="{{ route('admin.supplier-accounts.status', $account) }}"
                                              class="ccc-inline-form"
                                              data-confirm="{{ $account->is_active
                                                  ? 'Disable ' . $account->name . '? They will be signed out and cannot sign in until you enable the account again.'
                                                  : 'Enable ' . $account->name . '? They will be able to sign in again.' }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="active" value="{{ $account->is_active ? 0 : 1 }}">
                                            @if ($account->is_active)
                                                <button type="submit" class="ccc-btn ccc-btn-danger ccc-btn-sm">
                                                    <x-icon name="lock" /> Disable
                                                </button>
                                            @else
                                                <button type="submit" class="ccc-btn ccc-btn-success ccc-btn-sm">
                                                    <x-icon name="check" /> Enable
                                                </button>
                                            @endif
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $accounts->links() }}
        @endif
    </section>
@endsection
