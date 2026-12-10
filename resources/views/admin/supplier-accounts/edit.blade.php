@extends('layouts.app')

@section('title', 'Edit Supplier Account')

@section('content')
    <x-page-header
        eyebrow="Administration · Admin only"
        :title="'Edit ' . $account->name"
        description="Update the login details or the supplier this account is linked to."
        :back="route('admin.supplier-accounts.index')"
        back-label="Back to supplier accounts" />

    @include('admin.supplier-accounts._form', ['action' => route('admin.supplier-accounts.update', $account)])
@endsection
