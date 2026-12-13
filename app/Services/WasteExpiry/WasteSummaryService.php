<?php

namespace App\Services\WasteExpiry;

use App\Enums\WasteReason;
use App\Models\WasteExpiryRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Module 4: the summary counts above the waste record list.
//
//   M1 - the counting rules live here, not in the controller
//   P2 - the counts are cached and thrown away after every committed write
//   T2 - "today" comes from today(), which tests can freeze
class WasteSummaryService
{
    // ['total' => n, 'expired' => n] plus one count for every reason that has a summary card
    public function counts(): array
    {
        $today = today()->toDateString();

        return Cache::remember(
            $this->cacheKey($today),
            now()->addMinutes((int) config('waste.summary_ttl')),
            fn () => $this->compute($today)
        );
    }

    // Always asks the database (used to check the cached counts in tests)
    public function compute(string $today): array
    {
        $counts = [
            'total' => WasteExpiryRecord::count(),
            // By expiry date, whatever the waste reason
            'expired' => WasteExpiryRecord::expiredBefore($today)->count(),
        ];

        foreach (WasteReason::summarised() as $reason) {
            $counts[$reason->value] = WasteExpiryRecord::where('reason', $reason->value)->count();
        }

        return $counts;
    }

    // The summary cards, in display order
    public function cards(): array
    {
        $counts = $this->counts();

        $cards = [
            [
                'key' => 'total', 'label' => 'Total records', 'icon' => 'waste',
                'meta' => 'All waste and expiry records', 'hint' => null,
            ],
            [
                'key' => 'expired', 'label' => 'Expired items', 'icon' => 'calendar',
                'meta' => 'Expiry date has passed',
                'hint' => 'Counts every record whose expiry date is before today, whatever its waste reason. '
                    . 'It is not the same as filtering by the "Expired" reason.',
            ],
        ];

        foreach (WasteReason::summarised() as $reason) {
            $cards[] = [
                'key' => $reason->value, 'label' => $reason->summaryLabel(), 'icon' => $reason->summaryIcon(),
                'meta' => 'Recorded as ' . strtolower($reason->label()), 'hint' => null,
            ];
        }

        return array_map(fn (array $card) => $card + ['value' => $counts[$card['key']] ?? 0], $cards);
    }

    public function forget(): void
    {
        Cache::forget($this->cacheKey(today()->toDateString()));
    }

    // Forget once the surrounding transaction has committed (straight away
    // when there is none), so a rolled-back write never clears the cache
    // and no request can re-cache counts from before the commit.
    public function forgetAfterCommit(): void
    {
        DB::afterCommit(fn () => $this->forget());
    }

    // The date is part of the key, so "expired" rolls over at midnight
    private function cacheKey(string $date): string
    {
        return "waste.summary.{$date}";
    }
}
