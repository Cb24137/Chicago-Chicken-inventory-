<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 testability scenario QAS-TST-01 (tactics T1 to T3): TC-20.
class WasteTestabilityTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();
    }

    // TC-20 (T2): the same data gives the same, hand-calculated counts on
    // ten different simulated dates - nothing depends on the real calendar
    public function test_tc20_summary_counts_are_identical_on_ten_simulated_dates(): void
    {
        $dates = [
            '2026-01-01', '2026-02-28', '2026-03-31', '2026-06-15', '2026-08-31',
            '2026-11-15', '2026-12-31', '2027-01-01', '2027-02-28', '2028-02-29',
        ];

        $failures = 0;

        foreach ($dates as $date) {
            $this->travelTo("{$date} 22:15:00");
            WasteExpiryRecord::query()->forceDelete();
            Cache::flush();

            $yesterday = today()->subDay()->toDateString();

            WasteExpiryRecord::factory()->count(3)->spoiled()->expiringOn($yesterday)->create();
            WasteExpiryRecord::factory()->count(2)->damaged()->expiringOn(today()->toDateString())->create();
            WasteExpiryRecord::factory()->count(1)->create(['reason' => 'expired', 'expiry_date' => today()->addDay()->toDateString()]);
            WasteExpiryRecord::factory()->count(1)->create();

            $summary = $this->actingAs($this->staff)->get(route('waste-expiry.index'))->assertOk()->viewData('summary');

            if ($summary !== ['total' => 7, 'expired' => 3, 'spoiled' => 3, 'damaged' => 2]) {
                $failures++;
            }
        }

        $this->assertSame(0, $failures, '0 date-dependent failures across 10 simulated dates');
    }

    // T2: "expired" rolls over at midnight, and the cache follows the date
    public function test_expired_count_changes_exactly_at_midnight(): void
    {
        $this->travelTo('2026-11-15 23:59:30');
        WasteExpiryRecord::factory()->expiringOn('2026-11-15')->create();

        $expired = fn () => $this->actingAs($this->staff)->get(route('waste-expiry.index'))->viewData('summary')['expired'];

        $this->assertSame(0, $expired(), 'An item that expires today is not expired yet');

        $this->travelTo('2026-11-16 00:00:05');
        $this->assertSame(1, $expired(), 'The day after its expiry date it is counted');
    }

    // T1: one line builds an exact record or user; the state can be observed directly
    public function test_factories_build_exact_records_and_users(): void
    {
        $this->travelTo('2026-11-15 09:00:00');

        $spoiled = WasteExpiryRecord::factory()->spoiled()->ownedBy($this->staff)->create();
        $expired = WasteExpiryRecord::factory()->expired()->create();
        $damaged = WasteExpiryRecord::factory()->damaged()->recordedHoursAgo(30)->create();
        $dated = WasteExpiryRecord::factory()->expiringOn('2026-12-24')->create();

        $this->assertSame(['spoiled', $this->staff->id], [$spoiled->reason, $spoiled->created_by]);
        $this->assertSame(['expired', '2026-11-14'], [$expired->reason, $expired->expiry_date->toDateString()]);
        $this->assertSame(['damaged', '2026-11-14 03:00:00'], [$damaged->reason, $damaged->created_at->toDateTimeString()]);
        $this->assertSame('2026-12-24', $dated->expiry_date->toDateString());

        $this->assertSame(
            ['admin', 'staff', 'supplier'],
            [User::factory()->admin()->make()->role, User::factory()->staff()->make()->role, User::factory()->supplier()->make()->role],
        );

        $this->assertDatabaseHas('waste_expiry_records', ['id' => $spoiled->id, 'reason' => 'spoiled', 'created_by' => $this->staff->id]);

        $spoiled->delete();
        $this->assertSoftDeleted($spoiled);
    }

    // T3: tests run in a sandbox - a separate database and in-memory cache and session
    public function test_the_suite_runs_in_a_sandbox(): void
    {
        $this->assertStringEndsWith('_test', (string) config('database.connections.' . config('database.default') . '.database'));
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('array', config('session.driver'));
        $this->assertSame('testing', app()->environment());
        $this->assertSame(0, WasteExpiryRecord::withTrashed()->count(), 'Every test starts from an empty table');
    }
}
