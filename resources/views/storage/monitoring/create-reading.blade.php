@extends('layouts.app')

@section('title', 'Record Temperature')

@section('content')
    @php
        $range = config('storage.temperature_range');
        $latest = $location->latestTemperatureReading;
    @endphp

    <x-page-header
        eyebrow="Storage Monitoring"
        title="Record Temperature"
        :description="'Enter the temperature shown on the thermometer of ' . $location->name . '.'"
        :back="$returnTo === 'location' ? route('storage-locations.show', $location) : route('storage.monitoring.index')"
        :back-label="$returnTo === 'location' ? 'Back to ' . $location->name : 'Back to monitoring'" />

    @include('storage._styles')

    <form method="POST" action="{{ route('storage.temperatures.store', $location) }}" class="ccc-card ccc-form-card">
        @csrf
        <input type="hidden" name="return" value="{{ $returnTo }}">

        <dl class="ccc-storage-figures">
            <div>
                <dt>Location</dt>
                <dd style="font-size: 15px;">{{ $location->name }} <span class="ccc-cell-sub">{{ $location->type }}</span></dd>
            </div>
            <div>
                <dt>Safe range</dt>
                <dd style="font-size: 15px;">{{ $location->temperatureLimitsLabel() }}</dd>
            </div>
            <div>
                <dt>Last reading</dt>
                <dd style="font-size: 15px;">
                    {{ $latest ? $latest->temperatureLabel() : '—' }}
                    @if ($latest)
                        <span class="ccc-cell-sub">{{ $latest->recorded_at->format('d M Y, g:i A') }}</span>
                    @endif
                </dd>
            </div>
        </dl>

        <div class="ccc-form-section">
            <h2 class="ccc-form-section-title">Manual reading</h2>
            <p class="ccc-form-section-text">
                This is a manual record. The system is not connected to thermometers or sensors.
                @unless ($location->hasTemperatureLimits())
                    No safe range is set for this location yet, so the reading cannot be checked. Add limits on the Edit Location page.
                @endunless
            </p>

            <div class="ccc-form-grid">
                <div class="ccc-field">
                    <label for="temperature" class="ccc-label">Temperature <span class="ccc-required">*</span></label>
                    <div class="ccc-input-group is-suffix">
                        <input type="number" id="temperature" name="temperature" step="0.1" min="{{ $range['min'] }}" max="{{ $range['max'] }}" required
                               value="{{ \App\Support\OldInput::get('temperature') }}"
                               placeholder="e.g. -18"
                               class="ccc-input @error('temperature') is-invalid @enderror">
                        <span class="ccc-input-addon">°C</span>
                    </div>
                    <x-field-error name="temperature" />
                </div>

                <div class="ccc-field">
                    <label for="recorded_at" class="ccc-label">Reading date and time <span class="ccc-required">*</span></label>
                    <input type="datetime-local" id="recorded_at" name="recorded_at" required
                           max="{{ now()->format('Y-m-d\TH:i') }}"
                           value="{{ \App\Support\OldInput::get('recorded_at', now()->format('Y-m-d\TH:i')) }}"
                           class="ccc-input @error('recorded_at') is-invalid @enderror">
                    <x-field-error name="recorded_at" />
                </div>

                <div class="ccc-field is-full">
                    <label for="notes" class="ccc-label">Notes <span class="ccc-optional">(optional)</span></label>
                    <textarea id="notes" name="notes" rows="2" maxlength="500"
                              placeholder="e.g. Door left open during delivery"
                              class="ccc-input @error('notes') is-invalid @enderror">{{ \App\Support\OldInput::get('notes') }}</textarea>
                    <x-field-error name="notes" />
                </div>
            </div>
        </div>

        <div class="ccc-form-actions">
            <button type="submit" class="ccc-btn ccc-btn-primary" data-submit-once>
                <x-icon name="check" /> Record Temperature
            </button>
            <a href="{{ $returnTo === 'location' ? route('storage-locations.show', $location) : route('storage.monitoring.index') }}" class="ccc-btn ccc-btn-secondary">Cancel</a>
        </div>
    </form>
@endsection

@push('scripts')
    <script src="{{ asset('js/storage-forms.js') }}?v={{ filemtime(public_path('js/storage-forms.js')) }}" defer></script>
@endpush
