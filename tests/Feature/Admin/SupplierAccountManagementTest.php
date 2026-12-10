<?php

namespace Tests\Feature\Admin;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// Administration: supplier portal accounts managed by administrators,
// recorded before the MVC reorganisation moves this validation into a Form
// Request. SupplierPortalTest covers creating, linking and disabling.
class SupplierAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $staff;
    private Supplier $farm;
    private Supplier $veg;
    private User $portal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@test.com']);
        $this->staff = User::factory()->create(['role' => 'staff', 'name' => 'Aina', 'email' => 'aina@test.com']);
        $this->farm = Supplier::create(['name' => 'Fresh Farm']);
        $this->veg = Supplier::create(['name' => 'Green Veg']);

        $this->portal = User::factory()->create(['name' => 'Farm Login', 'email' => 'farm@test.com']);
        $this->portal->forceFill(['role' => 'supplier', 'supplier_id' => $this->farm->id])->save();
    }

    private function unchanged(User $account, string $name, string $email): void
    {
        $fresh = $account->fresh();
        $this->assertSame([$name, $email], [$fresh->name, $fresh->email]);
        $this->assertTrue(Hash::check('password', $fresh->password));
    }

    public function test_only_supplier_accounts_are_managed_here_even_with_invalid_data(): void
    {
        $this->actingAs($this->admin);

        foreach ([$this->staff, $this->admin] as $account) {
            $this->get(route('admin.supplier-accounts.edit', $account))->assertNotFound();

            // The account type is checked before the submitted data is validated
            $this->put(route('admin.supplier-accounts.update', $account), [
                'name' => 'Hijacked', 'email' => 'hijacked@test.com', 'supplier_id' => $this->veg->id,
            ])->assertNotFound();
            $this->put(route('admin.supplier-accounts.update', $account), [
                'name' => '', 'email' => 'bad', 'supplier_id' => 999, 'password' => 'x',
            ])->assertNotFound()->assertSessionDoesntHaveErrors();
            $this->put(route('admin.supplier-accounts.update', $account), [])->assertNotFound();
            $this->patch(route('admin.supplier-accounts.status', $account), ['active' => 0])->assertNotFound();

            $this->assertTrue($account->fresh()->is_active);
            $this->assertNull($account->fresh()->supplier_id);
        }

        $this->unchanged($this->staff, 'Aina', 'aina@test.com');
    }

    public function test_failed_validation_returns_to_the_form_with_the_same_messages_and_input(): void
    {
        $this->actingAs($this->admin);

        $this->from(route('admin.supplier-accounts.create'))
            ->post(route('admin.supplier-accounts.store'), ['name' => 'Vera', 'email' => 'aina@test.com', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertRedirect(route('admin.supplier-accounts.create'))
            ->assertSessionHasErrors([
                'email' => 'The email has already been taken.',
                'supplier_id' => 'Please choose the supplier this account belongs to.',
                'password' => 'The password field must be at least 8 characters.',
            ])
            ->assertSessionHasInput('name', 'Vera');

        $this->post(route('admin.supplier-accounts.store'), [
            'name' => 'Vera', 'email' => 'vera@test.com', 'supplier_id' => 999,
        ])->assertSessionHasErrors([
            'supplier_id' => 'The selected supplier no longer exists.',
            'password' => 'The password field is required.',
        ]);

        $this->post(route('admin.supplier-accounts.store'), [
            'name' => 'Vera', 'email' => 'vera@test.com', 'supplier_id' => $this->farm->id,
            'password' => 'veggies-2026', 'password_confirmation' => 'veggies-2027',
        ])->assertSessionHasErrors([
            'supplier_id' => 'This supplier already has a portal account. Each supplier can have only one.',
            'password' => 'The password field confirmation does not match.',
        ]);

        $this->from(route('admin.supplier-accounts.edit', $this->portal))
            ->put(route('admin.supplier-accounts.update', $this->portal), [
                'name' => '', 'email' => 'admin@test.com', 'supplier_id' => '', 'password' => 'short', 'password_confirmation' => 'short',
            ])
            ->assertRedirect(route('admin.supplier-accounts.edit', $this->portal))
            ->assertSessionHasErrors([
                'name' => 'The name field is required.',
                'email' => 'The email has already been taken.',
                'supplier_id' => 'Please choose the supplier this account belongs to.',
                'password' => 'The password field must be at least 8 characters.',
            ])
            ->assertSessionHasInput('email', 'admin@test.com');

        $this->assertSame(3, User::count());
        $this->unchanged($this->portal, 'Farm Login', 'farm@test.com');
        $this->assertSame($this->farm->id, $this->portal->fresh()->supplier_id);
    }

    public function test_an_account_keeps_its_own_email_and_supplier_and_a_blank_password_is_kept(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.supplier-accounts.update', $this->portal), [
                'name' => 'Farm Office', 'email' => 'farm@test.com', 'supplier_id' => $this->farm->id,
                'password' => '', 'password_confirmation' => '', 'role' => 'admin', 'is_active' => '0',
            ])
            ->assertRedirect(route('admin.supplier-accounts.index'))
            ->assertSessionHas('success', 'Supplier account for Farm Office updated.');

        $portal = $this->portal->fresh();
        $this->assertSame(['Farm Office', 'supplier', true, $this->farm->id], [$portal->name, $portal->role, $portal->is_active, $portal->supplier_id]);
        $this->assertTrue(Hash::check('password', $portal->password));

        // Moving the account to another supplier and setting a new password
        $this->put(route('admin.supplier-accounts.update', $this->portal), [
            'name' => 'Farm Office', 'email' => 'farm@test.com', 'supplier_id' => $this->veg->id,
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->veg->id, $this->portal->fresh()->supplier_id);
        $this->assertTrue(Hash::check('new-password-1', $this->portal->fresh()->password));
    }

    public function test_creating_an_account_ignores_role_and_status_fields(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.supplier-accounts.store'), [
                'name' => 'Vera', 'email' => 'vera@test.com', 'supplier_id' => $this->veg->id,
                'password' => 'veggies-2026', 'password_confirmation' => 'veggies-2026',
                'role' => 'admin', 'is_active' => '0',
            ])
            ->assertRedirect(route('admin.supplier-accounts.index'))
            ->assertSessionHas('success', 'Supplier account created for Vera. They can now sign in with vera@test.com.');

        $vera = User::where('email', 'vera@test.com')->sole();
        $this->assertSame(['supplier', true, $this->veg->id], [$vera->role, $vera->is_active, $vera->supplier_id]);
    }
}
