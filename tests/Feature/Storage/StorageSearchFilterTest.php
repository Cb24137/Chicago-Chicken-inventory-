<?php

namespace Tests\Feature\Storage;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\WorksWithStorage;
use Tests\TestCase;

/**
 * Module 3 reliability, scenario 4.1.2 (search and filter) and tactic 3
 * (search parameter validation). The results are compared with the
 * locations in the database, by name, for each filter on its own and
 * combined. Unknown, malformed or hostile parameters are ignored instead of
 * causing an error, and never match more than they should.
 */
class StorageSearchFilterTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithStorage;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);

        $this->location('Walk-in Freezer', ['type' => 'Freezer']);
        $this->location('Ice Cream Freezer', ['type' => 'Freezer', 'is_active' => false]);
        $this->location('Main Chiller', ['type' => 'Refrigerator']);
        $this->location('Drinks Fridge', ['type' => 'Refrigerator', 'is_active' => false]);
        $this->location('Dry Store', ['type' => 'Dry Storage']);
        $this->location('Sauce Shelf', ['type' => 'Dry Storage']);
        $this->location('Spare_Room Full%', ['type' => 'Dry Storage']);
    }

    private function names(array $query): array
    {
        return $this->actingAs($this->staff)->get(route('storage-locations.index', $query))
            ->assertOk()
            ->viewData('locations')->pluck('name')->sort()->values()->all();
    }

    // What the database holds for the same condition, for comparison
    private function expected(callable $where): array
    {
        return $where(DB::table('storage_locations'))->orderBy('name')->pluck('name')->sort()->values()->all();
    }

    public function test_each_storage_type_filter_returns_exactly_the_locations_of_that_type(): void
    {
        foreach (['Freezer', 'Refrigerator', 'Dry Storage'] as $type) {
            $this->assertSame($this->expected(fn ($q) => $q->where('type', $type)), $this->names(['type' => $type]), $type);
        }

        $this->assertSame(['Ice Cream Freezer', 'Walk-in Freezer'], $this->names(['type' => 'Freezer']));
        $this->assertSame(['Drinks Fridge', 'Main Chiller'], $this->names(['type' => 'Refrigerator']));
        $this->assertSame(['Dry Store', 'Sauce Shelf', 'Spare_Room Full%'], $this->names(['type' => 'Dry Storage']));
    }

    public function test_status_filters_return_only_active_or_only_inactive_locations(): void
    {
        $this->assertSame($this->expected(fn ($q) => $q->where('is_active', true)), $this->names(['status' => 'active']));
        $this->assertSame(['Drinks Fridge', 'Ice Cream Freezer'], $this->names(['status' => 'inactive']));
    }

    public function test_search_finds_matching_names_and_shows_a_message_when_nothing_matches(): void
    {
        $this->assertSame(['Ice Cream Freezer', 'Walk-in Freezer'], $this->names(['search' => 'freezer']));
        $this->assertSame(['Main Chiller'], $this->names(['search' => '  chill  ']));

        $response = $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'Basement']))->assertOk();
        $this->assertCount(0, $response->viewData('locations'));
        $response->assertSee('No storage locations match your filters')->assertSee('Clear filters');
    }

    public function test_search_and_filters_combine(): void
    {
        $this->assertSame(['Walk-in Freezer'], $this->names(['search' => 'freezer', 'status' => 'active']));
        $this->assertSame(['Ice Cream Freezer'], $this->names(['search' => 'freezer', 'type' => 'Freezer', 'status' => 'inactive']));
        $this->assertSame([], $this->names(['search' => 'chiller', 'type' => 'Freezer']));
        $this->assertSame(['Sauce Shelf'], $this->names(['search' => 'sauce', 'type' => 'Dry Storage', 'status' => 'active']));

        // The summary cards always count every location, whatever the filters
        $summary = $this->actingAs($this->staff)->get(route('storage-locations.index', ['type' => 'Freezer']))->viewData('summary');
        $this->assertSame([7, 5, 2], [$summary['total'], $summary['active'], $summary['inactive']]);
    }

    public function test_wildcard_characters_in_a_search_are_matched_literally(): void
    {
        // Before: % and _ were passed to LIKE, so "%" matched every location
        $this->assertSame(['Spare_Room Full%'], $this->names(['search' => '%']));
        $this->assertSame(['Spare_Room Full%'], $this->names(['search' => '_']));
        $this->assertSame([], $this->names(['search' => 'Walk_in']));
        $this->assertSame(['Spare_Room Full%'], $this->names(['search' => 'Room Full%']));
        $this->assertSame([], $this->names(['search' => '\\']));
    }

    public function test_unknown_and_malformed_filter_values_are_ignored_without_an_error(): void
    {
        $all = $this->expected(fn ($q) => $q);

        $ignored = [
            ['type' => 'Garage'],
            ['type' => 'freezer'],                // values are exact, not case-insensitive guesses
            ['status' => 'maybe'],
            ['status' => '1'],
            ['stock' => 'bogus', 'capacity' => 'bogus'],
            ['type' => ['Freezer']],              // ?type[]=Freezer
            ['status' => ['active']],
            ['search' => ['freezer']],            // ?search[]=freezer (was a 500 error)
            ['search' => ['a' => ['b' => 'c']]],
            ['page' => 'abc'],
            ['page' => '-3'],
        ];

        foreach ($ignored as $query) {
            $this->assertSame($all, $this->names($query), 'Should be ignored: ' . json_encode($query));
        }

        // Pages past the end are empty, not an error
        $this->assertSame([], $this->names(['page' => 999]));
    }

    public function test_hostile_or_overlong_search_text_is_treated_as_plain_text(): void
    {
        foreach (["' OR '1'='1", "freezer'; DROP TABLE storage_locations; --", '<script>alert(1)</script>', '"', 'Freezer" OR 1=1 --'] as $search) {
            $response = $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => $search]))->assertOk();
            $this->assertCount(0, $response->viewData('locations'), 'Matched something for: ' . $search);
        }

        // Only control characters: trimmed away, so it is an empty search (everything listed)
        $this->assertSame($this->expected(fn ($q) => $q), $this->names(['search' => "\0\t "]));

        // Shown back escaped, never as markup
        $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => '<script>alert(1)</script>']))
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        $this->assertSame(7, DB::table('storage_locations')->count());

        // Very long text is cut to 100 characters instead of being sent whole to the database
        $response = $this->actingAs($this->staff)->get(route('storage-locations.index', ['search' => 'Freezer' . str_repeat('x', 5000)]))->assertOk();
        $this->assertSame(100, mb_strlen($response->viewData('search')));
        $this->assertCount(0, $response->viewData('locations'));
    }

    public function test_the_other_storage_lists_ignore_malformed_parameters_too(): void
    {
        $item = $this->item(['item_name' => 'Chicken Wings']);
        $freezer = \App\Models\StorageLocation::firstWhere('name', 'Walk-in Freezer');
        $this->assign($item, $freezer, '5')->assertSessionHasNoErrors();

        $pages = [
            route('storage.assignments.index') => ['search', 'category'],
            route('storage.transfers.index') => ['search', 'category'],
            route('storage.activity.index') => ['action'],
            route('storage.monitoring.index') => ['location', 'readings'],
        ];

        foreach ($pages as $url => $parameters) {
            foreach ($parameters as $parameter) {
                foreach ([[$parameter => ['x']], [$parameter => '%'], [$parameter => str_repeat('y', 3000)]] as $query) {
                    $this->actingAs($this->staff)->get($url . '?' . http_build_query($query))->assertOk();
                }
            }
        }

        // Searches still work on the assignment list, and % is literal there too
        $this->assertSame(1, $this->actingAs($this->staff)->get(route('storage.assignments.index', ['search' => 'wings']))->viewData('assignments')->count());
        $this->assertSame(0, $this->actingAs($this->staff)->get(route('storage.assignments.index', ['search' => '%']))->viewData('assignments')->count());

        // An unknown activity filter shows the whole history instead of nothing
        $this->assertNull($this->actingAs($this->staff)->get(route('storage.activity.index', ['action' => ['assigned']]))->viewData('action'));
    }

    public function test_forms_reopen_safely_after_malformed_input_is_refused(): void
    {
        $item = $this->item();
        $freezer = \App\Models\StorageLocation::firstWhere('name', 'Walk-in Freezer');
        $chiller = \App\Models\StorageLocation::firstWhere('name', 'Main Chiller');
        $this->assign($item, $freezer, '5')->assertSessionHasNoErrors();
        $assignment = \App\Models\StorageAssignment::sole();

        $forms = [
            [route('storage.assignments.create'), 'post', route('storage.assignments.store'), ['inventory_item_id' => ['1'], 'storage_location_id' => ['1'], 'quantity' => ['5'], 'notes' => ['x'], 'request_token' => ['x']]],
            [route('storage.transfers.create'), 'post', route('storage.transfers.store'), ['inventory_item_id' => ['1'], 'from_location_id' => ['1'], 'to_location_id' => ['1'], 'quantity' => ['5'], 'reason' => ['x'], 'request_token' => ['x']]],
            [route('storage.assignments.edit', $assignment), 'put', route('storage.assignments.update', $assignment), ['quantity' => ['5'], 'reason' => ['x'], 'request_token' => ['x']]],
            [route('storage.temperatures.create', $chiller), 'post', route('storage.temperatures.store', $chiller), ['temperature' => ['4'], 'recorded_at' => ['x'], 'notes' => ['x']]],
            [route('storage-locations.create'), 'post', route('storage-locations.store'), ['name' => ['x'], 'type' => ['Freezer'], 'is_active' => ['1'], 'description' => ['x'], 'capacity' => ['1'], 'capacity_unit' => ['kg'], 'quantity' => ['1'], 'min_temperature' => ['1'], 'max_temperature' => ['2']]],
        ];

        $before = $this->storageSnapshot();

        foreach ($forms as [$page, $method, $action, $data]) {
            $this->actingAs($this->staff)->from($page)->{$method}($action, $data)->assertRedirect($page)->assertSessionHasErrors();

            // The form opens again with the messages (before the fix: 500 error)
            $this->actingAs($this->staff)->get($page)->assertOk();
        }

        $this->assertSame($before, $this->storageSnapshot());
    }
}
