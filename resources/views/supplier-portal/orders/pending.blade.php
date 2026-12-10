@extends('layouts.app')

@section('title', 'Pending Orders')

@section('content')
    <x-page-header
        eyebrow="Purchase Management"
        title="Pending Orders"
        description="Purchase orders from Chicago Chicken City that are waiting for you to approve or reject, oldest first.">
        <x-slot:actions>
            <a href="{{ route('supplier.orders.history') }}" class="ccc-btn ccc-btn-secondary">
                <x-icon name="purchase" /> Order History
            </a>
        </x-slot:actions>
    </x-page-header>

    <section class="ccc-card ccc-card-clip" aria-label="Pending purchase orders">
        @if ($orders->isEmpty())
            <x-empty-state icon="check-circle" title="You're all caught up">
                There are no purchase orders waiting for your response.
                <x-slot:action>
                    <a href="{{ route('supplier.orders.history') }}" class="ccc-btn ccc-btn-secondary">
                        <x-icon name="purchase" /> View order history
                    </a>
                </x-slot:action>
            </x-empty-state>
        @else
            @include('supplier-portal.orders._pending-table')

            {{ $orders->links() }}
        @endif
    </section>

    @include('supplier-portal.orders._decision-dialogs')
@endsection
