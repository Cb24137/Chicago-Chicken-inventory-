<?php

namespace Tests\Feature\Admin;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// Administration: staff account management by administrators, recorded
// before the MVC reorganisation moves this validation into a Form Request.
// AccessControlTest already covers listing, creating and staff being refused.
class StaffManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@test.com']);
        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Aina', 'email' => 'aina@test.com']);
    }

    private function supplierAccount(): User
    {
        $supplier = Supplier::create(['name' => 'Pahang Foods']);
        $user = User::factory()->create(['email' => 'portal@test.com']);
        $user->forceFill(['role' => 'supplier', 'supplier_id' => $supplier->id])->save();

        return $user->fresh();
    }

    public function test_the_list_shows_staff_accounts_only(): void
    {
        $supplierUser = $this->supplierAccount();

        $this->actingAs($this->admin)->get(route('admin.staff.index'))
            ->assertOk()
            ->assertViewHas('staff', fn ($staff) => $staff->pluck('id')->all() === [$this->staff->id])
            ->assertSee('aina@test.com')
            ->assertDontSee($supplierUser->email);
    }

    public function test_admin_updates_a_staff_account_and_keeps_the_password_when_left_blank(): void
    {
        $this->actingAs($this->admin)->put(route('admin.staff.update', $this->staff), [
            'name' => 'Aina Binti Ali',
            'email' => 'aina.ali@test.com',
            'password' => '',
            'password_confirmation' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.staff.index'));

        $staff = $this->staff->fresh();
        $this->assertSame(['Aina Binti Ali', 'aina.ali@test.com', 'staff'], [$staff->name, $staff->email, $staff->role]);
        $this->assertTrue(Hash::check('password', $staff->password));
    }

    public function test_admin_can_set_a_new_staff_password(): void
    {
        $this->actingAs($this->admin)->put(route('admin.staff.update', $this->staff), [
            'name' => 'Aina',
            'email' => 'aina@test.com',          // its own email is allowed
            'password' => 'newpass1',
            'password_confirmation' => 'newpass1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('newpass1', $this->staff->fresh()->password));
        $this->assertFalse(Hash::check('password', $this->staff->fresh()->password));
    }

    public function test_staff_details_are_validated_on_create_and_update(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('admin.staff.store'), [])
            ->assertSessionHasErrors(['name', 'email', 'password']);

        $this->post(route('admin.staff.store'), [
            'name' => 'Ben', 'email' => 'not-an-email', 'password' => 'secret', 'password_confirmation' => 'other',
        ])->assertSessionHasErrors(['email', 'password']);

        // Email addresses are unique across all accounts
        $this->post(route('admin.staff.store'), [
            'name' => 'Ben', 'email' => 'admin@test.com', 'password' => 'secret', 'password_confirmation' => 'secret',
        ])->assertSessionHasErrors('email');

        $this->put(route('admin.staff.update', $this->staff), [
            'name' => '', 'email' => 'admin@test.com', 'password' => 'secret', 'password_confirmation' => 'different',
        ])->assertSessionHasErrors(['name', 'email', 'password']);

        $this->assertSame(2, User::count());
        $staff = $this->staff->fresh();
        $this->assertSame(['Aina', 'aina@test.com'], [$staff->name, $staff->email]);
        $this->assertTrue(Hash::check('password', $staff->password));
    }

    // CHARACTERIZATION of current behaviour (known issue 9 in the audit, a
    // separate decision): staff passwords need at least 5 characters, while
    // supplier passwords need 8. This records today's rule so the refactor
    // keeps it; it does not mean the rule is intended.
    public function test_characterization_staff_passwords_currently_need_at_least_5_characters(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('admin.staff.store'), [
            'name' => 'Ben', 'email' => 'ben@test.com', 'password' => 'abcd', 'password_confirmation' => 'abcd',
        ])->assertSessionHasErrors('password');

        $this->post(route('admin.staff.store'), [
            'name' => 'Ben', 'email' => 'ben@test.com', 'password' => 'abcde', 'password_confirmation' => 'abcde',
        ])->assertSessionHasNoErrors();

        $this->put(route('admin.staff.update', $this->staff), [
            'name' => 'Aina', 'email' => 'aina@test.com', 'password' => 'wxyz', 'password_confirmation' => 'wxyz',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('abcde', User::where('email', 'ben@test.com')->sole()->password));
    }

    public function test_role_status_and_supplier_link_cannot_be_set_from_the_form(): void
    {
        $supplier = Supplier::create(['name' => 'Pahang Foods']);

        $this->actingAs($this->admin)->post(route('admin.staff.store'), [
            'name' => 'Ben', 'email' => 'ben@test.com', 'password' => 'secret', 'password_confirmation' => 'secret',
            'role' => 'admin', 'is_active' => '0', 'supplier_id' => $supplier->id,
        ])->assertSessionHasNoErrors();

        $ben = User::where('email', 'ben@test.com')->sole();
        $this->assertSame(['staff', true, null], [$ben->role, $ben->is_active, $ben->supplier_id]);

        $this->put(route('admin.staff.update', $ben), [
            'name' => 'Ben', 'email' => 'ben@test.com', 'role' => 'admin', 'is_active' => '0', 'supplier_id' => $supplier->id,
        ])->assertSessionHasNoErrors();

        $ben->refresh();
        $this->assertSame(['staff', true, null], [$ben->role, $ben->is_active, $ben->supplier_id]);
    }

    public function test_admin_and_supplier_accounts_cannot_be_managed_as_staff(): void
    {
        $supplierUser = $this->supplierAccount();
        $otherAdmin = User::factory()->create(['role' => 'admin', 'name' => 'Other Admin']);

        $this->actingAs($this->admin);

        foreach ([$otherAdmin, $supplierUser] as $account) {
            $this->get(route('admin.staff.edit', $account))->assertNotFound();
            $this->put(route('admin.staff.update', $account), [
                'name' => 'Hijacked', 'email' => 'hijacked@test.com',
            ])->assertNotFound();
            $this->delete(route('admin.staff.destroy', $account))->assertNotFound();

            // The account type is checked before the submitted data is validated
            $this->put(route('admin.staff.update', $account), [
                'name' => '', 'email' => 'not-an-email', 'password' => 'abc', 'password_confirmation' => 'xyz',
            ])->assertNotFound()->assertSessionDoesntHaveErrors();
            $this->put(route('admin.staff.update', $account), [])->assertNotFound();

            $this->assertModelExists($account);
            $this->assertNotSame('Hijacked', $account->fresh()->name);
        }
    }

    // Failed validation goes back to the form it came from, with the same
    // messages and the typed values kept (create and edit alike)
    public function test_failed_validation_returns_to_the_form_with_the_same_messages_and_input(): void
    {
        $this->actingAs($this->admin);
        $invalid = ['name' => 'Ben', 'email' => 'admin@test.com', 'password' => 'abcd', 'password_confirmation' => 'abce'];
        $messages = [
            'email' => 'The email has already been taken.',
            'password' => 'The password field confirmation does not match.',
        ];
        $passwordLength = ['password' => 'The password field must be at least 5 characters.'];

        $this->from(route('admin.staff.create'))
            ->post(route('admin.staff.store'), $invalid)
            ->assertRedirect(route('admin.staff.create'))
            ->assertSessionHasErrors($messages)
            ->assertSessionHasErrors($passwordLength)
            ->assertSessionHasInput('name', 'Ben');

        $this->from(route('admin.staff.edit', $this->staff))
            ->put(route('admin.staff.update', $this->staff), $invalid)
            ->assertRedirect(route('admin.staff.edit', $this->staff))
            ->assertSessionHasErrors($messages)
            ->assertSessionHasErrors($passwordLength)
            ->assertSessionHasInput('name', 'Ben');

        $this->post(route('admin.staff.store'), ['name' => str_repeat('n', 256), 'email' => str_repeat('e', 250) . '@x.com'])
            ->assertSessionHasErrors([
                'name' => 'The name field must not be greater than 255 characters.',
                'email' => 'The email field must not be greater than 255 characters.',
                'password' => 'The password field is required.',
            ]);

        // An account keeps its own email address when it is saved again
        $this->put(route('admin.staff.update', $this->staff), ['name' => 'Aina K', 'email' => 'aina@test.com'])
            ->assertRedirect(route('admin.staff.index'))
            ->assertSessionHas('success', 'Staff updated successfully!');

        $this->post(route('admin.staff.store'), [
            'name' => 'Ben', 'email' => 'ben@test.com', 'password' => 'abcde', 'password_confirmation' => 'abcde',
        ])->assertRedirect(route('admin.staff.index'))->assertSessionHas('success', 'Staff account created successfully!');

        $this->assertSame(['Aina K', 3], [$this->staff->fresh()->name, User::count()]);
    }

    public function test_admin_deletes_a_staff_account(): void
    {
        $this->actingAs($this->admin)->delete(route('admin.staff.destroy', $this->staff))
            ->assertRedirect(route('admin.staff.index'))
            ->assertSessionHas('success');

        $this->assertModelMissing($this->staff);
    }

    public function test_staff_and_suppliers_cannot_change_or_delete_staff_accounts(): void
    {
        $otherStaff = User::factory()->create(['role' => 'staff', 'name' => 'Chong']);
        $supplierUser = $this->supplierAccount();

        foreach ([$this->staff, $supplierUser] as $user) {
            $this->actingAs($user);
            $this->get(route('admin.staff.edit', $otherStaff))->assertForbidden();
            $this->put(route('admin.staff.update', $otherStaff), ['name' => 'Changed', 'email' => 'changed@test.com'])->assertForbidden();
            $this->delete(route('admin.staff.destroy', $otherStaff))->assertForbidden();
        }

        $this->assertSame('Chong', $otherStaff->fresh()->name);
    }
}
