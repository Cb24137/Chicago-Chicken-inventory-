<?php

namespace Tests\Feature\Purchasing;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Module 2 (Supplier Management): validation, missing records and access for
// supplier details, recorded before the MVC reorganisation moves this
// validation into a Form Request. Behaviour must stay exactly the same.
class SupplierValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Supplier $farm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(['role' => 'staff']);
        $this->farm = Supplier::create([
            'name' => 'Fresh Farm', 'phone' => '012-345 6789', 'email' => 'orders@farm.test',
            'address' => 'Jalan Ampang', 'products_supplied' => 'Chicken',
        ]);
    }

    private function unchanged(): void
    {
        $farm = $this->farm->fresh();
        $this->assertSame(
            ['Fresh Farm', '012-345 6789', 'orders@farm.test', 'Jalan Ampang', 'Chicken'],
            [$farm->name, $farm->phone, $farm->email, $farm->address, $farm->products_supplied],
        );
    }

    private function invalidCases(): array
    {
        return [
            [['name' => ''], 'name', 'The name field is required.'],
            [['name' => str_repeat('n', 256)], 'name', 'The name field must not be greater than 255 characters.'],
            [['name' => ['x']], 'name', 'The name field must be a string.'],
            [['phone' => str_repeat('1', 31)], 'phone', 'The phone field must not be greater than 30 characters.'],
            [['email' => 'not-an-email'], 'email', 'The email field must be a valid email address.'],
            [['address' => ['x']], 'address', 'The address field must be a string.'],
            [['products_supplied' => str_repeat('p', 256)], 'products_supplied', 'The products supplied field must not be greater than 255 characters.'],
        ];
    }

    public function test_invalid_details_return_to_the_form_with_the_same_messages_and_input(): void
    {
        $this->actingAs($this->staff);

        foreach ($this->invalidCases() as [$change, $field, $message]) {
            $data = array_merge(['name' => 'Green Veg', 'phone' => '011'], $change);

            $this->from(route('suppliers.create'))
                ->post(route('suppliers.store'), $data)
                ->assertRedirect(route('suppliers.create'))
                ->assertSessionHasErrors([$field => $message])
                ->assertSessionHasInput($field, $data[$field]);

            $this->from(route('suppliers.edit', $this->farm))
                ->put(route('suppliers.update', $this->farm), $data)
                ->assertRedirect(route('suppliers.edit', $this->farm))
                ->assertSessionHasErrors([$field => $message])
                ->assertSessionHasInput($field, $data[$field]);
        }

        $this->post(route('suppliers.store'), [])->assertSessionHasErrors('name')
            ->assertSessionDoesntHaveErrors(['phone', 'email', 'address', 'products_supplied']);

        $this->assertSame(1, Supplier::count());
        $this->unchanged();
    }

    public function test_only_the_name_is_required_and_limits_are_inclusive(): void
    {
        $this->actingAs($this->staff)
            ->post(route('suppliers.store'), [
                'name' => str_repeat('n', 255), 'phone' => str_repeat('1', 30), 'email' => '',
                'address' => str_repeat('a', 3000), 'products_supplied' => str_repeat('p', 255),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('suppliers.index'))
            ->assertSessionHas('success', 'Supplier added successfully!');

        $new = Supplier::latest('id')->first();
        $this->assertSame([255, 30, null, 3000], [strlen($new->name), strlen($new->phone), $new->email, strlen($new->address)]);

        $this->put(route('suppliers.update', $this->farm), ['name' => 'Fresh Farm Sdn Bhd'])
            ->assertRedirect(route('suppliers.index'))
            ->assertSessionHas('success', 'Supplier updated successfully!');

        // Only submitted fields change: fields left out of the request keep
        // their values (the edit form always sends every field)
        $farm = $this->farm->fresh();
        $this->assertSame(
            ['Fresh Farm Sdn Bhd', '012-345 6789', 'orders@farm.test', 'Jalan Ampang', 'Chicken'],
            [$farm->name, $farm->phone, $farm->email, $farm->address, $farm->products_supplied],
        );

        // Fields sent empty are cleared
        $this->put(route('suppliers.update', $this->farm), [
            'name' => 'Fresh Farm Sdn Bhd', 'phone' => '', 'email' => '', 'address' => '', 'products_supplied' => '',
        ])->assertSessionHasNoErrors();

        $farm = $this->farm->fresh();
        $this->assertSame([null, null, null, null], [$farm->phone, $farm->email, $farm->address, $farm->products_supplied]);
    }

    public function test_a_missing_supplier_gives_not_found_before_validation(): void
    {
        $missing = $this->farm->id + 100;

        $this->actingAs($this->staff);
        $this->get(route('suppliers.show', $missing))->assertNotFound();
        $this->get(route('suppliers.edit', $missing))->assertNotFound();
        $this->put(route('suppliers.update', $missing), ['name' => 'Valid'])->assertNotFound();
        $this->put(route('suppliers.update', $missing), ['name' => '', 'email' => 'bad'])
            ->assertNotFound()
            ->assertSessionDoesntHaveErrors();
        $this->delete(route('suppliers.destroy', $missing))->assertNotFound();

        $this->assertSame(1, Supplier::count());
        $this->unchanged();
    }

    public function test_supplier_portal_accounts_cannot_manage_suppliers_even_with_invalid_data(): void
    {
        $portal = User::factory()->create();
        $portal->forceFill(['role' => 'supplier', 'supplier_id' => $this->farm->id])->save();

        $this->actingAs($portal);
        $this->post(route('suppliers.store'), ['name' => 'Sneaky'])->assertForbidden();
        $this->post(route('suppliers.store'), ['name' => ''])->assertForbidden()->assertSessionDoesntHaveErrors();
        $this->put(route('suppliers.update', $this->farm), ['name' => 'Hijacked'])->assertForbidden();
        $this->put(route('suppliers.update', $this->farm), ['name' => ''])->assertForbidden()->assertSessionDoesntHaveErrors();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('suppliers.store'), ['name' => 'Admin Added'])->assertRedirect(route('suppliers.index'));

        $this->assertSame(['Admin Added', 'Fresh Farm'], Supplier::orderBy('name')->pluck('name')->all());
        $this->unchanged();
    }
}
