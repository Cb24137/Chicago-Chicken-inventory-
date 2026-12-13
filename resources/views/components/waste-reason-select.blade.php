{{-- Waste reason drop-down used by the create form, the edit form and the
     list filter. The options come from App\Enums\WasteReason, so a new
     reason appears everywhere without touching a view (tactic M2). --}}
@props([
    'selected' => null,
    'placeholder' => 'Select a reason',
    'name' => 'reason',
    'id' => 'reason',
])

<select id="{{ $id }}" name="{{ $name }}" {{ $attributes->class(['ccc-input']) }}>
    <option value="">{{ $placeholder }}</option>
    @foreach (\App\Enums\WasteReason::options() as $value => $label)
        <option value="{{ $value }}" @selected((string) $selected === $value)>{{ $label }}</option>
    @endforeach
</select>
