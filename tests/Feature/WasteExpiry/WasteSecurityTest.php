<?php

namespace Tests\Feature\WasteExpiry;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\WorksWithWasteRecords;
use Tests\TestCase;

// Module 4 security scenario QAS-SEC-01 (tactics S1 to S4):
// TC-11 guest access, TC-15 unauthorised requests, TC-16 audit trail.
class WasteSecurityTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithWasteRecords;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWasteUsers();
    }

    // TC-15: the 16 defined unauthorised requests are all refused, and not
    // one waste record is created, changed or deleted.
    public function test_tc15_all_sixteen_unauthorised_requests_are_refused_and_change_nothing(): void
    {
        $record = $this->wasteRecordOf($this->otherStaff, ['item_name' => 'Fresh Milk']);
        $deleted = $this->wasteRecordOf($this->otherStaff, ['item_name' => 'Lettuce']);
        $deleted->delete();
        $old = WasteExpiryRecord::factory()->ownedBy($this->staff)->recordedHoursAgo(25)->create(['item_name' => 'Old record']);

        $before = [$this->stored($record), $this->stored($deleted), $this->stored($old)];
        $form = $this->wasteForm(['item_name' => 'Tampered']);

        // [who, method, url, data, expected outcome]
        $requests = [
            // 1-4: a supplier account, with a valid session, on the four changing actions
            'supplier creates' => [$this->supplier, 'post', route('waste-expiry.store'), $form, 403],
            'supplier updates' => [$this->supplier, 'put', route('waste-expiry.update', $record), $form, 403],
            'supplier deletes' => [$this->supplier, 'delete', route('waste-expiry.destroy', $record), [], 403],
            'supplier restores' => [$this->supplier, 'patch', route('waste-expiry.restore', $deleted->id), [], 403],
            // 5-8: a staff member on a record that someone else recorded
            'non-owner opens edit' => [$this->staff, 'get', route('waste-expiry.edit', $record), [], 403],
            'non-owner updates' => [$this->staff, 'put', route('waste-expiry.update', $record), $form, 403],
            'non-owner deletes' => [$this->staff, 'delete', route('waste-expiry.destroy', $record), [], 403],
            'non-owner restores' => [$this->staff, 'patch', route('waste-expiry.restore', $deleted->id), [], 403],
            // 9-15: a visitor who is not signed in, on all seven resource routes
            'guest list' => [null, 'get', route('waste-expiry.index'), [], 'login'],
            'guest create form' => [null, 'get', route('waste-expiry.create'), [], 'login'],
            'guest creates' => [null, 'post', route('waste-expiry.store'), $form, 'login'],
            'guest details' => [null, 'get', route('waste-expiry.show', $record), [], 'login'],
            'guest edit form' => [null, 'get', route('waste-expiry.edit', $record), [], 'login'],
            'guest updates' => [null, 'put', route('waste-expiry.update', $record), $form, 'login'],
            'guest deletes' => [null, 'delete', route('waste-expiry.destroy', $record), [], 'login'],
            // 16: the owner, after the 24-hour edit window has closed
            'owner deletes after 24 hours' => [$this->staff, 'delete', route('waste-expiry.destroy', $old), [], 403],
        ];

        $this->assertCount(16, $requests);
        $refused = 0;

        foreach ($requests as $label => [$user, $method, $url, $data, $expected]) {
            $this->refreshApplicationState();
            $response = $user ? $this->actingAs($user)->{$method}($url, $data) : $this->{$method}($url, $data);

            $expected === 'login'
                ? $response->assertRedirect(route('login'))
                : $response->assertStatus($expected);

            $refused++;
        }

        $this->assertSame(16, $refused, '16 of 16 unauthorised requests refused (100%)');

        // 0 records created, changed or deleted
        $this->assertSame(3, WasteExpiryRecord::withTrashed()->count());
        $this->assertSame($before, [$this->stored($record), $this->stored($deleted), $this->stored($old)]);
        $this->assertSame(0, WasteExpiryRecord::where('item_name', 'Tampered')->count());
    }

    // Signs the previous user out, so a guest request really is a guest
    private function refreshApplicationState(): void
    {
        auth()->forgetGuards();
        $this->app['session']->flush();
    }

    // S2: the ownership and time rules of the policy, action by action
    public function test_staff_can_change_only_their_own_recent_records_and_admins_can_change_all(): void
    {
        $own = $this->wasteRecordOf($this->staff);
        $foreign = $this->wasteRecordOf($this->otherStaff);
        $legacy = WasteExpiryRecord::factory()->create(['created_by' => null]);

        $this->assertTrue($this->staff->can('update', $own));
        $this->assertTrue($this->staff->can('delete', $own));
        $this->assertFalse($this->staff->can('update', $foreign));
        $this->assertFalse($this->staff->can('update', $legacy), 'Records without an owner are for administrators');
        $this->assertTrue($this->staff->can('view', $foreign));
        $this->assertTrue($this->staff->can('create', WasteExpiryRecord::class));

        foreach ([$own, $foreign, $legacy] as $record) {
            $this->assertTrue($this->admin->can('update', $record));
            $this->assertTrue($this->admin->can('delete', $record));
        }

        foreach (['viewAny', 'create'] as $ability) {
            $this->assertFalse($this->supplier->can($ability, WasteExpiryRecord::class));
        }

        foreach (['view', 'update', 'delete', 'restore'] as $ability) {
            $this->assertFalse($this->supplier->can($ability, $own));
        }

        // The window is exact: allowed at 23 h 59 min, refused at 24 h 1 min
        $this->travel(23 * 60 + 59)->minutes();
        $this->assertTrue($this->staff->can('update', $own->fresh()));

        $this->travel(2)->minutes();
        $this->assertFalse($this->staff->can('update', $own->fresh()));
        $this->assertTrue($this->admin->can('update', $own->fresh()));

        // A disabled staff account is refused even on its own record
        $this->travelBack();
        $this->staff->forceFill(['is_active' => false]);
        $this->assertFalse($this->staff->can('update', $this->wasteRecordOf($this->staff)));
    }

    // S2: the page offers Edit and Delete only where the policy allows them
    public function test_edit_and_delete_buttons_follow_the_policy(): void
    {
        $own = $this->wasteRecordOf($this->staff, ['item_name' => 'Own item']);
        $foreign = $this->wasteRecordOf($this->otherStaff, ['item_name' => 'Foreign item']);

        $this->actingAs($this->staff)->get(route('waste-expiry.index'))
            ->assertSee(route('waste-expiry.edit', $own), false)
            ->assertDontSee(route('waste-expiry.edit', $foreign), false)
            ->assertSee(route('waste-expiry.show', $foreign), false);

        $this->get(route('waste-expiry.show', $foreign))->assertOk()->assertDontSee(route('waste-expiry.edit', $foreign), false);

        $this->actingAs($this->admin)->get(route('waste-expiry.index'))
            ->assertSee(route('waste-expiry.edit', $own), false)
            ->assertSee(route('waste-expiry.edit', $foreign), false);
    }

    // S3: values that an authorised user tampers with never reach the database
    public function test_tampered_values_from_an_authorised_user_are_rejected(): void
    {
        $tampered = [
            'unit' => ['barrel', 'KG', '<script>'],
            'reason' => ['stolen', 'Spoiled', ''],
            'quantity' => ['0', '-1', '2.555', '100000', '1e3x'],
            'record_date' => [today()->addDay()->toDateString(), 'tomorrow-ish'],
        ];

        $tried = 0;

        foreach ($tampered as $field => $values) {
            foreach ($values as $value) {
                $this->actingAs($this->staff)
                    ->post(route('waste-expiry.store'), $this->wasteForm([$field => $value]))
                    ->assertSessionHasErrors($field);
                $tried++;
            }
        }

        $this->assertSame(13, $tried);
        $this->assertSame(0, WasteExpiryRecord::count());

        // The owner cannot be chosen from the form
        $this->post(route('waste-expiry.store'), $this->wasteForm(['created_by' => $this->admin->id, 'deleted_at' => now()]))
            ->assertSessionHasNoErrors();

        $record = WasteExpiryRecord::sole();
        $this->assertSame([$this->staff->id, null], [$record->created_by, $record->deleted_at]);
    }

    // TC-16: one audit entry for every permitted change
    public function test_tc16_every_permitted_action_writes_one_complete_audit_entry(): void
    {
        $this->actingAs($this->staff)->post(route('waste-expiry.store'), $this->wasteForm(), ['REMOTE_ADDR' => '10.0.0.7']);
        $record = WasteExpiryRecord::sole();

        $this->put(route('waste-expiry.update', $record), $this->wasteForm(['quantity' => '3', 'reason' => 'damaged']));
        $this->delete(route('waste-expiry.destroy', $record));
        $this->patch(route('waste-expiry.restore', $record->id));

        $entries = AuditLog::orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted', 'restored'], $entries->pluck('action')->all());

        foreach ($entries as $entry) {
            $this->assertSame(
                [$this->staff->id, 'staff', WasteExpiryRecord::class, $record->id],
                [$entry->user_id, $entry->role, $entry->subject_type, $entry->subject_id],
            );
            $this->assertNotNull($entry->ip_address);
            $this->assertNotNull($entry->created_at);
        }

        [$created, $updated, $deleted, $restored] = $entries->all();

        $this->assertNull($created->before);
        $this->assertSame(['2.00', 'spoiled'], [$created->after['quantity'], $created->after['reason']]);
        $this->assertSame(['2.00', 'spoiled'], [$updated->before['quantity'], $updated->before['reason']]);
        $this->assertSame(['3.00', 'damaged'], [$updated->after['quantity'], $updated->after['reason']]);
        $this->assertSame(['quantity', 'reason'], $updated->changedFields());
        $this->assertSame('3.00', $deleted->before['quantity']);
        $this->assertNull($deleted->after);
        $this->assertSame('3.00', $restored->after['quantity']);
    }

    // TC-16: every refused attempt by a signed-in user is in the audit trail
    public function test_tc16_every_refused_attempt_is_audited_with_user_role_record_and_address(): void
    {
        $record = $this->wasteRecordOf($this->otherStaff);

        $this->actingAs($this->supplier)
            ->delete(route('waste-expiry.destroy', $record), [], ['REMOTE_ADDR' => '203.0.113.9'])
            ->assertForbidden();

        $this->actingAs($this->supplier)->post(route('waste-expiry.store'), $this->wasteForm())->assertForbidden();
        $this->actingAs($this->staff)->put(route('waste-expiry.update', $record), $this->wasteForm())->assertForbidden();
        $this->actingAs($this->staff)->get(route('admin.waste-audit.index'))->assertForbidden();

        $denied = AuditLog::where('action', 'denied')->orderBy('id')->get();

        $this->assertCount(4, $denied);
        $this->assertSame(
            [$this->supplier->id, 'supplier', $record->id, '203.0.113.9'],
            [$denied[0]->user_id, $denied[0]->role, $denied[0]->subject_id, $denied[0]->ip_address],
        );
        $this->assertStringContainsString('DELETE /waste-expiry/' . $record->id, $denied[0]->description);
        $this->assertSame([$this->supplier->id, null], [$denied[1]->user_id, $denied[1]->subject_id]);
        $this->assertSame([$this->staff->id, 'staff', $record->id], [$denied[2]->user_id, $denied[2]->role, $denied[2]->subject_id]);
        $this->assertStringContainsString('admin.waste-audit.index', $denied[3]->description);

        // Nothing was changed by the refused requests
        $this->assertSame(1, WasteExpiryRecord::count());
        $this->assertSame(0, AuditLog::where('action', '!=', 'denied')->count());

        // A refusal in another module is not written to the waste audit trail
        $this->actingAs($this->staff)->get(route('admin.staff.index'))->assertForbidden();
        $this->assertSame(4, AuditLog::count());
    }

    // S4: entries cannot be changed or removed, and only administrators read them
    public function test_audit_entries_are_insert_only_and_visible_to_administrators_only(): void
    {
        $this->actingAs($this->staff)->post(route('waste-expiry.store'), $this->wasteForm());
        $entry = AuditLog::sole();

        try {
            $entry->update(['action' => 'updated']);
            $this->fail('An audit entry was changed.');
        } catch (LogicException $exception) {
            $this->assertSame('Audit entries cannot be changed.', $exception->getMessage());
        }

        try {
            $entry->delete();
            $this->fail('An audit entry was deleted.');
        } catch (LogicException $exception) {
            $this->assertSame('Audit entries cannot be deleted.', $exception->getMessage());
        }

        $this->assertSame('created', DB::table('audit_logs')->where('id', $entry->id)->value('action'));

        // No route changes or deletes an audit entry
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'waste-audit'));

        $this->assertSame([['GET', 'HEAD']], $routes->map->methods()->values()->all());

        $this->actingAs($this->admin)->get(route('admin.waste-audit.index'))
            ->assertOk()
            ->assertSeeInOrder(['Sam Staff', 'Staff', 'Created', 'Chicken Breast']);

        $this->actingAs($this->supplier)->get(route('admin.waste-audit.index'))->assertForbidden();
        $this->post('/logout');
        $this->get(route('admin.waste-audit.index'))->assertRedirect(route('login'));
    }

    // TC-11: a visitor is sent to the login page and nothing is shown or changed
    public function test_tc11_guests_are_redirected_to_login(): void
    {
        $record = $this->wasteRecordOf($this->staff);

        $this->get(route('waste-expiry.index'))->assertRedirect(route('login'));
        $this->patch(route('waste-expiry.restore', $record->id))->assertRedirect(route('login'));
        $this->delete(route('waste-expiry.destroy', $record))->assertRedirect(route('login'));

        $this->assertNotSoftDeleted($record);
        $this->assertSame(0, AuditLog::count(), 'Guests have no account to attribute an entry to');
    }

    // S1: repeated wrong passwords for one email are locked out for a minute
    public function test_sign_in_is_locked_after_five_wrong_passwords(): void
    {
        $user = User::factory()->staff()->create(['email' => 'closing@ccc.test']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/login', ['email' => 'closing@ccc.test', 'password' => 'wrong-' . $attempt])
                ->assertSessionHasErrors(['email' => 'Invalid email or password.']);
        }

        // The sixth attempt is refused even with the right password
        $response = $this->post('/login', ['email' => 'Closing@CCC.test', 'password' => 'password']);
        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many sign-in attempts', session('errors')->first('email'));
        $this->assertGuest();

        // Another account is not affected
        $other = User::factory()->staff()->create(['email' => 'morning@ccc.test']);
        $this->post('/login', ['email' => 'morning@ccc.test', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($other);
        $this->post('/logout');

        // After a minute the first account can sign in again
        $this->travel(61)->seconds();
        $this->post('/login', ['email' => 'closing@ccc.test', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }
}
