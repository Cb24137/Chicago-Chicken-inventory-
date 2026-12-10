@extends('layouts.app')

@section('title', 'My Profile')

@section('content')
    @php
        $contact = $errors->getBag('contact');
        $password = $errors->getBag('password');
    @endphp

    <x-page-header
        eyebrow="Account"
        title="My Profile"
        description="Your company details as recorded by Chicago Chicken City, and your portal login." />

    <div class="ccc-grid-2">
        <div class="ccc-stack">
            <section class="ccc-card" aria-labelledby="company-title">
                <div class="ccc-card-header" style="padding-bottom: 14px;">
                    <div>
                        <h2 id="company-title" class="ccc-card-title"><x-icon name="supplier" /> Company details</h2>
                        <p class="ccc-card-subtitle">Name, email and products are managed by Chicago Chicken City. Contact them to change these.</p>
                    </div>
                </div>

                <dl class="ccc-details">
                    <div class="is-full">
                        <dt>Supplier name</dt>
                        <dd>{{ $supplier->name }}</dd>
                    </div>
                    <div>
                        <dt>Email</dt>
                        <dd>{{ $supplier->email ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt>Phone number</dt>
                        <dd>{{ $supplier->phone ?: '—' }}</dd>
                    </div>
                    <div class="is-full">
                        <dt>Address</dt>
                        <dd class="is-plain">{{ $supplier->address ?: '—' }}</dd>
                    </div>
                    <div class="is-full">
                        <dt>Products supplied</dt>
                        <dd class="is-plain">{{ $supplier->products_supplied ?: '—' }}</dd>
                    </div>
                </dl>
            </section>

            {{-- Suppliers may keep their own phone number and address up to date --}}
            <form method="POST" action="{{ route('supplier.profile.contact') }}" class="ccc-card ccc-form-card" aria-labelledby="contact-title">
                @csrf
                @method('PATCH')

                <div class="ccc-form-section">
                    <h2 id="contact-title" class="ccc-form-section-title">Update contact details</h2>
                    <p class="ccc-form-section-text">Chicago Chicken City staff use these details to reach you about orders and deliveries.</p>

                    <div class="ccc-form-grid">
                        <div class="ccc-field">
                            <label for="phone" class="ccc-label">Phone number <span class="ccc-optional">(optional)</span></label>
                            <input type="tel" id="phone" name="phone" maxlength="30" autocomplete="tel"
                                   value="{{ $contact->any() ? old('phone') : $supplier->phone }}"
                                   class="ccc-input {{ $contact->has('phone') ? 'is-invalid' : '' }}">
                            @if ($contact->has('phone'))
                                <p class="ccc-field-error">{{ $contact->first('phone') }}</p>
                            @endif
                        </div>

                        <div class="ccc-field is-full">
                            <label for="address" class="ccc-label">Address <span class="ccc-optional">(optional)</span></label>
                            <textarea id="address" name="address" rows="3" maxlength="1000" autocomplete="street-address"
                                      class="ccc-input {{ $contact->has('address') ? 'is-invalid' : '' }}">{{ $contact->any() ? old('address') : $supplier->address }}</textarea>
                            @if ($contact->has('address'))
                                <p class="ccc-field-error">{{ $contact->first('address') }}</p>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="ccc-form-actions">
                    <button type="submit" class="ccc-btn ccc-btn-primary">
                        <x-icon name="check" /> Save contact details
                    </button>
                </div>
            </form>
        </div>

        <div class="ccc-stack">
            <section class="ccc-card" aria-labelledby="account-title">
                <div class="ccc-card-header">
                    <h2 id="account-title" class="ccc-card-title"><x-icon name="user" /> Account information</h2>
                </div>

                <dl class="ccc-details" style="margin-top: 12px;">
                    <div class="is-full">
                        <dt>Account holder</dt>
                        <dd>{{ $user->name }}</dd>
                    </div>
                    <div class="is-full">
                        <dt>Login email</dt>
                        <dd>{{ $user->email }}</dd>
                    </div>
                    <div>
                        <dt>Role</dt>
                        <dd><span class="ccc-badge is-brand"><x-icon name="supplier" /> {{ $user->roleLabel() }}</span></dd>
                    </div>
                    <div>
                        <dt>Status</dt>
                        <dd><span class="ccc-badge is-success"><x-icon name="check-circle" /> Active</span></dd>
                    </div>
                    <div>
                        <dt>Member since</dt>
                        <dd>{{ $user->created_at?->format('d M Y') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Orders received</dt>
                        <dd>{{ number_format($stats['total']) }}</dd>
                    </div>
                </dl>
            </section>

            <form method="POST" action="{{ route('supplier.profile.password') }}" class="ccc-card ccc-form-card" aria-labelledby="password-title">
                @csrf
                @method('PUT')

                <div class="ccc-form-section">
                    <h2 id="password-title" class="ccc-form-section-title"><x-icon name="lock" /> Change password</h2>
                    <p class="ccc-form-section-text">Use at least 8 characters.</p>

                    <div class="ccc-field ccc-mb">
                        <label for="current_password" class="ccc-label">Current password <span class="ccc-required">*</span></label>
                        <input type="password" id="current_password" name="current_password" required autocomplete="current-password"
                               class="ccc-input {{ $password->has('current_password') ? 'is-invalid' : '' }}">
                        @if ($password->has('current_password'))
                            <p class="ccc-field-error">{{ $password->first('current_password') }}</p>
                        @endif
                    </div>

                    <div class="ccc-field ccc-mb">
                        <label for="password" class="ccc-label">New password <span class="ccc-required">*</span></label>
                        <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password"
                               class="ccc-input {{ $password->has('password') ? 'is-invalid' : '' }}">
                        @if ($password->has('password'))
                            <p class="ccc-field-error">{{ $password->first('password') }}</p>
                        @endif
                    </div>

                    <div class="ccc-field">
                        <label for="password_confirmation" class="ccc-label">Confirm new password <span class="ccc-required">*</span></label>
                        <input type="password" id="password_confirmation" name="password_confirmation" required minlength="8" autocomplete="new-password"
                               class="ccc-input">
                    </div>
                </div>

                <div class="ccc-form-actions">
                    <button type="submit" class="ccc-btn ccc-btn-primary">
                        <x-icon name="lock" /> Change password
                    </button>
                </div>
            </form>
        </div>
    </div>
@endsection
