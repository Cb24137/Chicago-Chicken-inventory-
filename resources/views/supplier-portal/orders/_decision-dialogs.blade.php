{{-- Approve and reject confirmation dialogs (public/js/supplier-orders.js).
     Buttons with data-decision="approve|reject" fill in the order and open them.
     $order (optional) presets the forms for one order, with $version, the
     version of the order the page shows (C6); $openReject re-opens the reject
     dialog after a validation error, still with the version first sent. --}}
@php
    $presetOrder = $order ?? null;
    $openReject = $openReject ?? false;
    $presetVersion = $presetOrder ? ($version ?? '') : '';
    $rejectVersion = $openReject && is_string(old('version')) ? old('version') : $presetVersion;
@endphp

<dialog class="ccc-dialog" id="approve-dialog" aria-labelledby="approve-dialog-title" data-decision-dialog="approve">
    <form method="POST"
          action="{{ $presetOrder ? route('supplier.orders.approve', $presetOrder) : '' }}"
          class="ccc-dialog-form"
          data-decision-form>
        @csrf
        @method('PATCH')
        <input type="hidden" name="version" value="{{ $presetVersion }}">

        <div class="ccc-dialog-head">
            <span class="ccc-dialog-icon is-success"><x-icon name="check-circle" /></span>
            <div>
                <h2 id="approve-dialog-title" class="ccc-dialog-title">
                    Approve <span data-order-number>{{ $presetOrder?->po_number }}</span>?
                </h2>
                <p class="ccc-dialog-summary" data-order-summary>
                    @if ($presetOrder)
                        {{ $presetOrder->summaryText() }}
                    @endif
                </p>
            </div>
        </div>

        <p class="ccc-dialog-text">
            You confirm that you can supply every item in this order in the listed quantities.
            Chicago Chicken City will be notified straight away. A decision cannot be changed afterwards.
        </p>

        <div class="ccc-dialog-actions">
            <button type="button" class="ccc-btn ccc-btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="ccc-btn ccc-btn-success" data-submit-label="Approving…">
                <x-icon name="check" /> <span>Yes, approve order</span>
            </button>
        </div>
    </form>
</dialog>

<dialog class="ccc-dialog" id="reject-dialog" aria-labelledby="reject-dialog-title" data-decision-dialog="reject"
        @if ($openReject) data-open-on-load @endif>
    <form method="POST"
          action="{{ $presetOrder ? route('supplier.orders.reject', $presetOrder) : '' }}"
          class="ccc-dialog-form"
          data-decision-form>
        @csrf
        @method('PATCH')
        <input type="hidden" name="version" value="{{ $rejectVersion }}">

        <div class="ccc-dialog-head">
            <span class="ccc-dialog-icon is-danger"><x-icon name="close" /></span>
            <div>
                <h2 id="reject-dialog-title" class="ccc-dialog-title">
                    Reject <span data-order-number>{{ $presetOrder?->po_number }}</span>?
                </h2>
                <p class="ccc-dialog-summary" data-order-summary>
                    @if ($presetOrder)
                        {{ $presetOrder->summaryText() }}
                    @endif
                </p>
            </div>
        </div>

        <div class="ccc-field">
            <label for="rejection_reason" class="ccc-label">Reason for rejecting <span class="ccc-required">*</span></label>
            <textarea id="rejection_reason" name="rejection_reason" rows="4" required minlength="5" maxlength="1000"
                      placeholder="e.g. Out of stock until next week, or the price has changed to RM 9.20 per kg"
                      aria-describedby="rejection_reason-help @error('rejection_reason') rejection_reason-error @enderror"
                      class="ccc-input @error('rejection_reason') is-invalid @enderror">{{ $openReject ? old('rejection_reason') : '' }}</textarea>
            <x-field-error name="rejection_reason" />
            <p class="ccc-help" id="rejection_reason-help">Chicago Chicken City staff will see this reason. A decision cannot be changed afterwards.</p>
        </div>

        <div class="ccc-dialog-actions">
            <button type="button" class="ccc-btn ccc-btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="ccc-btn ccc-btn-danger" data-submit-label="Rejecting…">
                <x-icon name="close" /> <span>Reject order</span>
            </button>
        </div>
    </form>
</dialog>

@push('scripts')
    <script src="{{ asset('js/supplier-orders.js') }}?v={{ filemtime(public_path('js/supplier-orders.js')) }}" defer></script>
@endpush
