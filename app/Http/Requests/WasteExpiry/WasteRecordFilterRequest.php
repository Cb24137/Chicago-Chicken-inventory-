<?php

namespace App\Http\Requests\WasteExpiry;

use App\Enums\WasteReason;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

// Module 4: the search and filter values of the waste record list.
// P3 "limit event response": unknown filter values and one-letter searches
// are refused, and the page size is capped, so no request can make the
// list do unbounded work.
class WasteRecordFilterRequest extends FormRequest
{
    // A refused filter returns to the unfiltered list with the message
    protected $redirectRoute = 'waste-expiry.index';

    public function authorize()
    {
        return Gate::inspect('viewAny', WasteExpiryRecord::class);
    }

    protected function prepareForValidation(): void
    {
        // An empty search box or "All reasons" means no filter
        $search = $this->query('search');

        $this->merge([
            'search' => is_string($search) ? (trim($search) ?: null) : $search,
            'reason' => $this->query('reason') ?: null,
        ]);
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'min:' . config('waste.search_min_length'), 'max:100'],
            'reason' => ['nullable', Rule::enum(WasteReason::class)],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'search.min' => 'Please type at least :min characters to search.',
            'reason.enum' => 'That waste reason does not exist.',
        ];
    }

    // Records per page: the configured size, or the requested size up to the cap
    public function perPage(): int
    {
        $requested = (int) ($this->validated('per_page') ?? config('waste.per_page'));

        return max(1, min($requested, (int) config('waste.max_per_page')));
    }
}
