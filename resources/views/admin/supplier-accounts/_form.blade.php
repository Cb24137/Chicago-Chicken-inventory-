{{-- Shared supplier account form (create + edit) --}}
@php
    $isEdit = $account->exists;
    $selected = (string) old('supplier_id', $selectedSupplier);
    $duplicateNames = $suppliers->countBy('name')->filter(fn ($count) => $count > 1);
@endphp

<form method="POST" action="{{ $action }}" class="ccc-card ccc-form-card">
    @csrf
    @if ($isEdit)
        @method('PUT')
    @endif

    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Linked supplier</h2>
        <p class="ccc-form-section-text">
            The account only sees purchase orders placed with this supplier. Each supplier can have one account.
        </p>

        <div class="ccc-form-grid">
            <div class="ccc-field is-full">
                <label for="supplier_id" class="ccc-label">Supplier <span class="ccc-required">*</span></label>
                <select id="supplier_id" name="supplier_id" required
                        class="ccc-input @error('supplier_id') is-invalid @enderror">
                    <option value="">Select a supplier</option>
                    @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}"
                                @selected($selected === (string) $supplier->id)
                                @disabled($supplier->taken)>
                            {{ $supplier->name }}{{ $duplicateNames->has($supplier->name) ? ' (ID ' . $supplier->id . ($supplier->email ? ', ' . $supplier->email : '') . ')' : '' }}{{ $supplier->taken ? ' — already has an account' : '' }}
                        </option>
                    @endforeach
                </select>
                <x-field-error name="supplier_id" />
                @if ($isEdit)
                    <p class="ccc-help is-warning">
                        Changing the linked supplier moves this login to the other supplier's orders. Earlier responses stay recorded against the orders they were made on.
                    </p>
                @endif
            </div>
        </div>
    </div>

    <div class="ccc-form-section">
        <h2 class="ccc-form-section-title">Account details</h2>
        <p class="ccc-form-section-text">The supplier signs in with this email address and password.</p>

        <div class="ccc-form-grid">
            <div class="ccc-field">
                <label for="name" class="ccc-label">Contact name <span class="ccc-required">*</span></label>
                <input id="name" type="text" name="name" required maxlength="255" autocomplete="off"
                       value="{{ old('name', $account->name) }}"
                       placeholder="e.g. Ahmad, Fresh Chicken Supply"
                       class="ccc-input @error('name') is-invalid @enderror">
                <x-field-error name="name" />
            </div>

            <div class="ccc-field">
                <label for="email" class="ccc-label">Login email <span class="ccc-required">*</span></label>
                <input id="email" type="email" name="email" required maxlength="255" autocomplete="off"
                       value="{{ old('email', $account->email) }}"
                       placeholder="supplier@example.com"
                       class="ccc-input @error('email') is-invalid @enderror">
                <x-field-error name="email" />
            </div>

            <div class="ccc-field">
                <label for="password" class="ccc-label">
                    {{ $isEdit ? 'New password' : 'Password' }}
                    @if ($isEdit)
                        <span class="ccc-optional">(leave blank to keep the current one)</span>
                    @else
                        <span class="ccc-required">*</span>
                    @endif
                </label>
                <input id="password" type="password" name="password" minlength="8" autocomplete="new-password"
                       @unless ($isEdit) required @endunless
                       placeholder="Minimum 8 characters"
                       class="ccc-input @error('password') is-invalid @enderror">
                <x-field-error name="password" />
            </div>

            <div class="ccc-field">
                <label for="password_confirmation" class="ccc-label">
                    Confirm password @unless ($isEdit) <span class="ccc-required">*</span> @endunless
                </label>
                <input id="password_confirmation" type="password" name="password_confirmation" minlength="8"
                       autocomplete="new-password"
                       @unless ($isEdit) required @endunless
                       placeholder="Confirm password"
                       class="ccc-input">
            </div>

            <div class="ccc-field is-full">
                <p class="ccc-help">
                    Share the password with the supplier privately. They can change it any time under <strong>My Profile</strong>.
                </p>
            </div>
        </div>
    </div>

    <div class="ccc-form-actions">
        <button type="submit" class="ccc-btn ccc-btn-primary">
            <x-icon name="check" /> {{ $isEdit ? 'Save Changes' : 'Create Supplier Account' }}
        </button>
        <a href="{{ route('admin.supplier-accounts.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
    </div>
</form>
