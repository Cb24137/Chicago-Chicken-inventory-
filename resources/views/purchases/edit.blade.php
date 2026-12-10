@extends('layouts.app')

@section('title', 'Edit ' . $purchase->po_number)

@section('content')
    <x-page-header
        eyebrow="Purchase Management"
        :title="'Edit ' . $purchase->po_number"
        description="Update the order details. Use the buttons on the order page to mark it as ordered, received or cancelled."
        :back="route('purchases.show', $purchase)"
        back-label="Back to order details" />

    @include('purchases._form', [
        'action' => route('purchases.update', $purchase),
        'method' => 'PUT',
        'submitLabel' => 'Save Changes',
    ])
@endsection
