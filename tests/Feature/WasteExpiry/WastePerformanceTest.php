<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\WasteExpiryRecord;
use App\Services\WasteExpiry\WasteSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 performance scenario QAS-PERF-01 (tactics P1 to P3): TC-19.
class WastePerformanceTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();
    }

    // SQL statements against the waste table while the callback runs
    private function wasteQueries(callable $callback): array
    {
        $queries = [];

        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'waste_expiry_records')) {
                $queries[] = $query;
            }
        });

        $callback();
        DB::getEventDispatcher()->forget(\Illuminate\Database\Events\QueryExecuted::class);

        return $queries;
    }

    // P2: the summary is read from the cache, so a list request needs two
    // statements on the waste table instead of six
    public function test_tc19_a_summary_cache_hit_leaves_two_statements_instead_of_six(): void
    {
        WasteExpiryRecord::factory()->count(12)->spoiled()->create();
        Cache::flush();

        $this->actingAs($this->staff);
        $url = route('waste-expiry.index', ['reason' => 'spoiled']);

        $cold = $this->wasteQueries(fn () => $this->get($url)->assertOk());
        $warm = $this->wasteQueries(fn () => $this->get($url)->assertOk());

        $this->assertCount(6, $cold, 'Cache miss: pagination count, page and four summary counts');
        $this->assertCount(2, $warm, 'Cache hit: pagination count and page only');
        $this->assertLessThanOrEqual(3, count($warm));

        // P1: only the displayed columns are read, and the date is compared
        // without a function around the column
        $page = collect($warm)->first(fn ($query) => str_starts_with($query->sql, 'select `id`'));
        $this->assertNotNull($page, 'The page query selects named columns, not *');
        $this->assertStringNotContainsString('date(', strtolower(implode(' ', array_map(fn ($query) => $query->sql, $cold))));
    }

    // P2: a cached count is never older than the data it describes
    public function test_the_cached_summary_is_cleared_by_every_committed_change(): void
    {
        $summary = fn () => $this->actingAs($this->staff)->get(route('waste-expiry.index'))->viewData('summary')['total'];

        $this->assertSame(0, $summary());

        $this->post(route('waste-expiry.store'), $this->wasteForm());
        $this->assertSame(1, $summary());

        $record = WasteExpiryRecord::sole();
        $this->delete(route('waste-expiry.destroy', $record));
        $this->assertSame(0, $summary());

        $this->patch(route('waste-expiry.restore', $record->id));
        $this->assertSame(1, $summary());

        // The cached values always equal a fresh calculation
        $service = app(WasteSummaryService::class);
        $this->assertSame($service->compute(today()->toDateString()), $service->counts());

        // A write that is rolled back does not disturb the cache
        try {
            DB::transaction(function () {
                WasteExpiryRecord::factory()->create();
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $summary());
    }

    // P3: no request can make the list do unbounded work
    public function test_page_size_search_and_filter_values_are_bounded(): void
    {
        WasteExpiryRecord::factory()->count(60)->create(['item_name' => 'Chicken Wings']);
        $this->actingAs($this->staff);

        // The page size is capped at 50, whatever is asked for
        $this->assertCount(50, $this->get(route('waste-expiry.index', ['per_page' => 100000]))->assertOk()->viewData('records'));
        $this->assertCount(25, $this->get(route('waste-expiry.index', ['per_page' => 25]))->viewData('records'));
        $this->assertCount(10, $this->get(route('waste-expiry.index'))->viewData('records'));

        // A one-letter search and an unknown reason are refused before any search runs
        $queries = $this->wasteQueries(function () {
            $this->get(route('waste-expiry.index', ['search' => 'c']))
                ->assertRedirect(route('waste-expiry.index'))
                ->assertSessionHasErrors(['search' => 'Please type at least 2 characters to search.']);

            $this->get(route('waste-expiry.index', ['reason' => 'stolen']))
                ->assertRedirect(route('waste-expiry.index'))
                ->assertSessionHasErrors(['reason' => 'That waste reason does not exist.']);

            $this->get(route('waste-expiry.index', ['per_page' => 'all']))->assertSessionHasErrors('per_page');
            $this->get(route('waste-expiry.index', ['search' => ['a', 'b']]))->assertSessionHasErrors('search');
        });

        $this->assertCount(0, $queries);
    }

    // P1: the three indexes exist on the live table
    public function test_the_list_and_summary_indexes_exist(): void
    {
        $indexes = collect(Schema::getIndexes('waste_expiry_records'))->pluck('columns', 'name');

        $this->assertSame(['deleted_at', 'record_date'], $indexes['waste_live_record_date_index']);
        $this->assertSame(['deleted_at', 'reason', 'record_date'], $indexes['waste_live_reason_record_date_index']);
        $this->assertSame(['deleted_at', 'expiry_date'], $indexes['waste_live_expiry_date_index']);
    }

    // TC-19: 20,000 records (about three years of history), the closing-time
    // request "reason = spoiled, search = chicken", measured 40 times.
    #[Group('performance')]
    public function test_tc19_the_list_stays_within_its_time_budget_at_twenty_thousand_records(): void
    {
        $this->seedHistory(20000);
        Cache::flush();

        $this->actingAs($this->staff);
        $url = route('waste-expiry.index', ['reason' => 'spoiled', 'search' => 'chicken']);

        // Warm-up (also fills the summary cache)
        for ($i = 0; $i < 5; $i++) {
            $this->get($url)->assertOk();
        }

        $server = [];
        $database = [];

        for ($run = 0; $run < 40; $run++) {
            $databaseTime = 0.0;
            DB::listen(function ($query) use (&$databaseTime) {
                $databaseTime += $query->time;
            });

            $start = microtime(true);
            $response = $this->get($url);
            $server[] = (microtime(true) - $start) * 1000;

            DB::getEventDispatcher()->forget(\Illuminate\Database\Events\QueryExecuted::class);
            $database[] = $databaseTime;

            $response->assertOk();
        }

        $this->assertCount(10, $response->viewData('records'));
        $this->assertSame(20000, $response->viewData('summary')['total']);

        $p95 = fn (array $values) => collect($values)->sort()->values()->get((int) ceil(0.95 * count($values)) - 1);
        $median = fn (array $values) => collect($values)->median();

        fwrite(STDERR, sprintf(
            "\n  TC-19 at 20,000 records, 40 requests (summary cache hit): server-side median %.1f ms, p95 %.1f ms; database median %.1f ms, p95 %.1f ms\n",
            $median($server), $p95($server), $median($database), $p95($database)
        ));

        $this->assertLessThanOrEqual(500, $p95($server), 'Server-side processing p95 of 500 ms or less');
        $this->assertLessThanOrEqual(50, $median($database), 'Database time of 50 ms or less per list request');
    }

    // Fast bulk insert of synthetic history spread over three years
    private function seedHistory(int $rows): void
    {
        $items = ['Fresh Chicken', 'Chicken Wings', 'Chicken Breast', 'Fried Chicken', 'Fresh Milk', 'Lettuce', 'Tomatoes',
            'Burger Buns', 'Cheese Slices', 'French Fries', 'Coca-Cola', 'Orange Juice', 'Mayonnaise', 'Onions',
            'Burger Patties', 'Mineral Water', 'Chili Sauce', 'Coleslaw', 'Mashed Potato', 'Gravy'];
        $reasons = ['expired', 'spoiled', 'damaged', 'other'];
        $now = now()->toDateTimeString();
        mt_srand(42);

        foreach (array_chunk(range(1, $rows), 1000) as $chunk) {
            DB::table('waste_expiry_records')->insert(array_map(function ($n) use ($items, $reasons, $now) {
                $recordDate = today()->subDays(mt_rand(0, 1095));

                return [
                    'item_name' => $items[$n % 20],
                    'quantity' => mt_rand(1, 2000) / 100,
                    'unit' => 'kg',
                    'reason' => $reasons[$n % 4],
                    'expiry_date' => mt_rand(1, 10) <= 7 ? $recordDate->copy()->subDays(mt_rand(0, 5))->toDateString() : null,
                    'record_date' => $recordDate->toDateString(),
                    'description' => 'Synthetic record for the performance test',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }, $chunk));
        }
    }
}
