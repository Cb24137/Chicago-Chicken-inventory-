<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 functional correctness (SQAP QAS-01 and QAS-04):
// TC-01, TC-05 to TC-10, TC-13 and TC-14 of the Software Quality Assurance Plan.
class WasteRecordFunctionalTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();
    }

    // TC-01 and TC-13: one matching record is saved; the expiry date may be blank
    public function test_tc01_a_valid_record_is_saved_once_with_the_submitted_values(): void
    {
        $this->actingAs($this->staff)
            ->post(route('waste-expiry.store'), $this->wasteForm())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('waste-expiry.index'))
            ->assertSessionHas('success', 'Waste record created successfully.');

        $record = WasteExpiryRecord::sole();

        $this->assertSame(
            ['Chicken Breast', '2.00', 'kg', 'spoiled', null, today()->toDateString(), 'Left out of the chiller', $this->staff->id],
            [$record->item_name, $record->quantity, $record->unit, $record->reason, $record->expiry_date,
                $record->record_date->toDateString(), $record->description, $record->created_by],
        );
    }

    // TC-05: the details page shows the stored values
    public function test_tc05_the_details_page_shows_the_stored_values(): void
    {
        $record = $this->wasteRecordOf($this->staff, [
            'expiry_date' => '2026-11-30', 'record_date' => '2026-12-01', 'description' => 'Found during stock rotation',
        ]);

        $this->actingAs($this->staff)->get(route('waste-expiry.show', $record))
            ->assertOk()
            ->assertSeeInOrder(['Chicken Breast', '2.00 kg', 'Spoiled', '30 Nov 2026', '01 Dec 2026', 'Sam Staff', 'Found during stock rotation']);
    }

    // TC-06: changes are saved and the summary follows
    public function test_tc06_an_update_is_saved_and_the_summary_follows(): void
    {
        $record = $this->wasteRecordOf($this->staff);

        $this->actingAs($this->staff)->get(route('waste-expiry.index'))
            ->assertViewHas('summary', ['total' => 1, 'expired' => 0, 'spoiled' => 1, 'damaged' => 0]);

        $this->put(route('waste-expiry.update', $record), $this->wasteForm(['quantity' => '3.5', 'reason' => 'damaged']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('waste-expiry.index'))
            ->assertSessionHas('success', 'Waste record updated successfully.');

        $this->assertSame(['3.50', 'damaged', 1], [$record->fresh()->quantity, $record->fresh()->reason, WasteExpiryRecord::count()]);

        $this->get(route('waste-expiry.index'))
            ->assertViewHas('summary', ['total' => 1, 'expired' => 0, 'spoiled' => 0, 'damaged' => 1]);
    }

    // TC-07: only the selected record is removed and the counts follow
    public function test_tc07_only_the_selected_record_is_deleted(): void
    {
        $keep = $this->wasteRecordOf($this->staff, ['item_name' => 'Lettuce']);
        $delete = $this->wasteRecordOf($this->staff, ['item_name' => 'Fresh Milk']);

        $this->actingAs($this->staff)->delete(route('waste-expiry.destroy', $delete))
            ->assertRedirect(route('waste-expiry.index'))
            ->assertSessionHas('success', 'Waste record deleted successfully.');

        $this->assertSoftDeleted($delete);
        $this->assertNotSoftDeleted($keep);

        $this->get(route('waste-expiry.index'))
            ->assertViewHas('records', fn ($records) => $records->pluck('item_name')->all() === ['Lettuce'])
            ->assertViewHas('summary', fn (array $summary) => $summary['total'] === 1);
    }

    // TC-08: search by item name, including the "nothing found" state
    public function test_tc08_search_finds_matching_item_names_only(): void
    {
        $this->wasteRecordOf($this->staff, ['item_name' => 'Chicken Wings']);
        $this->wasteRecordOf($this->staff, ['item_name' => 'Fried chicken']);
        $this->wasteRecordOf($this->staff, ['item_name' => 'Lettuce']);

        $this->actingAs($this->staff)->get(route('waste-expiry.index', ['search' => ' CHICKEN ']))
            ->assertOk()
            ->assertViewHas('records', fn ($records) => $records->pluck('item_name')->sort()->values()->all() === ['Chicken Wings', 'Fried chicken']);

        $this->get(route('waste-expiry.index', ['search' => 'pizza']))
            ->assertOk()
            ->assertSee('No waste records match your filters')
            ->assertViewHas('records', fn ($records) => $records->isEmpty());

        // "%" and "_" are searched as text, not as wildcards
        $this->get(route('waste-expiry.index', ['search' => '%%']))
            ->assertViewHas('records', fn ($records) => $records->isEmpty());
    }

    // TC-09: each reason filter shows only its own records
    public function test_tc09_the_reason_filter_shows_only_matching_records(): void
    {
        foreach (['expired', 'spoiled', 'damaged', 'other'] as $reason) {
            $this->wasteRecordOf($this->staff, ['item_name' => "Item {$reason}", 'reason' => $reason]);
        }

        foreach (['expired', 'spoiled', 'damaged', 'other'] as $reason) {
            $this->actingAs($this->staff)->get(route('waste-expiry.index', ['reason' => $reason]))
                ->assertOk()
                ->assertViewHas('records', fn ($records) => $records->pluck('item_name')->all() === ["Item {$reason}"]);
        }

        // Search and reason can be combined
        $this->get(route('waste-expiry.index', ['search' => 'Item', 'reason' => 'damaged']))
            ->assertViewHas('records', fn ($records) => $records->pluck('reason')->all() === ['damaged']);
    }

    // TC-10 (SQAP QAS-04): all four displayed values match values calculated by hand
    public function test_tc10_the_four_summary_values_match_a_controlled_dataset(): void
    {
        $this->travelTo('2026-11-15 10:00:00');

        // Expected: total 7; expired by date 3 (14 Nov, 14 Nov, 1 Oct); spoiled 2; damaged 1
        WasteExpiryRecord::factory()->spoiled()->expiringOn('2026-11-14')->create();
        WasteExpiryRecord::factory()->spoiled()->create();
        WasteExpiryRecord::factory()->damaged()->expiringOn('2026-11-14')->create();
        WasteExpiryRecord::factory()->create(['reason' => 'expired', 'expiry_date' => '2026-10-01']);
        // Reason "expired" but the date is today or later: not counted as expired by date
        WasteExpiryRecord::factory()->create(['reason' => 'expired', 'expiry_date' => '2026-11-15']);
        WasteExpiryRecord::factory()->create(['reason' => 'expired', 'expiry_date' => '2026-11-20']);
        WasteExpiryRecord::factory()->create(['reason' => 'other']);
        // A deleted record is in no count
        WasteExpiryRecord::factory()->spoiled()->expiringOn('2026-11-01')->create()->delete();

        $response = $this->actingAs($this->staff)->get(route('waste-expiry.index'))->assertOk();

        $this->assertSame(['total' => 7, 'expired' => 3, 'spoiled' => 2, 'damaged' => 1], $response->viewData('summary'));

        $this->assertSame(
            ['Total records' => 7, 'Expired items' => 3, 'Spoiled records' => 2, 'Damaged records' => 1],
            collect($response->viewData('summaryCards'))->pluck('value', 'label')->all(),
        );

        // An empty dataset gives four zeros
        WasteExpiryRecord::all()->each->delete();

        $this->assertSame(
            ['total' => 0, 'expired' => 0, 'spoiled' => 0, 'damaged' => 0],
            $this->get(route('waste-expiry.index'))->viewData('summary'),
        );
    }

    // TC-14: more than ten records are split into pages without gaps or repeats
    public function test_tc14_pagination_shows_every_record_exactly_once(): void
    {
        // Same record date on purpose: the order must still be stable
        $ids = WasteExpiryRecord::factory()->count(23)->create()->pluck('id')->sort()->values()->all();

        $seen = [];

        foreach ([1, 2, 3] as $page) {
            $records = $this->actingAs($this->staff)
                ->get(route('waste-expiry.index', ['page' => $page]))
                ->assertOk()
                ->viewData('records');

            $this->assertCount($page === 3 ? 3 : 10, $records);
            $seen = array_merge($seen, $records->pluck('id')->all());
        }

        sort($seen);

        $this->assertSame($ids, $seen);
        $this->assertSame(23, $records->total());

        // The filter stays in the page links
        $this->get(route('waste-expiry.index', ['reason' => 'other']))
            ->assertSee('reason=other&amp;page=2', false);
    }
}
