<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WasteExpiryRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Module 4 tactic T1 "control and observe state": tests build exact waste
 * records in one line, e.g. WasteExpiryRecord::factory()->spoiled()->ownedBy($staff)->create().
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\WasteExpiryRecord>
 */
class WasteExpiryRecordFactory extends Factory
{
    protected $model = WasteExpiryRecord::class;

    public function definition(): array
    {
        return [
            'item_name' => fake()->randomElement(['Chicken Breast', 'Fresh Milk', 'Lettuce', 'Burger Buns', 'Cheese Slices']),
            'quantity' => fake()->randomFloat(2, 0.5, 20),
            'unit' => 'kg',
            'reason' => 'other',
            'expiry_date' => null,
            'record_date' => today()->toDateString(),
            'description' => null,
        ];
    }

    public function spoiled(): static
    {
        return $this->state(fn () => ['reason' => 'spoiled']);
    }

    public function damaged(): static
    {
        return $this->state(fn () => ['reason' => 'damaged']);
    }

    // Reason "expired" with an expiry date of yesterday
    public function expired(): static
    {
        return $this->state(fn () => [
            'reason' => 'expired',
            'expiry_date' => today()->subDay()->toDateString(),
        ]);
    }

    // Any reason, with the given expiry date (Y-m-d)
    public function expiringOn(string $date): static
    {
        return $this->state(fn () => ['expiry_date' => $date]);
    }

    // Recorded by this user
    public function ownedBy(User $user): static
    {
        return $this->state(fn () => ['created_by' => $user->id]);
    }

    // Recorded this many hours ago (for the edit-window rules)
    public function recordedHoursAgo(int $hours): static
    {
        return $this->state(fn () => [
            'created_at' => now()->subHours($hours),
            'updated_at' => now()->subHours($hours),
        ]);
    }
}
