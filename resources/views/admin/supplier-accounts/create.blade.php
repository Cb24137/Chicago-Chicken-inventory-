@extends('layouts.app')

@section('title', 'Add Supplier Account')

@section('content')
    <x-page-header
        eyebrow="Administration · Admin only"
        title="Add Supplier Account"
        description="Give a supplier their own login to the supplier portal."
        :back="route('admin.supplier-accounts.index')"
        back-label="Back to supplier accounts" />

    @include('admin.supplier-accounts._form', ['action' => route('admin.supplier-accounts.store')])
@endsection
