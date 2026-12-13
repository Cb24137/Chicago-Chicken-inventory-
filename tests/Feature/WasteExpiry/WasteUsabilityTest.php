<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\InventoryItem;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 usability scenario QAS-USA-01 (tactics U1 to U3): the parts
// that can be checked automatically. TC-17 (undo) and TC-21 (dashboard
// link). Task time and satisfaction are measured in the peer walkthrough.
class WasteUsabilityTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();
    }

    // TC-21 (U3): the module is one click from the dashboard for staff and administrators
    public function test_tc21_the_dashboard_links_to_the_module(): void
    {
        foreach ([$this->staff, $this->admin] as $user) {
            $this->actingAs($user)->get(route('dashboard'))
                ->assertOk()
                ->assertSee('href="' . route('waste-expiry.index') . '"', false)
                ->assertSee('Waste &amp; Expiry', false);
        }

        // The link opens the module
        $this->actingAs($this->staff)->get(route('waste-expiry.index'))->assertOk()->assertSee('Record Waste');

        // Staff can start a record from the dashboard's quick actions
        $this->get(route('dashboard'))->assertSee('href="' . route('waste-expiry.create') . '"', false);
    }

    // U1: after a delete the list offers a one-click undo that names the record
    public function test_tc17_the_list_offers_undo_right_after_a_delete(): void
    {
        $record = $this->wasteRecordOf($this->staff);

        $this->actingAs($this->staff)
            ->followingRedirects()
            ->delete(route('waste-expiry.destroy', $record))
            ->assertOk()
            ->assertSeeInOrder(['Waste record deleted successfully.', 'Deleted “Chicken Breast - 2 kg” by mistake?', 'next 10 minutes', 'Undo delete'])
            ->assertSee('action="' . route('waste-expiry.restore', $record->id) . '"', false);

        $this->assertSoftDeleted($record);

        // The offer is shown once, not on every later visit
        $this->get(route('waste-expiry.index'))->assertDontSee('Undo delete');

        // One click restores it
        $this->followingRedirects()
            ->patch(route('waste-expiry.restore', $record->id))
            ->assertOk()
            ->assertSee('Restored the waste record “Chicken Breast - 2 kg”.')
            ->assertSee(route('waste-expiry.show', $record), false);
    }

    // U2: the form already knows today's date, suggests inventory items with
    // their units and remembers the unit this user recorded last
    public function test_the_form_reduces_typing(): void
    {
        $this->travelTo('2026-12-01 22:10:00');

        InventoryItem::create([
            'item_name' => 'Chicken Breast', 'category' => 'Food', 'unit' => 'kg',
            'quantity' => 10, 'minimum_stock' => 2, 'unit_price' => 13,
        ]);

        $this->actingAs($this->staff)->get(route('waste-expiry.create'))
            ->assertOk()
            ->assertSee('name="record_date" required', false)
            ->assertSee('value="2026-12-01"', false)
            ->assertSee('max="2026-12-01"', false)
            ->assertSee('<option value="Chicken Breast" data-unit="kg"></option>', false)
            ->assertSee('(optional)')
            ->assertSee('Leave empty if the item has no expiry date')
            ->assertViewHas('wasteExpiryRecord', fn (WasteExpiryRecord $record) => $record->unit === null);

        // Record something in litres: the next form starts with litres
        $this->post(route('waste-expiry.store'), $this->wasteForm(['item_name' => 'Fresh Milk', 'unit' => 'litre']));

        $this->get(route('waste-expiry.create'))
            ->assertViewHas('wasteExpiryRecord', fn (WasteExpiryRecord $record) => $record->unit === 'litre')
            ->assertViewHas('unitSuggested', true);

        // A unit given in the link (expiry watch) wins over the remembered one
        $this->get(route('waste-expiry.create', ['unit' => 'pcs']))
            ->assertViewHas('wasteExpiryRecord', fn (WasteExpiryRecord $record) => $record->unit === 'pcs');

        // A record whose name matches an inventory item is linked to it
        $this->post(route('waste-expiry.store'), $this->wasteForm(['item_name' => '  chicken breast ']));
        $this->assertSame(InventoryItem::sole()->id, WasteExpiryRecord::latest('id')->first()->inventory_item_id);
    }

    // U2 / U3: a mistake is explained next to its field and nothing has to be typed again
    public function test_errors_appear_beside_the_field_and_the_input_is_kept(): void
    {
        $response = $this->actingAs($this->staff)
            ->from(route('waste-expiry.create'))
            ->followingRedirects()
            ->post(route('waste-expiry.store'), $this->wasteForm([
                'item_name' => 'Cheese Slices', 'quantity' => '0', 'reason' => '', 'description' => 'Back of the dairy chiller',
            ]))
            ->assertOk();

        $response
            ->assertSee('<p class="ccc-field-error" id="quantity-error">The quantity field must be greater than 0.</p>', false)
            ->assertSee('<p class="ccc-field-error" id="reason-error">The reason field is required.</p>', false)
            ->assertSee('value="Cheese Slices"', false)
            ->assertSee('Back of the dairy chiller')
            ->assertSee('<option value="kg" selected>Kg</option>', false);

        $this->assertSame(0, WasteExpiryRecord::count());
    }

    // U3: the delete confirmation names the item, quantity, reason and date
    public function test_the_delete_confirmation_describes_the_record(): void
    {
        $this->wasteRecordOf($this->staff, ['quantity' => 2.5, 'record_date' => '2026-12-01']);

        $html = $this->actingAs($this->staff)->get(route('waste-expiry.index'))->assertOk()->getContent();

        preg_match('/data-confirm="([^"]*)"/', $html, $match);

        $this->assertSame(
            "Delete this waste record?\n\nItem: Chicken Breast\nQuantity: 2.5 kg\nReason: Spoiled\nRecord date: 01 Dec 2026\n\nYou can undo this for 10 minutes.",
            html_entity_decode($match[1] ?? ''),
        );
    }

    // U3: the page explains what "Expired items" counts, and never looks broken when empty
    public function test_the_summary_is_explained_and_empty_states_are_clear(): void
    {
        $this->actingAs($this->staff)->get(route('waste-expiry.index'))
            ->assertOk()
            ->assertSee('title="Counts every record whose expiry date is before today, whatever its waste reason.', false)
            ->assertSee('“Expired items” counts records whose expiry date is before today')
            ->assertSee('No waste records found')
            ->assertSee('Select "Record Waste" to add your first record.', false);

        $this->get(route('waste-expiry.index', ['search' => 'nothing here']))
            ->assertSee('No waste records match your filters')
            ->assertSee('value="nothing here"', false);

        // A refused filter comes back with its message and the text that was typed
        $this->followingRedirects()->get(route('waste-expiry.index', ['search' => 'x']))
            ->assertSee('Please type at least 2 characters to search.')
            ->assertSee('value="x"', false);

        // A staff member who may not change a record is told why
        $foreign = $this->wasteRecordOf($this->otherStaff);
        $this->get(route('waste-expiry.show', $foreign))
            ->assertSee('Only an administrator, or the person who recorded this within the last');

        $this->get(route('waste-expiry.edit', $foreign))
            ->assertForbidden()
            ->assertSee('Staff can change only the waste records they recorded themselves, within 24 hours.');
    }
}
